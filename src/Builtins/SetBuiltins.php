<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsUndefined;

/** Set: values compare by SameValueZero; iteration follows insertion order and sees changes. */
final class SetBuiltins
{
    public static function install(Realm $realm): void
    {
        $realm->constructor(
            'Set',
            0,
            $realm->setProto,
            static fn (Interpreter $in): never => throw $in->error('TypeError', "Constructor Set requires 'new'"),
            static function (Interpreter $in, array $args): JsMap {
                $set = new JsMap($in->realm->setProto, true);
                $source = Args::at($args, 0);
                if ($source !== null && $source !== JsUndefined::Value) {
                    foreach ($in->iterate($source) as $value) {
                        $in->meter->step();
                        $set->add($value, $value);
                    }
                }

                return $set;
            },
        );

        $method = MapBuiltins::methodMaker($realm, $realm->setProto, true);
        $method('add', 1, static function (Interpreter $in, JsMap $self, array $args): JsMap {
            $in->meter->step();
            $value = Args::at($args, 0);
            $self->add($value, $value);

            return $self;
        });
        MapBuiltins::shared($method, true);

        $method('union', 1, static function (Interpreter $in, JsMap $self, array $args): JsMap {
            $other = self::other($in, Args::at($args, 0));
            $result = self::copy($in, $self);
            foreach ($other->entries() as [$key]) {
                $in->meter->step();
                $result->add($key, $key);
            }

            return $result;
        });
        $method('intersection', 1, static function (Interpreter $in, JsMap $self, array $args): JsMap {
            $other = self::other($in, Args::at($args, 0));
            $result = new JsMap($in->realm->setProto, true);
            [$walk, $check] = $self->size() <= $other->size() ? [$self, $other] : [$other, $self];
            foreach ($walk->entries() as [$key]) {
                $in->meter->step();
                if ($check->hasKey($key)) {
                    $result->add($key, $key);
                }
            }

            return $result;
        });
        $method('difference', 1, static function (Interpreter $in, JsMap $self, array $args): JsMap {
            $other = self::other($in, Args::at($args, 0));
            $result = new JsMap($in->realm->setProto, true);
            foreach ($self->entries() as [$key]) {
                $in->meter->step();
                if (! $other->hasKey($key)) {
                    $result->add($key, $key);
                }
            }

            return $result;
        });
        $method('symmetricDifference', 1, static function (Interpreter $in, JsMap $self, array $args): JsMap {
            $other = self::other($in, Args::at($args, 0));
            $result = self::copy($in, $self);
            foreach ($other->entries() as [$key]) {
                $in->meter->step();
                $self->hasKey($key) ? $result->remove($key) : $result->add($key, $key);
            }

            return $result;
        });
        $every = static function (Interpreter $in, JsMap $walk, JsMap $check, bool $want): bool {
            foreach ($walk->entries() as [$key]) {
                $in->meter->step();
                if ($check->hasKey($key) !== $want) {
                    return false;
                }
            }

            return true;
        };
        $method('isSubsetOf', 1, static fn (Interpreter $in, JsMap $self, array $args): bool => $every($in, $self, self::other($in, Args::at($args, 0)), true));
        $method('isSupersetOf', 1, static fn (Interpreter $in, JsMap $self, array $args): bool => $every($in, self::other($in, Args::at($args, 0)), $self, true));
        $method('isDisjointFrom', 1, static fn (Interpreter $in, JsMap $self, array $args): bool => $every($in, $self, self::other($in, Args::at($args, 0)), false));
    }

    private static function copy(Interpreter $in, JsMap $set): JsMap
    {
        $copy = new JsMap($in->realm->setProto, true);
        foreach ($set->entries() as [$key]) {
            $in->meter->step();
            $copy->add($key, $key);
        }

        return $copy;
    }

    private static function other(Interpreter $in, mixed $value): JsMap
    {
        if (! $value instanceof JsMap) {
            throw $in->error('TypeError', 'The argument must be a Set or a Map');
        }

        return $value;
    }
}
