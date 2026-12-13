<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

/**
 * Refuses case-insensitive matching where PCRE and V8 put different
 * characters in one case class (SPEC.md rule 1.4: the reference outcome or
 * unsupported). Without the u flag JavaScript compares the upper case of
 * each character and never maps a non-ASCII character to an ASCII one; with
 * u it uses simple case folding. PCRE uses its own case sets, of an older
 * Unicode version. Examples: /ω/i and the Ohm sign U+2126, /ß/i and U+1E9E,
 * /s/i and U+017F on PCRE2 before 10.43 (no (?r)), /\W/iu and U+017F.
 *
 * PAIRS come from a test of every pair of characters that a case mapping
 * relates: node 26 against this runtime on PCRE2 10.44 (PHP 8.6) and 10.40
 * (PHP 8.2). A pair differs when one engine matches the two characters
 * case-insensitively and the other does not. A pattern that names one
 * character of a pair (as a literal, an escape, inside a class range or
 * through \w) and not the other cannot run on a subject with the other one.
 * A pattern with a backreference cannot run on a subject with both. See
 * README.md, "Strings", for the method.
 */
final class CaselessGuard
{
    /** Pairs that differ without the u flag, on any PCRE2. */
    private const NON_UNICODE = [
        [0xC5, 0x212B], [0xDF, 0x1E9E], [0xE5, 0x212B], [0x19B, 0xA7DC], [0x264, 0xA7CB], [0x398, 0x3F4], [0x3A9, 0x2126],
        [0x3B8, 0x3F4], [0x3C9, 0x2126], [0x3D1, 0x3F4], [0x1C89, 0x1C8A], [0x1FB3, 0x1FBC], [0x1FC3, 0x1FCC], [0x1FF3, 0x1FFC],
        [0xA7CC, 0xA7CD], [0xA7CE, 0xA7CF], [0xA7D2, 0xA7D3], [0xA7D4, 0xA7D5], [0xA7DA, 0xA7DB],
    ];

    /** Pairs that differ without the u flag on a PCRE2 without (?r) (before 10.43). */
    private const NON_UNICODE_OLD = [[0x4B, 0x212A], [0x6B, 0x212A], [0x53, 0x17F], [0x73, 0x17F]];

    /** Pairs that differ with the u flag. */
    private const UNICODE = [
        [0x19B, 0xA7DC], [0x264, 0xA7CB], [0x390, 0x1FD3], [0x3B0, 0x1FE3], [0x1C89, 0x1C8A], [0xA7CC, 0xA7CD], [0xA7CE, 0xA7CF],
        [0xA7D2, 0xA7D3], [0xA7D4, 0xA7D5], [0xA7DA, 0xA7DB], [0xFB05, 0xFB06],
    ];

    /** @var array<string, array{0: list<int>, 1: list<int>}> danger characters and pair characters per pattern */
    private static array $cache = [];

    /** @return list<array{int, int}> */
    private static function pairs(bool $unicode, bool $restrict): array
    {
        if ($unicode) {
            $pairs = self::UNICODE;
            // 10D50-10D65 / 10D70-10D85 (Garay) and 16EA0-16EB8 / 16EBB-16ED3 (Beria Erfe): newer than PCRE's Unicode.
            for ($i = 0; $i <= 0x15; $i++) {
                $pairs[] = [0x10D50 + $i, 0x10D70 + $i];
            }
            for ($i = 0; $i <= 0x18; $i++) {
                $pairs[] = [0x16EA0 + $i, 0x16EBB + $i];
            }

            return $pairs;
        }
        $pairs = self::NON_UNICODE;
        // Greek letters with the iota subscript: 1F80-1F87 / 1F88-1F8F, 1F90-1F97 / 1F98-1F9F, 1FA0-1FA7 / 1FA8-1FAF.
        foreach ([0x1F80, 0x1F90, 0x1FA0] as $base) {
            for ($i = 0; $i < 8; $i++) {
                $pairs[] = [$base + $i, $base + 8 + $i];
            }
        }

        return $restrict ? $pairs : [...$pairs, ...self::NON_UNICODE_OLD];
    }

    /**
     * The first character of the subject that this pattern cannot match
     * case-insensitively as node does, or null.
     */
    public static function inSubject(string $pattern, bool $unicode, bool $restrict, string $subject): ?int
    {
        $key = ($unicode ? 'u' : 'n').($restrict ? 'r' : '').'/'.$pattern;
        [$danger, $both] = self::$cache[$key] ??= self::analyse($pattern, $unicode, $restrict);
        if ($danger === [] && $both === []) {
            return null;
        }
        if ($danger !== [] && preg_match('/['.self::chars($danger).']/u', $subject, $m) === 1) {
            return mb_ord($m[0], 'UTF-8');
        }
        foreach ($both as [$a, $b]) {
            if (str_contains($subject, mb_chr($a, 'UTF-8')) && str_contains($subject, mb_chr($b, 'UTF-8'))) {
                return $b;
            }
        }

        return null;
    }

