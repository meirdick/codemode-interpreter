// Writes tests/Fixtures/date-parse.json.gz: node 26 Date.parse (TZ=UTC) for ISO forms, the
// forms that toString and toUTCString give, legacy forms and random token soups.
// Run: TZ=UTC node tools/intl/gen-date-parse-fixture.mjs <out.json.gz>
import fs from 'fs';
import zlib from 'zlib';
let seed = 11; const rand = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
const pick = (a) => a[Math.floor(rand() * a.length)];
const fixed = ['2026-11-29 13:05  @Z', '2026-11-29 13:05Z', '2024-03-05', '2024-03', '2024', '+002024-03-05', '-000000-01-01', '-000001-01-01T00:00:00Z', '2024-03-05T10:00', '2024-03-05T10:00Z',
  '2024-03-05T24:00', '2024-03-05T24:00:01', '2024-03-05T25:00', '2024-02-30', '2024-13-01', '2024-00-10', '2024-03-05T10:00:00.1', '2024-03-05T10:00:00.123456789', '2024-03-05T10:00+05:30', '2024-03-05T10:00+0530',
  '2024-03-05T10:00+05', '2024-03-05t10:00z', '2024-03-05 10:00', '2024-03-05 10:00 PM', '2024-3-5', '3/5/2024', '3/5/24', '3/5/99', '3/5', 'Mar 5', 'March 5, 2024', '5 March 2024', 'Tuesday, March 5, 2024',
  'Tue Mar 05 2024 12:00:00 GMT+0000 (Coordinated Universal Time)', 'Tue, 05 Mar 2024 12:00:00 GMT', '2024/03/05', '2024/03/05 10:20:30', '05.03.2024', 'Mar 5 2024 10:00 EST', '10:00 2024-03-05', '12:30 am Mar 5 2024',
  '12:30 pm Mar 5 2024', '13:00 pm Mar 5 2024', 'Mar 5 2024 10:00:00.5', 'Mar 5 2024 10:00 GMT+5', 'Mar 5 2024 10:00 GMT-0800', 'Mar 5 2024 10:00 UTC+05:30', 'Mar 5 2024 10:00 +0100', '', ' ', 'foo', 'foo 2024', '2024 foo',
  'Mar 2024', '2024 Mar', '32 Mar 2024', 'Mar 32 2024', '1 2 3 4', '2024-03-05T10:00:00Z extra', '2024-03-05 garbage', '(comment) 2024-03-05', '2024-03-05 (comment)', 'Mar 5 2024 )', 'Jan 1 1970 00:00:00 GMT',
  '9999-12-31T23:59:59.999Z', '+275760-09-13T00:00:00.000Z', '+275760-09-13T00:00:00.001Z', '-271821-04-20T00:00:00.000Z', '-271821-04-19T23:59:59.999Z', 'Sat, 01 Jan 2000 00:00:00 PST', '2000-01-01T00:00:00.000-08:00',
  '12/31/1999 23:59:59', '1999-12-31T23:59:59.999+23:59', '2024-03-05T10:00:00+24:00', '1/1/1 1:1:1', '2024-03-05T1:00', '2024-03-05T10:0', 'May 2024 5', '2024 5 May', 'Dec 25, 2024 7:30 PM EDT', '2024-12-25 7:30 PM EDT',
  '2024-12-25T07:30:00.000Z ', ' 2024-12-25', '2024-12-25\n', 'July 4 1776', 'Jul 4 76', '4 Jul 1776 12:00', '12:00:00', 'T10:00', '2024-03-05T', '2024-03-05T10', '2024-03-05T10:00:', '10/20/30 40:50', '1:2:3:4 1/2/3'];
const words = ['Mar', 'march', 'Tue', 'GMT', 'UTC', 'Z', 'z', 'am', 'PM', 'EST', 'pdt', 'T', 'foo', 'Sept', 'de'];
const syms = [' ', ' ', '-', '/', ':', '.', ',', '+', '(', ')', '@', 'T'];
const soup = () => { let s = ''; const n = 1 + Math.floor(rand() * 8); for (let i = 0; i < n; i++) { const r = rand(); s += r < 0.45 ? String(Math.floor(rand() * (rand() < 0.3 ? 3000 : 61))).padStart(rand() < 0.3 ? 2 : 1, '0') : r < 0.65 ? pick(words) : pick(syms); } return s; };
const iso = () => { const y = String(1900 + Math.floor(rand() * 200)); let s = y + '-' + String(1 + Math.floor(rand() * 13)).padStart(2, '0') + '-' + String(Math.floor(rand() * 33)).padStart(2, '0');
  if (rand() < 0.7) s += pick(['T', ' ', 't']) + String(Math.floor(rand() * 26)).padStart(2, '0') + ':' + String(Math.floor(rand() * 61)).padStart(2, '0') + (rand() < 0.5 ? ':' + String(Math.floor(rand() * 61)).padStart(2, '0') + (rand() < 0.5 ? '.' + String(Math.floor(rand() * 10000)) : '') : '') + pick(['', 'Z', '+01:00', '-0930', '+5', ' GMT', 'z']);
  return s; };
const strings = [...fixed];
const t0 = Date.UTC(1950, 0, 1), t1 = Date.UTC(2080, 0, 1);
for (let i = 0; i < 300; i++) { const d = new Date(t0 + rand() * (t1 - t0)); strings.push(pick([d.toString(), d.toUTCString(), d.toISOString(), d.toDateString(), d.toLocaleString('en-US'), d.toLocaleDateString('en-US'), d.toJSON()])); }
for (let i = 0; i < 1500; i++) strings.push(iso());
for (let i = 0; i < 2500; i++) strings.push(soup());
const results = strings.map((s) => { const v = Date.parse(s); return Number.isNaN(v) ? null : v; });
fs.writeFileSync(process.argv[2], zlib.gzipSync(JSON.stringify({ strings, results })));
console.error('strings', strings.length, 'valid', results.filter((r) => r !== null).length);
