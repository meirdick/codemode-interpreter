<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;

/** Error and its standard subclasses: name, message, cause and a short stack. */
final class ErrorBuiltins
{
    public const NAMES = ['Error', 'TypeError', 'RangeError', 'SyntaxError', 'ReferenceError', 'EvalError', 'URIError', 'AggregateError'];

    public static function install(Realm $realm): void
    {
        foreach (self::NAMES as $name) {
            $proto = new JsObject($name === 'Error' ? $realm->objectProto : $realm->errorProtos['Error']);
            $proto->setHidden('name', $name);
            $proto->setHidden('message', '');
            $realm->errorProtos[$name] = $proto;
            $make = static function (Interpreter $in, array $args) use ($name): JsError {
                $offset = $name === 'AggregateError' ? 1 : 0;
                $message = Args::at($args, $offset);
                $error = $in->makeError($name, $message === JsUndefined::Value ? '' : $in->toStr($message));
                if ($message === JsUndefined::Value) {
                    // No own message: the error reads the empty message of its prototype (ECMAScript 20.5.1.1).
                    $error->delete('message');
                }
                $options = Args::at($args, $offset + 1);
                if ($options instanceof JsObject && $options->has('cause')) {
                    $error->setHidden('cause', $options->get('cause'));
                }
                if ($name === 'AggregateError') {
                    $error->setHidden('errors', $in->realm->newArray($in->iterate(Args::at($args, 0))));
                }

                return $error;
            };
            $constructor = $realm->constructor($name, 1, $proto, static fn (Interpreter $in, mixed $self, array $args): JsError => $make($in, $args), $make);
            if ($name === 'Error') {
                $realm->method($constructor, 'captureStackTrace', 1, static fn (): JsUndefined => JsUndefined::Value);
                // Error.isError: true for a value with the [[ErrorData]] slot only.
                $realm->method($constructor, 'isError', 1, static fn (Interpreter $in, mixed $self, array $args): bool => ($args[0] ?? null) instanceof JsError);
            } else {
                $constructor->proto = $realm->global->get('Error');
            }
        }

        $realm->method($realm->errorProtos['Error'], 'toString', 0, static function (Interpreter $in, mixed $self, array $args): string {
            if (! $self instanceof JsObject) {
                throw $in->error('TypeError', 'Error.prototype.toString called on a value that is not an object');
            }
            $name = $self->get('name');
            $message = $self->get('message');
            $name = $name === JsUndefined::Value ? 'Error' : $in->toStr($name);
            $message = $message === JsUndefined::Value ? '' : $in->toStr($message);

            return $message === '' ? $name : ($name === '' ? $message : "{$name}: {$message}");
        });
    }

    /** Make an AggregateError from a list of reasons. */
    public static function aggregate(Interpreter $in, JsArray $errors, string $message): JsError
    {
        $error = $in->makeError('AggregateError', $message);
        $error->setHidden('errors', $errors);

        return $error;
    }
}