    /** @return array{0: list<int>, 1: list<array{int, int}>} */
    private static function analyse(string $pattern, bool $unicode, bool $restrict): array
    {
        [$atoms, $negatedWord, $backReference] = self::scan($pattern, $unicode);
        $pairs = self::pairs($unicode, $restrict);
        $danger = [];
        // Per atom (a character, a class or a class escape): an atom that holds one character of a pair
        // and not the other gives a different answer for the other one.
        foreach ($atoms as $ranges) {
            $covers = static function (int $code) use ($ranges): bool {
                foreach ($ranges as [$from, $to]) {
                    if ($code >= $from && $code <= $to) {
                        return true;
                    }
                }

                return false;
            };
            foreach ($pairs as [$a, $b]) {
                $hasA = $covers($a);
                if ($hasA !== $covers($b)) {
                    $danger[$hasA ? $b : $a] = true;
                }
            }
        }
        if ($unicode && $negatedWord) {
            // \W, \b and \B with iu differ on the long s and the Kelvin sign.
            $danger[0x17F] = true;
            $danger[0x212A] = true;
        }
        // A backreference compares two parts of the subject; PCRE does it without (?r).
        $both = $backReference ? ($unicode ? $pairs : [...$pairs, ...self::NON_UNICODE_OLD]) : [];

        return [array_keys($danger), $both];
    }

    /**
     * The atoms of a pattern, each as the ranges of code points that it
     * names, and whether it has \W, \b or \B (with u) and a backreference.
     *
     * @return array{0: list<list<array{int, int}>>, 1: bool, 2: bool}
     */
    private static function scan(string $pattern, bool $unicode): array
    {
        preg_match_all('/\\\\u\{([0-9a-fA-F]+)\}|\\\\u([0-9a-fA-F]{4})|\\\\x([0-9a-fA-F]{2})|\\\\(.)|(.)/su', $pattern, $found, PREG_SET_ORDER);
        $list = [];
        foreach ($found as $atom) {
            $code = match (true) {
                ($atom[1] ?? '') !== '' && $unicode => (int) hexdec($atom[1]),
                ($atom[2] ?? '') !== '' => (int) hexdec($atom[2]),
                ($atom[3] ?? '') !== '' => (int) hexdec($atom[3]),
                ($atom[5] ?? '') !== '' => mb_ord($atom[5], 'UTF-8'),
                ($atom[4] ?? '') !== '' && preg_match('/^[^0-9A-Za-z]$/', $atom[4]) === 1 => ord($atom[4]),
                default => null,
            };
            $last = count($list) - 1;
            if ($unicode && is_int($code) && $code >= 0xDC00 && $code <= 0xDFFF && $last >= 0 && is_int($list[$last][0]) && $list[$last][0] >= 0xD800 && $list[$last][0] <= 0xDBFF) {
                $list[$last] = [0x10000 + (($list[$last][0] - 0xD800) << 10) + ($code - 0xDC00), $atom[0], ''];

                continue;
            }
            $list[] = [$code, $atom[0], $atom[4] ?? ''];
        }
        $word = [[0x41, 0x5A], [0x61, 0x7A]];
        $atoms = [];
        $class = null;
        $negatedWord = false;
        $backReference = false;
        $count = count($list);
        for ($index = 0; $index < $count; $index++) {
            [$code, $text, $escaped] = $list[$index];
            if ($class === null && $text === '[') {
                $class = [];
                if (($list[$index + 1][1] ?? '') === '^') {
                    $index++;
                }

                continue;
            }
            if ($class !== null && $text === ']') {
                $atoms[] = $class;
                $class = null;

                continue;
            }
            $isWord = in_array($escaped, ['w', 'W', 'b', 'B'], true);
            if ($isWord) {
                $negatedWord = $negatedWord || $escaped !== 'w' || ($class !== null && ($list[$index - 1][1] ?? '') !== '[');
            }
            if ($class === null) {
                if ($escaped !== '' && (preg_match('/^[1-9]$/', $escaped) === 1 || $escaped === 'k')) {
                    $backReference = true;
                }
                if ($isWord) {
                    $atoms[] = $word;
                } elseif (is_int($code)) {
                    $atoms[] = [[$code, $code]];
                }

                continue;
            }
            if ($isWord) {
                array_push($class, ...$word);
            } elseif (is_int($code) && ($list[$index + 1][1] ?? '') === '-' && isset($list[$index + 2]) && is_int($list[$index + 2][0]) && $list[$index + 2][1] !== ']') {
                $class[] = [$code, $list[$index + 2][0]];
                $index += 2;
            } elseif (is_int($code)) {
                $class[] = [$code, $code];
            }
        }
        if ($class !== null) {
            $atoms[] = $class;
        }

        return [$atoms, $negatedWord, $backReference];
    }

    /** @param  list<int>  $codes */
    private static function chars(array $codes): string
    {
        return implode('', array_map(static fn (int $code): string => sprintf('\x{%x}', $code), $codes));
    }
}
