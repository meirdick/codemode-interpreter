<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\Host\SeededRandom;
use CodeMode\Interpreter\InterpreterRunner;

it('reads the time only from the clock the host gives', function () {
    $runner = runnerAt('2025-06-01T08:30:00Z');

    expect(runJs('return [Date.now(), new Date().toISOString(), Date().slice(0, 15)];', runner: $runner)->value)
        ->toBe([1748766600000, '2025-06-01T08:30:00.000Z', 'Sun Jun 01 2025']);
});

it('reads Math.random only from the random source the host gives', function () {
    $source = 'return Array.from({ length: 3 }, () => Math.random());';
    $first = runJs($source, runner: runnerAt('2026-12-01T00:00:00Z', 42))->value;
    $second = runJs($source, runner: runnerAt('2026-12-01T00:00:00Z', 42))->value;

    expect($first)->toBe($second)
        ->and($first[0])->toBeGreaterThanOrEqual(0)->toBeLessThan(1)
        ->and($first[0])->not->toBe($first[1]);
});

it('uses UTC as the local time zone', function () {
    expect(jsValue('const d = new Date(2024, 0, 1, 23); return [d.getHours(), d.getUTCHours(), d.getTimezoneOffset(), d.toISOString()];'))
        ->toBe([23, 23, 0, '2024-01-01T23:00:00.000Z']);
});
