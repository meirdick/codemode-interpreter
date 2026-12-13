<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\JsObject;

/**
 * A JSON parser in PHP with a step per value and per property. JsonCodec
 * uses it when json_decode is not safe or not exact: many object keys
 * (json_decode inserts keys in C, where a crafted set of colliding keys
 * costs O(n^2) with no clock check), -0, lone surrogate escapes, and to
 * write the V8 message for text that does not parse.
 *
 * $plain = true gives PHP data (for the bridge); false gives JavaScript values.
 */
final class JsonParser
{
    public const MAX_DEPTH = 4096;

    private int $pos = 0;

    private readonly int $length;

    private int $depth = 0;

    public function __construct(private readonly Interpreter $in, private readonly string $text, private readonly bool $plain)
    {
        $this->length = strlen($text);
    }

    public function parse(): mixed
    {
        $this->space();
        $value = $this->value();
        $this->space();
        if ($this->pos < $this->length) {
            $this->fail('Unexpected non-whitespace character after JSON');
        }

        return $value;
    }

    private function value(): mixed
    {
        $this->in->meter->step();
        $char = $this->text[$this->pos] ?? '';

        return match (true) {
            $char === '{' => $this->object(),
            $char === '[' => $this->array(),
            $char === '"' => $this->string(),
            $char === '-' || ($char >= '0' && $char <= '9') => $this->number(),
            $char === 't' => $this->literal('true', true),
            $char === 'f' => $this->literal('false', false),
            $char === 'n' => $this->literal('null', null),
            default => $this->unexpected(),
        };
    }

    private function object(): mixed
    {
        $this->enter();
        $this->pos++;
        $this->space();
        $object = $this->plain ? [] : $this->in->realm->newObject();
        if (($this->text[$this->pos] ?? '') === '}') {
            $this->pos++;
            $this->depth--;

            return $object;
        }
        $first = true;
        while (true) {
            if (($this->text[$this->pos] ?? '') !== '"') {
                $this->fail($first ? "Expected property name or '}'" : 'Expected double-quoted property name');
            }
            $first = false;
            $key = $this->string();
            $this->space();
            if (($this->text[$this->pos] ?? '') !== ':') {
                $this->fail("Expected ':' after property name");
            }
            $this->pos++;
            $this->space();
            $value = $this->value();
            $this->in->meter->step();
            if ($object instanceof JsObject) {
                $object->set(Conv::key($key), $value);
            } else {
                $object[$key] = $value;
            }
            $this->space();
            $char = $this->text[$this->pos] ?? '';
            if ($char === ',') {
                $this->pos++;
                $this->space();

                continue;
            }
            if ($char === '}') {
                $this->pos++;
                $this->depth--;

                return $object;
            }
            $this->fail("Expected ',' or '}' after property value");
        }
    }

    private function array(): mixed
    {
        $this->enter();
        $this->pos++;
        $this->space();
        $items = [];
        if (($this->text[$this->pos] ?? '') === ']') {
            $this->pos++;
            $this->depth--;

            return $this->plain ? [] : $this->in->realm->newArray();
        }
        while (true) {
            $items[] = $this->value();
            $this->space();
            $char = $this->text[$this->pos] ?? '';
            if ($char === ',') {
                $this->pos++;
                $this->space();

                continue;
            }
            if ($char === ']') {
                $this->pos++;
                $this->depth--;

                return $this->plain ? $items : $this->in->realm->newArray($items);
            }
            $this->fail("Expected ',' or ']' after array element");
        }
    }

    private function string(): string
    {
        if (preg_match('/\G"([^"\\\\\x00-\x1f]*+)"/', $this->text, $m, 0, $this->pos) === 1) {
            $this->pos += strlen($m[0]);

            return $m[1];
        }
        if (preg_match('/\G"((?:[^"\\\\\x00-\x1f]++|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+)"/', $this->text, $m, 0, $this->pos) === 1) {
            $this->pos += strlen($m[0]);

            return self::unescape($m[1]);
        }
        for ($i = $this->pos + 1; $i < $this->length; $i++) {
            $char = $this->text[$i];
            if ($char === '"') {
                break;
            }
            if (ord($char) < 0x20) {
                $this->pos = $i;
                $this->fail('Bad control character in string literal');
            }
            if ($char === '\\') {
                $next = $this->text[$i + 1] ?? '';
                if ($next === 'u') {
                    if (preg_match('/\G[0-9a-fA-F]{4}/', $this->text, $m, 0, $i + 2) !== 1) {
                        $this->pos = $i + 2;
                        $this->fail('Bad Unicode escape');
                    }
                    $i += 5;
                } elseif (str_contains('"\\/bfnrt', $next) && $next !== '') {
                    $i++;
                } else {
                    $this->pos = $i + 1;
                    $this->fail($next === '' ? 'Unterminated string' : 'Bad escaped character');
                }
            }
        }
        $this->pos = $this->length;
        $this->fail('Unterminated string');
    }

