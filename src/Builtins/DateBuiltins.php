<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsDate;

/**
 * Date. The time zone of this runtime is UTC, so local getters equal UTC
 * getters. The clock is the host's Clock. Calendar math is pure arithmetic.
 */
final class DateBuiltins
{
    private const DAY_MS = 86_400_000;

    private const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** Setter name => [index of the first field it sets, number of fields it can set]. Fields: y, mon, d, h, mi, s, ms. */
    private const SETTERS = ['FullYear' => [0, 3], 'Month' => [1, 2], 'Date' => [2, 1], 'Hours' => [3, 4], 'Minutes' => [4, 3], 'Seconds' => [5, 2], 'Milliseconds' => [6, 1]];

    /** Getter name => index in parts(). */
    private const GETTERS = ['FullYear' => 0, 'Month' => 1, 'Date' => 2, 'Hours' => 3, 'Minutes' => 4, 'Seconds' => 5, 'Milliseconds' => 6, 'Day' => 7];

    public static function install(Realm $realm): void
    {
        $date = $realm->constructor(
            'Date',
            7,
            $realm->dateProto,
            static fn (Interpreter $in, mixed $self, array $args): string => self::toDateString($in->realm->clock->nowMs(), 'full'),
            static function (Interpreter $in, array $args): JsDate {
                if ($args === []) {
                    return $in->realm->newDate($in->realm->clock->nowMs());
                }
                if (count($args) === 1) {
                    $value = $args[0] instanceof JsDate ? $args[0]->time : $in->toPrimitive($args[0]);

                    return $in->realm->newDate(is_string($value) ? self::parse($in, $value) : self::timeClip((float) $in->toNum($value)));
                }

                return $in->realm->newDate(self::fromArgs($in, $args));
            },
        );
        $realm->method($date, 'now', 0, static fn (Interpreter $in, mixed $self, array $args): int|float => Conv::normalizeFloat($in->realm->clock->nowMs()));
        $realm->method($date, 'parse', 1, static fn (Interpreter $in, mixed $self, array $args): int|float => Conv::normalizeFloat(self::parse($in, $in->toStr(Args::at($args, 0)))));
        $realm->method($date, 'UTC', 7, static fn (Interpreter $in, mixed $self, array $args): int|float => Conv::normalizeFloat(self::fromArgs($in, $args === [] ? [NAN] : $args)));

        $proto = $realm->dateProto;
        $method = static function (string $name, int $arity, \Closure $body) use ($realm, $proto): void {
            $realm->method($proto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body): mixed {
                if (! $self instanceof JsDate) {
                    throw $in->error('TypeError', "Date.prototype.{$name} called on a value that is not a Date");
                }

                return $body($in, $self, $args);
            });
        };
        foreach (['getTime', 'valueOf'] as $name) {
            $method($name, 0, static fn (Interpreter $in, JsDate $self, array $args): int|float => Conv::normalizeFloat($self->time));
        }
        $method('getTimezoneOffset', 0, static fn (Interpreter $in, JsDate $self, array $args): int|float => is_nan($self->time) ? NAN : 0);
        foreach (self::GETTERS as $field => $index) {
            foreach (['get'.$field, 'getUTC'.$field] as $name) {
                $method($name, 0, static fn (Interpreter $in, JsDate $self, array $args): int|float => is_nan($self->time) ? NAN : (int) self::parts($self->time)[$index]);
            }
        }
        $method('getYear', 0, static fn (Interpreter $in, JsDate $self, array $args): int|float => is_nan($self->time) ? NAN : (int) self::parts($self->time)[0] - 1900);
        foreach (self::SETTERS as $field => [$first, $count]) {
            foreach (['set'.$field, 'setUTC'.$field] as $name) {
                $method($name, $count, static function (Interpreter $in, JsDate $self, array $args) use ($first, $count): int|float {
                    $time = is_nan($self->time) && $first === 0 ? 0.0 : $self->time;
                    $parts = is_nan($time) ? array_fill(0, 8, NAN) : self::parts($time);
                    for ($i = 0; $i < $count && $i < count($args); $i++) {
                        $parts[$first + $i] = (float) $in->toNum($args[$i]);
                    }
                    if ($args === []) {
                        $parts[$first] = NAN;
                    }
                    $self->time = self::makeDate(...array_slice($parts, 0, 7));

                    return Conv::normalizeFloat($self->time);
                });
            }
        }
        $method('setTime', 1, static function (Interpreter $in, JsDate $self, array $args): int|float {
            $self->time = self::timeClip((float) $in->toNum(Args::at($args, 0)));

            return Conv::normalizeFloat($self->time);
        });
        $method('toISOString', 0, static function (Interpreter $in, JsDate $self, array $args): string {
            if (is_nan($self->time)) {
                throw $in->error('RangeError', 'Invalid time value');
            }

            return self::iso($self->time);
        });
        $method('toJSON', 1, static fn (Interpreter $in, JsDate $self, array $args): ?string => is_nan($self->time) ? null : self::iso($self->time));
        foreach (['toString' => 'full', 'toDateString' => 'date', 'toTimeString' => 'time', 'toUTCString' => 'utc', 'toGMTString' => 'utc'] as $name => $form) {
            $method($name, 0, static fn (Interpreter $in, JsDate $self, array $args): string => self::toDateString($self->time, $form));
        }
        foreach (['toLocaleString' => ['any', 'all'], 'toLocaleDateString' => ['date', 'date'], 'toLocaleTimeString' => ['time', 'time']] as $name => [$required, $defaults]) {
            $method($name, 0, static function (Interpreter $in, JsDate $self, array $args) use ($name, $required, $defaults): string {
                $locales = Args::at($args, 0);
                $locale = LocaleDateFormat::locale($in, $locales);
                if (is_nan($self->time)) {
                    return 'Invalid Date';
                }
                if ($locale !== null) {
                    return LocaleDateFormat::create($in, $locale, Args::at($args, 1), $required, $defaults)->format($in, $self->time);
                }

                // Another locale is a fault on every host: PHP's ICU is not node's ICU and gives other text.
                throw LocaleDateFormat::unsupportedLocale($in, $locales, "Date.prototype.{$name}");
            });
        }
    }

    // ---- Calendar arithmetic -------------------------------------------

    /** Days since 1970-01-01 for a proleptic Gregorian date (month 1-12). */
    private static function daysFromCivil(float $year, float $month, float $day): float
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = floor($year / 400);
        $yearOfEra = $year - $era * 400;
        $dayOfYear = floor((153 * fmod($month + 9, 12) + 2) / 5) + $day - 1;
        $dayOfEra = $yearOfEra * 365 + floor($yearOfEra / 4) - floor($yearOfEra / 100) + $dayOfYear;

        return $era * 146097 + $dayOfEra - 719468;
    }

    /** @return array{0: float, 1: float, 2: float} year, month 1-12, day */
    private static function civilFromDays(float $days): array
    {
        $days += 719468;
        $era = floor($days / 146097);
        $dayOfEra = $days - $era * 146097;
        $yearOfEra = floor(($dayOfEra - floor($dayOfEra / 1460) + floor($dayOfEra / 36524) - floor($dayOfEra / 146096)) / 365);
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + floor($yearOfEra / 4) - floor($yearOfEra / 100));
        $monthIndex = floor((5 * $dayOfYear + 2) / 153);
        $day = $dayOfYear - floor((153 * $monthIndex + 2) / 5) + 1;
        $month = $monthIndex < 10 ? $monthIndex + 3 : $monthIndex - 9;

        return [$yearOfEra + $era * 400 + ($month <= 2 ? 1 : 0), $month, $day];
    }

    /** A time value from fields; month is 0-based and any field may overflow. */
    private static function makeDate(float $year, float $month, float $day, float $hours = 0, float $minutes = 0, float $seconds = 0, float $ms = 0): float
    {
        foreach ([$year, $month, $day, $hours, $minutes, $seconds, $ms] as $field) {
            if (! is_finite($field)) {
                return NAN;
            }
        }
        $year = Conv::trunc($year) + floor(Conv::trunc($month) / 12);
        $month = fmod(fmod(Conv::trunc($month), 12) + 12, 12);
        $days = self::daysFromCivil($year, $month + 1, 1) + Conv::trunc($day) - 1;

        return self::timeClip($days * self::DAY_MS + Conv::trunc($hours) * 3_600_000 + Conv::trunc($minutes) * 60_000 + Conv::trunc($seconds) * 1000 + Conv::trunc($ms));
    }

    private static function timeClip(float $time): float
    {
        return ! is_finite($time) || abs($time) > 8.64e15 ? NAN : Conv::trunc($time) + 0.0;
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7: float} year, month 0-11, day, h, mi, s, ms, weekday */
    public static function parts(float $time): array
    {
        $days = floor($time / self::DAY_MS);
        $inDay = $time - $days * self::DAY_MS;
        [$year, $month, $day] = self::civilFromDays($days);

        return [
            $year, $month - 1, $day,
            floor($inDay / 3_600_000), floor(fmod($inDay, 3_600_000) / 60_000), floor(fmod($inDay, 60_000) / 1000), fmod($inDay, 1000),
            fmod(fmod($days + 4, 7) + 7, 7),
        ];
    }

    /** @param  list<mixed>  $args */
    private static function fromArgs(Interpreter $in, array $args): float
    {
        $fields = [];
        foreach (array_slice($args, 0, 7) as $arg) {
            $fields[] = (float) $in->toNum($arg);
        }
        $fields += [1 => 0.0, 2 => 1.0];
        if (is_finite($fields[0]) && Conv::trunc($fields[0]) >= 0 && Conv::trunc($fields[0]) <= 99) {
            $fields[0] = 1900 + Conv::trunc($fields[0]);
        }
        ksort($fields);

        return self::makeDate(...$fields);
    }

    // ---- Parsing --------------------------------------------------------

    /**
     * Date.parse, as V8 does it (DateParser). The fields become a time
     * value as in V8's ParseDateTimeString: local time is UTC in this
     * runtime; a local time may be up to 10 days past the range before the
     * clip.
     */
    public static function parse(Interpreter $in, string $text): float
    {
        $in->meter->work(strlen($text));
        if (! \CodeMode\Profile::acceptsDateText(\CodeMode\Interpreter\Runtime\Utf16::toHost($text))) {
            // Rule 13.7: another date text ends the run with unsupported.
            throw ProgramFault::fixed('date', ['text' => \CodeMode\Interpreter\Runtime\Utf16::toHost(mb_substr($text, 0, 40, 'UTF-8'))]);
        }
        $fields = DateParser::fields($text, $in->meter);
        if ($fields === null) {
            return NAN;
        }
        [$year, $month, $day, $hours, $minutes, $seconds, $ms, $offset] = $fields;
        $days = self::daysFromCivil((float) $year, $month + 1, 1) + $day - 1;
        $time = $days * self::DAY_MS + $hours * 3_600_000 + $minutes * 60_000 + $seconds * 1000 + $ms;
        if ($offset === null) {
            if (abs($time) > 8.64e15 + 864_000_000) {
                return NAN;
            }
        } else {
            $time -= $offset * 1000;
        }

        return self::timeClip($time);
    }

    // ---- Formatting -----------------------------------------------------

    private static function iso(float $time): string
    {
        [$year, $month, $day, $hours, $minutes, $seconds, $ms] = self::parts($time);
        $yearText = $year >= 0 && $year <= 9999 ? sprintf('%04d', $year) : ($year < 0 ? '-' : '+').sprintf('%06d', abs($year));

        return sprintf('%s-%02d-%02dT%02d:%02d:%02d.%03dZ', $yearText, $month + 1, $day, $hours, $minutes, $seconds, $ms);
    }

    private static function toDateString(float $time, string $form): string
    {
        if (is_nan($time)) {
            return 'Invalid Date';
        }
        [$year, $month, $day, $hours, $minutes, $seconds, , $weekday] = self::parts($time);
        $yearText = ($year < 0 ? '-' : '').sprintf('%04d', abs($year));
        $date = sprintf('%s %s %02d %s', self::DAYS[(int) $weekday], self::MONTHS[(int) $month], $day, $yearText);
        $clock = sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);

        return match ($form) {
            'date' => $date,
            'time' => $clock.' GMT+0000 (Coordinated Universal Time)',
            'utc' => sprintf('%s, %02d %s %s %s GMT', self::DAYS[(int) $weekday], $day, self::MONTHS[(int) $month], $yearText, $clock),
            default => $date.' '.$clock.' GMT+0000 (Coordinated Universal Time)',
        };
    }
}
