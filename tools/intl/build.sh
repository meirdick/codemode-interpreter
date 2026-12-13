#!/bin/sh
# Regenerates src/Builtins/LocaleDateFormatData.php, LocaleDateFormatResolved.php and
# LocaleZoneData.php from node (26 or later). PHP gives only the list of zone ids.
# Usage: tools/intl/build.sh [build-dir]   (about 4 minutes on 4 cores)
set -e
here=$(cd "$(dirname "$0")" && pwd)
pkg=$(cd "$here/../.." && pwd)
out=${1:-$pkg/../../.cache/intl-build}
mkdir -p "$out"
node -e 'console.log(JSON.stringify(Intl.supportedValuesOf("timeZone")))' > "$out/node-zones.json"
php "$here/zone-samples.php" "$out/node-zones.json" "$out/zone-samples.json"
node "$here/gen-patterns.mjs" "$out/patterns.json"
node "$here/build-data.mjs" "$out/patterns.json" "$out/zone-samples.json" "$out/dtf-data.json"
php "$here/emit-php.php" "$out/dtf-data.json" "$pkg/src/Builtins/LocaleDateFormatData.php"
node "$here/zone-periods.mjs" "$out/dtf-data.json" "$out/zone-samples.json" "$out/zone-periods.json"
php "$here/emit-zones.php" "$out/zone-periods.json" "$pkg/src/Builtins/LocaleZoneData.php"
