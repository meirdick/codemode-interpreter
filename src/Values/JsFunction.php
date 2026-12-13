<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/** Base of the only values a program can call. */
abstract class JsFunction extends JsObject
{
    public function __construct(JsObject $proto, public string $name, public int $arity)
    {
        parent::__construct($proto);
    }

    public function hasOwn(int|string $key): bool
    {
        return $key === 'name' || $key === 'length' || parent::hasOwn($key);
    }

    public function getOwn(int|string $key): mixed
    {
        if (($key === 'name' || $key === 'length') && ! array_key_exists($key, $this->props)) {
            return $key === 'name' ? $this->name : $this->arity;
        }

        return parent::getOwn($key);
    }

    public function className(): string
    {
        return 'Function';
    }
}
