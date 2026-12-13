<?php

declare(strict_types=1);

use CodeMode\Contracts\ToolBridge;
use CodeMode\ErrorType;
use CodeMode\Interpreter\Host\FixedClock;
use CodeMode\Interpreter\Host\SeededRandom;
use CodeMode\Interpreter\InterpreterRunner;
use CodeMode\Interpreter\Runtime\Realm;
use CodeMode\Interpreter\Runtime\RegExpTranslator;
use CodeMode\Interpreter\Runtime\Scope;
use CodeMode\Interpreter\Values\JsFunction;
use CodeMode\Interpreter\Values\JsMap;
use CodeMode\Interpreter\Values\JsObject;
use CodeMode\Interpreter\Values\JsUndefined;
use CodeMode\Testing\FakeBridge;
use CodeMode\ToolDefinition;

// Rule 1: only the interpreter's own function values are callable.

it('never calls a PHP callable that comes from program data', function (string $source) {
    $result = runJs($source, ['names' => fn () => ['fn' => 'phpinfo', 'pair' => ['DateTime', 'createFromFormat'], 'cmd' => 'system']]);

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toMatch('/is not a function|must be a function/')
        ->and($result->logs)->toBe([]);
})->with([
    'string literal' => ["const f = 'phpinfo'; f();"],
    'string from a tool' => ['const d = await tools.names({}); d.fn();'],
    'callable array from a tool' => ['const d = await tools.names({}); d.pair();'],
    'string as a method' => ["const o = { run: 'system' }; o.run('id');"],
    'string through call' => ["Function.prototype.call.call('phpinfo');"],
    'string as a callback' => ["[1].map('system');"],
    'string as a comparator' => ["[2, 1].sort('strcmp'); return 'sorted';"],
]);

// Rule 2: property access is the interpreter's own lookup.

it('answers PHP-looking and prototype names with plain JavaScript values', function () {
    $source = <<<'JS'
        const o = {};
        const names = ['__construct', '__destruct', '__get', '__set', '__call', '__callStatic', '__toString', '__invoke', 'props', 'proto', 'hidden', 'items', 'impl', 'entries', 'prototype'];
        const values = [o, [], 'text', 1, Math, JSON, tools, globalThis, () => 1];
        const found = [];
        for (const value of values) {
          for (const name of names) {
            const v = value[name];
            if (v !== undefined) found.push(typeof value + '.' + name + ':' + typeof v);
          }
        }
        return [found, typeof o.constructor, o.constructor === Object, typeof Object.constructor, [].constructor === Array, typeof (() => 1).prototype];
        JS;

    expect(jsValue($source, ['t' => fn () => 1]))->toBe([
        ['object.entries:function'],
        'function', true, 'function', true, 'undefined',
    ]);
});

it('faults on a read of __proto__ that no own key answers, where node gives the prototype', function () {
    $result = runJs("try {\n  return ({}).__proto__ === Object.prototype;\n} catch (e) {\n  return 'caught';\n}");

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toContain('__proto__');
});

it('treats __proto__ as a plain key, so prototypes cannot be polluted through it', function () {
    $source = <<<'JS'
        const attack = JSON.parse('{"__proto__": {"polluted": true}}');
        const spread = { ...attack };
        const entries = Object.fromEntries([['__proto__', { polluted: true }]]);
        return [({}).polluted, attack.polluted, Object.keys(attack), spread.polluted, Object.keys(spread), entries.polluted, Object.keys(entries)];
        JS;

    // node 26: the same values. A write to __proto__ sets the prototype in node; here it is a fault (next test).
    expect(jsValue($source))->toBe([null, null, ['__proto__'], null, ['__proto__'], null, ['__proto__']]);
});

it('faults on a write to __proto__, which sets the prototype in node', function (string $source) {
    $result = runJs("try {\n  {$source}\n  return ({}).polluted;\n} catch (e) {\n  return 'caught';\n}");

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Unsupported)
        ->and($result->error->message)->toContain('__proto__');
})->with([
    'assignment' => ['const victim = {}; victim.__proto__ = { polluted: true };'],
    'Object.assign' => ["Object.assign({}, JSON.parse('{\"__proto__\": {\"polluted\": true}}'));"],
]);

it('gives each run fresh built-ins, so one run cannot change the next', function () {
    runJs("Object.prototype.polluted = 'yes'; Array.prototype.map = () => 'hijacked'; JSON.stringify = () => 'x'; return 1;");

    expect(jsValue('return [({}).polluted, [1].map(x => x + 1), JSON.stringify({ a: 1 })];'))->toBe([null, [2], '{"a":1}']);
});

