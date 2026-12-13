# Interpreter runner

`codemode/interpreter` runs a code mode program in pure PHP, in the host process. It is a tree-walking JavaScript interpreter on the `mck89/peast` parser. It needs no other process, no network and no PHP extension other than mbstring and ctype. The intl extension is optional (see "Intl and locales").

It implements contract version 1 of `packages/codemode/SPEC.md`: `CodeRunner::run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null): RunResult`.

Documentation: <https://codemode-laravel.meirdick.com/docs/>

## What it needs

- PHP 8.2 or later with `ext-mbstring` and `ext-ctype`. Tested on PHP 8.6.0 and 8.5.12 (with intl), and PHP 8.4.28, 8.3.37 and 8.2.36 in the Debian `php:*-cli` images with intl (ICU 76.1; PCRE2 10.40 on 8.2). The suite ran before on Alpine too (musl, no intl; PCRE2 10.40 on 8.2).
- `memory_limit`: see "Memory and `memory_limit`". For the default `maxMemoryBytes` (64 MB), give PHP 256M. With less, a run can stop below its cap.
- `codemode/codemode` ^0.1.1 (contract version 1) and `mck89/peast`.
- `ext-intl` is optional (see "Intl and locales").
- No other process, no binary, no network, no file.
- Limit (SPEC.md rule 12.14): PHP 8.2 and 8.3 cannot switch fibers inside a destructor, and a program with `await` needs a fiber. Any `__destruct()` counts, also one that the garbage collector or the end of the script calls. Laravel's `sync` queue driver runs each job inside one (`PendingDispatch::__destruct`).
  There `run()` throws `RunnerUnavailable(misconfigured)` before the program starts, and the log names the ways out: PHP 8.4 or later, run the program outside the destructor (for a job: a queue worker in place of `sync`), or another runner. A program without `await` runs.

## Install

```sh
composer require codemode/interpreter
```

There is no setup script. Rule 15.5 lists no script for this package: it has nothing to download, build or start. `codemode:runners` runs `return 1` on it like on any runner.

## Use

```php
use CodeMode\Interpreter\InterpreterRunnerFactory;
use CodeMode\Limits;
use CodeMode\RunInputs;

$runner = (new InterpreterRunnerFactory)->make(['driver' => 'interpreter', 'max_steps' => 10_000_000]);
$result = $runner->run($source, $bridge, new Limits(timeoutMs: 10_000), new RunInputs(nowMs: 1796083200000, seed: 1));
```

`codemode/laravel` finds the factory through `extra.laravel.codemode-runners` in `composer.json` (driver `interpreter`).

### Settings

| Key | Default | Meaning |
| --- | --- | --- |
| `driver` | `interpreter` | Must be `interpreter`. |
| `start_timeout_ms` | none | Rule 12.13: the bound of one start attempt. This runner has no start phase, so the bound never applies and no start fault (`RunnerUnavailable(unreachable)`) can occur. A value must be a positive integer. |
| `max_steps` | 10000000 | The step cap of a run (rule 8.1). Steps are a setting of this runner, not a field of `Limits`. The published config of `codemode/laravel` sets 1000000 for its `interpreter` block. |

`make()` throws `InvalidArgumentException` for an unknown key, for another driver, for a value that is not a positive integer, and for a digit string past `PHP_INT_MAX`. The message shows the value as the config gave it (`true`, `1.0`, `"-5"`).

`new InterpreterRunner(int $maxSteps = 10_000_000)` makes a runner without the factory.

## Run

1. `run()` takes `RunInputs::resolve()`: the clock and the seed of the run (section 9). `Date.now()`, `new Date()` and `Intl.DateTimeFormat().format()` give `nowMs`; the clock does not move during the run. `Math.random()` is xorshift32 from `seed` (rule 9.2), the same numbers as the reference. The time zone is UTC.
2. `SourceParser` reads the source. A source over 262144 bytes is `limit` before the parse. Form 2 (rule 3.4): after one trailing `;` and one pair of enclosing parentheses, one async arrow function or one anonymous async function expression with no parameters. Every other source is form 1, the body of an async function. A named `async function f() {}` alone is form 1 (rule 3.5). When form 1 does not parse, the parser reads the source again without the wrapper, so the error names a token of the source: a missing `}` is `SyntaxError: Unexpected end of input` at the end of the last line (rule 3.7).
3. `ProfileCheck` checks the tree before the run. A construct outside the profile gives `unsupported` with empty `logs` and 0 tool calls (rule 7.3). Strict-mode early errors are `syntax`.
4. `Interpreter` runs the program. An async function that awaits runs in a PHP `Fiber`. Promise jobs run in a queue in node's order. Before the program starts, `FiberContext` checks that PHP can switch fibers here when the program has an `await` (see "What it needs").
5. Tool calls queue on the host and run one at a time, after the job queue is empty (rule 4.6). `ToolGateway` is the only path to the bridge.
6. The run ends when the top-level promise has settled, no call is in flight and the job queue is empty (rule 6.1). The checks of rule 6.7 then run in order: an uncaught throw, the first unhandled rejection, a promise that never settles, the result checks.

