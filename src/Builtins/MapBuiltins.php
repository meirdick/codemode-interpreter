<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use Closure;
use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;
use Generator;

/** Map: keys compare by SameValueZero; iteration follows insertion order and sees changes. */
final class MapBuiltins
{
    public static function install(Realm $realm): void
    {
        $map = $realm->constructor(
            'Map',
            0,
            $realm->mapProto,
            static fn (Interpreter $in): never => throw $in->error('TypeError', "Constructor Map requires 'new'"),
            static function (Interpreter $in, array $args): JsMap {
                $map = new JsMap($in->realm->mapProto, false);
                $source = Args::at($args, 0);
                if ($source !== null && $source !== JsUndefined::Value) {
                    foreach ($in->iterate($source) as $entry) {
                        $in->meter->step();
                        if (! $entry instanceof JsObject) {
                            throw $in->error('TypeError', 'Iterator value '.$in->describeValue($entry).' is not an entry object');
                        }
                        $map->put($in->getProperty($entry, 0), $in->getProperty($entry, 1));
                    }
                }

                return $map;
            },
        );
        $realm->method($map, 'groupBy', 2, static function (Interpreter $in, mixed $self, array $args): JsMap {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 1), 'Map.groupBy');
            $groups = new JsMap($in->realm->mapProto, false);
            foreach ($in->iterate(Args::at($args, 0)) as $index => $item) {
                $in->meter->step();
                $key = $in->call($callback, JsUndefined::Value, [$item, $index]);
                $group = $groups->entry($key)[1] ?? null;
                if (! $group instanceof JsArray) {
                    $group = $in->realm->newArray();
                    $groups->put($key, $group);
                }
                $group->set($group->length, $item);
            }

            return $groups;
        });

        $method = self::methodMaker($realm, $realm->mapProto, false);
        // A stored null is a value: test the entry, not its value, for a missing key.
        $method('get', 1, static fn (Interpreter $in, JsMap $self, array $args): mixed => ($self->entry(Args::at($args, 0)) ?? [1 => JsUndefined::Value])[1]);
        $method('set', 2, static function (Interpreter $in, JsMap $self, array $args): JsMap {
            $in->meter->step();
            $self->put(Args::at($args, 0), Args::at($args, 1));

            return $self;
        });
        self::shared($method, false);
    }

    /**
     * Methods that Map and Set share.
     *
     * @param  Closure(string, int, Closure): void  $method
     */
    public static function shared(Closure $method, bool $isSet): void
    {
        $method('has', 1, static fn (Interpreter $in, JsMap $self, array $args): bool => $self->hasKey(Args::at($args, 0)));
        $method('delete', 1, static fn (Interpreter $in, JsMap $self, array $args): bool => $self->remove(Args::at($args, 0)));
        $method('clear', 0, static function (Interpreter $in, JsMap $self, array $args): JsUndefined {
            $self->clear();

            return JsUndefined::Value;
        });
        $method('forEach', 1, static function (Interpreter $in, JsMap $self, array $args) use ($isSet): JsUndefined {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), $isSet ? 'Set.prototype.forEach' : 'Map.prototype.forEach');
            foreach ($self->walk() as [$key, $value]) {
                $in->meter->step();
                $in->call($callback, Args::at($args, 1), [$isSet ? $key : $value, $key, $self]);
            }

            return JsUndefined::Value;
        });
        $method('keys', 0, static fn (Interpreter $in, JsMap $self, array $args): JsIterator => $in->realm->newIterator(self::walk($self, 0), $isSet ? 'Set Iterator' : 'Map Iterator'));
        $method('values', 0, static fn (Interpreter $in, JsMap $self, array $args): JsIterator => $in->realm->newIterator(self::walk($self, $isSet ? 0 : 1), $isSet ? 'Set Iterator' : 'Map Iterator'));
        $method('entries', 0, static fn (Interpreter $in, JsMap $self, array $args): JsIterator => $in->realm->newIterator(self::walk($self, 2, $in), $isSet ? 'Set Iterator' : 'Map Iterator'));
    }

    /**
     * A live walk over keys (0), values (1) or [key, value] arrays (2).
     *
     * @return Generator<int, mixed>
     */
    public static function walk(JsMap $map, int $part, ?Interpreter $in = null): Generator
    {
        foreach ($map->walk() as [$key, $value]) {
            yield match ($part) {
                0 => $key,
                1 => $value,
                default => $in?->realm->newArray($map->isSet ? [$key, $key] : [$key, $value]),
            };
        }
    }

    /** @return Closure(string, int, Closure): void */
    public static function methodMaker(Realm $realm, JsObject $proto, bool $isSet): Closure
    {
        $type = $isSet ? 'Set' : 'Map';

        return static function (string $name, int $arity, Closure $body) use ($realm, $proto, $isSet, $type): void {
            $realm->method($proto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body, $isSet, $type): mixed {
                if (! $self instanceof JsMap || $self->isSet !== $isSet) {
                    throw $in->error('TypeError', "Method {$type}.prototype.{$name} called on incompatible receiver ".$in->describeValue($self));
                }

                return $body($in, $self, $args);
            });
        };
    }
}
