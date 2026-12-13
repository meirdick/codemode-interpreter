<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Check 2 and the number and ICU paths. Each case returns ok with another
 * answer than node 26 today. Expected values: node 26.13.1, TZ=UTC.
 */

it('reads an array-like locales argument as node does (Intl.DateTimeFormat)', function (): void {
    // node: CanonicalizeLocaleList reads length and 0, so the locale is en-GB. The runner uses en-US.
    expectNodeOrUnsupported(
        "const f = new Intl.DateTimeFormat({ length: 1, 0: 'en-GB' }, { timeZone: 'UTC', hour: 'numeric', day: 'numeric' }); return [f.resolvedOptions().locale, f.format(Date.UTC(1974, 7, 22, 6))];",
        json_encode(['en-GB', '22, 06']),
    );
});

it('reads an array-like locales argument as node does (Number toLocaleString)', function (): void {
    expectNodeOrUnsupported("return (12345.5).toLocaleString({ length: 1, 0: 'de-DE' });", json_encode('12.345,5'));
});

it('checks every tag of a locale list in Number toLocaleString', function (): void {
    // node throws RangeError: Invalid language tag: en_US. The runner returns "12,345.5".
    expectNodeOrUnsupported(
        "try { return (12345.5).toLocaleString(['en-US', 'en_US']); } catch (e) { return e.name + ': ' + e.message; }",
        json_encode('RangeError: Invalid language tag: en_US'),
    );
});

it('gives node\'s text for Date toLocaleString in other locales when intl is loaded', function (string $source, string $node): void {
    // The ICU path (PHP ICU) is not node's ICU 78: 23170 of 230400 strings differ (20 locales x 12 option sets x 8 zones).
    expectNodeOrUnsupported($source, $node);
})->with([
    'de-DE timeZoneName' => ["return new Date(146384547000).toLocaleString('de-DE', { timeZone: 'UTC', timeZoneName: 'short' });", json_encode('22.8.1974, 6:22:27 UTC')],
    'fr-CA 2-digit hour' => ["return new Date(146384547000).toLocaleString('fr-CA', { timeZone: 'UTC', hour: '2-digit', minute: '2-digit' });", json_encode('06 h 22')],
    'es-ES time string with month' => ["return new Date(146384547000).toLocaleTimeString('es-ES', { timeZone: 'UTC', month: 'long', year: 'numeric' });", json_encode('agosto de 1974 a las 6:22:27')],
    'de-DE dateStyle with timeStyle in toLocaleDateString' => ["try { return new Date(146384547000).toLocaleDateString('de-DE', { dateStyle: 'full', timeStyle: 'short' }); } catch (e) { return e.name + ': ' + e.message; }", json_encode('TypeError: Invalid option : timeStyle')],
]);

it('gives node\'s text for Number toLocaleString in other locales when intl is loaded', function (string $source, string $node): void {
    expectNodeOrUnsupported($source, $node);
})->with([
    'es-ES grouping' => ["return (1234.5).toLocaleString('es-ES');", json_encode('1234,5')],
    'es-ES currency' => ["return (1234.5).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });", json_encode("1234,50\u{00A0}€")],
    'en-GB compact' => ["return (1234).toLocaleString('en-GB', { notation: 'compact' });", json_encode('1.2k')],
]);

it('parses legacy date text with a signed 6-digit year as V8 does', function (string $text, int $node): void {
    // From a fuzz of 30000 token strings: 33 differ from node.
    expectNodeOrUnsupported('return Date.parse('.json_encode($text).');', json_encode($node));
})->with([
    ['-0000011970', 315569520000000],
    ['-0000019999 December', 568969142400000],
    ['Z+1dec12:000.0001009999', 1007208001000],
]);
