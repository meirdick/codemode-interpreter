<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use CodeMode\Interpreter\Runtime\Meter;

/**
 * A JavaScript array. Items are keyed by index; a missing index is a hole.
 * Indices are 0 .. MAX_LENGTH - 1; a larger integer key is a plain
 * property, as in JavaScript.
 */
final class JsArray extends JsObject
{
    public const MAX_LENGTH = 4294967295;

    /** @var array<int, mixed> */
    public array $items;

    public int $length;

    /** @param  array<int, mixed>  $items */
    public function __construct(JsObject $proto, array $items = [], ?int $length = null)
    {
        parent::__construct($proto);
        $this->items = $items;
        $this->length = $length ?? count($items);
    }

    public function __destruct()
    {
        parent::__destruct();
        Teardown::park($this->items);
        $this->items = [];
    }

    public static function isIndex(int|string $key): bool
    {
        return is_int($key) && $key >= 0 && $key < self::MAX_LENGTH;
    }

    public function hasOwn(int|string $key): bool
    {
        if (self::isIndex($key)) {
            return isset($this->items[$key]) || array_key_exists($key, $this->items);
        }

        return $key === 'length' || parent::hasOwn($key);
    }

    public function getOwn(int|string $key): mixed
    {
        if (self::isIndex($key)) {
            return $this->items[$key];
        }

        return $key === 'length' ? $this->length : parent::getOwn($key);
    }

    /** For key "length" the caller passes a valid int length. */
    public function set(int|string $key, mixed $value): void
    {
        if (self::isIndex($key)) {
            $this->items[$key] = $value;
            if ($key >= $this->length) {
                $this->length = $key + 1;
            }

            return;
        }
        if ($key === 'length') {
            $this->setLength((int) $value);

            return;
        }
        parent::set($key, $value);
    }

    public function setLength(int $length): void
    {
        if ($length < $this->length) {
            if ($length === 0) {
                $this->items = [];
            } elseif (count($this->items) <= $this->length - $length) {
                foreach ($this->items as $index => $_) {
                    if ($index >= $length) {
                        unset($this->items[$index]);
                    }
                }
            } else {
                for ($index = $this->length - 1; $index >= $length; $index--) {
                    unset($this->items[$index]);
                }
            }
        }
        $this->length = $length;
    }

    public function delete(int|string $key): bool
    {
        if (self::isIndex($key)) {
            unset($this->items[$key]);

            return true;
        }

        return $key !== 'length' && parent::delete($key);
    }

    public function ownKeyCount(): int
    {
        return count($this->items) + parent::ownKeyCount();
    }

    public function ownKeys(): array
    {
        $keys = [];
        if (array_is_list($this->items)) {
            // No second list of the indices: a large array makes only its key strings.
            foreach ($this->items as $index => $_) {
                $keys[] = (string) $index;
            }
        } else {
            $indices = array_keys($this->items);
            sort($indices);
            foreach ($indices as $index) {
                $keys[] = (string) $index;
            }
        }
        $names = parent::ownKeys();

        return $names === [] ? $keys : [...$keys, ...$names];
    }

    /**
     * Own enumerable keys that are not indices, in insertion order.
     *
     * @return list<string>
     */
    public function nonIndexKeys(): array
    {
        return parent::ownKeys();
    }

    /** True when there are no holes and keys run 0..length-1 in order. */
    public function isPacked(): bool
    {
        return count($this->items) === $this->length && array_is_list($this->items);
    }

    /**
     * The items as a list, holes as undefined. The Meter pays one step per
     * item and, for a sparse array, the memory of the list before the list
     * exists: a.length = 1e9 never becomes a list of 1e9 values.
     *
     * @return list<mixed>
     */
    public function toList(Meter $meter): array
    {
        if ($this->isPacked()) {
            $meter->steps($this->length);

            return $this->items;
        }
        // Memory first: a list too big for the memory limit is that limit, not the step limit.
        $meter->reserve($this->length * Meter::LIST_ITEM_BYTES);
        $meter->steps($this->length);
        $list = [];
        for ($i = 0; $i < $this->length; $i++) {
            $list[] = array_key_exists($i, $this->items) ? $this->items[$i] : JsUndefined::Value;
        }

        return $list;
    }

    public function className(): string
    {
        return 'Array';
    }
}
