<?php

declare(strict_types=1);

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Testing\ConformanceCase;
use CodeMode\Testing\ConformanceCases;
use CodeMode\Testing\FakeBridge;

// Each case again, inside a destructor (Laravel's sync queue driver runs jobs
// there). PHP 8.4 and later: the reference outcome. PHP 8.2 and 8.3 cannot
// switch fibers there: a case without await gives the reference outcome, and
// a case with await gets RunnerUnavailable(misconfigured) before the program
// starts (FiberContext). Never a program error, never another value.
it('passes the conformance case inside a destructor, or faults before the program starts', function (ConformanceCase $case) {
    $runner = new class implements CodeRunner
    {
        /** @var list<array{0: RunnerUnavailable, 1: int}> each fault and the calls that the bridge saw */
        public array $faults = [];

        private InterpreterRunner $inner;

        public function __construct()
        {
            $this->inner = new InterpreterRunner;
        }

        public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
        {
            try {
                return $this->inner->run($source, $bridge, $limits, $inputs);
            } catch (RunnerUnavailable $fault) {
                $this->faults[] = [$fault, $bridge instanceof FakeBridge ? count($bridge->calls) : -1];

                throw $fault;
            }
        }
    };

    $failures = inDestructor(fn () => $case->check($runner));

    if (PHP_VERSION_ID >= 80400 || $runner->faults === []) {
        expect($runner->faults)->toBe([])->and($failures)->toBe([]);

        return;
    }

    expect($case->source)->toContain('await');
    foreach ($runner->faults as [$fault, $bridgeCalls]) {
        expect($fault->reason)->toBe(RunnerFault::Misconfigured)
            ->and($fault->toolCalls)->toBe(0)
            ->and($bridgeCalls)->toBe(0)
            ->and($fault->getMessage())->toContain('PHP '.PHP_VERSION)->toContain('destructor')->toContain('PHP 8.4 or later');
    }
    // The only mismatch of the case is the fault itself.
    expect($failures)->not->toBe([])
        ->each->toMatch('/^(run 2: )?run\(\) threw '.preg_quote(RunnerUnavailable::class, '/').': /');
})->with(ConformanceCases::dataset());
