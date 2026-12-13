<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Text;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;
use NumberFormatter;

/**
 * Number.prototype.toLocaleString for the locales en and en-US. english()
 * gives node's text on every host: the shortest decimal form of the number,
 * rounded half away from zero, with the currency data of node 26. Only
 * compact notation needs ICU (the intl extension, on PHP 8.5 or later).
 * Another locale is an unsupported fault on every host: PHP's ICU is not
 * node's ICU, and other locales give other text (es-ES grouping, en-GB
 * compact). An option that this code does not follow is an unsupported
 * fault, never a text that ignores it.
 */
final class NumberFormat
{
    /** en-US currency prefix and digits (node 26, tools/intl/gen-currencies.mjs) where they are not the code, U+00A0 and 2 digits. */
    private const CURRENCIES = ['AFN' => ["AFN\u{a0}", 0], 'ALL' => ["ALL\u{a0}", 0], 'AUD' => ["A\$", 2], 'BHD' => ["BHD\u{a0}", 3], 'BIF' => ["BIF\u{a0}", 0], 'BRL' => ["R\$", 2], 'CAD' => ["CA\$", 2], 'CLP' => ["CLP\u{a0}", 0], 'CNY' => ["CN¥", 2], 'COP' => ["COP\u{a0}", 0], 'DJF' => ["DJF\u{a0}", 0], 'EUR' => ["€", 2], 'GBP' => ["£", 2], 'GNF' => ["GNF\u{a0}", 0], 'HKD' => ["HK\$", 2], 'HUF' => ["HUF\u{a0}", 0], 'IDR' => ["IDR\u{a0}", 0], 'ILS' => ["₪", 2], 'INR' => ["₹", 2], 'IQD' => ["IQD\u{a0}", 0], 'IRR' => ["IRR\u{a0}", 0], 'ISK' => ["ISK\u{a0}", 0], 'JOD' => ["JOD\u{a0}", 3], 'JPY' => ["¥", 0], 'KMF' => ["KMF\u{a0}", 0], 'KPW' => ["KPW\u{a0}", 0], 'KRW' => ["₩", 0], 'KWD' => ["KWD\u{a0}", 3], 'LAK' => ["LAK\u{a0}", 0], 'LBP' => ["LBP\u{a0}", 0], 'LYD' => ["LYD\u{a0}", 3], 'MGA' => ["MGA\u{a0}", 0], 'MMK' => ["MMK\u{a0}", 0], 'MXN' => ["MX\$", 2], 'NZD' => ["NZ\$", 2], 'OMR' => ["OMR\u{a0}", 3], 'PHP' => ["₱", 2], 'PKR' => ["PKR\u{a0}", 0], 'PYG' => ["PYG\u{a0}", 0], 'RWF' => ["RWF\u{a0}", 0], 'SLL' => ["SLL\u{a0}", 0], 'SOS' => ["SOS\u{a0}", 0], 'SYP' => ["SYP\u{a0}", 0], 'TND' => ["TND\u{a0}", 3], 'TWD' => ["NT\$", 2], 'UGX' => ["UGX\u{a0}", 0], 'USD' => ["\$", 2], 'VND' => ["₫", 0], 'VUV' => ["VUV\u{a0}", 0], 'XAF' => ["FCFA\u{a0}", 0], 'XCD' => ["EC\$", 2], 'XCG' => ["Cg.\u{a0}", 2], 'XOF' => ["F CFA\u{a0}", 0], 'XPF' => ["CFPF\u{a0}", 0], 'YER' => ["YER\u{a0}", 0]];

    /** Options that change the text, with the value that both paths follow (null: only absent). */
    private const PLAIN_OPTIONS = [
        'signDisplay' => 'auto', 'currencyDisplay' => 'symbol', 'currencySign' => 'standard', 'roundingMode' => 'halfExpand',
        'roundingIncrement' => '1', 'roundingPriority' => 'auto', 'trailingZeroDisplay' => 'auto', 'numberingSystem' => 'latn',
        'compactDisplay' => 'short', 'unit' => null, 'unitDisplay' => null,
    ];

    private const ADVICE = 'Use the options style (decimal, percent, currency), currency, minimumFractionDigits, maximumFractionDigits, minimumSignificantDigits, maximumSignificantDigits, minimumIntegerDigits and useGrouping, or format the text with toFixed.';

