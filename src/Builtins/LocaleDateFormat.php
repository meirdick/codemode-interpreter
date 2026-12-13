<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * The engine of Intl.DateTimeFormat and of Date.prototype.toLocaleString,
 * toLocaleDateString and toLocaleTimeString for the locales en-US, en-GB,
 * en-CA and en. Pure PHP: it needs no intl extension.
 *
 * The options become a pattern from LocaleDateFormatData, which holds the
 * patterns that ICU (through node 26) gives. The UTC offset and the name
 * of the time zone come from node's data too (LocaleZoneData), not from
 * PHP's tz data, so the output does not depend on the host.
 *
 * What is not supported gives an unsupported fault, never another string:
 * other locales, the options era and dayPeriod, generic time zone names,
 * other calendars and numbering systems, field combinations with a gap
 * (year and day without month, hour and second without minute),
 * fractionalSecondDigits without second, dates outside the years 1 to 9999,
 * and in a time zone with rules (not UTC, Etc/* or an offset) dates before
 * 1970 or after 2099.
 */
final class LocaleDateFormat
{
    /** Locale tags (lower case) that this engine formats, and the tag that resolvedOptions shows. */
    private const LOCALES = ['en-us' => 'en-US', 'en-gb' => 'en-GB', 'en-ca' => 'en-CA', 'en' => 'en'];

    /** The data set of each locale. */
    private const DATA = ['en-US' => 'en-US', 'en-GB' => 'en-GB', 'en-CA' => 'en-CA', 'en' => 'en-US'];

    /** Index of a locale in a zone name tuple. */
    private const NAME_INDEX = ['en-US' => 0, 'en-GB' => 1, 'en-CA' => 2];

    private const WEEKDAY = ['narrow' => 'EEEEE', 'short' => 'EEE', 'long' => 'EEEE'];

    private const YEAR = ['numeric' => 'y', '2-digit' => 'yy'];

    private const MONTH = ['numeric' => 'M', '2-digit' => 'MM', 'narrow' => 'MMMMM', 'short' => 'MMM', 'long' => 'MMMM'];

    private const DAY = ['numeric' => 'd', '2-digit' => 'dd'];

    private const DIGITS = ['numeric' => 1, '2-digit' => 2];

    private const ZONE_NAME = ['short' => 'z', 'long' => 'zzzz', 'shortOffset' => 'O', 'longOffset' => 'OOOO'];

    private const STYLES = ['full', 'long', 'medium', 'short'];

    private const FIELD_OPTIONS = ['weekday', 'era', 'year', 'month', 'day', 'dayPeriod', 'hour', 'minute', 'second', 'fractionalSecondDigits', 'timeZoneName'];

    /** 1970-01-01 and 2100-01-01: the range of instants in a time zone with rules. */
    private const RULES_FROM = 0.0;

    private const RULES_TO = 4_102_444_800_000.0;

    private const ADVICE = 'Use en-US, en-GB or en-CA with the options weekday, year, month, day, hour, minute, second, hour12, hourCycle, timeZone, timeZoneName (short, long, shortOffset, longOffset), dateStyle and timeStyle.';

    /** @var array<string, list<string|array{0: string, 1: string}>> parsed patterns */
    private static array $parsed = [];

    /**
     * @param  list<string|array{0: string, 1: string}>  $tokens  literal text, or [part type, field letters]
     * @param  array<string, string|int|bool>  $resolved  the resolvedOptions fields after timeZone
     */
    private function __construct(
        public readonly string $locale,
        public readonly string $timeZone,
        private readonly bool $rules,
        private readonly ?string $zoneId,
        private readonly array $tokens,
        private readonly array $resolved,
        private readonly ?string $patternKey = null,
    ) {}

    /**
     * The resolvedOptions fields after timeZone. ICU's pattern can hold
     * fields that the output does not show (weekday and month without day,
     * for example); LocaleDateFormatResolved lists those cases.
     *
     * @return array<string, string|int|bool>
     */
    public function resolvedFields(): array
    {
        $fields = $this->patternKey === null ? null : (LocaleDateFormatResolved::FIELDS[self::DATA[$this->locale]][$this->patternKey] ?? null);
        if ($fields === null) {
            return $this->resolved;
        }
        $names = ['weekday', 'year', 'month', 'day', 'hour', 'minute', 'second'];
        $given = [];
        foreach (explode(',', $fields) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            $given[$name] = $value;
        }
        $out = [];
        foreach (['hourCycle', 'hour12', ...$names, 'fractionalSecondDigits', 'timeZoneName'] as $name) {
            if (in_array($name, $names, true)) {
                if (isset($given[$name])) {
                    $out[$name] = $given[$name];
                }
            } elseif (array_key_exists($name, $this->resolved)) {
                $out[$name] = $this->resolved[$name];
            }
        }

        return $out;
    }

    /**
     * The locale that this engine uses for a locales argument, or null when
     * the first requested locale is valid but not one this engine formats.
     * The list is read as node reads it (Locale::requested): an invalid tag
     * is a RangeError, also when it is not the first.
     */
    public static function locale(Interpreter $in, mixed $locales): ?string
    {
        $tags = Locale::requested($in, $locales);
        if ($tags === []) {
            return 'en-US';
        }

        return self::LOCALES[strtolower($tags[0])] ?? null;
    }

    /** The unsupported fault for a locale this engine does not format. */
    public static function unsupportedLocale(Interpreter $in, mixed $locales, string $what): ProgramFault
    {
        $tag = Locale::requested($in, $locales)[0] ?? '';

        return ProgramFault::unsupported($what.' with the locale '.mb_substr($tag, 0, 40), $in->line(), self::ADVICE);
    }

    /**
     * Resolve the options, as CreateDateTimeFormat does.
     *
     * @param  'any'|'date'|'time'  $required
     * @param  'date'|'time'|'all'  $defaults
     */
    public static function create(Interpreter $in, string $locale, mixed $options, string $required, string $defaults): self
    {
        if ($options === null) {
            throw $in->error('TypeError', 'Cannot convert undefined or null to object');
        }
        $read = static fn (string $name): mixed => $options instanceof JsObject ? $options->get($name) : JsUndefined::Value;
        $choice = static function (string $name, array $allowed) use ($in, $read): ?string {
            $value = $read($name);
            if ($value === JsUndefined::Value) {
                return null;
            }
            $text = $in->toStr($value);
            if (! in_array($text, $allowed, true)) {
                throw $in->error('RangeError', "Value {$text} out of range for Intl.DateTimeFormat options property {$name}");
            }

            return $text;
        };
        $unsupported = static fn (string $what): ProgramFault => ProgramFault::unsupported("The Intl.DateTimeFormat option {$what}", $in->line(), self::ADVICE);

        $choice('localeMatcher', ['lookup', 'best fit']);
        foreach (['calendar' => 'gregory', 'numberingSystem' => 'latn'] as $name => $only) {
            $value = $read($name);
            if ($value !== JsUndefined::Value && $in->toStr($value) !== $only) {
                throw $unsupported("{$name} '".$in->toStr($value)."'");
            }
        }
        $hour12 = $read('hour12');
        $hour12 = $hour12 === JsUndefined::Value ? null : Conv::truthy($hour12);
        $hourCycle = $choice('hourCycle', ['h11', 'h12', 'h23', 'h24']);
        [$timeZone, $rules, $zoneId] = self::timeZone($in, $read('timeZone'));
        $fields = [];
        foreach (['weekday' => array_keys(self::WEEKDAY), 'era' => ['narrow', 'short', 'long'], 'year' => array_keys(self::YEAR), 'month' => array_keys(self::MONTH), 'day' => array_keys(self::DAY), 'dayPeriod' => ['narrow', 'short', 'long'], 'hour' => array_keys(self::DIGITS), 'minute' => array_keys(self::DIGITS), 'second' => array_keys(self::DIGITS)] as $name => $allowed) {
            $value = $choice($name, $allowed);
            if ($value !== null) {
                $fields[$name] = $value;
            }
        }
        $digits = $read('fractionalSecondDigits');
        if ($digits !== JsUndefined::Value) {
            $number = $in->toNum($digits);
            if (is_nan((float) $number) || $number < 1 || $number > 3) {
                throw $in->error('RangeError', 'fractionalSecondDigits value is out of range.');
            }
            $fields['fractionalSecondDigits'] = (int) floor($number);
        }
        $zoneName = $choice('timeZoneName', ['short', 'long', 'shortOffset', 'longOffset', 'shortGeneric', 'longGeneric']);
        if ($zoneName !== null) {
            $fields['timeZoneName'] = $zoneName;
        }
        $choice('formatMatcher', ['basic', 'best fit']);
        $dateStyle = $choice('dateStyle', self::STYLES);
        $timeStyle = $choice('timeStyle', self::STYLES);

        $hcKey = $hour12 === true ? 't' : ($hour12 === false ? 'f' : ($hourCycle ?? ''));
        if ($dateStyle !== null || $timeStyle !== null) {
            if (array_intersect_key($fields, array_flip(self::FIELD_OPTIONS)) !== []) {
                throw $in->error('TypeError', 'Invalid option : option');
            }
            if ($required === 'date' && $timeStyle !== null) {
                throw $in->error('TypeError', 'Invalid option : timeStyle');
            }
            if ($required === 'time' && $dateStyle !== null) {
                throw $in->error('TypeError', 'Invalid option : dateStyle');
            }
            $pattern = LocaleDateFormatData::LOCALES[self::DATA[$locale]]['style'][($dateStyle ?? '').'|'.($timeStyle ?? '').'|'.$hcKey];
            $tokens = self::parse($pattern);
            $resolved = self::hourOptions($tokens);
            if ($dateStyle !== null) {
                $resolved['dateStyle'] = $dateStyle;
            }
            if ($timeStyle !== null) {
                $resolved['timeStyle'] = $timeStyle;
            }

            return new self($locale, $timeZone, $rules, $zoneId, $tokens, $resolved);
        }
        foreach (['era', 'dayPeriod'] as $name) {
            if (isset($fields[$name])) {
                throw $unsupported($name);
            }
        }
        if ($zoneName === 'shortGeneric' || $zoneName === 'longGeneric') {
            throw $unsupported("timeZoneName '{$zoneName}'");
        }
        $needDefaults = true;
        $dateFields = ['weekday', 'year', 'month', 'day'];
        $timeFields = ['hour', 'minute', 'second', 'fractionalSecondDigits'];
        if ($required !== 'time' && array_intersect_key($fields, array_flip($dateFields)) !== []) {
            $needDefaults = false;
        }
        if ($required !== 'date' && array_intersect_key($fields, array_flip($timeFields)) !== []) {
            $needDefaults = false;
        }
        if ($needDefaults && $defaults !== 'time') {
            $fields += ['year' => 'numeric', 'month' => 'numeric', 'day' => 'numeric'];
        }
        if ($needDefaults && $defaults !== 'date') {
            $fields += ['hour' => 'numeric', 'minute' => 'numeric', 'second' => 'numeric'];
        }
        if (isset($fields['year'], $fields['day']) && ! isset($fields['month'])) {
            throw $unsupported('set (year and day without month)');
        }
        if (isset($fields['hour'], $fields['second']) && ! isset($fields['minute'])) {
            throw $unsupported('set (hour and second without minute)');
        }
        if (isset($fields['fractionalSecondDigits']) && ! isset($fields['second'])) {
            throw $unsupported('set (fractionalSecondDigits without second)');
        }

        [$dateKey, $timeKey, $zoneKey] = self::keys($fields, $hcKey);
        $tokens = self::parse(self::pattern(self::DATA[$locale], $fields, $hcKey));
        $resolved = self::hourOptions($tokens);
        foreach ($tokens as $token) {
            if (! is_array($token)) {
                continue;
            }
            [$type, $letters] = $token;
            $resolved += match ($type) {
                'weekday' => ['weekday' => array_search($letters, self::WEEKDAY, true)],
                'year' => ['year' => array_search($letters, self::YEAR, true)],
                'month' => ['month' => array_search($letters, self::MONTH, true)],
                'day' => ['day' => array_search($letters, self::DAY, true)],
                'hour' => ['hour' => strlen($letters) === 2 ? '2-digit' : 'numeric'],
                'minute' => ['minute' => strlen($letters) === 2 ? '2-digit' : 'numeric'],
                'second' => ['second' => strlen($letters) === 2 ? '2-digit' : 'numeric'],
                'fractionalSecond' => ['fractionalSecondDigits' => strlen($letters)],
                'timeZoneName' => ['timeZoneName' => (string) $zoneName],
                default => [],
            };
        }
        $order = ['hourCycle', 'hour12', 'weekday', 'year', 'month', 'day', 'hour', 'minute', 'second', 'fractionalSecondDigits', 'timeZoneName'];
        $sorted = [];
        foreach ($order as $name) {
            if (array_key_exists($name, $resolved)) {
                $sorted[$name] = $resolved[$name];
            }
        }

        return new self($locale, $timeZone, $rules, $zoneId, $tokens, $sorted, $dateKey.'|'.$timeKey.'|'.$zoneKey);
    }

    /**
     * The resolved time zone id, whether it has rules (not UTC, Etc/* or a
     * fixed offset), and the id of its data in LocaleZoneData (null for a
     * fixed offset). The data id is the id as written, in canonical case:
     * node gives some links another name than their target (Etc/GMT0 is
     * "Greenwich Mean Time", UTC is "Coordinated Universal Time").
     *
     * @return array{0: string, 1: bool, 2: ?string}
     */
    private static function timeZone(Interpreter $in, mixed $value): array
    {
        if ($value === JsUndefined::Value) {
            return ['UTC', false, 'UTC'];
        }
        $text = $in->toStr($value);
        if (preg_match('/^([+-])(\d{2})(?::?(\d{2}))?$/', $text, $m) === 1 && (int) $m[2] <= 23 && (int) ($m[3] ?? 0) <= 59) {
            $minutes = $m[3] ?? '00';

            // A zero offset is "+00:00", also when it is written "-00:00" (as in V8).
            return [($m[2] === '00' && $minutes === '00' ? '+' : $m[1]).$m[2].':'.$minutes, false, null];
        }
        static $byLower = null;
        if ($byLower === null) {
            $byLower = [];
            foreach (LocaleDateFormatData::ZONES as $zone) {
                $byLower[strtolower($zone)] = [$zone, $zone];
            }
            foreach (LocaleDateFormatData::ZONE_ALIASES as $alias => $zone) {
                $byLower[strtolower($alias)] = [$zone, $alias];
            }
        }
        [$zone, $id] = $byLower[strtolower($text)] ?? [null, null];
        if ($zone === null) {
            throw $in->error('RangeError', 'Invalid time zone specified: '.$text);
        }

        return [$zone, $zone !== 'UTC' && ! str_starts_with($zone, 'Etc/'), $id];
    }

    /**
     * The data keys for a set of fields: date letters, time letters (with
     * the hour cycle and fraction) and the zone name letters.
     *
     * @param  array<string, string|int>  $fields
     * @return array{0: string, 1: string, 2: string}
     */
    private static function keys(array $fields, string $hcKey): array
    {
        [$dateKey, $timeKey, $fraction, $zoneKey] = self::keyParts($fields, $hcKey);

        return [$dateKey, $timeKey.$fraction, $zoneKey];
    }

    /**
     * @param  array<string, string|int>  $fields
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private static function keyParts(array $fields, string $hcKey): array
    {
        $dateKey = (self::WEEKDAY[$fields['weekday'] ?? ''] ?? '').(self::YEAR[$fields['year'] ?? ''] ?? '').(self::MONTH[$fields['month'] ?? ''] ?? '').(self::DAY[$fields['day'] ?? ''] ?? '');
        $timeKey = '';
        if (isset($fields['hour'])) {
            $timeKey .= str_repeat('j', self::DIGITS[$fields['hour']]).($hcKey === '' ? '' : '@'.$hcKey);
        }
        if (isset($fields['minute'])) {
            $timeKey .= str_repeat('m', self::DIGITS[$fields['minute']]);
        }
        if (isset($fields['second'])) {
            $timeKey .= str_repeat('s', self::DIGITS[$fields['second']]);
        }
        $fraction = isset($fields['fractionalSecondDigits']) ? str_repeat('S', (int) $fields['fractionalSecondDigits']) : '';
        $zoneKey = self::ZONE_NAME[$fields['timeZoneName'] ?? ''] ?? '';

        return [$dateKey, $timeKey, $fraction, $zoneKey];
    }

    /**
     * The pattern for a set of fields, from the data of one locale.
     *
     * @param  array<string, string|int>  $fields
     */
    private static function pattern(string $locale, array $fields, string $hcKey): string
    {
        $data = LocaleDateFormatData::LOCALES[$locale];
        [$dateKey, $timeKey, $fraction, $zoneKey] = self::keyParts($fields, $hcKey);
        $exception = $data['exceptions'][$dateKey.'|'.$timeKey.$fraction.'|'.$zoneKey] ?? null;
        if ($exception !== null) {
            return $exception;
        }
        $time = $timeKey === '' ? ($zoneKey === '' ? '' : '{'.$zoneKey.'}') : self::timePattern($data, $timeKey, $fraction, $zoneKey);
        $date = $dateKey === '' ? '' : $data['date'][$dateKey];
        if ($date === '' || $time === '') {
            return $date.$time;
        }
        $weekdayOnly = isset($fields['weekday']) && ! isset($fields['year']) && ! isset($fields['month']) && ! isset($fields['day']);
        $glue = match (true) {
            $weekdayOnly => isset($data['weekdaySpace'][$timeKey.$fraction.'|'.$zoneKey]) ? ' ' : ', ',
            ($fields['month'] ?? '') === 'long' => ' at ',
            default => ', ',
        };

        return $date.$glue.$time;
    }

    /** @param  array<string, mixed>  $data */
    private static function timePattern(array $data, string $timeKey, string $fraction, string $zoneKey): string
    {
        $override = $data['timeOverrides'][$timeKey.$fraction.'|'.$zoneKey] ?? null;
        if ($override !== null) {
            return $override;
        }
        if ($fraction !== '') {
            return (string) preg_replace('/(\{ss?\})/', '$1.{'.$fraction.'}', self::timePattern($data, $timeKey, '', $zoneKey), 1);
        }
        if ($zoneKey !== '') {
            return self::timePattern($data, $timeKey, '', '').' {'.$zoneKey.'}';
        }

        return $data['time'][$timeKey];
    }

    /** @return list<string|array{0: string, 1: string}> */
    private static function parse(string $pattern): array
    {
        if (isset(self::$parsed[$pattern])) {
            return self::$parsed[$pattern];
        }
        if (count(self::$parsed) >= 256) {
            self::$parsed = [];
        }
        $tokens = [];
        foreach ((array) preg_split('/(\{[A-Za-z]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $piece) {
            $piece = (string) $piece;
            if ($piece[0] !== '{') {
                $tokens[] = $piece;

                continue;
            }
            $letters = substr($piece, 1, -1);
            $type = match ($letters[0]) {
                'E' => 'weekday',
                'y' => 'year',
                'M' => 'month',
                'd' => 'day',
                'h', 'H', 'K', 'k' => 'hour',
                'm' => 'minute',
                's' => 'second',
                'S' => 'fractionalSecond',
                'a' => 'dayPeriod',
                'z', 'O' => 'timeZoneName',
                default => throw new \LogicException('Unknown pattern field '.$letters),
            };
            $tokens[] = [$type, $letters];
        }

        return self::$parsed[$pattern] = $tokens;
    }

    /**
     * hourCycle and hour12 as resolvedOptions gives them, from the hour field of a pattern.
     *
     * @param  list<string|array{0: string, 1: string}>  $tokens
     * @return array<string, string|bool>
     */
    private static function hourOptions(array $tokens): array
    {
        foreach ($tokens as $token) {
            if (is_array($token) && $token[0] === 'hour') {
                $cycle = ['h' => 'h12', 'K' => 'h11', 'H' => 'h23', 'k' => 'h24'][$token[1][0]];

                return ['hourCycle' => $cycle, 'hour12' => $cycle === 'h11' || $cycle === 'h12'];
            }
        }

        return [];
    }

    /**
     * The parts of the formatted date: [type, value] pairs. The caller
     * checks that the time value is not NaN.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function parts(Interpreter $in, float $time): array
    {
        if ($this->rules && ($time < self::RULES_FROM || $time >= self::RULES_TO)) {
            throw ProgramFault::unsupported('Intl.DateTimeFormat in the time zone '.$this->timeZone.' for a date before 1970 or after 2099', $in->line(), 'Use dates from 1970 to 2099, or the time zone UTC.');
        }
        [$offset, $names] = $this->offset($in, $time);
        [$year, $month, $day, $hours, $minutes, $seconds, $ms, $weekday] = DateBuiltins::parts($time + $offset * 1000);
        if ($year < 1 || $year > 9999) {
            throw ProgramFault::unsupported('Intl.DateTimeFormat for a date outside the years 1 to 9999', $in->line(), 'Use dates from the year 1 to 9999.');
        }
        $data = LocaleDateFormatData::LOCALES[self::DATA[$this->locale]];
        $hour = (int) $hours;
        $parts = [];
        foreach ($this->tokens as $token) {
            if (! is_array($token)) {
                $parts[] = ['literal', $token];

                continue;
            }
            [$type, $letters] = $token;
            if ($type === 'timeZoneName' && $offset % 60 !== 0) {
                // Only Africa/Monrovia before 1972 (UTC-0:44:30) has such an offset after 1970.
                throw ProgramFault::unsupported('Intl.DateTimeFormat timeZoneName for an offset with seconds (the time zone '.$this->timeZone.')', $in->line(), 'Leave out timeZoneName for this date.');
            }
            if ($type === 'timeZoneName' && isset(LocaleZoneData::NAMES_IN_RANGE[$this->zoneId ?? '']) && ($time < self::RULES_FROM || $time >= self::RULES_TO)) {
                throw ProgramFault::unsupported('Intl.DateTimeFormat timeZoneName in the time zone '.$this->zoneId.' for a date before 1970 or after 2099', $in->line(), 'Use dates from 1970 to 2099, or the time zone UTC.');
            }
            $width = strlen($letters);
            $value = match ($letters[0]) {
                'E' => $data['weekdays'][(int) $weekday][['EEEEE' => 0, 'EEE' => 1, 'EEEE' => 2][$letters]],
                'y' => $width === 2 ? sprintf('%02d', (int) $year % 100) : (string) (int) $year,
                'M' => $width <= 2 ? self::pad((int) $month + 1, $width) : $data['months'][(int) $month][[3 => 1, 4 => 2, 5 => 0][$width]],
                'd' => self::pad((int) $day, $width),
                'h' => self::pad(($hour % 12) ?: 12, $width),
                'K' => self::pad($hour % 12, $width),
                'H' => self::pad($hour, $width),
                'k' => self::pad($hour ?: 24, $width),
                'm' => self::pad((int) $minutes, $width),
                's' => self::pad((int) $seconds, $width),
                'S' => substr(sprintf('%03d', (int) $ms), 0, $width),
                'a' => $data['dayPeriods'][$hour < 12 ? 0 : 1],
                'z', 'O' => $this->zoneName($letters, $offset, $names),
            };
            $parts[] = [$type, $value];
        }

        return $parts;
    }

    public function format(Interpreter $in, float $time): string
    {
        $text = '';
        foreach ($this->parts($in, $time) as [, $value]) {
            $text .= $value;
        }

        return $text;
    }

    /**
     * The offset in seconds east of UTC and the index of the zone names in
     * LocaleZoneData::NAMES, from node's data (LocaleZoneData). A zone
     * without rules has one period; it holds for all years.
     *
     * @return array{0: int, 1: int}
     */
    private function offset(Interpreter $in, float $time): array
    {
        if ($this->zoneId === null) {
            $seconds = (int) substr($this->timeZone, 1, 2) * 3600 + (int) substr($this->timeZone, 4, 2) * 60;

            return [$this->timeZone[0] === '-' ? -$seconds : $seconds, 0];
        }
        $periods = self::periods($this->zoneId);
        if ($periods === []) {
            throw ProgramFault::unsupported('The time zone '.$this->zoneId, $in->line(), 'The time zone data of this runtime does not have it. Use another IANA time zone.');
        }
        $second = floor($time / 1000);
        $low = 0;
        $high = count($periods) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($periods[$middle][0] <= $second) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return [$periods[$low][1], $periods[$low][2]];
    }

    /**
     * The periods of a zone: [start second, offset, names index], sorted.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function periods(string $id): array
    {
        static $cache = [];
        if (isset($cache[$id])) {
            return $cache[$id];
        }
        if (count($cache) >= 64) {
            $cache = [];
        }
        $text = LocaleZoneData::PERIODS[LocaleZoneData::SAME[$id] ?? $id] ?? null;
        $periods = [];
        if ($text !== null) {
            $start = 0;
            foreach (explode(';', $text) as $period) {
                [$delta, $offset, $names] = explode(':', $period);
                $start += (int) base_convert($delta, 36, 10);
                $periods[] = [$start, (int) $offset, (int) $names];
            }
        }

        return $cache[$id] = $periods;
    }

    private function zoneName(string $letters, int $offset, int $names): string
    {
        $sign = $offset < 0 ? '-' : '+';
        $hours = intdiv(abs($offset), 3600);
        $minutes = intdiv(abs($offset) % 3600, 60);
        if ($letters === 'O') {
            return 'GMT'.$sign.$hours.($minutes !== 0 ? ':'.self::pad($minutes, 2) : '');
        }
        if ($letters === 'OOOO') {
            return 'GMT'.$sign.self::pad($hours, 2).':'.self::pad($minutes, 2);
        }
        $long = $letters === 'zzzz';
        $name = explode('|', LocaleZoneData::NAMES[$names])[self::NAME_INDEX[self::DATA[$this->locale]] + ($long ? 3 : 0)];
        if ($name !== '') {
            return $name;
        }
        if ($long) {
            return 'GMT'.$sign.self::pad($hours, 2).':'.self::pad($minutes, 2);
        }

        return $offset === 0 ? 'GMT' : 'GMT'.$sign.$hours.($minutes !== 0 ? ':'.self::pad($minutes, 2) : '');
    }

    private static function pad(int $value, int $width): string
    {
        return $width === 2 ? sprintf('%02d', $value) : (string) $value;
    }
}
