<?php

declare(strict_types=1);

namespace CodeMode\Interpreter;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\RunnerFactory;
use CodeMode\Interpreter\Runtime\Meter;
use InvalidArgumentException;

/**
 * Makes the interpreter runner from its config block (SPEC.md rules 12.13,
 * 14.6). Keys: `driver`, `start_timeout_ms` (the manager checks both; the
 * interpreter has no start), and `max_steps`, the step cap of this runner
 * (rule 8.1). Any other key, or a bad value, throws InvalidArgumentException.
 */
final class InterpreterRunnerFactory implements RunnerFactory
{
    public const KEYS = ['driver', 'start_timeout_ms', 'max_steps'];

    /** @param  array<string, mixed>  $config */
    public function make(array $config): CodeRunner
    {
        $unknown = array_diff(array_keys($config), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown key in the interpreter runner block: '.implode(', ', $unknown).'. Keys: '.implode(', ', self::KEYS).'.');
        }
        if (isset($config['driver']) && $config['driver'] !== 'interpreter') {
            throw new InvalidArgumentException("The interpreter runner block has driver {$this->show($config['driver'])}, expected \"interpreter\".");
        }
        if (array_key_exists('start_timeout_ms', $config) && $config['start_timeout_ms'] !== null) {
            $this->positive('start_timeout_ms', $config['start_timeout_ms']);
        }
        $maxSteps = Meter::DEFAULT_MAX_STEPS;
        if (array_key_exists('max_steps', $config) && $config['max_steps'] !== null) {
            $maxSteps = $this->positive('max_steps', $config['max_steps']);
        }

        return new InterpreterRunner($maxSteps);
    }

    private function positive(string $key, mixed $value): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $digits = ltrim($value, '0');
            // A digit string past PHP_INT_MAX would become PHP_INT_MAX; refuse it (F20).
            if ($digits !== '' && (string) (int) $digits !== $digits) {
                throw new InvalidArgumentException("The interpreter runner key {$key} must be a whole number of 1 or more, got {$this->show($value)}, which is too large.");
            }
            $value = (int) $digits;
        }
        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException("The interpreter runner key {$key} must be a whole number of 1 or more, got {$this->show($value)}.");
        }

        return $value;
    }

    /** The value as the config gave it: true stays true, 1.0 stays 1.0, a string is quoted (F20). */
    private function show(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_float($value) => is_finite($value) && ! preg_match('/[.eE]/', (string) $value) ? $value.'.0' : (string) $value,
            is_int($value) => (string) $value,
            is_string($value) => '"'.$value.'"',
            default => get_debug_type($value),
        };
    }
}
