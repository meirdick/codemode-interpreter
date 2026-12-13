<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Meter;

/**
 * Date.parse as V8 (node) does it: a port of V8's DateParser
 * (src/date/dateparser-inl.h). ECMAScript defines only the ISO format; for
 * other text the result is engine-defined, and this runtime follows V8.
 *
 * First the ES5 ISO form: [+-yy]yyyy[-MM[-DD]][THH:mm[:ss[.sss]][Z|+-hh:mm]].
 * A date-only form is UTC, a date-time form without an offset is local
 * time (UTC in this runtime). Text after a date without "T" goes on to the
 * legacy parser: numbers (y/m/d or m/d/y), clock times, month names,
 * AM/PM, UT/UTC/GMT/Z and the US zone names, +hhmm offsets; text in
 * parentheses and other signs are skipped; an unknown word after a number
 * makes the date invalid.
 *
 * The caller charges the work for the length of the text.
 */
final class DateParser
{
    private const NONE = PHP_INT_MAX;

    private const MAX_SIGNIFICANT_DIGITS = 9;

    /** Keyword prefix (3 letters, lower case) => [type, value]. Only month names may be longer than 3 letters. */
    private const KEYWORDS = [
        'jan' => ['month', 1], 'feb' => ['month', 2], 'mar' => ['month', 3], 'apr' => ['month', 4], 'may' => ['month', 5], 'jun' => ['month', 6],
        'jul' => ['month', 7], 'aug' => ['month', 8], 'sep' => ['month', 9], 'oct' => ['month', 10], 'nov' => ['month', 11], 'dec' => ['month', 12],
        'am' => ['ampm', 0], 'pm' => ['ampm', 12],
        'ut' => ['zone', 0], 'utc' => ['zone', 0], 'z' => ['zone', 0], 'gmt' => ['zone', 0],
        'cdt' => ['zone', -5], 'cst' => ['zone', -6], 'edt' => ['zone', -4], 'est' => ['zone', -5],
        'mdt' => ['zone', -6], 'mst' => ['zone', -7], 'pdt' => ['zone', -7], 'pst' => ['zone', -8],
        't' => ['separator', 0],
    ];

    /** The text, read in place (UTF-8): no copy of program-sized data is made. */
    private string $text;

    /** Byte position of the next character. */
    private int $pos = 0;

    /** Byte position up to which the scan was charged to the meter. */
    private int $charged = 0;

    /** Bytes of work charged per byte scanned: the scan does PHP work per character. */
    private const WORK_PER_BYTE = 8;

    /** Charge the meter every this many bytes inside one token. */
    private const CHARGE_EVERY = 4096;

    /** @var array<string, mixed> the next token */
    private array $next;

    /** @var list<int> */
    private array $day = [];

    private int $namedMonth = self::NONE;

    private bool $isoDate = false;

    /** @var list<int> */
    private array $time = [];

    private int $hourOffset = self::NONE;

    private int $zoneSign = self::NONE;

    private int $zoneHour = self::NONE;

    private int $zoneMinute = self::NONE;

    private function __construct(string $text, private readonly ?Meter $meter)
    {
        $this->text = $text;
        $this->next = $this->scan();
    }

    /**
     * The fields of a date: [year, month (0-based), day, hour, minute,
     * second, ms, UTC offset in seconds or null for local time], or null
     * when V8 gives NaN.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int|null}|null
     */
    public static function fields(string $text, ?Meter $meter = null): ?array
    {
        return (new self($text, $meter))->parse();
    }

