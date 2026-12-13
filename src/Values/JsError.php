<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/**
 * An object with the [[ErrorData]] slot: made by an Error constructor or
 * by the runtime. Error.isError() is true only for these.
 */
final class JsError extends JsObject
{
    /** True for the error of a failed tool call (rule 5.4). The run error then has type tool. */
    public bool $fromTool = false;

    /** The message of the failed tool call, as the host gave it. */
    public ?string $toolMessage = null;

    /** The source line where the error was made, for RunError::$line. */
    public ?int $line = null;

    public ?int $column = null;

    public function className(): string
    {
        return 'Error';
    }
}
