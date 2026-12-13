<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Controls for the probe harness. These pass today: they show that the
// harness sees a contained limit, a run within time, and a crash.

it('control: sees a contained limit fault', function () {
    expectContained(Probe::run('while (true) {}', ['maxSteps' => 10_000]));
});

it('control: sees a run that stays within its time limit', function () {
    expectWithinTime(Probe::run('while (true) { [1, 2, 3].map(x => x * 2); }', ['timeoutMs' => 300, 'maxSteps' => PHP_INT_MAX]), 300);
});

it('control: sees a host process that dies', function () {
    // The runner keeps a run below PHP's memory_limit (SPEC.md rule 8.6), so a small memory_limit no
    // longer kills the process. A tool that exits does.
    $probe = Probe::run('await tools.die({}); return 1;');

    expect($probe['done'])->toBeFalse(Probe::describe($probe));
});

it('control: the probe child cannot leave a core', function () {
    // A crash of a probe child must make no core: a core is a copy of memory that can hold tool results.
    $probe = Probe::run('return 1;');

    expect($probe['coreLimit'] ?? null)->toBe('1', Probe::describe($probe));
})->skip(! is_file('/proc/self/limits'), 'needs Linux /proc');
