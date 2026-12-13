<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/helpers.php';

/*
 * Intl.DateTimeFormat over its option space, against node 26: a seeded
 * sample of 6000 field combinations (3 locales and "en", every width, hour
 * cycle, fractionalSecondDigits and timeZoneName) and every
 * dateStyle/timeStyle/hourCycle combination, at 4 instants in 3 zones, with
 * resolvedOptions. Fixture: tools/intl/gen-options-fixture.mjs.
 */

$fixture = json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../Fixtures/intl/options.json.gz')), true);
$chunks = [];
foreach (array_chunk($fixture['cases'], 80) as $index => $chunk) {
    $chunks['cases '.($index * 80).' to '.($index * 80 + count($chunk) - 1)] = [$chunk];
}

it('formats and resolves options like node', function (array $chunk) use ($fixture) {
    $input = json_encode(array_map(static fn (array $case): array => [$case[0], (object) $case[1], $case[2]], $chunk));
    $instants = json_encode($fixture['instants']);
    $source = "return {$input}.map(([locale, options, timeZone]) => { const f = new Intl.DateTimeFormat(locale, { ...options, timeZone }); return [...{$instants}.map((t) => f.format(new Date(t))), JSON.stringify(f.resolvedOptions())]; });";
    $result = runnerAt('2026-12-01T00:00:00Z')->run($source, new FakeBridge);
    expect($result->error?->message)->toBeNull();
    $failures = [];
    foreach ($chunk as $i => [$locale, $options, $zone, $formats, $resolved]) {
        $expected = [...$formats, $resolved];
        if ($result->value[$i] !== $expected) {
            $failures[] = $locale.' '.json_encode($options).' '.$zone.': node '.json_encode($expected).', interpreter '.json_encode($result->value[$i]);
        }
    }

    expect(array_slice($failures, 0, 5))->toBe([]);
})->with($chunks);

it('throws the catchable errors that node throws for invalid options', function () {
    // node 26: each line gives the same error name.
    $source = <<<'JS'
const D = Intl.DateTimeFormat;
const t = (f) => { try { f(); return 'ok'; } catch (e) { return e.name; } };
return [
  t(() => new D('en-US', { hour: 'long' })),
  t(() => new D('en-US', { dateStyle: 'short', hour: 'numeric' })),
  t(() => new D('en-US', { timeStyle: 'short', timeZoneName: 'short' })),
  t(() => new D('en-US', { timeZone: 'Mars/Base' })),
  t(() => new D('en-US', null)),
  t(() => new D('en-US', { fractionalSecondDigits: 4 })),
  t(() => new D('en-US').format(NaN)),
  t(() => new D('en-US').format('2024-01-01')),
  t(() => new Date(0).toLocaleDateString('en-US', { timeStyle: 'short' })),
  t(() => new Date(0).toLocaleTimeString('en-US', { dateStyle: 'short' })),
  t(() => new D('en-US', { hourCycle: 'h25' })),
  t(() => D.prototype.formatToParts.call({}, 0)),
];
JS;

    expect(semanticsRun($source))->toBe('["RangeError","TypeError","TypeError","RangeError","TypeError","RangeError","RangeError","RangeError","TypeError","TypeError","RangeError","TypeError"]');
});

it('resolves time zone ids, links and offsets like node', function () {
    $source = <<<'JS'
const z = (timeZone) => new Intl.DateTimeFormat('en-US', { timeZone }).resolvedOptions().timeZone;
return [z('america/new_york'), z('Asia/Kolkata'), z('asia/calcutta'), z('US/Eastern'), z('etc/utc'), z('GMT'), z('+0530'), z('+05'), z('-00:00'), z(undefined),
  new Intl.DateTimeFormat('en-US', { timeZone: '+05:30', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }).format(new Date(0)),
  new Intl.DateTimeFormat('EN-gb').resolvedOptions().locale, new Intl.DateTimeFormat('en').resolvedOptions().locale, new Intl.DateTimeFormat([]).resolvedOptions().locale,
  new Intl.DateTimeFormat(['en-GB', 'en-US']).resolvedOptions().locale];
JS;

    expect(semanticsRun($source))->toBe('["America/New_York","Asia/Calcutta","Asia/Calcutta","America/New_York","UTC","UTC","+05:30","+05:00","+00:00","UTC","5:30 AM GMT+5:30","en-GB","en","en-US","en-GB"]');
});

it('gives format as a bound function, uses the clock without an argument, and tags its objects', function () {
    $source = <<<'JS'
const f = new Intl.DateTimeFormat('en-US', { month: 'short', day: 'numeric', timeZone: 'Asia/Tokyo' });
return [['2026-03-01T20:00:00Z', '2026-12-31T16:00:00Z'].map((s) => new Date(s)).map(f.format), f.format(), Intl.DateTimeFormat().format(0),
  Object.prototype.toString.call(Intl), Object.prototype.toString.call(f), typeof Intl, 'DateTimeFormat' in Intl, Object.keys(Intl),
  Intl.DateTimeFormat.supportedLocalesOf(['en-US', 'EN-ca']), f instanceof Intl.DateTimeFormat];
JS;

    expect(semanticsRun($source))->toBe('[["Mar 2","Jan 1"],"Mar 15","1/1/1970","[object Intl]","[object Intl.DateTimeFormat]","object",true,[],["en-US","en-CA"],true]');
});

