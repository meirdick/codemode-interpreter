<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Host;

/** The source of Math.random(). The host can replace it. */
interface RandomSource
{
    /** A float in [0, 1). */
    public function next(): float;
}
