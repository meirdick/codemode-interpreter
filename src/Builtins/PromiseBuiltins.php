<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\JsThrow;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsPromise;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * Promise on the Interpreter's job queue: reactions run as jobs, in the
 * order JavaScript gives them. A tool call gives a settled promise.
 */
final class PromiseBuiltins
{
    public static function install(Realm $realm): void
    {
        $promise = $realm->constructor(
            'Promise',
            1,
            $realm->promiseProto,
            static fn (Interpreter $in): never => throw $in->error('TypeError', "Promise constructor cannot be invoked without 'new'"),
            static function (Interpreter $in, array $args): JsPromise {
                $executor = Args::at($args, 0);
                if (! $executor instanceof JsFunction) {
                    throw $in->error('TypeError', 'Promise resolver '.$in->describeValue($executor).' is not a function');
                }
                $promise = $in->newPromise();
                [$resolve, $reject] = $in->resolvingFunctions($promise);
                try {
                    $in->call($executor, JsUndefined::Value, [$resolve, $reject]);
                } catch (JsThrow $thrown) {
                    $in->call($reject, JsUndefined::Value, [$thrown->value]);
                }

                return $promise;
            },
        );

        $realm->method($promise, 'resolve', 1, static fn (Interpreter $in, mixed $self, array $args): JsPromise => $in->promiseResolve(Args::at($args, 0)));
        $realm->method($promise, 'reject', 1, static fn (Interpreter $in, mixed $self, array $args): JsPromise => $in->rejected(Args::at($args, 0)));
        $realm->method($promise, 'withResolvers', 0, static function (Interpreter $in, mixed $self, array $args): mixed {
            $promise = $in->newPromise();
            [$resolve, $reject] = $in->resolvingFunctions($promise);

            return $in->realm->newObject(['promise' => $promise, 'resolve' => $resolve, 'reject' => $reject]);
        });
        $realm->method($promise, 'all', 1, static function (Interpreter $in, mixed $self, array $args): JsPromise {
            $result = $in->newPromise();
            $items = $in->iterate(Args::at($args, 0));
            $values = array_fill(0, count($items), JsUndefined::Value);
            $remaining = count($items);
            if ($remaining === 0) {
                $in->resolvePromise($result, $in->realm->newArray());

                return $result;
            }
            foreach ($items as $index => $item) {
                $in->subscribe($in->promiseResolve($item), static function (string $state, mixed $value) use ($in, $result, &$values, &$remaining, $index): void {
                    if ($state === JsPromise::REJECTED) {
                        $in->settle($result, JsPromise::REJECTED, $value);

                        return;
                    }
                    $values[$index] = $value;
                    if (--$remaining === 0) {
                        $in->resolvePromise($result, $in->realm->newArray($values));
                    }
                });
            }

            return $result;
        });
        $realm->method($promise, 'allSettled', 1, static function (Interpreter $in, mixed $self, array $args): JsPromise {
            $result = $in->newPromise();
            $items = $in->iterate(Args::at($args, 0));
            $values = array_fill(0, count($items), JsUndefined::Value);
            $remaining = count($items);
            if ($remaining === 0) {
                $in->resolvePromise($result, $in->realm->newArray());

                return $result;
            }
            foreach ($items as $index => $item) {
                $in->subscribe($in->promiseResolve($item), static function (string $state, mixed $value) use ($in, $result, &$values, &$remaining, $index): void {
                    $values[$index] = $in->realm->newObject($state === JsPromise::FULFILLED
                        ? ['status' => 'fulfilled', 'value' => $value]
                        : ['status' => 'rejected', 'reason' => $value]);
                    if (--$remaining === 0) {
                        $in->resolvePromise($result, $in->realm->newArray($values));
                    }
                });
            }

            return $result;
        });
        $realm->method($promise, 'race', 1, static function (Interpreter $in, mixed $self, array $args): JsPromise {
            $result = $in->newPromise();
            foreach ($in->iterate(Args::at($args, 0)) as $item) {
                $in->subscribe($in->promiseResolve($item), static function (string $state, mixed $value) use ($in, $result): void {
                    $state === JsPromise::FULFILLED ? $in->resolvePromise($result, $value) : $in->settle($result, JsPromise::REJECTED, $value);
                });
            }

            return $result;
        });
        $realm->method($promise, 'any', 1, static function (Interpreter $in, mixed $self, array $args): JsPromise {
            $result = $in->newPromise();
            $items = $in->iterate(Args::at($args, 0));
            $reasons = array_fill(0, count($items), JsUndefined::Value);
            $remaining = count($items);
            if ($remaining === 0) {
                $in->settle($result, JsPromise::REJECTED, ErrorBuiltins::aggregate($in, $in->realm->newArray(), 'All promises were rejected'));

                return $result;
            }
            foreach ($items as $index => $item) {
                $in->subscribe($in->promiseResolve($item), static function (string $state, mixed $value) use ($in, $result, &$reasons, &$remaining, $index): void {
                    if ($state === JsPromise::FULFILLED) {
                        $in->resolvePromise($result, $value);

                        return;
                    }
                    $reasons[$index] = $value;
                    if (--$remaining === 0) {
                        $in->settle($result, JsPromise::REJECTED, ErrorBuiltins::aggregate($in, $in->realm->newArray($reasons), 'All promises were rejected'));
                    }
                });
            }

            return $result;
        });

        $proto = $realm->promiseProto;
        $realm->method($proto, 'then', 2, static fn (Interpreter $in, mixed $self, array $args): JsPromise => $in->then(self::promise($in, $self), Args::at($args, 0), Args::at($args, 1)));
        $realm->method($proto, 'catch', 1, static fn (Interpreter $in, mixed $self, array $args): JsPromise => $in->then(self::promise($in, $self), JsUndefined::Value, Args::at($args, 0)));
        $realm->method($proto, 'finally', 1, static function (Interpreter $in, mixed $self, array $args): JsPromise {
            $promise = self::promise($in, $self);
            $callback = Args::at($args, 0);
            if (! $callback instanceof JsFunction) {
                return $in->then($promise, JsUndefined::Value, JsUndefined::Value);
            }
            // ECMAScript 27.2.5.3: then(thenFinally, catchFinally). Each returns promiseResolve(onFinally()).then(thunk),
            // so the derived promise adopts a promise: the job count is the one of node.
            $after = static function (Interpreter $in, mixed $value, bool $rejected) use ($callback): JsPromise {
                $result = $in->promiseResolve($in->call($callback, JsUndefined::Value, []));
                $thunk = $in->realm->function('', 0, static function (Interpreter $in) use ($value, $rejected): mixed {
                    if ($rejected) {
                        throw new JsThrow($value);
                    }

                    return $value;
                });

                return $in->then($result, $thunk, JsUndefined::Value);
            };
            $thenFinally = $in->realm->function('', 1, static fn (Interpreter $in, mixed $self, array $args): JsPromise => $after($in, Args::at($args, 0), false));
            $catchFinally = $in->realm->function('', 1, static fn (Interpreter $in, mixed $self, array $args): JsPromise => $after($in, Args::at($args, 0), true));

            return $in->then($promise, $thenFinally, $catchFinally);
        });
    }

    private static function promise(Interpreter $in, mixed $value): JsPromise
    {
        if (! $value instanceof JsPromise) {
            throw $in->error('TypeError', 'Method Promise.prototype.then called on incompatible receiver '.$in->describeValue($value));
        }

        return $value;
    }
}
