<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\JsThrow;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsDate;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsRegExp;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsPromise;
use CodeMode\Interpreter\Values\JsUndefined;

/** Global values and functions: parseInt, parseFloat, isNaN, structuredClone, URI coding. */
final class GlobalFunctions
{
    public static function install(Realm $realm): void
    {
        $realm->defineGlobal('undefined', JsUndefined::Value);
        $realm->defineGlobal('NaN', NAN);
        $realm->defineGlobal('Infinity', INF);
        // Not writable and not configurable, as in an engine.
        $realm->global->readonly += ['undefined' => true, 'NaN' => true, 'Infinity' => true];

        $realm->defineGlobal('parseInt', $realm->function('parseInt', 2, static fn (Interpreter $in, mixed $self, array $args): int|float => self::parseInt($in->toStr(Args::at($args, 0)), Args::at($args, 1), $in)));
        $realm->defineGlobal('parseFloat', $realm->function('parseFloat', 1, static fn (Interpreter $in, mixed $self, array $args): int|float => self::parseFloat($in->toStr(Args::at($args, 0)))));
        $realm->defineGlobal('isNaN', $realm->function('isNaN', 1, static fn (Interpreter $in, mixed $self, array $args): bool => is_nan((float) $in->toNum(Args::at($args, 0)))));
        $realm->defineGlobal('isFinite', $realm->function('isFinite', 1, static fn (Interpreter $in, mixed $self, array $args): bool => is_finite((float) $in->toNum(Args::at($args, 0)))));
        $realm->defineGlobal('structuredClone', $realm->function('structuredClone', 1, static function (Interpreter $in, mixed $self, array $args): mixed {
            $seen = [];

            return self::cloneValue($in, Args::at($args, 0), $seen);
        }));
        $realm->defineGlobal('encodeURIComponent', $realm->function('encodeURIComponent', 1, static fn (Interpreter $in, mixed $self, array $args): string => self::encode($in, $in->toStr(Args::at($args, 0)), "-_.!~*'()")));
        $realm->defineGlobal('encodeURI', $realm->function('encodeURI', 1, static fn (Interpreter $in, mixed $self, array $args): string => self::encode($in, $in->toStr(Args::at($args, 0)), "-_.!~*'();/?:@&=+$,#")));
        $realm->defineGlobal('decodeURIComponent', $realm->function('decodeURIComponent', 1, static fn (Interpreter $in, mixed $self, array $args): string => self::decode($in, $in->toStr(Args::at($args, 0)), '')));
        $realm->defineGlobal('decodeURI', $realm->function('decodeURI', 1, static fn (Interpreter $in, mixed $self, array $args): string => self::decode($in, $in->toStr(Args::at($args, 0)), ';/?:@&=+$,#')));
    }

    public static function parseInt(string $text, mixed $radixValue, Interpreter $in): int|float
    {
        $text = Conv::trim($text, true, false);
        $sign = 1;
        if ($text !== '' && ($text[0] === '-' || $text[0] === '+')) {
            $sign = $text[0] === '-' ? -1 : 1;
            $text = substr($text, 1);
        }
        $radix = Conv::toInt32($in->toNum($radixValue));
        if ($radix === 0) {
            $radix = 10;
            if (preg_match('/^0x/i', $text) === 1) {
                $radix = 16;
                $text = substr($text, 2);
            }
        } elseif ($radix === 16 && preg_match('/^0x/i', $text) === 1) {
            $text = substr($text, 2);
        }
        if ($radix < 2 || $radix > 36) {
            return NAN;
        }
        $valid = substr('0123456789abcdefghijklmnopqrstuvwxyz', 0, $radix);
        $length = strspn(strtolower($text), $valid);
        if ($length === 0) {
            return NAN;
        }
        $digits = strtolower(substr($text, 0, $length));
        if ($radix !== 10) {
            $in->meter->ahead($length, 8);
        }
        $value = $radix === 10 ? Conv::stringToNumber($digits) : Conv::parseDigits($digits, $radix);
        $value ??= NAN;

        return $sign === -1 ? ($value === 0 ? -0.0 : -$value) : $value;
    }

    public static function parseFloat(string $text): int|float
    {
        $text = Conv::trim($text, true, false);
        if (preg_match('/^[+-]?(Infinity|(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?)/', $text, $m) !== 1) {
            return NAN;
        }
        if (str_ends_with($m[0], 'Infinity')) {
            return $m[0][0] === '-' ? -INF : INF;
        }

        return Conv::stringToNumber($m[0]);
    }

