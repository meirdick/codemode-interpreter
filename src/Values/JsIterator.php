<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use ArrayIterator;
use Iterator;

/**
 * An iterator, as keys(), values(), entries(), matchAll() and the
 * iterator helpers return. The source is read one value at a time, so an
 * iterator over an array, Map or Set sees changes made while it runs.
 */
final class JsIterator extends JsObject
{
    /** @var Iterator<mixed, mixed>|null null when done */
    private ?Iterator $source;

    private bool $started = false;

    /** @param  iterable<mixed, mixed>  $values */
    public function __construct(JsObject $proto, iterable $values)
    {
        parent::__construct($proto);
        $this->source = is_array($values) ? new ArrayIterator(array_values($values)) : ($values instanceof Iterator ? $values : new ArrayIterator([...$values]));
    }

    public function __destruct()
    {
        parent::__destruct();
        // The source of an iterator helper is a PHP generator that holds the iterator before it.
        // Freed here, a chain of 15000 helpers overflows the C stack; Teardown frees it in a loop.
        if ($this->source !== null) {
            Teardown::park([$this->source]);
        }
        $this->source = null;
    }

    /** @return array{0: bool, 1: mixed} done, value */
    public function step(): array
    {
        if ($this->source === null) {
            return [true, JsUndefined::Value];
        }
        if ($this->started) {
            $this->source->next();
        }
        $this->started = true;
        if (! $this->source->valid()) {
            $this->source = null;

            return [true, JsUndefined::Value];
        }

        return [false, $this->source->current()];
    }

    public function className(): string
    {
        return 'Iterator';
    }
}
