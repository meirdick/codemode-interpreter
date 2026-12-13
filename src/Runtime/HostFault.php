<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use RuntimeException;
use Throwable;

/**
 * A Throwable from ToolBridge::call() that is not ToolCallFailed (SPEC.md
 * rule 4.8). It passes every catch of the interpreter; InterpreterRunner
 * throws the original from run(). The program cannot catch it.
 */
final class HostFault extends RuntimeException
{
    public function __construct(public readonly Throwable $original)
    {
        parent::__construct($original->getMessage(), 0, $original);
    }
}