    /**
     * Charge the bytes scanned since the last charge to the meter, so that
     * a long text counts against the time limit while it is parsed.
     */
    private function charge(): void
    {
        if ($this->meter !== null && $this->pos > $this->charged) {
            $this->meter->work(($this->pos - $this->charged) * self::WORK_PER_BYTE);
            $this->charged = $this->pos;
        }
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int|null}|null */
    private function parse(): ?array
    {
        $token = $this->es5();
        if ($token['tag'] === 'invalid') {
            return null;
        }
        $hasReadNumber = $this->day !== [];
        for (; $token['tag'] !== 'end'; $token = $this->nextToken()) {
            if ($token['tag'] === 'number') {
                $hasReadNumber = true;
                $n = $token['value'];
                if ($this->skipSymbol(':')) {
                    if ($this->skipSymbol(':')) {
                        // n + "::"
                        if ($this->time !== []) {
                            return null;
                        }
                        $this->time[] = $n;
                        $this->time[] = 0;
                    } else {
                        // n + ":"
                        if (! $this->timeAdd($n)) {
                            return null;
                        }
                        if ($this->peekIsSymbol('.')) {
                            $this->nextToken();
                        }
                    }
                } elseif ($this->skipSymbol('.') && $this->timeExpecting($n)) {
                    $this->timeAdd($n);
                    if ($this->next['tag'] !== 'number') {
                        return null;
                    }
                    // As in V8, a full time ignores the extra field.
                    $this->timeAddFinal(self::milliseconds($this->nextToken()));
                } elseif ($this->zoneExpecting($n)) {
                    $this->zoneMinute = $n;
                } elseif ($this->timeExpecting($n)) {
                    $this->timeAddFinal($n);
                    // Require end, white space, "Z", "+" or "-" right after the time.
                    $peek = $this->next;
                    if ($peek['tag'] !== 'end' && $peek['tag'] !== 'space' && ! self::isKeywordZ($peek) && ! self::isSign($peek)) {
                        return null;
                    }
                } else {
                    if (count($this->day) >= 3) {
                        return null;
                    }
                    $this->day[] = $n;
                    $this->skipSymbol('-');
                }
            } elseif ($token['tag'] === 'keyword') {
                if ($token['type'] === 'ampm' && $this->time !== []) {
                    $this->hourOffset = $token['value'];
                } elseif ($token['type'] === 'month') {
                    $this->namedMonth = $token['value'];
                    $this->skipSymbol('-');
                } elseif ($token['type'] === 'zone' && $hasReadNumber) {
                    $this->zoneSet($token['value']);
                } else {
                    // An unknown word is not allowed after a number, nor right before one.
                    if ($hasReadNumber || $this->next['tag'] === 'number') {
                        return null;
                    }
                }
            } elseif (self::isSign($token) && (($this->zoneHour === 0 && $this->zoneMinute === 0) || $this->time !== [])) {
                // A UTC offset, only after UTC or a time.
                $this->zoneSign = $token['value'] === '-' ? -1 : 1;
                $n = 0;
                $length = 0;
                if ($this->next['tag'] === 'number') {
                    $number = $this->nextToken();
                    $length = $number['length'];
                    $n = $number['value'];
                }
                $hasReadNumber = true;
                if ($this->peekIsSymbol(':')) {
                    $this->zoneHour = $n;
                    $this->zoneMinute = self::NONE;
                } elseif ($length === 1 || $length === 2) {
                    $this->zoneHour = $n;
                    $this->zoneMinute = 0;
                } elseif ($length === 3 || $length === 4) {
                    $this->zoneHour = intdiv($n, 100);
                    $this->zoneMinute = $n % 100;
                } else {
                    return null;
                }
            } elseif ((self::isSign($token) || ($token['tag'] === 'symbol' && $token['value'] === ')')) && $hasReadNumber) {
                return null;
            }
            // Other characters and white space are skipped.
        }

        return $this->write();
    }

