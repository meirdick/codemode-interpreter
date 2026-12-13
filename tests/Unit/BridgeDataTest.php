<?php

declare(strict_types=1);

use CodeMode\ErrorType;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Testing\FakeBridge;

it('passes tool arguments as plain PHP data', function () {
    $bridge = new FakeBridge(['echo' => fn (array $a) => null]);
    (new InterpreterRunner)->run(<<<'JS'
        await tools.echo({
          int: 7, float: 1.5, big: 2 ** 60, neg: -0, nan: NaN, str: 'é', yes: true, none: null,
          skip: undefined, fn: () => 1, list: [1, undefined, 'x'], nested: { a: { b: [] } },
          date: new Date(0), map: new Map([[1, 2]]),
        });
        JS, $bridge);

    expect($bridge->calls[0]['arguments'])->toEqual([
        'int' => 7, 'float' => 1.5, 'big' => 1152921504606847000, 'neg' => 0, 'nan' => null, 'str' => 'é', 'yes' => true, 'none' => null,
        'list' => [1, null, 'x'], 'nested' => ['a' => ['b' => []]],
        'date' => '1970-01-01T00:00:00.000Z', 'map' => new stdClass,
    ]);
});

it('calls a tool with no argument as an empty object', function () {
    $bridge = new FakeBridge(['ping' => fn (array $a) => count($a)]);

    expect((new InterpreterRunner)->run('return await tools.ping();', $bridge)->value)->toBe(0);
});

it('refuses a tool argument that is not an object', function (string $argument, string $kind) {
    $result = runJs("await tools.ping({$argument});", ['ping' => fn (array $a) => 1]);

    expect($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toBe("TypeError: tools.ping() takes one object, got {$kind}. Call it as tools.ping({ ... }).")
        ->and($result->toolCalls)->toBe(0);
})->with([['1', 'number'], ["'text'", 'string'], ['[1, 2]', 'array'], ['() => 1', 'Function']]);

it('turns tool results into JavaScript values', function () {
    $tools = ['data' => fn (array $a) => [
        'list' => [1, 2],
        'map' => ['b' => 1, 'a' => 2, '10' => 'ten', '2' => 'two'],
        'empty' => [],
        'object' => (object) ['x' => 1, 'inner' => (object) []],
        'utf8' => "bad \xff byte",
        'huge' => PHP_INT_MAX,
    ]];
    $result = runJs(<<<'JS'
        const d = await tools.data({});
        return [Array.isArray(d.list), Object.keys(d.map), Array.isArray(d.empty), d.object.x, typeof d.object.inner, Array.isArray(d.object.inner), d.utf8, d.huge === 2 ** 63];
        JS, $tools);

    expect($result->value)->toBe([true, ['2', '10', 'b', 'a'], true, 1, 'object', false, "bad \u{FFFD} byte", true]);
});

// SPEC.md rule 5.3 (version 1 after the runner builds): a value that is not JSON data is a fault of the
// bridge. Json::encode() throws InvalidArgumentException; run() throws it, and the program cannot catch it.
it('throws from run() for a tool result that is not JSON data', function (Closure $value) {
    $bridge = new FakeBridge(['bad' => $value]);
    $source = 'try { await tools.bad({}); } catch { return "caught"; } return "after";';

    expect(fn () => (new InterpreterRunner)->run($source, $bridge))->toThrow(InvalidArgumentException::class)
        ->and($bridge->calls)->toHaveCount(1);
})->with([
    'a closure' => [fn () => fn () => ['run' => fn () => 'system']],
    'an ArrayObject' => [fn () => fn () => new ArrayObject(['k' => 'v'])],
    'a JsonSerializable' => [fn () => fn () => ['s' => new class implements JsonSerializable
    {
        public function jsonSerialize(): mixed
        {
            return ['custom' => true];
        }
    }]],
    'INF' => [fn () => fn () => INF],
]);

// SPEC.md rule 4.8: a Throwable from the bridge that is not ToolCallFailed leaves run() as it is.
it('throws a host exception from run(), and the program cannot catch it', function () {
    $bridge = new FakeBridge(['broken' => fn () => throw new LogicException('SQLSTATE secret')]);
    $source = 'try { await tools.broken({}); } catch { return "caught"; } return "after";';

    expect(fn () => (new InterpreterRunner)->run($source, $bridge))->toThrow(LogicException::class, 'SQLSTATE secret')
        ->and($bridge->calls)->toHaveCount(1);
});

it('throws a result that JSON cannot hold from run() (a host fault)', function () {
    expect(fn () => runJs('await tools.nan({});', ['nan' => fn () => NAN]))->toThrow(InvalidArgumentException::class);
});

it('returns the exact JSON of the result and its decoded value', function () {
    $result = runJs('return { b: [1.5, "x", null], a: {}, n: 10 / 4, i: 2 ** 31 };');

    expect($result->json)->toBe('{"b":[1.5,"x",null],"a":{},"n":2.5,"i":2147483648}')
        ->and($result->value)->toEqual(['b' => [1.5, 'x', null], 'a' => new stdClass, 'n' => 2.5, 'i' => 2147483648]);
});

it('returns null and noValue for undefined', function (string $source) {
    $result = runJs($source);

    expect($result->json)->toBe('null')->and($result->noValue)->toBeTrue();
})->with(['return;', 'return undefined;', 'const x = 1;']);

it('fails with runtime when JSON gives no value for the result', function () {
    $result = runJs('return () => 1;');

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toBe('The result is not JSON data.');
});

it('throws RunAborted from run(), and the program cannot catch it', function () {
    $bridge = new FakeBridge(['stop' => fn () => throw new CodeMode\Exceptions\RunAborted('the client went away')]);

    expect(fn () => (new InterpreterRunner)->run('try { await tools.stop({}); } catch { return "caught"; }', $bridge))
        ->toThrow(CodeMode\Exceptions\RunAborted::class);
});
