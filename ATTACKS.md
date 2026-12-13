# Attacks

A code mode program comes from a model. The interpreter runner assumes that it can be hostile. This file lists each attack on the runner, the defence, and the test that proves it. The tests are in `tests/Attack` (each probe runs in a child PHP process, so a crash shows as a failed test, not a dead test run) and `tests/Unit/SafetyTest.php`.

Run: `vendor/bin/pest tests/Attack`.

## A. Parser

| Id | Attack | Defence | Test |
| --- | --- | --- | --- |
| A1 | Source nested 100000 levels without brackets (unary operators, member chains) overflows the C stack in the parser. | `GuardedParser` counts the height of the tree while it parses and stops at 1000 levels (`limit`). | `ParserAttackTest` A1 |
| A2 | Closers in a comment or a string cancel the bracket count, so the parser recurses too deep. | The depth check is in the parser, not in a text scan. | `ParserAttackTest` A2 |
| A3 | A huge source makes the parser use more than the host `memory_limit`. | A source over 262144 bytes is `limit` before the parse; the parse reserves memory for the source. | `ParserAttackTest` A3 |
| A4 | A long flat operator chain makes the parse quadratic. | The parse checks the time limit every 128 nodes. | `ParserAttackTest` A4 |

## B. Memory

| Id | Attack | Defence | Test |
| --- | --- | --- | --- |
| B1 | `a.length = 1e8` and then a built-in that lists every hole. | Sparse arrays stay sparse; iterators and `slice` read only what they need; a list of holes reserves first. | `MemoryAttackTest` B1 |
| B2 | A 16 MB string split into a PHP array before a step or a reservation. | `Object.keys`, spread, `for...in` and split reserve before they build. | `MemoryAttackTest` B2 |
| B3 | A built-in that builds a large result in one PHP call (`concat`, `replace` with `$&`, `JSON.stringify`, tool arguments, `console.log`, `JSON.parse`). | `Meter::reserve` with the size of the result before the call. | `MemoryAttackTest` B3 |
| B4 | Memory that the meter does not see between checks (deep recursion inside `flat`). | Built-in recursion counts depth and steps; the peak stays within 25 % of the limit. | `MemoryAttackTest` B4 |
| B5 | A UTF-16 index (`charCodeAt`, `slice`, `indexOf`) on a long text with characters above U+FFFF needs the code units of the text. | The runner keeps the UTF-16BE bytes (2 a unit), not a PHP array, and reserves them first. | `MemoryAttackTest` B5 |
| B6 | The host's PHP `memory_limit` is lower than `maxMemoryBytes`, so a run that obeys `maxMemoryBytes` still kills the host. | The cap of a run is the lower of `maxMemoryBytes` and `memory_limit` minus the memory in use (`memory_get_usage()`) minus 24 MB. | `LimitsTest` "keeps a run below PHP memory_limit", `FactoryTest` "bases the memory cap on the memory in use" |
| B7 | A chain of 15000 iterator helpers (`it = it.map(f)` in a loop). Each helper is a PHP generator that holds the one before it, so PHP freed the chain recursively in C and crashed with SIGSEGV, also at the default limits. | `JsIterator` parks its generator in `Teardown`, which frees one level at a time. Reading the chain is a stack overflow (`limit`). | `DeepNestingAttackTest` "chain of iterator helpers" |
| B8 | A tool returns 200000 nested PHP arrays. The run ends with `limit` (rule 5.5), but PHP freed the result recursively in C and crashed with SIGSEGV. The host builds the value, so no limit of the run stops it. | `ToolGateway` frees the result one level at a time (`HostValue::release()` of `packages/codemode`). | `DeepNestingAttackTest` "tool result of deeply nested PHP arrays" |
| B9 | Deep values with raised limits (`max_steps` 200000000, 1.2 GB): chains of objects, arrays, Maps, Sets, closures, promises, async calls, error causes; a deep result, tool argument, `JSON.stringify`, `JSON.parse`, `structuredClone`, `String()`, `console.log`, spread, destructuring, `flat`. | Each ends with a row: success, a stack overflow or depth `limit`, or the memory cap. | `DeepNestingAttackTest` "builds a deep value" (200000 levels; probed to 2000000) |
| B11 | Strings of 1 to 2 MB (`parts.push("x".repeat(1024 * 1024))` in a loop). PHP checks `memory_limit` against the memory that it took from the system (`memory_get_usage(true)`), and each such string takes a full 2 MB chunk, twice the memory in use. The cap of B6 did not see it: at `memory_limit` 64M (128M on PHP 8.3, with the conformance case `memory-cap`) the host died with a fatal error. | `Meter::reserve` also ends the run with `limit` when the memory that PHP took from the system comes within 16 MB of `memory_limit`, after `gc_mem_caches()` (as PHP does before its own fatal error). | `MemoryAttackTest` B11 (64M and 128M) |
| B12 | A chain of iterator helpers that the program reads (`[...it]`, `next()`, `toArray()`, `for...of`, `Array.from`, `new Set(it)`, `Promise.all(it)`), or a `flatMap` whose callback gives a helper again. A step of a helper resumes the generator of the helper before it, recursively in C, with no JavaScript call per level. PHP 8.2 has no stack check and crashed with SIGSEGV: at 50000 levels in the main stack, at 5000 inside an async function (a fiber has a C stack of 2 MB). PHP 8.3 ended with a fatal error (memory). | `Interpreter::iteratorStep()` counts each step of an iterator as a call (`Meter::enter()`), so a deep read is the `RangeError` of rule 8.7 (a chain of 1000 still runs). | `DeepNestingAttackTest` "chain of iterator helpers" (with fiber and `flatMap` cases), "reads a chain of 1000 iterator helpers" |
| B13 | The key list of a large array or String object: `Object.keys`, `Object.values`, `Object.entries`, `Object.assign`, object spread, `for...in`, `getOwnPropertyNames` (`Object.keys(new Array(1000000).fill(1))`, `Object.values(new String('a'.repeat(1000000)))`). Each index became a new PHP string, and each entry a `[key, value]` pair, before any reservation. At `memory_limit` 128M the host died with a fatal error on PHP 8.2, 8.3 and 8.6; at 512M one run used 304 MB with a cap of 64 MB. `for...in` over a String object of 1 MB ended ok at 88 MB. | `JsObject::ownKeyCount()` gives the size of the list without the list. `Interpreter::ownKeysOf()` and `ownEntries()` reserve 64 bytes a key and 256 bytes a pair first. `Object.keys` and `Object.values` make no pairs, and `for...in` merges no lists when only one object of the chain has keys. | `MemoryAttackTest` B13 |
| B14 | A regexp with many groups and deep backtracking: `new RegExp('(?:(a)\|b)*c' + '()'.repeat(8000)).test('a'.repeat(4000) + 'c')`. PCRE keeps one frame for each backtracking level, and each frame holds all groups: 10000 levels take 1.3 GB. PCRE2 10.42 and later (PHP 8.3 and later) takes the frames from PHP: fatal error at `memory_limit` 128M and 512M. PCRE2 10.40 (PHP 8.2) takes them from the system: 1.35 GB of resident memory while the meter saw 6 MB. | Each program pattern starts with `(*LIMIT_HEAP=n)`, n at most half of the memory that the run has left (`Meter::room()`), at least 2 MB. A pass is `limit`. | `MemoryAttackTest` B14 (with and without JIT; the resident memory stays below 256 MB) |
| B10 | A tool returns a chain of 300000 objects that are not `stdClass`, or a deep list next to `NAN` or a `DateTimeImmutable`. `Json::encode()` throws (rule 5.3). PHP crashed with SIGSEGV when the gateway dropped the chain (the old walk freed only arrays and `stdClass`), or when the host freed the exception: with `zend.exception_ignore_args=0` the trace kept the value. | `HostValue::release()` walks objects of any class. The exception of `Json::encode()` has no arguments in its trace. `run()` throws the host fault, and PHP lives. | `DeepNestingAttackTest` "deep tool result that is not JSON data" (both `exception_ignore_args` values; probed to 2000000) |

