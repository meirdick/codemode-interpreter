<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

/**
 * JavaScript strings are UTF-16 (SPEC.md rule 13.8). This runtime keeps a
 * string as WTF-8: UTF-8 in which a lone surrogate is its own 3-byte
 * sequence (ED A0 80 to ED BF BF). A surrogate pair is always one 4-byte
 * character; normalize() joins a pair that two strings make when they are
 * joined. Indexes and lengths count UTF-16 code units.
 *
 * Three paths keep ASCII text fast:
 * - ASCII: a byte is a code unit.
 * - No character above U+FFFF: a character is a code unit (mbstring).
 * - Other text: its UTF-16BE bytes (2 bytes a unit), cached for the last
 *   string. The Meter reserves the bytes first.
 */
final class Utf16
{
    private const LONE = '/\xED[\xA0-\xBF][\x80-\xBF]/';

    /** The V8 cap of a string, in code units (2^29 - 24). The engine of the process runner has the same cap (rule 7.4). */
    public const MAX_LENGTH = 536_870_888;

    /** A text this long or longer keeps its kind and length in the cache below. */
    private const CACHE_FROM = 128;

    /** The text whose UTF-16BE bytes are in $binary. */
    private static ?string $binaryOf = null;

    private static string $binary = '';

    /** Meter::reserve of the run, called before the UTF-16BE bytes of a text are built. */
    public static ?\Closure $reserve = null;

    /** The last long text that kind() or length() looked at, with its kind and length. */
    private static ?string $kindOf = null;

    private static int $kind = 0;

    private static int $length = 0;

    public static function isAscii(string $text): bool
    {
        return self::kind($text) === 0;
    }

    /** True when the text has a character above U+FFFF: two code units. */
    public static function hasAstral(string $text): bool
    {
        return strpbrk($text, "\xF0\xF1\xF2\xF3\xF4") !== false;
    }

    /** True when the text has a lone surrogate. */
    public static function hasLone(string $text): bool
    {
        return str_contains($text, "\xED") && preg_match(self::LONE, $text) === 1;
    }

    /** 0: ASCII. 1: no character above U+FFFF and no lone surrogate (mbstring counts code units). 2: other text. */
    public static function kind(string $text): int
    {
        if (! isset($text[self::CACHE_FROM - 1])) {
            return self::kindOf($text);
        }
        // PHP compares the same string by pointer first, so a loop over one long text is O(1) here.
        if ($text !== self::$kindOf) {
            self::remember($text);
        }

        return self::$kind;
    }

    public static function length(string $text): int
    {
        if (! isset($text[self::CACHE_FROM - 1])) {
            return self::lengthOf($text, self::kindOf($text));
        }
        if ($text !== self::$kindOf) {
            self::remember($text);
        }

        return self::$length;
    }

    private static function remember(string $text): void
    {
        self::$kindOf = $text;
        self::$kind = self::kindOf($text);
        self::$length = self::lengthOf($text, self::$kind);
    }

    private static function kindOf(string $text): int
    {
        if (preg_match('/[\x80-\xFF]/', $text) !== 1) {
            return 0;
        }

        return strpbrk($text, "\xF0\xF1\xF2\xF3\xF4") === false && ! self::hasLone($text) ? 1 : 2;
    }

    private static function lengthOf(string $text, int $kind): int
    {
        if ($kind === 0) {
            return strlen($text);
        }
        if ($kind === 1) {
            return mb_strlen($text, 'UTF-8');
        }

        return strlen($text) - (int) preg_match_all('/[\x80-\xBF]/', $text) + (int) preg_match_all('/[\xF0-\xF4]/', $text);
    }

    /** The code unit at an index, or null. */
    public static function unitAt(string $text, int $index): ?int
    {
        if ($index < 0) {
            return null;
        }
        if (! isset($text[$index]) && $index >= strlen($text)) {
            return null;
        }
        $kind = self::kind($text);
        if ($kind === 0) {
            return ord($text[$index]);
        }
        if ($kind === 1) {
            $char = mb_substr($text, $index, 1, 'UTF-8');

            return $char === '' ? null : self::codePoint($char);
        }

        $binary = self::binary($text);
        if (! isset($binary[2 * $index + 1])) {
            return null;
        }

        return (ord($binary[2 * $index]) << 8) | ord($binary[2 * $index + 1]);
    }

