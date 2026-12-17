<?php

declare(strict_types=1);

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunResult;
use CodeMode\Testing\FakeBridge;
use CodeMode\NoCoreDump;

// No test child may leave a core: a core can hold tool results (packages/codemode/README.md).
NoCoreDump::apply();

/**
 * Run a program with fake tools and return the result.
 *
 * @param  array<string, Closure(array<string, mixed>): mixed>  $tools
 */
function runJs(string $source, array $tools = [], ?Limits $limits = null, ?CodeRunner $runner = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
{
    return ($runner ?? new InterpreterRunner)->run($source, new FakeBridge($tools), $limits, $inputs, $input);
}

/**
 * Run a program that must succeed and return its decoded value.
 *
 * @param  array<string, Closure(array<string, mixed>): mixed>  $tools
 */
function jsValue(string $source, array $tools = []): mixed
{
    $result = runJs($source, $tools);
    if (! $result->ok) {
        throw new RuntimeException("Program failed: {$result->error?->type->value}: {$result->error?->message}");
    }

    return $result->value;
}

/** Run a program that must succeed and return its exact JSON text. */
function jsJson(string $source): string
{
    $result = runJs($source);
    if (! $result->ok) {
        throw new RuntimeException("Program failed: {$result->error?->type->value}: {$result->error?->message}");
    }

    return (string) $result->json;
}

/**
 * An interpreter runner whose runs use fixed inputs (SPEC.md section 9):
 * the clock at $iso and the Math.random seed, unless a run passes its own.
 */
function runnerAt(string $iso, int $seed = 1, int $maxSteps = CodeMode\Interpreter\Runtime\Meter::DEFAULT_MAX_STEPS): CodeRunner
{
    $nowMs = (int) (new DateTimeImmutable($iso))->format('Uv');

    return new class($nowMs, $seed, $maxSteps) implements CodeRunner
    {
        public function __construct(private readonly int $nowMs, private readonly int $seed, private readonly int $maxSteps) {}

        public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
        {
            return (new InterpreterRunner($this->maxSteps))->run($source, $bridge, $limits, $inputs ?? new RunInputs($this->nowMs, $this->seed), $input);
        }
    };
}

/**
 * Call $work inside a destructor and give its value. PHP before 8.4 cannot
 * switch fibers there; Laravel's sync queue driver runs jobs there
 * (PendingDispatch::__destruct). A Throwable from $work is thrown again here.
 */
function inDestructor(Closure $work): mixed
{
    $value = null;
    $error = null;
    $holder = new class(function () use ($work, &$value, &$error): void {
        try {
            $value = $work();
        } catch (Throwable $e) {
            $error = $e;
        }
    })
    {
        public function __construct(private readonly Closure $onDestruct) {}

        public function __destruct()
        {
            ($this->onDestruct)();
        }
    };
    unset($holder);
    if ($error !== null) {
        throw $error;
    }

    return $value;
}