## C. Time

| Id | Attack | Defence | Test |
| --- | --- | --- | --- |
| C1 | A loop of costly string built-ins (`parseInt(s, 16)` on 32 MB) reaches the next time check too late. | `Meter::work` charges each built-in for the bytes it reads. | `TimeAttackTest` C1 |
| C2 | Keys that collide in the PHP hash table make one built-in call quadratic. | Built-ins that insert keys charge steps for each key, so the time is checked inside the call. `JSON.parse` of many keys does not use `json_decode`. | `TimeAttackTest` C2 |
| C3 | One call over a long string (`Date.parse`, `localeCompare`, `RegExp.escape`, `decodeURI`) does not read the clock. | Built-ins that loop in PHP charge the meter inside the loop. Before one call that cannot stop inside, `Meter::ahead` stops the run when a low estimate passes the time limit. A date text outside rule 13.7 ends the run before the parser reads it. | `TimeAttackTest` C3, `Verify/NewBuiltinLimitsTest` |
| C4 | One regexp call does work that no PCRE limit counts. PCRE tries each start position in one call; the scan of a greedy quantifier and the reads of a lookahead or a backreference are not backtracking, and the match limit starts again at each start position. `/(?=(a*))\1[bc]/.test('a'.repeat(300000))` ran 27 to 35 s with a time limit of 10 s and ended ok. Also: `/a*[bc]/` on 300000 characters without JIT (18 s), `/(x+x+)+[yz]/` on 80000 characters (more than 40 s), `/(?:(?=a*)a)*[bc]/` on 1000000 characters (27 s). | `Pcre::search`: on a subject of more than 256 bytes after the start, each call tries a window of start positions (`\G`, a lazy skip and `\K` give the same first match as one plain call), and the clock is read between calls. The window is 50000000 divided by the bytes after the start (a power of 2, at most 32768). A window that passes the shared backtrack limit is tried again one start position at a time. A pattern with a backreference or an unbounded quantifier in a lookaround gets a lower backtrack limit on a long subject. A pattern with no quantifier is one plain call. A pattern that starts with a fixed ASCII character starts each window at the next such byte (`strpos`). | `TimeAttackTest` C4 (with and without JIT), `Semantics/RegExpWindowTest` (the same first match as node) |

