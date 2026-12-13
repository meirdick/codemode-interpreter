<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Values;

/**
 * Frees value graphs without deep C recursion. PHP frees a chain of
 * objects recursively, so a program that builds a linked list of 300000
 * nodes would overflow the C stack when the list is released. Each value
 * object parks its children here from its destructor; drain() releases
 * them in a loop, one level at a time. A destructor moves the children
 * out, so an object that is freed a second time (after the cycle collector
 * ran its destructor) has nothing left to free recursively.
 */
final class Teardown
{
    /** @var list<object> */
    private static array $parked = [];

    /** @param  iterable<mixed>  $values */
    public static function park(iterable $values): void
    {
        foreach ($values as $value) {
            if (is_object($value)) {
                self::$parked[] = $value;
            } elseif (is_array($value)) {
                self::park($value);
            }
        }
    }

    /** Release everything a run left behind, cyclic garbage included. */
    public static function releaseAll(): void
    {
        do {
            self::drain();
        } while (gc_collect_cycles() > 0 || self::$parked !== []);
    }

    public static function drain(): void
    {
        while (self::$parked !== []) {
            $batch = self::$parked;
            self::$parked = [];
            unset($batch);
        }
    }
}
