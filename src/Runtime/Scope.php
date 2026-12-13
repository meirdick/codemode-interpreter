<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\Teardown;

/**
 * One environment record. Bindings are a PHP array keyed by name. A let or
 * const binding holds Tdz::Value until its declaration runs.
 */
final class Scope
{
    /** @var array<string, mixed> */
    public array $vars = [];

    /** @var array<string, true> */
    public array $consts = [];

    /**
     * True in strict-mode code: a function with a "use strict" directive and
     * all code inside it. The node reference runs a program as a sloppy
     * script, so this is false unless the program asks for strict mode.
     */
    public bool $strict = false;

    /** True for the scope of a function call: the var scope of its body. */
    public bool $function = false;

    public function __construct(public ?Scope $parent = null)
    {
        if ($parent !== null && $parent->strict) {
            $this->strict = true;
        }
    }

    public function __destruct()
    {
        Teardown::park([$this->parent, $this->vars]);
        $this->parent = null;
        $this->vars = [];
    }

    public function declare(string $name, mixed $value, bool $const = false): void
    {
        $this->vars[$name] = $value;
        if ($const) {
            $this->consts[$name] = true;
        }
    }

    /** The scope that binds a name, or null. */
    public function find(string $name): ?Scope
    {
        $scope = $this;
        do {
            if (isset($scope->vars[$name]) || array_key_exists($name, $scope->vars)) {
                return $scope;
            }
            $scope = $scope->parent;
        } while ($scope !== null);

        return null;
    }
}