## D. Output

| Id | Attack | Defence | Test |
| --- | --- | --- | --- |
| D1 | A thrown 4 MB string becomes a 4 MB error message. | `RunError::cut()`: a message is at most 4096 bytes. | `OutputAttackTest` D1 |
| D2 | 300000 empty log lines. | Each line counts its bytes plus 1 (rule 8.5). | `OutputAttackTest` D2 |

## E. Host state

| Id | Attack | Defence | Test |
| --- | --- | --- | --- |
| E1 | An array index of 2^32 - 1 or more makes PHP write a warning with a host path. | Such an index is a plain property; `HostGuard` turns any PHP warning into a fault with no path. | `HostStateAttackTest` E1 |
| E2 | A tool that runs code mode itself overwrites the saved PCRE settings of the outer run. | Each run owns its own `HostGuard` with the saved values, so nested runs restore in the right order. | `HostStateAttackTest` E2 |
| E3 | The host's C locale (`de_DE`) changes `toFixed` in the run. | The run has `LC_NUMERIC` and `LC_CTYPE` "C"; a tool call and the host after the run see the host's locale. | `HostStateAttackTest` E3 |

## F. Bridge and values

| Id | Attack | Defence | Test |
| --- | --- | --- | --- |
| F1 | A `toJSON` that returns an array or a string, so the bridge gets a list. | The check of rule 4.3 runs on the JSON text: the argument must be one JSON object. | `MinorAttackTest` F1, `BridgeDataTest` |
| F2 | A run-time RegExp with syntax that JavaScript accepts and this runtime does not translate. | JavaScript rules at run time: a catchable `SyntaxError` or the right match. | `MinorAttackTest` F2 |
| F3 | A linear pattern on a long string fails under `pcre.jit`. | When the JIT stack overflows, the match runs again without JIT. | `MinorAttackTest` F3 |
| F4 | A syntax error in a form 2 program points at the wrong place. | Positions are in the source the runner received (rule 3.7). | `MinorAttackTest` F4 |
| F5 | A program calls a PHP function by name (`'system'`, `['Class', 'method']`, a serialized object) that a tool returned. | Tool results cross as JSON text and become plain JavaScript values. A closure, a resource or an object other than `stdClass` makes `Json::encode` throw `InvalidArgumentException` from `run()` (rule 5.3). No PHP callable from program data is called. | `SafetyTest` "never calls a PHP callable that comes from program data", "never lets a PHP object, resource or closure from a tool reach the program" |
| F6 | `__proto__` pollutes a built-in prototype. | `__proto__` is a plain key in JSON, spread and `fromEntries`; a read or write of it that no own key answers is `unsupported`. | `SafetyTest` |
| F7 | A program changes a built-in to change the next run. | Each run has fresh built-ins. | `SafetyTest` "gives each run fresh built-ins" |
| F8 | A program forges the result, the error type, the tool calls or the logs (D73). | The runner takes them from its own state: the gateway counts calls, the console writes to a list the program cannot reach, the end checks read the top-level promise. | Conformance cases `harness-integrity` and `harness-integrity-ok` |
| F9 | A program catches a host fault or `RunAborted` and goes on. | A `Throwable` from the bridge that is not `ToolCallFailed` leaves `run()` at once (rule 4.8). | `BridgeDataTest` "throws a host exception from run()", "throws RunAborted from run()" |
| F10 | A program reaches the outside through an absent global (`fetch`, `require`, `process`) or code from a string (`Function`, `eval`, `.constructor`). | The globals are accessors that end the run with `unsupported`; the `Function` and `AsyncFunction` constructors refuse a string. | `UnsupportedTest` |
| F11 | The source of the runner reaches the outside world or runs PHP by name. | A source scan allows no network, file, process or `eval`-like function outside a short list. | `SafetyTest` "has no source that reaches the outside world or runs PHP by name" |
| F12 | A program writes `tools = {...}` or redefines `tools` to forge tool results. | `tools` is not writable, not enumerable and not configurable (rule 4.1): the write is a `TypeError`. | `FindingsTest` "makes tools read-only" |
| F13 | A program renames a tool function with `Object.defineProperty(f, "name", ...)` to call another tool. | The call goes by the name that the realm gave the function, not by its `name` property. | `FindingsTest` "lets a program define the name of a function and keeps the call working" |
| F14 | A `toJSON` of the result calls a tool after the program has ended. | The call is not sent or counted; it gives a promise that never settles (rule 6.3). | `FindingsTest` "serializes the result before the run ends" |
| F15 | A case-insensitive regexp gives another answer than node on a character whose case class differs in PCRE (silent wrong value). | `CaselessGuard` refuses the subject with `unsupported`. | `FindingsTest` "refuses case-insensitive matching ..." |

