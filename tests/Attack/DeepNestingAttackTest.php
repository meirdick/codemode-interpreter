<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Deep nesting must end the run with a row, never with a crash of PHP. PHP
// frees a nested value recursively in C and walks some values recursively in
// C (a generator that resumes the next one), so a deep value can overflow the
// C stack (SIGSEGV). Each case runs in a child PHP process (Probe) with a core
// limit of 1 byte, so a crash fails the test and leaves no core.
//
// The raised limits are far above the defaults, as a host may set them: the
// memory cap and the step cap do not stop these programs before the depth.

const DEEP_RAISED = ['maxSteps' => 200_000_000, 'maxMemoryBytes' => 1_200_000_000, 'timeoutMs' => 120_000];

/**
 * The child must survive and give this row: the JSON of a success, or the
 * type (and the start of the message) of a failure.
 */
function expectDeepRow(array $probe, ?string $json, ?string $type = null, string $message = ''): void
{
    $why = Probe::describe($probe);
    expect($probe['signal'])->toBeNull('PHP died by a signal: '.$why)
        ->and($probe['done'])->toBeTrue('The host process did not survive: '.$why);
    $run = $probe['runs'][0];
    if ($type === null) {
        expect($run['ok'])->toBeTrue($why)->and($run['json'])->toBe($json, $why);
    } else {
        expect($run['ok'])->toBeFalse($why)
            ->and($run['type'])->toBe($type, $why)
            ->and((string) $run['message'])->toStartWith($message === '' ? (string) $run['message'] : $message);
    }
}

function deepProbe(string $source, ?array $limits = DEEP_RAISED): array
{
    return Probe::run($source, $limits, memoryMb: $limits === null ? 256 : 1800, timeoutSeconds: 120.0);
}

it('ends a run with a chain of iterator helpers with a row', function (string $source, ?string $json, ?string $type, string $message = '') {
    expectDeepRow(deepProbe(preg_replace('/\bN\b/', '50000', $source)), $json, $type, $message);
})->with([
    'map, not read' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.map((x) => x); return 1;', '1', null],
    'filter, not read' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.filter((x) => true); return 1;', '1', null],
    'take, not read' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.take(5); return 1;', '1', null],
    'drop, not read' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.drop(0); return 1;', '1', null],
    'flatMap, not read' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.flatMap((x) => [x]); return 1;', '1', null],
    'map, read' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.map((x) => x); return [...it].length;', null, 'limit', 'Engine limit exceeded'],
    'map, one step' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.map((x) => x); return it.next().value;', null, 'limit', 'Engine limit exceeded'],
    'take, toArray' => ['let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.take(5); return it.toArray().length;', null, 'limit', 'Engine limit exceeded'],
    // A fiber has a C stack of 2 MB (fiber.stack_size), not 8 MB: on PHP 8.2 a chain of 5000 crashed only there.
    'map, read in a fiber' => ['return await (async () => { await null; let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.map((x) => x); return [...it].length; })();', null, 'limit', 'Engine limit exceeded'],
    'drop, Array.from in a fiber' => ['return await (async () => { await null; let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.drop(0); return Array.from(it).length; })();', null, 'limit', 'Engine limit exceeded'],
    // The callback gives a new helper: the steps nest through flatMap and the spread, not through a chain.
    'flatMap recursion' => ['function f(n) { return n === 0 ? [1].values() : [1].values().flatMap(() => f(n - 1)); } return [...f(N)].length;', null, 'limit', 'Engine limit exceeded'],
    'flatMap recursion in a fiber' => ['function f(n) { return n === 0 ? [1].values() : [1].values().flatMap(() => f(n - 1)); } return await (async () => { await null; return [...f(N)].length; })();', null, 'limit', 'Engine limit exceeded'],
]);