`RunResult::$stats` has `steps` and `memoryPeakBytes`.

## Profile

Every program runs in strict mode (rule 3.2). `with`, legacy octal numbers and escapes, `delete` of a name and duplicate parameter names are `syntax` errors. An assignment to an undeclared name is a catchable `ReferenceError`. `this` at the top level is `undefined`.

Supported: `const`, `let`, `var`, functions and arrow functions, `async`/`await`, destructuring, spread, rest, template literals, optional chaining, `??`, labels, `try`/`catch`/`finally`. Built-ins: Array, Object, String, Number, Boolean (with wrapper objects), Math, JSON, Date, RegExp, Map, Set, WeakMap, WeakSet, Promise, the Iterator helpers, the Error types with `Error.isError`, `Intl.DateTimeFormat`, `structuredClone`, `globalThis`, `console`.

`unsupported` before the run: `class`, generators, `for await`, getters and setters in a literal, tagged templates, `new.target`, BigInt literals, `import`, `export`, `import()` and `import.meta` (message `Modules (<what>) are not available in this runtime.`), the regexp flag `v`, and in a regexp literal the PCRE-only syntax (`(*`, `(?P<`, `(?i)`, `\A`, `\z` and others). A regexp made at run time (`new RegExp(text)`) follows JavaScript rules: a pattern that is not valid JavaScript is a catchable `SyntaxError`.

`unsupported` during the run (the run ends; a catch cannot hide it): `Object.defineProperty` with a getter or setter; `Object.create` with property descriptors; `delete` of a function's `length` or `name`; `arguments`; `Symbol`, `Proxy`, `Reflect`, `BigInt()`, the typed arrays; `__proto__` reads and writes that no own key answers; a read of a member of a built-in that node has and this runtime does not.

`Object.defineProperty` keeps any mix of `writable`, `enumerable` and `configurable` on a data property, as `ValidateAndApplyPropertyDescriptor` does. `Object.getOwnPropertyDescriptor` and `getOwnPropertyDescriptors` give node's descriptors.

### Members of the built-ins

The own names of each object of `Profile::BUILTIN_MEMBERS` are node's, in node's order, with node's attributes (rule 13.4). `src/Builtins/NodeSurface.php` holds the names and the attributes; `tools/surface/build.sh` makes it from the v1 reference harness on node 26. When a realm is built, `Runtime/BuiltinSurface` deletes every other own name, adds an accessor marker for each name that this runtime does not have, and sets the order and the attributes. A read of a marker ends the run with `unsupported`; `in`, `Object.hasOwn` and `getOwnPropertyNames` give node's answer without a fault. `Date.prototype.toTemporalInstant` gives the message of the absent global `Temporal`.

### Globals

`Object.getOwnPropertyNames(globalThis)` gives node's order: `Profile::GLOBALS` (without `structuredClone` and `tools`), then `Profile::ABSENT_GLOBALS`, then `tools` and `structuredClone`. None is enumerable, so `Object.keys(globalThis)` is `[]`. `String(globalThis)` is `[object Object]`.

- An absent global (`fetch`, `setTimeout`, `process`, `require`, `crypto`, `eval`, ...) is an accessor. Any access, `typeof` included, ends the run with `unsupported` and `Profile::absentMessage()` (rule 13.5). `"fetch" in globalThis` and `Object.hasOwn(globalThis, "fetch")` give `true` without a fault, as in the reference.
- A name of `Profile::GLOBALS` that this runtime does not have (for example `Symbol`, `Proxy`, `Reflect`, `BigInt`, `Uint8Array`) is a marker with the same rule: any access ends the run with `<name> is not available in this runtime.`
- Code from a string ends the run with `unsupported` (rule 13.6): `Function("...")`, `new Function(...)`, `.constructor("...")` of any function (`Code from a string (Function)` or `(AsyncFunction)`), `eval`. `x instanceof Function` works.
- `tools` is a frozen object with a null prototype. The `tools` property of `globalThis` is not writable, not enumerable and not configurable (rule 4.1): `tools = 1` is a `TypeError`. A call of a name that is not a tool is the catchable `TypeError: tools.<name> is not a function`, not counted.
- The prototype of `globalThis` is a plain object with an own `constructor` (`Object`), whose prototype is `Object.prototype`, as in the reference.

