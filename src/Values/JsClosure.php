<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use CodeMode\Interpreter\Runtime\Scope;
use Peast\Syntax\Node\Function_;
use Peast\Syntax\Node\ArrowFunctionExpression;

/** A function that the program defined. It captures its scope, not values. */
final class JsClosure extends JsFunction
{
    /** For a method of an object literal: the property node, whose text is the source text of the method. */
    public ?\Peast\Syntax\Node\Node $textNode = null;

    public function __construct(
        JsObject $proto,
        string $name,
        int $arity,
        public readonly Function_|ArrowFunctionExpression $node,
        public Scope $scope,
        public readonly bool $arrow,
        public readonly bool $async,
        private ?JsObject $prototypeParent = null,
    ) {
        parent::__construct($proto, $name, $arity);
    }

    /** A function that new can call has a prototype object, made on first use. */
    public function hasOwn(int|string $key): bool
    {
        return ($key === 'prototype' && $this->prototypeParent !== null) || parent::hasOwn($key);
    }

    public function getOwn(int|string $key): mixed
    {
        if ($key === 'prototype' && $this->prototypeParent !== null && ! parent::hasOwn('prototype')) {
            $prototype = new JsObject($this->prototypeParent);
            $prototype->setHidden('constructor', $this);
            $this->setHidden('prototype', $prototype);
        }

        return parent::getOwn($key);
    }

    public function __destruct()
    {
        parent::__destruct();
        Teardown::park([$this->scope, $this->prototypeParent]);
        unset($this->scope);
        $this->prototypeParent = null;
    }
}