it('reads a chain of 1000 iterator helpers, in the main stack and in a fiber', function (string $source) {
    // The steps count as calls (rule 8.7: at least 1000), so a chain of 1000 still runs.
    expectDeepRow(deepProbe(str_replace('N', '1000', $source), null), '3');
})->with([
    'main stack' => 'let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.map((x) => x); return [...it].length;',
    'fiber' => 'return await (async () => { await null; let it = [1, 2, 3].values(); for (let i = 0; i < N; i++) it = it.map((x) => x); return [...it].length; })();',
]);

it('ends a run with a chain of iterator helpers with a row also at the default limits', function () {
    expectDeepRow(deepProbe('let it = [1, 2, 3].values(); for (let i = 0; i < 15000; i++) it = it.map((x) => x); return 1;', null), '1');
});

it('ends a run with a tool result of deeply nested PHP arrays with a row', function (string $arguments, ?array $limits) {
    // The host builds the value, so the memory cap of the run does not see it.
    expectDeepRow(deepProbe("const r = await tools.nested({$arguments}); return 1;", $limits), null, 'limit', 'Depth limit exceeded');
})->with([
    'lists, raised limits' => ['{ depth: 300000 }', DEEP_RAISED],
    'keyed arrays, raised limits' => ['{ depth: 300000, assoc: true }', DEEP_RAISED],
    'lists, default limits' => ['{ depth: 300000 }', null],
]);

it('survives a deep tool result that is not JSON data: run() throws the host fault', function (string $arguments, ?array $limits, bool $ignoreArgs) {
    // Json::encode() throws, and the fault leaves run() (rule 4.8). PHP must not crash when the
    // gateway drops the value, nor when the host frees the exception: with
    // zend.exception_ignore_args=0 (the default without a php.ini) a trace keeps its arguments.
    $probe = Probe::run("await tools.nested({$arguments}); return 1;", $limits, memoryMb: $limits === null ? 256 : 1800, timeoutSeconds: 120.0, ignoreArgs: $ignoreArgs);
    $why = Probe::describe($probe);

    expect($probe['signal'])->toBeNull('PHP died by a signal: '.$why)
        ->and($probe['done'])->toBeTrue('The host process did not survive: '.$why)
        ->and($probe['runs'][0]['threw'] ?? null)->toBe('InvalidArgumentException', $why)
        ->and((string) ($probe['runs'][0]['message'] ?? ''))->toStartWith('The value is not JSON data (rule 5.3)');
})->with([
    'chain of objects' => '{ depth: 300000, objects: true }',
    'NAN beside a deep list' => '{ depth: 300000, beside: "NAN" }',
    'an object beside a deep list' => '{ depth: 300000, beside: "object" }',
])->with([
    'raised limits' => [DEEP_RAISED],
    'default limits' => [null],
])->with([
    'exception_ignore_args=0' => false,
    'exception_ignore_args=1' => true,
]);

it('ends a run with a caught deep tool result with a row', function () {
    expectDeepRow(deepProbe('try { await tools.nested({ depth: 300000 }); } catch (e) { return "caught"; } return 1;'), null, 'limit', 'Depth limit exceeded');
});

