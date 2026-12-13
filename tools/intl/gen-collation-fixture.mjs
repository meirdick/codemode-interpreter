// Writes tests/Fixtures/intl/collation.json.gz: node 26 localeCompare results for random
// printable ASCII pairs (biased to near-equal strings: case, digits, punctuation) under each
// option set. Run: node tools/intl/gen-collation-fixture.mjs <out.json.gz>
import fs from 'fs';
import zlib from 'zlib';
let seed = 99; const rand = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
const pick = (s) => s[Math.floor(rand() * s.length)];
const ALPHABETS = ['aAbB', 'aAbBzZ09 ', '0123456789aA', " _-,;:!?.'\"()[]{}@*/\\&#%`^+<=>|~$aA0", 'abcABC 01-_.'];
const all = []; for (let c = 0x20; c < 0x7f; c++) all.push(String.fromCharCode(c));
const word = () => { const al = rand() < 0.2 ? all : pick(ALPHABETS); let s = ''; const n = Math.floor(rand() * 7); for (let i = 0; i < n; i++) s += pick(al); return s; };
const mutate = (s) => { if (!s.length) return word(); const i = Math.floor(rand() * s.length); const r = rand(); const c = s[i];
  if (r < 0.3) return s.slice(0, i) + (c === c.toLowerCase() ? c.toUpperCase() : c.toLowerCase()) + s.slice(i + 1);
  if (r < 0.5) return s.slice(0, i) + '0' + s.slice(i);
  if (r < 0.7) return s.slice(0, i) + pick(" -_.'") + s.slice(i);
  return s.slice(0, i) + s.slice(i + 1); };
const pairs = [];
for (let i = 0; i < 6000; i++) { const a = word(); pairs.push([a, rand() < 0.6 ? mutate(a) : word()]); }
const OPTIONS = [{}, { sensitivity: 'base' }, { sensitivity: 'accent' }, { sensitivity: 'case' }, { numeric: true }, { ignorePunctuation: true }, { caseFirst: 'upper' }, { caseFirst: 'lower' }, { numeric: true, sensitivity: 'base' }, { ignorePunctuation: true, numeric: true, caseFirst: 'upper' }];
const results = OPTIONS.map((o) => pairs.map(([a, b]) => a.localeCompare(b, 'en', o)));
fs.writeFileSync(process.argv[2], zlib.gzipSync(JSON.stringify({ pairs, options: OPTIONS, results })));
console.error('pairs', pairs.length, 'options', OPTIONS.length, 'bytes', fs.statSync(process.argv[2]).size);
