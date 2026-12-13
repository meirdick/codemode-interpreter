<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

use CodeMode\ErrorType;
use CodeMode\Interpreter\Runtime\ProgramFault;

/**
 * A property that a program may see but not use: an absent global
 * (SPEC.md rules 13.4, 13.5) or an accessor that Object.defineProperty
 * made. The key exists (in, Object.hasOwn and getOwnPropertyNames see it),
 * but any read or write ends the run with unsupported. It never reaches
 * program code as a value: JsObject::getOwn() throws first.
 */
final class Unavailable
{
    /**
     * @param  bool  $accessor  an accessor of rules 13.4 and 13.5 (an absent global or built-in member):
     *                          Object.getOwnPropertyDescriptor gives get and set functions that end the run
     */
    public function __construct(public readonly string $message, public readonly bool $accessor = false) {}

    public function fault(): ProgramFault
    {
        return new ProgramFault(ErrorType::Unsupported, $this->message);
    }
}
