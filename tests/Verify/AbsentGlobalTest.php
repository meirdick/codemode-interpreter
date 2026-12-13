<?php

declare(strict_types=1);

require_once __DIR__.'/helpers.php';

/*
 * Check 3. A read of an absent global faults (64 probes, all fault).
 * A write does not: it is a catchable ReferenceError, so a try/catch gives
 * ok with another answer than node. The corpus node harness runs the program
 * as a sloppy script, where the write makes a global.
 */

it('faults when a program assigns to an absent global', function (string $source, string $node): void {
    expectUnsupported($source, $node);
})->with([
    'plain assignment' => ["try { setTimeout = 1; return 'assigned'; } catch (e) { return 'caught ' + e.name; }", json_encode('assigned')],
    'array destructuring target' => ["try { [setTimeout] = [1]; return 'assigned'; } catch (e) { return 'caught ' + e.name; }", json_encode('assigned')],
    'for-in target' => ["try { for (process in { a: 1 }) {} return 'assigned'; } catch (e) { return 'caught ' + e.name; }", json_encode('assigned')],
    'object destructuring target' => ["try { ({ a: Buffer } = { a: 1 }); return 'assigned'; } catch (e) { return 'caught ' + e.name; }", json_encode('assigned')],
]);

it('does not change Intl guards silently (low: these are existence checks)', function (string $source, string $node): void {
    expectNodeOrUnsupported($source, $node);
})->with([
    'Object.hasOwn' => ["return Object.hasOwn(Intl, 'NumberFormat');", 'true'],
    'getOwnPropertyNames' => ['return Object.getOwnPropertyNames(Intl).length;', '12'],
]);