    /** @var array<string, NumberFormatter> */
    private static array $formatters = [];

    public static function format(Interpreter $in, int|float $value, mixed $locales, mixed $options): string
    {
        // As in node, the locale list is read and checked before the options.
        $tags = Locale::requested($in, $locales);
        $get = static fn (string $name): mixed => $options instanceof JsObject ? $options->get($name) : JsUndefined::Value;
        $style = $get('style');
        $style = $style === JsUndefined::Value ? 'decimal' : $in->toStr($style);
        if (! in_array($style, ['decimal', 'percent', 'currency', 'unit'], true)) {
            throw $in->error('RangeError', "Value {$style} out of range for Number.prototype.toLocaleString options property style");
        }
        $unsupported = static fn (string $what): ProgramFault => ProgramFault::unsupported("toLocaleString with {$what}", $in->line(), self::ADVICE);
        if ($style === 'unit') {
            throw $unsupported("the style 'unit'");
        }
        foreach (self::PLAIN_OPTIONS as $name => $plain) {
            $given = $get($name);
            if ($given !== JsUndefined::Value && ($plain === null || $in->toStr($given) !== $plain)) {
                throw $unsupported("the option {$name}");
            }
        }
        $notation = $get('notation');
        $notation = $notation === JsUndefined::Value ? 'standard' : $in->toStr($notation);
        if (! in_array($notation, ['standard', 'scientific', 'engineering', 'compact'], true)) {
            throw $in->error('RangeError', "Value {$notation} out of range for Number.prototype.toLocaleString options property notation");
        }
        if ($notation !== 'standard' && $notation !== 'compact') {
            throw $unsupported("the notation '{$notation}'");
        }
        // GetBooleanOrStringNumberFormatOption: true is "always", a falsy value turns grouping off,
        // the strings "true" and "false" give the default, other strings must be min2, auto or always.
        $grouping = $get('useGrouping');
        if ($grouping === JsUndefined::Value || $grouping === true) {
            $grouping = true;
        } elseif (! Conv::truthy($grouping)) {
            $grouping = false;
        } else {
            $text = $in->toStr($grouping);
            if (! in_array($text, ['min2', 'auto', 'always', 'true', 'false'], true)) {
                throw $in->error('RangeError', "Value {$text} out of range for Number.prototype.toLocaleString options property useGrouping");
            }
            if ($text === 'min2') {
                throw $unsupported("useGrouping 'min2'");
            }
            $grouping = true;
        }
        $currency = null;
        if ($style === 'currency') {
            $code = $get('currency');
            if ($code === JsUndefined::Value) {
                throw $in->error('TypeError', 'Currency code is required with currency style.');
            }
            $currency = strtoupper($in->toStr($code));
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw $in->error('RangeError', 'Invalid currency code : '.$in->toStr($code));
            }
        }
        $digits = static function (string $name, int $min, int $max) use ($in, $get): ?int {
            $value = $get($name);
            if ($value === JsUndefined::Value) {
                return null;
            }
            $number = $in->toNum($value);
            if (is_nan((float) $number) || $number < $min || $number > $max) {
                throw $in->error('RangeError', "{$name} value is out of range.");
            }

            return (int) floor($number);
        };
        $settings = [
            'minFraction' => $digits('minimumFractionDigits', 0, 100),
            'maxFraction' => $digits('maximumFractionDigits', 0, 100),
            'minSignificant' => $digits('minimumSignificantDigits', 1, 21),
            'maxSignificant' => $digits('maximumSignificantDigits', 1, 21),
            'minInteger' => $digits('minimumIntegerDigits', 1, 21),
            'grouping' => $grouping,
            'compact' => $notation === 'compact',
        ];
        if ($settings['minFraction'] !== null && $settings['maxFraction'] !== null && $settings['minFraction'] > $settings['maxFraction']) {
            throw $in->error('RangeError', 'maximumFractionDigits value is out of range.');
        }
        // node takes the first tag of the list that it has; it has en and en-US.
        $tag = $tags[0] ?? 'en-US';
        // en-GB and en-CA write decimal and percent numbers as en-US does (CLDR: same symbols and grouping).
        $same = $style !== 'currency' && ! $settings['compact'] ? ['en', 'en-us', 'en-gb', 'en-ca'] : ['en', 'en-us'];
        if (! in_array(strtolower($tag), $same, true)) {
            throw $unsupported('the locale '.Text::cut($tag, 40));
        }
        if (! $settings['compact']) {
            return self::english($value, $style, $currency, $settings);
        }
        if (! Locale::intl()) {
            throw $unsupported("the notation 'compact' (the intl extension is not loaded)");
        }
        if (! defined(NumberFormatter::class.'::DECIMAL_COMPACT_SHORT')) {
            // The compact format of intl came in PHP 8.5. A decimal text in its place ("1,234,567"
            // for node's "1.2M") is a silent wrong answer (rule 13.1).
            throw $unsupported("the notation 'compact' (this needs PHP 8.5 or later with the intl extension)");
        }
        $locale = 'en_US';
        $key = $locale.'|'.$style.'|'.$currency.'|'.json_encode($settings);
        if (! isset(self::$formatters[$key]) && count(self::$formatters) >= Locale::CACHE_SIZE) {
            self::$formatters = [];
        }
        $formatter = self::$formatters[$key] ??= self::formatter($locale, $style, $currency, $settings);
        $text = $currency !== null ? $formatter->formatCurrency((float) $value, $currency) : $formatter->format($value);

