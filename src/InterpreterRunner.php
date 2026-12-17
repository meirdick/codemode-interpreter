<?php

declare(strict_types=1);

namespace CodeMode\Interpreter;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\ProgramInput;
use CodeMode\ErrorType;
use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\Host\SeededRandom;
use CodeMode\Interpreter\Parser\ProfileCheck;
use CodeMode\Interpreter\Parser\SourceParser;
use CodeMode\Interpreter\Runtime\ErrorText;
use CodeMode\Interpreter\Runtime\FiberContext;
use CodeMode\Interpreter\Runtime\HostFault;
use CodeMode\Interpreter\Runtime\HostGuard;
use CodeMode\Interpreter\Runtime\Interpreter;
use CodeMode\Interpreter\Runtime\JsonCodec;
use CodeMode\Interpreter\Runtime\JsThrow;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\RegExpTranslator;
use CodeMode\Interpreter\Runtime\ToolGateway;
use CodeMode\Interpreter\Runtime\Utf16;
use CodeMode\Interpreter\Values\JsError;
use CodeMode\Interpreter\Values\JsPromise;
use CodeMode\Interpreter\Values\JsUndefined;
use CodeMode\Interpreter\Values\Teardown;
use CodeMode\Limits;
use CodeMode\Profile;
use CodeMode\RunError;
use CodeMode\RunInputs;
use CodeMode\RunResult;
use CodeMode\ToolDefinition;
use Error;
use Throwable;
use InvalidArgumentException;

/**
 * The interpreter runner: runs a JavaScript program in this PHP process,
 * with no PHP extension beyond the default set. The interpreter has no
 * function that reaches a file, the network, the environment or PHP
 * itself; the only way out is the ToolBridge, through Runtime\ToolGateway.
 *
 * It keeps no state between runs (SPEC.md rule 12.1): each run builds a
 * new realm. The PHP locale, time zone and error handler of the host are
 * restored when run() returns (HostGuard).
 */
