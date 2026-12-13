<?php

declare(strict_types=1);

use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

/*
 * Helpers for the semantics tests. Each test holds a program and the result
 * that node 26 gives for it (strict mode, TZ=UTC). A differential test
 * against node found these cases.
 */

if (! function_exists('semanticsRun')) {
    /**
     * Run a program and give its result JSON, or "<type>: <message>" when it fails.
     *
     * @param  array<string, Closure(array<string, mixed>): mixed>  $tools
     */
    function semanticsRun(string $source, array $tools = []): string
    {
        $tools += [
            'echo' => static fn (array $args): array => $args,
            'floaty' => static fn (array $args): array => ['count' => 3.0, 'ratio' => 0.5, 'total' => 10.0],
        ];
        $result = runnerAt('2024-03-15T12:00:00Z')->run($source, new FakeBridge($tools));

        return $result->ok ? (string) $result->json : $result->error?->type->value.': '.$result->error?->message;
    }

    /** Run a program and give the type of its error, or "ok". */
    function semanticsErrorType(string $source): string
    {
        $result = runnerAt('2024-03-15T12:00:00Z')->run($source, new FakeBridge);

        return $result->ok ? 'ok' : $result->error?->type->value ?? 'unknown';
    }
}
