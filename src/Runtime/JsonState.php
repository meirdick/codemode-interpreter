<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Values\JsFunction;

/** The state of one JSON.stringify call. */
final class JsonState
{
    /** @var array<int, true> ids of the objects being serialized, to find cycles */
    public array $stack = [];

    /** Bytes of keys and primitive values written so far: a lower bound of the text size. */
    public int $bytes = 0;

    /** The deepest nesting of arrays and objects written (rule 5.3). */
    public int $maxDepth = 0;

    /** @param  list<string>|null  $allow  the property list of an array replacer */
    public function __construct(
        public readonly ?JsFunction $replacer,
        public readonly ?array $allow,
        public readonly string $indent,
        public readonly ?int $budget = null,
    ) {}

    public function grow(Interpreter $in, int $bytes): void
    {
        $this->bytes += $bytes;
        if ($this->budget !== null && $this->bytes > $this->budget) {
            $in->meter->outputExceeded();
        }
    }
}
