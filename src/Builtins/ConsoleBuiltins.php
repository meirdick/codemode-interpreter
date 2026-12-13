<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

use CodeMode\Interpreter\Runtime\ErrorText;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\JsThrow;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\Utf16;
use CodeMode\Interpreter\Values\JsUndefined;

/**
 * console (SPEC.md section 10): log, info, debug, warn and error, and no
 * other method. Each call is one log line: the parts of rule 10.2 joined
 * with one space. A console call never throws a JavaScript error. A line
 * costs its UTF-8 bytes plus one (rule 8.5); a line that passes the output
 * cap ends the run with limit and is dropped.
 */
final class ConsoleBuiltins
{
    public static function install(Realm $realm): void
    {
        $console = $realm->newObject();
        foreach (['log', 'info', 'debug', 'warn', 'error'] as $name) {
            $realm->method($console, $name, 0, static function (Interpreter $in, mixed $self, array $args): JsUndefined {
                if ($in->ended) {
                    return JsUndefined::Value;
                }
                $parts = [];
                $bytes = 1;
                foreach ($args as $arg) {
                    try {
                        $part = ErrorText::logPart($in, $arg, $in->meter->outputLeft() - $bytes);
                    } catch (JsThrow) {
                        $part = '[object Object]';
                    }
                    if ($in->ended) {
                        return JsUndefined::Value;
                    }
                    $bytes += strlen($part) + 1;
                    if ($bytes > $in->meter->outputLeft() + 1) {
                        $in->meter->outputExceeded();
                    }
                    $parts[] = $part;
                }
                $line = Utf16::toHost(implode(' ', $parts));
                $in->meter->output(strlen($line) + 1);
                $in->logs[] = $line;

                return JsUndefined::Value;
            });
        }
        $realm->defineGlobal('console', $console);
    }
}
