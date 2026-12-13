<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\ErrorType;

/**
 * Translates JavaScript regular expression syntax to PCRE. It walks the
 * pattern and passes on only syntax it knows; PCRE-only syntax such as verbs,
 * inline options or possessive quantifiers is refused.
 *
 * JavaScript rules that PCRE does not have by default:
 * - \w, \d and \b are ASCII only, also with the u flag: the pattern runs in
 *   UTF mode, (*UTF), without Unicode properties for these classes.
 * - \s is the JavaScript list of white space, written out.
 * - With m, ^ and $ also match at \r, U+2028 and U+2029.
 * - A backreference to a group that did not match matches the empty text.
 * - Without u, i does not fold a non-ASCII letter to an ASCII one (the long
 *   s and the Kelvin sign), when the PCRE library has (?r) (PCRE2 10.43).
 *   With i, a pattern or subject with a character whose case class differs
 *   between PCRE and V8 is refused (CaselessGuard).
 * - Without u, an escaped letter that has no meaning is the letter itself
 *   (Annex B): \q is q. With u it is a SyntaxError. Letters with a PCRE
 *   meaning (\A, \z, \Z, \p without u, ...) are refused in a regexp
 *   literal, with advice. A pattern made at run time (new RegExp) follows
 *   JavaScript instead: the letter is the letter, and PCRE-only groups are
 *   a SyntaxError, so a program that catches the error sees what node sees.
 * - A hyphen next to a class escape in a class is a literal hyphen: [\w-.].
 */
final class RegExpTranslator
{
    /** JavaScript white space and line terminators, for a character class. */
    private const SPACE = '\t\n\x{b}\f\r \x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}';

    private const LINE_END = '\n\r\x{2028}\x{2029}';

    /**
     * Escaped letters that JavaScript reads as the letter itself (without u)
     * but PCRE reads as an anchor or class. A program that writes them most
     * likely means the PCRE meaning, so they are refused, not matched as letters.
     */
    private const PCRE_LETTERS = 'AzZGKhHRXNQEC';

    /** Long names of Unicode general categories, as JavaScript allows them. */
    private const CATEGORIES = [
        'Letter' => 'L', 'Cased_Letter' => 'L&', 'Uppercase_Letter' => 'Lu', 'Lowercase_Letter' => 'Ll', 'Titlecase_Letter' => 'Lt',
        'Modifier_Letter' => 'Lm', 'Other_Letter' => 'Lo', 'Mark' => 'M', 'Combining_Mark' => 'M', 'Nonspacing_Mark' => 'Mn',
        'Spacing_Mark' => 'Mc', 'Enclosing_Mark' => 'Me', 'Number' => 'N', 'Decimal_Number' => 'Nd', 'digit' => 'Nd',
        'Letter_Number' => 'Nl', 'Other_Number' => 'No', 'Punctuation' => 'P', 'punct' => 'P', 'Connector_Punctuation' => 'Pc',
        'Dash_Punctuation' => 'Pd', 'Open_Punctuation' => 'Ps', 'Close_Punctuation' => 'Pe', 'Initial_Punctuation' => 'Pi',
        'Final_Punctuation' => 'Pf', 'Other_Punctuation' => 'Po', 'Symbol' => 'S', 'Math_Symbol' => 'Sm', 'Currency_Symbol' => 'Sc',
        'Modifier_Symbol' => 'Sk', 'Other_Symbol' => 'So', 'Separator' => 'Z', 'Space_Separator' => 'Zs', 'Line_Separator' => 'Zl',
        'Paragraph_Separator' => 'Zp', 'Other' => 'C', 'Control' => 'Cc', 'cntrl' => 'Cc', 'Format' => 'Cf', 'Unassigned' => 'Cn',
        'Private_Use' => 'Co', 'Surrogate' => 'Cs',
    ];

    /** @var array<string, string> */
    private array $cache = [];

    private static ?bool $restrictCaseless = null;

    /** True while a pattern made at run time is translated: JavaScript rules, no refusal with advice. */
    private bool $runtime = false;

