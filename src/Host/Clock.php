<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Host;

/** The only clock a program can read: Date.now() and new Date(). The host can replace it. */
interface Clock
{
    /** Milliseconds since the Unix epoch. */
    public function nowMs(): float;
}
