<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * An empty object crosses the tool bridge as an empty PHP array, so the host cannot tell {} from [], and an echoed {} comes back as an array. Map and Set arguments arrive as [] where JSON gives {}.
 * Each expected value is the result of node 26.
 */

it('keeps an empty object through a tool round trip', function () {
    $source = <<<'JS'
const r = await tools.echo({ filters: {}, nested: { inner: {} } }); return [Array.isArray(r.filters), Array.isArray(r.nested.inner), JSON.stringify(r)];
JS;

    expect(semanticsRun($source))->toBe('[false,false,"{\\"filters\\":{},\\"nested\\":{\\"inner\\":{}}}"]');
});

it('sends Map and Set as JSON objects', function () {
    $source = <<<'JS'
return await tools.echo({ m: new Map([[1, 2]]), s: new Set([1]) });
JS;

    expect(semanticsRun($source))->toBe('{"m":{},"s":{}}');
});
