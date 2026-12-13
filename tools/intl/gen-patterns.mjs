// Writes patterns.json: per locale the date, time, weekday glue, exception and style patterns.
// Each combined pattern of the option space is compared with the composition rule of
// LocaleDateFormat::pattern(); the ones that differ are stored as exceptions.
import fs from 'fs';
import { LOCALES, dateOptions, timeOptions, dateKey, timeKey, pattern, TZN, WEEKDAY, YEAR, MONTH, DAY } from './space.mjs';
// The resolvedOptions fields that LocaleDateFormat::create() derives from the letters of a pattern.
const inv = (m) => Object.fromEntries(Object.entries(m).map(([k, v]) => [v, k]));
const BY_LETTERS = { E: inv(WEEKDAY), y: inv(YEAR), M: inv(MONTH), d: inv(DAY) };
const FIELD = { E: 'weekday', y: 'year', M: 'month', d: 'day', h: 'hour', H: 'hour', K: 'hour', k: 'hour', m: 'minute', s: 'second' };
const FIELDS = ['weekday', 'year', 'month', 'day', 'hour', 'minute', 'second'];
function derived(p) {
  const out = {};
  for (const [, letters] of p.matchAll(/\{([^}]+)\}/g)) {
    const f = FIELD[letters[0]]; if (!f || f in out) continue;
    out[f] = BY_LETTERS[letters[0]] ? BY_LETTERS[letters[0]][letters] : (letters.length === 2 ? '2-digit' : 'numeric');
  }
  return out;
}
const out = {};
let total = 0;
const tzs = [undefined, ...Object.keys(TZN)];
for (const locale of LOCALES) {
  const date = {}, time = {}, exceptions = {}, style = {}, wdGlue = {}, resolved = {};
  for (const d of dateOptions()) if (Object.keys(d).length) date[dateKey(d)] = pattern(locale, d);
  for (const t of timeOptions()) for (const z of tzs) {
    if (!Object.keys(t).some((k) => ['hour', 'minute', 'second'].includes(k))) continue;
    const o = { ...t }; if (z) o.timeZoneName = z;
    time[timeKey(t) + '|' + (z ? TZN[z] : '')] = pattern(locale, o);
  }
  for (const d of dateOptions()) for (const t of timeOptions()) for (const z of tzs) {
    const o = { ...d, ...t }; if (z) o.timeZoneName = z;
    const hasD = Object.keys(d).length > 0, hasT = 'hour' in t || 'minute' in t || 'second' in t;
    if (!hasD && !hasT) continue;
    const actual = pattern(locale, o); total++;
    const k = timeKey(t) + '|' + (z ? TZN[z] : '');
    const tp = hasT ? time[k] : (z ? '{' + TZN[z] + '}' : '');
    const dp = hasD ? date[dateKey(d)] : '';
    let composed;
    if (!dp || !tp) composed = dp + tp;
    else if (Object.keys(d).length === 1 && d.weekday) {
      const g = [' ', ', '].find((g) => dp + g + tp === actual);
      if (g !== undefined) { (wdGlue[k] ??= new Set()).add(g); composed = actual; }
    } else composed = dp + (d.month === 'long' ? ' at ' : ', ') + tp;
    if (composed !== actual) exceptions[dateKey(d) + '|' + k] = actual;
    // resolvedOptions comes from ICU's pattern, which can hold fields that the output does not show.
    const ro = new Intl.DateTimeFormat(locale, { timeZone: 'America/New_York', ...o }).resolvedOptions(), mine = derived(actual);
    if (FIELDS.some((f) => ro[f] !== mine[f])) resolved[dateKey(d) + '|' + k] = FIELDS.filter((f) => ro[f]).map((f) => f + '=' + ro[f]).join(',');
  }
  for (const [k, s] of Object.entries(wdGlue)) if (s.size > 1) throw new Error('weekday glue depends on the weekday width: ' + k);
  const S = ['full', 'long', 'medium', 'short'];
  for (const ds of [undefined, ...S]) for (const ts of [undefined, ...S]) for (const hk of Object.keys({ '': 1, h11: 1, h12: 1, h23: 1, h24: 1, t: 1, f: 1 })) {
    if (!ds && !ts) continue;
    const o = hk === 't' ? { hour12: true } : hk === 'f' ? { hour12: false } : hk ? { hourCycle: hk } : {};
    if (ds) o.dateStyle = ds; if (ts) o.timeStyle = ts;
    style[(ds ?? '') + '|' + (ts ?? '') + '|' + hk] = pattern(locale, o);
  }
  out[locale] = { date, time, weekdaySpace: Object.entries(wdGlue).filter(([, s]) => s.has(' ')).map(([k]) => k), exceptions, style, resolved };
  console.error(locale, 'date', Object.keys(date).length, 'time', Object.keys(time).length, 'exceptions', Object.keys(exceptions).length, 'resolved exceptions', Object.keys(resolved).length);
}
console.error('combinations checked', total);
fs.writeFileSync(process.argv[2], JSON.stringify(out));
