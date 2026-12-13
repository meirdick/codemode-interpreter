<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Findings D1 and D2 in ATTACKS.md of this package. maxOutputBytes caps
// "result JSON plus logs". The error message goes back to the model too.

// D1 (high): RunError::$message has no size cap. A thrown 4 MB string comes
// back as a 4 MB message with the default 64 KB output limit.
it('D1: caps the error message at the output limit', function (string $tail) {
    $probe = Probe::run(attackDoubled('x', 22).' '.$tail);
    $why = Probe::describe($probe);

    expect($probe['done'])->toBeTrue($why)
        ->and($probe['runs'][0]['ok'])->toBeFalse($why)
        ->and($probe['runs'][0]['messageBytes'])->toBeLessThanOrEqual(65_536, $why);
})->with([
    'throw a string' => ['throw s;'],
    'throw new Error' => ['throw new Error(s);'],
    'read a property of undefined' => ['let u; return u[s];'],
    'unhandled rejection' => ['Promise.reject(s); return 1;'],
    'tool error text' => ["await tools.fail({message: s});"],
    'RegExp syntax error' => ['new RegExp(s + "(");'],
]);

// D2 (high): an empty log line counts 0 bytes, so the log array grows
// without bound: 300000 lines with maxOutputBytes = 1000.
it('D2: counts every log line against the output limit', function () {
    $probe = Probe::run('for (let i = 0; i < 300000; i++) console.log(); return 1;', ['maxOutputBytes' => 1000, 'maxSteps' => 100_000_000]);

    expectContained($probe);
});
