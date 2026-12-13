<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use FiberError;
use Peast\Syntax\Node;
use Peast\Traverser;

/**
 * The interpreter runs each async call that has an await in a PHP fiber.
 * PHP before 8.4 cannot switch fibers while a destructor runs: any
 * __destruct(), also one that the garbage collector or the end of the
 * script calls, also inside a fiber. Laravel's sync queue driver runs each
 * job inside one (PendingDispatch::__destruct). On PHP 8.2 and 8.3 no other
 * context forbids the switch (output buffer callbacks, error handlers,
 * autoloaders, __toString, generators and shutdown functions allow it).
 *
 * There the runner cannot give the outcome of a program with await. It
 * throws RunnerUnavailable(misconfigured) before the program starts, so the
 * fault is never a program error (SPEC.md rule 12.14). A program without
 * await needs no fiber and runs as in any other context.
 */
final class FiberContext
{
    public const DRIVER = 'interpreter';

    /**
     * Throw RunnerUnavailable when the program needs a fiber and this PHP
     * context cannot switch fibers. Call it before the program starts.
     */
    public static function check(Node\Node $program): void
    {
        if (PHP_VERSION_ID >= 80400) {
            return;
        }
        $error = self::probe();
        if ($error === null || ! self::hasAwait($program)) {
            return;
        }

        throw new RunnerUnavailable(self::DRIVER, RunnerFault::Misconfigured, self::detail(), 0, $error);
    }

    /** The detail for the log: the PHP version, the context and the ways out. */
    public static function detail(): string
    {
        return 'PHP '.PHP_VERSION.' cannot switch fibers inside a destructor, and the interpreter needs a fiber for await. '
            .'This run is inside a destructor: any __destruct(), also one that the garbage collector or the end of the script calls. '
            .'Laravel\'s sync queue driver runs each job inside one (PendingDispatch::__destruct). '
            .'Use PHP 8.4 or later, run the program outside the destructor (for a job: a queue worker in place of the sync driver), or use another runner.';
    }

    /** Start an empty fiber. Gives the FiberError when this context forbids a switch. */
    private static function probe(): ?FiberError
    {
        try {
            (new \Fiber(static function (): void {}))->start();
        } catch (FiberError $error) {
            return $error;
        }

        return null;
    }

    /** True when the program has an await or a for await anywhere, also in a function that it never calls. */
    private static function hasAwait(Node\Node $program): bool
    {
        $found = false;
        $traverser = new Traverser;
        $traverser->addFunction(static function (Node\Node $node) use (&$found): ?int {
            if ($node instanceof Node\AwaitExpression || ($node instanceof Node\ForOfStatement && $node->getAwait())) {
                $found = true;

                return Traverser::STOP_TRAVERSING;
            }

            return null;
        });
        $traverser->traverse($program);

        return $found;
    }
}
