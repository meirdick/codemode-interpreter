<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use CodeMode\Interpreter\Builtins\LocaleDateFormat;

/** An Intl.DateTimeFormat object. The formatter holds resolved options only: no callable, no I/O. */
final class JsDateTimeFormat extends JsObject
{
    public function __construct(JsObject $proto, public readonly LocaleDateFormat $formatter)
    {
        parent::__construct($proto);
        $this->tag = 'Intl.DateTimeFormat';
    }

    /** format is an accessor of Intl.DateTimeFormat.prototype in node, not an own property. */
    public function allOwnKeys(): array
    {
        return array_values(array_filter(parent::allOwnKeys(), static fn (string $key): bool => $key !== 'format'));
    }

    public function className(): string
    {
        return 'Intl.DateTimeFormat';
    }
}
