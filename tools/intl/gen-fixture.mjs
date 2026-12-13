// Writes tests/Fixtures/intl/differential.json.gz: node 26 output for every option set
// that the corpus programs use (and a few more), in 30 time zones, at about 330 instants
// per zone: the minutes and hours around each DST change (both hemispheres, 30-minute
// and negative DST), year ends, leap days, the ends of the supported range, and random
// instants from 1970 to 2099. Run: TZ=UTC node tools/intl/gen-fixture.mjs <out.json.gz>
import fs from 'fs';
import zlib from 'zlib';
export const ZONES = ['America/New_York', 'Europe/Berlin', 'Asia/Singapore', 'Australia/Sydney', 'America/Chicago', 'Asia/Tokyo', 'Asia/Kolkata',
  'Europe/Amsterdam', 'Europe/London', 'America/Los_Angeles', 'Europe/Madrid', 'America/Denver', 'America/Sao_Paulo', 'Europe/Dublin',
  'America/Toronto', 'America/Vancouver', 'Australia/Melbourne', 'America/Santiago', 'Pacific/Auckland', 'Australia/Lord_Howe',
  'Asia/Kathmandu', 'America/St_Johns', 'Pacific/Chatham', 'Africa/Casablanca', 'America/Phoenix', 'Pacific/Honolulu', 'Asia/Tehran',
  'UTC', 'Etc/GMT-14', '+05:45'];
