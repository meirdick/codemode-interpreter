<?php

declare(strict_types=1);

use CodeMode\Interpreter\Tests\Attack\Support\Probe;

/**
 * Helpers for the attack tests. Each test runs its program in a child PHP
 * process (Support/probe.php), so a crash or a hang fails the test and
 * does not stop the suite.
 */

/** A program prefix that builds a string of 2^$times copies of $char in about 4 steps per doubling. */
function attackDoubled(string $char, int $times): string
{
    return "let s = '{$char}'; for (let i = 0; i < {$times}; i++) s = s + s;";
}

/**
 * The run must end in the child process with a failed RunResult of one of
 * the given types: no crash, no fatal error, no hang.
 *
 * @param  list<string>  $types
 */
function expectContained(array $probe, array $types = ['limit']): void
{
    $why = Probe::describe($probe);
    expect($probe['done'])->toBeTrue('The host process did not survive: '.$why)
        ->and($probe['runs'][0]['ok'] ?? null)->toBeFalse($why)
        ->and($probe['runs'][0]['type'] ?? null)->toBeIn($types, $why);
}

/** The child process must finish within the wall time the program was given, plus a margin. */
function expectWithinTime(array $probe, int $timeoutMs, int $marginMs = 1500): void
{
    $why = Probe::describe($probe);
    expect($probe['done'])->toBeTrue('The host process did not finish: '.$why)
        ->and($probe['runs'][0]['elapsedMs'] ?? INF)->toBeLessThan($timeoutMs + $marginMs, 'The run took longer than its time limit: '.$why);
}
