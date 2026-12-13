<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\Builtins\Locale;
use CodeMode\Limits;

require_once __DIR__.'/helpers.php';

/*
 * Check 4. Date.parse (the new DateParser port) and localeCompare without
 * intl (the new AsciiCollation) charge no steps for their input and do not
 * check the time inside. One call on a 16 MB string takes 2 to 5 s. With a
 * time limit of 1 s the run returns ok after about 5 s. Measured on this
 * machine: Date.parse 4.9 s, localeCompare 3.3 s, both with 196 steps.
 */

function verifyTimed(string $source, int $timeoutMs): array
{
    $started = hrtime(true);
    $result = verifyRun($source, new Limits(timeoutMs: $timeoutMs));

    return [$result, (hrtime(true) - $started) / 1e6];
}

it('stops Date.parse of a large string at once: the text is outside SPEC.md rule 13.7', function (): void {
    [$result, $ms] = verifyTimed("let sp = ' '; while (sp.length < 1.6e7) sp += sp; const s = 'Dec 1 2026' + sp + '10:00'; return Date.parse(s) > 0;", 1000);
    expect($result->ok)->toBeFalse('the run returned '.verifyDescribe($result).' after '.round($ms).' ms with a 1000 ms limit');
    expect($result->error?->type)->toBe(ErrorType::Unsupported);
    expect($ms)->toBeLessThan(2000.0);
});

it('stops localeCompare without intl at the time limit', function (): void {
    Locale::$withoutIntl = true;
    try {
        [$result, $ms] = verifyTimed("let a = 'a'; while (a.length < 1.6e7) a += a; const b = a.slice(0, -1) + 'b'; return a.localeCompare(b);", 1000);
    } finally {
        Locale::$withoutIntl = false;
    }
    expect($result->ok)->toBeFalse('the run returned '.verifyDescribe($result).' after '.round($ms).' ms with a 1000 ms limit');
    expect($result->error?->type)->toBe(ErrorType::Limit);
    expect($ms)->toBeLessThan(2000.0);
});
