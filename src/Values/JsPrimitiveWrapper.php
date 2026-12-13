<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use CodeMode\Interpreter\Runtime\Utf16;

/**
 * A wrapper object of a string, number or boolean: new String("a"),
 * new Number(1), new Boolean(false), Object("a"). A String wrapper has
 * read-only index properties and length, as in JavaScript.
 */
final class JsPrimitiveWrapper extends JsObject
{
    public function __construct(JsObject $proto, public readonly string|int|float|bool $primitive)
    {
        parent::__construct($proto);
    }

    public function hasOwn(int|string $key): bool
    {
        if (is_string($this->primitive) && ($key === 'length' || (is_int($key) && $key >= 0 && $key < Utf16::length($this->primitive)))) {
            return true;
        }

        return parent::hasOwn($key);
    }

    public function getOwn(int|string $key): mixed
    {
        if (is_string($this->primitive)) {
            if ($key === 'length') {
                return Utf16::length($this->primitive);
            }
            if (is_int($key) && $key >= 0 && $key < Utf16::length($this->primitive)) {
                return Utf16::charAt($this->primitive, $key);
            }
        }

        return parent::getOwn($key);
    }

    public function ownKeyCount(): int
    {
        return (is_string($this->primitive) ? Utf16::length($this->primitive) : 0) + parent::ownKeyCount();
    }

    public function ownKeys(): array
    {
        if (! is_string($this->primitive) || $this->primitive === '') {
            return parent::ownKeys();
        }
        $keys = [];
        for ($index = 0, $length = Utf16::length($this->primitive); $index < $length; $index++) {
            $keys[] = (string) $index;
        }
        $names = parent::ownKeys();

        return $names === [] ? $keys : [...$keys, ...$names];
    }

    /** A write to an index or length of a String wrapper fails, as for a read-only property. */
    public function isFixed(int|string $key): bool
    {
        return is_string($this->primitive) && ($key === 'length' || (is_int($key) && $key >= 0 && $key < Utf16::length($this->primitive)));
    }

    public function className(): string
    {
        return match (true) {
            is_string($this->primitive) => 'String',
            is_bool($this->primitive) => 'Boolean',
            default => 'Number',
        };
    }
}
