<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/helpers.php';

/*
 * SPEC.md rule 13.7: Date.parse and new Date(text) accept the forms of
 * Profile::DATE_PATTERNS and give the node 26 value; any other text ends the
 * run with unsupported. The fixture (tools/intl/gen-date-parse-fixture.mjs,
 * TZ=UTC) holds node 26's result for 4394 strings.
 */

it('parses each accepted string like node', function () {
    $fixture = json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../Fixtures/date-parse.json.gz')), true);
    $strings = [];
    $expected = [];
    foreach ($fixture['strings'] as $i => $text) {
        if (CodeMode\Profile::acceptsDateText($text)) {
            $strings[] = $text;
            $expected[] = $fixture['results'][$i];
        }
    }
    $result = runnerAt('2026-12-01T00:00:00Z')->run('return '.json_encode($strings).'.map((s) => { const v = Date.parse(s); return Number.isNaN(v) ? null : v; })', new FakeBridge);
    expect($result->error?->message)->toBeNull();

    $failures = [];
    foreach ($expected as $i => $value) {
        if ($result->value[$i] !== $value) {
            $failures[] = json_encode($strings[$i]).': node '.json_encode($value).', interpreter '.json_encode($result->value[$i]);
        }
    }
    expect(array_slice($failures, 0, 10))->toBe([])
        ->and(count($strings))->toBeGreaterThan(500);
});

it('ends the run with unsupported for each string outside the accepted forms', function () {
    $fixture = json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../Fixtures/date-parse.json.gz')), true);
    $refused = array_values(array_filter($fixture['strings'], fn (string $text) => ! CodeMode\Profile::acceptsDateText($text)));
    $failures = [];
    foreach (array_slice($refused, 0, 300) as $text) {
        $result = runnerAt('2026-12-01T00:00:00Z')->run('try { return Date.parse('.json_encode($text).'); } catch { return "caught"; }', new FakeBridge);
        if ($result->ok || $result->error->type !== CodeMode\ErrorType::Unsupported || ! str_starts_with($result->error->message, 'new Date("')) {
            $failures[] = json_encode($text).': '.($result->json ?? $result->error->message);
        }
    }
    expect($failures)->toBe([]);
});

it('reads the output of toString, and refuses the text that a corpus program cut and marked as UTC', function () {
    // claude/tracker/haiku/b/t08: the line is cut to 19 characters and "Z" is added. node reads it; rule 13.7 does not accept it.
    expect(semanticsRun('return new Date("Tue Mar 05 2024 12:00:00 GMT+0000 (Coordinated Universal Time)").toISOString()'))->toBe('"2024-03-05T12:00:00.000Z"')
        ->and(semanticsRun('return new Date("2026-11-29 13:05Z").getTime()'))->toBe('1795957500000')
        ->and(semanticsRun('return new Date("2026-11-29 13:05  @Z").getTime()'))
        ->toBe('unsupported: new Date("2026-11-29 13:05  @Z"): this date text is not supported. Use ISO 8601, for example 2026-11-29T13:05:00Z, or Date.UTC().');
});

it('keeps 1 to 9 fraction digits and both offset forms', function () {
    // node 26: [1796119200123,1796119200123,1796112000000,1796112000000,1796119200000]
    expect(semanticsRun('return ["2026-12-01T10:00:00.123456789Z", "2026-12-01 10:00:00.1239Z", "2026-12-01T10:00:00+02:00", "2026-12-01T10:00:00+0200", "Tue, 01 Dec 2026 10:00:00 GMT"].map((s) => Date.parse(s))'))
        ->toBe('[1796119200123,1796119200123,1796112000000,1796112000000,1796119200000]');
});
