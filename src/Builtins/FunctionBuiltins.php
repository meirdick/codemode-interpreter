<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * Function.prototype: call, apply, bind. The Function and AsyncFunction
 * constructors exist for instanceof and constructor.name only: a call
 * never compiles code (SPEC.md rule 13.6).
 */
final class FunctionBuiltins
{
    public static function install(Realm $realm): void
    {
        // Rule 13.6: code from strings ends the run with unsupported. The global Function stays for instanceof.
        $blocked = static function (string $label) use ($realm): \CodeMode\Interpreter\Values\NativeFunction {
            $refuse = static fn (): never => throw ProgramFault::fixed('codeFromString', ['what' => $label]);

            return $realm->function($label, 1, static fn (Interpreter $in, mixed $self, array $args): never => $refuse(), static fn (Interpreter $in, array $args): JsObject => $refuse());
        };
        $function = $blocked('Function');
        $function->setHidden('prototype', $realm->functionProto);
        $function->readonly['prototype'] = true;
        $realm->functionProto->setHidden('constructor', $function);
        $realm->defineGlobal('Function', $function);
        $asyncFunction = $blocked('AsyncFunction');
        $asyncFunction->setHidden('prototype', $realm->asyncFunctionProto);
        $asyncFunction->readonly['prototype'] = true;
        $realm->asyncFunctionProto->setHidden('constructor', $asyncFunction);
        $realm->asyncFunctionProto->readonly['constructor'] = true;

        $proto = $realm->functionProto;
        $realm->method($proto, 'call', 1, static fn (Interpreter $in, mixed $self, array $args): mixed => $in->call(self::target($in, $self), Args::at($args, 0), array_slice($args, 1)));
        $realm->method($proto, 'apply', 2, static function (Interpreter $in, mixed $self, array $args): mixed {
            $list = Args::at($args, 1);

            if ($list !== null && $list !== JsUndefined::Value && ! $list instanceof JsObject) {
                throw $in->error('TypeError', 'CreateListFromArrayLike called on non-object');
            }

            return $in->call(self::target($in, $self), Args::at($args, 0), $list instanceof JsObject ? self::arrayLike($in, $list) : []);
        });
        $realm->method($proto, 'bind', 1, static function (Interpreter $in, mixed $self, array $args): JsFunction {
            $target = self::target($in, $self);
            $boundThis = Args::at($args, 0);
            $boundArgs = array_slice($args, 1);

            return $in->realm->function(
                'bound '.$target->name,
                max(0, $target->arity - count($boundArgs)),
                static fn (Interpreter $in, mixed $self, array $args): mixed => $in->call($target, $boundThis, [...$boundArgs, ...$args]),
                static fn (Interpreter $in, array $args): JsObject => $in->construct($target, [...$boundArgs, ...$args]),
            );
        });
        $realm->method($proto, 'toString', 0, static fn (Interpreter $in, mixed $self, array $args): string => $in->functionText(self::target($in, $self)));
    }

    /**
     * The items of an array-like object for apply: length, then each index.
     *
     * @return list<mixed>
     */
    private static function arrayLike(Interpreter $in, JsObject $list): array
    {
        if ($list instanceof JsArray) {
            return $list->toList($in->meter);
        }
        $length = ArrayBuiltins::length($in, $list);
        $in->meter->reserve($length * Meter::LIST_ITEM_BYTES);
        $in->meter->steps($length);
        $items = [];
        for ($i = 0; $i < $length; $i++) {
            $items[] = $list->get($i);
        }

        return $items;
    }

    private static function target(Interpreter $in, mixed $self): JsFunction
    {
        if (! $self instanceof JsFunction) {
            throw $in->error('TypeError', 'Function.prototype method called on a value that is not a function');
        }

        return $self;
    }
}
