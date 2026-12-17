<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use Closure;
use CodeMode\Interpreter\Builtins;
use CodeMode\Interpreter\Host\Clock;
use CodeMode\Interpreter\Host\RandomSource;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsDate;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsGlobalObject;
use CodeMode\Interpreter\Values\Unavailable;
use CodeMode\Profile;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsRegExp;
use CodeMode\Interpreter\Values\NativeFunction;

/**
 * The global object and the built-in prototypes of one run. Each run gets a
 * new realm, so a program that changes a built-in changes only its own run.
 */
final class Realm
{
    public readonly JsObject $objectProto;

    public readonly JsObject $functionProto;

    public readonly JsObject $arrayProto;

    public readonly JsObject $stringProto;

    public readonly JsObject $numberProto;

    public readonly JsObject $booleanProto;

    public readonly JsObject $promiseProto;

    public readonly JsObject $mapProto;

    public readonly JsObject $setProto;

    public readonly JsObject $dateProto;

    public readonly JsObject $regExpProto;

    public readonly JsObject $iteratorProto;

    /** Iterator.prototype: the iterator helpers. iteratorProto (next) inherits from it, as the iterators of node do. */
    public readonly JsObject $iteratorHelpersProto;

    /** AsyncFunction.prototype, between an async function and Function.prototype. */
    public readonly JsObject $asyncFunctionProto;

    /** @var array<string, JsObject> prototypes of Error and its subclasses */
    public array $errorProtos = [];

    public readonly JsGlobalObject $global;

    public readonly JsObject $tools;

    /** True once the program defined an accessor (Object.defineProperty with get or set). */
    public bool $accessors = false;

    /** @var \WeakMap<JsObject, string> the built-in objects of Profile::BUILTIN_MEMBERS and globalThis, with their path */
    public \WeakMap $paths;

    /** The Intl object: a read of a member it does not have is an unsupported fault. */
    public ?JsObject $intl = null;

    /** @param  list<string>  $toolNames */
    public function __construct(
        public readonly RegExpTranslator $regExps,
        public readonly Clock $clock,
        public readonly RandomSource $random,
        array $toolNames,
    ) {
        $this->objectProto = new JsObject;
        $this->functionProto = new JsObject($this->objectProto);
        $this->arrayProto = new JsArray($this->objectProto);
        $this->stringProto = new JsObject($this->objectProto);
        $this->numberProto = new JsObject($this->objectProto);
        $this->booleanProto = new JsObject($this->objectProto);
        $this->promiseProto = new JsObject($this->objectProto);
        $this->mapProto = new JsObject($this->objectProto);
        $this->setProto = new JsObject($this->objectProto);
        $this->dateProto = new JsObject($this->objectProto);
        $this->regExpProto = new JsObject($this->objectProto);
        $this->iteratorHelpersProto = new JsObject($this->objectProto);
        $this->iteratorProto = new JsObject($this->iteratorHelpersProto);
        $this->asyncFunctionProto = new JsObject($this->functionProto);
        $this->global = new JsGlobalObject($this->objectProto);
        $this->global->setHidden('globalThis', $this->global);

        Builtins\GlobalFunctions::install($this);
        Builtins\ObjectBuiltins::install($this);
        Builtins\FunctionBuiltins::install($this);
        Builtins\ArrayBuiltins::install($this);
        Builtins\IteratorBuiltins::install($this);
        Builtins\StringBuiltins::install($this);
        Builtins\NumberBuiltins::install($this);
        Builtins\BooleanBuiltins::install($this);
        Builtins\MathBuiltins::install($this);
        Builtins\JsonBuiltins::install($this);
        Builtins\MapBuiltins::install($this);
        Builtins\SetBuiltins::install($this);
        Builtins\WeakCollectionBuiltins::install($this);
        Builtins\DateBuiltins::install($this);
        Builtins\RegExpBuiltins::install($this);
        Builtins\ErrorBuiltins::install($this);
        Builtins\PromiseBuiltins::install($this);
        Builtins\ConsoleBuiltins::install($this);
        Builtins\IntlBuiltins::install($this);

        // Rule 4.1: a frozen object with a null prototype; its own properties are the tool names.
        $this->tools = new JsObject(null);
        foreach ($toolNames as $name) {
            $this->tools->set(Conv::key($name), $this->function($name, 0, static fn (Interpreter $in, mixed $self, array $args): mixed => $in->callTool($name, $args)));
        }
        $this->tools->integrity = JsObject::FROZEN;
        $this->global->setHidden('tools', $this->tools);
        // Rule 9.5: input is a real value before the global shape is cached, or a later realm would keep an absent marker.
        $this->global->setHidden('input', null);
        $this->installGlobals();
        // As in the node reference: the global object inherits from a plain object whose own
        // constructor is Object, and that object inherits from Object.prototype.
        $globalProto = new JsObject($this->objectProto);
        $globalProto->setHidden('constructor', $this->global->get('Object'));
        $this->global->proto = $globalProto;
        $this->paths = new \WeakMap;
        BuiltinSurface::apply($this);
    }