    /**
     * structuredClone by the HTML rules for the types this runtime has.
     * Arrays keep only their items; Error, RegExp, Date, Map and Set keep
     * their type; a function or promise is a DataCloneError.
     *
     * @param  array<int, JsObject>  $seen  clones by id of the original, for cycles
     */
    private static function cloneValue(Interpreter $in, mixed $value, array &$seen): mixed
    {
        if (! $value instanceof JsObject) {
            return $value;
        }
        $in->meter->step();
        $id = spl_object_id($value);
        if (isset($seen[$id])) {
            return $seen[$id];
        }
        if ($value instanceof JsFunction || $value instanceof JsPromise || $value instanceof JsIterator || $value instanceof \CodeMode\Interpreter\Values\JsWeakCollection) {
            $error = $in->makeError('Error', ($value instanceof JsFunction ? $in->toStr($value) : '#<'.($value->tag ?? $value->className()).'>').' could not be cloned.');
            $error->setHidden('name', 'DataCloneError');
            $error->setHidden('code', 25);

            throw new JsThrow($error);
        }
        if ($value instanceof \CodeMode\Interpreter\Values\JsPrimitiveWrapper) {
            $proto = match (true) {
                is_string($value->primitive) => $in->realm->stringProto,
                is_bool($value->primitive) => $in->realm->booleanProto,
                default => $in->realm->numberProto,
            };

            return $seen[$id] = new \CodeMode\Interpreter\Values\JsPrimitiveWrapper($proto, $value->primitive);
        }
        $in->meter->enter();
        try {
            if ($value instanceof JsArray) {
                $in->meter->reserve(count($value->items) * Meter::ITEM_BYTES);
                $clone = $seen[$id] = new JsArray($in->realm->arrayProto, [], $value->length);
                foreach ($value->items as $index => $item) {
                    $in->meter->step();
                    $clone->items[$index] = self::cloneValue($in, $item, $seen);
                }
                $extra = $value->nonIndexKeys();
                foreach ($extra as $key) {
                    $in->meter->step();
                    $clone->set($key, self::cloneValue($in, $value->get($key), $seen));
                }

                return $clone;
            }
            if ($value instanceof JsDate) {
                return $seen[$id] = $in->realm->newDate($value->time);
            }
            if ($value instanceof JsRegExp) {
                return $seen[$id] = $in->realm->newRegExp($value->source, $value->flags, true);
            }
            if ($value instanceof JsError) {
                $name = $in->toStr($value->get('name'));
                $clone = $seen[$id] = $in->makeError(isset($in->realm->errorProtos[$name]) ? $name : 'Error', $in->toStr($value->get('message')));
                foreach (['cause'] as $key) {
                    if ($value->hasOwn($key)) {
                        $clone->setHidden($key, self::cloneValue($in, $value->getOwn($key), $seen));
                    }
                }

                return $clone;
            }
            if ($value instanceof JsMap) {
                $clone = $seen[$id] = new JsMap($value->isSet ? $in->realm->setProto : $in->realm->mapProto, $value->isSet);
                foreach ($value->entries() as [$key, $item]) {
                    $in->meter->step();
                    $clone->put(self::cloneValue($in, $key, $seen), self::cloneValue($in, $item, $seen));
                }

                return $clone;
            }
            $clone = $seen[$id] = $in->realm->newObject();
            foreach ($in->ownKeysOf($value) as $key) {
                $in->meter->step();
                $propertyKey = Conv::key($key);
                $clone->set($propertyKey, self::cloneValue($in, $value->getOwn($propertyKey), $seen));
            }

            return $clone;
        } finally {
            $in->meter->leave();
        }
    }

    private static function encode(Interpreter $in, string $text, string $keep): string
    {
        $in->meter->work(strlen($text));
        if (\CodeMode\Interpreter\Runtime\Utf16::hasLone($text)) {
            throw $in->error('URIError', 'URI malformed');
        }
        $in->meter->reserve(strlen($text) * 3);
        $back = [];
        foreach (str_split($keep) as $char) {
            $back[sprintf('%%%02X', ord($char))] = $char;
        }

        return strtr(rawurlencode($text), $back);
    }

    private static function decode(Interpreter $in, string $text, string $reserved): string
    {
        $in->meter->ahead(strlen($text), 12);
        $in->meter->reserve(strlen($text));
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $text) === 1) {
            throw $in->error('URIError', 'URI malformed');
        }
        $decoded = preg_replace_callback('/(?:%[0-9A-Fa-f]{2})+/', static function (array $m) use ($reserved): string {
            $bytes = rawurldecode($m[0]);
            if ($reserved === '') {
                return $bytes;
            }
            $out = '';
            foreach (str_split($m[0], 3) as $index => $escape) {
                $out .= str_contains($reserved, $bytes[$index]) ? $escape : $bytes[$index];
            }

            return $out;
        }, $text) ?? $text;
        if (! mb_check_encoding($decoded, 'UTF-8')) {
            throw $in->error('URIError', 'URI malformed');
        }

        return $decoded;
    }
}
