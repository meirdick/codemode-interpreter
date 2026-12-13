<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\ErrorType;
use CodeMode\Profile;
use CodeMode\RunError;
use RuntimeException;

/**
 * A fault that ends the run: syntax, unsupported construct or limit. The
 * program cannot catch it (SPEC.md rule 7.3). The message has no position
 * and no advice (rule 7.7); the position goes in jsLine and jsColumn.
 */
final class ProgramFault extends RuntimeException
{
    /** True for the tool-call cap: the calls already queued still run (rule 8.4). */
    public bool $flushCalls = false;

    public function __construct(public readonly ErrorType $type, string $message, public readonly ?int $jsLine = null, public readonly ?int $jsColumn = null)
    {
        parent::__construct($message);
    }

    public static function limit(string $message): self
    {
        return new self(ErrorType::Limit, $message);
    }

    /**
     * A limit text of Profile::MESSAGES.
     *
     * @param  array<string, int|string>  $values
     */
    public static function limitOf(string $key, array $values = []): self
    {
        return new self(ErrorType::Limit, Profile::message($key, $values));
    }

    /**
     * A construct outside the profile. $advice is for the reader of the
     * source only: rule 7.7 keeps advice out of the message.
     */
    public static function unsupported(string $construct, ?int $line = null, string $advice = ''): self
    {
        return new self(ErrorType::Unsupported, "{$construct} is not available in this runtime.", $line);
    }

    /**
     * An unsupported error with a text that the contract fixes (rules 13.5 to 13.9).
     *
     * @param  array<string, int|string>  $values
     */
    public static function fixed(string $key, array $values = []): self
    {
        return new self(ErrorType::Unsupported, Profile::message($key, $values));
    }

    public static function toolCap(int $max): self
    {
        $fault = self::limitOf('limitToolCalls', ['n' => $max]);
        $fault->flushCalls = true;

        return $fault;
    }

    public function withLine(?int $line): self
    {
        return $this->jsLine !== null || $line === null ? $this : new self($this->type, $this->getMessage(), $line, $this->jsColumn);
    }

    public function toRunError(): RunError
    {
        return new RunError($this->type, $this->getMessage(), $this->jsLine, $this->jsColumn);
    }
}