        return $text === false ? Conv::numberToString($value) : $text;
    }

    /** @param  array<string, mixed>  $settings */
    private static function formatter(string $locale, string $style, ?string $currency, array $settings): NumberFormatter
    {
        // format() checks that DECIMAL_COMPACT_SHORT exists (PHP 8.5 or later) before compact gets here.
        $compact = $settings['compact'];
        $type = match (true) {
            $style === 'percent' => NumberFormatter::PERCENT,
            $style === 'currency' => NumberFormatter::CURRENCY,
            $compact => constant(NumberFormatter::class.'::DECIMAL_COMPACT_SHORT'),
            default => NumberFormatter::DECIMAL,
        };
        $formatter = new NumberFormatter($locale, $type);
        $formatter->setAttribute(NumberFormatter::ROUNDING_MODE, NumberFormatter::ROUND_HALFUP);
        if ($currency !== null) {
            $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        }
        $currencyDigits = $currency !== null ? $formatter->getAttribute(NumberFormatter::MAX_FRACTION_DIGITS) : 0;
        $defaultMin = $style === 'currency' ? $currencyDigits : 0;
        $defaultMax = match ($style) {
            'currency' => max($currencyDigits, $settings['minFraction'] ?? 0),
            'percent' => max(0, $settings['minFraction'] ?? 0),
            default => max(3, $settings['minFraction'] ?? 0),
        };
        if ($settings['minSignificant'] !== null || $settings['maxSignificant'] !== null) {
            $formatter->setAttribute(NumberFormatter::SIGNIFICANT_DIGITS_USED, 1);
            $formatter->setAttribute(NumberFormatter::MIN_SIGNIFICANT_DIGITS, $settings['minSignificant'] ?? 1);
            $formatter->setAttribute(NumberFormatter::MAX_SIGNIFICANT_DIGITS, $settings['maxSignificant'] ?? 21);
        } elseif (! $compact || $settings['minFraction'] !== null || $settings['maxFraction'] !== null) {
            $min = $settings['minFraction'] ?? min($defaultMin, $settings['maxFraction'] ?? $defaultMin);
            $max = $settings['maxFraction'] ?? max($defaultMax, $min);
            $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $min);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $max);
        }
        if ($settings['minInteger'] !== null) {
            $formatter->setAttribute(NumberFormatter::MIN_INTEGER_DIGITS, $settings['minInteger']);
        }
        if (! $settings['grouping']) {
            $formatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
        }

        return $formatter;
    }

    /**
     * en-US without intl, as ICU writes it: the shortest decimal form of the
     * number, rounded half away from zero to the fraction or significant
     * digits, then grouped by three.
     *
     * @param  array<string, mixed>  $settings  as format() builds them
     */
    public static function english(int|float $value, string $style, ?string $currency, array $settings): string
    {
        $value = (float) $value;
        $sign = ($value < 0 || ($value === 0.0 && fdiv(1, $value) < 0)) ? '-' : '';
        $prefix = $currency === null ? '' : (self::CURRENCIES[$currency][0] ?? $currency."\u{a0}");
        $suffix = $style === 'percent' ? '%' : '';
        if (! is_finite($value)) {
            // ICU puts the space after a currency code only before a digit.
            return (is_nan($value) ? '' : $sign).str_replace("\u{a0}", '', $prefix).(is_nan($value) ? 'NaN' : '∞').$suffix;
        }
        [$digits, $exponent] = $value === 0.0 ? ['0', 0] : Conv::shortestDigits(abs($value));
        if ($style === 'percent' && $digits !== '0') {
            $exponent += 2;
        }
        if ($settings['minSignificant'] !== null || $settings['maxSignificant'] !== null) {
            $minSignificant = $settings['minSignificant'] ?? 1;
            $maxSignificant = $settings['maxSignificant'] ?? 21;
            [$digits, $exponent] = self::round($digits, $exponent, $maxSignificant);
            [$integer, $fraction] = self::split($digits, $exponent);
            $fraction = rtrim($fraction, '0');
            // Significant digits shown: a zero counts its one "0"; leading zeros of a fraction do not count.
            $shown = match (true) {
                $digits === '0' => 1,
                $integer === '0' => strlen(ltrim($fraction, '0')),
                default => strlen($integer) + strlen($fraction),
            };
            if ($shown < $minSignificant) {
                $fraction .= str_repeat('0', $minSignificant - $shown);
            }
        } else {
            $currencyDigits = $currency === null ? 0 : (self::CURRENCIES[$currency][1] ?? 2);
            [$minDefault, $maxDefault] = match ($style) {
                'currency' => [$currencyDigits, $currencyDigits],
                'percent' => [0, 0],
                default => [0, 3],
            };
            $minFraction = $settings['minFraction'] ?? min($minDefault, $settings['maxFraction'] ?? $minDefault);
            $maxFraction = $settings['maxFraction'] ?? max($maxDefault, $minFraction);
            [$digits, $exponent] = self::round($digits, $exponent, $exponent + 1 + $maxFraction);
            [$integer, $fraction] = self::split($digits, $exponent);
            $fraction = str_pad(rtrim($fraction, '0'), $minFraction, '0');
        }
        $integer = str_pad($integer, $settings['minInteger'] ?? 1, '0', STR_PAD_LEFT);
        if ($settings['grouping']) {
            $integer = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integer);
        }

        return $sign.$prefix.$integer.($fraction === '' ? '' : '.'.$fraction).$suffix;
    }

    /**
     * Keeps the first $keep digits of a decimal (digits d0 d1 ... with d0 at
     * 10^exponent), rounded half away from zero. Fewer than one digit rounds
     * to 0 or to 1 at the next power of ten.
     *
     * @return array{0: string, 1: int}
     */
    private static function round(string $digits, int $exponent, int $keep): array
    {
        if ($digits === '0' || $keep >= strlen($digits)) {
            return [$digits, $exponent];
        }
        if ($keep < 0) {
            return ['0', 0];
        }
        $up = $digits[$keep] >= '5';
        $kept = substr($digits, 0, $keep);
        if (! $up) {
            $kept = rtrim($kept, '0');

            return $kept === '' ? ['0', 0] : [$kept, $exponent];
        }
        // Add one in the last kept place.
        $carry = 1;
        for ($i = strlen($kept) - 1; $i >= 0 && $carry === 1; $i--) {
            $digit = (int) $kept[$i] + 1;
            $carry = $digit === 10 ? 1 : 0;
            $kept[$i] = (string) ($digit % 10);
        }
        if ($carry === 1) {
            $kept = '1'.$kept;
            $exponent++;
        }
        $kept = rtrim($kept, '0');

        return [$kept === '' ? '1' : $kept, $exponent];
    }

    /**
     * The integer and fraction digits of a decimal.
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $digits, int $exponent): array
    {
        if ($digits === '0') {
            return ['0', ''];
        }
        if ($exponent < 0) {
            return ['0', str_repeat('0', -$exponent - 1).$digits];
        }
        $digits = str_pad($digits, $exponent + 1, '0');

        return [substr($digits, 0, $exponent + 1), substr($digits, $exponent + 1)];
    }
}
