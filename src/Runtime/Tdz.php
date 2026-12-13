<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

/** The value of a let or const binding before its declaration runs (temporal dead zone). */
enum Tdz
{
    case Value;
}
