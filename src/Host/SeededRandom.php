<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Host;

/** A repeatable random source (xorshift). For tests and replay. */
final class SeededRandom implements RandomSource
{
    private int $state;

    public function __construct(int $seed)
    {
        $this->state = $seed === 0 ? 0x2545F491 : $seed & 0xFFFFFFFF;
    }

    public function next(): float
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x & 0xFFFFFFFF;

        return $this->state / 4294967296.0;
    }
}