    /** The code point at an index (a pair gives the whole character), or null. */
    public static function codePointAt(string $text, int $index): ?int
    {
        $unit = self::unitAt($text, $index);
        if ($unit === null || $unit < 0xD800 || $unit > 0xDBFF) {
            return $unit;
        }
        $next = self::unitAt($text, $index + 1);
        if ($next === null || $next < 0xDC00 || $next > 0xDFFF) {
            return $unit;
        }

        return 0x10000 + (($unit - 0xD800) << 10) + ($next - 0xDC00);
    }

    /** The code units from $start to $end (exclusive), as a string. */
    public static function substring(string $text, int $start, int $end): string
    {
        if ($start < 0) {
            $start = 0;
        }
        if ($end <= $start) {
            return '';
        }
        $kind = self::kind($text);
        if ($kind === 0) {
            return substr($text, $start, $end - $start);
        }
        if ($kind === 1) {
            return mb_substr($text, $start, $end - $start, 'UTF-8');
        }

        return self::fromBinary(substr(self::binary($text), 2 * $start, 2 * ($end - $start)));
    }

    /** One code unit as a string ('' outside the text). */
    public static function charAt(string $text, int $index): string
    {
        if ($index < 0) {
            return '';
        }
        if (self::isAscii($text)) {
            return $text[$index] ?? '';
        }

        return self::substring($text, $index, $index + 1);
    }

