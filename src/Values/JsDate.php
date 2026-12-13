<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/** A Date: a time value in milliseconds since the epoch, NaN when invalid. */
final class JsDate extends JsObject
{
    public function __construct(JsObject $proto, public float $time)
    {
        parent::__construct($proto);
    }

    public function className(): string
    {
        return 'Date';
    }
}
