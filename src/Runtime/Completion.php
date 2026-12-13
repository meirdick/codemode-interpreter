<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

/**
 * An abrupt completion of a statement: break, continue or return. Normal
 * completion is null. A break or continue can name a label.
 */
final class Completion
{
    public const BREAK = 1;

    public const CONTINUE = 2;

    public const RETURN = 3;

    private static ?self $break = null;

    private static ?self $continue = null;

    private function __construct(public readonly int $type, public readonly mixed $value = null, public readonly ?string $label = null) {}

    public static function break(?string $label = null): self
    {
        return $label === null ? self::$break ??= new self(self::BREAK) : new self(self::BREAK, null, $label);
    }

    public static function continue(?string $label = null): self
    {
        return $label === null ? self::$continue ??= new self(self::CONTINUE) : new self(self::CONTINUE, null, $label);
    }

    public static function return(mixed $value): self
    {
        return new self(self::RETURN, $value);
    }
}
