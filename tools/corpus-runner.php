<?php

// The interpreter runner for the corpus diff tool of the code mode project
// (SPEC.md rule 16.5). The tool and the corpus are not in this repository.
// The tool loads this file with --runner=<this file> and calls the closure.

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    fwrite(STDERR, basename(__FILE__).": a runner file for the corpus diff tool of the code mode project. The tool and the corpus are not in this repository. This file does nothing alone.\n");
    exit(1);
}

require __DIR__.'/../vendor/autoload.php';

return static fn () => (new CodeMode\Interpreter\InterpreterRunnerFactory)->make([]);