    /** @return array<string, mixed> the first token that the ES5 form does not take */
    private function es5(): array
    {
        if (self::isSign($this->next)) {
            $sign = $this->nextToken();
            if (! self::isFixed($this->next, 6)) {
                return $sign;
            }
            $year = $this->nextToken()['value'];
            if ($sign['value'] === '-' && $year === 0) {
                return $sign;
            }
            $this->day[] = $sign['value'] === '-' ? -$year : $year;
        } elseif (self::isFixed($this->next, 4)) {
            $this->day[] = $this->nextToken()['value'];
        } else {
            return $this->nextToken();
        }
        if ($this->skipSymbol('-')) {
            if (! self::isFixed($this->next, 2) || $this->next['value'] < 1 || $this->next['value'] > 12) {
                return $this->nextToken();
            }
            $this->day[] = $this->nextToken()['value'];
            if ($this->skipSymbol('-')) {
                if (! self::isFixed($this->next, 2) || $this->next['value'] < 1 || $this->next['value'] > 31) {
                    return $this->nextToken();
                }
                $this->day[] = $this->nextToken()['value'];
            }
        }
        if (! ($this->next['tag'] === 'keyword' && $this->next['type'] === 'separator')) {
            if ($this->next['tag'] !== 'end') {
                return $this->nextToken();
            }
        } else {
            $this->nextToken();
            if (! self::isFixed($this->next, 2) || $this->next['value'] > 24) {
                return ['tag' => 'invalid'];
            }
            $hourIs24 = $this->next['value'] === 24;
            $this->time[] = $this->nextToken()['value'];
            if (! $this->skipSymbol(':')) {
                return ['tag' => 'invalid'];
            }
            if (! self::isFixed($this->next, 2) || $this->next['value'] > 59 || ($hourIs24 && $this->next['value'] > 0)) {
                return ['tag' => 'invalid'];
            }
            $this->time[] = $this->nextToken()['value'];
            if ($this->skipSymbol(':')) {
                if (! self::isFixed($this->next, 2) || $this->next['value'] > 59 || ($hourIs24 && $this->next['value'] > 0)) {
                    return ['tag' => 'invalid'];
                }
                $this->time[] = $this->nextToken()['value'];
                if ($this->skipSymbol('.')) {
                    if ($this->next['tag'] !== 'number' || ($hourIs24 && $this->next['value'] > 0)) {
                        return ['tag' => 'invalid'];
                    }
                    $this->time[] = self::milliseconds($this->nextToken());
                }
            }
            if (self::isKeywordZ($this->next)) {
                $this->nextToken();
                $this->zoneSet(0);
            } elseif (self::isSign($this->next)) {
                $this->zoneSign = $this->nextToken()['value'] === '+' ? 1 : -1;
                if (self::isFixed($this->next, 4)) {
                    $hourMinute = $this->nextToken()['value'];
                    $hour = intdiv($hourMinute, 100);
                    $minute = $hourMinute % 100;
                    if ($hour > 23 || $minute > 59) {
                        return ['tag' => 'invalid'];
                    }
                    $this->zoneHour = $hour;
                    $this->zoneMinute = $minute;
                } else {
                    if (! self::isFixed($this->next, 2) || $this->next['value'] > 23) {
                        return ['tag' => 'invalid'];
                    }
                    $this->zoneHour = $this->nextToken()['value'];
                    if (! $this->skipSymbol(':')) {
                        return ['tag' => 'invalid'];
                    }
                    if (! self::isFixed($this->next, 2) || $this->next['value'] > 59) {
                        return ['tag' => 'invalid'];
                    }
                    $this->zoneMinute = $this->nextToken()['value'];
                }
            }
            if ($this->next['tag'] !== 'end') {
                return ['tag' => 'invalid'];
            }
        }
        // A date-only form is UTC; a date-time form without an offset is local time.
        if ($this->zoneHour === self::NONE && $this->time === []) {
            $this->zoneSet(0);
        }
        $this->isoDate = true;

        return ['tag' => 'end'];
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int|null}|null */
    private function write(): ?array
    {
        // Day.
        if ($this->day === []) {
            return null;
        }
        $day = array_pad($this->day, 3, 1);
        $year = 0;
        if ($this->namedMonth === self::NONE) {
            if ($this->isoDate || ! self::isDay($day[0])) {
                [$year, $month, $date] = $day;
            } else {
                [$month, $date, $year] = $day;
            }
        } else {
            $month = $this->namedMonth;
            if (! self::isDay($day[0])) {
                [$year, $date] = $day;
            } else {
                [$date, $year] = $day;
            }
        }
        if (! $this->isoDate) {
            if ($year >= 0 && $year <= 49) {
                $year += 2000;
            } elseif ($year >= 50 && $year <= 99) {
                $year += 1900;
            }
        }
        if ($month < 1 || $month > 12 || ! self::isDay($date)) {
            return null;
        }
        // Time.
        [$hour, $minute, $second, $ms] = array_pad($this->time, 4, 0);
        if ($this->hourOffset !== self::NONE) {
            if ($hour < 0 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + $this->hourOffset;
        }
        if ($hour > 23 || $minute > 59 || $second > 59 || $ms > 999) {
            if ($hour !== 24 || $minute !== 0 || $second !== 0 || $ms !== 0) {
                return null;
            }
        }
        // Zone.
        $offset = null;
        if ($this->zoneSign !== self::NONE) {
            $hours = $this->zoneHour === self::NONE ? 0 : $this->zoneHour;
            $minutes = $this->zoneMinute === self::NONE ? 0 : $this->zoneMinute;
            $offset = $this->zoneSign * ($hours * 3600 + $minutes * 60);
        }

        return [$year, $month - 1, $date, $hour, $minute, $second, $ms, $offset];
    }

    private function zoneSet(int $hours): void
    {
        $this->zoneSign = $hours < 0 ? -1 : 1;
        $this->zoneHour = abs($hours);
        $this->zoneMinute = 0;
    }

    private function zoneExpecting(int $n): bool
    {
        return $this->zoneHour !== self::NONE && $this->zoneMinute === self::NONE && $n <= 59;
    }

    private function timeExpecting(int $n): bool
    {
        $index = count($this->time);

        return ($index === 1 && $n <= 59) || ($index === 2 && $n <= 59) || ($index === 3 && $n <= 999);
    }

    private function timeAdd(int $n): bool
    {
        if (count($this->time) >= 4) {
            return false;
        }
        $this->time[] = $n;

        return true;
    }

    private function timeAddFinal(int $n): bool
    {
        if (! $this->timeAdd($n)) {
            return false;
        }
        $this->time = array_pad($this->time, 4, 0);

        return true;
    }

    private static function isDay(int $n): bool
    {
        return $n >= 1 && $n <= 31;
    }

    /** @param  array<string, mixed>  $token */
    private static function milliseconds(array $token): int
    {
        $number = $token['value'];
        $length = $token['length'];
        if ($length === 1) {
            return $number * 100;
        }
        if ($length === 2) {
            return $number * 10;
        }
        if ($length > 3) {
            $length = min($length, self::MAX_SIGNIFICANT_DIGITS);

            return intdiv($number, 10 ** ($length - 3));
        }

        return $number;
    }

    /** @param  array<string, mixed>  $token */
    private static function isSign(array $token): bool
    {
        return $token['tag'] === 'symbol' && ($token['value'] === '+' || $token['value'] === '-');
    }

    /** @param  array<string, mixed>  $token */
    private static function isFixed(array $token, int $length): bool
    {
        return $token['tag'] === 'number' && $token['length'] === $length;
    }

    /** @param  array<string, mixed>  $token */
    private static function isKeywordZ(array $token): bool
    {
        return $token['tag'] === 'keyword' && $token['type'] === 'zone' && $token['length'] === 1 && $token['value'] === 0;
    }

    private function peekIsSymbol(string $symbol): bool
    {
        return $this->next['tag'] === 'symbol' && $this->next['value'] === $symbol;
    }

    private function skipSymbol(string $symbol): bool
    {
        if (! $this->peekIsSymbol($symbol)) {
            return false;
        }
        $this->nextToken();

        return true;
    }

    /** @return array<string, mixed> */
    private function nextToken(): array
    {
        $token = $this->next;
        $this->next = $this->scan();

        return $token;
    }

    /** @return array<string, mixed> */
    private function scan(): array
    {
        $this->charge();
        $count = strlen($this->text);
        if ($this->pos >= $count) {
            return ['tag' => 'end'];
        }
        $char = $this->char($this->pos);
        if (ctype_digit($char)) {
            $digits = strspn($this->text, '0123456789', $this->pos);
            // V8's ReadUnsignedNumeral skips the leading zeros, then keeps 9 significant digits.
            $zeros = min(strspn($this->text, '0', $this->pos), $digits);
            $value = (int) substr($this->text, $this->pos + $zeros, min($digits - $zeros, self::MAX_SIGNIFICANT_DIGITS));
            $this->pos += $digits;

            return ['tag' => 'number', 'value' => $value, 'length' => $digits];
        }
        if (in_array($char, [':', '-', '+', '.', ')'], true)) {
            $this->pos++;

            return ['tag' => 'symbol', 'value' => $char];
        }
        if (self::isAlphaOrAbove($char) && ! self::isSpace($char)) {
            $prefix = '';
            $length = 0;
            while ($this->pos < $count && self::isAlphaOrAbove($c = $this->char($this->pos)) && ! self::isSpace($c)) {
                if ($length < 3) {
                    $prefix .= strlen($c) === 1 ? strtolower($c) : "\u{FFFF}";
                }
                $length++;
                $this->pos += strlen($c);
                if ($this->pos - $this->charged >= self::CHARGE_EVERY) {
                    $this->charge();
                }
            }
            $keyword = self::KEYWORDS[$prefix] ?? null;
            if ($keyword !== null && $length > 3 && $keyword[0] !== 'month') {
                $keyword = null;
            }

            return ['tag' => 'keyword', 'type' => $keyword[0] ?? 'unknown', 'value' => $keyword[1] ?? 0, 'length' => $length];
        }
        $this->pos += strlen($char);
        if (self::isSpace($char)) {
            return ['tag' => 'space'];
        }
        if ($char === '(') {
            // Skip to the matching ")" (or the end).
            $balance = 1;
            while ($balance > 0 && $this->pos < $count) {
                $c = $this->text[$this->pos];
                if ($c === ')') {
                    $balance--;
                } elseif ($c === '(') {
                    $balance++;
                }
                $this->pos++;
                if ($this->pos - $this->charged >= self::CHARGE_EVERY) {
                    $this->charge();
                }
            }
        }

        return ['tag' => 'unknown'];
    }

    /** The UTF-8 character at a byte position. */
    private function char(int $pos): string
    {
        $lead = ord($this->text[$pos]);

        return substr($this->text, $pos, $lead < 0x80 ? 1 : ($lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4)));
    }

    /** V8's IsAsciiAlphaOrAbove: a code point from "A" (U+0041) up. */
    private static function isAlphaOrAbove(string $char): bool
    {
        return strlen($char) > 1 || $char >= 'A';
    }

    /** White space and line terminators as ECMAScript defines them. */
    private static function isSpace(string $char): bool
    {
        if (strlen($char) === 1) {
            return $char === ' ' || ($char >= "\t" && $char <= "\r");
        }

        return preg_match('/^[\t\n\v\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]$/u', $char) === 1;
    }
}
