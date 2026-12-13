<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use Closure;
use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsPrimitiveWrapper;
use CodeMode\Interpreter\Values\JsUndefined;
use Generator;

/**
 * Array and Array.prototype.
 *
 * - Methods that skip holes in JavaScript skip them here.
 * - Callback methods read the array live: a change made by the callback to
 *   a later item is seen, as in JavaScript.
 * - Methods that do not change the array also work on array-like objects
 *   (Array.prototype.map.call({ length: 2, 0: 'a', 1: 'b' }, f)).
 * - Every loop pays its steps; every list that grows pays its memory first.
 */
final class ArrayBuiltins
{
    /** A sparse array with fewer items than length / SPARSE is walked by its keys, not by every index. */
    private const SPARSE = 4;

    public static function install(Realm $realm): void
    {
        $make = static function (Interpreter $in, array $args): JsArray {
            if (count($args) === 1 && Conv::isNumber($args[0])) {
                $length = $args[0];
                if (is_float($length) && floor($length) === $length && $length >= 0 && $length < JsArray::MAX_LENGTH) {
                    $length = (int) $length;
                }
                if (! is_int($length) || $length < 0 || $length >= JsArray::MAX_LENGTH) {
                    throw $in->error('RangeError', 'Invalid array length');
                }

                return new JsArray($in->realm->arrayProto, [], $length);
            }

            return $in->realm->newArray($args);
        };
        $array = $realm->constructor('Array', 1, $realm->arrayProto, static fn (Interpreter $in, mixed $self, array $args): JsArray => $make($in, $args), $make);

        $realm->method($array, 'isArray', 1, static fn (Interpreter $in, mixed $self, array $args): bool => Args::at($args, 0) instanceof JsArray);
        $realm->method($array, 'of', 0, static fn (Interpreter $in, mixed $self, array $args): JsArray => $in->realm->newArray($args));
        $realm->method($array, 'from', 1, static function (Interpreter $in, mixed $self, array $args): JsArray {
            $source = Args::at($args, 0);
            if ($source === null || $source === JsUndefined::Value) {
                throw $in->error('TypeError', $in->describeValue($source).' is not iterable (cannot read property Symbol(Symbol.iterator))');
            }
            $mapper = Args::at($args, 1);
            if ($mapper !== JsUndefined::Value && ! $mapper instanceof JsFunction) {
                throw $in->error('TypeError', $in->describeValue($mapper).' is not a function');
            }
            if ($source instanceof JsArray || is_string($source) || $source instanceof JsMap || $source instanceof JsIterator) {
                $values = $in->iterate($source);
            } else {
                $object = $source instanceof JsObject ? $source : null;
                $length = $object === null ? 0 : self::length($in, $object);
                $in->meter->reserve($length * Meter::LIST_ITEM_BYTES);
                $in->meter->steps($length);
                $values = [];
                for ($i = 0; $i < $length; $i++) {
                    $values[] = $object === null ? JsUndefined::Value : $object->get($i);
                }
            }
            if ($mapper instanceof JsFunction) {
                $thisArg = Args::at($args, 2);
                foreach ($values as $index => $value) {
                    $values[$index] = $in->call($mapper, $thisArg, [$value, $index]);
                }
            }

            return $in->realm->newArray($values);
        });

        $proto = $realm->arrayProto;
        /** Methods that change the array: only on arrays. */
        $mutator = static function (string $name, int $arity, Closure $body) use ($realm, $proto): void {
            $realm->method($proto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body): mixed {
                if (! $self instanceof JsArray) {
                    throw $in->error('TypeError', "Array.prototype.{$name} called on a value that is not an array");
                }
                if ($self->integrity !== 0) {
                    throw $in->error('TypeError', $self->integrity === JsObject::NON_EXTENSIBLE
                        ? "Cannot add property {$self->length}, object is not extensible"
                        : "Cannot assign to read only property '0' of object '[object Array]'");
                }

                return $body($in, $self, $args);
            });
        };
        /** Methods that only read: on arrays and array-like objects. */
        $reader = static function (string $name, int $arity, Closure $body) use ($realm, $proto): void {
            $realm->method($proto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body): mixed {
                if ($self === null || $self === JsUndefined::Value) {
                    throw $in->error('TypeError', "Array.prototype.{$name} called on null or undefined");
                }
                // ToObject: a primitive becomes its wrapper object. concat keeps the wrapper as one item;
                // the other methods read a string as the list of its characters.
                $object = match (true) {
                    $self instanceof JsObject => $self,
                    is_string($self) && $name !== 'concat' => $in->realm->newArray($in->chars($self)),
                    is_string($self) => new JsPrimitiveWrapper($in->realm->stringProto, $self),
                    is_bool($self) => new JsPrimitiveWrapper($in->realm->booleanProto, $self),
                    is_int($self) || is_float($self) => new JsPrimitiveWrapper($in->realm->numberProto, $self),
                    default => $in->realm->newObject(),
                };

                return $body($in, $object, $args);
            });
        };

        $mutator('push', 1, static function (Interpreter $in, JsArray $self, array $args): int {
            $in->meter->steps(count($args));
            foreach ($args as $value) {
                $self->set($self->length, $value);
                $in->meter->grow(count($self->items));
            }

            return $self->length;
        });
        $mutator('pop', 0, static function (Interpreter $in, JsArray $self, array $args): mixed {
            if ($self->length === 0) {
                return JsUndefined::Value;
            }
            $value = $self->get($self->length - 1);
            $self->setLength($self->length - 1);

            return $value;
        });
        $mutator('shift', 0, static function (Interpreter $in, JsArray $self, array $args): mixed {
            if ($self->length === 0) {
                return JsUndefined::Value;
            }
            $list = $self->toList($in->meter);
            $value = array_shift($list);
            self::replace($self, $list);

            return $value;
        });
        $mutator('unshift', 1, static function (Interpreter $in, JsArray $self, array $args): int {
            $list = $self->toList($in->meter);
            $in->meter->reserve(count($args) * Meter::ITEM_BYTES);
            self::replace($self, [...$args, ...$list]);

            return $self->length;
        });
        $reader('slice', 2, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $length = self::length($in, $self);
            [$start, $end] = self::range($in, $length, $args, 0);
            $count = max(0, $end - $start);
            if ($self instanceof JsArray && $self->isPacked()) {
                $in->meter->steps($count);

                return $in->realm->newArray(array_slice($self->items, $start, $count));
            }
            $items = [];
            foreach (self::indices($in, $self, $start, $end) as $i) {
                $items[$i - $start] = self::get($self, $i);
            }

            return new JsArray($in->realm->arrayProto, $items, $count);
        });
        $mutator('splice', 2, static function (Interpreter $in, JsArray $self, array $args): JsArray {
            $list = $self->toList($in->meter);
            [$start, $deleteCount, $items] = self::spliceArgs($in, $self->length, $args);
            $removed = array_splice($list, $start, $deleteCount, $items);
            self::replace($self, $list);

            return $in->realm->newArray($removed);
        });
        $reader('toSpliced', 2, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $list = self::values($in, $self);
            [$start, $deleteCount, $items] = self::spliceArgs($in, count($list), $args);
            array_splice($list, $start, $deleteCount, $items);

            return $in->realm->newArray($list);
        });
        $reader('concat', 1, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $parts = [$self, ...$args];
            $total = 0;
            foreach ($parts as $part) {
                $total += $part instanceof JsArray ? count($part->items) : 1;
            }
            $in->meter->reserve($total * Meter::LIST_ITEM_BYTES);
            $in->meter->steps($total);
            $items = [];
            $length = 0;
            foreach ($parts as $part) {
                if ($part instanceof JsArray) {
                    if ($length + $part->length >= JsArray::MAX_LENGTH) {
                        throw $in->error('RangeError', 'Invalid array length');
                    }
                    foreach ($part->items as $index => $item) {
                        $items[$length + $index] = $item;
                    }
                    $length += $part->length;
                } else {
                    $items[$length++] = $part;
                }
            }
            if (! array_is_list($items)) {
                ksort($items);
            }

            return new JsArray($in->realm->arrayProto, $items, $length);
        });
        $reader('join', 1, static fn (Interpreter $in, JsObject $self, array $args): string => self::join($in, $self, Args::given($args, 0) && $args[0] !== JsUndefined::Value ? $in->toStr($args[0]) : ',', null));
        $reader('toString', 0, static fn (Interpreter $in, JsObject $self, array $args): string => self::join($in, $self, ',', null));
        $reader('toLocaleString', 0, static function (Interpreter $in, JsObject $self, array $args): string {
            Locale::check($in, Args::at($args, 0));

            return self::join($in, $self, ',', [Args::at($args, 0), Args::at($args, 1)]);
        });
        $mutator('reverse', 0, static function (Interpreter $in, JsArray $self, array $args): JsArray {
            $last = $self->length - 1;
            if ($self->isPacked()) {
                $in->meter->steps($self->length);
                $self->items = array_reverse($self->items);

                return $self;
            }
            $items = [];
            foreach (array_reverse(self::sortedItems($in, $self), true) as $index => $value) {
                $items[$last - $index] = $value;
            }
            $self->items = $items;

            return $self;
        });
        $reader('toReversed', 0, static fn (Interpreter $in, JsObject $self, array $args): JsArray => $in->realm->newArray(array_reverse(self::values($in, $self))));
        $reader('indexOf', 1, static function (Interpreter $in, JsObject $self, array $args): int {
            $search = Args::at($args, 0);
            $length = self::length($in, $self);
            $from = Args::given($args, 1) ? Conv::relativeIndex($in->toNum($args[1]), $length) : 0;
            foreach (self::indices($in, $self, $from, $length) as $i) {
                if (Conv::strictEquals(self::get($self, $i), $search)) {
                    return $i;
                }
            }

            return -1;
        });
        $reader('lastIndexOf', 1, static function (Interpreter $in, JsObject $self, array $args): int {
            $search = Args::at($args, 0);
            $length = self::length($in, $self);
            $from = count($args) > 1 ? Conv::clampInt(Conv::toIntegerOrInfinity($in->toNum($args[1])), -JsArray::MAX_LENGTH, JsArray::MAX_LENGTH) : $length - 1;
            if ($from < 0) {
                $from += $length;
            }
            foreach (self::indices($in, $self, 0, min($from, $length - 1) + 1, true) as $i) {
                if (Conv::strictEquals(self::get($self, $i), $search)) {
                    return $i;
                }
            }

            return -1;
        });
        $reader('includes', 1, static function (Interpreter $in, JsObject $self, array $args): bool {
            $search = Args::at($args, 0);
            $length = self::length($in, $self);
            $from = Args::given($args, 1) ? Conv::relativeIndex($in->toNum($args[1]), $length) : 0;
            if ($search === JsUndefined::Value && $self instanceof JsArray && count($self->items) < $length - $from) {
                return true;
            }
            foreach (self::indices($in, $self, $from, $length) as $i) {
                if (Conv::sameValueZero(self::get($self, $i), $search)) {
                    return true;
                }
            }

            return false;
        });
        foreach (['find' => false, 'findIndex' => false, 'findLast' => true, 'findLastIndex' => true] as $name => $fromEnd) {
            $reader($name, 1, static function (Interpreter $in, JsObject $self, array $args) use ($name, $fromEnd): mixed {
                $callback = ObjectBuiltins::callback($in, Args::at($args, 0), "Array.prototype.{$name}");
                $thisArg = Args::at($args, 1);
                $length = self::length($in, $self);
                for ($n = 0; $n < $length; $n++) {
                    $in->meter->step();
                    $i = $fromEnd ? $length - 1 - $n : $n;
                    $value = self::get($self, $i);
                    if (Conv::truthy($in->call($callback, $thisArg, [$value, $i, $self]))) {
                        return str_ends_with($name, 'Index') ? $i : $value;
                    }
                }

                return str_ends_with($name, 'Index') ? -1 : JsUndefined::Value;
            });
        }
        $reader('filter', 1, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Array.prototype.filter');
            $thisArg = Args::at($args, 1);
            $result = [];
            foreach (self::indices($in, $self) as $i) {
                $value = self::get($self, $i);
                if (Conv::truthy($in->call($callback, $thisArg, [$value, $i, $self]))) {
                    $result[] = $value;
                    $in->meter->grow(count($result));
                }
            }

            return $in->realm->newArray($result);
        });
        $reader('map', 1, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Array.prototype.map');
            $thisArg = Args::at($args, 1);
            $length = self::length($in, $self);
            // A packed array maps to a list; else the result has holes and is a hash.
            $in->meter->reserve(($self instanceof JsArray ? count($self->items) : $length) * ($self instanceof JsArray && $self->isPacked() ? Meter::LIST_ITEM_BYTES : Meter::ITEM_BYTES));
            $items = [];
            foreach (self::indices($in, $self) as $i) {
                $items[$i] = $in->call($callback, $thisArg, [self::get($self, $i), $i, $self]);
            }

            return new JsArray($in->realm->arrayProto, $items, $length);
        });
        $reader('forEach', 1, static function (Interpreter $in, JsObject $self, array $args): JsUndefined {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Array.prototype.forEach');
            $thisArg = Args::at($args, 1);
            foreach (self::indices($in, $self) as $i) {
                $in->call($callback, $thisArg, [self::get($self, $i), $i, $self]);
            }

            return JsUndefined::Value;
        });
        foreach (['some' => true, 'every' => false] as $name => $stopOn) {
            $reader($name, 1, static function (Interpreter $in, JsObject $self, array $args) use ($name, $stopOn): bool {
                $callback = ObjectBuiltins::callback($in, Args::at($args, 0), "Array.prototype.{$name}");
                $thisArg = Args::at($args, 1);
                foreach (self::indices($in, $self) as $i) {
                    if (Conv::truthy($in->call($callback, $thisArg, [self::get($self, $i), $i, $self])) === $stopOn) {
                        return $stopOn;
                    }
                }

                return ! $stopOn;
            });
        }
        foreach (['reduce' => false, 'reduceRight' => true] as $name => $fromEnd) {
            $reader($name, 1, static function (Interpreter $in, JsObject $self, array $args) use ($name, $fromEnd): mixed {
                $callback = ObjectBuiltins::callback($in, Args::at($args, 0), "Array.prototype.{$name}");
                $indices = self::indices($in, $self, 0, null, $fromEnd);
                if (count($args) >= 2) {
                    $accumulator = $args[1];
                } else {
                    if (! $indices->valid()) {
                        throw $in->error('TypeError', 'Reduce of empty array with no initial value');
                    }
                    $accumulator = self::get($self, $indices->current());
                    $indices->next();
                }
                for (; $indices->valid(); $indices->next()) {
                    $i = $indices->current();
                    $accumulator = $in->call($callback, JsUndefined::Value, [$accumulator, self::get($self, $i), $i, $self]);
                }

                return $accumulator;
            });
        }
        $mutator('sort', 1, static function (Interpreter $in, JsArray $self, array $args): JsArray {
            self::replace($self, self::sorted($in, self::presentValues($in, $self), Args::at($args, 0), true), $self->length);

            return $self;
        });
        $reader('toSorted', 1, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $comparator = Args::at($args, 0);
            self::checkComparator($in, $comparator);

            return $in->realm->newArray(self::sorted($in, self::values($in, $self), $comparator));
        });
        $reader('flat', 0, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $depth = Args::given($args, 0) ? Conv::toIntegerOrInfinity($in->toNum($args[0])) : 1;
            $result = [];
            self::flatten($in, $self, $depth, $result);

            return $in->realm->newArray($result);
        });
        $reader('flatMap', 1, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Array.prototype.flatMap');
            $thisArg = Args::at($args, 1);
            $result = [];
            foreach (self::indices($in, $self) as $i) {
                $mapped = $in->call($callback, $thisArg, [self::get($self, $i), $i, $self]);
                if ($mapped instanceof JsArray) {
                    self::flatten($in, $mapped, 0, $result);
                } else {
                    $result[] = $mapped;
                    $in->meter->grow(count($result));
                }
            }

            return $in->realm->newArray($result);
        });
        $reader('at', 1, static function (Interpreter $in, JsObject $self, array $args): mixed {
            $length = self::length($in, $self);
            $index = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
            if ($index < 0) {
                $index += $length;
            }

            return $index < 0 || $index >= $length ? JsUndefined::Value : self::get($self, (int) $index);
        });
        $reader('with', 2, static function (Interpreter $in, JsObject $self, array $args): JsArray {
            $length = self::length($in, $self);
            $index = Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)));
            if ($index < 0) {
                $index += $length;
            }
            if ($index < 0 || $index >= $length) {
                throw $in->error('RangeError', 'Invalid index : '.Conv::numberToString(Conv::toIntegerOrInfinity($in->toNum(Args::at($args, 0)))));
            }
            $list = self::values($in, $self);
            $list[(int) $index] = Args::at($args, 1);

            return $in->realm->newArray($list);
        });
        $mutator('fill', 1, static function (Interpreter $in, JsArray $self, array $args): JsArray {
            [$start, $end] = self::range($in, $self->length, $args, 1);
            // A fill that starts inside a list or at its end keeps a list; else the items become a hash.
            $list = $start <= count($self->items) && array_is_list($self->items);
            $in->meter->reserve(max(0, $end - $start) * ($list ? Meter::LIST_ITEM_BYTES : Meter::ITEM_BYTES));
            $in->meter->steps(max(0, $end - $start));
            for ($i = $start; $i < $end; $i++) {
                $self->items[$i] = Args::at($args, 0);
            }
            if (! array_is_list($self->items)) {
                ksort($self->items);
            }

            return $self;
        });
        $mutator('copyWithin', 2, static function (Interpreter $in, JsArray $self, array $args): JsArray {
            $length = $self->length;
            $target = Conv::relativeIndex($in->toNum(Args::at($args, 0)), $length);
            [$start, $end] = self::range($in, $length, $args, 1);
            $count = min($end - $start, $length - $target);
            if ($count <= 0) {
                return $self;
            }
            $in->meter->steps($count);
            $copy = [];
            for ($i = 0; $i < $count; $i++) {
                $copy[$i] = array_key_exists($start + $i, $self->items) ? [$self->items[$start + $i]] : null;
            }
            foreach ($copy as $i => $item) {
                if ($item === null) {
                    unset($self->items[$target + $i]);
                } else {
                    $self->items[$target + $i] = $item[0];
                }
            }
            if (! array_is_list($self->items)) {
                ksort($self->items);
            }

            return $self;
        });
        $reader('keys', 0, static fn (Interpreter $in, JsObject $self, array $args): JsIterator => $in->realm->newIterator(self::live($in, $self, 0), 'Array Iterator'));
        $reader('values', 0, static fn (Interpreter $in, JsObject $self, array $args): JsIterator => $in->realm->newIterator(self::live($in, $self, 1), 'Array Iterator'));
        $reader('entries', 0, static fn (Interpreter $in, JsObject $self, array $args): JsIterator => $in->realm->newIterator(self::live($in, $self, 2), 'Array Iterator'));
    }

    public static function length(Interpreter $in, JsObject $object): int
    {
        if ($object instanceof JsArray) {
            return $object->length;
        }
        $length = Conv::toIntegerOrInfinity($in->toNum($object->get('length')));

        return (int) max(0, min($length, JsArray::MAX_LENGTH - 1));
    }

    private static function has(JsObject $object, int $index): bool
    {
        return $object instanceof JsArray ? array_key_exists($index, $object->items) : $object->has($index);
    }

    private static function get(JsObject $object, int $index): mixed
    {
        if ($object instanceof JsArray) {
            return $object->items[$index] ?? (array_key_exists($index, $object->items) ? null : JsUndefined::Value);
        }

        return $object->get($index);
    }

    /**
     * The indices from $start to $end (not included) that have an item, read
     * live: an item that is deleted before its turn is skipped. One step
     * each. A sparse array is walked by its keys.
     *
     * @return Generator<int, int>
     */
    private static function indices(Interpreter $in, JsObject $object, int $start = 0, ?int $end = null, bool $reverse = false): Generator
    {
        $end ??= self::length($in, $object);
        if ($end <= $start) {
            return;
        }
        if ($object instanceof JsArray && $end - $start > 1024 && count($object->items) * self::SPARSE < $end - $start) {
            $keys = array_keys(self::sortedItems($in, $object));
            if ($reverse) {
                $keys = array_reverse($keys);
            }
            foreach ($keys as $index) {
                $in->meter->step();
                if ($index >= $start && $index < $end && array_key_exists($index, $object->items)) {
                    yield $index;
                }
            }

            return;
        }
        $last = $end - 1;
        for ($n = $start; $n <= $last; $n++) {
            $in->meter->step();
            $index = $reverse ? $last - ($n - $start) : $n;
            if (self::has($object, $index)) {
                yield $index;
            }
        }
    }

    /**
     * Every index read, holes as undefined, paid before the list exists.
     *
     * @return list<mixed>
     */
    private static function values(Interpreter $in, JsObject $object): array
    {
        if ($object instanceof JsArray) {
            return $object->toList($in->meter);
        }
        $length = self::length($in, $object);
        $in->meter->reserve($length * Meter::LIST_ITEM_BYTES);
        $in->meter->steps($length);
        $list = [];
        for ($i = 0; $i < $length; $i++) {
            $list[] = $object->get($i);
        }

        return $list;
    }

    /** @return list<mixed> the items that exist, in index order */
    private static function presentValues(Interpreter $in, JsArray $array): array
    {
        $in->meter->steps(count($array->items));

        return array_values(self::sortedItems($in, $array));
    }

    /** @return array<int, mixed> items below length, in index order */
    private static function sortedItems(Interpreter $in, JsArray $array): array
    {
        $items = $array->items;
        if (! array_is_list($items)) {
            $in->meter->steps(count($items));
            ksort($items);
        }

        return $items;
    }

    /**
     * A live walk for keys (0), values (1) and entries (2).
     *
     * @return Generator<int, mixed>
     */
    private static function live(Interpreter $in, JsObject $object, int $part): Generator
    {
        for ($i = 0; $i < self::length($in, $object); $i++) {
            yield match ($part) {
                0 => $i,
                1 => self::get($object, $i),
                default => $in->realm->newArray([$i, self::get($object, $i)]),
            };
        }
    }

    /** @param  list<mixed>  $list */
    private static function replace(JsArray $array, array $list, ?int $length = null): void
    {
        $array->items = $list;
        $array->length = $length ?? count($list);
    }

    /**
     * Start and end of a range argument pair, as slice and fill read them.
     *
     * @param  list<mixed>  $args
     * @return array{0: int, 1: int}
     */
    private static function range(Interpreter $in, int $length, array $args, int $offset): array
    {
        $start = Args::given($args, $offset) ? Conv::relativeIndex($in->toNum($args[$offset]), $length) : 0;
        $end = Args::given($args, $offset + 1) ? Conv::relativeIndex($in->toNum($args[$offset + 1]), $length) : $length;

        return [$start, $end];
    }

    /**
     * @param  list<mixed>  $args
     * @return array{0: int, 1: int, 2: list<mixed>}
     */
    private static function spliceArgs(Interpreter $in, int $length, array $args): array
    {
        $start = Conv::relativeIndex($in->toNum(Args::at($args, 0)), $length);
        $deleteCount = match (true) {
            count($args) === 0 => 0,
            count($args) === 1 => $length - $start,
            default => (int) max(0, min(Conv::toIntegerOrInfinity($in->toNum($args[1])), $length - $start)),
        };

        return [$start, $deleteCount, array_slice($args, 2)];
    }

    /** @param  list<mixed>|null  $locale  the arguments of toLocaleString for each item, or null for join */
    private static function join(Interpreter $in, JsObject $array, string $separator, ?array $locale): string
    {
        $length = self::length($in, $array);
        $in->meter->reserve(($length - 1) * strlen($separator));
        $in->meter->steps($length);
        $parts = [];
        $total = 0;
        for ($i = 0; $i < $length; $i++) {
            $value = self::get($array, $i);
            if ($value === null || $value === JsUndefined::Value) {
                $part = '';
            } elseif ($locale !== null) {
                $part = $in->toStr($in->call($in->getProperty($value, 'toLocaleString'), $value, $locale));
            } else {
                $part = $in->toStr($value);
            }
            $total += strlen($part) + strlen($separator);
            if ($total > 65536) {
                $in->meter->reserve($total);
            }
            $parts[] = $part;
        }

        return \CodeMode\Interpreter\Runtime\Utf16::normalize(implode($separator, $parts));
    }

    /** @param  list<mixed>  $result */
    private static function flatten(Interpreter $in, JsObject $array, int|float $depth, array &$result): void
    {
        $in->meter->enter();
        try {
            foreach (self::indices($in, $array) as $i) {
                $value = self::get($array, $i);
                if ($value instanceof JsArray && $depth > 0) {
                    self::flatten($in, $value, $depth - 1, $result);
                } else {
                    $result[] = $value;
                    $in->meter->grow(count($result));
                }
            }
        } finally {
            $in->meter->leave();
        }
    }

    private static function checkComparator(Interpreter $in, mixed $comparator): void
    {
        if ($comparator !== JsUndefined::Value && ! $comparator instanceof JsFunction) {
            throw $in->error('TypeError', 'The comparison function must be a function or undefined');
        }
    }

    /**
     * A stable merge sort. Without a comparator items compare as strings
     * (by UTF-16 code units); undefined goes last.
     *
     * @param  list<mixed>  $values
     * @return list<mixed>
     */
    private static function sorted(Interpreter $in, array $values, mixed $comparator, bool $inPlace = false): array
    {
        self::checkComparator($in, $comparator);
        $defined = [];
        $undefinedCount = 0;
        foreach ($values as $value) {
            if ($value === JsUndefined::Value) {
                $undefinedCount++;
            } else {
                $defined[] = $value;
            }
        }
        if ($comparator instanceof JsFunction) {
            $compare = static function (mixed $a, mixed $b) use ($in, $comparator): int|float {
                $order = $in->toNum($in->call($comparator, JsUndefined::Value, [$a, $b]));

                return is_nan((float) $order) ? 0 : $order;
            };
            $sorted = self::timSort($in, $defined, $compare, $inPlace);
        } else {
            $keyed = [];
            foreach ($defined as $value) {
                $keyed[] = [Conv::utf16SortKey($in->toStr($value)), $value];
            }
            $sorted = array_column(self::timSort($in, $keyed, static fn (array $a, array $b): int => strcmp($a[0], $b[0]), $inPlace), 1);
        }

        return $undefinedCount === 0 ? $sorted : [...$sorted, ...array_fill(0, $undefinedCount, JsUndefined::Value)];
    }

    /**
     * Rule 13.10: V8's TimSort (TimSort), with one step charged per comparator call.
     *
     * @param  list<mixed>  $values
     * @param  Closure(mixed, mixed): (int|float)  $compare  below 0 when the first value sorts first
     * @return list<mixed>
     */
    private static function timSort(Interpreter $in, array $values, Closure $compare, bool $inPlace): array
    {
        return TimSort::sort(
            $values,
            static function (mixed $a, mixed $b) use ($in, $compare): int|float {
                $in->meter->step();

                return $compare($a, $b);
            },
            static fn (int $items) => $in->meter->reserve($items * Meter::LIST_ITEM_BYTES),
            $inPlace,
        );
    }
}