### Strings

Strings are UTF-16, as in node (rule 13.8). `length`, indexes, `slice`, `charAt`, `charCodeAt`, `codePointAt`, `indexOf`, `split("")` and regexp indexes count UTF-16 code units. `'😀'.length` is 2; `'😀'[0]` is a lone surrogate.

The runtime keeps a string as WTF-8 (`Runtime/Utf16.php`): UTF-8 in which a lone surrogate is its own 3-byte sequence. A pair is always one 4-byte character; a join of a high and a low surrogate makes one. ASCII text takes a byte path, text with no character above U+FFFF takes an mbstring path, and other text takes a code unit list that is cached for the last string. The kind and the length of the last long string are cached, so a loop over one string does not scan it again.

`JSON.stringify` writes a lone surrogate as `\udXXX`. At the bridge, in the result, in the logs and in error messages a lone surrogate becomes U+FFFD (rule 5.6).

A regexp on a string with a lone surrogate, a regexp without the `u` flag that can match half of a character above U+FFFF (`.`, a negated class, a class range over U+D800 to U+DFFF), and an empty match before such a character without `u` give `unsupported`: PCRE works on code points.

Case-insensitive matching (`i`): PCRE and V8 put some characters in other case classes. Examples: `/ω/i` and the Ohm sign U+2126, `/ß/i` and U+1E9E, `/\W/iu` and U+017F, and on PCRE2 before 10.43 (no `(?r)`) `/s/i` and U+017F. `Runtime/CaselessGuard` holds the pairs that differ, found by a test of every pair of characters that a case mapping relates (node 26 against PCRE2 10.44 and 10.40). When a part of the pattern holds one character of a pair and not the other, a subject with the other one ends the run with `unsupported` (`Case-insensitive matching of the character U+2126 is not available in this runtime.`). Greek, German and ASCII text without these characters match as in node.

### Dates

`Date.parse` and `new Date(text)` accept the forms of `Profile::DATE_PATTERNS` (rule 13.7): ISO 8601 with 1 to 9 fraction digits, `Z`, `±HH:mm` or `±HHmm`, `T` or a space; RFC 2822 as `toUTCString` writes it; the output of `toString`. The value is node's (`DateParser`, a port of V8's parser; `"2026-02-30"` gives 2026-03-02). Any other text ends the run with `unsupported` and `new Date("<first 40 code points>"): this date text is not supported. ...`.

### Intl and locales

Locales (rule 13.9): `en-US`, `en-GB`, `en-CA` and `en`, in any case. No locale means `en-US`. Every other locale, a tag that is not valid included, ends the run with `unsupported` (`The locale "<tag>" is not available in this runtime. Use en-US, en-GB, en-CA or en.`). Each tag of a list is checked, also in `supportedLocalesOf`.

