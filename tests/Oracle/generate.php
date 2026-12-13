<?php

declare(strict_types=1);

/*
 * Writes expected.json: the result of each program in cases.php, run in
 * node with TZ=UTC. Run: php tests/Oracle/generate.php
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';
// node children make no core: a core can hold tool results (packages/codemode/README.md).
CodeMode\NoCoreDump::apply();

$cases = require __DIR__.'/cases.php';
$expected = [];
foreach ($cases as $name => $source) {
    $script = "(async () => {\n{$source}\n})().then(v => process.stdout.write(JSON.stringify(v === undefined ? null : v)), e => { process.stdout.write('ERROR ' + e); process.exitCode = 1; });";
    $file = tempnam(sys_get_temp_dir(), 'oracle');
    file_put_contents($file, $script);
    $output = shell_exec('TZ=UTC node '.escapeshellarg($file).' 2>&1');
    unlink($file);
    if (! is_string($output) || str_starts_with($output, 'ERROR')) {
        fwrite(STDERR, "{$name}: {$output}\n");

        continue;
    }
    $expected[$name] = $output;
}
file_put_contents(__DIR__.'/expected.json', json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
echo count($expected).' of '.count($cases)." cases written\n";
