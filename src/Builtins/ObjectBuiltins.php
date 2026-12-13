<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\JsThrow;
use CodeMode\Interpreter\Runtime\Text;
use CodeMode\Interpreter\Runtime\Utf16;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsPrimitiveWrapper;
use CodeMode\Interpreter\Values\JsRegExp;
use CodeMode\Interpreter\Values\JsClosure;
use CodeMode\Interpreter\Values\JsDateTimeFormat;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\Unavailable;
use CodeMode\Interpreter\Values\JsUndefined;

/** Object and Object.prototype. */
final class ObjectBuiltins
{
    public static function install(Realm $realm): void
    {
        $object = $realm->constructor(
            'Object',
            1,
            $realm->objectProto,
            static fn (Interpreter $in, mixed $self, array $args): mixed => self::coerce($in, Args::at($args, 0)),
            static fn (Interpreter $in, array $args): JsObject => self::coerce($in, Args::at($args, 0)),
        );

        $realm->method($object, 'keys', 1, static fn (Interpreter $in, mixed $self, array $args): JsArray => $in->realm->newArray(self::keys($in, Args::at($args, 0))));
        $realm->method($object, 'values', 1, static fn (Interpreter $in, mixed $self, array $args): JsArray => $in->realm->newArray(self::values($in, Args::at($args, 0))));
        $realm->method($object, 'entries', 1, static function (Interpreter $in, mixed $self, array $args): JsArray {
            $pairs = [];
            foreach (self::entries($in, Args::at($args, 0)) as $entry) {
                $pairs[] = $in->realm->newArray($entry);
            }

            return $in->realm->newArray($pairs);
        });
        $realm->method($object, 'fromEntries', 1, static function (Interpreter $in, mixed $self, array $args): JsObject {
            $result = $in->realm->newObject();
            foreach ($in->iterate(Args::at($args, 0)) as $entry) {
                $in->meter->step();
                if (! $entry instanceof JsObject) {
                    throw $in->error('TypeError', 'Iterator value '.$in->describeValue($entry).' is not an entry object');
                }
                $result->set($in->toKey($in->getProperty($entry, 0)), $in->getProperty($entry, 1));
            }

            return $result;
        });
        $realm->method($object, 'assign', 2, static function (Interpreter $in, mixed $self, array $args): JsObject {
            $target = Args::at($args, 0);
            if (! $target instanceof JsObject) {
                throw $in->error('TypeError', 'Object.assign needs an object as target');
            }
            foreach (array_slice($args, 1) as $source) {
                foreach ($in->ownEntries($source) as [$key, $value]) {
                    $in->meter->step();
                    $in->setProperty($target, Conv::key($key), $value);
                }
            }

            return $target;
        });
        foreach (['preventExtensions' => JsObject::NON_EXTENSIBLE, 'seal' => JsObject::SEALED, 'freeze' => JsObject::FROZEN] as $name => $level) {
            $realm->method($object, $name, 1, static function (Interpreter $in, mixed $self, array $args) use ($level): mixed {
                $target = Args::at($args, 0);
                if ($target instanceof JsObject) {
                    $target->integrity = max($target->integrity, $level);
                }

                return $target;
            });
        }
        foreach (['isExtensible' => JsObject::NON_EXTENSIBLE, 'isSealed' => JsObject::SEALED, 'isFrozen' => JsObject::FROZEN] as $name => $level) {
            $realm->method($object, $name, 1, static function (Interpreter $in, mixed $self, array $args) use ($name, $level): bool {
                $target = Args::at($args, 0);
                if (! $target instanceof JsObject) {
                    return $name !== 'isExtensible';
                }
                $reached = $target->integrity >= $level
                    || ($level !== JsObject::NON_EXTENSIBLE && $target->integrity >= JsObject::NON_EXTENSIBLE && $in->ownKeysOf($target, true) === [] && ! $target instanceof JsArray);

                return $name === 'isExtensible' ? ! $reached : $reached;
            });
        }
        $realm->method($object, 'create', 2, static function (Interpreter $in, mixed $self, array $args): JsObject {
            $proto = Args::at($args, 0);
            if ($proto !== null && ! $proto instanceof JsObject) {
                throw $in->error('TypeError', 'Object prototype may only be an Object or null');
            }
            if (Args::given($args, 1) && Args::at($args, 1) !== JsUndefined::Value) {
                // Node gives the object; a catchable TypeError here would let a catch take another branch.
                throw ProgramFault::unsupported('Object.create with property descriptors');
            }

            $object = new JsObject($proto);
            $in->notePrototype($object);

            return $object;
        });
        $realm->method($object, 'getPrototypeOf', 1, static function (Interpreter $in, mixed $self, array $args): mixed {
            $value = Args::at($args, 0);

            return match (true) {
                $value instanceof JsObject => $value->proto,
                is_string($value) => $in->realm->stringProto,
                Conv::isNumber($value) => $in->realm->numberProto,
                is_bool($value) => $in->realm->booleanProto,
                default => throw $in->error('TypeError', 'Cannot convert undefined or null to object'),
            };
        });
        $realm->method($object, 'hasOwn', 2, static fn (Interpreter $in, mixed $self, array $args): bool => self::hasOwn($in, Args::at($args, 0), Args::at($args, 1)));
        $realm->method($object, 'is', 2, static fn (Interpreter $in, mixed $self, array $args): bool => Conv::sameValue(Args::at($args, 0), Args::at($args, 1)));
        $realm->method($object, 'getOwnPropertyNames', 1, static fn (Interpreter $in, mixed $self, array $args): JsArray => $in->realm->newArray(self::ownNames($in, Args::at($args, 0))));
        $realm->method($object, 'getOwnPropertyDescriptor', 2, static fn (Interpreter $in, mixed $self, array $args): mixed => self::descriptor($in, Args::at($args, 0), $in->toKey(Args::at($args, 1))));
        $realm->method($object, 'getOwnPropertyDescriptors', 1, static function (Interpreter $in, mixed $self, array $args): JsObject {
            $value = Args::at($args, 0);
            $result = $in->realm->newObject();
            foreach (self::ownNames($in, $value) as $key) {
                $in->meter->step();
                $descriptor = self::descriptor($in, $value, Conv::key($key));
                if ($descriptor !== JsUndefined::Value) {
                    $result->set(Conv::key($key), $descriptor);
                }
            }

            return $result;
        });
        $realm->method($object, 'defineProperty', 3, static function (Interpreter $in, mixed $self, array $args): JsObject {
            [$target, $key, $descriptor] = [Args::at($args, 0), Args::at($args, 1), Args::at($args, 2)];
            if (! $target instanceof JsObject) {
                throw $in->error('TypeError', 'Object.defineProperty called on non-object');
            }
            if (! $descriptor instanceof JsObject) {
                throw $in->error('TypeError', 'Property description must be an object: '.$in->describeValue($descriptor));
            }
            self::define($in, $target, $in->toKey($key), $descriptor);

            return $target;
        });
        $realm->method($object, 'groupBy', 2, static function (Interpreter $in, mixed $self, array $args): JsObject {
            $callback = self::callback($in, Args::at($args, 1), 'Object.groupBy');
            $groups = new JsObject(null);
            foreach ($in->iterate(Args::at($args, 0)) as $index => $item) {
                $in->meter->step();
                $key = $in->toKey($in->call($callback, JsUndefined::Value, [$item, $index]));
                $group = $groups->hasOwn($key) ? $groups->getOwn($key) : null;
                if (! $group instanceof JsArray) {
                    $group = $in->realm->newArray();
                    $groups->set($key, $group);
                }
                $group->set($group->length, $item);
            }

            return $groups;
        });

        $proto = $realm->objectProto;
        $realm->method($proto, 'hasOwnProperty', 1, static fn (Interpreter $in, mixed $self, array $args): bool => self::hasOwn($in, $self, Args::at($args, 0)));
        $realm->method($proto, 'toString', 0, static fn (Interpreter $in, mixed $self, array $args): string => self::tag($self));
        $realm->method($proto, 'toLocaleString', 0, static fn (Interpreter $in, mixed $self, array $args): string => $in->toStr($self));
        $realm->method($proto, 'valueOf', 0, static fn (Interpreter $in, mixed $self, array $args): mixed => $self);
        $realm->method($proto, 'isPrototypeOf', 1, static function (Interpreter $in, mixed $self, array $args): bool {
            $value = Args::at($args, 0);
            for ($object = $value instanceof JsObject ? $value->proto : null; $object !== null; $object = $object->proto) {
                if ($object === $self) {
                    return true;
                }
            }

            return false;
        });
        $realm->method($proto, 'propertyIsEnumerable', 1, static function (Interpreter $in, mixed $self, array $args): bool {
            $key = $in->toKey(Args::at($args, 0));
            // node: console, tools, structuredClone and Date are enumerable globals.
            $in->guardExistence($self, $self === $in->realm->global ? null : $key, 'propertyIsEnumerable');

            return $self instanceof JsObject && $self->hasOwn($key) && ! isset($self->hidden[$key]);
        });
    }

