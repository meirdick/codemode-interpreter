<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

/*
 * Each program in tests/Oracle/cases.php must give the same JSON as node.
 * The expected JSON was made by tests/Oracle/generate.php.
 */

$cases = require __DIR__.'/../Oracle/cases.php';
$expected = json_decode((string) file_get_contents(__DIR__.'/../Oracle/expected.json'), true);

$dataset = [];
foreach ($cases as $name => $source) {
    $dataset[$name] = [$source, $expected[$name] ?? null];
}

it('gives the same result as node', function (string $source, ?string $expectedJson) {
    expect($expectedJson)->not->toBeNull('Run tests/Oracle/generate.php to record the node result.');

    $result = runnerAt('2024-03-15T12:00:00Z')->run($source, new FakeBridge);

    expect($result->error?->message)->toBeNull()
        ->and($result->json)->toBe($expectedJson);
})->with($dataset);
