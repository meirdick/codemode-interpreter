<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * 0 ** -1 reaches PHP's ** operator (Interpreter::arithmetic). PHP 8.4+
 * emits "Power of base 0 and negative exponent is deprecated". The notice
 * goes to the output of the host, or to its error handler.
 * In node the result is Infinity, with no other output.
 */

it('gives Infinity for 0 ** -1 without a PHP deprecation', function () {
    $notices = [];
    set_error_handler(static function (int $level, string $message) use (&$notices): bool {
        $notices[] = $message;

        return true;
    });
    try {
        $json = semanticsRun('return [0 ** -1, (-0) ** -1, Math.pow(0, -2)].map(String);');
    } finally {
        restore_error_handler();
    }

    expect($json)->toBe('["Infinity","-Infinity","Infinity"]')
        ->and($notices)->toBe([]);
});
