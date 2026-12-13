<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Async functions run to the end when they are called. The runner doc says only side effects around an unawaited promise can differ, but awaited code also differs: Promise.race picks another winner, Promise.all callbacks run one after the other, and a worker pool gives all work to the first worker.
 * Each expected value is the result of node 26.
 */

it('picks the first settled promise in Promise.race', function () {
    $source = <<<'JS'
const slow = (async () => { await null; await null; return 'slow'; })(); const fast = Promise.resolve('fast'); return await Promise.race([slow, fast]);
JS;

    expect(semanticsRun($source))->toBe('"fast"');
});

it('interleaves async callbacks in Promise.all', function () {
    $source = <<<'JS'
const order = []; await Promise.all(['a', 'b'].map(async (id) => { order.push(id + 1); await null; order.push(id + 2); })); return order;
JS;

    expect(semanticsRun($source))->toBe('["a1","b1","a2","b2"]');
});

it('starts all tool calls of Promise.all before the results arrive', function () {
    $source = <<<'JS'
const order = []; await Promise.all([1, 2].map(async (id) => { order.push('start' + id); const r = await tools.echo({ id }); order.push('got' + r.id); })); return order;
JS;

    expect(semanticsRun($source))->toBe('["start1","start2","got1","got2"]');
});

it('shares work between the workers of a pool', function () {
    $source = <<<'JS'
const queue = [1, 2, 3, 4]; const done = []; async function worker(name) { while (queue.length) { const id = queue.shift(); const r = await tools.echo({ id }); done.push(name + r.id); } } await Promise.all([worker('A'), worker('B')]); return done;
JS;

    expect(semanticsRun($source))->toBe('["A1","B2","A3","B4"]');
});
