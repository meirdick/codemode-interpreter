<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/**
 * A JavaScript object. Properties live in a PHP array that the interpreter
 * owns. No JavaScript name ever reaches PHP property access or a PHP method.
 */
class JsObject
{
    /** @var array<int|string, mixed> own properties; integer-like keys are PHP int keys */
    public array $props = [];

    /** @var array<int|string, true> own keys that are not enumerable */
    public array $hidden = [];

    public const NON_EXTENSIBLE = 1;

    public const SEALED = 2;

    public const FROZEN = 3;

    /** 0, or NON_EXTENSIBLE, SEALED or FROZEN after Object.preventExtensions, seal or freeze. */
    public int $integrity = 0;

    /** @var array<int|string, true> own keys that are not writable and, unless in $loose, not configurable */
    public array $readonly = [];

    /** @var array<int|string, true> keys of $readonly that are configurable (a function's name and length in node) */
    public array $loose = [];

    /** @var array<int|string, true> own keys that are writable and not configurable (an array's length, a regexp's lastIndex) */
    public array $fixed = [];

    /** The tag of Object.prototype.toString when it is not the class name, as for JSON and Math. */
    public ?string $tag = null;

    /** True when a property holds an Unavailable marker: reads and writes check for it. */
    public bool $guarded = false;

    /** True when an object of the prototype chain holds an Unavailable marker (Interpreter::notePrototype). */
    public bool $inheritsGuard = false;

    public function __construct(public ?JsObject $proto = null) {}

    public function __destruct()
    {
        Teardown::park([$this->proto, $this->props]);
        $this->proto = null;
        $this->props = [];
    }

    public function hasOwn(int|string $key): bool
    {
        return isset($this->props[$key]) || array_key_exists($key, $this->props);
    }

    /** The own value of a key. Call only when hasOwn() is true. */
    public function getOwn(int|string $key): mixed
    {
        $value = $this->props[$key];
        if ($value instanceof Unavailable) {
            throw $value->fault();
        }

        return $value;
    }

    /** Store a property that ends the run when the program reads or writes it. */
    public function setUnavailable(int|string $key, Unavailable $marker, bool $enumerable = false): void
    {
        $this->props[$key] = $marker;
        if ($enumerable) {
            unset($this->hidden[$key]);
        } else {
            $this->hidden[$key] = true;
        }
        $this->guarded = true;
    }

    public function get(int|string $key): mixed
    {
        $object = $this;
        do {
            if ($object->hasOwn($key)) {
                return $object->getOwn($key);
            }
            $object = $object->proto;
        } while ($object !== null);

        return JsUndefined::Value;
    }

    public function has(int|string $key): bool
    {
        $object = $this;
        do {
            if ($object->hasOwn($key)) {
                return true;
            }
            $object = $object->proto;
        } while ($object !== null);

        return false;
    }

    public function set(int|string $key, mixed $value): void
    {
        if ($this->guarded && ($this->props[$key] ?? null) instanceof Unavailable) {
            throw $this->props[$key]->fault();
        }
        $this->props[$key] = $value;
    }

    /** Define a property that enumeration skips, as built-ins do. */
    public function setHidden(int|string $key, mixed $value): void
    {
        if ($this->guarded && ($this->props[$key] ?? null) instanceof Unavailable) {
            throw $this->props[$key]->fault();
        }
        $this->props[$key] = $value;
        $this->hidden[$key] = true;
    }

    public function delete(int|string $key): bool
    {
        unset($this->props[$key], $this->hidden[$key], $this->readonly[$key], $this->loose[$key], $this->fixed[$key]);

        return true;
    }

    /**
     * All own keys, enumerable or not, in JavaScript order.
     *
     * @return list<string>
     */
    public function allOwnKeys(): array
    {
        $hidden = $this->hidden;
        $this->hidden = [];
        try {
            return $this->ownKeys();
        } finally {
            $this->hidden = $hidden;
        }
    }

    /**
     * The most keys that allOwnKeys() can give, without the list. The
     * interpreter reserves the memory of a key list before it makes it
     * (Interpreter::ownKeysOf).
     */
    public function ownKeyCount(): int
    {
        return count($this->props);
    }

    /**
     * Own enumerable keys in JavaScript order: array indices ascending, then
     * other keys in insertion order.
     *
     * @return list<string>
     */
    public function ownKeys(): array
    {
        $indices = [];
        $names = [];
        foreach ($this->props as $key => $_) {
            if (isset($this->hidden[$key])) {
                continue;
            }
            if (is_int($key) && $key >= 0 && $key <= 4294967294) {
                $indices[] = $key;
            } else {
                $names[] = (string) $key;
            }
        }
        if ($indices === []) {
            return $names;
        }
        sort($indices);
        $keys = [];
        foreach ($indices as $index) {
            $keys[] = (string) $index;
        }

        return [...$keys, ...$names];
    }

    /** The tag of Object.prototype.toString. */
    public function className(): string
    {
        return 'Object';
    }
}