    /** The PCRE pattern for a JavaScript pattern and flags. */
    public function translate(string $pattern, string $flags, ?int $line = null, bool $runtime = false): string
    {
        $cacheKey = ($runtime ? 'r' : 'l').$flags.'/'.$pattern;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }
        $this->runtime = $runtime;
        try {
            return $this->cache[$cacheKey] = $this->translateNew($pattern, $flags, $line);
        } finally {
            $this->runtime = false;
        }
    }

    private function translateNew(string $pattern, string $flags, ?int $line): string
    {
        $this->checkFlags($pattern, $flags, $line);
        $unicode = str_contains($flags, 'u');
        $caseless = str_contains($flags, 'i');
        $start = '(*UTF)';
        if ($caseless && ! $unicode && self::restrictCaseless()) {
            $start .= '(?r)';
        }
        $body = $this->body($pattern, str_contains($flags, 's'), str_contains($flags, 'm'), $unicode, $line);
        $pcre = '/'.$start.$body.'/D'.($caseless ? 'i' : '');
        if (Pcre::compiles($pcre) === false) {
            throw $this->syntax($pattern, 'the pattern is not valid', $line);
        }

        return $pcre;
    }

    /** The fault for case-insensitive matching on a character whose case class differs in PCRE (CaselessGuard). */
    public static function caselessFault(int $code, ?int $line = null): ProgramFault
    {
        return ProgramFault::unsupported(sprintf('Case-insensitive matching of the character U+%04X', $code), $line);
    }

    /** True when the PCRE library has (?r): caseless matching that does not mix ASCII and non-ASCII. */
    public static function restrictCaseless(): bool
    {
        return self::$restrictCaseless ??= Pcre::compiles('/(*UTF)(?r)a/i');
    }

    private function checkFlags(string $pattern, string $flags, ?int $line): void
    {
        foreach (str_split($flags) as $index => $flag) {
            if ($flag === '') {
                continue;
            }
            if (strpos($flags, $flag) !== $index) {
                throw $this->syntax($pattern, '', $line, "Invalid flags supplied to RegExp constructor '{$flags}'");
            }
            match ($flag) {
                'd', 'g', 'i', 'm', 's', 'u', 'y' => null,
                'v' => throw ProgramFault::unsupported('The regular expression flag v', $line, 'Use the flags d, g, i, m, s, u and y.'),
                default => throw $this->syntax($pattern, '', $line, "Invalid flags supplied to RegExp constructor '{$flags}'"),
            };
        }
    }

    /** The number of capturing groups. */
    private function groupCount(string $pattern): int
    {
        $count = 0;
        $inClass = false;
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '\\') {
                $i++;
            } elseif ($inClass) {
                $inClass = $char !== ']';
            } elseif ($char === '[') {
                $inClass = true;
            } elseif ($char === '(' && (($pattern[$i + 1] ?? '') !== '?' || preg_match('/\G\(\?<[A-Za-z_$]/', $pattern, $m, 0, $i) === 1)) {
                $count++;
            }
        }

        return $count;
    }

    private function body(string $pattern, bool $dotAll, bool $multiline, bool $unicode, ?int $line): string
    {
        $groups = $this->groupCount($pattern);
        $out = '';
        $inClass = false;
        $classEscapeBefore = false;
        $quantified = false;
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            $wasQuantified = $quantified;
            $quantified = false;
            if ($char === '\\') {
                [$piece, $consumed, $classEscape] = $this->escape($pattern, $i, $inClass, $unicode, $groups, $line);
                $out .= $piece;
                $i += $consumed - 1;
                $classEscapeBefore = $classEscape;

                continue;
            }
            if ($inClass) {
                $hyphenAtClassEscape = $char === '-' && ($classEscapeBefore || preg_match('/\G-\\\\[dDwWsS]/', $pattern, $m, 0, $i) === 1);
                $out .= match (true) {
                    $hyphenAtClassEscape => '\-',
                    $char === '[' => '\[',
                    $char === '/' => '\/',
                    default => $char,
                };
                $inClass = $char !== ']';
                $classEscapeBefore = false;

                continue;
            }
            switch ($char) {
                case '[':
                    if (substr($pattern, $i, 3) === '[^]') {
                        $out .= '[\s\S]';
                        $i += 2;
                    } elseif (substr($pattern, $i, 2) === '[]') {
                        $out .= '(?!)';
                        $i += 1;
                    } else {
                        $inClass = true;
                        $classEscapeBefore = false;
                        $out .= '[';
                        if (($pattern[$i + 1] ?? '') === '^') {
                            $out .= '^';
                            $i++;
                        }
                    }
                    break;
                case '(':
                    $out .= $this->group($pattern, $i, $line);
                    break;
                case '.':
                    $out .= $dotAll ? '[\s\S]' : '[^'.self::LINE_END.']';
                    break;
                case '^':
                    $out .= $multiline ? '(?<![^'.self::LINE_END.'])' : '^';
                    break;
                case '$':
                    $out .= $multiline ? '(?![^'.self::LINE_END.'])' : '$';
                    break;
                case '/':
                    $out .= '\/';
                    break;
                case '*':
                case '+':
                case '?':
                    if ($wasQuantified && $char !== '?') {
                        throw $this->syntax($pattern, 'nothing to repeat', $line);
                    }
                    $out .= $char;
                    $quantified = ! $wasQuantified;
                    break;
                case '{':
                    if (preg_match('/\G\{\d+(,\d*)?\}/', $pattern, $m, 0, $i) === 1) {
                        if ($wasQuantified) {
                            throw $this->syntax($pattern, 'nothing to repeat', $line);
                        }
                        $out .= $m[0];
                        $i += strlen($m[0]) - 1;
                        $quantified = true;
                    } elseif ($unicode) {
                        throw $this->syntax($pattern, 'Lone quantifier brackets', $line);
                    } else {
                        $out .= '\{';
                    }
                    break;
                case '}':
                case ']':
                    if ($unicode) {
                        throw $this->syntax($pattern, 'Lone quantifier brackets', $line);
                    }
                    $out .= '\\'.$char;
                    break;
                default:
                    $out .= $char;
            }
        }
        if ($inClass) {
            throw $this->syntax($pattern, 'Unterminated character class', $line);
        }

        return $out;
    }

    private function group(string $pattern, int $i, ?int $line): string
    {
        $next = $pattern[$i + 1] ?? '';
        if ($next === '*') {
            if ($this->runtime) {
                throw $this->syntax($pattern, 'Nothing to repeat', $line);
            }

            throw ProgramFault::unsupported('The regular expression syntax (*', $line, 'Use the common JavaScript syntax.');
        }
        if ($next !== '?') {
            return '(';
        }
        $rest = substr($pattern, $i + 2, 40);
        if (preg_match('/^(:|=|!|<=|<!)/', $rest) === 1) {
            return '(';
        }
        if (preg_match('/^<[A-Za-z_][A-Za-z0-9_]{0,31}>/', $rest) === 1) {
            return '(';
        }
        if (preg_match('/^[ims]*(-[ims]+)?:/', $rest) === 1) {
            return '(';
        }

        if ($this->runtime) {
            throw $this->syntax($pattern, 'Invalid group', $line);
        }

        throw ProgramFault::unsupported('The regular expression group (?'.substr($rest, 0, 2), $line, 'Use (?:...), (?=...), (?!...), (?<=...), (?<!...) or (?<name>...).');
    }

    /** @return array{0: string, 1: int, 2: bool} the PCRE text, the number of pattern bytes used, and whether it is a class escape */
    private function escape(string $pattern, int $i, bool $inClass, bool $unicode, int $groups, ?int $line): array
    {
        $next = $pattern[$i + 1] ?? null;
        if ($next === null) {
            throw $this->syntax($pattern, '\\ at end of pattern', $line);
        }
        $rest = substr($pattern, $i + 1);
        if (ctype_digit($next) && $next !== '0') {
            preg_match('/^\d+/', $rest, $m);
            if (! $inClass && (int) $m[0] <= $groups) {
                // A group that did not match is the empty text in JavaScript.
                return ['(?:(?('.$m[0].')\g{'.$m[0].'}))', 1 + strlen($m[0]), false];
            }
            if ($unicode) {
                throw $this->syntax($pattern, 'Invalid escape', $line);
            }
            if (preg_match('/^(?:[0-3][0-7]{0,2}|[4-7][0-7]?)/', $rest, $octal) === 1) {
                return ['\x{'.dechex((int) octdec($octal[0])).'}', 1 + strlen($octal[0]), false];
            }

            return [$next, 2, false];
        }

        switch ($next) {
            case '0':
                if (! $unicode && preg_match('/^0[0-7]{1,2}/', $rest, $m) === 1) {
                    return ['\x{'.dechex((int) octdec($m[0])).'}', 1 + strlen($m[0]), false];
                }

                return ['\x{0}', 2, false];
            case 'd':
                return [$inClass ? '0-9' : '[0-9]', 2, true];
            case 'w':
                return [$inClass ? 'A-Za-z0-9_' : '[A-Za-z0-9_]', 2, true];
            case 'D':
            case 'W':
                return ['\\'.$next, 2, true];
            case 's':
                return [$inClass ? self::SPACE : '['.self::SPACE.']', 2, true];
            case 'S':
                return [$inClass ? '\S' : '[^'.self::SPACE.']', 2, true];
            case 'b':
                return [$inClass ? '\x{8}' : '\b', 2, false];
            case 'B':
                return ['\B', 2, false];
            case 'n':
            case 'r':
            case 't':
            case 'f':
                return ['\\'.$next, 2, false];
            case 'v':
                return ['\x{b}', 2, false];
            case 'c':
                if (preg_match('/^c[A-Za-z]/', $rest) === 1) {
                    return ['\x{'.dechex(ord($rest[1]) % 32).'}', 3, false];
                }
                if ($unicode) {
                    throw $this->syntax($pattern, 'Invalid unicode escape', $line);
                }

                return ['\\\\c', 2, false];
            case 'x':
                if (preg_match('/^x([0-9A-Fa-f]{2})/', $rest, $m) === 1) {
                    return ['\x{'.$m[1].'}', 4, false];
                }
                if ($unicode) {
                    throw $this->syntax($pattern, 'Invalid escape', $line);
                }

                return ['x', 2, false];
            case 'u':
                return $this->unicodeEscape($pattern, $rest, $unicode, $line);
            case 'k':
                if (preg_match('/^k<([A-Za-z_][A-Za-z0-9_]*)>/', $rest, $m) === 1 && ! $inClass) {
                    return ['(?:(?(<'.$m[1].'>)\k<'.$m[1].'>))', 1 + strlen($m[0]), false];
                }
                if ($unicode || str_contains($pattern, '(?<')) {
                    throw $this->syntax($pattern, 'Invalid named reference', $line);
                }

                return ['k', 2, false];
            case 'p':
            case 'P':
                if (! $unicode && $this->runtime) {
                    return [$next, 2, false];
                }
                if (! $unicode) {
                    throw ProgramFault::unsupported('The regular expression escape \\'.$next, $line, 'Use \\p{Name} with the u flag, for example \\p{L}.');
                }
                if (preg_match('/^[pP]\{(?:(General_Category|gc|Script|sc|Script_Extensions|scx)=)?([A-Za-z_]+)\}/', $rest, $m) === 1) {
                    $name = $m[2];
                    if ($m[1] === '' || $m[1] === 'General_Category' || $m[1] === 'gc') {
                        $name = self::CATEGORIES[$name] ?? $name;
                    }

                    return ['\\'.$next.'{'.$name.'}', 1 + strlen($m[0]), true];
                }

                throw $this->syntax($pattern, 'Invalid property name', $line);
        }
        if (str_contains(self::PCRE_LETTERS, $next) && ! $this->runtime) {
            throw ProgramFault::unsupported('The regular expression escape \\'.$next, $line, 'It means something else in JavaScript than in PCRE. Use the common JavaScript escapes such as \\d, \\w, \\s, \\b.');
        }
        if (ctype_alpha($next) || ord($next) >= 0x80) {
            if ($unicode) {
                throw $this->syntax($pattern, 'Invalid escape', $line);
            }
            if (ord($next) >= 0x80) {
                return ['', 1, false];
            }

            return [$next, 2, false];
        }

        return ['\\'.$next, 2, false];
    }

    /** @return array{0: string, 1: int, 2: bool} */
    private function unicodeEscape(string $pattern, string $rest, bool $unicode, ?int $line): array
    {
        if ($unicode && preg_match('/^u\{([0-9A-Fa-f]{1,6})\}/', $rest, $m) === 1) {
            return ['\x{'.$m[1].'}', 1 + strlen($m[0]), false];
        }
        if (preg_match('/^u([0-9A-Fa-f]{4})(?:\\\\u([0-9A-Fa-f]{4}))?/', $rest, $m) !== 1) {
            if ($unicode) {
                throw $this->syntax($pattern, 'Invalid Unicode escape', $line);
            }

            return ['u', 2, false];
        }
        $high = hexdec($m[1]);
        if (isset($m[2]) && $high >= 0xD800 && $high <= 0xDBFF) {
            $low = hexdec($m[2]);
            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                $code = 0x10000 + (($high - 0xD800) << 10) + ($low - 0xDC00);

                return ['\x{'.dechex($code).'}', 13, false];
            }
        }
        if ($high >= 0xD800 && $high <= 0xDFFF) {
            // Strings in this runtime hold no lone surrogates: the escape matches nothing.
            return ['(?!)', 6, false];
        }

        return ['\x{'.$m[1].'}', 6, false];
    }

    private function syntax(string $pattern, string $reason, ?int $line, ?string $whole = null): ProgramFault
    {
        $text = $whole ?? "Invalid regular expression: /{$pattern}/: {$reason}";

        return new ProgramFault(ErrorType::Syntax, "SyntaxError: {$text}", $line);
    }
}