- `Intl.DateTimeFormat` (`format`, `formatToParts`, `resolvedOptions`, `supportedLocalesOf`) and `Date.prototype.toLocaleString`, `toLocaleDateString` and `toLocaleTimeString` are pure PHP. They do not need intl. The patterns, the 597 zone ids of node 26 and the offsets and zone names from 1970 to 2099 come from data made from node 26 (ICU 78.3, CLDR 48, tz 2026e): `LocaleDateFormatData`, `LocaleDateFormatResolved`, `LocaleZoneData` (`tools/intl/build.sh`). PHP's tz data is not used.
- `unsupported`, never another text: a zone with rules before 1970 or from 2100, a date outside the years 1 to 9999, `era`, `dayPeriod`, generic zone names, another calendar or numbering system, odd option sets (`year` and `day` without `month`, ...), `formatRange`, `Intl.NumberFormat`, `Intl.Collator` and the other `Intl` members.
- `Number.prototype.toLocaleString`: decimal, percent and currency style, fraction, significant and integer digits, `useGrouping`, in pure PHP. `notation: "compact"` needs intl and PHP 8.5 or later (`NumberFormatter::DECIMAL_COMPACT_SHORT`). On PHP 8.2 to 8.4 it is `unsupported`, also with intl: intl there has no compact form, and a decimal text (`1,234,567` for node's `1.2M`) would be another value.
- `localeCompare` with no options on printable ASCII (U+0020 to U+007E) is pure PHP (`AsciiCollation`) and gives node's order. Other text and options need intl; without intl they are `unsupported`.
- `normalize` of ASCII text works without intl. Other text needs intl.

With intl the runner answers more; without intl those calls are `unsupported`. It never gives two different values on two hosts.

### Logs

`console` has `log`, `info`, `warn`, `error` and `debug` (rule 10.1). One line per call, the arguments joined with one space: a string as it is; a number or boolean as `String(v)`; `undefined`; a function as `[Function]`; an Error as its text (rule 7.6); another value as `JSON.stringify(v)`, else `String(v)`, else the `Object.prototype.toString` text. A console call never throws.

### Errors

Messages carry no position and no advice (rule 7.7). The position is in `RunError::$line` and `$column`: of the `syntax` error, or of the `new` expression that made a thrown Error, as in V8. An uncaught throw of an Error gives its text (`TypeError: x`); of another value, `Uncaught <JSON>`. An unhandled rejection gives `Unhandled rejection: <text>`. A tool error that the program does not catch has the type `tool` and the tool's message.

A stack overflow is a catchable `RangeError: Maximum call stack size exceeded`; uncaught, it is `limit` with `Engine limit exceeded: RangeError: ...` (rule 7.4). `new Array(-1)` and too long strings give the same. `JSON.stringify` deeper than 1000 levels and `JSON.parse` deeper than 4096 levels throw the same stack overflow error (rule 1.5: the depth is not compared).

### Math and sort

`Math` gives V8's doubles (rule 13.11). `Builtins/Fdlibm.php` is a line-by-line port of V8's `src/base/ieee754.cc` (fdlibm): `sin`, `cos`, `tan`, `asin`, `acos`, `atan`, `atan2`, `sinh`, `cosh`, `tanh`, `asinh`, `acosh`, `atanh`, `exp`, `expm1`, `log`, `log1p`, `log2`, `log10`, `cbrt`, and `hypot` as in V8's `math.tq`. `Math.pow` and `**` use the C library `pow`, as V8 does on Linux, with V8's cases for the exponents 2 and 0.5. `Number.prototype.toString(radix)` is V8's `DoubleToRadixCString`.

`Array.prototype.sort` and `toSorted` are a port of V8 14.6's TimSort (`Builtins/TimSort.php`), galloping included (rule 13.10). `sort` of fewer than 8 values runs the binary insertion sort directly, as V8 does. A comparator that is not consistent gives node's order and node's number of calls.

A `Throwable` from the bridge that is not `ToolCallFailed` (a `RunAborted` too) leaves `run()` as it is. The program cannot catch it. A tool result that is not JSON data (`NAN`, `INF`, a closure, a resource, an object other than `stdClass`) makes `Json::encode` throw `InvalidArgumentException` (rule 5.3); it leaves `run()` the same way. The program sees the whole message of a tool error (rule 4.5).

The result is serialized before the run ends (rule 6.3). A `toJSON` of the result can log, and its lines are kept; a tool call from it is not sent or counted and gives a promise that never settles. A stack overflow in it is `limit`.

## Limits

| Limit | Value |
| --- | --- |
| `timeoutMs` | From `Limits`. Checked every 128 steps, after each 256 KB of string or JSON work, during the parse, and after each tool call. A tool call is not cut. |
| `maxToolCalls` | From `Limits`. Call number `maxToolCalls + 1` stops the program; the calls already queued run, then the run ends with `limit` (rule 8.4). |
| `maxOutputBytes` | From `Limits`. The result JSON plus each log line plus 1 byte per line (rule 8.5). |
| `maxMemoryBytes` | From `Limits`, by `memory_get_usage()`. When PHP's `memory_limit` leaves less room, the cap is `memory_limit` minus the memory in use (`memory_get_usage()`, not the blocks that PHP keeps) minus 24 MB, so the host process does not die (rule 8.6). The run also ends with `limit` when the memory that PHP took from the system (`memory_get_usage(true)`) comes within 16 MB of `memory_limit`. The message names the cap in use. See "Memory and `memory_limit`". |
| Steps | `max_steps`, default 10000000. One step per node and one per item of a built-in loop. A string made in one copy (`repeat`, `padStart`, `padEnd`) counts as memory and work, not as steps. A built-in reserves the memory of a new list before it counts its steps, so a list that is too big gives the memory limit. The estimate is 32 bytes for each item of a list and 64 for an item of a hash or an object property; PHP uses about 21 bytes for a list item. A built-in loop over a large list can still reach the step limit before the memory limit: `new Array(1e6).join('x')` is 1000000 steps. |
| String length | 536870888 code units, as V8. `repeat`, `padStart` and `padEnd` past it throw `RangeError: Invalid string length` (rule 7.4). |
| Call depth | 1100 frames: at least 1000 nested plain calls and 500 nested async calls (rule 8.7). Each step of an iterator counts as a call too, so a chain of more than about 1100 iterator helpers that the program reads is the same `RangeError`. |
| Source | 262144 bytes; expression and block nesting 1000 levels. |
| Waiting async functions | 4096 at one time. |
| JSON depth | 500 at the bridge, in the result and in a log line (rule 5.5). `JSON.stringify` deeper than 1000 levels and `JSON.parse` deeper than 4096 levels are a stack overflow (rule 7.4). |
| PCRE | Backtrack limit 1000000 and recursion limit 10000 for the run. A pass is `limit` with `Engine limit exceeded: the regular expression /.../ passed the backtracking cap of this runtime (1000000 steps).` (rule 8.8). The frames of one match are capped at half of the memory that the run has left (at least 2 MB): `passed the memory cap of this runtime for one match (<n> KiB)`. On a subject of more than 256 bytes after the start, one PCRE call tries only a window of start positions, and the clock is read between calls (`Runtime/Pcre`). A pattern with a backreference, or with an unbounded quantifier in a lookaround, gets a lower backtrack limit on a long subject: 50000000 divided by the bytes after the start, rounded down to a power of 2, at least 16 (for example 32 steps on 1 MB). |

A `limit` or `unsupported` error ends the run. The program cannot catch it, and no later call or log line leaves the run (rule 7.3).

What the runner cannot enforce:

- It runs in the host process. A PHP fatal error of the host (a segfault in an extension, `memory_limit` passed by the host) also ends the run, and no `RunResult` comes back.
- The memory cap is an estimate from `memory_get_usage()` at checks. A built-in that allocates more than it reserved can pass the cap until the next check. The 24 MB and 16 MB of room below `memory_limit` are for that.
- The time limit is checked at steps, after string and JSON work, during the parse and after each tool call. One long PHP call between checks (an ICU call, one PCRE call) runs to its end first. A PCRE call is kept small: about 50000000 character steps on a long subject (see the PCRE row). A tool call is not cut.
- The C stack is not measured. The call depth cap bounds it: a JavaScript call and a step of an iterator count as one call. PHP 8.3 and later also stop at `zend.max_allowed_stack_size` (a `limit` here). PHP 8.2 has no such check: a C recursion that the call count does not see crashes PHP 8.2 with SIGSEGV. A sweep on PHP 8.2 ran each path where PHP recursion in C can grow with the program (callbacks of built-ins, iterator helpers, promises, fibers, destructors, the free of a nested value) at 5000, 50000 and 500000 levels; none crashes. An async function runs in a fiber, with a C stack of `fiber.stack_size` (2 MB by default); do not set it lower.

## Memory and `memory_limit`

The interpreter runs in the host process, so the program and the host share PHP's `memory_limit`. Rule 8.6: a run ends with `limit`, and the host lives. A user of this runner must know:

- The cap of a run is the lower of `maxMemoryBytes` and `memory_limit` minus the memory in use minus 24 MB. A worker that already uses 80 MB of `memory_limit = 128M` gets about 24 MB.
- PHP checks `memory_limit` against the memory that it took from the system, not against the memory in use. The two can differ by a factor of 2: each string of 1 to 2 MB takes a full 2 MB chunk. So the run also ends when that memory comes within 16 MB of `memory_limit`. Then the run stops below its cap, and the message names the memory that it had.
- Thus give the host room: `memory_limit` at least the memory in use plus 2 × `maxMemoryBytes` plus 40 MB. For the default `maxMemoryBytes` of 64 MB, 256M. Measured with a host that uses about 2 MB: at 128M (the default of PHP and of the official images) a program of 1 MB strings stops at 60 MB of its 64 MB; at 64M, at 26 MB. A host that uses more memory leaves less.
- `memory_limit = -1`: only `maxMemoryBytes` caps the run, and the memory of the machine is the only bound of the host.
- The test suite sets `memory_limit` to 1G in `phpunit.xml`: some tests give a run 512 MB.

## Safety

Each rule holds by construction. `ATTACKS.md` lists the attacks and the tests.

1. The program reaches the host only through `ToolGateway` and the `ToolBridge`. No PHP callable that comes from program data is called.
2. Arguments go to the bridge as `Json::decodeArguments()` of the JSON text; results come back through `Json::encode()`. No PHP object, closure or resource crosses.
3. Every node and every item of a built-in loop counts at one place: `Meter::step`, `steps`, `work`.
4. A large allocation reserves memory first: `Meter::reserve` and `grow`.
5. The parse has a size cap, a depth cap and the time limit.
6. `HostGuard` sets the PCRE limits, an error handler that turns a PHP warning into a fault, and `LC_NUMERIC` and `LC_CTYPE` "C" for the run, and gives the host its values back for each tool call and after the run.
7. Each run has fresh built-ins. The result, the error type, the message, the tool calls and the logs come from runner state that the program cannot reach (D73).

## Measured numbers

PHP 8.6 CLI, OPcache off, one laptop core, 2026-12-12. Method: `hrtime` around `run()`, n = 500 runs after 20 warm-up runs in one process, with `FakeBridge`.

| Run | Median | p95 |
| --- | --- | --- |
| `return 1;` | 0.75 ms | 0.77 ms |
| 10 sequential tool calls | 1.51 ms | 1.62 ms |

A realm (the built-ins of one run) takes about 0.47 ms of that. The node member surface (rule 13.4) costs about 0.1 ms of it; the first realm of a process costs more, because it makes the plan that later realms copy.

Corpus of the project (830 model-written and hand-written programs, n = 830): `durationMs` median 4.7 ms, p95 22.7 ms. That includes the bridge to a node server with fake tools.

## Open risks

- The runner is in the host process. A crash of PHP or of an extension ends the host request too.
- The memory cap is an estimate between checks, and the C stack of each fiber is not metered.
- One PHP call between time checks (an ICU call, one PCRE call) runs to its end before the time limit acts. The size of a PCRE call is an estimate from the length of the subject. A pattern that does more work at one start position than the estimate (many lookarounds that each read the subject) can pass it.
- A window of start positions loses PCRE's own start search (the first character, the required character). A pattern that starts with a fixed ASCII character jumps to it with `strpos`. Other patterns with a quantifier are slower on a long subject: `/\d+x/` on 1 MB with no match takes about 40 ms, not 1.7 ms.
- With PCRE JIT, a plain call skips the start positions inside the run of a leading greedy quantifier: `/a*[bc]/.test('a'.repeat(200000))` ends in 0.1 ms. A window of start positions has no such skip, so this search now takes about 6 s, and at 300000 characters it ends with the time limit. Without JIT (the PCRE interpreter), the plain call was as slow.
- `Math.pow` uses the C library `pow()` of the PHP build. It matches node on this machine (30000 random cases). On musl (PHP 8.2 Alpine) `Math.pow(9, 17)` differs from node in the last bit.
- `CaselessGuard` covers the case pairs that a test of PCRE2 10.44 and 10.40 found. Another PCRE2 version can have other pairs.
- The interpreter is slow on computation: about 440000 simple loop iterations a second. A program that node runs in time can pass `timeoutMs` here.

`ATTACKS.md` has the details.

## Tests

```sh
cd packages/interpreter
composer install
vendor/bin/pest                    # all suites: Conformance (175 cases, and each again inside a destructor), Unit, Feature, Semantics, Verify, Attack
vendor/bin/pest --testsuite=Semantics   # node parity; each expected value comes from node 26 or the reference
/usr/bin/php -n vendor/bin/pest   # without intl
```

`phpunit.xml` sets `memory_limit` to 1G. With intl, one of the two compact notation tests is skipped: the `1.2M` test before PHP 8.5, the `unsupported` test on PHP 8.5 and later. Without intl, 5 Semantics tests are skipped: both compact notation tests and 3 tests of accented `localeCompare`. On a host with no locale that writes a decimal comma (the Debian `php:*-cli` images), 2 more tests are skipped.

`tools/intl/` makes the Intl data and the node fixtures again (`tools/intl/build.sh`, node 26). `tools/surface/build.sh` makes `NodeSurface.php`.
