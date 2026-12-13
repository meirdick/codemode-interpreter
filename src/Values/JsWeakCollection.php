<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use WeakMap;

/**
 * WeakMap and WeakSet. Keys are objects; the collection does not keep them
 * alive and cannot be walked, as in JavaScript.
 */
final class JsWeakCollection extends JsObject
{
    /** @var WeakMap<JsObject, mixed> */
    public WeakMap $entries;

    public function __construct(JsObject $proto, public readonly bool $isSet)
    {
        parent::__construct($proto);
        $this->entries = new WeakMap;
        $this->tag = $isSet ? 'WeakSet' : 'WeakMap';
    }
}
