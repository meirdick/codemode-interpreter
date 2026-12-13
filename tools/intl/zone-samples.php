<?php
// Writes zone-samples.json: for each zone id that PHP or node knows, instants inside each
// period between transitions (1900 to 2100), with PHP's offset and DST flag.
$node = json_decode((string) file_get_contents($argv[1]), true);
$zones = array_values(array_unique(array_merge(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), $node)));
$out = [];
$from = -2208988800;
$to = 4102444800;
foreach ($zones as $zone) {
    try { $tz = new DateTimeZone($zone); } catch (Throwable) { continue; }
    $tr = $tz->getTransitions($from, $to);
    if ($tr === false) {
        $at = (new DateTimeImmutable('@0'))->setTimezone($tz);
        $tr = [['ts' => $from, 'offset' => $at->getOffset(), 'isdst' => $at->format('I') === '1']];
    }
    $samples = [];
    for ($i = 0; $i < count($tr); $i++) {
        $start = $tr[$i]['ts'];
        $end = $tr[$i + 1]['ts'] ?? $to;
        $flags = [$tr[$i]['offset'], $tr[$i]['isdst'] ? 1 : 0];
        $samples[] = [intdiv($start + $end, 2) * 1000, ...$flags];
        if ($i > 0) { $samples[] = [($start + 3600) * 1000, ...$flags]; }
        // The part of the period from 1970 on, which the name tables cover.
        $clipped = max($start, 0);
        if ($clipped < $end) {
            $samples[] = [($clipped + 3600) * 1000, ...$flags];
            $samples[] = [intdiv($clipped + $end, 2) * 1000, ...$flags];
        }
    }
    $out[$zone] = $samples;
}
file_put_contents($argv[2], json_encode($out));
