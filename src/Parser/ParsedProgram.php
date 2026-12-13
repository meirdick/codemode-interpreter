<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Parser;

use Peast\Syntax\Node\ArrowFunctionExpression;
use Peast\Syntax\Node\FunctionExpression;

/**
 * A parsed program. Both source forms become one async function: form 1 is
 * its body, form 2 is the function the source defines. $text is the source
 * as the parser saw it; node positions index into it (in characters).
 */
final readonly class ParsedProgram
{
    public function __construct(
        public FunctionExpression|ArrowFunctionExpression $function,
        public float $parseMs,
        public string $text = '',
    ) {}
}
