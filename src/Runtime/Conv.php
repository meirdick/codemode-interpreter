<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * Conversions and comparisons that need no program code. Numbers are PHP
 * int or float: one JavaScript number type. An int is always within
 * +-2^53; a larger result becomes a float, as in JavaScript.
 */
final class Conv
{
    public const MAX_SAFE = 9007199254740991;

    /** JavaScript white space and line terminators as UTF-8 byte sequences (no /u: a string may hold a lone surrogate). */
    private const WHITESPACE = '(?:[\t\n\v\f\r ]|\xC2\xA0|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xA8\xA9\xAF]|\xE2\x81\x9F|\xE3\x80\x80|\xEF\xBB\xBF)';

    public static function truthy(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value) => $value !== 0,
            is_float($value) => ! ($value == 0.0 || is_nan($value)),
            is_string($value) => $value !== '',
            $value === null, $value === JsUndefined::Value => false,
            default => true,
        };
    }

    public static function typeOf(mixed $value): string
    {
        return match (true) {
            $value === JsUndefined::Value => 'undefined',
            $value === null => 'object',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            $value instanceof JsFunction => 'function',
            default => 'object',
        };
    }

    /** Keep ints within the safe range; larger values become floats. */
    public static function num(int|float $n): int|float
    {
        if (is_int($n) && ($n > self::MAX_SAFE || $n < -self::MAX_SAFE)) {
            return (float) $n;
        }

        return $n;
    }

    /** ToNumber for a primitive value. */
    public static function primitiveToNumber(mixed $value): int|float
    {
        return match (true) {
            is_int($value), is_float($value) => $value,
            $value === null, $value === false => 0,
            $value === true => 1,
            is_string($value) => self::stringToNumber($value),
            default => NAN,
        };
    }

    public static function stringToNumber(string $text): int|float
    {
        $text = self::trim($text);
        if ($text === '') {
            return 0;
        }
        if (preg_match('/^[+-]?(\d+\.?\d*(e[+-]?\d+)?|\.\d+(e[+-]?\d+)?)$/i', $text) === 1) {
            return self::normalizeFloat((float) $text);
        }
        if (preg_match('/^0([xob])([0-9a-f]+)$/i', $text, $m) === 1) {
            $digits = strtolower($m[2]);
            $base = ['x' => 16, 'o' => 8, 'b' => 2][strtolower($m[1])];

            return self::parseDigits($digits, $base) ?? NAN;
        }

        return match ($text) {
            'Infinity', '+Infinity' => INF,
            '-Infinity' => -INF,
            default => NAN,
        };
    }

    /** Parse digits in a base; null when a digit is not valid in the base. */
    public static function parseDigits(string $digits, int $base): int|float|null
    {
        $value = 0;
        $length = strlen($digits);
        for ($i = 0; $i < $length; $i++) {
            $digit = strpos('0123456789abcdefghijklmnopqrstuvwxyz', $digits[$i]);
            if ($digit === false || $digit >= $base) {
                return null;
            }
            $value = $value * $base + $digit;
        }

        return self::num($value);
    }

    /** An integral float in the safe range becomes an int; -0 stays a float. */
    public static function normalizeFloat(float $n): int|float
    {
        if ($n == floor($n) && abs($n) <= self::MAX_SAFE && ! ($n == 0.0 && fdiv(1, $n) < 0)) {
            return (int) $n;
        }

        return $n;
    }

    public static function trim(string $text, bool $start = true, bool $end = true): string
    {
        if ($start) {
            $text = preg_replace('/^'.self::WHITESPACE.'+/', '', $text) ?? $text;
        }
        if ($end) {
            $text = preg_replace('/'.self::WHITESPACE.'+$/D', '', $text) ?? $text;
        }

        return $text;
    }

    /** Number::toString of JavaScript: shortest digits that round-trip, JS exponent rules. */
    public static function numberToString(int|float $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        if (is_nan($n)) {
            return 'NaN';
        }
        if ($n == 0.0) {
            return '0';
        }
        if (is_infinite($n)) {
            return $n > 0 ? 'Infinity' : '-Infinity';
        }
        if ($n < 0) {
            return '-'.self::numberToString(-$n);
        }
        if ($n < 9007199254740992.0 && $n == floor($n)) {
            return sprintf('%.0f', $n);
        }
        [$digits, $exponent] = self::shortestDigits($n);
        $k = strlen($digits);
        $point = $exponent + 1;
        if ($k <= $point && $point <= 21) {
            return $digits.str_repeat('0', $point - $k);
        }
        if (0 < $point && $point <= 21) {
            return substr($digits, 0, $point).'.'.substr($digits, $point);
        }
        if (-6 < $point && $point <= 0) {
            return '0.'.str_repeat('0', -$point).$digits;
        }
        $e = $point - 1;
        $sign = $e < 0 ? '-' : '+';
        $mantissa = $k === 1 ? $digits : $digits[0].'.'.substr($digits, 1);

        return $mantissa.'e'.$sign.abs($e);
    }

    /**
     * The shortest decimal digits that read back as the same float, and the
     * decimal exponent of the first digit.
     *
     * @return array{0: string, 1: int}
     */
    public static function shortestDigits(float $n): array
    {
        for ($precision = 0; $precision < 17; $precision++) {
            $text = sprintf('%.'.$precision.'e', $n);
            if ((float) $text === $n) {
                break;
            }
            // At a power of 2 the interval of numbers that read back as $n is not symmetric, so the
            // nearest digits can miss it while the next digits up or down hit it (V8 picks those).
            $neighbour = self::nextDigits($text, 1);
            if ((float) $neighbour === $n) {
                $text = $neighbour;
                break;
            }
            $neighbour = self::nextDigits($text, -1);
            if ($neighbour !== null && (float) $neighbour === $n) {
                $text = $neighbour;
                break;
            }
        }
        [$mantissa, $exponent] = explode('e', $text);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');

        return [$digits === '' ? '0' : $digits, (int) $exponent];
    }

    /** The %e text with its last mantissa digit one up or down, or null when that leaves the form. */
    private static function nextDigits(string $text, int $step): ?string
    {
        [$mantissa, $exponent] = explode('e', $text);
        $digits = str_replace('.', '', $mantissa);
        // Add or take 1 at the last digit, with carry; the digits fit no PHP int at 17 places.
        $value = $digits;
        for ($i = strlen($value) - 1; $i >= 0; $i--) {
            $digit = (int) $value[$i] + $step;
            if ($digit >= 0 && $digit <= 9) {
                $value[$i] = (string) $digit;
                break;
            }
            $value[$i] = $step > 0 ? '0' : '9';
            if ($i === 0) {
                return null;
            }
        }
        if ($value[0] === '0') {
            return null;
        }

        return $value[0].(strlen($value) > 1 ? '.'.substr($value, 1) : '').'e'.$exponent;
    }

    /**
     * A property key: canonical array indices become PHP ints, as PHP does
     * for array keys; everything else stays a string.
     */
    public static function key(string $name): int|string
    {
        $length = strlen($name);
        if ($length > 0 && $length < 16 && ctype_digit($name) && ($name[0] !== '0' || $length === 1)) {
            return (int) $name;
        }

        return $name;
    }

    /** The property key of a number. */
    public static function numberKey(int|float $n): int|string
    {
        if (is_int($n)) {
            return $n >= 0 ? $n : (string) $n;
        }

        return self::key(self::numberToString($n));
    }

    public static function strictEquals(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }

        return $a === $b;
    }

    public static function sameValueZero(mixed $a, mixed $b): bool
    {
        if (is_float($a) && is_float($b) && is_nan($a) && is_nan($b)) {
            return true;
        }

        return self::strictEquals($a, $b);
    }

    public static function sameValue(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            if (is_nan((float) $a) || is_nan((float) $b)) {
                return is_nan((float) $a) && is_nan((float) $b);
            }

            return $a == $b && (fdiv(1, (float) $a) > 0) === (fdiv(1, (float) $b) > 0);
        }

        return $a === $b;
    }

    public static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    public static function toInt32(int|float $n): int
    {
        if (is_float($n)) {
            if (is_nan($n) || is_infinite($n)) {
                return 0;
            }
            $n = fmod(self::trunc($n), 4294967296.0);
            $n = (int) $n;
        }
        $n &= 0xFFFFFFFF;

        return $n >= 0x80000000 ? $n - 0x100000000 : $n;
    }

    public static function toUint32(int|float $n): int
    {
        return self::toInt32($n) & 0xFFFFFFFF;
    }

    public static function toIntegerOrInfinity(int|float $n): int|float
    {
        if (is_int($n)) {
            return $n;
        }
        if (is_nan($n)) {
            return 0;
        }
        if (is_infinite($n)) {
            return $n;
        }

        return self::normalizeFloat(self::trunc($n));
    }

    /**
     * Text from outside the program as a string of this runtime (WTF-8,
     * see Utf16): a byte that is not UTF-8 becomes U+FFFD.
     */
    public static function wellFormed(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** An integer clamped to a range; NaN becomes 0 first. PHP warns on (int) of a float out of range. */
    public static function clampInt(int|float $n, int $min, int $max): int
    {
        if (is_nan((float) $n)) {
            $n = 0;
        }

        return (int) max($min, min($max, $n));
    }

    /** A relative index as used by slice, at and friends, clamped to 0..length. */
    public static function relativeIndex(int|float $n, int $length): int
    {
        $n = self::toIntegerOrInfinity($n);
        if ($n < 0) {
            return (int) max(0, $length + $n);
        }

        return (int) min($n, $length);
    }

    public static function trunc(float $n): float
    {
        return $n < 0 ? ceil($n) : floor($n);
    }

    /**
     * A key that sorts by UTF-16 code units with strcmp. UTF-8 sorts by code
     * point; the two differ only for characters above U+FFFF, which UTF-16
     * puts before U+E000. The key moves them there.
     */
    public static function utf16SortKey(string $text): string
    {
        return Utf16::sortKey($text);
    }

    /**
     * The value of a string literal or template part from its raw source
     * text. The parser library reads \0 as a backslash and 0; this reads it
     * as U+0000. Used only when the raw text has a \0 escape.
     */
    public static function cookIfNeeded(string $value, string $raw): string
    {
        if (preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\0/', $raw) !== 1) {
            return $value;
        }

        return Utf16::normalize((string) preg_replace_callback('/\\\\(u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|u\{[0-9a-fA-F]+\}|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2}|\r\n|[\s\S])/u', static function (array $m): string {
            $escape = $m[1];

            return match (true) {
                strlen($escape) === 11 => (string) mb_chr(0x10000 + ((hexdec(substr($escape, 1, 4)) - 0xD800) << 10) + (hexdec(substr($escape, 7, 4)) - 0xDC00), 'UTF-8'),
                str_starts_with($escape, 'u{') => Utf16::chr((int) hexdec(substr($escape, 2, -1))),
                $escape[0] === 'u' && strlen($escape) === 5 => Utf16::chr((int) hexdec(substr($escape, 1))),
                $escape[0] === 'x' && strlen($escape) === 3 => Utf16::chr((int) hexdec(substr($escape, 1))),
                $escape === "\n", $escape === "\r", $escape === "\r\n", $escape === "\u{2028}", $escape === "\u{2029}" => '',
                default => match ($escape) {
                    '0' => "\0",
                    'n' => "\n",
                    't' => "\t",
                    'r' => "\r",
                    'b' => "\x08",
                    'f' => "\f",
                    'v' => "\x0B",
                    default => $escape,
                },
            };
        }, $raw));
    }

    /** The next double above a finite non-negative double. */
    public static function nextDouble(float $value): float
    {
        $bits = unpack('q', pack('d', $value))[1];

        return unpack('d', pack('q', $bits + 1))[1];
    }

    /** The binary exponent of a double as V8's Double::Exponent gives it: the power of 2 of its lowest mantissa bit. */
    public static function binaryExponent(float $value): int
    {
        $bits = unpack('q', pack('d', $value))[1];
        $biased = ($bits >> 52) & 0x7FF;

        return ($biased === 0 ? 1 : $biased) - 0x3FF - 52;
    }
}
