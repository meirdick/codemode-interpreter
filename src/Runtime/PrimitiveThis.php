<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

/**
 * The this value of a sloppy-mode function called with a string, number or
 * boolean as this. node gives a wrapper object (new String('a')), which this
 * runtime does not have: a read of this is an unsupported fault.
 */
enum PrimitiveThis
{
    case Value;
}
