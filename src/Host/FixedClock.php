<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Host;

/** A clock that always reads the same time. For tests and replay. */
final class FixedClock implements Clock
{
    public function __construct(private readonly float $ms) {}

    public static function at(string $isoTime): self
    {
        return new self((float) (new \DateTimeImmutable($isoTime))->format('Uv'));
    }

    public function nowMs(): float
    {
        return $this->ms;
    }
}
