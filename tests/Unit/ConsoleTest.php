<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Limits;

it('writes one log line per call: strings as they are, other values as JSON', function () {
    $result = runJs(<<<'JS'
        console.log('text', 1.5, true, null, [1, { a: undefined }], { b: 'x' });
        console.info(undefined, NaN, -0);
        console.warn(new TypeError('bad'));
        console.error(function named() {}, () => 1);
        console.debug();
        const cyclic = {}; cyclic.self = cyclic;
        console.log(cyclic, new Map([[1, 2]]));
        JS);

    expect($result->logs)->toBe([
        'text 1.5 true null [1,{}] {"b":"x"}',
        'undefined NaN 0',
        'TypeError: bad',
        '[Function] [Function]',
        '',
        '[object Object] {}',
    ]);
});

it('keeps the logs of a failed run', function () {
    $result = runJs("console.log('before'); null.x;");

    expect($result->ok)->toBeFalse()
        ->and($result->logs)->toBe(['before']);
});

it('counts log lines against the output limit', function () {
    $result = runJs("for (let i = 0; i < 100; i++) console.log('x'.repeat(50)); return 1;", limits: new Limits(maxOutputBytes: 1000));

    expect($result->error->type)->toBe(ErrorType::Limit)
        ->and(count($result->logs))->toBeLessThan(21);
});