    /** Decode JSON string escapes. A lone surrogate stays a lone surrogate (see Utf16). */
    public static function unescape(string $body): string
    {
        return Utf16::normalize((string) preg_replace_callback('/\\\\(?:u([dD][89abAB][0-9a-fA-F]{2})\\\\u([dD][c-fC-F][0-9a-fA-F]{2})|u([0-9a-fA-F]{4})|(.))/s', static function (array $m): string {
            if (($m[1] ?? '') !== '') {
                $code = 0x10000 + ((hexdec($m[1]) - 0xD800) << 10) + (hexdec($m[2]) - 0xDC00);

                return (string) mb_chr((int) $code, 'UTF-8');
            }
            if (($m[3] ?? '') !== '') {
                $code = (int) hexdec($m[3]);

                return Utf16::chr($code);
            }

            return match ($m[4]) {
                'b' => "\x08",
                'f' => "\f",
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                default => $m[4],
            };
        }, $body));
    }

    private function number(): int|float
    {
        if (preg_match('/\G(-?)(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?/', $this->text, $m, 0, $this->pos) !== 1) {
            $this->pos++;
            $this->fail('No number after minus sign');
        }
        $end = $this->pos + strlen($m[0]);
        $next = $this->text[$end] ?? '';
        if ($next === '.' && ($m[3] ?? '') === '' && ($m[4] ?? '') === '') {
            $this->pos = $end + 1;
            $this->fail('Unterminated fractional number');
        }
        if (($next === 'e' || $next === 'E') && ($m[4] ?? '') === '') {
            $this->pos = $end + 1 + (int) in_array($this->text[$end + 1] ?? '', ['+', '-'], true);
            $this->fail('Exponent part is missing a number');
        }
        if ($m[2] === '0' && $next >= '0' && $next <= '9') {
            $this->pos = $end;
            $this->fail('Unexpected number');
        }
        $this->pos = $end;
        $number = (float) $m[0];
        if ($this->plain) {
            return ($m[3] ?? '') === '' && ($m[4] ?? '') === '' && abs($number) <= Conv::MAX_SAFE ? (int) $m[0] : $number;
        }

        return $m[1] === '-' && $number == 0.0 ? -0.0 : Conv::normalizeFloat($number);
    }

    private function literal(string $word, ?bool $value): ?bool
    {
        $length = strlen($word);
        for ($i = 0; $i < $length; $i++) {
            $char = $this->text[$this->pos + $i] ?? '';
            if ($char !== $word[$i]) {
                $this->pos += $i;
                $this->unexpected();
            }
        }
        $this->pos += $length;

        return $value;
    }

    private function enter(): void
    {
        if (++$this->depth > self::MAX_DEPTH) {
            // The stack overflow of V8 (rules 1.5 and 7.4): limit when the program does not catch it.
            throw $this->in->error('RangeError', 'Maximum call stack size exceeded');
        }
    }

    private function space(): void
    {
        $this->pos += strspn($this->text, " \t\n\r", $this->pos);
    }

    private function unexpected(): never
    {
        if ($this->pos >= $this->length) {
            throw $this->in->error('SyntaxError', 'Unexpected end of JSON input');
        }
        $char = Utf16::charAt(substr($this->text, $this->pos, 4), 0);
        if ($char >= '0' && $char <= '9' || $char === '-') {
            $this->fail('Unexpected number');
        }

        throw $this->in->error('SyntaxError', "Unexpected token '{$char}', ".$this->context().' is not valid JSON');
    }

    private function fail(string $what): never
    {
        $position = Utf16::index($this->text, $this->pos);
        $before = substr($this->text, 0, $this->pos);
        $line = substr_count($before, "\n") + 1;
        $lineStart = strrpos($before, "\n");
        $column = Utf16::length($lineStart === false ? $before : substr($before, $lineStart + 1)) + 1;

        throw $this->in->error('SyntaxError', "{$what} in JSON at position {$position} (line {$line} column {$column})");
    }

    /** The source around the error, as V8 shows it. */
    private function context(): string
    {
        $chars = Utf16::length($this->text);
        if ($chars < 21) {
            return '"'.$this->text.'"';
        }
        $position = Utf16::index($this->text, $this->pos);
        $start = max(0, $position - 10);
        $end = min($chars, $position + 10);

        return ($start > 0 ? '...' : '').'"'.Utf16::substring($this->text, $start, $end).'"'.($end < $chars ? '...' : '');
    }
}
