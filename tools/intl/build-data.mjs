// Writes dtf-data.json from patterns.json and zone-samples.json (for the list of zone ids): what
// emit-php.php turns into src/Builtins/LocaleDateFormatData.php. The zone offsets and names are
// in zone-periods.mjs.
import fs from 'fs';
const [patternsFile, samplesFile, outFile] = process.argv.slice(2);
const P = JSON.parse(fs.readFileSync(patternsFile, 'utf8'));
const samples = JSON.parse(fs.readFileSync(samplesFile, 'utf8'));
const LOCALES = ['en-US', 'en-GB', 'en-CA'];
const out = { locales: {}, zones: [], zoneAliases: {} };
for (const l of LOCALES) {
  const p = P[l];
  const time = {}, timeOverrides = {};
  for (const [k, v] of Object.entries(p.time)) { const [tk, z] = k.split('|'); if (!/S$/.test(tk) && !z) time[tk] = v; }
  for (const [k, v] of Object.entries(p.time)) {
    const [tk, z] = k.split('|'); const m = tk.match(/^(.*?)(S+)$/);
    if (!m && !z) continue;
    const base = m ? p.time[m[1] + '|' + z].replace(/(\{ss?\})/, '$1.{' + m[2] + '}') : time[tk] + ' {' + z + '}';
    if (base !== v) timeOverrides[k] = v;
  }
  const f = (o, d) => new Intl.DateTimeFormat(l, { timeZone: 'UTC', ...o }).formatToParts(d);
  const months = [], weekdays = [];
  for (let m = 0; m < 12; m++) {
    const d = new Date(Date.UTC(2024, m, 5));
    const alone = ['narrow', 'short', 'long'].map((w) => f({ month: w }, d)[0].value);
    const withDay = ['narrow', 'short', 'long'].map((w) => f({ month: w, day: 'numeric' }, d).find((x) => x.type === 'month').value);
    if (alone.join() !== withDay.join()) throw new Error('month names depend on context in ' + l);
    months.push(alone);
  }
  for (let i = 0; i < 7; i++) weekdays.push(['narrow', 'short', 'long'].map((w) => f({ weekday: w }, new Date(Date.UTC(2024, 2, 3 + i)))[0].value));
  const dayPeriods = [0, 12].map((h) => f({ hour: 'numeric', hourCycle: 'h12' }, new Date(Date.UTC(2024, 0, 1, h))).find((x) => x.type === 'dayPeriod').value);
  out.locales[l] = { date: p.date, time, timeOverrides, weekdaySpace: p.weekdaySpace, exceptions: p.exceptions, resolved: p.resolved, style: p.style, months, weekdays, dayPeriods };
}
// Zone ids: each id that node accepts, and the id that resolvedOptions gives for it.
const resolve = {};
for (const id of new Set([...Object.keys(samples), ...Intl.supportedValuesOf('timeZone')])) {
  try { resolve[id] = new Intl.DateTimeFormat('en-US', { timeZone: id }).resolvedOptions().timeZone; } catch { /* node rejects it */ }
}
out.zones = [...new Set(Object.values(resolve))].sort();
for (const [id, r] of Object.entries(resolve)) if (id !== r) out.zoneAliases[id] = r;
console.error('zones', out.zones.length, 'aliases', Object.keys(out.zoneAliases).length);
fs.writeFileSync(outFile, JSON.stringify(out));
