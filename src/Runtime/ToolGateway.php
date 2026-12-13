<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Runtime;

use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\HostValue;
use CodeMode\Json;
use CodeMode\Interpreter\Values\JsArray;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsPromise;
use CodeMode\Interpreter\Values\JsUndefined;
use CodeMode\Profile;
use JsonException;

/**
 * The one path from a program to the host (SPEC.md sections 4 and 5).
 *
 * A tool call checks its argument, then joins a queue. Interpreter::runMain()
 * sends the first queued call to the bridge when the job queue is empty,
 * one call at a time, and settles its promise with the answer. Only
 * ToolCallFailed becomes a rejection the program sees (rule 5.4). Any other
 * Throwable from the bridge, RunAborted included, leaves run() as it is
 * (rule 5.5). Host code runs with the host's own settings: HostGuard is
 * suspended for the call.
 */
final class ToolGateway
{
    /** @var list<array{string, string, JsPromise}> calls that the program made and the bridge has not run */
    private array $queue = [];

    /** Calls that the program made, the call over the cap not included. */
    public int $made = 0;

    /** Calls that the bridge ran. */
    public int $sent = 0;

    public function __construct(
        private readonly ToolBridge $bridge,
        private readonly Meter $meter,
        private readonly ?HostGuard $guard = null,
    ) {}

    /**
     * tools.<name>(...args): check the argument (rule 4.3), count the call
     * (rule 8.4) and queue it.
     *
     * @param  list<mixed>  $args
     */
    public function call(Interpreter $in, string $name, array $args): JsPromise
    {
        if ($in->ended || $in->serializing) {
            return $in->newPromise();
        }
        $json = '{}';
        if ($args !== [] && $args[0] !== JsUndefined::Value) {
            $input = $args[0];
            if (! self::isPlain($in, $input)) {
                throw $in->error('TypeError', Profile::message('arguments', ['name' => $name, 'kind' => self::kindOf($in, $input)]));
            }
            $state = null;
            $text = JsonCodec::stringify($in, $input, JsUndefined::Value, JsUndefined::Value, null, $state);
            if ($text === null || $text[0] !== '{') {
                throw $in->error('TypeError', Profile::message('arguments', ['name' => $name, 'kind' => self::jsonKind($text)]));
            }
            if ($state !== null && $state->maxDepth > Profile::MAX_DEPTH) {
                throw ProgramFault::limitOf('limitDepth');
            }
            $json = Utf16::jsonToHost($text);
        }
        if ($this->made >= $this->meter->limits->maxToolCalls) {
            throw ProgramFault::toolCap($this->meter->limits->maxToolCalls);
        }
        $this->made++;
        $this->meter->toolCalls = $this->made;
        $promise = $in->newPromise();
        $this->queue[] = [$name, $json, $promise];

        return $promise;
    }

    public function hasQueued(): bool
    {
        return $this->queue !== [];
    }

    /**
     * Send the first queued call to the bridge and settle its promise. No
     * call starts after the deadline (rule 8.3).
     */
    public function runNext(Interpreter $in): void
    {
        if ($this->meter->pastDeadline()) {
            $this->queue = [];

            throw $this->meter->timeFault();
        }
        [$name, $json, $promise] = array_shift($this->queue);
        [$ok, $answer] = $this->send($name, $json);
        if ($this->meter->pastDeadline()) {
            $this->queue = [];

            throw $this->meter->timeFault();
        }
        if (! $ok) {
            $error = $in->makeError('Error', $answer);
            $error->fromTool = true;
            $error->toolMessage = $answer;
            $in->settle($promise, JsPromise::REJECTED, $error);

            return;
        }
        if (self::tooDeep($answer)) {
            $this->queue = [];

            throw ProgramFault::limitOf('limitDepth');
        }
        $in->settle($promise, JsPromise::FULFILLED, JsonCodec::decodeText($in, $answer, false));
    }

    /** The tool-call cap was passed: the calls already queued still run (rule 8.4). Their answers go nowhere. */
    public function flush(Interpreter $in): void
    {
        while ($this->queue !== []) {
            [$name, $json] = array_shift($this->queue);
            if ($this->meter->pastDeadline()) {
                $this->queue = [];

                return;
            }
            $this->send($name, $json);
        }
    }

    /** The run ended: queued calls never reach the bridge (rule 6.1). */
    public function drop(): void
    {
        $this->queue = [];
    }

    /**
     * Run one call through the bridge.
     *
     * @return array{bool, string} [true, result JSON] or [false, tool error message]
     */
    private function send(string $name, string $json): array
    {
        $arguments = Json::decodeArguments($json);
        $this->sent++;
        $this->guard?->suspend();
        $result = null;
        try {
            $result = $this->bridge->call($name, $arguments);
            // A value that JSON cannot hold (NAN, INF, a resource) throws JsonException: a host fault.
            $json = Json::encode($result);
        } catch (ToolCallFailed $failed) {
            return [false, Utf16::toHost(\CodeMode\Interpreter\Runtime\Conv::wellFormed($failed->getMessage()))];
        } catch (\Throwable $fault) {
            // Rule 4.8: RunAborted and every other Throwable leave run() as they are.
            throw new HostFault($fault);
        } finally {
            // PHP would free a deeply nested result recursively and overflow the C stack.
            HostValue::release($result);
            $this->guard?->resume();
        }

        return [true, $json];
    }

    /** True when the JSON text nests deeper than Profile::MAX_DEPTH (rule 5.3). */
    public static function tooDeep(string $json): bool
    {
        if (substr_count($json, '[') + substr_count($json, '{') <= Profile::MAX_DEPTH) {
            return false;
        }
        try {
            json_decode($json, false, Profile::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);

            return false;
        } catch (JsonException $e) {
            return $e->getCode() === JSON_ERROR_DEPTH;
        }
    }

    /** Rule 4.3: an object whose prototype is Object.prototype or null, not an array. */
    private static function isPlain(Interpreter $in, mixed $value): bool
    {
        if (! $value instanceof JsObject || $value instanceof JsArray || $value instanceof \CodeMode\Interpreter\Values\JsFunction) {
            return false;
        }

        return $value->proto === null || $value->proto === $in->realm->objectProto;
    }

    /** The kind of a value that is not a plain object, for the message of rule 4.3. */
    private static function kindOf(Interpreter $in, mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if ($value instanceof JsArray) {
            return 'array';
        }
        if (! $value instanceof JsObject) {
            return Conv::typeOf($value);
        }
        try {
            $constructor = $in->getProperty($value, 'constructor');
            if ($constructor instanceof \CodeMode\Interpreter\Values\JsFunction) {
                $name = $in->getProperty($constructor, 'name');
                if (is_string($name) && $name !== '') {
                    return $name;
                }
            }
        } catch (JsThrow) {
            // A constructor that throws: object.
        }

        return 'object';
    }

    private static function jsonKind(?string $json): string
    {
        return match (true) {
            $json === null => 'undefined',
            $json === 'null' => 'null',
            $json[0] === '[' => 'array',
            $json[0] === '"' => 'string',
            $json === 'true', $json === 'false' => 'boolean',
            default => 'number',
        };
    }
}
