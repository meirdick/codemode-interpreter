<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\Args;
use CodeMode\Interpreter\Runtime\Conv;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Values\JsIterator;
use CodeMode\Interpreter\Values\JsUndefined;
use Generator;

/**
 * The iterators that keys(), values(), entries() and matchAll() return:
 * next() and the iterator helpers. map, filter, drop, take and flatMap are
 * lazy, as in JavaScript.
 */
final class IteratorBuiltins
{
    public static function install(Realm $realm): void
    {
        $method = static function (string $name, int $arity, \Closure $body) use ($realm): void {
            $realm->method($name === 'next' ? $realm->iteratorProto : $realm->iteratorHelpersProto, $name, $arity, static function (Interpreter $in, mixed $self, array $args) use ($name, $body): mixed {
                if (! $self instanceof JsIterator) {
                    throw $in->error('TypeError', "Iterator.prototype.{$name} called on a value that is not an iterator");
                }

                return $body($in, $self, $args);
            });
        };
        $method('next', 0, static function (Interpreter $in, JsIterator $self, array $args): mixed {
            [$done, $value] = $in->iteratorStep($self);

            return $in->realm->newObject(['value' => $value, 'done' => $done]);
        });
        $method('toArray', 0, static fn (Interpreter $in, JsIterator $self, array $args): mixed => $in->realm->newArray($in->iterate($self)));
        $method('map', 1, static function (Interpreter $in, JsIterator $self, array $args): JsIterator {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Iterator.prototype.map');

            return $in->realm->newIterator((static function () use ($in, $self, $callback): Generator {
                foreach (self::each($in, $self) as $index => $value) {
                    yield $in->call($callback, JsUndefined::Value, [$value, $index]);
                }
            })());
        });
        $method('filter', 1, static function (Interpreter $in, JsIterator $self, array $args): JsIterator {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Iterator.prototype.filter');

            return $in->realm->newIterator((static function () use ($in, $self, $callback): Generator {
                foreach (self::each($in, $self) as $index => $value) {
                    if (Conv::truthy($in->call($callback, JsUndefined::Value, [$value, $index]))) {
                        yield $value;
                    }
                }
            })());
        });
        $method('flatMap', 1, static function (Interpreter $in, JsIterator $self, array $args): JsIterator {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Iterator.prototype.flatMap');

            return $in->realm->newIterator((static function () use ($in, $self, $callback): Generator {
                foreach (self::each($in, $self) as $index => $value) {
                    foreach ($in->iterate($in->call($callback, JsUndefined::Value, [$value, $index])) as $inner) {
                        yield $inner;
                    }
                }
            })());
        });
        foreach (['drop' => false, 'take' => true] as $name => $take) {
            $method($name, 1, static function (Interpreter $in, JsIterator $self, array $args) use ($name, $take): JsIterator {
                $limit = $in->toNum(Args::at($args, 0));
                if (is_nan((float) $limit) || $limit < 0) {
                    throw $in->error('RangeError', Conv::numberToString($limit).' must be positive');
                }
                $limit = Conv::toIntegerOrInfinity($limit);

                return $in->realm->newIterator((static function () use ($in, $self, $limit, $take): Generator {
                    if ($take && $limit <= 0) {
                        return;
                    }
                    foreach (self::each($in, $self) as $index => $value) {
                        if ($take) {
                            yield $value;
                            if ($index + 1 >= $limit) {
                                return;
                            }
                        } elseif ($index >= $limit) {
                            yield $value;
                        }
                    }
                })());
            });
        }
        $method('forEach', 1, static function (Interpreter $in, JsIterator $self, array $args): JsUndefined {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Iterator.prototype.forEach');
            foreach (self::each($in, $self) as $index => $value) {
                $in->call($callback, JsUndefined::Value, [$value, $index]);
            }

            return JsUndefined::Value;
        });
        $method('reduce', 1, static function (Interpreter $in, JsIterator $self, array $args): mixed {
            $callback = ObjectBuiltins::callback($in, Args::at($args, 0), 'Iterator.prototype.reduce');
            $values = self::each($in, $self);
            if (count($args) >= 2) {
                $accumulator = $args[1];
            } else {
                if (! $values->valid()) {
                    throw $in->error('TypeError', 'Reduce of empty iterator with no initial value');
                }
                $accumulator = $values->current();
                $values->next();
            }
            for (; $values->valid(); $values->next()) {
                $accumulator = $in->call($callback, JsUndefined::Value, [$accumulator, $values->current(), $values->key()]);
            }

            return $accumulator;
        });
        foreach (['some' => true, 'every' => false, 'find' => null] as $name => $stopOn) {
            $method($name, 1, static function (Interpreter $in, JsIterator $self, array $args) use ($name, $stopOn): mixed {
                $callback = ObjectBuiltins::callback($in, Args::at($args, 0), "Iterator.prototype.{$name}");
                foreach (self::each($in, $self) as $index => $value) {
                    $hit = Conv::truthy($in->call($callback, JsUndefined::Value, [$value, $index]));
                    if ($stopOn === null && $hit) {
                        return $value;
                    }
                    if ($stopOn !== null && $hit === $stopOn) {
                        return $stopOn;
                    }
                }

                return $stopOn === null ? JsUndefined::Value : ! $stopOn;
            });
        }
    }

    /**
     * The values of an iterator, one step each, keyed by counter. Each
     * step counts as one call (Interpreter::iteratorStep()): a step of a
     * helper resumes the helper before it, recursively in C.
     *
     * @return Generator<int, mixed>
     */
    private static function each(Interpreter $in, JsIterator $iterator): Generator
    {
        for ($index = 0; ; $index++) {
            [$done, $value] = $in->iteratorStep($iterator);
            if ($done) {
                return;
            }
            $in->meter->step();
            yield $index => $value;
        }
    }
}
