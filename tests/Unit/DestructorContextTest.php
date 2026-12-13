<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Testing\FakeBridge;

// PHP before 8.4 cannot switch fibers inside a destructor. Laravel runs a job
// inside a destructor on the sync queue driver. There a program with await is
// a runner fault before the program starts, never a program error
// (FiberContext). PHP 8.4 and later run it as anywhere else.

const FIBERS_IN_DESTRUCTORS = PHP_VERSION_ID >= 80400;

/** Run a program with one echo tool inside $context. Gives the result or the RunnerUnavailable, and the bridge. */
function runIn(Closure $context, string $source): array
{
    $bridge = new FakeBridge(['echo' => fn (array $a): array => $a]);
    $outcome = $context(function () use ($source, $bridge): RunResult|RunnerUnavailable {
        try {
            return (new InterpreterRunner)->run($source, $bridge);
        } catch (RunnerUnavailable $fault) {
            return $fault;
        }
    });

    return [$outcome, $bridge];
}

function expectFiberFault(mixed $outcome, FakeBridge $bridge): void
{
    expect($outcome)->toBeInstanceOf(RunnerUnavailable::class)
        ->and($outcome->runner)->toBe('interpreter')
        ->and($outcome->reason)->toBe(RunnerFault::Misconfigured)
        ->and($outcome->toolCalls)->toBe(0)
        ->and($bridge->calls)->toBe([])
        ->and($outcome->getPrevious())->toBeInstanceOf(FiberError::class)
        ->and($outcome->getMessage())->toBe('The interpreter runner is unavailable (misconfigured): PHP '.PHP_VERSION
            .' cannot switch fibers inside a destructor, and the interpreter needs a fiber for await. '
            .'This run is inside a destructor: any __destruct(), also one that the garbage collector or the end of the script calls. '
            ."Laravel's sync queue driver runs each job inside one (PendingDispatch::__destruct). "
            .'Use PHP 8.4 or later, run the program outside the destructor (for a job: a queue worker in place of the sync driver), or use another runner.');
}

it('runs a program with await and a tool call inside a destructor, or faults before the program starts', function (string $source) {
    [$outcome, $bridge] = runIn(inDestructor(...), $source);

    if (FIBERS_IN_DESTRUCTORS) {
        expect($outcome)->toBeInstanceOf(RunResult::class)
            ->and($outcome->ok)->toBeTrue()
            ->and($outcome->value)->toBe(1)
            ->and($outcome->toolCalls)->toBe(1);

        return;
    }
    expectFiberFault($outcome, $bridge);
})->with([
    'await in the outer body' => ['return (await tools.echo({ a: 1 })).a;'],
    'await in a nested async function' => ['const f = async () => (await tools.echo({ a: 1 })).a; return f();'],
    'a tool call before the first await' => ['const p = tools.echo({ a: 1 }); const f = async () => (await p).a; return f();'],
]);

it('faults for an await in a function that the program never calls', function () {
    [$outcome, $bridge] = runIn(inDestructor(...), 'const unused = async () => await 1; return 2;');

    if (FIBERS_IN_DESTRUCTORS) {
        expect($outcome->ok)->toBeTrue()->and($outcome->value)->toBe(2);

        return;
    }
    expectFiberFault($outcome, $bridge);
});

it('runs a program without await inside a destructor on every PHP version', function (string $source, mixed $value, int $calls) {
    [$outcome, $bridge] = runIn(inDestructor(...), $source);

    expect($outcome)->toBeInstanceOf(RunResult::class)
        ->and($outcome->ok)->toBeTrue()
        ->and($outcome->value)->toBe($value)
        ->and($outcome->toolCalls)->toBe($calls)
        ->and($bridge->calls)->toHaveCount($calls);
})->with([
    'no tool call' => ['return 1 + 1;', 2, 0],
    'a tool call' => ['return tools.echo({ a: 1 });', ['a' => 1], 1],
    'then in place of await' => ['return tools.echo({ a: 1 }).then((r) => r.a + 1);', 2, 1],
    'an async function without await' => ['const f = async () => 3; return f();', 3, 0],
    'await in a text only' => ['return "await";', 'await', 0],
]);

