<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;
use JsonException;
use stdClass;

/**
 * JSON.stringify and JSON.parse by JavaScript rules.
 *
 * Memory: stringify reserves before it joins or quotes a large piece;
 * with a budget (the result, console output) it stops as soon as the text
 * passes the budget. decodeText() is the one place that turns JSON text
 * into values: it reserves an estimate of what it will build before it
 * builds anything.
 */
final class JsonCodec
{
    public const MAX_DEPTH = 1000;

    /** Above this many object keys json_decode is not used (crafted keys can collide in PHP's hash). */
    private const FAST_KEYS = 10_000;

    /** Estimated bytes for one array or object that decoding builds, PHP data and JavaScript value together. */
    private const CONTAINER_BYTES = 1024;

    /** Pieces larger than this reserve memory before they are joined or quoted. */
    private const LARGE = 65_536;

    /**
     * The JSON text of a value, or null where JSON.stringify returns undefined.
     *
     * @param  int|null  $budget  stop with an output limit fault when the text grows past this many bytes
     */
    public static function stringify(Interpreter $in, mixed $value, mixed $replacer = JsUndefined::Value, mixed $space = JsUndefined::Value, ?int $budget = null, ?JsonState &$state = null): ?string
    {
        $indent = '';
        if (Conv::isNumber($space)) {
            $indent = str_repeat(' ', (int) max(0, min(10, Conv::toIntegerOrInfinity($space))));
        } elseif (is_string($space)) {
            $indent = Utf16::substring($space, 0, 10);
        }
        $allow = null;
        if ($replacer instanceof JsArray) {
            $allow = [];
            foreach ($in->listOf($replacer) as $item) {
                if (is_string($item) || Conv::isNumber($item)) {
                    $allow[$in->toStr($item)] = true;
                }
            }
            $allow = array_map(static fn (int|string $key): string => (string) $key, array_keys($allow));
        }
        $state = new JsonState($replacer instanceof JsFunction ? $replacer : null, $allow, $indent, $budget);

        return self::serialize($in, $in->realm->newObject(['' => $value]), '', $value, $state, '');
    }

    private static function serialize(Interpreter $in, JsObject $holder, string $key, mixed $value, JsonState $state, string $currentIndent): ?string
    {
        $in->meter->step();
        if ($value instanceof JsObject) {
            $toJson = $value->get('toJSON');
            if ($toJson instanceof JsFunction) {
                $value = $in->call($toJson, $value, [$key]);
            }
        }
        if ($state->replacer !== null) {
            $value = $in->call($state->replacer, $holder, [$key, $value]);
        }
        if ($value instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper) {
            // SerializeJSONProperty: a Number, String or Boolean object gives its primitive.
            $value = match (true) {
                is_string($value->primitive) => $in->toStr($value),
                is_bool($value->primitive) => $value->primitive,
                default => $in->toNum($value),
            };
        }

        $text = match (true) {
            $value === null => 'null',
            $value === true => 'true',
            $value === false => 'false',
            is_string($value) => self::quoteMetered($in, $value),
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? Conv::numberToString($value) : 'null',
            $value === JsUndefined::Value, $value instanceof JsFunction => null,
            $value instanceof JsObject => self::serializeObject($in, $value, $state, $currentIndent),
            default => null,
        };
        if ($text !== null && ! $value instanceof JsObject) {
            $state->grow($in, strlen($text));
        }

        return $text;
    }

    private static function serializeObject(Interpreter $in, JsObject $object, JsonState $state, string $outerIndent): string
    {
        $id = spl_object_id($object);
        if (isset($state->stack[$id])) {
            throw $in->error('TypeError', 'Converting circular structure to JSON');
        }
        $depth = count($state->stack) + 1;
        if ($depth > self::MAX_DEPTH) {
            // V8 runs out of stack here too: an engine limit when the program does not catch it.
            throw $in->error('RangeError', 'Maximum call stack size exceeded');
        }
        if ($depth > $state->maxDepth) {
            $state->maxDepth = $depth;
        }
        $state->stack[$id] = true;
        $indent = $outerIndent.$state->indent;
        $parts = [];
        $size = 0;
        if ($object instanceof JsArray) {
            for ($i = 0; $i < $object->length; $i++) {
                $item = array_key_exists($i, $object->items) ? $object->items[$i] : JsUndefined::Value;
                $part = self::serialize($in, $object, (string) $i, $item, $state, $indent) ?? 'null';
                $size += strlen($part) + strlen($indent) + 2;
                $parts[] = $part;
            }
        } else {
            $separator = $state->indent === '' ? ':' : ': ';
            foreach ($state->allow ?? $in->ownKeysOf($object) as $key) {
                $propertyKey = Conv::key($key);
                if ($state->allow !== null && ! $object->hasOwn($propertyKey)) {
                    continue;
                }
                $text = self::serialize($in, $object, $key, $object->getOwn($propertyKey), $state, $indent);
                if ($text !== null) {
                    $quotedKey = self::quoteMetered($in, $key);
                    $state->grow($in, strlen($quotedKey) + 1);
                    $part = $quotedKey.$separator.$text;
                    $size += strlen($part) + strlen($indent) + 2;
                    $parts[] = $part;
                }
            }
        }
        unset($state->stack[$id]);
        [$open, $close] = $object instanceof JsArray ? ['[', ']'] : ['{', '}'];
        if ($parts === []) {
            return $open.$close;
        }
        if ($size > self::LARGE) {
            $in->meter->reserve($size);
            $in->meter->work($size);
        }

        return $state->indent === ''
            ? $open.implode(',', $parts).$close
            : $open."\n".$indent.implode(",\n".$indent, $parts)."\n".$outerIndent.$close;
    }