    /**
     * Rule 13.4: the own names of the global object are Profile::GLOBALS
     * and Profile::ABSENT_GLOBALS, in the order of the node reference. A
     * name that this runtime does not have holds an Unavailable marker: any
     * read or write ends the run with unsupported (rules 13.4, 13.5).
     * BuiltinSurface then gives each name node's attributes: tools is not
     * writable, enumerable or configurable (rule 4.1).
     */
    private function installGlobals(): void
    {
        foreach ([...Profile::GLOBALS, ...Profile::ABSENT_GLOBALS] as $name) {
            if (! $this->global->hasOwn($name)) {
                $this->global->setUnavailable($name, new Unavailable(Profile::absentMessage($name), true));
            }
        }
    }

    // ---- Factories ------------------------------------------------------

    /** @param  array<int|string, mixed>  $props */
    public function newObject(array $props = []): JsObject
    {
        $object = new JsObject($this->objectProto);
        $object->props = $props;

        return $object;
    }

    /** @param  list<mixed>  $items */
    public function newArray(array $items = []): JsArray
    {
        return new JsArray($this->arrayProto, $items);
    }

    public function newError(string $name, string $message, ?int $line = null): JsError
    {
        $error = new JsError($this->errorProtos[$name] ?? $this->errorProtos['Error']);
        $error->setHidden('stack', $name.': '.$message.($line === null ? '' : "\n    at line {$line}"));
        $error->setHidden('message', $message);
        $error->line = $line;

        return $error;
    }

    /** May throw a ProgramFault for a pattern that does not translate. $runtime: made by new RegExp, so JavaScript rules apply. */
    public function newRegExp(string $pattern, string $flags, bool $runtime = false): JsRegExp
    {
        return new JsRegExp($this->regExpProto, $pattern, $flags, $this->regExps->translate($pattern, $flags, null, $runtime));
    }

    public function newDate(float $time): JsDate
    {
        return new JsDate($this->dateProto, $time);
    }

    /** @param  iterable<mixed, mixed>  $values */
    public function newIterator(iterable $values, ?string $tag = null): JsIterator
    {
        $iterator = new JsIterator($this->iteratorProto, $values);
        $iterator->tag = $tag;

        return $iterator;
    }

    /**
     * @param  Closure(Interpreter, mixed, list<mixed>): mixed  $impl
     * @param  (Closure(Interpreter, list<mixed>): JsObject)|null  $construct
     */
    public function function(string $name, int $arity, Closure $impl, ?Closure $construct = null): NativeFunction
    {
        return new NativeFunction($this->functionProto, $name, $arity, $impl, $construct);
    }

    /** @param  Closure(Interpreter, mixed, list<mixed>): mixed  $impl */
    public function method(JsObject $target, string $name, int $arity, Closure $impl): void
    {
        $target->setHidden($name, $this->function($name, $arity, $impl));
    }

    /**
     * Define a global constructor and link it with its prototype.
     *
     * @param  Closure(Interpreter, mixed, list<mixed>): mixed  $call
     * @param  (Closure(Interpreter, list<mixed>): JsObject)|null  $construct
     */
    public function constructor(string $name, int $arity, JsObject $prototype, Closure $call, ?Closure $construct): NativeFunction
    {
        $function = $this->function($name, $arity, $call, $construct);
        $function->setHidden('prototype', $prototype);
        $prototype->setHidden('constructor', $function);
        $this->global->setHidden($name, $function);

        return $function;
    }

    public function defineGlobal(string $name, mixed $value): void
    {
        $this->global->setHidden($name, $value);
    }
}
