<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Check 2. A scan of all 597 zone ids x en-US/en-GB/en-CA x short/long, one
 * instant each 35 days from 1970 to 2099 (4.8 million strings), against node
 * 26: 59679 strings differ in 22 zone ids. The zone name data is sampled at
 * offset transitions only (tools/intl/zone-samples.php), so a metazone change
 * with no offset change is lost. Many of these are wrong for today's date.
 * Expected strings: node 26.13.1, TZ=UTC.
 */

dataset('zone names', [
    ['Asia/Dhaka', 170834400000, 'long', '6/1/1975, Bangladesh Standard Time'],
    ['Asia/Aqtau', 1796126400000, 'long', '12/1/2026, Kazakhstan Time'],
    ['Asia/Oral', 1796126400000, 'long', '12/1/2026, Kazakhstan Time'],
    ['Asia/Atyrau', 1796126400000, 'long', '12/1/2026, Kazakhstan Time'],
    ['Asia/Qyzylorda', 1796126400000, 'long', '12/1/2026, Kazakhstan Time'],
    ['Asia/Macau', 1796126400000, 'long', '12/1/2026, China Standard Time'],
    ['Asia/Novokuznetsk', 1796126400000, 'long', '12/1/2026, Krasnoyarsk Standard Time'],
    ['Asia/Sakhalin', 1796126400000, 'long', '12/1/2026, Magadan Standard Time'],
    ['Asia/Srednekolymsk', 1796126400000, 'long', '12/1/2026, Magadan Standard Time'],
    ['Europe/Minsk', 1796126400000, 'long', '12/1/2026, Moscow Standard Time'],
    ['Africa/Windhoek', 1796126400000, 'long', '12/1/2026, Central Africa Time'],
    ['Pacific/Midway', 1796126400000, 'long', '12/1/2026, American Samoa Standard Time'],
    ['Asia/Kuching', 1577880000000, 'long', '1/1/2020, Malaysia Time'],
    ['Pacific/Pago_Pago', 631195200000, 'long', '1/1/1990, American Samoa Standard Time'],
    ['America/Paramaribo', 202478400000, 'long', '6/1/1976, Suriname Time'],
    ['Etc/GMT0', 1796126400000, 'short', '12/1/2026, GMT'],
    ['Greenwich', 1796126400000, 'long', '12/1/2026, Greenwich Mean Time'],
    ['Etc/Greenwich', 1796126400000, 'short', '12/1/2026, GMT'],
]);

it('gives node\'s time zone name', function (string $zone, int $at, string $style, string $node): void {
    expectNodeOrUnsupported(
        "return new Intl.DateTimeFormat('en-US', { timeZone: '{$zone}', timeZoneName: '{$style}' }).format({$at});",
        json_encode($node),
    );
})->with('zone names');

it('gives node\'s time zone name through toLocaleString too', function (): void {
    expectNodeOrUnsupported(
        "return new Date(1796126400000).toLocaleString('en-US', { timeZone: 'Asia/Aqtau', timeZoneName: 'long' });",
        json_encode('12/1/2026, 5:00:00 PM Kazakhstan Time'),
    );
});

it('gives node\'s local time in Havana in December 2026 (PHP tz data differs from node from 2026-11-01, not from 2027)', function (): void {
    // node 26 (tz 2026e): UTC-5. PHP tz 2026.6: UTC-4. The README says the difference starts in 2027.
    expectNodeOrUnsupported(
        "return [new Date(Date.UTC(2026, 11, 11, 12)).toLocaleString('en-US', { timeZone: 'America/Havana' }), new Intl.DateTimeFormat('en-US', { timeZone: 'America/Havana', timeZoneName: 'shortOffset', hour: 'numeric' }).format(Date.UTC(2026, 11, 11, 12))];",
        json_encode(['12/11/2026, 7:00:00 AM', '7 AM GMT-5']),
    );
});
