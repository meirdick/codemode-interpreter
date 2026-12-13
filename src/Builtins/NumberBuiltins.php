<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;

/** Number and Number.prototype. */
final class NumberBuiltins
{
    public static function install(Realm $realm): void
    {
        $number = $realm->constructor(
            'Number',
            1,
            $realm->numberProto,
            static fn (Interpreter $in, mixed $self, array $args): int|float => $args === [] ? 0 : $in->toNum($args[0]),
            static fn (Interpreter $in, array $args): JsObject => new \CodeMode\Interpreter\Values\JsPrimitiveWrapper($in->realm->numberProto, $args === [] ? 0 : $in->toNum($args[0])),
        );
        foreach ([
            'MAX_SAFE_INTEGER' => Conv::MAX_SAFE,
            'MIN_SAFE_INTEGER' => -Conv::MAX_SAFE,
            'EPSILON' => 2.220446049250313e-16,
            'MAX_VALUE' => PHP_FLOAT_MAX,
            'MIN_VALUE' => 5e-324,
            'POSITIVE_INFINITY' => INF,
            'NEGATIVE_INFINITY' => -INF,
            'NaN' => NAN,
        ] as $name => $value) {
            $number->setHidden($name, $value);
        }
        $realm->method($number, 'isFinite', 1, static fn (Interpreter $in, mixed $self, array $args): bool => Conv::isNumber($value = Args::at($args, 0)) && is_finite((float) $value));
        $realm->method($number, 'isNaN', 1, static fn (Interpreter $in, mixed $self, array $args): bool => is_float($value = Args::at($args, 0)) && is_nan($value));
        $realm->method($number, 'isInteger', 1, static fn (Interpreter $in, mixed $self, array $args): bool => self::isInteger(Args::at($args, 0)));
        $realm->method($number, 'isSafeInteger', 1, static fn (Interpreter $in, mixed $self, array $args): bool => self::isInteger($value = Args::at($args, 0)) && abs($value) <= Conv::MAX_SAFE);
        $number->setHidden('parseFloat', $realm->global->get('parseFloat'));
        $number->setHidden('parseInt', $realm->global->get('parseInt'));

        $proto = $realm->numberProto;
        $realm->method($proto, 'valueOf', 0, static fn (Interpreter $in, mixed $self, array $args): int|float => self::value($in, $self));
        $realm->method($proto, 'toString', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $value = self::value($in, $self);
            $radix = Args::given($args, 0) ? Conv::toIntegerOrInfinity($in->toNum($args[0])) : 10;
            if ($radix < 2 || $radix > 36) {
                throw $in->error('RangeError', 'toString() radix must be between 2 and 36');
            }

            return $radix === 10 ? Conv::numberToString($value) : self::toRadix($value, (int) $radix);
        });
        $realm->method($proto, 'toFixed', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $digits = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
            if ($digits < 0 || $digits > 100) {
                throw $in->error('RangeError', 'toFixed() digits argument must be between 0 and 100');
            }

            return self::toFixed(self::value($in, $self), (int) $digits);
        });
        $realm->method($proto, 'toPrecision', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $value = self::value($in, $self);
            if (! Args::given($args, 0)) {
                return Conv::numberToString($value);
            }
            $precision = Conv::toIntegerOrInfinity($in->toNum($args[0]));
            if ($precision < 1 || $precision > 100) {
                throw $in->error('RangeError', 'toPrecision() argument must be between 1 and 100');
            }

            return self::toPrecision($value, (int) $precision);
        });
        $realm->method($proto, 'toExponential', 1, static function (Interpreter $in, mixed $self, array $args): string {
            $value = self::value($in, $self);
            if (! is_finite((float) $value)) {
                return Conv::numberToString($value);
            }
            if (Args::given($args, 0)) {
                $digits = Conv::toIntegerOrInfinity($in->toNum($args[0]));
                if ($digits < 0 || $digits > 100) {
                    throw $in->error('RangeError', 'toExponential() argument must be between 0 and 100');
                }
                [$mantissa, $exponent] = self::exponential((float) $value, (int) $digits);
                $text = ($value < 0 ? '-' : '').$mantissa[0].($digits > 0 ? '.'.substr($mantissa, 1) : '').'e'.$exponent;
            } else {
                [$digits, $exponent] = Conv::shortestDigits(abs((float) $value));
                $text = ($value < 0 ? '-' : '').$digits[0].(strlen($digits) > 1 ? '.'.substr($digits, 1) : '').'e'.$exponent;
            }

            return self::jsExponent($text);
        });
        $realm->method($proto, 'toLocaleString', 0, static fn (Interpreter $in, mixed $self, array $args): string => NumberFormat::format($in, self::value($in, $self), Args::at($args, 0), Args::at($args, 1)));
    }

    private static function isInteger(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    private static function value(Interpreter $in, mixed $self): int|float
    {
        if ($self instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper && Conv::isNumber($self->primitive)) {
            return $self->primitive;
        }
        if (! Conv::isNumber($self)) {
            throw $in->error('TypeError', 'Number.prototype method called on a value that is not a number');
        }

        return $self;
    }

    /**
     * Fixed-point text, rounding a tie away from zero as JavaScript does
     * (PHP's sprintf rounds an exact tie to even).
     */
    public static function toFixed(int|float $value, int $digits): string
    {
        if (! is_finite((float) $value) || abs($value) >= 1e21) {
            return Conv::numberToString($value);
        }
        $absolute = abs($value);
        $long = self::sprintf('f', min($digits + 25, 53), (float) $absolute);
        $cut = strpos($long, '.') + 1 + $digits;
        $tail = substr($long, $cut);
        $text = $tail !== '' && $tail[0] === '5' && trim(substr($tail, 1), '0') === ''
            ? self::incrementDecimal(rtrim(substr($long, 0, $cut), '.'))
            : self::sprintf('f', $digits, (float) $absolute);

        return ($value < 0 ? '-' : '').$text;
    }

    /**
     * sprintf %.Nf or %.Ne. PHP stops at 53 digits with a notice; more
     * digits are padded with zeros.
     */
    private static function sprintf(string $conversion, int $precision, float $value): string
    {
        $text = sprintf('%.'.min($precision, 53).$conversion, $value);
        if ($precision <= 53) {
            return $text;
        }
        $zeros = str_repeat('0', $precision - 53);

        return $conversion === 'f' ? $text.$zeros : (string) preg_replace('/e/', $zeros.'e', $text, 1);
    }

    /** Add one unit in the last place of a decimal string such as "1.24" or "2". */
    private static function incrementDecimal(string $text): string
    {
        $text = rtrim($text, '.');
        for ($i = strlen($text) - 1; $i >= 0; $i--) {
            if ($text[$i] === '.') {
                continue;
            }
            if ($text[$i] !== '9') {
                $text[$i] = (string) ((int) $text[$i] + 1);

                return $text;
            }
            $text[$i] = '0';
        }

        return '1'.$text;
    }

    private static function toPrecision(int|float $value, int $precision): string
    {
        if (! is_finite((float) $value)) {
            return Conv::numberToString($value);
        }
        if ($value == 0) {
            return $precision === 1 ? '0' : '0.'.str_repeat('0', $precision - 1);
        }
        [$digits, $exponent] = self::exponential((float) $value, $precision - 1);
        $sign = $value < 0 ? '-' : '';
        if ($exponent < -6 || $exponent >= $precision) {
            return $sign.$digits[0].($precision > 1 ? '.'.substr($digits, 1) : '').'e'.($exponent < 0 ? '-' : '+').abs($exponent);
        }
        if ($exponent >= 0) {
            $integer = substr($digits, 0, $exponent + 1);
            $fraction = substr($digits, $exponent + 1);

            return $sign.$integer.($fraction === '' ? '' : '.'.$fraction);
        }

        return $sign.'0.'.str_repeat('0', -$exponent - 1).$digits;
    }

    /**
     * The digits (1 + $fraction of them) and the decimal exponent of a
     * number, rounded on its exact decimal value. An exact tie rounds up,
     * as toPrecision and toExponential do (sprintf rounds a tie to even).
     *
     * @return array{0: string, 1: int}
     */
    private static function exponential(float $value, int $fraction): array
    {
        $long = self::sprintf('e', min($fraction + 30, 53), abs($value));
        [$mantissa, $exponent] = explode('e', $long);
        $all = str_replace('.', '', $mantissa);
        $exponent = (int) $exponent;
        $digits = substr($all, 0, $fraction + 1);
        $tail = substr($all, $fraction + 1);
        if ($tail !== '' && $tail[0] >= '5') {
            $digits = self::incrementDecimal($digits);
            if (strlen($digits) > $fraction + 1) {
                $digits = substr($digits, 0, $fraction + 1);
                $exponent++;
            }
        }

        return [$digits, $exponent];
    }

    /** PHP writes 1.5e+3; JavaScript writes 1.5e+3 too but never pads the exponent. */
    private static function jsExponent(string $text): string
    {
        return preg_replace_callback('/e([+-]?)(\d+)$/', static fn (array $m): string => 'e'.($m[1] === '-' ? '-' : '+').(int) $m[2], $text) ?? $text;
    }

    /** Number to text in a radix, as V8 writes it (DoubleToRadixCString): digits up to the precision of the double. */
    private static function toRadix(int|float $value, int $radix): string
    {
        if (! is_finite((float) $value)) {
            return Conv::numberToString($value);
        }
        $chars = '0123456789abcdefghijklmnopqrstuvwxyz';
        $value = (float) $value;
        $negative = $value < 0;
        if ($negative) {
            $value = -$value;
        }
        $integer = floor($value);
        $fraction = $value - $integer;
        $delta = max(0.5 * (Conv::nextDouble($value) - $value), Conv::nextDouble(0.0));
        $out = '';
        if ($fraction >= $delta) {
            $digits = [];
            do {
                $fraction *= $radix;
                $delta *= $radix;
                $digit = (int) $fraction;
                $digits[] = $digit;
                $fraction -= $digit;
                if ($fraction > 0.5 || ($fraction == 0.5 && ($digit & 1))) {
                    if ($fraction + $delta > 1) {
                        while (true) {
                            if ($digits === []) {
                                $integer += 1;
                                break;
                            }
                            $last = array_pop($digits);
                            if ($last + 1 < $radix) {
                                $digits[] = $last + 1;
                                break;
                            }
                        }
                        break;
                    }
                }
            } while ($fraction >= $delta);
            foreach ($digits as $digit) {
                $out .= $chars[$digit];
            }
            $out = $digits === [] ? '' : '.'.$out;
        }
        $integerText = '';
        while (Conv::binaryExponent($integer / $radix) > 0) {
            $integer /= $radix;
            $integerText = '0'.$integerText;
        }
        do {
            $remainder = fmod($integer, $radix);
            $integerText = $chars[(int) $remainder].$integerText;
            $integer = ($integer - $remainder) / $radix;
        } while ($integer > 0);

        return ($negative ? '-' : '').$integerText.$out;
    }
}
