<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/**
 * A promise. Reactions run as jobs in the Interpreter's job queue when it
 * settles. A tool call gives a promise that is already settled.
 */
final class JsPromise extends JsObject
{
    public const PENDING = 'pending';

    public const FULFILLED = 'fulfilled';

    public const REJECTED = 'rejected';

    public bool $handled = false;

    /** @var list<\Closure(string, mixed): void> */
    public array $reactions = [];

    public function __construct(JsObject $proto, public string $state, public mixed $value)
    {
        parent::__construct($proto);
    }

    public function __destruct()
    {
        parent::__destruct();
        Teardown::park([$this->value, $this->reactions]);
        $this->value = null;
        $this->reactions = [];
    }

    public function className(): string
    {
        return 'Promise';
    }
}
