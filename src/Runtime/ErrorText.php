<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Interpreter\Builtins\ObjectBuiltins;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsObject;

/**
 * The text of a thrown value (SPEC.md rule 7.6) and of a log value (rule
 * 10.2). The text is for the host: a lone surrogate becomes U+FFFD (rule
 * 5.6).
 */
final class ErrorText
{
    /**
     * Rule 7.6. An Error gives "N: M", N alone, or M alone. Another value
     * gives "Uncaught " and its JSON, or String(value).
     */
    public static function of(Interpreter $in, mixed $value): string
    {
        if ($value instanceof JsError) {
            try {
                $name = $in->toStr($in->getProperty($value, 'name'));
                $message = $in->toStr($in->getProperty($value, 'message'));

                return Utf16::toHost($message === '' ? $name : ($name === '' ? $message : "{$name}: {$message}"));
            } catch (JsThrow) {
                // A name or message that throws: the value counts as another value.
            }
        }
        try {
            $json = JsonCodec::stringify($in, $value);
        } catch (JsThrow) {
            $json = null;
        }

        return 'Uncaught '.($json === null ? self::string($in, $value) : Utf16::jsonToHost($json));
    }

    /** String(value), or the text of Object.prototype.toString when String(value) throws. */
    public static function string(Interpreter $in, mixed $value): string
    {
        try {
            return Utf16::toHost($in->toStr($value));
        } catch (JsThrow) {
            return ObjectBuiltins::tag($value);
        }
    }

    /** True for the RangeError of an engine limit (rule 7.4): the run ends with limit. */
    public static function isEngineLimit(Interpreter $in, mixed $value): bool
    {
        if (! $value instanceof JsError) {
            return false;
        }
        try {
            return $in->getProperty($value, 'name') === 'RangeError'
                && in_array($in->getProperty($value, 'message'), ['Maximum call stack size exceeded', 'Invalid string length', 'Invalid array length'], true);
        } catch (JsThrow) {
            return false;
        }
    }

    /** Rule 10.2: the text of one console argument. */
    public static function logPart(Interpreter $in, mixed $value, int $budget): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (! $value instanceof JsObject) {
            return $in->toStr($value);
        }
        if ($value instanceof \CodeMode\Interpreter\Values\JsFunction) {
            return '[Function]';
        }
        if ($value instanceof JsError) {
            return self::of($in, $value);
        }
        $state = null;
        try {
            $json = JsonCodec::stringify($in, $value, budget: max(0, $budget), state: $state);
        } catch (JsThrow) {
            $json = null;
        }
        if ($json === null) {
            return self::string($in, $value);
        }
        if ($state !== null && $state->maxDepth > \CodeMode\Profile::MAX_DEPTH) {
            throw ProgramFault::limitOf('limitDepth');
        }

        return Utf16::jsonToHost($json);
    }
}
