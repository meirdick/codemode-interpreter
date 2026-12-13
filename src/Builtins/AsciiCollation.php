<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Meter;

/**
 * localeCompare without the intl extension: the ICU root collation (which
 * the English locales use) for printable ASCII text (U+0020 to U+007E).
 * The order is the data of tools/intl/gen-collation.mjs (node 26, ICU 78.3).
 *
 * - Level 1 (base): the primary weight of each character; letters ignore
 *   case. With numeric, a run of digits is one weight: its value, without
 *   leading zeros.
 * - Level 3 (variant, the default): then lower case before upper case
 *   (upper first with caseFirst "upper"). For ASCII, "accent" is level 1
 *   and "case" is level 3.
 * - ignorePunctuation: the variable characters (space and punctuation) are
 *   ignored.
 *
 * The caller gives an unsupported fault for other text: it does not guess.
 */
final class AsciiCollation
{
    /** Printable ASCII in root order; characters in one group share a primary weight. */
    private const GROUPS = [' ', '_', '-', ',', ';', ':', '!', '?', '.', "'", '"', '(', ')', '[', ']', '{', '}', '@', '*', '/', '\\', '&', '#', '%', '`', '^', '+', '<', '=', '>', '|', '~', '$', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', 'aA', 'bB', 'cC', 'dD', 'eE', 'fF', 'gG', 'hH', 'iI', 'jJ', 'kK', 'lL', 'mM', 'nN', 'oO', 'pP', 'qQ', 'rR', 'sS', 'tT', 'uU', 'vV', 'wW', 'xX', 'yY', 'zZ'];

    /** The characters that ignorePunctuation ignores (ICU "variable": spaces and punctuation). */
    private const VARIABLE = ' !"#%&\'()*,-./:;?@[\\]_{}';

    /** @var array<string, int>|null character => primary weight */
    private static ?array $primary = null;

    /** True when the text is printable ASCII, the text this class orders. */
    public static function covers(string $text): bool
    {
        return preg_match('/^[\x20-\x7E]*$/D', $text) === 1;
    }

    /** Elements compared per meter charge. */
    private const CHARGE_EVERY = 1024;

    /** Bytes of work charged per element: each element costs PHP calls. */
    private const WORK_PER_ELEMENT = 32;

    /**
     * -1, 0 or 1. Both strings must be printable ASCII (see covers()). The
     * strings are read in place. With a meter, the loops count against the
     * time limit.
     */
    public static function compare(string $a, string $b, string $sensitivity = 'variant', bool $numeric = false, bool $ignorePunctuation = false, bool $upperFirst = false, ?Meter $meter = null): int
    {
        // Level 1: the primary weights, element by element.
        $posA = 0;
        $posB = 0;
        $elements = 0;
        while (true) {
            if ($meter !== null && ++$elements % self::CHARGE_EVERY === 0) {
                $meter->work(self::CHARGE_EVERY * self::WORK_PER_ELEMENT);
            }
            $elementA = self::element($a, $posA, $numeric, $ignorePunctuation);
            $elementB = self::element($b, $posB, $numeric, $ignorePunctuation);
            if ($elementA === null || $elementB === null) {
                if ($elementA !== $elementB) {
                    return $elementA === null ? -1 : 1;
                }

                break;
            }
            $order = self::comparePrimary($elementA[0], $elementB[0]);
            if ($order !== 0) {
                return $order;
            }
        }
        if ($sensitivity === 'base' || $sensitivity === 'accent') {
            return 0;
        }
        // Level 3: the case of each element (the primary weights are equal, so the counts are too).
        $posA = 0;
        $posB = 0;
        while (($elementA = self::element($a, $posA, $numeric, $ignorePunctuation)) !== null) {
            if ($meter !== null && ++$elements % self::CHARGE_EVERY === 0) {
                $meter->work(self::CHARGE_EVERY * self::WORK_PER_ELEMENT);
            }
            $elementB = self::element($b, $posB, $numeric, $ignorePunctuation);
            if ($elementB !== null && $elementA[1] !== $elementB[1]) {
                return ($elementA[1] < $elementB[1]) !== $upperFirst ? -1 : 1;
            }
        }

        return 0;
    }

    /**
     * The next collation element at a byte position: [primary, case],
     * where primary is a weight or, for a numeric digit run, [weight of "0",
     * digits without leading zeros]. Null at the end.
     *
     * @return array{0: int|array{0: int, 1: string}, 1: int}|null
     */
    private static function element(string $text, int &$pos, bool $numeric, bool $ignorePunctuation): ?array
    {
        if (self::$primary === null) {
            self::$primary = [];
            foreach (self::GROUPS as $weight => $group) {
                foreach (str_split($group) as $char) {
                    self::$primary[$char] = $weight;
                }
            }
        }
        $length = strlen($text);
        if ($ignorePunctuation) {
            $pos += strspn($text, self::VARIABLE, $pos);
        }
        if ($pos >= $length) {
            return null;
        }
        $char = $text[$pos];
        if ($numeric && ctype_digit($char)) {
            $run = strspn($text, '0123456789', $pos);
            $digits = ltrim(substr($text, $pos, $run), '0');
            $pos += $run;

            return [[self::$primary['0'], $digits], 0];
        }
        $pos++;

        return [self::$primary[$char], ctype_upper($char) ? 1 : 0];
    }

    /** @param  int|array{0: int, 1: string}  $a */
    private static function comparePrimary(int|array $a, int|array $b): int
    {
        if (is_array($a) && is_array($b)) {
            // Two numbers: the one with fewer digits is smaller, then digit by digit.
            return (strlen($a[1]) <=> strlen($b[1])) ?: (strcmp($a[1], $b[1]) <=> 0);
        }

        return (is_array($a) ? $a[0] : $a) <=> (is_array($b) ? $b[0] : $b);
    }
}