final class InterpreterRunner implements CodeRunner
{
    /**
     * @param  int  $maxSteps  the step cap, a setting of this runner (rule 8.1)
     */
    public function __construct(private readonly int $maxSteps = Meter::DEFAULT_MAX_STEPS)
    {
        if ($maxSteps < 1) {
            throw new InvalidArgumentException("max_steps must be 1 or more, got {$maxSteps}.");
        }
    }

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        $limits ??= new Limits;
        $inputs = ($inputs ?? new RunInputs)->resolve();
        $inputJson = ProgramInput::encode($input);
        if (ProgramInput::tooDeep($inputJson)) {
            return ProgramInput::limit($inputs);
        }
        $guard = HostGuard::enter();
        try {
            return $this->execute($source, $bridge, $limits, $inputs, $guard, $inputJson);
        } catch (HostFault $fault) {
            // Rule 4.8: RunAborted or another Throwable from the bridge.
            throw $fault->original;
        } finally {
            Teardown::releaseAll();
            Utf16::reset();
            $guard->leave();
        }
    }

    /** Run the program. All values of the run are released when this returns. */
    private function execute(string $source, ToolBridge $bridge, Limits $limits, RunInputs $inputs, HostGuard $guard, string $inputJson): RunResult
    {
        $meter = new Meter($limits, $this->maxSteps);
        Utf16::$reserve = $meter->reserve(...);
        $in = null;
        $gateway = null;
        try {
            $regExps = new RegExpTranslator;
            $program = (new SourceParser)->parse($source, $meter);
            (new ProfileCheck($regExps))->check($program->function);
            // PHP before 8.4 in a destructor: a runner fault, not a program error (FiberContext).
            FiberContext::check($program->function);
            $toolNames = array_map(static fn (ToolDefinition $tool): string => $tool->name, $bridge->definitions());
            $realm = new Realm($regExps, new FixedClock((float) $inputs->nowMs), new SeededRandom((int) $inputs->seed), $toolNames);
            $gateway = new ToolGateway($bridge, $meter, $guard);
            $in = new Interpreter($realm, $meter, $gateway, $program->text);
            $in->bindInput($inputJson);
            $in->columnShift = $program->text === $source ? 0 : strlen(SourceParser::PREFIX);
        } catch (ProgramFault $fault) {
            // Before the program starts: no logs, no tool calls (rule 7.3).
            return RunResult::failure($fault->toRunError(), $inputs, [], 0, 0.0, $this->stats($meter));
        }

        $meter->start();
        try {
            $top = $in->runMain($program->function);

            return $this->end($in, $top, $meter, $inputs, $gateway);
        } catch (ProgramFault $fault) {
            if ($fault->flushCalls) {
                $in->flushCalls();
            } else {
                $in->dropCalls();
            }

            return $this->failure($fault->toRunError(), $in, $meter, $inputs, $gateway);
        } catch (JsThrow $thrown) {
            $in->dropCalls();

            return $this->failure($this->programError($in, $thrown->value), $in, $meter, $inputs, $gateway);
        } catch (HostFault $fault) {
            throw $fault;
        } catch (Throwable $error) {
            $in->dropCalls();
            if ($error instanceof Error && str_contains($error->getMessage(), 'stack size')) {
                // PHP ran out of stack before the call depth cap: the engine limit of rule 7.4.
                return $this->failure(new RunError(ErrorType::Limit, Profile::message('limitEngine', ['text' => 'RangeError: Maximum call stack size exceeded'])), $in, $meter, $inputs, $gateway);
            }

            // A fault of the interpreter itself. Rule 13.1: the reference outcome or unsupported, never another value.
            return $this->failure(new RunError(ErrorType::Unsupported, 'This program uses a construct that the interpreter cannot run.'), $in, $meter, $inputs, $gateway);
        }
    }

    /**
     * Rule 6.7: the outcome when the run ends normally (rule 6.1). The
     * result is serialized here, before the run is marked as ended (rule
     * 6.3): a toJSON is program code, so its log lines count, and an
     * unsupported or limit error from it ends the run. A tool call from it
     * is not sent and not counted.
     */
    private function end(Interpreter $in, JsPromise $top, Meter $meter, RunInputs $inputs, ToolGateway $gateway): RunResult
    {
        $in->serializing = true;
        if ($top->state === JsPromise::REJECTED) {
            return $this->failure($this->programError($in, $top->value), $in, $meter, $inputs, $gateway);
        }
        foreach ($in->unhandled as $promise) {
            return $this->failure($this->programError($in, $promise->value, Profile::message('unhandled', ['text' => ''])), $in, $meter, $inputs, $gateway);
        }
        if ($top->state === JsPromise::PENDING) {
            return $this->failure(new RunError(ErrorType::Runtime, Profile::message('neverSettled')), $in, $meter, $inputs, $gateway);
        }
        if ($top->value === JsUndefined::Value) {
            $in->ended = true;

            return RunResult::success('null', $inputs, true, $in->logs, $gateway->sent, $meter->elapsedMs(), $this->stats($meter));
        }
        $state = null;
        try {
            $json = JsonCodec::stringify($in, $top->value, JsUndefined::Value, JsUndefined::Value, null, $state);
        } catch (JsThrow $thrown) {
            if (ErrorText::isEngineLimit($in, $thrown->value)) {
                // Rule 7.4: a stack overflow, also inside a toJSON, is limit. Past 500 levels it is the depth of rule 5.5.
                $error = $state !== null && $state->maxDepth > Profile::MAX_DEPTH
                    ? new RunError(ErrorType::Limit, Profile::message('limitDepth'))
                    : new RunError(ErrorType::Limit, RunError::cut(Profile::message('limitEngine', ['text' => ErrorText::of($in, $thrown->value)])));

                return $this->failure($error, $in, $meter, $inputs, $gateway);
            }

            return $this->failure(new RunError(ErrorType::Runtime, RunError::cut(Profile::message('notJson').' '.ErrorText::of($in, $thrown->value))), $in, $meter, $inputs, $gateway);
        }
        $in->ended = true;
        if ($json === null) {
            return $this->failure(new RunError(ErrorType::Runtime, Profile::message('notJson')), $in, $meter, $inputs, $gateway);
        }
        if ($state !== null && $state->maxDepth > Profile::MAX_DEPTH) {
            return $this->failure(new RunError(ErrorType::Limit, Profile::message('limitDepth')), $in, $meter, $inputs, $gateway);
        }
        $json = Utf16::jsonToHost($json);
        if ($meter->outputBytes + strlen($json) > $meter->limits->maxOutputBytes) {
            return $this->failure(new RunError(ErrorType::Limit, Profile::message('limitOutput', ['n' => $meter->limits->maxOutputBytes])), $in, $meter, $inputs, $gateway);
        }

        return RunResult::success($json, $inputs, false, $in->logs, $gateway->sent, $meter->elapsedMs(), $this->stats($meter));
    }

    /** The RunError of a value that the program threw and did not catch (rules 6.5, 6.6, 7.4, 7.6). */
    private function programError(Interpreter $in, mixed $value, string $prefix = ''): RunError
    {
        try {
            if ($value instanceof JsError && $value->fromTool) {
                return new RunError(ErrorType::Tool, RunError::cut($prefix.(string) $value->toolMessage));
            }
            if (ErrorText::isEngineLimit($in, $value)) {
                return new RunError(ErrorType::Limit, RunError::cut(Profile::message('limitEngine', ['text' => ErrorText::of($in, $value)])));
            }
            $text = ErrorText::of($in, $value);
        } catch (ProgramFault $fault) {
            // The text needed a value outside the profile (an accessor): that ends the run.
            return $fault->toRunError();
        }
        $line = $prefix === '' && $value instanceof JsError ? $value->line : null;
        $column = $prefix === '' && $value instanceof JsError ? $value->column : null;

        return new RunError(ErrorType::Runtime, RunError::cut($prefix.$text), $line, $column);
    }

    private function failure(RunError $error, Interpreter $in, Meter $meter, RunInputs $inputs, ?ToolGateway $gateway): RunResult
    {
        $in->ended = true;

        return RunResult::failure($error, $inputs, $in->logs, $gateway === null ? 0 : $gateway->sent, $meter->elapsedMs(), $this->stats($meter));
    }

    /** @return array<string, int|float> */
    private function stats(Meter $meter): array
    {
        $meter->measure();

        return [
            'memoryPeakBytes' => $meter->peakBytes,
            'steps' => $meter->steps,
        ];
    }
}