    /**
     * Object.getOwnPropertyNames: every own string key, enumerable or not.
     *
     * @return list<string>
     */
    private static function ownNames(Interpreter $in, mixed $value): array
    {
        $in->guardExistence($value, null, 'Object.getOwnPropertyNames');
        if ($value instanceof JsObject) {
            $keys = $in->ownKeysOf($value, true);
            $in->meter->steps(count($keys));
        } else {
            $keys = array_column(self::entries($in, $value), 0);
        }
        if ($value instanceof JsArray || is_string($value)) {
            $keys[] = 'length';
        }
        if ($value instanceof JsFunction) {
            // length, name and prototype are own properties of a function, first, as in node.
            $first = $value->hasOwn('prototype') ? ['length', 'name', 'prototype'] : ['length', 'name'];
            $keys = [...$first, ...array_values(array_diff(array_map('strval', $keys), $first))];
        }
        $keys = array_map('strval', $keys);
        $path = $value instanceof JsObject ? $in->realm->paths[$value] ?? null : null;
        if ($path !== null && isset(NodeSurface::MEMBERS[$path])) {
            // A built-in of rule 13.4: node's order, also for the names that this runtime keeps outside the table.
            $rank = array_flip(NodeSurface::MEMBERS[$path]);
            usort($keys, static fn (string $a, string $b): int => ($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX));
        }
        $in->guardOwnNames($value, $keys);

        return $keys;
    }

