<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

function asyncTools(): array
{
    return [
        'double' => fn (array $a) => $a['n'] * 2,
        'fail' => fn (array $a) => throw new ToolCallFailed('It failed: '.($a['why'] ?? 'no reason')),
    ];
}

it('gives a settled promise for a tool call', function () {
    expect(jsValue('const p = tools.double({ n: 2 }); return [p instanceof Promise, await p];', asyncTools()))->toBe([true, 4]);
});

it('awaits a plain value as itself', function () {
    expect(jsValue('return [await 1, await "a", await null, await undefined];'))->toBe([1, 'a', null, null]);
});

it('runs Promise.all over tool calls in order', function () {
    $bridge = new FakeBridge(asyncTools());
    $result = (new InterpreterRunner)->run('return await Promise.all([1, 2, 3].map((n) => tools.double({ n })));', $bridge);

    expect($result->value)->toBe([2, 4, 6])
        ->and(array_column($bridge->calls, 'arguments'))->toBe([['n' => 1], ['n' => 2], ['n' => 3]]);
});

it('rejects Promise.all with the first failure, which the program can catch', function () {
    $source = <<<'JS'
        try {
          await Promise.all([tools.double({ n: 1 }), tools.fail({ why: 'first' }), tools.fail({ why: 'second' })]);
        } catch (e) {
          return e.message;
        }
        JS;

    expect(jsValue($source, asyncTools()))->toBe('It failed: first');
});

// Node 26 order: an async function runs until its first await, then the caller goes on.
it('runs an async function until its first await, then the caller goes on', function () {
    $source = <<<'JS'
        const log = [];
        async function work() { log.push('start'); await null; log.push('end'); return 'done'; }
        const p = work();
        log.push('after call');
        return [log, await p];
        JS;

    expect(jsValue($source))->toBe([['start', 'after call', 'end'], 'done']);
});

// Node 26 order: a then callback runs as a job, after the code that registered it.
it('runs then callbacks as jobs after the current code', function () {
    expect(jsValue("const order = []; Promise.resolve().then(() => order.push('then')); order.push('sync'); return order;"))
        ->toBe(['sync', 'then']);
});

it('fails the run on a rejected promise that nothing handles', function () {
    $result = runJs("tools.fail({ why: 'ignored' });\nreturn 'finished';", asyncTools());

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Tool)
        ->and($result->error->message)->toBe('Unhandled rejection: It failed: ignored');
});

it('counts a rejection as handled when the program awaits, catches or combines it', function (string $source) {
    expect(runJs($source, asyncTools())->ok)->toBeTrue();
})->with([
    'await in try' => ["const p = tools.fail({}); try { await p; } catch {} return 1;"],
    'catch' => ["tools.fail({}).catch(() => null); return 1;"],
    'then with handler' => ["tools.fail({}).then(null, () => null); return 1;"],
    'allSettled' => ["await Promise.allSettled([tools.fail({})]); return 1;"],
    'async function that catches' => ["async function safe() { try { return await tools.fail({}); } catch { return null; } } safe(); return 1;"],
]);

it('reports an uncaught tool error as a tool error', function () {
    $result = runJs("const x = await tools.fail({ why: 'down' });", asyncTools());

    expect($result->error->type)->toBe(ErrorType::Tool)
        ->and($result->error->message)->toBe('It failed: down');
});

it('reports a rethrown tool error as a tool error', function () {
    $result = runJs("try { await tools.fail({}); } catch (e) { throw e; }", asyncTools());

    expect($result->error->type)->toBe(ErrorType::Tool);
});

it('reports an await on a promise that never settles', function () {
    $result = runJs('await new Promise(() => {});');

    expect($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toBe('The program never finished: a promise is never settled.');
});

it('routes every way of calling a tool through the bridge', function () {
    $bridge = new FakeBridge(asyncTools());
    $source = <<<'JS'
        const { double } = tools;
        const viaName = await tools.double({ n: 1 });
        const viaIndex = await tools['double']({ n: 2 });
        const viaDestructure = await double({ n: 3 });
        const viaCall = await tools.double.call(null, { n: 4 });
        const viaApply = await tools.double.apply(null, [{ n: 5 }]);
        const viaBind = await tools.double.bind(null)({ n: 6 });
        const viaMap = await Promise.all([7].map(n => tools.double({ n })));
        return [viaName, viaIndex, viaDestructure, viaCall, viaApply, viaBind, viaMap[0]];
        JS;
    $result = (new InterpreterRunner)->run($source, $bridge);

    expect($result->value)->toBe([2, 4, 6, 8, 10, 12, 14])
        ->and($result->toolCalls)->toBe(7)
        ->and(count($bridge->calls))->toBe(7);
});

it('throws the engine TypeError when a program calls a tool that does not exist', function () {
    $result = runJs('await tools.tripple({ n: 1 });', asyncTools());

    expect($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toBe('TypeError: tools.tripple is not a function')
        ->and($result->toolCalls)->toBe(0);
});
