<?php

declare(strict_types=1);

use CodeMode\Interpreter\Builtins\Fdlibm;

/*
 * SPEC.md rule 13.11: Math gives the doubles of V8 (fdlibm from
 * src/base/ieee754.cc), not of the C library of the host. The fixture holds
 * values that node 26 gave for random inputs (small, large, any bit pattern,
 * tiny, and the special values); made with a seeded generator in node.
 */

$parse = static fn (string $text): float => match ($text) {
    'NaN' => NAN,
    'Infinity' => INF,
    '-Infinity' => -INF,
    default => (float) $text,
};

it('gives the doubles of node for each fdlibm function', function (string $function, array $rows) use ($parse) {
    foreach ($rows as [$input, $expected]) {
        $value = match ($function) {
            'hypot' => Fdlibm::hypot(array_map($parse, $input)),
            'atan2' => Fdlibm::atan2($parse($input[0]), $parse($input[1])),
            default => Fdlibm::$function($parse($input)),
        };
        $want = $parse($expected);
        if (is_nan($want)) {
            expect(is_nan($value))->toBeTrue("{$function}(".json_encode($input).')');

            continue;
        }
        // String(-0) is "0" in node, so the fixture does not hold the sign of a zero; == compares 0.0 and -0.0 as equal.
        expect($value == $want)->toBeTrue("{$function}(".json_encode($input).'): '.json_encode($value).' is not '.$expected);
    }
})->with(function () {
    foreach (json_decode((string) file_get_contents(__DIR__.'/../Fixtures/math-node26.json'), true) as $function => $rows) {
        yield $function => [$function, $rows];
    }
});
