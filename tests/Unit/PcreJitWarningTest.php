<?php

declare(strict_types=1);

use CodeMode\NoCoreDump;

// PCRE cannot compile each pattern with its JIT. For a pattern with some
// thousand groups, PCRE 10.44 gives "Allocation of JIT memory failed" and
// PCRE 10.47 gives "JIT compilation failed: feature is not supported by the
// JIT compiler". PHP gives a warning and then matches without JIT. A host
// that turns warnings into exceptions (the HostGuard of a run, Laravel) must
// get the result of the match, not the warning. The child process starts
// with JIT on: the warning comes one time for each process only.
it('gives the result of a match when PCRE cannot compile the pattern with its JIT', function (string $pattern, string $subject, string $expected) {
    $script = <<<'PHP'
        require $argv[1];
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        try {
            $found = CodeMode\Interpreter\Runtime\Pcre::search(
                new CodeMode\Interpreter\Runtime\Meter(new CodeMode\Limits),
                eval('return '.$argv[2].';'), $argv[3], 0, false, CodeMode\Interpreter\Runtime\Pcre::QUANTIFIED, '',
            );
            echo $found === null ? 'no match' : 'match at '.$found[0][1];
        } catch (Throwable $error) {
            echo get_class($error), ': ', $error->getMessage();
        }
        PHP;
    $command = NoCoreDump::command([
        PHP_BINARY, '-d', 'pcre.jit=1', '-d', 'memory_limit=256M', '-r', $script,
        dirname(__DIR__, 2).'/vendor/autoload.php', $pattern, $subject,
    ]);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    proc_close($process);

    expect($output)->toStartWith($expected);
})->with([
    // One frame of 8000 groups is past the frame memory of a default run: the limit of B14, not the warning.
    '8000 empty groups' => ["'/(?:(a)|b)*c'.str_repeat('()', 8000).'/'", 'c', 'CodeMode\\Interpreter\\Runtime\\ProgramFault: Engine limit exceeded: the regular expression'],
    '3000 optional groups' => ["'/(?:(a)|b)*c'.str_repeat('(x)?', 3000).'/'", 'aacx', 'match at 0'],
    'no match' => ["'/(?:(a)|b)*c'.str_repeat('()', 8000).'/'", 'aab', 'no match'],
]);