it('answers an existence check of an Intl member as node does, and faults on a read of a missing one', function () {
    // SPEC.md rule 13.4 (version 1): node has 12 own names on Intl. A missing one is an accessor that ends
    // the run when it is read; an existence check gives the node value. node: [true,true,true,12].
    expect(semanticsRun("return ['NumberFormat' in Intl, Object.hasOwn(Intl, 'Collator'), Intl.hasOwnProperty('PluralRules'), Object.getOwnPropertyNames(Intl).length];"))
        ->toBe('[true,true,true,12]')
        ->and(semanticsErrorType("try { return typeof Intl.getCanonicalLocales; } catch { return 'caught'; }"))->toBe('unsupported');
});

it('ends the run with an unsupported fault, not a wrong string, for what it does not format', function (string $source, string $named) {
    $result = runnerAt('2026-12-01T00:00:00Z')->run("try {\n  return {$source};\n} catch (e) {\n  return 'fallback';\n}", new FakeBridge);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toContain($named);
})->with([
    // SPEC.md rule 13.9: any other locale, a tag that is not valid included, is unsupported.
    'another locale' => ["new Intl.DateTimeFormat('fr-FR').format(0)", 'The locale "fr-FR" is not available in this runtime. Use en-US, en-GB, en-CA or en.'],
    'another locale in a list' => ["new Intl.DateTimeFormat(['de-DE', 'en-US'], { timeZone: 'Europe/Berlin' }).formatToParts(0)", 'The locale "de-DE" is not available'],
    'another locale in supportedLocalesOf' => ["Intl.DateTimeFormat.supportedLocalesOf(['en-US', 'fr'])", 'The locale "fr" is not available'],
    'a tag that is not valid' => ["new Intl.DateTimeFormat('en_US')", 'The locale "en_US" is not available'],
    'a zone in place of a locale' => ["new Date(0).toLocaleString('America/New_York')", 'The locale "America/New_York" is not available'],
    'era' => ["new Intl.DateTimeFormat('en-US', { era: 'short' }).format(0)", 'option era'],
    'dayPeriod' => ["new Intl.DateTimeFormat('en-US', { hour: 'numeric', dayPeriod: 'short' }).format(0)", 'option dayPeriod'],
    'generic zone name' => ["new Intl.DateTimeFormat('en-US', { timeZoneName: 'shortGeneric' }).format(0)", 'shortGeneric'],
    'other calendar' => ["new Intl.DateTimeFormat('en-US', { calendar: 'buddhist' }).format(0)", 'calendar'],
    'year and day without month' => ["new Intl.DateTimeFormat('en-US', { year: 'numeric', day: 'numeric' }).format(0)", 'year and day without month'],
    'hour and second without minute' => ["new Intl.DateTimeFormat('en-US', { hour: 'numeric', second: 'numeric' }).format(0)", 'hour and second without minute'],
    'fraction without second' => ["new Intl.DateTimeFormat('en-US', { minute: 'numeric', fractionalSecondDigits: 2 }).format(0)", 'fractionalSecondDigits without second'],
    'before 1970 in a zone with rules' => ["new Intl.DateTimeFormat('en-US', { timeZone: 'America/New_York' }).format(new Date('1969-07-20T20:17:00Z'))", 'before 1970'],
    'after 2099 in a zone with rules' => ["new Date('2100-01-01T12:00:00Z').toLocaleString('en-US', { timeZone: 'Europe/Paris' })", 'after 2099'],
    'year 0' => ["new Intl.DateTimeFormat('en-US').format(new Date('0000-06-01T00:00:00Z'))", 'years 1 to 9999'],
    'Intl.NumberFormat' => ["new Intl.NumberFormat('en-US').format(1)", 'Intl.NumberFormat'],
    'typeof Intl.Collator' => ['typeof Intl.Collator', 'Intl.Collator'],
    'formatRange' => ["new Intl.DateTimeFormat('en-US').formatRange(0, 1)", 'formatRange'],
    'more than 16 locales' => ["new Intl.DateTimeFormat(Array(17).fill('en-US')).format(0)", 'more than 16 locales'],
    'seconds offset name' => ["new Date('1971-06-01T12:00:00Z').toLocaleString('en-US', { timeZone: 'Africa/Monrovia', timeZoneName: 'short' })", 'offset with seconds'],
]);

it('formats a date before 1970 in UTC, an Etc zone and an offset zone', function () {
    $source = <<<'JS'
const d = new Date('1969-07-20T20:17:00Z');
return [d.toLocaleString('en-US'), d.toLocaleString('en-US', { timeZone: 'Etc/GMT+5' }), d.toLocaleString('en-GB', { timeZone: '-03:30', timeZoneName: 'short' })];
JS;

    expect(semanticsRun($source))->toBe('["7/20/1969, 8:17:00 PM","7/20/1969, 3:17:00 PM","20/07/1969, 16:47:00 GMT-3:30"]');
});
