<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;
use CodeMode\Interpreter\Values\JsWeakCollection;

/**
 * WeakMap and WeakSet (SPEC.md rule 13.3: outside the profile, supported
 * where the outcome equals node). Programs and the conformance case
 * harness-integrity change their prototypes; the harness of this runtime
 * does not use them.
 */
final class WeakCollectionBuiltins
{
    public static function install(Realm $realm): void
    {
        foreach ([false, true] as $isSet) {
            $name = $isSet ? 'WeakSet' : 'WeakMap';
            $proto = new JsObject($realm->objectProto);
            $proto->tag = $name;
            $realm->constructor(
                $name,
                0,
                $proto,
                static fn (Interpreter $in): never => throw $in->error('TypeError', "Constructor {$name} requires 'new'"),
                static function (Interpreter $in, array $args) use ($proto, $isSet): JsWeakCollection {
                    $collection = new JsWeakCollection($proto, $isSet);
                    $source = Args::at($args, 0);
                    if ($source !== null && $source !== JsUndefined::Value) {
                        foreach ($in->iterate($source) as $item) {
                            $in->meter->step();
                            if ($isSet) {
                                self::add($in, $collection, $item, true);
                            } else {
                                if (! $item instanceof JsObject) {
                                    throw $in->error('TypeError', 'Iterator value '.$in->describeValue($item).' is not an entry object');
                                }
                                self::add($in, $collection, $item->get(0), $item->get(1));
                            }
                        }
                    }

                    return $collection;
                },
            );
            $self = static function (Interpreter $in, mixed $self, string $method) use ($name): JsWeakCollection {
                if (! $self instanceof JsWeakCollection || $self->isSet !== ($name === 'WeakSet')) {
                    throw $in->error('TypeError', "Method {$name}.prototype.{$method} called on incompatible receiver ".$in->describeValue($self));
                }

                return $self;
            };
            $realm->method($proto, 'has', 1, static function (Interpreter $in, mixed $this_, array $args) use ($self): bool {
                $key = Args::at($args, 0);

                return $key instanceof JsObject && isset($self($in, $this_, 'has')->entries[$key]);
            });
            $realm->method($proto, 'delete', 1, static function (Interpreter $in, mixed $this_, array $args) use ($self): bool {
                $collection = $self($in, $this_, 'delete');
                $key = Args::at($args, 0);
                if (! $key instanceof JsObject || ! isset($collection->entries[$key])) {
                    return false;
                }
                unset($collection->entries[$key]);

                return true;
            });
            if ($isSet) {
                $realm->method($proto, 'add', 1, static function (Interpreter $in, mixed $this_, array $args) use ($self): JsWeakCollection {
                    $collection = $self($in, $this_, 'add');
                    self::add($in, $collection, Args::at($args, 0), true);

                    return $collection;
                });
            } else {
                $realm->method($proto, 'get', 1, static function (Interpreter $in, mixed $this_, array $args) use ($self): mixed {
                    $collection = $self($in, $this_, 'get');
                    $key = Args::at($args, 0);

                    return $key instanceof JsObject && isset($collection->entries[$key]) ? $collection->entries[$key] : JsUndefined::Value;
                });
                $realm->method($proto, 'set', 2, static function (Interpreter $in, mixed $this_, array $args) use ($self): JsWeakCollection {
                    $collection = $self($in, $this_, 'set');
                    self::add($in, $collection, Args::at($args, 0), Args::at($args, 1));

                    return $collection;
                });
            }
        }
    }

    private static function add(Interpreter $in, JsWeakCollection $collection, mixed $key, mixed $value): void
    {
        if (! $key instanceof JsObject) {
            throw $in->error('TypeError', $collection->isSet ? 'Invalid value used in weak set' : 'Invalid value used as weak map key');
        }
        $in->meter->reserve(64);
        $collection->entries[$key] = $value;
    }
}
