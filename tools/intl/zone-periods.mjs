// Writes zone-periods.json: for each time zone id that node accepts, the periods from 1970 to
// 2099 in which node 26 gives one UTC offset and one set of zone names (short and long, en-US,
// en-GB, en-CA). Both come from node, not from PHP: PHP's tz data can be another version, and
// a metazone change (a new name with the same offset) has no offset transition.
// Each id is scanned on its own, because node gives some links another name than their target
// (Etc/GMT0: "Greenwich Mean Time"; UTC: "Coordinated Universal Time").
// Method: a sample each day at 00:00 UTC and at each sample of zone-samples.json (the instants
// around PHP's transitions); where two samples differ, a binary search finds the second.
// Usage: node zone-periods.mjs dtf-data.json zone-samples.json zone-periods.json [workers]
import fs from 'fs';
import os from 'os';
import { Worker, isMainThread, parentPort, workerData } from 'worker_threads';

const FROM = Date.UTC(1970, 0, 1) / 1000, TO = Date.UTC(2100, 0, 1) / 1000, DAY = 86400;
const LOCALES = ['en-US', 'en-GB', 'en-CA'];
const pad = (n) => String(n).padStart(2, '0');
// The GMT forms that LocaleDateFormat::zoneName() writes when a zone has no name.
const fbShort = (off) => { if (off === 0) return 'GMT'; const a = Math.abs(off); const h = Math.floor(a / 3600), m = Math.floor(a % 3600 / 60); return 'GMT' + (off < 0 ? '-' : '+') + h + (m ? ':' + pad(m) : ''); };
const fbLong = (off) => { const a = Math.abs(off); const h = Math.floor(a / 3600), m = Math.floor(a % 3600 / 60); return 'GMT' + (off < 0 ? '-' : '+') + pad(h) + ':' + pad(m); };

function scanner(id) {
  const part = (f, sec) => f.formatToParts(sec * 1000).find((x) => x.type === 'timeZoneName').value;
  const offsetFormat = new Intl.DateTimeFormat('en-US', { timeZone: id, timeZoneName: 'longOffset' });
  const nameFormats = [];
  for (const st of ['short', 'long']) for (const l of LOCALES) nameFormats.push([st, new Intl.DateTimeFormat(l, { timeZone: id, timeZoneName: st })]);
  // The state at an instant: "offset|short US|GB|CA|long US|GB|CA", with '' for the GMT form.
  return (sec) => {
    const lo = part(offsetFormat, sec);
    const m = lo.match(/^GMT(?:([+-])(\d\d):(\d\d)(?::(\d\d))?)?$/);
    if (!m) throw new Error(`${id}: offset text ${lo}`);
    const off = m[1] ? (m[1] === '-' ? -1 : 1) * (+m[2] * 3600 + +m[3] * 60 + +(m[4] ?? 0)) : 0;
    const names = nameFormats.map(([st, f]) => { const v = part(f, sec); return v === (st === 'short' ? fbShort(off) : fbLong(off)) ? '' : v; });
    return off + '|' + names.join('|');
  };
}

function periods(id, extra) {
  const state = scanner(id);
  const points = new Set();
  for (let s = FROM; s < TO; s += DAY) points.add(s);
  for (const ms of extra) { const s = Math.floor(ms / 1000); if (s >= FROM && s < TO) { points.add(s); if (s - 1 >= FROM) points.add(s - 1); } }
  const sorted = [...points].sort((a, b) => a - b);
  const out = [[FROM, state(FROM)]];
  let a = FROM, sa = out[0][1];
  for (const b of sorted) {
    if (b <= a) continue;
    let sb = state(b);
    // Find each change in (a, b]: the first second whose state is not sa.
    while (sb !== sa) {
      let lo = a, hi = b;
      while (hi - lo > 1) { const mid = Math.floor((lo + hi) / 2); if (state(mid) === sa) lo = mid; else hi = mid; }
      const sh = state(hi);
      out.push([hi, sh]);
      a = hi; sa = sh;
    }
    a = b; sa = sb;
  }
  return out;
}

if (isMainThread) {
  const [dataFile, samplesFile, outFile, workersArg] = process.argv.slice(2);
  const data = JSON.parse(fs.readFileSync(dataFile, 'utf8'));
  const samples = JSON.parse(fs.readFileSync(samplesFile, 'utf8'));
  const ids = [...new Set([...data.zones, ...Object.keys(data.zoneAliases)])].sort();
  const workers = Number(workersArg ?? os.availableParallelism());
  const jobs = ids.map((id) => ({ id, extra: (samples[id] ?? samples[data.zoneAliases[id] ?? id] ?? []).map((x) => x[0]) }));
  const result = {};
  let next = 0, done = 0;
  await Promise.all(Array.from({ length: workers }, () => new Promise((resolve, reject) => {
    const w = new Worker(new URL(import.meta.url), { workerData: null });
    const feed = () => { if (next < jobs.length) w.postMessage(jobs[next++]); else { w.terminate(); resolve(); } };
    w.on('message', ({ id, list }) => { result[id] = list; done++; if (done % 50 === 0) console.error(done, 'of', jobs.length); feed(); });
    w.on('error', reject);
    feed();
  })));
  // Zones without rules (UTC, Etc/*) are used for the years 1 to 9999. Their offset must not
  // change. Where node gives another zone name in some year outside 1970 to 2099 (Etc/GMT0 has
  // "GMT+0" before 1970), the id goes in namesInRange: its names hold only from 1970 to 2099.
  const namesInRange = [];
  for (const id of ids) {
    const resolved = data.zoneAliases[id] ?? id;
    if (resolved !== 'UTC' && !resolved.startsWith('Etc/')) continue;
    const state = scanner(id);
    const list = result[id];
    if (list.length !== 1) throw new Error(`${id}: zone without rules has ${list.length} periods`);
    const offset = list[0][1].split('|')[0];
    for (let y = 1; y <= 9999; y += y < 2200 ? 1 : 37) {
      const d = new Date(0); d.setUTCFullYear(y, 5, 15);
      const s = state(Math.floor(d.getTime() / 1000));
      if (s.split('|')[0] !== offset) throw new Error(`${id}: offset in ${y} differs from 1970`);
      if (s !== list[0][1]) { namesInRange.push(id); break; }
    }
  }
  const ordered = Object.fromEntries(ids.map((id) => [id, result[id]]));
  fs.writeFileSync(outFile, JSON.stringify({ periods: ordered, namesInRange }));
  console.error('zones without rules whose names hold only from 1970 to 2099:', namesInRange.join(' '));
  const total = Object.values(ordered).reduce((n, l) => n + l.length, 0);
  console.error('ids', ids.length, 'periods', total);
} else {
  parentPort.on('message', ({ id, extra }) => parentPort.postMessage({ id, list: periods(id, extra) }));
}
