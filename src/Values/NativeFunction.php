<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use Closure;

/**
 * A built-in function. The PHP closure comes from the interpreter source,
 * never from program data.
 */
final class NativeFunction extends JsFunction
{
    /**
     * @param  Closure(\CodeMode\Interpreter\Runtime\Interpreter, mixed, list<mixed>): mixed  $impl
     * @param  (Closure(\CodeMode\Interpreter\Runtime\Interpreter, list<mixed>): mixed)|null  $construct
     */
    public function __construct(
        JsObject $proto,
        string $name,
        int $arity,
        public Closure $impl,
        public ?Closure $construct = null,
    ) {
        parent::__construct($proto, $name, $arity);
    }

    public function __destruct()
    {
        parent::__destruct();
        Teardown::park([$this->impl, $this->construct]);
        unset($this->impl);
        $this->construct = null;
    }
}