it('ends a run that builds a deep value with a row', function (string $source, ?string $json, ?string $type, string $message) {
    expectDeepRow(deepProbe(preg_replace('/\bN\b/', '200000', $source)), $json, $type, $message);
})->with([
    'chain of objects' => ['let o = null; for (let i = 0; i < N; i++) o = { next: o }; return 1;', '1', null, ''],
    'nested arrays' => ['let a = []; for (let i = 0; i < N; i++) a = [a]; return 1;', '1', null, ''],
    'nested Maps' => ['let m = new Map(); for (let i = 0; i < N; i++) { const n = new Map(); n.set("k", m); m = n; } return 1;', '1', null, ''],
    'Maps as keys' => ['let m = new Map(); for (let i = 0; i < N; i++) { const n = new Map(); n.set(m, 1); m = n; } return 1;', '1', null, ''],
    'nested Sets' => ['let s = new Set(); for (let i = 0; i < N; i++) s = new Set([s]); return 1;', '1', null, ''],
    'chain of closures' => ['let f = () => 0; for (let i = 0; i < N; i++) { const g = f; f = () => g; } return 1;', '1', null, ''],
    'chain of bound functions' => ['let f = function () { return 0; }; for (let i = 0; i < N; i++) f = f.bind(null); return 1;', null, 'limit', 'Memory limit exceeded'],
    'prototype chain' => ['let o = {}; for (let i = 0; i < N; i++) o = Object.create(o); return 1;', '1', null, ''],
    'chain of then' => ['let p = Promise.resolve(0); for (let i = 0; i < N; i++) p = p.then((x) => x + 1); return await p;', '200000', null, ''],
    'chain of then on a pending promise' => ['let go; let p = new Promise((r) => { go = r; }); for (let i = 0; i < N; i++) p = p.then((x) => x + 1); go(0); return await p;', '200000', null, ''],
    'promises resolved with promises' => ['let p = Promise.resolve(0); for (let i = 0; i < N; i++) { const q = p; p = new Promise((r) => r(q)); } return await p;', '0', null, ''],
    'chain of async calls' => ['let p = Promise.resolve(0); for (let i = 0; i < N; i++) { const q = p; p = (async () => (await q) + 1)(); } return await p;', null, 'limit', 'Async limit exceeded'],
    'async recursion' => ['async function f(n) { return n === 0 ? 0 : (await f(n - 1)) + 1; } return await f(N);', null, 'limit', 'Engine limit exceeded'],
    'chain of causes, thrown' => ['let e = new Error("x"); for (let i = 0; i < N; i++) e = new Error("y", { cause: e }); throw e;', null, 'runtime', 'Error: y'],
    'chain of causes, String()' => ['let e = new Error("x"); for (let i = 0; i < N; i++) e = new Error("y", { cause: e }); return String(e);', '"Error: y"', null, ''],
    'chain of causes, console.log' => ['let e = new Error("x"); for (let i = 0; i < N; i++) e = new Error("y", { cause: e }); console.log(e); return 1;', '1', null, ''],
    'deep result' => ['let o = {}; for (let i = 0; i < N; i++) o = { a: o }; return o;', null, 'limit', 'Depth limit exceeded'],
    'deep tool argument' => ['let o = {}; for (let i = 0; i < N; i++) o = { a: o }; return await tools.echo(o);', null, 'limit', 'Engine limit exceeded'],
    'JSON.stringify' => ['let o = {}; for (let i = 0; i < N; i++) o = { a: o }; return JSON.stringify(o).length;', null, 'limit', 'Engine limit exceeded'],
    'JSON.parse' => ['return JSON.parse("[".repeat(N) + "]".repeat(N)).length;', null, 'limit', 'Engine limit exceeded'],
    'structuredClone' => ['let o = {}; for (let i = 0; i < N; i++) o = { a: o }; structuredClone(o); return 1;', null, 'limit', 'Engine limit exceeded'],
    'String() of nested arrays' => ['let a = [1]; for (let i = 0; i < N; i++) a = [a]; return String(a).length;', null, 'limit', 'Engine limit exceeded'],
    'console.log' => ['let o = {}; for (let i = 0; i < N; i++) o = { a: o }; console.log(o); return 1;', '1', null, ''],
    'spread' => ['let o = {}; for (let i = 0; i < N; i++) o = { a: o }; const c = { ...o }; const arr = [...[o]]; return 1;', '1', null, ''],
    'destructuring' => ['let o = { a: null }; for (let i = 0; i < N; i++) o = { a: o }; let n = 0; let cur = o; while (cur) { const { a } = cur; cur = a; n++; } return n;', '200001', null, ''],
    'flat(Infinity)' => ['let a = [1]; for (let i = 0; i < N; i++) a = [a]; return a.flat(Infinity).length;', null, 'limit', 'Engine limit exceeded'],
]);
