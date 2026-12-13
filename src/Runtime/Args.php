<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\JsUndefined;

/** Read call arguments. A missing argument is undefined; null stays null. */
final class Args
{
    /** @param  list<mixed>  $args */
    public static function at(array $args, int $index): mixed
    {
        return array_key_exists($index, $args) ? $args[$index] : JsUndefined::Value;
    }

    /** @param  list<mixed>  $args */
    public static function given(array $args, int $index): bool
    {
        return array_key_exists($index, $args) && $args[$index] !== JsUndefined::Value;
    }
}