    /** The byte offset of a code unit index. An index inside a pair gives the offset after the pair. */
    public static function byteOffset(string $text, int $index): int
    {
        if ($index <= 0) {
            return 0;
        }
        $kind = self::kind($text);
        if ($kind === 0) {
            return min($index, strlen($text));
        }
        if ($kind === 1) {
            return strlen(mb_substr($text, 0, $index, 'UTF-8'));
        }
        $bytes = 0;
        $units = 0;
        $length = strlen($text);
        while ($bytes < $length && $units < $index) {
            $byte = ord($text[$bytes]);
            $size = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));
            $units += $size === 4 ? 2 : 1;
            $bytes += $size;
        }

        return $bytes;
    }

    /** The code unit index of a byte offset (at a character boundary). */
    public static function index(string $text, int $byteOffset): int
    {
        if ($byteOffset <= 0) {
            return 0;
        }
        if (self::kind($text) === 0) {
            return min($byteOffset, strlen($text));
        }

        return self::length(substr($text, 0, $byteOffset));
    }

    /** The index of the first $search at or after $from, or -1. */
    public static function indexOf(string $text, string $search, int $from = 0): int
    {
        $length = self::length($text);
        if ($from < 0) {
            $from = 0;
        }
        if ($search === '') {
            return min($from, $length);
        }
        if ($from >= $length) {
            return -1;
        }
        if (self::isAscii($text)) {
            $found = strpos($text, $search, $from);

            return $found === false ? -1 : $found;
        }
        if (self::hasLone($search) || self::hasLone($text)) {
            return self::binaryIndexOf(self::binary($text), self::binary($search), $from);
        }
        $found = strpos($text, $search, self::byteOffset($text, $from));

        return $found === false ? -1 : self::index($text, $found);
    }

    /** The index of the last $search at or before $from, or -1. */
    public static function lastIndexOf(string $text, string $search, int $from): int
    {
        $length = self::length($text);
        $searchLength = self::length($search);
        $from = min(max(0, $from), $length - $searchLength);
        if ($from < 0) {
            return -1;
        }
        if (self::isAscii($text)) {
            $found = strrpos(substr($text, 0, $from + strlen($search)), $search);

            return $found === false ? -1 : $found;
        }
        $needle = self::binary($search);
        $haystack = substr(self::binary($text), 0, 2 * ($from + $searchLength));
        while (($found = strrpos($haystack, $needle)) !== false) {
            if ($found % 2 === 0) {
                return intdiv($found, 2);
            }
            $haystack = substr($haystack, 0, $found + strlen($needle) - 1);
        }

        return -1;
    }

    /**
     * The code units of the text, each as a string ("".split("")).
     *
     * @return list<string>
     */
    public static function unitStrings(string $text): array
    {
        $kind = self::kind($text);
        if ($kind === 0) {
            return str_split($text);
        }
        if ($kind === 1) {
            return mb_str_split($text, 1, 'UTF-8');
        }
        $out = [];
        foreach (self::units($text) as $unit) {
            $out[] = self::chr($unit);
        }

        return $out;
    }

    /**
     * The characters of the text by code point, as iteration gives them: a
     * pair is one item, a lone surrogate is one item.
     *
     * @return list<string>
     */
    public static function codePoints(string $text): array
    {
        if ($text === '') {
            return [];
        }

        return self::isAscii($text) ? str_split($text) : mb_str_split($text, 1, 'UTF-8');
    }

    /**
     * The code units of the text.
     *
     * @return list<int>
     */
    public static function units(string $text): array
    {
        $binary = self::binary($text);

        return $binary === '' ? [] : array_values(unpack('n*', $binary));
    }

    /**
     * A string from code units. A pair becomes one character; a lone
     * surrogate stays one.
     *
     * @param  list<int>  $units
     */
    public static function fromUnits(array $units): string
    {
        if ($units === []) {
            return '';
        }

        return self::fromBinary(pack('n*', ...$units));
    }

    /** A string from UTF-16BE bytes. A pair becomes one character; a lone surrogate stays one. */
    private static function fromBinary(string $binary): string
    {
        if ($binary === '') {
            return '';
        }
        if (preg_match('/\A(?:[^\xD8-\xDF][\x00-\xFF]|[\xD8-\xDB][\x00-\xFF][\xDC-\xDF][\x00-\xFF])*+\z/s', $binary) === 1) {
            return (string) mb_convert_encoding($binary, 'UTF-8', 'UTF-16BE');
        }
        // A cut pair at an end is the common case: convert the middle at once.
        $head = '';
        $tail = '';
        $first = ord($binary[0]);
        if ($first >= 0xDC && $first <= 0xDF) {
            $head = self::chr(($first << 8) | ord($binary[1]));
            $binary = substr($binary, 2);
        }
        $last = strlen($binary) >= 2 ? ord($binary[-2]) : 0;
        if ($last >= 0xD8 && $last <= 0xDB) {
            $tail = self::chr(($last << 8) | ord($binary[-1]));
            $binary = substr($binary, 0, -2);
        }
        if (preg_match('/\A(?:[^\xD8-\xDF][\x00-\xFF]|[\xD8-\xDB][\x00-\xFF][\xDC-\xDF][\x00-\xFF])*+\z/s', $binary) === 1) {
            return $head.mb_convert_encoding($binary, 'UTF-8', 'UTF-16BE').$tail;
        }
        $units = $binary === '' ? [] : array_values(unpack('n*', $binary));
        $text = $head;
        $count = count($units);
        for ($i = 0; $i < $count; $i++) {
            $unit = $units[$i];
            if ($unit >= 0xD800 && $unit <= 0xDBFF && isset($units[$i + 1]) && $units[$i + 1] >= 0xDC00 && $units[$i + 1] <= 0xDFFF) {
                $text .= self::chr(0x10000 + (($unit - 0xD800) << 10) + ($units[++$i] - 0xDC00));
            } else {
                $text .= self::chr($unit);
            }
        }

        return $text.$tail;
    }

    /** WTF-8 of one code point; a surrogate gives its own 3-byte sequence. */
    public static function chr(int $code): string
    {
        if ($code < 0x80) {
            return chr($code);
        }
        if ($code < 0x800) {
            return chr(0xC0 | ($code >> 6)).chr(0x80 | ($code & 0x3F));
        }
        if ($code < 0x10000) {
            return chr(0xE0 | ($code >> 12)).chr(0x80 | (($code >> 6) & 0x3F)).chr(0x80 | ($code & 0x3F));
        }

        return chr(0xF0 | ($code >> 18)).chr(0x80 | (($code >> 12) & 0x3F)).chr(0x80 | (($code >> 6) & 0x3F)).chr(0x80 | ($code & 0x3F));
    }

    /** The code point of one WTF-8 character. */
    public static function codePoint(string $char): int
    {
        $byte = ord($char[0]);
        if ($byte < 0x80) {
            return $byte;
        }
        if ($byte < 0xE0) {
            return (($byte & 0x1F) << 6) | (ord($char[1]) & 0x3F);
        }
        if ($byte < 0xF0) {
            return (($byte & 0x0F) << 12) | ((ord($char[1]) & 0x3F) << 6) | (ord($char[2]) & 0x3F);
        }

        return (($byte & 0x07) << 18) | ((ord($char[1]) & 0x3F) << 12) | ((ord($char[2]) & 0x3F) << 6) | (ord($char[3]) & 0x3F);
    }

    /** Joins a lone high surrogate and a lone low surrogate that stand next to each other into one character. */
    public static function normalize(string $text): string
    {
        if (! str_contains($text, "\xED")) {
            return $text;
        }

        return (string) preg_replace_callback('/\xED([\xA0-\xAF])([\x80-\xBF])\xED([\xB0-\xBF])([\x80-\xBF])/', static function (array $m): string {
            $high = 0xD000 | ((ord($m[1]) & 0x3F) << 6) | (ord($m[2]) & 0x3F);
            $low = 0xD000 | ((ord($m[3]) & 0x3F) << 6) | (ord($m[4]) & 0x3F);

            return self::chr(0x10000 + (($high - 0xD800) << 10) + ($low - 0xDC00));
        }, $text);
    }

    /** $left.$right as JavaScript joins two strings: a high and a low surrogate at the seam make one character. */
    public static function concat(string $left, string $right): string
    {
        if ($right !== '' && $right[0] === "\xED" && strlen($left) >= 3 && $left[-3] === "\xED") {
            return self::normalize($left.$right);
        }

        return $left.$right;
    }

    /** A text for the host: a lone surrogate becomes U+FFFD (rule 5.6). */
    public static function toHost(string $text): string
    {
        if (! str_contains($text, "\xED")) {
            return $text;
        }

        return (string) preg_replace(self::LONE, "\u{FFFD}", $text);
    }

    /** JSON text for the host: an escape \udXXX that JSON.stringify writes for a lone surrogate becomes U+FFFD (rule 5.6). */
    public static function jsonToHost(string $json): string
    {
        if (! str_contains($json, '\\ud') && ! str_contains($json, '\\uD')) {
            return self::toHost($json);
        }

        return self::toHost((string) preg_replace_callback('/\\\\(\\\\|u[dD][89a-fA-F][0-9a-fA-F]{2})/', static fn (array $m): string => $m[1] === '\\' ? '\\\\' : "\u{FFFD}", $json));
    }

    /**
     * Applies a function of valid UTF-8 text to each part between lone
     * surrogates, which stay as they are.
     *
     * @param  \Closure(string): string  $map
     */
    public static function mapValid(string $text, \Closure $map): string
    {
        if (! self::hasLone($text)) {
            return $map($text);
        }
        $out = '';
        foreach (preg_split('/(\xED[\xA0-\xBF][\x80-\xBF])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $index => $part) {
            $out .= $index % 2 === 1 ? $part : ($part === '' ? '' : $map($part));
        }

        return self::normalize($out);
    }

    /**
     * A key that sorts by UTF-16 code units with strcmp: a character above
     * U+FFFF becomes its two surrogates (CESU-8), which sort before U+E000.
     */
    public static function sortKey(string $text): string
    {
        if (! self::hasAstral($text)) {
            return $text;
        }

        return (string) preg_replace_callback('/[\xF0-\xF4][\x80-\xBF]{3}/', static function (array $m): string {
            $code = self::codePoint($m[0]) - 0x10000;

            return self::chr(0xD800 + ($code >> 10)).self::chr(0xDC00 + ($code & 0x3FF));
        }, $text);
    }

    /** UTF-16BE bytes of the text, lone surrogates included. Cached for the last text. */
    private static function binary(string $text): string
    {
        if ($text === self::$binaryOf) {
            return self::$binary;
        }
        if (self::$reserve !== null && strlen($text) > 4096) {
            (self::$reserve)(2 * strlen($text));
        }
        if (! self::hasLone($text)) {
            $binary = (string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
        } else {
            $binary = '';
            foreach (preg_split('/(\xED[\xA0-\xBF][\x80-\xBF])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                $binary .= strlen($part) === 3 && preg_match(self::LONE, $part) === 1
                    ? pack('n', self::codePoint($part))
                    : (string) mb_convert_encoding($part, 'UTF-16BE', 'UTF-8');
            }
        }
        self::$binaryOf = $text;

        return self::$binary = $binary;
    }

    private static function binaryIndexOf(string $haystack, string $needle, int $from): int
    {
        $offset = 2 * $from;
        while (($found = strpos($haystack, $needle, $offset)) !== false) {
            if ($found % 2 === 0) {
                return intdiv($found, 2);
            }
            $offset = $found + 1;
        }

        return -1;
    }

    /** Forget the cached code units (end of a run). */
    public static function reset(): void
    {
        self::$binaryOf = null;
        self::$binary = '';
        self::$reserve = null;
        self::$kindOf = null;
        self::$kind = 0;
        self::$length = 0;
    }
}