it('reaches only JavaScript values from the global object', function () {
    $realm = new Realm(new RegExpTranslator, new FixedClock(0), new SeededRandom(1), ['a_tool']);
    $seen = [];
    $pending = [$realm->global];
    $foreign = [];
    while ($pending !== []) {
        $object = array_pop($pending);
        if (isset($seen[spl_object_id($object)])) {
            continue;
        }
        $seen[spl_object_id($object)] = true;
        $values = array_values($object->props);
        if ($object->proto !== null) {
            $values[] = $object->proto;
        }
        if ($object instanceof JsMap) {
            foreach ($object->entries as [$key, $value]) {
                array_push($values, $key, $value);
            }
        }
        foreach ($values as $value) {
            if ($value instanceof CodeMode\Interpreter\Values\Unavailable) {
                // The marker of an absent global (SPEC.md rules 13.4, 13.5): a read ends the run.
                continue;
            }
            if ($value instanceof JsObject) {
                $pending[] = $value;
            } elseif (! ($value === null || $value === JsUndefined::Value || is_bool($value) || is_int($value) || is_float($value) || is_string($value))) {
                $foreign[] = get_debug_type($value);
            }
        }
    }

    expect($foreign)->toBe([])
        ->and(count($seen))->toBeGreaterThan(200);
});

// Rule 3: data crosses the bridge as plain data only.

it('gives the bridge only arrays, stdClass for empty objects, and scalars', function () {
    $bridge = new FakeBridge(['take' => fn (array $a) => null]);
    (new InterpreterRunner)->run(<<<'JS'
        const fn = () => 1;
        await tools.take({ fn, re: /x/, map: new Map([['k', fn]]), set: new Set([1]), err: new Error('e'), p: Promise.resolve(1), date: new Date(0), nested: [{ fn }], tools });
        JS, $bridge);

    // SPEC.md rule 5.2: an empty JSON object is stdClass (Json::decodeArguments).
    $plain = function (mixed $value) use (&$plain): bool {
        return is_array($value) ? array_reduce($value, fn (bool $ok, mixed $item) => $ok && $plain($item), true) : ($value === null || is_scalar($value) || $value == new stdClass);
    };

    expect($plain($bridge->calls[0]['arguments']))->toBeTrue()
        ->and($bridge->calls[0]['arguments'])->toEqual(['re' => new stdClass, 'map' => new stdClass, 'set' => new stdClass, 'err' => new stdClass, 'p' => new stdClass, 'date' => '1970-01-01T00:00:00.000Z', 'nested' => [new stdClass], 'tools' => new stdClass]);
});

it('never lets a PHP object, resource or closure from a tool reach the program', function () {
    // SPEC.md rules 5.1 and 5.3: a result crosses as JSON (Json::encode). A closure, a PHP object other
    // than stdClass or a resource is not JSON data: a fault of the bridge that leaves run() (rule 4.8).
    $resource = fopen('php://memory', 'r');
    try {
        foreach ([fn () => fn () => 'x', fn () => ['deep' => [new ArrayIterator(['k' => fn () => 1])]], fn () => $resource] as $tool) {
            $bridge = new FakeBridge(['t' => $tool]);
            expect(fn () => (new InterpreterRunner)->run('try { return typeof (await tools.t({})); } catch { return "caught"; }', $bridge))
                ->toThrow(InvalidArgumentException::class);
        }
    } finally {
        fclose($resource);
    }
});

// Rule 4: no built-in reaches a file, socket, env, clock, PHP function by name, include, eval or serialization.
// PHP's DateTime classes are allowed in one Host file only: FixedClock (a clock the host sets).
// Zone offsets for Intl.DateTimeFormat come from generated data (LocaleZoneData), not from PHP.
// The time and the random numbers come only from RunInputs (SPEC.md section 9).

