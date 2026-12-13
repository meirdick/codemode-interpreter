<?php

declare(strict_types=1);

/*
 * Writes expected.json: what each program in this folder gives in node
 * with the same fake tools (TZ=UTC). Run: php tests/Feature/Programs/generate.php
 */

require dirname(__DIR__, 3).'/vendor/autoload.php';
// node children make no core: a core can hold tool results (packages/codemode/README.md).
CodeMode\NoCoreDump::apply();

$expected = [];
foreach (glob(__DIR__.'/*.js') ?: [] as $file) {
    $output = shell_exec('TZ=UTC node '.escapeshellarg(__DIR__.'/../Fixtures/run-in-node.js').' '.escapeshellarg($file));
    $result = json_decode((string) $output, true);
    if (! is_array($result) || isset($result['error'])) {
        fwrite(STDERR, basename($file).': '.($result['error'] ?? $output)."\n");

        continue;
    }
    $expected[basename($file, '.js')] = $result;
}
file_put_contents(__DIR__.'/expected.json', json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
echo count($expected)." programs written\n";