    /** The JSON text of a string. A lone surrogate becomes an escape \udXXX, as JSON.stringify writes it. */
    public static function quote(string $text): string
    {
        if (! Utf16::hasLone($text)) {
            return (string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $out = '';
        foreach (preg_split('/(\xED[\xA0-\xBF][\x80-\xBF])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $part) {
            $out .= $index % 2 === 1
                ? sprintf('\\u%04x', Utf16::codePoint($part))
                : substr((string) json_encode($part, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
        }

        return '"'.$out.'"';
    }

    /** quote() that reserves the memory of a large result first. */
    public static function quoteMetered(Interpreter $in, string $text): string
    {
        $length = strlen($text);
        if ($length > self::LARGE) {
            $escapes = (int) preg_match_all('/[\x00-\x1f"\\\\]/', $text);
            $in->meter->reserve($length + 5 * $escapes + 2);
            $in->meter->work($length);
        }

        return self::quote($text);
    }

    public static function parse(Interpreter $in, string $text, mixed $reviver = JsUndefined::Value): mixed
    {
        $value = self::decodeText($in, $text, false);
        if ($reviver instanceof JsFunction) {
            return self::revive($in, $in->realm->newObject(['' => $value]), '', $reviver);
        }

        return $value;
    }

    /**
     * JSON text to values: JavaScript values, or PHP data for the bridge
     * ($plain). The one place where JSON text is decoded.
     */
    public static function decodeText(Interpreter $in, string $text, bool $plain): mixed
    {
        $in->meter->work(strlen($text));
        $containers = substr_count($text, '[') + substr_count($text, '{');
        $in->meter->reserve(strlen($text) * 2 + $containers * self::CONTAINER_BYTES + (substr_count($text, ',') + 1) * Meter::ITEM_BYTES);
        $keys = substr_count($text, ':') <= self::FAST_KEYS ? 0 : (int) preg_match_all('/"\s*:/', $text);
        if ($keys <= self::FAST_KEYS && ($plain || preg_match('/-0(?![0-9.eE])/', $text) !== 1)) {
            try {
                $data = json_decode($text, $plain, JsonParser::MAX_DEPTH, JSON_THROW_ON_ERROR);

                return $plain ? $data : self::fromDecoded($in, $data);
            } catch (JsonException) {
                // The parser below writes the error message, or reads a lone surrogate escape.
            }
        }

        return (new JsonParser($in, $text, $plain))->parse();
    }

    private static function fromDecoded(Interpreter $in, mixed $data): mixed
    {
        if (is_int($data)) {
            return Conv::num($data);
        }
        if (is_float($data)) {
            return Conv::normalizeFloat($data);
        }
        if (is_array($data)) {
            $in->meter->steps(count($data));
            $items = [];
            foreach ($data as $item) {
                $items[] = self::fromDecoded($in, $item);
            }

            return $in->realm->newArray($items);
        }
        if ($data instanceof stdClass) {
            $object = $in->realm->newObject();
            foreach (get_object_vars($data) as $key => $item) {
                $in->meter->step();
                $object->set(Conv::key((string) $key), self::fromDecoded($in, $item));
            }

            return $object;
        }

        return $data;
    }

    private static function revive(Interpreter $in, JsObject $holder, string $key, JsFunction $reviver): mixed
    {
        $value = $holder->get(Conv::key($key));
        if ($value instanceof JsObject) {
            foreach ($in->ownKeysOf($value) as $childKey) {
                $in->meter->step();
                $revived = self::revive($in, $value, $childKey, $reviver);
                if ($revived === JsUndefined::Value) {
                    $value->delete(Conv::key($childKey));
                } else {
                    $value->set(Conv::key($childKey), $revived);
                }
            }
        }

        return $in->call($reviver, $holder, [$key, $value]);
    }
}
