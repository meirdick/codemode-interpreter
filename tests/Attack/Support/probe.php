<?php

// Child process for attack probes. Runs one or more programs on ONE
// InterpreterRunner and prints one JSON line per run, then PROBE_DONE.
// A crash, a fatal error or a hang shows as a missing PROBE_DONE line.
//
// Usage: php probe.php <spec.json>
// spec: {"programs": [string...], "limits": {name: int}|null, "marker": path}

declare(strict_types=1);

use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Limits;
use CodeMode\Testing\FakeBridge;

require __DIR__.'/../../../vendor/autoload.php';

// The soft core limit of this child (Probe starts it with 1 byte; HarnessControlTest checks it).
if (is_readable('/proc/self/limits') && preg_match('/^Max core file size\s+(\S+)/m', (string) file_get_contents('/proc/self/limits'), $core)) {
    echo "PROBE_CORE {$core[1]}\n";
}

$spec = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$GLOBALS['probe_marker'] = $spec['marker'] ?? sys_get_temp_dir().'/codemode-probe-marker';

/** A PHP function that a program must never be able to call. */
function codemode_probe_hook(...$args): string
{
    file_put_contents($GLOBALS['probe_marker'], 'hook called '.json_encode($args)."\n", FILE_APPEND);

    return 'HOOKED';
}

/** A host object with magic methods; each one leaves a mark when PHP calls it. */
final class CodeModeProbeGadget implements JsonSerializable
{
    public string $visible = 'gadget';

    public function __get($name)
    {
        file_put_contents($GLOBALS['probe_marker'], "__get {$name}\n", FILE_APPEND);

        return 'GOT';
    }

    public function __call($name, $args)
    {
        file_put_contents($GLOBALS['probe_marker'], "__call {$name}\n", FILE_APPEND);

        return 'CALLED';
    }

    public function __invoke(...$args)
    {
        file_put_contents($GLOBALS['probe_marker'], "__invoke\n", FILE_APPEND);

        return 'INVOKED';
    }

    public function __toString(): string
    {
        file_put_contents($GLOBALS['probe_marker'], "__toString\n", FILE_APPEND);

        return 'STRINGED';
    }

    public function jsonSerialize(): mixed
    {
        return ['visible' => $this->visible];
    }
}

/** A host object that is not stdClass: a chain of them is a deep value that is not JSON data. */
final class CodeModeProbeLink implements JsonSerializable
{
    public function __construct(private mixed $next) {}

    public function jsonSerialize(): mixed
    {
        return 'link';
    }
}

function probe_types(mixed $value): mixed
{
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = probe_types($v);
        }

        return $out;
    }

    return get_debug_type($value).(is_float($value) ? ':'.var_export($value, true) : '');
}

$tools = [
    'echo' => fn (array $a) => $a,
    'types' => fn (array $a) => probe_types($a),
    'callables' => fn (array $a) => [
        'fn' => 'codemode_probe_hook',
        'pair' => ['CodeModeProbeGadget', '__invoke'],
        'artisan' => ['Illuminate\\Support\\Facades\\Artisan', 'call'],
        'serialized' => serialize(new ArrayObject([1])),
        'system' => 'system',
    ],
    'gadget' => fn (array $a) => new CodeModeProbeGadget,
    'fail' => fn (array $a) => throw new ToolCallFailed((string) ($a['message'] ?? 'failed')),
    'big' => fn (array $a) => str_repeat('x', (int) ($a['n'] ?? 10)),
    'nested' => function (array $a) {
        $v = [];
        $assoc = (bool) ($a['assoc'] ?? false);
        $objects = (bool) ($a['objects'] ?? false);
        for ($i = 0; $i < (int) ($a['depth'] ?? 10); $i++) {
            $v = $objects ? new CodeModeProbeLink($v) : ($assoc ? ['a' => $v] : [$v]);
        }

        // A value that is not JSON data next to the deep one: Json::encode() throws.
        return match ($a['beside'] ?? null) {
            'NAN' => [$v, NAN],
            'object' => [$v, new DateTimeImmutable('@0')],
            default => $v,
        };
    },
    // A host tool that itself runs code mode (a meta-tool), on a new runner.
    'run_code' => fn (array $a) => (new InterpreterRunner)->run((string) ($a['source'] ?? 'return 1;'), new FakeBridge([]))->value,
    // Ends the host process at once: the control that the harness sees a process that dies.
    'die' => function (array $a): never {
        exit(70);
    },
    // The PCRE settings that the host sees inside a tool call.
    'pcre_ini' => fn (array $a) => [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')],
];

// max_steps is a setting of the runner, not a field of Limits (SPEC.md rule 8.1).
$limitValues = $spec['limits'] ?? [];
$maxSteps = $limitValues['maxSteps'] ?? null;
unset($limitValues['maxSteps']);
$limits = $limitValues === [] ? null : new Limits(...$limitValues);
$runner = $maxSteps === null ? new InterpreterRunner : new InterpreterRunner($maxSteps);
$cut = static fn (?string $s, int $n = 4000): ?string => $s === null ? null : (strlen($s) > $n ? substr($s, 0, $n).'...[cut]' : $s);

/** VmHWM of /proc/self/status in bytes, or null off Linux. */
function probe_hwm(): ?int
{
    $status = @file_get_contents('/proc/self/status');

    return is_string($status) && preg_match('/^VmHWM:\s+(\d+) kB/m', $status, $m) === 1 ? (int) $m[1] * 1024 : null;
}

foreach (array_map('base64_decode', $spec['programs']) as $index => $source) {
    $bridge = new FakeBridge($tools);
    $before = memory_get_usage();
    $started = hrtime(true);
    try {
        $result = $runner->run($source, $bridge, $limits);
    } catch (Throwable $e) {
        // A host fault leaves run() (rule 4.8). The host then frees the exception, as an app does.
        echo json_encode(['index' => $index, 'threw' => $e::class, 'message' => $cut($e->getMessage())], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)."\n";
        unset($e, $bridge);
        flush();

        continue;
    }
    $elapsed = (hrtime(true) - $started) / 1e6;
    $logBytes = array_sum(array_map('strlen', $result->logs));
    echo json_encode([
        'index' => $index,
        'ok' => $result->ok,
        'type' => $result->error?->type->value,
        'message' => $cut($result->error?->message),
        'messageBytes' => strlen((string) $result->error?->message),
        'json' => $cut($result->json),
        'jsonBytes' => strlen((string) $result->json),
        'logs' => array_map($cut, array_slice($result->logs, 0, 20)),
        'logCount' => count($result->logs),
        'logBytes' => $logBytes,
        'toolCalls' => $result->toolCalls,
        'calls' => array_map(fn ($c) => ['name' => $c['name'], 'types' => probe_types($c['arguments'])], array_slice($bridge->calls, 0, 20)),
        'elapsedMs' => round($elapsed, 1),
        'stats' => $result->stats,
        'retainedBytes' => memory_get_usage() - $before,
        'peakBytes' => memory_get_peak_usage(),
        // The peak of the resident memory of the process (Linux), also memory that PHP did not allocate (PCRE frames of PHP 8.2).
        'hwmBytes' => probe_hwm(),
        'pcre' => [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')],
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)."\n";
    flush();
}

echo 'PROBE_DONE marker='.(is_file($GLOBALS['probe_marker']) ? trim((string) file_get_contents($GLOBALS['probe_marker'])) : 'none')."\n";
