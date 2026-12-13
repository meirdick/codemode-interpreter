// Runs one program file in node with the fake shop tools and prints
// { json, logs, toolCalls, reports } as JSON. Used by generate.php.
const fs = require('fs');
const vm = require('vm');
const { tools, calls, reports } = require('./shop-tools.js');

const source = fs.readFileSync(process.argv[2], 'utf8');
const logs = [];
for (const level of ['log', 'info', 'warn', 'error', 'debug']) {
  console[level] = (...args) => logs.push(args.map(String).join(' '));
}
let formTwo = true;
try {
  new vm.Script('(' + source.replace(/;\s*$/, '') + '\n)');
} catch {
  formTwo = false;
}
const program = formTwo
  ? new Function('tools', 'return (' + source.replace(/;\s*$/, '') + '\n)();')
  : new Function('tools', 'return (async () => {\n' + source + '\n})();');
program(tools).then(
  (value) => process.stdout.write(JSON.stringify({ json: JSON.stringify(value === undefined ? null : value), logs, toolCalls: calls.length, reports })),
  (error) => { process.stdout.write(JSON.stringify({ error: String(error) })); process.exitCode = 1; },
);