    /**
     * Object.getOwnPropertyDescriptor. A data property gives node's four
     * fields. An absent global or built-in member (rules 13.4, 13.5) is an
     * accessor whose get and set end the run. A property that is an
     * accessor in node and data here, and an accessor that the program
     * defined, end the run with unsupported: this runtime cannot give
     * node's descriptor.
     */
    public static function descriptor(Interpreter $in, mixed $value, int|string $key): JsObject|JsUndefined
    {
        if ($value === null || $value === JsUndefined::Value) {
            throw $in->error('TypeError', 'Cannot convert undefined or null to object');
        }
        $in->guardExistence($value, $key, 'hasOwn');
        if (is_string($value)) {
            if ($key === 'length') {
                return self::data($in, Utf16::length($value), false, false, false);
            }
            if (is_int($key) && $key >= 0 && $key < Utf16::length($value)) {
                return self::data($in, Utf16::charAt($value, $key), false, true, false);
            }

            return JsUndefined::Value;
        }
        if (! $value instanceof JsObject) {
            return JsUndefined::Value;
        }
        if ($value instanceof JsPrimitiveWrapper && $value->isFixed($key)) {
            return self::data($in, $value->getOwn($key), false, $key !== 'length', false);
        }
        // Accessors of a prototype in node, own values here.
        if (($value instanceof JsMap && $key === 'size')
            || ($value instanceof JsRegExp && $key !== 'lastIndex' && ! array_key_exists($key, $value->props))
            || ($value instanceof JsDateTimeFormat && $key === 'format')) {
            return JsUndefined::Value;
        }
        if (! $value->hasOwn($key)) {
            return JsUndefined::Value;
        }
        $raw = $value->props[$key] ?? null;
        if ($raw instanceof Unavailable) {
            if (! $raw->accessor) {
                throw $raw->fault();
            }
            $fail = static fn (Interpreter $in, mixed $self, array $args): never => throw $raw->fault();
            $result = $in->realm->newObject();
            $result->set('get', $in->realm->function('get', 0, $fail));
            $result->set('set', $in->realm->function('set', 1, $fail));
            $result->set('enumerable', ! isset($value->hidden[$key]));
            $result->set('configurable', $in->isConfigurable($value, $key));

            return $result;
        }
        if ($value instanceof JsError && $key === 'stack') {
            throw ProgramFault::unsupported("Object.getOwnPropertyDescriptor of an error's stack", $in->line(), 'Read error.stack directly.');
        }
        $path = $in->realm->paths[$value] ?? null;
        if ($path !== null && is_string($key) && (NodeSurface::ATTRIBUTES[$path][$key] ?? 'd')[0] === 'a') {
            throw ProgramFault::unsupported("Object.getOwnPropertyDescriptor of {$path}.{$key}", $in->line(), 'Read the property directly.');
        }
        $enumerable = ! isset($value->hidden[$key]) && ! ($value instanceof JsFunction && ($key === 'name' || $key === 'length') && ! array_key_exists($key, $value->props));

        return self::data($in, $value->getOwn($key), $in->isWritable($value, $key), $enumerable, $in->isConfigurable($value, $key));
    }

