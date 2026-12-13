<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;

/** Math. Math.random reads the random source of the host. */
final class MathBuiltins
{
    public static function install(Realm $realm): void
    {
        $math = $realm->newObject();
        foreach (['PI' => M_PI, 'E' => M_E, 'LN2' => M_LN2, 'LN10' => M_LN10, 'LOG2E' => M_LOG2E, 'LOG10E' => M_LOG10E, 'SQRT2' => M_SQRT2, 'SQRT1_2' => M_SQRT1_2] as $name => $value) {
            $math->setHidden($name, $value);
            $math->readonly[$name] = true;
        }

        $unary = [
            'abs' => static fn (float $x): float => abs($x),
            'ceil' => static fn (float $x): float => ceil($x),
            'floor' => static fn (float $x): float => floor($x),
            'trunc' => static fn (float $x): float => Conv::trunc($x),
            'round' => static fn (float $x): float => self::round($x),
            'sign' => static fn (float $x): float => is_nan($x) ? NAN : ($x > 0 ? 1.0 : ($x < 0 ? -1.0 : $x)),
            'sqrt' => static fn (float $x): float => $x < 0 ? NAN : sqrt($x),
            'cbrt' => Fdlibm::cbrt(...),
            'exp' => Fdlibm::exp(...),
            'expm1' => Fdlibm::expm1(...),
            'log' => Fdlibm::log(...),
            'log2' => Fdlibm::log2(...),
            'log10' => Fdlibm::log10(...),
            'log1p' => Fdlibm::log1p(...),
            'sin' => Fdlibm::sin(...),
            'cos' => Fdlibm::cos(...),
            'tan' => Fdlibm::tan(...),
            'asin' => Fdlibm::asin(...),
            'acos' => Fdlibm::acos(...),
            'atan' => Fdlibm::atan(...),
            'sinh' => Fdlibm::sinh(...),
            'cosh' => Fdlibm::cosh(...),
            'tanh' => Fdlibm::tanh(...),
            'asinh' => Fdlibm::asinh(...),
            'acosh' => Fdlibm::acosh(...),
            'atanh' => Fdlibm::atanh(...),
            'fround' => static fn (float $x): float => (float) unpack('g', pack('g', $x))[1],
        ];
        foreach ($unary as $name => $function) {
            $realm->method($math, $name, 1, static fn (Interpreter $in, mixed $self, array $args): int|float => Conv::normalizeFloat($function((float) $in->toNum(Args::at($args, 0)))));
        }
        $realm->method($math, 'pow', 2, static fn (Interpreter $in, mixed $self, array $args): int|float => $in->arithmetic('**', $in->toNum(Args::at($args, 0)), $in->toNum(Args::at($args, 1))));
        $realm->method($math, 'atan2', 2, static fn (Interpreter $in, mixed $self, array $args): int|float => Conv::normalizeFloat(Fdlibm::atan2((float) $in->toNum(Args::at($args, 0)), (float) $in->toNum(Args::at($args, 1)))));
        $realm->method($math, 'hypot', 2, static function (Interpreter $in, mixed $self, array $args): int|float {
            $values = [];
            foreach ($args as $arg) {
                $values[] = (float) $in->toNum($arg);
            }

            return Conv::normalizeFloat(Fdlibm::hypot($values));
        });
        $realm->method($math, 'max', 2, static fn (Interpreter $in, mixed $self, array $args): int|float => self::extreme($in, $args, true));
        $realm->method($math, 'min', 2, static fn (Interpreter $in, mixed $self, array $args): int|float => self::extreme($in, $args, false));
        $realm->method($math, 'random', 0, static fn (Interpreter $in, mixed $self, array $args): float => $in->realm->random->next());
        $realm->method($math, 'clz32', 1, static function (Interpreter $in, mixed $self, array $args): int {
            $n = Conv::toUint32($in->toNum(Args::at($args, 0)));

            return $n === 0 ? 32 : 31 - (int) floor(log($n, 2));
        });
        $realm->method($math, 'imul', 2, static fn (Interpreter $in, mixed $self, array $args): int => Conv::toInt32((Conv::toInt32($in->toNum(Args::at($args, 0))) * Conv::toInt32($in->toNum(Args::at($args, 1)))) & 0xFFFFFFFF));
        $math->tag = 'Math';
        $realm->defineGlobal('Math', $math);
    }

    /** Math.round: a tie rounds up, toward +Infinity. */
    private static function round(float $x): float
    {
        if (! is_finite($x)) {
            return $x;
        }
        $floor = floor($x);
        $result = $x - $floor >= 0.5 ? $floor + 1 : $floor;

        return $result == 0 && ($x < 0 || fdiv(1, $x) < 0) ? -0.0 : $result;
    }

    /** @param  list<mixed>  $args */
    private static function extreme(Interpreter $in, array $args, bool $max): int|float
    {
        $result = $max ? -INF : INF;
        foreach ($args as $arg) {
            $value = $in->toNum($arg);
            if (is_nan((float) $value)) {
                $result = NAN;
            } elseif (! is_nan((float) $result) && ($max ? $value > $result : $value < $result)) {
                $result = $value;
            } elseif ($value == 0 && $result == 0 && (fdiv(1, (float) $value) > 0) === $max) {
                $result = $value;
            }
        }

        return $result;
    }
}
