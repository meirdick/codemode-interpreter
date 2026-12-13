<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use Generator;

/**
 * Map and Set. Entries keep insertion order; keys compare by SameValueZero.
 * Each entry has a slot number in insertion order. A walk reads the slots
 * one by one, so it sees entries added or deleted while it runs, as in
 * JavaScript.
 */
final class JsMap extends JsObject
{
    /** @var array<string, int> hash => slot */
    private array $index = [];

    /** @var array<int, array{0: mixed, 1: mixed}> slot => [key, value]; deleted slots are unset */
    private array $slots = [];

    private int $nextSlot = 0;

    /** Walks that have not ended. While there are any, slots are not renumbered. */
    private int $walks = 0;

    public function __construct(JsObject $proto, public readonly bool $isSet)
    {
        parent::__construct($proto);
    }

    public function __destruct()
    {
        parent::__destruct();
        Teardown::park($this->slots);
        $this->slots = [];
        $this->index = [];
    }

    public function hasOwn(int|string $key): bool
    {
        return $key === 'size' || parent::hasOwn($key);
    }

    public function getOwn(int|string $key): mixed
    {
        return $key === 'size' ? count($this->index) : parent::getOwn($key);
    }

    public function size(): int
    {
        return count($this->index);
    }

    public function hasKey(mixed $key): bool
    {
        return isset($this->index[self::hash($key)]);
    }

    /** @return array{0: mixed, 1: mixed}|null */
    public function entry(mixed $key): ?array
    {
        $slot = $this->index[self::hash($key)] ?? null;

        return $slot === null ? null : $this->slots[$slot];
    }

    /** Set a value. A new key goes last; -0 becomes +0. */
    public function put(mixed $key, mixed $value): void
    {
        if (is_float($key) && $key == 0) {
            $key = 0;
        }
        $hash = self::hash($key);
        $slot = $this->index[$hash] ?? null;
        if ($slot !== null) {
            $this->slots[$slot][1] = $value;

            return;
        }
        $this->index[$hash] = $this->nextSlot;
        $this->slots[$this->nextSlot++] = [$key, $value];
    }

    /** Add a key only when it is not there. */
    public function add(mixed $key, mixed $value): void
    {
        if (! $this->hasKey($key)) {
            $this->put($key, $value);
        }
    }

    public function remove(mixed $key): bool
    {
        $hash = self::hash($key);
        $slot = $this->index[$hash] ?? null;
        if ($slot === null) {
            return false;
        }
        unset($this->index[$hash], $this->slots[$slot]);
        if ($this->walks === 0 && $this->nextSlot > 64 && count($this->slots) * 2 < $this->nextSlot) {
            $this->renumber();
        }

        return true;
    }

    public function clear(): void
    {
        $this->index = [];
        $this->slots = [];
        if ($this->walks === 0) {
            $this->nextSlot = 0;
        }
    }

    /**
     * The entries now, in order: a snapshot.
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    public function entries(): array
    {
        return array_values($this->slots);
    }

    /**
     * A live walk: [key, value] pairs in order, including entries that are
     * added while the walk runs.
     *
     * @return Generator<int, array{0: mixed, 1: mixed}>
     */
    public function walk(): Generator
    {
        $this->walks++;
        try {
            for ($slot = 0; $slot < $this->nextSlot; $slot++) {
                if (isset($this->slots[$slot])) {
                    yield $this->slots[$slot];
                }
            }
        } finally {
            $this->walks--;
        }
    }

    private function renumber(): void
    {
        $slots = array_values($this->slots);
        $this->index = [];
        foreach ($slots as $slot => [$key]) {
            $this->index[self::hash($key)] = $slot;
        }
        $this->slots = $slots;
        $this->nextSlot = count($slots);
    }

    public static function hash(mixed $key): string
    {
        return match (true) {
            is_string($key) => 's'.$key,
            is_int($key) => 'n'.$key,
            is_float($key) => is_nan($key) ? 'nNaN' : (abs($key) < 9.0e15 && floor($key) === $key ? 'n'.(int) $key : 'n'.$key),
            is_bool($key) => $key ? 'true' : 'false',
            $key === null => 'null',
            $key instanceof JsObject => 'o'.spl_object_id($key),
            default => 'undefined',
        };
    }

    public function className(): string
    {
        return $this->isSet ? 'Set' : 'Map';
    }
}
