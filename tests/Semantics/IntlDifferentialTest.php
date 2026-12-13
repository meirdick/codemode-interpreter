<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

/*
 * Intl.DateTimeFormat and Date toLocale*String against node 26. The fixture
 * (tools/intl/gen-fixture.mjs) holds node's output for 40 option sets (each
 * set that a corpus program uses, plus styles, zone names, hour cycles and
 * defaults) in 30 time zones at 330 instants per zone: around each DST
 * change in 2024-2027, 1971 and 2099 (both hemispheres, 30-minute and
 * negative DST), year ends, leap days, the ends of the range and random
 * instants from 1970 to 2099. 396000 strings in all.
 */

$fixture = json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../Fixtures/intl/differential.json.gz')), true);

it('formats like node in every corpus option set, zone and instant', function (string $zone) use ($fixture) {
    $runner = runnerAt('2026-12-01T00:00:00Z');
    $data = $fixture['zones'][$zone];
    $instants = json_encode($data['instants']);
    $failures = [];
    foreach ($fixture['sets'] as $index => [$method, $locale, $options]) {
        if ($zone !== 'UTC' || $method === 'format' || $method === 'parts') {
            $options['timeZone'] = $zone;
        }
        $opts = json_encode((object) $options);
        $call = match ($method) {
            'format' => 'f.format(new Date(ms))',
            'parts' => "f.formatToParts(new Date(ms)).map((p) => p.type + '=' + p.value).join('\\u0001')",
            'string' => "new Date(ms).toLocaleString('{$locale}', o)",
            'date' => "new Date(ms).toLocaleDateString('{$locale}', o)",
            'time' => "new Date(ms).toLocaleTimeString('{$locale}', o)",
        };
        $source = "const o = {$opts}; const f = new Intl.DateTimeFormat('{$locale}', o); return {$instants}.map((ms) => {$call});";
        $result = $runner->run($source, new FakeBridge);
        if (! $result->ok) {
            $failures[] = "set {$index} ({$method} {$locale} {$opts}): {$result->error?->message}";

            continue;
        }
        foreach ($data['results'][$index] as $i => $expected) {
            if ($result->value[$i] !== $expected) {
                $failures[] = "set {$index} ({$method} {$locale} {$opts}) at ".gmdate('Y-m-d\TH:i:s\Z', intdiv($data['instants'][$i], 1000)).': node '.json_encode($expected).', interpreter '.json_encode($result->value[$i]);
            }
        }
    }

    expect(array_slice($failures, 0, 10))->toBe([]);
})->with(array_keys($fixture['zones']));

it('covers at least 300 instants, 15 zones and every corpus option set', function () use ($fixture) {
    expect(count($fixture['zones']))->toBeGreaterThanOrEqual(15)
        ->and(min(array_map(static fn (array $zone): int => count($zone['instants']), $fixture['zones'])))->toBeGreaterThanOrEqual(300)
        ->and(count($fixture['sets']))->toBeGreaterThanOrEqual(27);
});