    private static function data(Interpreter $in, mixed $value, bool $writable, bool $enumerable, bool $configurable): JsObject
    {
        $result = $in->realm->newObject();
        $result->set('value', $value);
        $result->set('writable', $writable);
        $result->set('enumerable', $enumerable);
        $result->set('configurable', $configurable);

        return $result;
    }

    /**
     * Object.defineProperty of a data property, with any mix of writable,
     * enumerable and configurable (ValidateAndApplyPropertyDescriptor). A
     * getter or setter is outside the profile (rule 13.3): the property
     * exists, and a read or write of it ends the run with unsupported.
     */
    private static function define(Interpreter $in, JsObject $target, int|string $key, JsObject $descriptor): void
    {
        $has = static fn (string $field): bool => $descriptor->has($field);
        $field = static fn (string $field): mixed => $in->getProperty($descriptor, $field);
        $accessor = $has('get') || $has('set');
        if ($accessor && ($has('value') || $has('writable'))) {
            throw $in->error('TypeError', 'Invalid property descriptor. Cannot both specify accessors and a value or writable attribute');
        }
        if ($target instanceof JsFunction && ($key === 'name' || $key === 'length') && ! array_key_exists($key, $target->props)) {
            // Give the function's own name or length a slot in the table: not writable, configurable.
            $target->props[$key] = $target->getOwn($key);
            $target->hidden[$key] = true;
            $target->readonly[$key] = true;
            $target->loose[$key] = true;
        } elseif ($target instanceof JsClosure && $key === 'prototype' && $target->hasOwn('prototype')) {
            $target->getOwn('prototype');
            $target->fixed['prototype'] = true;
        }
        $exists = $target->hasOwn($key);
        if ($exists && ($marker = $target->props[$key] ?? null) instanceof Unavailable) {
            if ($marker->accessor && ! $in->isConfigurable($target, $key)) {
                // A missing global of node is a non-configurable accessor there: any change is a TypeError,
                // a descriptor that changes nothing is no change (ValidateAndApplyPropertyDescriptor).
                $changes = $accessor || $has('value') || $has('writable')
                    || ($has('configurable') && Conv::truthy($field('configurable')))
                    || ($has('enumerable') && Conv::truthy($field('enumerable')) === isset($target->hidden[$key]));
                if ($changes) {
                    throw $in->error('TypeError', 'Cannot redefine property: '.Text::cut((string) $key));
                }

                return;
            }
            throw $marker->fault();
        }
        if (! $exists && $target->integrity >= JsObject::NON_EXTENSIBLE) {
            throw $in->error('TypeError', 'Cannot define property '.Text::cut((string) $key).', object is not extensible');
        }
        $writable = $exists && $in->isWritable($target, $key);
        $enumerable = $exists && ! isset($target->hidden[$key]);
        $configurable = $exists && $in->isConfigurable($target, $key);
        $newEnumerable = $has('enumerable') ? Conv::truthy($field('enumerable')) : $enumerable;
        $newConfigurable = $has('configurable') ? Conv::truthy($field('configurable')) : $configurable;
        $newWritable = $has('writable') ? Conv::truthy($field('writable')) : $writable;
        $redefine = static fn (): JsThrow => $in->error('TypeError', 'Cannot redefine property: '.Text::cut((string) $key));
        if ($exists && ! $configurable) {
            if ($accessor || $newConfigurable || $newEnumerable !== $enumerable) {
                throw $redefine();
            }
            if (! $writable && ($newWritable || ($has('value') && ! Conv::sameValue($field('value'), $target->getOwn($key))))) {
                throw $redefine();
            }
        }
        $virtual = ($target instanceof JsArray && ($key === 'length' || JsArray::isIndex($key)))
            || ($target instanceof JsPrimitiveWrapper && $target->isFixed($key))
            || ($target instanceof JsRegExp && $key !== 'lastIndex' && $target->hasOwn($key) && ! array_key_exists($key, $target->props));
        if ($accessor) {
            if ($virtual) {
                throw ProgramFault::unsupported('A getter or setter', $in->line());
            }
            $target->setUnavailable($key, new Unavailable('A getter or setter is not available in this runtime.'), $newEnumerable);
            unset($target->readonly[$key], $target->loose[$key], $target->fixed[$key]);
            if (! $newConfigurable) {
                $target->fixed[$key] = true;
            }
            $in->realm->accessors = true;

            return;
        }
        if ($virtual && ($newEnumerable !== $enumerable || $newWritable !== $writable || $newConfigurable !== $configurable)) {
            // An index, length or name that this runtime keeps outside the property table.
            throw ProgramFault::unsupported('Object.defineProperty that changes the attributes of '.Text::cut((string) $key), $in->line(), 'Assign the property instead.');
        }
        if ($has('value')) {
            if ($virtual) {
                $in->setProperty($target, $key, $field('value'));
            } else {
                $target->props[$key] = $field('value');
            }
        } elseif (! $exists) {
            $target->props[$key] = JsUndefined::Value;
        }
        if ($virtual) {
            return;
        }
        if ($newEnumerable) {
            unset($target->hidden[$key]);
        } else {
            $target->hidden[$key] = true;
        }
        unset($target->readonly[$key], $target->loose[$key], $target->fixed[$key]);
        if (! $newWritable) {
            $target->readonly[$key] = true;
            if ($newConfigurable) {
                $target->loose[$key] = true;
            }
        } elseif (! $newConfigurable) {
            $target->fixed[$key] = true;
        }
    }

