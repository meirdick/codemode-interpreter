<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

/*
 * When a run ends (SPEC.md rules 6.1 to 6.3): when the top-level promise has
 * settled, no tool call is in flight and the job queue is empty. A call made
 * before the end runs and counts, also when no code awaits it, and its
 * continuations run. The expected values are those of the reference
 * (packages/codemode/reference/run-node.mjs).
 */

function endOfRun(string $source): array
{
    $bridge = new FakeBridge(['status' => static fn (array $args): array => ['ok' => true]]);
    $result = runnerAt('2026-12-01T00:00:00Z')->run($source, $bridge);

    return [$result->ok ? $result->json : $result->error?->message, $result->logs, count($bridge->calls)];
}

it('runs the calls and continuations that the program started, after it settles', function () {
    $source = <<<'JS'
async function main() { await tools.status({}); await tools.status({}); console.log('after'); }
main();
return 1;
JS;

    expect(endOfRun($source))->toBe(['1', ['after'], 2]);
});

it('runs every job before the end, and a tool call settles after the job queue is empty', function () {
    $source = <<<'JS'
let t = 0; let stop = false;
const tick = () => { if (!stop && t < 100) { t++; Promise.resolve().then(tick); } };
Promise.resolve().then(tick);
await tools.status({});
stop = true;
const a = t;
Promise.resolve().then(() => console.log('queued before return'));
async function late() { await null; await null; console.log('two turns later'); }
late();
async function main() { await tools.status({}); console.log('after call'); }
main();
return a;
JS;

    expect(endOfRun($source))->toBe(['100', ['queued before return', 'two turns later', 'after call'], 2]);
});

it('waits for all work that the program awaits', function () {
    $source = <<<'JS'
const results = await Promise.all([1, 2, 3].map(async (n) => { await tools.status({}); console.log('done ' + n); return n; }));
return results;
JS;

    expect(endOfRun($source))->toBe(['[1,2,3]', ['done 1', 'done 2', 'done 3'], 3]);
});
