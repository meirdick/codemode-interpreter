<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\Builtins\Locale;
use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

/*
 * The paths for a host without the intl extension, run on any host
 * (Locale::$withoutIntl). Each answer is node 26's, or an unsupported fault:
 * - localeCompare: 6000 printable ASCII pairs x 10 option sets
 *   (tools/intl/gen-collation-fixture.mjs).
 * - Number toLocaleString('en-US'): 700 numbers x 26 option sets
 *   (tools/intl/gen-number-fixture.mjs).
 * - Intl.DateTimeFormat and Date toLocale*String in en-US, en-GB and en-CA
 *   do not use intl at all (IntlDifferentialTest covers them).
 */

beforeEach(fn () => Locale::$withoutIntl = true);
afterEach(fn () => Locale::$withoutIntl = false);

function withoutIntlRun(string $source): mixed
{
    $result = runnerAt('2026-12-01T00:00:00Z')->run($source, new FakeBridge);
    expect($result->error?->message)->toBeNull();

    return $result->value;
}

$collation = json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../Fixtures/intl/collation.json.gz')), true);
$numbers = json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../Fixtures/intl/numbers.json.gz')), true);

it('orders printable ASCII text like node', function (int $index) use ($collation) {
    $options = json_encode((object) $collation['options'][$index]);
    $pairs = json_encode($collation['pairs']);
    $value = withoutIntlRun("return {$pairs}.map(([a, b]) => a.localeCompare(b, 'en', {$options}));");

    $failures = [];
    foreach ($collation['results'][$index] as $i => $expected) {
        if ($value[$i] !== $expected) {
            $failures[] = json_encode($collation['pairs'][$i]).": node {$expected}, interpreter {$value[$i]}";
        }
    }
    expect(array_slice($failures, 0, 5))->toBe([]);
})->with(array_keys($collation['options']));

it('formats numbers in en-US like node', function (int $index) use ($numbers) {
    $options = json_encode($numbers['options'][$index]);
    $list = '['.implode(',', array_map(static fn (mixed $n): string => is_string($n) ? $n : json_encode($n), $numbers['numbers'])).']';
    $value = withoutIntlRun("return {$list}.map((n) => n.toLocaleString('en-US', {$options}));");

    $failures = [];
    foreach ($numbers['results'][$index] as $i => $expected) {
        if ($value[$i] !== $expected) {
            $failures[] = json_encode($numbers['numbers'][$i]).': node '.json_encode($expected, JSON_UNESCAPED_UNICODE).', interpreter '.json_encode($value[$i], JSON_UNESCAPED_UNICODE);
        }
    }
    expect(array_slice($failures, 0, 5))->toBe([]);
})->with(array_keys($numbers['options']));

it('normalizes ASCII text without intl', function () {
    expect(withoutIntlRun("return ['abc'.normalize(), 'x y'.normalize('NFKD')];"))->toBe(['abc', 'x y']);
});

it('formats dates in the three English locales without intl', function () {
    $value = withoutIntlRun("const d = new Date(Date.UTC(2024, 2, 5, 17, 8, 9)); return [d.toLocaleString(), d.toLocaleDateString('en-GB'), d.toLocaleTimeString('en-CA', { timeZone: 'America/Toronto' }), new Intl.DateTimeFormat('en-US', { dateStyle: 'full', timeZone: 'Asia/Tokyo' }).format(d)];");

    expect($value)->toBe(['3/5/2024, 5:08:09 PM', '05/03/2024', '12:08:09 p.m.', 'Wednesday, March 6, 2024']);
});

it('ends the run with an unsupported fault where it cannot give node\'s answer', function (string $source, string $named) {
    $result = runnerAt('2026-12-01T00:00:00Z')->run("try {\n  return {$source};\n} catch {\n  return 'fallback';\n}", new FakeBridge);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toContain($named)
        ->and($result->error->message)->not->toContain('line');
})->with([
    'accented text' => ["'Émile'.localeCompare('Ángel')", 'outside printable ASCII'],
    'a tab' => ["'a\\tb'.localeCompare('ab')", 'outside printable ASCII'],
    'another collation locale' => ["'a'.localeCompare('b', 'sv')", 'The locale "sv" is not available'],
    'search usage' => ["'a'.localeCompare('b', 'en', { usage: 'search' })", 'usage'],
    'another number locale' => ["(1234.5).toLocaleString('de-DE')", 'The locale "de-DE" is not available'],
    'compact notation' => ["(1234567).toLocaleString('en-US', { notation: 'compact' })", 'compact'],
    'another date locale' => ["new Date(0).toLocaleDateString('fr-FR')", 'The locale "fr-FR" is not available'],
    'normalize of accented text' => ["'e\u0301'.normalize('NFC')", 'normalize'],
]);

it('faults on a number option that neither path follows, with or without intl', function (bool $withoutIntl, string $options, string $named) {
    Locale::$withoutIntl = $withoutIntl;
    $result = runnerAt('2026-12-01T00:00:00Z')->run("return (1234.5).toLocaleString('en-US', {$options});", new FakeBridge);

    expect($result->error?->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toContain($named);
})->with([true, false])->with([
    'signDisplay' => ["{ signDisplay: 'always' }", 'signDisplay'],
    'currencyDisplay' => ["{ style: 'currency', currency: 'USD', currencyDisplay: 'code' }", 'currencyDisplay'],
    'roundingMode' => ["{ roundingMode: 'floor' }", 'roundingMode'],
    'scientific' => ["{ notation: 'scientific' }", 'scientific'],
    'unit' => ["{ style: 'unit', unit: 'kilometer' }", 'unit'],
    'trailingZeroDisplay' => ["{ minimumFractionDigits: 2, trailingZeroDisplay: 'stripIfInteger' }", 'trailingZeroDisplay'],
    'useGrouping min2' => ["{ useGrouping: 'min2' }", 'min2'],
]);