// [method, locale, options without timeZone, source]. method: format, parts, string, date, time.
export const SETS = [
  ['format', 'en-GB', { hour: '2-digit', hour12: false }, 'crm/haiku/a/t10'],
  ['format', 'en-GB', { dateStyle: 'short', timeStyle: 'short' }, 'crm/haiku/a/t10'],
  ['parts', 'en-US', { hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' }, 'crm/sonnet/a/t02, calendar/opus/a/t05, fable t08 t10 t06'],
  ['parts', 'en-CA', { hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }, 'crm/sonnet/a/t10, crm/opus/a/t10'],
  ['parts', 'en-US', { timeZoneName: 'longOffset' }, 'crm/opus/a/t02'],
  ['format', 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit' }, 'crm/opus/a/t02, gemini t08'],
  ['format', 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }, 'ops/haiku/a/t06, calendar/haiku/a/t02'],
  ['parts', 'en-CA', { hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' }, 'ops/sonnet/a/t06, calendar/sonnet/a/t05 t06'],
  ['date', 'en-US', { weekday: 'long' }, 'ops/opus/a/t02, granite calendar t08'],
  ['format', 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZoneName: 'short' }, 'ops/opus/a/t06'],
  ['parts', 'en-GB', { weekday: 'short', hour: '2-digit', minute: '2-digit', hour12: false }, 'calendar/haiku/a/t02'],
  ['parts', 'en-CA', { hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', weekday: 'short' }, 'calendar/sonnet/a/t02 t08'],
  ['parts', 'en-GB', { weekday: 'short', hour: '2-digit', minute: '2-digit', hour12: false, year: 'numeric', month: '2-digit', day: '2-digit' }, 'calendar/haiku/a/t08'],
  ['parts', 'en-US', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', weekday: 'short', hourCycle: 'h23' }, 'calendar/opus/a/t02 t08'],
  ['format', 'en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }, 'calendar/opus/a/t06'],
  ['format', 'en-US', { weekday: 'short' }, 'gemini t08, gpt-5.4-mini t02'],
  ['format', 'en-GB', { hour: '2-digit', minute: '2-digit', hour12: false }, 'gemini t08'],
  ['parts', 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false }, 'gpt-5.4-mini t02'],
  ['format', 'en-US', { weekday: 'short', year: 'numeric', month: '2-digit', day: '2-digit', hour: 'numeric', minute: '2-digit', hour12: true }, 'gpt-5.4-mini t02'],
  ['parts', 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hour12: false, weekday: 'short' }, 'kimi-k3 t08'],
  ['format', 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }, 'gpt-5.4-mini crm t06'],
  ['parts', 'en-US', { weekday: 'short', hour: '2-digit', minute: '2-digit', hour12: false, year: 'numeric', month: '2-digit', day: '2-digit' }, 'gemma t08'],
  ['string', 'en-US', { hour: '2-digit', minute: '2-digit' }, 'granite calendar t06'],
  ['string', 'en-US', { hour: 'numeric', hour12: true }, 'granite crm t10'],
  ['string', 'en-US', {}, 'granite ops t09'],
  ['string', 'en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' }, 'granite tracker t07'],
  ['time', 'en-US', {}, 'granite calendar t08'],
  ['format', 'en-US', {}, 'default'],
  ['format', 'en-US', { dateStyle: 'full', timeStyle: 'long' }, 'styles'],
  ['format', 'en-US', { dateStyle: 'medium', timeStyle: 'full' }, 'styles'],
  ['format', 'en-GB', { dateStyle: 'full', timeStyle: 'full' }, 'styles'],
  ['format', 'en-CA', { dateStyle: 'long', timeStyle: 'medium', hourCycle: 'h24' }, 'styles'],
  ['format', 'en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }, 'names'],
  ['format', 'en-GB', { hour: 'numeric', minute: '2-digit', timeZoneName: 'long' }, 'names'],
  ['format', 'en-CA', { hour: 'numeric', minute: '2-digit', second: '2-digit', fractionalSecondDigits: 3, timeZoneName: 'shortOffset' }, 'names'],
  ['format', 'en-US', { hour: 'numeric', hourCycle: 'h11', minute: '2-digit' }, 'cycles'],
  ['format', 'en-US', { hour: '2-digit', hourCycle: 'h24', minute: '2-digit' }, 'cycles'],
  ['date', 'en-GB', {}, 'defaults'],
  ['time', 'en-CA', { hour12: false }, 'defaults'],
  ['format', 'en', { year: '2-digit', month: 'narrow', day: '2-digit', weekday: 'narrow' }, 'widths'],
];
function offsetMin(zone, ms) {
  const v = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'longOffset' }).formatToParts(new Date(ms)).find((p) => p.type === 'timeZoneName').value;
  const m = v.match(/GMT([+-])(\d\d):(\d\d)/); return m ? (m[1] === '-' ? -1 : 1) * (+m[2] * 60 + +m[3]) : 0;
}
function transitions(zone, fromMs, toMs) {
  const out = []; const step = 86400000;
  let prev = offsetMin(zone, fromMs);
  for (let t = fromMs + step; t <= toMs; t += step) {
    const cur = offsetMin(zone, t);
    if (cur !== prev) { let lo = t - step, hi = t; while (hi - lo > 60000) { const mid = Math.floor((lo + hi) / 2 / 60000) * 60000; if (offsetMin(zone, mid) === prev) lo = mid; else hi = mid; } out.push(hi); prev = cur; }
  }
  return out;
}
let seed = 20261211; const rand = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
const H = 3600000, M = 60000;
const common = [];
for (let t = Date.UTC(2025, 11, 31, 9); t <= Date.UTC(2026, 0, 1, 15); t += H) common.push(t);
for (const y of [2024, 2028]) for (let t = Date.UTC(y, 1, 28, 12); t <= Date.UTC(y, 2, 1, 12); t += 3 * H) common.push(t);
common.push(Date.UTC(1970, 0, 1), Date.UTC(1970, 0, 1, 12), Date.UTC(2099, 11, 31, 9, 59, 59, 999), Date.UTC(2000, 0, 1), Date.UTC(2038, 0, 19, 3, 14, 8), Date.UTC(2026, 11, 1), Date.UTC(2026, 11, 7, 13, 30, 5, 678));
const out = { sets: SETS, zones: {} };
for (const zone of ZONES) {
  const instants = new Set(common);
  const ranges = [[Date.UTC(2024, 0, 1), Date.UTC(2027, 11, 31)], [Date.UTC(1971, 0, 1), Date.UTC(1971, 11, 31)], [Date.UTC(2099, 0, 1), Date.UTC(2099, 11, 1)]];
  for (const [a, b] of ranges) for (const t of transitions(zone, a, b)) for (const d of [-61 * M, -60 * M, -M, -1000, 0, M, 59 * M, 60 * M, 61 * M]) instants.add(t + d);
  while (instants.size < 330) instants.add(Math.floor(Date.UTC(1970, 0, 1) + rand() * (Date.UTC(2099, 11, 31) - Date.UTC(1970, 0, 1))));
  const list = [...instants].sort((a, b) => a - b);
  const results = SETS.map(([method, locale, opts]) => {
    const o = zone === 'UTC' && method !== 'format' && method !== 'parts' ? { ...opts } : { ...opts, timeZone: zone };
    const f = method === 'format' || method === 'parts' ? new Intl.DateTimeFormat(locale, o) : null;
    return list.map((ms) => {
      const d = new Date(ms);
      switch (method) {
        case 'format': return f.format(d);
        case 'parts': return f.formatToParts(d).map((p) => p.type + '=' + p.value).join('\u0001');
        case 'string': return d.toLocaleString(locale, o);
        case 'date': return d.toLocaleDateString(locale, o);
        case 'time': return d.toLocaleTimeString(locale, o);
      }
    });
  });
  out.zones[zone] = { instants: list, results };
}
fs.writeFileSync(process.argv[2], zlib.gzipSync(JSON.stringify(out), { level: 9 }));
const n = Object.values(out.zones).reduce((a, z) => a + z.instants.length * SETS.length, 0);
console.error('zones', ZONES.length, 'sets', SETS.length, 'instants per zone', Object.values(out.zones).map((z) => z.instants.length).join(','), 'outputs', n, 'bytes', fs.statSync(process.argv[2]).size);
