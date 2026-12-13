<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Interpreter\Tests\Feature\Support\ShopTools;
use CodeMode\Testing\FakeBridge;

/*
 * Realistic glue programs against fake shop tools. Each program must give
 * the same result, logs, tool calls and reports as in node. The node
 * results are in Programs/expected.json, made by Programs/generate.php.
 */

$expected = json_decode((string) file_get_contents(__DIR__.'/Programs/expected.json'), true);
$programs = [];
foreach (glob(__DIR__.'/Programs/*.js') ?: [] as $file) {
    $programs[basename($file, '.js')] = [(string) file_get_contents($file), $expected[basename($file, '.js')] ?? null];
}

it('runs the glue program like node', function (string $source, ?array $node) {
    expect($node)->not->toBeNull('Run Programs/generate.php to record the node result.');

    $shop = new ShopTools;
    $bridge = new FakeBridge($shop->tools());
    $result = runnerAt('2024-06-30T12:00:00Z')->run($source, $bridge);

    expect($result->error?->message)->toBeNull()
        ->and($result->json)->toBe($node['json'])
        ->and($result->logs)->toBe($node['logs'])
        ->and($result->toolCalls)->toBe($node['toolCalls'])
        ->and(count($bridge->calls))->toBe($node['toolCalls'])
        ->and(json_encode($shop->reports))->toBe(json_encode($node['reports']))
        ->and($result->stats['steps'])->toBeLessThan(200_000);
})->with($programs);

it('has twelve glue programs of 20 to 40 lines', function () use ($programs) {
    expect($programs)->toHaveCount(12);
    foreach ($programs as [$source]) {
        expect(substr_count(trim($source), "\n") + 1)->toBeGreaterThanOrEqual(20)->toBeLessThanOrEqual(40);
    }
});