it('gives the program error that it finds before the program starts, also inside a destructor', function (string $source, ErrorType $type) {
    [$outcome, $bridge] = runIn(inDestructor(...), $source);

    expect($outcome)->toBeInstanceOf(RunResult::class)
        ->and($outcome->error?->type)->toBe($type)
        ->and($outcome->toolCalls)->toBe(0)
        ->and($bridge->calls)->toBe([]);
})->with([
    'syntax' => ['await tools.echo({}); return (;', ErrorType::Syntax],
    'for await' => ['for await (const x of [tools.echo({ a: 1 })]) { return x.a; }', ErrorType::Unsupported],
]);

it('faults inside a destructor that runs in a fiber, and in a destructor of a reference cycle', function (Closure $context) {
    [$outcome, $bridge] = runIn($context, 'return (await tools.echo({ a: 1 })).a;');

    if (FIBERS_IN_DESTRUCTORS) {
        expect($outcome->ok)->toBeTrue()->and($outcome->value)->toBe(1);

        return;
    }
    expectFiberFault($outcome, $bridge);
})->with([
    'destructor in a fiber' => [function (Closure $work): mixed {
        $fiber = new Fiber(fn (): mixed => inDestructor($work));
        $fiber->start();

        return $fiber->getReturn();
    }],
    'reference cycle that gc_collect_cycles() ends' => [function (Closure $work): mixed {
        $value = null;
        $holder = new class(function () use ($work, &$value): void {
            $value = $work();
        })
        {
            public ?object $self = null;

            public function __construct(private readonly Closure $onDestruct) {}

            public function __destruct()
            {
                ($this->onDestruct)();
            }
        };
        $holder->self = $holder;
        unset($holder);
        gc_collect_cycles();

        return $value;
    }],
]);

it('runs a program with await in a generator, a fiber and a plain call on every PHP version', function (Closure $context) {
    [$outcome, $bridge] = runIn($context, 'const f = async () => (await tools.echo({ a: 1 })).a; return await f();');

    expect($outcome)->toBeInstanceOf(RunResult::class)
        ->and($outcome->value)->toBe(1)
        ->and($bridge->calls)->toHaveCount(1);
})->with([
    'generator' => [function (Closure $work): mixed {
        $generator = (function () use ($work) {
            yield $work();
        })();

        return $generator->current();
    }],
    'fiber' => [function (Closure $work): mixed {
        $fiber = new Fiber($work);
        $fiber->start();

        return $fiber->getReturn();
    }],
    'plain call' => [fn (Closure $work): mixed => $work()],
]);

it('allows the fiber switch in every other context of a PHP callback', function (Closure $context) {
    // F7 of the check of the fiber fix: the message says that the run is in
    // a destructor. On PHP 8.2 and 8.3 only a destructor forbids the switch;
    // these contexts run a program with await on every PHP version.
    [$outcome, $bridge] = runIn($context, 'return (await tools.echo({ a: 1 })).a;');

    expect($outcome)->toBeInstanceOf(RunResult::class)
        ->and($outcome->value)->toBe(1)
        ->and($bridge->calls)->toHaveCount(1);
})->with([
    'output buffer callback' => [function (Closure $work): mixed {
        $value = null;
        ob_start(function (string $buffer) use ($work, &$value): string {
            $value ??= $work();

            return '';
        });
        echo 'x';
        ob_end_flush();

        return $value;
    }],
    'error handler' => [function (Closure $work): mixed {
        $value = null;
        set_error_handler(function () use ($work, &$value): bool {
            $value = $work();

            return true;
        });
        try {
            trigger_error('probe', E_USER_NOTICE);
        } finally {
            restore_error_handler();
        }

        return $value;
    }],
    '__toString' => [function (Closure $work): mixed {
        $value = null;
        $object = new class(function () use ($work, &$value): void {
            $value = $work();
        })
        {
            public function __construct(private readonly Closure $onString) {}

            public function __toString(): string
            {
                ($this->onString)();

                return '';
            }
        };
        (string) $object;

        return $value;
    }],
    'usort callback' => [function (Closure $work): mixed {
        $value = null;
        $list = [2, 1];
        usort($list, function (int $a, int $b) use ($work, &$value): int {
            $value ??= $work();

            return $a <=> $b;
        });

        return $value;
    }],
]);

it('runs normally after a fault inside a destructor', function () {
    runIn(inDestructor(...), 'return await 1;');
    [$outcome] = runIn(fn (Closure $work): mixed => $work(), 'return (await tools.echo({ a: 5 })).a;');

    expect($outcome->ok)->toBeTrue()->and($outcome->value)->toBe(5);
});
