<?php

declare(strict_types=1);

/*
 * Programs whose result must equal the result in node. The expected JSON
 * is in expected.json, made by generate.php with node and TZ=UTC. Each
 * program is the body of an async function (source form 1).
 */

return [
    // typeof and truthiness
    'typeof' => 'return [typeof null, typeof undefined, typeof 1, typeof 1.5, typeof "a", typeof {}, typeof [], typeof (() => 1), typeof NaN, typeof notDeclared, typeof Math, typeof Promise.resolve()];',
    'truthiness' => 'return [0, -0, NaN, "", "0", " ", null, undefined, [], {}, "false", 0.1].map(v => !!v);',
    'logical-operators' => 'return [0 || "a", "" && "b", null ?? "c", 0 ?? "d", false || null || 0, 1 && 2 && 3];',

    // equality
    'loose-equality' => 'return [1 == "1", 0 == "", null == undefined, null == 0, undefined == 0, NaN == NaN, [1] == 1, "1,2" == [1,2], true == 1, false == "0", "" == 0, " \t\n" == 0, [] == ![], ({}) == "[object Object]"];',
    'strict-equality' => 'return [1 === 1.0, "1" === 1, null === undefined, NaN === NaN, 0 === -0, [] === [], Object.is(0, -0), Object.is(NaN, NaN)];',

    // numbers
    'number-to-string' => 'return [5, 5.0, 0.1 + 0.2, 1e21, 1e-7, 123e-20, -0, 2 ** 53, 1 / 3, 1e15, 123456789012345680000, 0.000001, 1.7976931348623157e308, 5e-324, 100 / 3].map(String).concat([String(NaN), String(Infinity), String(-Infinity)]);',
    'integer-and-float' => 'return [10 / 2, 7 / 2, 2 ** 53 + 1, 9007199254740993, 0.1 * 3, 4.35 * 100, 7 % -3, -7 % 3, 5.5 % 2, 2 ** -1, 2 ** 0.5, (-8) ** (1 / 3), 1 / 0, -1 / 0, 0 / 0];',
    'number-methods' => 'return [(1.005).toFixed(2), (2.5).toFixed(0), (1.45).toFixed(1), (-1.5).toFixed(0), (0.5).toFixed(0), (1.255).toFixed(2), (8.345).toFixed(2), (0.125).toFixed(2), (-0.0001).toFixed(2), (1e21).toFixed(2), (123.456).toPrecision(4), (0.00001234).toPrecision(2), (123456).toPrecision(2), (255).toString(16), (255).toString(2), (-7.5).toString(2), (25).toString(36), (1.5).toExponential(2), (12345).toExponential()];',
    'number-statics' => 'return [Number.isInteger(5.0), Number.isInteger("5"), Number.isSafeInteger(2 ** 53), Number.isFinite("1"), isFinite("1"), Number.isNaN("x"), isNaN("x"), Number.MAX_SAFE_INTEGER, Number.EPSILON, Number.parseFloat("1.5e3")];',
    'parse-number' => 'return [parseInt("42px"), parseInt("0x1F"), parseInt("  -12.9"), parseInt("z", 36), parseInt("101", 2), parseFloat("3.14abc"), parseFloat(".5"), Number(""), Number(" 12 "), Number("1e3"), Number("0b101"), Number("0x10"), Number(null), Number([5]), Number(true), +[], +{}].map(n => Number.isNaN(n) ? "NaN" : n);',
    'math' => 'return [Math.round(2.5), Math.round(-2.5), Math.round(-0.4), Math.round(0.49999999999999994), Math.max(), Math.min(1, NaN), Math.max(3, 7, 2), Math.trunc(-4.7), Math.sign(-3), Math.abs(-5.5), Math.floor(-0.5), Math.ceil(0.2), Math.cbrt(27), Math.hypot(3, 4), Math.log10(1000), Math.log2(8), Math.sqrt(2), Math.PI, Math.E, Math.pow(2, 10), Math.atan2(1, 1)].map(n => Number.isNaN(n) ? "NaN" : n);',
    'locale-number' => 'return [(1234567.891).toLocaleString(), (1234567.891).toLocaleString("en-US", { maximumFractionDigits: 1 }), (0.256).toLocaleString("en-US", { style: "percent" }), (1234.5).toLocaleString("en-US", { style: "currency", currency: "USD" }), (5).toLocaleString("en-US", { minimumFractionDigits: 2 }), (-1234.5).toLocaleString()];',
    'bitwise' => 'return [5 & 3, 5 | 3, 5 ^ 3, ~5, 1 << 31, -7 >> 1, -7 >>> 28, 2 ** 32 | 0, 1.9 | 0, -1.9 | 0];',

    // string coercion
    'plus-coercion' => 'return ["" + 1 + 2, 1 + 2 + "", 1 + "2" - 1, "3" * "4", [] + [], [] + {}, ({}) + "x", [1, [2, 3]] + "", true + 1, null + 1, String(undefined + 1), "b" + "a" + +"a" + "a"];',
    'template-coercion' => 'const o = { toString() { return "custom"; } }; const v = { valueOf() { return 42; } }; return [`${null}-${undefined}-${[1, 2]}-${{}}`, `${o}`, o + "", `${v}`, v + 1, v * 2, `${-0}`, `${1e21}`, `${0.1 + 0.2}`];',
    'comparison' => 'return [1 < 2 < 3, 3 > 2 > 1, "a" < "b", "B" < "a", "10" < "9", 10 < 9, "10" < 9, null >= 0, undefined >= 0, NaN <= NaN, [2] > 1];',
    'undefined-vs-null' => 'const o = { a: null }; return [o.a, o.b, o.a === null, o.b === undefined, o.a == o.b, JSON.stringify({ a: null, b: undefined }), [null, undefined].map(String), typeof o.a, typeof o.b, void 0, null ?? "n", undefined ?? "u"];',

    // objects and arrays
    'property-order' => 'const o = { b: 1, 2: "two", a: 2, 1: "one", "-1": "neg", "01": "zero-one", 1.5: "float" }; o.z = 0; o[0] = "zero"; return [Object.keys(o), JSON.stringify(o)];',
    'array-holes' => 'const a = [1, , 3]; a[6] = 7; const r = []; a.forEach((v, i) => r.push(i)); return [a.length, a, a.map(x => x * 2), Object.keys(a), r, a.indexOf(undefined), a.includes(undefined), String(a), a.filter(() => true).length];',
    'array-length' => 'const a = [1, 2, 3]; a.length = 1; const b = []; b[2] = "x"; const c = [1, 2]; c.length = 4; return [a, b, b.length, c, c.length, [].concat([1], 2, [[3]])];',
    'sort-default' => 'return [[10, 9, 1, 2, 100, -1].sort(), ["b", undefined, "a", "C", "B"].sort(), [true, false, null, "z", 1].sort(), [3, 20, 100].sort()];',
    'sort-comparator-stable' => 'const rows = [{ n: 1, k: "a" }, { n: 0, k: "b" }, { n: 1, k: "c" }, { n: 0, k: "d" }, { n: 1, k: "e" }]; const many = Array.from({ length: 100 }, (_, i) => ({ g: i % 3, i })); return [rows.sort((x, y) => x.n - y.n).map(x => x.k), many.sort((a, b) => a.g - b.g).slice(30, 36).map(x => x.i), [3, 1, 2].sort((a, b) => b - a), ["B", "a", "C"].sort((a, b) => a.localeCompare(b))];',
    'array-methods' => 'const arr = [5, 1, 4]; return [arr.at(-1), arr.with(0, 9), arr.toSorted(), arr.toReversed(), arr, arr.findLast(x => x > 1), arr.findLastIndex(x => x > 10), [1, [2, [3, [4]]]].flat(), [1, [2, [3, [4]]]].flat(Infinity), [[1, 2], [3]].flatMap(x => x), Array.from({ length: 3 }, (_, i) => i * i), Array.of(7, 8), new Array(3).fill(0), [1, 2, 3, 4, 5].slice(1, -1), [1, 2, 3, 4, 5].splice(1, 2), [1, 2, 3].includes(NaN), [NaN].includes(NaN), [NaN].indexOf(NaN)];',
    'array-mutation' => 'const a = [1, 2, 3, 4, 5]; const removed = a.splice(1, 2, "x", "y", "z"); a.unshift(0); const first = a.shift(); const popped = a.pop(); return [a, removed, first, popped, a.push(9, 10), a.reverse(), a.lastIndexOf("x"), a.join("-"), a.toSpliced(0, 1)];',
    'array-iteration' => 'const a = [1, 2, 3, 4]; return [a.reduce((s, v) => s + v, 0), a.reduceRight((acc, v) => acc + v, ""), a.reduce((s, v) => s + v), a.every(v => v > 0), a.some(v => v > 3), a.find(v => v > 2), a.findIndex(v => v > 2), a.filter((x, i) => i % 2 === 0), [...a.keys()], [...a.entries()], [...a.values()]];',
    'object-statics' => 'const grouped = Object.groupBy([1, 2, 3, 4, 5], n => n % 2 ? "odd" : "even"); return [grouped, Object.entries({ x: 1, y: [2] }), Object.fromEntries([["a", 1], ["b", 2]]), Object.assign({ a: 1 }, { b: 2 }, null, { a: 3 }), Object.values("hi"), Object.keys([4, 5]), Object.hasOwn({ a: 1 }, "a"), ({ a: 1 }).hasOwnProperty("b"), Object.prototype.toString.call([]), Object.prototype.toString.call(null), String({})];',
    'prototype-chain' => 'const o = { a: 1 }; const p = Object.create(o); p.b = 2; const keys = []; for (const k in p) keys.push(k); return [keys, Object.keys(p), "a" in p, p.hasOwnProperty("a"), Object.getPrototypeOf(p) === o, Object.create(null).toString === undefined];',
    'spread-and-rest' => 'const { a, b: { c = 5 } = {}, ...rest } = { a: 1, d: 4, e: 5 }; const [x, , y = 9, ...zs] = [1, 2, undefined, 4, 5]; let p = 1, q = 2; [p, q] = [q, p]; return { a, c, rest, x, y, zs, p, q, s: [..."abc"], m: Math.max(...[1, 5, 3]), o: { ...[1, 2], ..."hi", ...null } };',
    'computed-keys' => 'const key = "dyn"; return { [key + "1"]: 1, [`${key}2`]: 2, 3: "three", "quoted-key": 4, [1 + 1]: "two" };',

    // JSON
    'json-stringify' => 'return [JSON.stringify({ a: undefined, b: () => 1, c: [undefined, () => 1, NaN, Infinity], d: new Date(0), e: "x\u2028\"\n\t\u0001" }), JSON.stringify([1, { a: [2, {}] }, []], null, 2), JSON.stringify({ a: 1, b: [1, 2] }, null, "--"), JSON.stringify("x"), JSON.stringify(undefined) === undefined, JSON.stringify(() => 1) === undefined, JSON.stringify({ a: 1, b: 2, c: 3 }, ["a", "c"]), JSON.stringify({ a: 1, b: "x" }, (k, v) => typeof v === "number" ? v * 10 : v), JSON.stringify({ toJSON() { return { t: 1 }; } }), JSON.stringify(new Map([[1, 2]])), JSON.stringify([new Error("e")]), JSON.stringify({ n: -0, big: 1e21 }), JSON.stringify([], null, 2), JSON.stringify({}, null, 2), JSON.stringify({ a: [] }, null, 20)];',
    'json-parse' => 'return [JSON.parse("{\"b\":1,\"a\":[1,2,{\"c\":null}],\"2\":3}"), JSON.parse("\"\\u00e9\""), JSON.parse("[1.5, 1e3, true]"), JSON.parse("{\"a\":1,\"b\":{\"c\":2}}", (k, v) => typeof v === "number" ? v + 1 : v), JSON.parse(" 7 ")];',
    'json-parse-error' => 'try { JSON.parse("{bad"); } catch (e) { return [e.name, e instanceof SyntaxError, e instanceof Error]; }',

    // strings
    'string-basics' => 'const s = "héllo wörld"; return [s.length, s[1], s.toUpperCase(), s.slice(-5), s.indexOf("w"), s.split(" "), s.at(-1), s.charAt(1), s.charCodeAt(1), s.codePointAt(1), s.padStart(14, "*"), s.padEnd(13, "ab"), s.replace("l", "L"), s.replaceAll("l", "L"), s.lastIndexOf("o"), s.substring(4, 1), s.substr(-3, 2)];',
    'string-methods' => 'const str = "The Quick Brown"; return [str.toLowerCase().split(" ").map(w => w[0].toUpperCase() + w.slice(1)).join(" "), str.startsWith("The"), str.startsWith("Quick", 4), str.endsWith("own"), str.endsWith("Quick", 9), str.includes("Quick"), "  x  ".trim() + "|", "  x  ".trimStart() + "|", "  x  ".trimEnd() + "|", "ab".repeat(3), "a,b,,c".split(",", 2), "abc".split(""), "".split(","), "x".concat(1, 2), String.fromCharCode(72, 105), String.fromCodePoint(233), "abc".at(5), "abc"[5]];',
    'string-compare' => 'return ["a".localeCompare("b"), "b".localeCompare("a"), "a".localeCompare("a"), "a".localeCompare("A"), "item10".localeCompare("item9", undefined, { numeric: true }), "é".normalize("NFD").length, ["b", "a", "C"].sort((x, y) => x.localeCompare(y))];',
    'string-escapes' => 'return ["a\tb", "q\"q", "back\\\\slash", "\u00e9\u{00e8}".length, "line1\nline2".split("\n"), `multi\nline ${1 + 1} \${escaped}`];',

    // regular expressions
    'regexp-match' => 'return ["a1b22c333".match(/\d+/g), "a1b22c333".match(/(\d)(\d)?/).slice(), "x".match(/y/), "aaa".replace(/a/g, (m, i) => i), "John Smith".replace(/(\w+)\s(\w+)/, "$2, $1"), "a-b_c".split(/[-_]/), /^[a-z]+$/i.test("HeLLo"), "x1y2".search(/\d/), [..."a1b2".matchAll(/[a-z](\d)/g)].map(m => [m[0], m[1], m.index])];',
    'regexp-groups' => 'const re = /(?<year>\d{4})-(?<month>\d{2})/; const m = "2024-05".match(re); return [m.groups.year, m.groups.month, m.index, "2024-05".replace(re, "$<month>/$<year>"), re.source, re.flags, String(/x\/y/gi), "x".replace(/(y)?x/, "[$1]"), "abc".replace(/b/, "$&$&"), "abc".replace(/b/, "$`|$\'")];',
    'regexp-flags' => 'return [/\bfoo\b/.test("a foo b"), /^\s+$/.test("\u00a0 "), /a.c/.test("a\nc"), /a.c/s.test("a\nc"), /^b/m.test("a\nb"), /x$/.test("x\n"), /é/i.test("É"), /(?<=\$)\d+/.exec("cost $45")[0], /\d+(?!px)/.exec("12px 34em")[0], "A1b2".replace(/[a-z]/gi, c => c === c.toUpperCase() ? c.toLowerCase() : c.toUpperCase())];',
    'regexp-exec-loop' => 'const re = /o/g; const out = []; let m; while ((m = re.exec("foo boo")) !== null) out.push(m.index + ":" + re.lastIndex); return out;',
    'regexp-split' => 'return ["a,b".split(/(,)/), "test".split(/(?:)/), "one  two".split(/\s+/), "abc".split(undefined), "a1b2c3".split(/\d/, 2), "".split(/x/)];',
    'regexp-constructor' => 'const r = new RegExp("a+", "g"); let err; try { new RegExp("["); } catch (e) { err = e.name; } return [r.flags, r.global, "caaab".match(r), err, new RegExp(/x/g).flags, "a.b".replace(new RegExp("\\.", "g"), "-")];',

    // scoping and functions
    'closures-capture-variables' => 'let x = 1; const f = () => x; x = 2; function counter() { let c = 0; return { inc: () => ++c, get: () => c }; } const a = counter(), b = counter(); a.inc(); a.inc(); b.inc(); return [f(), a.get(), b.get()];',
    'loop-bindings' => 'const lets = []; for (let i = 0; i < 3; i++) lets.push(() => i); const vars = []; for (var j = 0; j < 3; j++) vars.push(() => j); const ofs = []; for (const v of ["a", "b"]) ofs.push(() => v); return [lets.map(f => f()), vars.map(f => f()), ofs.map(f => f())];',
    'block-scope' => 'const r = []; let v = "outer"; { let v = "inner"; r.push(v); } r.push(v); if (true) { const v = "if"; r.push(v); } try { tdz; let tdz = 1; } catch (e) { r.push(e.name); } return r;',
    'hoisting' => 'const r = [hoisted(), typeof later]; function hoisted() { return "ok"; } var later = 1; function f() { return typeof h; var h = 1; } r.push(f()); { r.push(inBlock()); function inBlock() { return "block"; } } return r;',
    'functions' => 'function f(a, b = a + 1, ...rest) { return [a, b, rest]; } const named = function inner() { return typeof inner; }; const arrow = () => {}; const obj = { method() { return this.v; }, v: 7 }; return [f(1), f(1, 5, 6, 7), f.length, named(), named.name, arrow.name, obj.method(), obj.method.name];',
    'call-apply-bind' => 'function greet(greeting, mark) { return greeting + ", " + this.name + mark; } const p = { name: "Ada" }; const bound = greet.bind(p, "Hi"); return [greet.call(p, "Hello", "!"), greet.apply(p, ["Hey", "?"]), bound("."), bound.name];',
    'constructor-function' => 'function Point(x, y) { this.x = x; this.y = y; } Point.prototype.sum = function () { return this.x + this.y; }; const p = new Point(1, 2); return [p.sum(), p instanceof Point, Object.keys(p), p.constructor === Point];',
    'object-this' => 'const o = { n: 0, inc() { this.n++; return this; } }; o.inc().inc(); return o.n;',
    'assignment-operators' => 'let a = null; a ??= 5; let b = 0; b ||= 7; let c = 1; c &&= 9; const obj = {}; obj.x ??= []; obj.x.push(1); let n = 2; n += 5; n -= 2; n *= 3; n /= 2; n %= 4; n **= 2; let s = "a"; s += 1; let i = 0; const post = i++; const pre = ++i; return [a, b, c, obj, n, s, post, pre, i];',
    'optional-chaining' => 'const user = { profile: null, list: [1], fn: () => "called" }; return [user?.profile?.name, user.missing?.(), user.profile ?? "none", user.list?.[0], user.nope?.[0], user.fn?.(), typeof user?.missing?.deep, (null)?.x];',
    'control-flow' => 'const r = []; let i = 0; do { i++; if (i === 2) continue; if (i > 4) break; r.push(i); } while (true); switch (3) { case 1: r.push("one"); case 3: r.push("three"); case 4: r.push("four"); break; default: r.push("def"); } switch ("x") { default: r.push("d"); case "y": r.push("y"); } for (const k in { a: 1, b: 2 }) r.push(k); for (const ch of "hé") r.push(ch); let w = 0; while (w < 3) w++; return [r, w, 1 ? "t" : "f", (1, 2, 3)];',
    'delete-and-in' => 'const o = { a: 1, b: 2 }; delete o.a; const arr = [1, 2, 3]; delete arr[1]; return [o, "a" in o, "b" in o, arr, arr.length, 1 in arr, 0 in arr, "length" in arr];',

    // errors
    'errors' => 'const e = new TypeError("bad"); const c = new Error("outer", { cause: new Error("inner") }); return [e.name, e.message, e instanceof TypeError, e instanceof Error, e instanceof RangeError, String(e), Object.prototype.toString.call(e), c.cause.message, Object.keys(c), JSON.stringify(c), e.stack.split("\n")[0]];',
    'runtime-errors' => 'const r = []; try { null.x; } catch (e) { r.push(e.name, e instanceof TypeError); } try { notDefined; } catch (e) { r.push(e.name); } try { const c = 1; c = 2; } catch (e) { r.push(e.name); } try { [].reduce((a, b) => a); } catch (e) { r.push(e.name); } try { (void 0)(); } catch (e) { r.push(e.name); } try { new Array(-1); } catch (e) { r.push(e.name); } try { "x".repeat(-1); } catch (e) { r.push(e.name); } try { decodeURIComponent("%"); } catch (e) { r.push(e.name); } return r;',
    'throw-values' => 'const r = []; try { throw { code: 42 }; } catch ({ code }) { r.push(code); } try { throw "str"; } catch (e) { r.push(e); } try { try { throw new Error("inner"); } finally { r.push("finally"); } } catch (e) { r.push(e.message); } return r;',
    'finally' => 'const log = []; function f() { try { return "try"; } finally { log.push("f-finally"); } } function g() { try { throw new Error("x"); } catch (e) { return "caught " + e.message; } finally { log.push("g-finally"); } } function h() { try { return 1; } finally { return 2; } } function k() { for (let i = 0; i < 3; i++) { try { if (i === 1) break; } finally { log.push("k" + i); } } return "k"; } function m() { try { throw new Error("lost"); } finally { return "finally wins"; } } return [f(), g(), h(), k(), m(), log];',

    // collections
    'map' => 'const m = new Map([[1, "a"], ["1", "b"], [NaN, "n"]]); m.set(NaN, "n2").set(-0, "zero"); const seen = []; m.forEach((v, k) => seen.push(String(k))); return [m.size, m.get(1), m.get("1"), m.get(NaN), m.get(0), [...m.keys()].map(String), Array.from(m.values()), m.has("1"), m.delete("1"), m.size, seen, Object.fromEntries(new Map([["a", 1]])), [...new Map([["x", 1]])]];',
    'set' => 'const s = new Set([3, 1, 3, 2, 1]); const out = []; s.forEach(v => out.push(v)); return [s.size, [...s], out, s.has(2), s.delete(2), [...s], [...new Set("aabbc")].join(""), [...new Set([1, 2]).union(new Set([3]))], [...new Set([1, 2, 3]).intersection(new Set([2, 3, 4]))], [...new Set([1, 2, 3]).difference(new Set([2]))], new Set([1]).isSubsetOf(new Set([1, 2]))];',
    'map-groupby' => 'const mg = Map.groupBy(["apple", "avocado", "banana"], s => s[0]); return [...mg.entries()];',
    'iterators' => 'const arr = [3, 1, 2]; const it = arr.entries(); const first = it.next(); const m = new Map([["a", 1]]); const mi = m.keys(); return [first.value, first.done, [...it], mi.next(), mi.next(), Array.from(new Set([1, 1, 2])), Array.from(new Map([[1, "a"]])), Array.from("abc", c => c.toUpperCase())];',

    // dates (the runtime time zone is UTC; TZ=UTC in node)
    'date-basics' => 'const d = new Date("2024-01-31T10:20:30.456Z"); return [d.getTime(), d.toISOString(), d.getUTCDay(), d.getMonth(), d.getDate(), d.getHours(), d.getMilliseconds(), JSON.stringify(d), new Date(2024, 1, 29).toISOString(), Date.UTC(2020, 11, 31, 23, 59), new Date(d.getTime() + 86400000).toISOString(), d.valueOf() === +d, typeof Date.now()];',
    'date-setters' => 'const d = new Date("2024-01-31T00:00:00Z"); d.setMonth(d.getMonth() + 1); const e = new Date("2024-03-01"); e.setDate(e.getDate() - 1); const f = new Date("2024-01-01T00:00:00Z"); f.setHours(25, 61); const g = new Date(0); g.setFullYear(2000, 5, 15); return [d.toISOString(), e.toISOString(), f.toISOString(), g.toISOString(), new Date(2024, 0, 32).getDate()];',
    'date-parse' => 'return [Date.parse("2024-01-02"), Date.parse("2024-01-02T03:04:05"), Date.parse("2024-01-02T03:04:05+02:00"), Date.parse("2024-01"), Date.parse("2024"), new Date("Tue, 02 Jan 2024 10:00:00 GMT").toISOString(), new Date("2024-02-30").getTime()].map(t => typeof t === "number" && Number.isNaN(t) ? "NaN" : t);',
    'date-format' => 'const date = new Date("2024-03-10T15:04:05Z"); return [date.toString(), date.toDateString(), date.toUTCString(), date.toLocaleDateString("en-US"), date.toLocaleTimeString("en-US"), date.toLocaleString("en-US"), date.toLocaleDateString("en-US", { year: "numeric", month: "long", day: "numeric" }), date.toLocaleDateString("en-US", { weekday: "long", year: "numeric", month: "short", day: "numeric" }), date - new Date("2024-03-09T15:04:05Z"), date > new Date(0), String(new Date(NaN))];',
    'date-arithmetic' => 'const start = new Date("2024-01-01T00:00:00Z"); const end = new Date("2024-03-01T00:00:00Z"); const days = (end - start) / 86400000; const later = new Date(start); later.setUTCDate(later.getUTCDate() + 45); return [days, later.toISOString(), Math.floor((end.getTime() - start.getTime()) / 36e5), new Date(start.getTime() + 7 * 864e5).toISOString().slice(0, 10)];',

    // async
    'async-functions' => 'async function f(x) { if (x < 0) throw new RangeError("negative"); return x * 2; } const a = await f(2); let b; try { await f(-1); } catch (e) { b = e.name + ":" + e.message; } return [a, b, f(1) instanceof Promise, await 5, await null];',
    'promise-combinators' => 'const results = await Promise.allSettled([Promise.resolve(1), Promise.reject(new Error("no")), 3]); const any = await Promise.any([Promise.reject(1), Promise.resolve(2)]); const race = await Promise.race([Promise.resolve("r1"), Promise.resolve("r2")]); const all = await Promise.all([1, Promise.resolve(2), (async () => 3)()]); let anyErr; try { await Promise.any([Promise.reject(new Error("a"))]); } catch (e) { anyErr = e.name; } return [results.map(r => r.status + ":" + (r.value ?? r.reason.message)), any, race, all, anyErr];',
    'promise-chain' => 'const v = await Promise.resolve(1).then(x => x + 1).then(x => { throw new Error("boom " + x); }).catch(e => e.message).finally(() => "ignored"); const w = await Promise.reject(new Error("r")).then(() => "no", e => "handled " + e.message); const p = new Promise((resolve) => resolve(5)); const q = new Promise((_, reject) => reject(new Error("rej"))); let s; try { await q; } catch (e) { s = e.message; } return [v, w, await p, s];',
    'promise-all-map' => 'const xs = [1, 2, 3]; return await Promise.all(xs.map(async (x) => { await null; return x * 2; }));',

    // globals
    'globals' => 'return [encodeURIComponent("a b&c=d/é?"), decodeURIComponent("a%20b%26%C3%A9"), encodeURI("http://x.com/a b?q=1&r=é"), decodeURI("%41%2F"), typeof globalThis, globalThis.Math === Math, structuredClone({ a: [1, { b: new Date(0) }], m: new Map([[1, 2]]) }), String(null), String([1, [2, 3]]), Boolean(""), Boolean("0")];',
    'structured-clone' => 'const obj = { a: { b: { c: 1 } }, list: [1, 2] }; const copy = structuredClone(obj); copy.a.b.c = 2; copy.list.push(3); return [obj, copy];',
];
