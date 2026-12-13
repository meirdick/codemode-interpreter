// Writes tests/Fixtures/intl/numbers.json.gz: node 26 Number.prototype.toLocaleString('en-US', o)
// for random numbers (halves, tiny, huge, negative, -0) under each option set that the
// intl-free path supports. Run: node tools/intl/gen-number-fixture.mjs <out.json.gz>
import fs from 'fs';
import zlib from 'zlib';
let seed = 5; const rand = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
const nums = [0, -0, 1, -1, 0.5, 1.5, 2.5, -2.5, 1.005, 1.015, 2.675, 10.005, 0.125, 0.0005, 999.9995, 999999.5, 1e21, 1.5e21, 123456789012345680000, 1e-7, 5e-324, 1.7976931348623157e308, NaN, Infinity, -Infinity, 0.145, 0.555, 99.995, 1234.5678];
while (nums.length < 700) {
  const r = rand();
  if (r < 0.3) nums.push(Math.round((rand() - 0.5) * 2e6) / 1000 + 0.0005 * (rand() < 0.5 ? 1 : 0));
  else if (r < 0.5) nums.push(Math.round(rand() * 1e5) / 100);
  else if (r < 0.65) nums.push((rand() - 0.5) * 10 ** Math.floor(rand() * 30 - 10));
  else if (r < 0.8) nums.push(Math.floor(rand() * 1e9) * (rand() < 0.3 ? -1 : 1));
  else nums.push(Number((rand() * 100).toFixed(Math.floor(rand() * 4))) + 0.005);
}
const OPTIONS = [undefined, {}, { maximumFractionDigits: 2 }, { minimumFractionDigits: 2 }, { minimumFractionDigits: 2, maximumFractionDigits: 2 }, { maximumFractionDigits: 0 }, { minimumFractionDigits: 1, maximumFractionDigits: 4 }, { maximumFractionDigits: 1 },
  { style: 'currency', currency: 'USD' }, { style: 'currency', currency: 'EUR' }, { style: 'currency', currency: 'JPY' }, { style: 'currency', currency: 'KWD' }, { style: 'currency', currency: 'CHF' }, { style: 'currency', currency: 'GBP', minimumFractionDigits: 0 }, { style: 'currency', currency: 'USD', maximumFractionDigits: 0 },
  { style: 'percent' }, { style: 'percent', minimumFractionDigits: 1 }, { style: 'percent', maximumFractionDigits: 2 },
  { maximumSignificantDigits: 3 }, { minimumSignificantDigits: 3 }, { minimumSignificantDigits: 2, maximumSignificantDigits: 4 }, { maximumSignificantDigits: 1, maximumFractionDigits: 5 },
  { minimumIntegerDigits: 3 }, { useGrouping: false }, { useGrouping: false, maximumFractionDigits: 2 }, { minimumIntegerDigits: 2, minimumFractionDigits: 2 }];
const results = OPTIONS.map((o) => nums.map((n) => n.toLocaleString('en-US', o)));
fs.writeFileSync(process.argv[2], zlib.gzipSync(JSON.stringify({ numbers: nums.map((n) => Object.is(n, -0) ? '-0' : Number.isFinite(n) ? n : String(n)), options: OPTIONS.map((o) => o ?? null), results })));
console.error('numbers', nums.length, 'options', OPTIONS.length);
