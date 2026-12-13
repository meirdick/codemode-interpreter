// Writes tests/Fixtures/intl/options.json.gz: node 26 format and resolvedOptions for a seeded
// sample of the supported option space (date fields x time fields x hour cycle x
// fractionalSecondDigits x timeZoneName, 3 locales), every dateStyle/timeStyle/hourCycle
// combination, at 4 instants (midnight, noon, a DST day, a millisecond value) in 3 zones.
// Run: TZ=UTC node tools/intl/gen-options-fixture.mjs <out.json.gz>
import fs from 'fs';
import zlib from 'zlib';
import { LOCALES, dateOptions, timeOptions, TZN } from './space.mjs';
let seed = 7; const rand = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
const dates = [...dateOptions()], times = [...timeOptions()], tzs = [undefined, ...Object.keys(TZN)];
const zones = ['America/New_York', 'Europe/London', 'Australia/Adelaide'];
const instants = [Date.UTC(2026, 0, 1, 5, 0, 0), Date.UTC(2026, 6, 15, 12, 0, 0, 7), Date.UTC(2026, 2, 8, 6, 59, 59, 999), Date.UTC(2027, 9, 3, 16, 30, 45, 120)];
const cases = [];
const add = (locale, o) => {
  const zone = zones[cases.length % zones.length];
  const f = new Intl.DateTimeFormat(locale, { ...o, timeZone: zone });
  cases.push([locale, o, zone, instants.map((t) => f.format(new Date(t))), JSON.stringify(f.resolvedOptions())]);
};
for (const locale of [...LOCALES, 'en']) {
  for (let i = 0; i < 1500; i++) {
    const o = { ...dates[Math.floor(rand() * dates.length)], ...times[Math.floor(rand() * times.length)] };
    const z = tzs[Math.floor(rand() * tzs.length)]; if (z) o.timeZoneName = z;
    add(locale, o);
  }
  for (const ds of [undefined, 'full', 'long', 'medium', 'short']) for (const ts of [undefined, 'full', 'long', 'medium', 'short'])
    for (const hc of [{}, { hourCycle: 'h11' }, { hourCycle: 'h12' }, { hourCycle: 'h23' }, { hourCycle: 'h24' }, { hour12: true }, { hour12: false }]) {
      if (!ds && !ts) continue;
      const o = { ...hc }; if (ds) o.dateStyle = ds; if (ts) o.timeStyle = ts; add(locale, o);
    }
}
fs.writeFileSync(process.argv[2], zlib.gzipSync(JSON.stringify({ instants, cases }), { level: 9 }));
console.error('cases', cases.length, 'bytes', fs.statSync(process.argv[2]).size);
