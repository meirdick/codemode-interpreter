<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use Exception;

/** A JavaScript throw. The program can catch it with try/catch. */
final class JsThrow extends Exception
{
    public function __construct(public readonly mixed $value)
    {
        parent::__construct('JavaScript exception');
    }
}
