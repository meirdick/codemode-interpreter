<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Check 4 (host state). A host that calls setlocale(LC_NUMERIC, ...) with a
 * comma decimal changes toFixed: (1.5).toFixed(2) gives "1,50" and
 * (2.5).toFixed(0) gives "2" (node: "3"). HostGuard keeps PCRE and the error
 * handler, not LC_NUMERIC. Present in the snapshot before this change too.
 * The test makes a de_DE locale with localedef when the system has none.
 */

function verifyCommaLocale(): ?string
{
    foreach (['de_DE.UTF-8', 'de_DE.utf8', 'fr_FR.UTF-8', 'fr_FR.utf8'] as $name) {
        if (@setlocale(LC_NUMERIC, $name) !== false) {
            setlocale(LC_NUMERIC, 'C');

            return $name;
        }
    }
    $dir = sys_get_temp_dir().'/codemode-verify-locale';
    if (! is_dir($dir.'/de_DE.UTF-8')) {
        @mkdir($dir, 0700, true);
        @exec('localedef -i de_DE -f UTF-8 '.escapeshellarg($dir.'/de_DE.UTF-8').' 2>/dev/null');
    }
    putenv('LOCPATH='.$dir);
    if (@setlocale(LC_NUMERIC, 'de_DE.UTF-8') !== false) {
        setlocale(LC_NUMERIC, 'C');

        return 'de_DE.UTF-8';
    }

    return null;
}

it('gives node\'s number text when the host uses a comma decimal locale', function (): void {
    $locale = verifyCommaLocale();
    if ($locale === null) {
        $this->markTestSkipped('No comma decimal locale on this host and localedef failed.');
    }
    $before = setlocale(LC_NUMERIC, '0');
    setlocale(LC_NUMERIC, $locale);
    try {
        expectNodeOrUnsupported(
            'return [(1.5).toFixed(2), (2.5).toFixed(0), (0.125).toFixed(2), (1234.5).toLocaleString()];',
            json_encode(['1.50', '3', '0.13', '1,234.5']),
        );
    } finally {
        setlocale(LC_NUMERIC, $before);
    }
});