    private static function coerce(Interpreter $in, mixed $value): JsObject
    {
        if ($value instanceof JsObject) {
            return $value;
        }
        if ($value === null || $value === JsUndefined::Value) {
            return $in->realm->newObject();
        }

        // A wrapper object, as Object("a") gives in JavaScript.
        return new \CodeMode\Interpreter\Values\JsPrimitiveWrapper(match (true) {
            is_string($value) => $in->realm->stringProto,
            is_bool($value) => $in->realm->booleanProto,
            default => $in->realm->numberProto,
        }, $value);
    }

    /**
     * Object.keys. An object with no Unavailable property gives its key
     * list with no [key, value] pairs: a quarter of the memory.
     *
     * @return list<string>
     */
    private static function keys(Interpreter $in, mixed $value): array
    {
        if ($value instanceof JsObject && ! $value->guarded) {
            $keys = $in->ownKeysOf($value);
            $in->meter->steps(count($keys));

            return $keys;
        }
        if (is_string($value)) {
            $length = Utf16::length($value);
            $in->meter->reserve($length * Meter::KEY_BYTES);
            $in->meter->steps($length);
            $keys = [];
            for ($index = 0; $index < $length; $index++) {
                $keys[] = (string) $index;
            }

            return $keys;
        }

        return array_column(self::entries($in, $value), 0);
    }

    /**
     * Object.values, with no [key, value] pairs for an object.
     *
     * @return list<mixed>
     */
    private static function values(Interpreter $in, mixed $value): array
    {
        if (! $value instanceof JsObject) {
            return array_column(self::entries($in, $value), 1);
        }
        $keys = $in->ownKeysOf($value);
        $in->meter->reserve(count($keys) * Meter::LIST_ITEM_BYTES);
        $values = [];
        foreach ($keys as $key) {
            $values[] = $value->getOwn(Conv::key($key));
        }
        $in->meter->steps(count($values));

        return $values;
    }

    /** @return list<array{0: string, 1: mixed}> */
    private static function entries(Interpreter $in, mixed $value): array
    {
        if ($value === null || $value === JsUndefined::Value) {
            throw $in->error('TypeError', 'Cannot convert undefined or null to object');
        }

        return $in->ownEntries($value);
    }

    private static function hasOwn(Interpreter $in, mixed $value, mixed $key): bool
    {
        $propertyKey = $in->toKey($key);
        $in->guardExistence($value, $propertyKey, 'hasOwn');
        if (is_string($value)) {
            return $propertyKey === 'length' || (is_int($propertyKey) && $propertyKey >= 0 && $propertyKey < \CodeMode\Interpreter\Runtime\Utf16::length($value));
        }
        if ($value instanceof JsDateTimeFormat && $propertyKey === 'format') {
            return false; // an accessor of Intl.DateTimeFormat.prototype in node
        }

        return $value instanceof JsObject && $value->hasOwn($propertyKey);
    }

    public static function tag(mixed $value): string
    {
        return '[object '.match (true) {
            $value === null => 'Null',
            $value === JsUndefined::Value => 'Undefined',
            is_string($value) => 'String',
            Conv::isNumber($value) => 'Number',
            is_bool($value) => 'Boolean',
            $value instanceof JsObject && ! $value instanceof JsFunction && $value->className() === 'Function' => 'Object',
            $value instanceof JsClosure && $value->async => 'AsyncFunction',
            $value instanceof JsObject => $value->tag ?? $value->className(),
        }.']';
    }

    public static function callback(Interpreter $in, mixed $value, string $method): JsFunction
    {
        if (! $value instanceof JsFunction) {
            throw $in->error('TypeError', $in->describeValue($value)." is not a function (argument of {$method})");
        }

        return $value;
    }
}
