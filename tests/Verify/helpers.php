<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\Host\SeededRandom;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Limits;
use CodeMode\RunResult;
use CodeMode\Testing\FakeBridge;

/*
 * Helpers for the verify tests: programs that check the runner against node.
 * Each expected value comes from node 26.13.1 (TZ=UTC), the same node as
 * the corpus reference. A test passes when the runner gives node's answer
 * or an unsupported fault: never another answer.
 */

if (! function_exists('verifyRun')) {
    function verifyRun(string $source, ?Limits $limits = null): RunResult
    {
        $runner = runnerAt('2026-12-01T00:00:00Z', 1);

        return $runner->run($source, new FakeBridge(['get' => static fn (array $args): array => ['v' => 1]]), $limits);
    }

    function verifyDescribe(RunResult $result): string
    {
        return $result->ok ? 'ok '.$result->json : $result->error?->type->value.': '.$result->error?->message;
    }

    /** The run gives node's JSON, or an unsupported fault. Anything else is a wrong answer or a wrong error. */
    function expectNodeOrUnsupported(string $source, string $nodeJson): void
    {
        $result = verifyRun($source);
        $good = ($result->ok && json_decode((string) $result->json, true) === json_decode($nodeJson, true))
            || (! $result->ok && $result->error?->type === ErrorType::Unsupported);
        expect($good)->toBeTrue("node gives {$nodeJson}; the runner gives ".verifyDescribe($result));
    }

    /** The run ends with an unsupported fault. */
    function expectUnsupported(string $source, string $nodeJson): void
    {
        $result = verifyRun($source);
        expect(! $result->ok && $result->error?->type === ErrorType::Unsupported)
            ->toBeTrue("expected an unsupported fault (node gives {$nodeJson}); the runner gives ".verifyDescribe($result));
    }
}