it('has no source that reaches the outside world or runs PHP by name', function () {
    $functions = [
        'eval', 'create_function', 'call_user_func', 'call_user_func_array', 'forward_static_call', 'func_get_args', 'method_exists', 'property_exists',
        'is_callable', 'unserialize', 'serialize', 'var_export', 'extract', 'parse_str', 'assert', 'file_get_contents', 'file_put_contents',
        'fopen', 'file', 'readfile', 'opendir', 'scandir', 'glob', 'tempnam', 'unlink', 'fsockopen', 'socket_create', 'stream_socket_client',
        'curl_init', 'getenv', 'putenv', 'shell_exec', 'exec', 'system', 'passthru', 'proc_open', 'popen', 'mail', 'header', 'dl',
        'time', 'date', 'strtotime', 'mktime', 'rand', 'mt_rand', 'microtime', 'random_int', 'hrtime', 'ini_set', 'set_error_handler',
    ];
    $allowed = [
        'Runtime/Meter.php' => ['hrtime'],
        'Parser/SourceParser.php' => ['hrtime'],
        'InterpreterRunner.php' => ['hrtime'],
        'Runtime/Pcre.php' => ['ini_set', 'set_error_handler'],
        'Runtime/HostGuard.php' => ['ini_set', 'set_error_handler'],
    ];
    $violations = [];
    $root = dirname(__DIR__, 2).'/src/';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root));
        $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file->getPathname())), fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            if (is_array($token) && in_array($token[0], [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                $violations[] = "{$relative}: {$token[1]}";
            }
            if ($token === '$' || (is_array($token) && $token[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
                $violations[] = "{$relative}: variable variable";
            }
            $objectAccess = is_array($token) && in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true) && ($next === '{' || (is_array($next) && $next[0] === T_VARIABLE));
            $staticAccess = is_array($token) && $token[0] === T_DOUBLE_COLON && $next === '{';
            if ($objectAccess || $staticAccess) {
                $violations[] = "{$relative}: dynamic member access";
            }
            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true) && preg_match('/^\\\\?(Reflection|DateTime|SplFileObject|SplFileInfo|Phar|ZipArchive|PDO|mysqli|SoapClient)/', $token[1]) === 1 && ! in_array($relative, ['Host/FixedClock.php'], true)) {
                $violations[] = "{$relative}: {$token[1]}";
            }
            $isCall = is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) && $next === '(';
            $isMember = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION, T_NEW], true);
            if ($isCall && ! $isMember && in_array(ltrim(strtolower($token[1]), '\\'), $functions, true) && ! in_array(ltrim(strtolower($token[1]), '\\'), $allowed[$relative] ?? [], true)) {
                $violations[] = "{$relative}: {$token[1]}()";
            }
        }
    }

    expect($violations)->toBe([]);
});

// SPEC.md rule 9.1: every source of the current time gives RunInputs::$nowMs for the whole run.
it('takes the time only from the run inputs', function () {
    $result = runJs('const a = [Date.now(), new Date().getTime(), Date(), new Date().constructor === Date]; await null; return [...a, Date.now()];', inputs: new CodeMode\RunInputs(1765411200000, 1));

    expect($result->value)->toBe([1765411200000, 1765411200000, 'Thu Dec 11 2025 00:00:00 GMT+0000 (Coordinated Universal Time)', true, 1765411200000])
        ->and($result->inputs->nowMs)->toBe(1765411200000);
});

// Rule 6: messages for the model hold no host paths, PHP class names or traces.

it('keeps host paths, class names and traces out of error messages', function (string $source, ?Closure $tool) {
    $result = (new InterpreterRunner)->run($source, new FakeBridge($tool === null ? [] : ['t' => $tool]));

    expect($result->ok)->toBeFalse()
        ->and($result->error->message)->not->toMatch('~/srv|/home/|\.php|CodeMode|Peast|Exception|Stack trace|#\d ~');
})->with([
    'syntax' => ['const = ;', null],
    'runtime' => ['null.x;', null],
    'reference' => ['missing();', null],
    'unsupported' => ['class A {}', null],
    'limit' => ['while (true) {}', null],
    'tool' => ['await tools.t({});', fn () => throw new CodeMode\Exceptions\ToolCallFailed('Not found.')],
    'deep recursion' => ['function f() { return f(); } f();', null],
    'thrown object' => ['throw { path: 1 };', null],
]);

it('reports a fault of the runner itself, not of the program, by throwing', function () {
    $bridge = new class implements ToolBridge
    {
        public function definitions(): array
        {
            return [new ToolDefinition('t')];
        }

        public function call(string $name, array $arguments): mixed
        {
            throw new CodeMode\Exceptions\RunnerUnavailable('host', CodeMode\RunnerFault::Lost, 'bridge is down');
        }
    };

    expect(fn () => (new InterpreterRunner)->run('await tools.t({});', $bridge))->toThrow(CodeMode\Exceptions\RunnerUnavailable::class);
});

it('keeps Scope and value internals out of reach of property names', function () {
    $scope = new Scope;
    $scope->declare('x', 1);

    expect(jsValue('const x = 1; return [typeof this, typeof globalThis.vars, typeof globalThis.parent, typeof globalThis.realm];'))
        ->toBe(['undefined', 'undefined', 'undefined', 'undefined']) // strict mode: this at the top is undefined (SPEC.md rule 3.2)
        ->and($scope->vars)->toBe(['x' => 1]);
});

it('only calls values of its own function classes', function () {
    expect(is_subclass_of(CodeMode\Interpreter\Values\NativeFunction::class, JsFunction::class))->toBeTrue()
        ->and(is_subclass_of(CodeMode\Interpreter\Values\JsClosure::class, JsFunction::class))->toBeTrue();
});
