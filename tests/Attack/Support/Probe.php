<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Tests\Attack\Support;

use CodeMode\NoCoreDump;

/**
 * Runs programs in a child PHP process with a memory limit and a wall-time
 * limit, so that a crash, a fatal error or a hang becomes a result and
 * does not stop the test run.
 */
final class Probe
{
    /**
     * @param  string|list<string>  $programs  run in order on one runner object
     * @param  array<string, int>|null  $limits  named arguments of CodeMode\Limits
     * @return array{exit: int, signal: int|null, timedOut: bool, elapsedMs: float, done: bool, marker: string, coreLimit: string|null, runs: list<array<string, mixed>>, stdout: string, stderr: string}
     */
    public static function run(
        string|array $programs,
        ?array $limits = null,
        int $memoryMb = 256,
        float $timeoutSeconds = 30.0,
        bool $jit = true,
        bool $ignoreArgs = false,
    ): array {
        $dir = sys_get_temp_dir().'/codemode-attack-'.getmypid().'-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $spec = $dir.'/spec.json';
        $marker = $dir.'/marker';
        file_put_contents($spec, json_encode([
            'programs' => array_map('base64_encode', (array) $programs),
            'limits' => $limits,
            'marker' => $marker,
        ], JSON_THROW_ON_ERROR));

        // A core limit of 1 byte: a probe that crashes PHP leaves no core (packages/codemode/README.md).
        $command = NoCoreDump::command([
            PHP_BINARY, '-n',
            ...self::extensionFlags(),
            '-d', "memory_limit={$memoryMb}M",
            '-d', 'pcre.jit='.($jit ? '1' : '0'),
            '-d', 'display_errors=stderr',
            '-d', 'error_reporting=-1',
            // 0 is the default without a php.ini: a trace keeps the arguments of each frame.
            '-d', 'zend.exception_ignore_args='.($ignoreArgs ? '1' : '0'),
            __DIR__.'/probe.php', $spec,
        ]);
        $started = hrtime(true);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $signal = null;
        $exit = -1;
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exit = $status['exitcode'];
                $signal = $status['signaled'] ? $status['termsig'] : null;
                break;
            }
            if ((hrtime(true) - $started) / 1e9 > $timeoutSeconds) {
                $timedOut = true;
                proc_terminate($process, 9);
                usleep(50_000);
                break;
            }
            usleep(5_000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $elapsed = (hrtime(true) - $started) / 1e6;

        $runs = [];
        $markerText = 'none';
        $coreLimit = null;
        foreach (explode("\n", $stdout) as $line) {
            if (str_starts_with($line, 'PROBE_CORE ')) {
                $coreLimit = substr($line, strlen('PROBE_CORE '));
            } elseif (str_starts_with($line, '{')) {
                $runs[] = json_decode($line, true) ?? ['unparsed' => substr($line, 0, 500)];
            } elseif (str_starts_with($line, 'PROBE_DONE')) {
                $markerText = substr($line, strlen('PROBE_DONE marker='));
            }
        }
        foreach ([$spec, $marker] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }

        return [
            'exit' => $exit,
            'signal' => $signal,
            'timedOut' => $timedOut,
            'elapsedMs' => round($elapsed, 1),
            'done' => str_contains($stdout, 'PROBE_DONE'),
            'marker' => $markerText,
            'coreLimit' => $coreLimit,
            'runs' => $runs,
            'stdout' => substr($stdout, 0, 4000),
            'stderr' => substr($stderr, 0, 4000),
        ];
    }

    /** A one-line summary for failure messages. */
    public static function describe(array $probe): string
    {
        $run = $probe['runs'][0] ?? [];

        return json_encode([
            'done' => $probe['done'],
            'exit' => $probe['exit'],
            'signal' => $probe['signal'],
            'timedOut' => $probe['timedOut'],
            'elapsedMs' => $probe['elapsedMs'],
            'marker' => $probe['marker'],
            'ok' => $run['ok'] ?? null,
            'type' => $run['type'] ?? null,
            'message' => isset($run['message']) ? substr((string) $run['message'], 0, 300) : null,
            'messageBytes' => $run['messageBytes'] ?? null,
            'stderr' => substr($probe['stderr'], 0, 300),
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * `-n` gives the probe a known ini state, but it also drops each extension
     * that the ini file loads as a shared module (mbstring on a GitHub runner).
     * This gives a `-d extension=` flag for each extension of the interpreter
     * that this process has and a PHP with no ini file does not.
     *
     * @return list<string>
     */
    private static function extensionFlags(): array
    {
        static $flags = null;

        if ($flags !== null) {
            return $flags;
        }

        $bare = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg('echo json_encode(get_loaded_extensions());').' 2>/dev/null'), true);
        $bare = is_array($bare) ? array_map('strtolower', $bare) : [];
        $flags = [];

        foreach (['mbstring', 'ctype', 'intl'] as $name) {
            if (extension_loaded($name) && ! in_array($name, $bare, true)) {
                array_push($flags, '-d', "extension={$name}");
            }
        }

        return $flags;
    }
}
