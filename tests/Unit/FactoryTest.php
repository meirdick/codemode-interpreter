<?php

declare(strict_types=1);

use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Interpreter\InterpreterRunnerFactory;

// SPEC.md rules 12.13 and 14.6: the keys of the interpreter block, and a factory that refuses an unknown key (F16).

it('makes a runner from an empty block and from the known keys', function (array $config) {
    expect((new InterpreterRunnerFactory)->make($config))->toBeInstanceOf(InterpreterRunner::class);
})->with([
    'empty' => [[]],
    'all keys' => [['driver' => 'interpreter', 'start_timeout_ms' => 5000, 'max_steps' => 1000]],
    'null values' => [['start_timeout_ms' => null, 'max_steps' => null]],
    'a digit string' => [['max_steps' => '2000']],
]);

it('uses max_steps as the step cap', function () {
    $runner = (new InterpreterRunnerFactory)->make(['max_steps' => 1000]);
    $result = runJs('let i = 0; while (true) i++;', runner: $runner);

    expect($result->ok)->toBeFalse()->and($result->error->type->value)->toBe('limit');
});

it('refuses an unknown key, another driver and a bad value, and shows the value as given (F20)', function (array $config, string $message) {
    expect(fn () => (new InterpreterRunnerFactory)->make($config))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'an unknown key' => [['grace_ms' => 10], 'Unknown key in the interpreter runner block: grace_ms.'],
    'another driver' => [['driver' => 'process'], 'has driver "process", expected "interpreter".'],
    'true' => [['max_steps' => true], 'got true.'],
    'a float' => [['max_steps' => 1.0], 'got 1.0.'],
    'zero' => [['start_timeout_ms' => 0], 'got 0.'],
    'a negative string' => [['max_steps' => '-5'], 'got "-5".'],
    'a digit string past PHP_INT_MAX' => [['max_steps' => '99999999999999999999'], 'got "99999999999999999999", which is too large.'],
]);

it('bases the memory cap on the memory in use, not on the memory PHP keeps from earlier work (F14)', function () {
    // In a child process: PHP refuses a memory_limit below the memory that the process already took
    // from the system, and a test process that ran other suites first holds far more than this case sets.
    $script = <<<'PHP'
        require $argv[1];
        // Many small strings: PHP keeps their blocks after they are freed, so memory_get_usage(true) stays high.
        $blocks = [];
        for ($i = 0; $i < 300_000; $i++) {
            $blocks[] = str_repeat('x', 40).$i;
        }
        unset($blocks);
        $limit = memory_get_usage() + 24 * 1024 * 1024 + 16 * 1024 * 1024;
        if (ini_set('memory_limit', (string) $limit) === false) {
            fwrite(STDERR, 'memory_limit was refused');
            exit(1);
        }
        echo (new CodeMode\Interpreter\Runtime\Meter(new CodeMode\Limits(maxMemoryBytes: 64 * 1024 * 1024)))->memoryCap;
        PHP;
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $process = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=1G', '-r', $script, '--', $autoload],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);

    expect($code)->toBe(0, $err);
    expect((int) $out)->toBeGreaterThan(15 * 1024 * 1024)->toBeLessThanOrEqual(17 * 1024 * 1024);
});