## Controls

`HarnessControlTest` shows that the probe sees a contained limit, a run within its time limit, and a host process that dies. It also shows that each probe child runs with a core limit of 1 byte, so a crash leaves no core (`packages/codemode/README.md`, "No core dumps").

## Open risks

- The meter does not measure the C stack. It bounds it: a JavaScript call and a step of an iterator count as one call, and at most 1100 nest. On PHP 8.3 and later `zend.max_allowed_stack_size` is a second guard; PHP 8.2 has none, so a C recursion that the call count does not see crashes PHP 8.2 (SIGSEGV). A sweep of each path where PHP recursion can grow with the program found no other one. A fiber has a C stack of 2 MB (`fiber.stack_size`), so a host that sets it lower has less room. 4096 waiting async functions use about 70 MB of PHP memory.
- A tool that uses its own fibers (an event loop library) is not tested.
- The memory cap is an estimate. A PHP built-in that allocates more than its reservation can pass the cap until the next check.
- The cost of one PCRE call is an estimate from the length of the subject (C4). A pattern with many lookarounds that each read the whole subject does more work at one start position than the estimate. With JIT, a window of start positions does not skip the run of a leading greedy quantifier, so some searches that JIT ended in milliseconds now end with the time limit (README, "Open risks").
- `setlocale` is process-wide. In a PHP build with threads (ZTS), another thread of the host can see the "C" locale while a run is active.
- `CaselessGuard` is as complete as the pair test and the fuzz behind it (README, "Strings"). A PCRE2 with other Unicode tables can have other pairs.
- A host tool that builds a deep value and stops with a fatal error inside its own code (for example `memory_limit` at 1000000 levels): PHP frees the half-built value at shutdown and can crash. The value never reaches the runner.
- `HostValue::release()` does not walk what PHP keeps outside properties: the bound values of a Closure, a Generator, an `SplObjectStorage`. A deep chain of those in a tool result can still crash PHP when it is freed.
- The attack suite covers the attacks found so far. It does not prove that no other attack exists.
