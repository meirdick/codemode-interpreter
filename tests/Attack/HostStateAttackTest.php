<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

require_once __DIR__.'/Support/helpers.php';

// Findings E1 and E2 in ATTACKS.md of this package.

// E1 (medium): an array index of 2^32 - 1 or more is stored as a plain
// property, but JsArray::getOwn() reads it from the items list. PHP emits
// "Warning: Undefined array key ... in .../src/Values/JsArray.php", which
// writes a host path to the PHP error output (or, under Laravel's error
// handler, becomes an exception and an internal error), and the value is lost.
it('E1: a large array index raises no PHP diagnostic and keeps its value', function (string $source, string $expected) {
    $probe = Probe::run($source);
    $why = Probe::describe($probe);

    expect($probe['stderr'])->toBe('', $why)
        ->and($probe['runs'][0]['ok'])->toBeTrue($why)
        ->and($probe['runs'][0]['json'])->toBe($expected, $why);
})->with([
    'Object.keys' => ['const a = []; a[4294967295] = 1; return Object.keys(a);', '["4294967295"]'],
    'object spread' => ['const a = []; a[4294967296] = 1; return {...a};', '{"4294967296":1}'],
    'read back' => ['const a = []; a[4294967295] = 7; return [a[4294967295], 4294967295 in a];', '[7,true]'],
]);

// E2 (medium): Pcre keeps the saved ini values in one static slot. A tool
// that runs code mode itself (a meta-tool) overwrites the outer run's saved
// values, so after the outer run the host keeps pcre.recursion_limit =
// 10000 instead of its own 100000, for every later request in the worker.
it('E2: restores the host PCRE settings after a nested run', function () {
    $probe = Probe::run([
        'const r = await tools.run_code({source: "return 2;"}); return r;',
        'return 1;',
    ]);
    $why = Probe::describe($probe);

    expect($probe['done'])->toBeTrue($why)
        ->and($probe['runs'][0]['pcre'])->toBe(['1000000', '100000'], $why)
        ->and($probe['runs'][1]['pcre'])->toBe(['1000000', '100000'], $why);
});

// E3 (high, found by the verify tests): the C library locale of
// the host reached the run. With setlocale(LC_NUMERIC, 'de_DE.UTF-8') in the
// host, (1.5).toFixed(2) gave "1,50" and (2.5).toFixed(0) gave "2". The run
// now has LC_NUMERIC and LC_CTYPE "C"; a tool call and the host after the
// run see the host's own locale.
function attackCommaLocale(): ?string
{
    // A locale counts only when it really writes a comma: musl (Alpine) accepts any name and keeps the point.
    $comma = static function (string $name): bool {
        $ok = @setlocale(LC_NUMERIC, $name) !== false && sprintf('%.1f', 1.5) === '1,5';
        setlocale(LC_NUMERIC, 'C');

        return $ok;
    };
    foreach (['de_DE.UTF-8', 'de_DE.utf8', 'fr_FR.UTF-8', 'fr_FR.utf8'] as $name) {
        if ($comma($name)) {
            return $name;
        }
    }
    $dir = sys_get_temp_dir().'/codemode-verify-locale';
    if (! is_dir($dir.'/de_DE.UTF-8')) {
        @mkdir($dir, 0700, true);
        @exec('localedef -i de_DE -f UTF-8 '.escapeshellarg($dir.'/de_DE.UTF-8').' 2>/dev/null');
    }
    putenv('LOCPATH='.$dir);
    if ($comma('de_DE.UTF-8')) {
        return 'de_DE.UTF-8';
    }

    return null;
}

it('E3: runs with the C locale and gives the host its locale back for tool calls and after the run', function () {
    $locale = attackCommaLocale();
    if ($locale === null) {
        $this->markTestSkipped('No locale on this host writes a decimal comma (localedef failed, or the C library ignores LC_NUMERIC, as musl does).');
    }
    $before = [setlocale(LC_NUMERIC, '0'), setlocale(LC_CTYPE, '0')];
    setlocale(LC_NUMERIC, $locale);
    setlocale(LC_CTYPE, $locale);
    try {
        $seen = null;
        $runner = runnerAt('2026-12-01T00:00:00Z');
        $result = $runner->run(
            'const a = [(1.5).toFixed(2), (2.5).toFixed(0), (0.125).toFixed(2), (1e21).toFixed(2), (1234.5).toLocaleString(), (0.1).toPrecision(3)]; await tools.peek({}); return [...a, (1.5).toFixed(2), /\w+/i.exec("abcä")[0]];',
            new CodeMode\Testing\FakeBridge(['peek' => function () use (&$seen): array {
                $seen = [setlocale(LC_NUMERIC, '0'), sprintf('%.1f', 1.5)];

                return [];
            }]),
        );
        $after = [setlocale(LC_NUMERIC, '0'), setlocale(LC_CTYPE, '0')];
    } finally {
        setlocale(LC_NUMERIC, $before[0]);
        setlocale(LC_CTYPE, $before[1]);
    }

    // node 26: ["1.50","3","0.13","1e+21","1,234.5","0.100","1.50","abc"]
    expect($result->json)->toBe('["1.50","3","0.13","1e+21","1,234.5","0.100","1.50","abc"]')
        ->and($seen)->toBe([$locale, '1,5'])
        ->and($after)->toBe([$locale, $locale]);
});
