<?php
// Writes src/Builtins/LocaleZoneData.php from zone-periods.json (zone-periods.mjs).
// Usage: php emit-zones.php zone-periods.json src/Builtins/LocaleZoneData.php
$data = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$tuples = ['|||||' => 0];
$lists = [];
$same = [];
foreach ($data['periods'] as $id => $periods) {
    $text = [];
    $previous = 0;
    foreach ($periods as [$start, $state]) {
        [$offset, $names] = explode('|', $state, 2);
        $tuples[$names] ??= count($tuples);
        $text[] = base_convert((string) ($start - $previous), 10, 36).':'.$offset.':'.$tuples[$names];
        $previous = $start;
    }
    $text = implode(';', $text);
    $first = array_search($text, $lists, true);
    if ($first !== false) {
        $same[$id] = $first;
    } else {
        $lists[$id] = $text;
    }
}
$names = array_keys($tuples);
$php = <<<'PHP'
<?php

declare(strict_types=1);

namespace CodeMode\Interpreter\Builtins;

/**
 * UTC offsets and zone names for Intl.DateTimeFormat from 1970 to 2099,
 * generated from node 26 (ICU 78.3, CLDR 48, tz 2026e) by
 * tools/intl/zone-periods.mjs and emit-zones.php. Do not edit.
 *
 * Both the offset and the names come from node, not from PHP's tz data, so
 * the output does not depend on the tz version of the host.
 *
 * - PERIODS: zone id (as the program may write it, canonical case) => the
 *   periods in which node gives one offset and one set of names:
 *   "start:offset:names;..." where start is the seconds since the start of
 *   the period before (base 36; the first period starts at 1970-01-01),
 *   offset is in seconds east of UTC, and names is an index in NAMES.
 * - SAME: zone ids whose periods equal those of another id.
 * - NAMES: "short en-US|en-GB|en-CA|long en-US|en-GB|en-CA". An empty name
 *   means the GMT form.
 * - NAMES_IN_RANGE: zones without rules whose names node changes outside
 *   1970 to 2099 (Etc/GMT0 is "GMT+0" before 1970).
 */
final class LocaleZoneData
{
PHP;
$export = static function (array $value): string {
    $lines = [];
    foreach ($value as $k => $v) {
        $lines[] = '        '.(array_is_list($value) ? '' : var_export($k, true).' => ').var_export($v, true).',';
    }

    return "[\n".implode("\n", $lines)."\n    ]";
};
$php .= "\n    public const PERIODS = ".$export($lists).";\n\n";
$php .= '    public const SAME = '.$export($same).";\n\n";
$php .= '    public const NAMES = '.$export($names).";\n\n";
$php .= '    public const NAMES_IN_RANGE = '.$export(array_fill_keys($data['namesInRange'], true)).";\n}\n";
file_put_contents($argv[2], $php);
fwrite(STDERR, strlen($php).' bytes, '.count($lists).' period lists, '.count($same).' same, '.count($names)." name tuples\n");
