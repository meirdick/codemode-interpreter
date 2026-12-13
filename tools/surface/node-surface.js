// A program for the node reference harness (packages/codemode/reference/run-node.mjs, source form 1).
// It returns, for each built-in object of the harness's vm context:
// - members: its own property names (string keys) in node's order;
// - attributes: the names whose descriptor is not a plain built-in method
//   (data, writable, not enumerable, configurable): "d<w><e><c>" for data,
//   "a<e><c>" for an accessor, with 1 or 0 for each flag.
// tools/surface/build.sh turns the result into src/Builtins/NodeSurface.php.
const P = Object.getPrototypeOf;
const paths = {
  'globalThis': globalThis,
  'ArrayIterator.prototype': P([].values()), 'Iterator.prototype': P(P([].values())), 'MapIterator.prototype': P(new Map().values()), 'SetIterator.prototype': P(new Set().values()),
  'StringIterator.prototype': P(''[Symbol.iterator]()), 'RegExpStringIterator.prototype': P('a'.matchAll(/a/g)),
  'AsyncFunction.prototype': P(async function () {}), 'IteratorHelper.prototype': P([].values().map((x) => x)),
};
const owners = OWNERS;
for (const path of owners) {
  let v = globalThis;
  for (const part of path.split('.')) {
    const d = v === undefined ? undefined : Object.getOwnPropertyDescriptor(v, part);
    v = d !== undefined && 'value' in d ? d.value : undefined;
  }
  if (v !== undefined && !(path in paths)) paths[path] = v;
}
const members = {};
const attributes = {};
for (const [path, v] of Object.entries(paths)) {
  members[path] = Object.getOwnPropertyNames(v);
  for (const name of members[path]) {
    const d = Object.getOwnPropertyDescriptor(v, name);
    const code = 'get' in d || 'set' in d ? 'a' + (+d.enumerable) + (+d.configurable) : 'd' + (+d.writable) + (+d.enumerable) + (+d.configurable);
    if (code !== 'd101') (attributes[path] ??= {})[name] = code;
  }
}
return { members, attributes };
