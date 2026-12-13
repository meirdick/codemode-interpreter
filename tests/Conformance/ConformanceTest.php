<?php

declare(strict_types=1);

use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\ConformanceCase;
use CodeMode\Testing\ConformanceCases;

// SPEC.md section 16: every case passes. The interpreter has one variant.
it('passes the conformance case', function (ConformanceCase $case) {
    expect($case->check(fn () => new InterpreterRunner))->toBe([]);
})->with(ConformanceCases::dataset());
