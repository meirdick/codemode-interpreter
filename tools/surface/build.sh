#!/bin/sh
# Regenerates src/Builtins/NodeSurface.php: the members of each built-in object in the node
# reference harness and their attributes. Needs node 26 and packages/codemode (the harness).
# Usage: tools/surface/build.sh
set -e
here=$(cd "$(dirname "$0")" && pwd)
pkg=$(cd "$here/../.." && pwd)
core=$(cd "$pkg/../codemode" && pwd)
tmp=$(mktemp -d)
owners=$(php -r 'require $argv[1]; echo json_encode(array_keys(CodeMode\Profile::BUILTIN_MEMBERS));' "$core/vendor/autoload.php")
sed "s/OWNERS/$owners/" "$here/node-surface.js" > "$tmp/program.js"
node "$core/reference/run-node.mjs" "$tmp/program.js" --tools "$core/reference/fakes/conformance.mjs" > "$tmp/out.json"
php "$here/emit.php" "$tmp/out.json" "$pkg/src/Builtins/NodeSurface.php" "node $(node --version)"
rm -rf "$tmp"
