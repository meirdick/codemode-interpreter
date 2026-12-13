<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Date toLocale*String with options: month and day without year, 2-digit fields, weekday alone, hour and minute, dateStyle, timeStyle, hour12 and timeZone.
 * Each expected value is the result of node 26.
 */

it('formats month and day without the year', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5, 17, 8, 9)); return [d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }), d.toLocaleDateString('en-US', { month: 'long', year: 'numeric' }), d.toLocaleDateString('en-US', { month: 'long' })];
JS;

    expect(semanticsRun($source))->toBe('["Mar 5","March 2024","March"]');
});

it('formats the weekday alone', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5)); return [d.toLocaleDateString('en-US', { weekday: 'long' }), d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' })];
JS;

    expect(semanticsRun($source))->toBe('["Tuesday","Tue, Mar 5"]');
});

it('formats 2-digit fields', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5)); return [d.toLocaleDateString('en-US', { year: 'numeric', month: '2-digit', day: '2-digit' }), d.toLocaleDateString('en-US', { year: '2-digit', month: '2-digit', day: '2-digit' })];
JS;

    expect(semanticsRun($source))->toBe('["03/05/2024","03/05/24"]');
});

it('formats hour and minute without seconds', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5, 17, 8, 9)); return [d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }), d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' }), d.toLocaleTimeString('en-US', { hour12: false })];
JS;

    expect(semanticsRun($source))->toBe('["5:08 PM","05:08 PM","17:08:09"]');
});

it('applies dateStyle and timeStyle', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5, 17, 8, 9)); return [d.toLocaleString('en-US', { dateStyle: 'medium' }), d.toLocaleString('en-US', { dateStyle: 'full' }), d.toLocaleString('en-US', { dateStyle: 'short', timeStyle: 'short' })];
JS;

    expect(semanticsRun($source))->toBe('["Mar 5, 2024","Tuesday, March 5, 2024","3/5/24, 5:08 PM"]');
});

it('applies the timeZone option', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5, 17, 8, 9)); return d.toLocaleString('en-US', { timeZone: 'America/New_York' });
JS;

    expect(semanticsRun($source))->toBe('"3/5/2024, 12:08:09 PM"');
});

it('applies the locale argument', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5)); return [d.toLocaleDateString('en-GB'), d.toLocaleDateString('en-CA')];
JS;

    expect(semanticsRun($source))->toBe('["05/03/2024","2024-03-05"]');
});

it('faults on another locale on every host, with or without intl', function () {
    // node gives "5.3.2024". PHP's ICU is not node's ICU: the old ICU path gave another text for
    // 23170 of 230400 strings in a comparison with node, so no host formats de-DE.
    expect(semanticsErrorType("return new Date(Date.UTC(2024, 2, 5)).toLocaleDateString('de-DE');"))->toBe('unsupported');
});

it('formats month, day and time together', function () {
    $source = <<<'JS'
const d = new Date(Date.UTC(2024, 2, 5, 17, 8, 9)); return d.toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
JS;

    expect(semanticsRun($source))->toBe('"Mar 5, 5:08 PM"');
});
