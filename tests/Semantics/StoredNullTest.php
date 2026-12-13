<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * A stored null is a value, not a missing entry. A built-in that read a
 * slot with PHP's ?? operator turned null into undefined (corpus program
 * claude/tracker/sonnet/a/t05). Each expected value is the result of node 26.
 */

it('gives a null that a Map holds', function () {
    $source = <<<'JS'
const m = new Map(); m.set('k', null);
return [m.get('k') === null, m.has('k'), typeof m.get('k'), m.get('absent') === undefined, new Map([[1, null]]).get(1)];
JS;

    expect(semanticsRun($source))->toBe('[true,true,"object",true,null]');
});

it('keeps a null item of an array-like object in Array.from', function () {
    $source = <<<'JS'
const a = Array.from({ length: 3, 0: null, 2: 'x' });
return [a[0] === null, a[1] === undefined, a.length, Array.from({ length: 1, 0: null }, (v) => v === null)];
JS;

    expect(semanticsRun($source))->toBe('[true,true,3,[true]]');
});

it('reads a null that the program stored after a failed tool call', function () {
    $source = <<<'JS'
const issues = new Map();
for (const key of ['A-1', 'A-2']) {
  try { issues.set(key, await tools.get_issue({ key })); } catch { issues.set(key, null); }
}
return [...issues.keys()].map((k) => issues.get(k) === null ? `${k}: missing` : `${k}: ${issues.get(k).state}`);
JS;

    $tools = ['get_issue' => static fn (array $args): array => $args['key'] === 'A-1' ? ['state' => 'open'] : throw new CodeMode\Exceptions\ToolCallFailed('not found')];

    expect(semanticsRun($source, $tools))->toBe('["A-1: open","A-2: missing"]');
});
