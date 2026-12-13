// The option space of the interpreter's Intl.DateTimeFormat, and the pattern probe.
export const LOCALES = ['en-US', 'en-GB', 'en-CA'];
export const WEEKDAY = { narrow: 'EEEEE', short: 'EEE', long: 'EEEE' };
export const YEAR = { numeric: 'y', '2-digit': 'yy' };
export const MONTH = { numeric: 'M', '2-digit': 'MM', narrow: 'MMMMM', short: 'MMM', long: 'MMMM' };
export const DAY = { numeric: 'd', '2-digit': 'dd' };
export const NUM2 = { numeric: 1, '2-digit': 2 };
export const TZN = { short: 'z', long: 'zzzz', shortOffset: 'O', longOffset: 'OOOO' };
export const HC = { '': {}, h11: { hourCycle: 'h11' }, h12: { hourCycle: 'h12' }, h23: { hourCycle: 'h23' }, h24: { hourCycle: 'h24' }, t: { hour12: true }, f: { hour12: false } };
// Date fields: year, month and day without a gap (no year and day without month).
export function* dateOptions() {
  for (const w of [undefined, ...Object.keys(WEEKDAY)])
    for (const y of [undefined, ...Object.keys(YEAR)])
      for (const m of [undefined, ...Object.keys(MONTH)])
        for (const d of [undefined, ...Object.keys(DAY)]) {
          if (y && d && !m) continue;
          const o = {}; if (w) o.weekday = w; if (y) o.year = y; if (m) o.month = m; if (d) o.day = d; yield o;
        }
}
// Time fields: hour, minute and second without a gap; fractionalSecondDigits only with second.
export function* timeOptions() {
  for (const h of [undefined, 'numeric', '2-digit'])
    for (const mi of [undefined, 'numeric', '2-digit'])
      for (const s of [undefined, 'numeric', '2-digit']) {
        if (h && s && !mi) continue;
        for (const hc of (h ? Object.keys(HC) : ['']))
          for (const f of (s ? [undefined, 1, 2, 3] : [undefined])) {
            const o = {}; if (h) o.hour = h; if (mi) o.minute = mi; if (s) o.second = s; Object.assign(o, HC[hc]); if (f) o.fractionalSecondDigits = f; yield o;
          }
      }
}
export const dateKey = (o) => (WEEKDAY[o.weekday] ?? '') + (YEAR[o.year] ?? '') + (MONTH[o.month] ?? '') + (DAY[o.day] ?? '');
export const hcKey = (o) => o.hour12 === true ? 't' : o.hour12 === false ? 'f' : (o.hourCycle ?? '');
export const timeKey = (o) => (o.hour ? 'j'.repeat(NUM2[o.hour]) + (hcKey(o) ? '@' + hcKey(o) : '') : '') + (o.minute ? 'm'.repeat(NUM2[o.minute]) : '') + (o.second ? 's'.repeat(NUM2[o.second]) : '') + (o.fractionalSecondDigits ? 'S'.repeat(o.fractionalSecondDigits) : '');
// The pattern that node uses for options o, as "{M}/{d}/{y}" text, read from formatToParts at
// three probe instants (local wall time in New York, which is UTC-5 on 2024-03-05).
const off = 5 * 3600000;
const A = Date.UTC(2024, 2, 5, 7, 8, 9, 123) + off, B = Date.UTC(2024, 2, 5, 19, 8, 9) + off, C = Date.UTC(2024, 2, 5, 0, 8, 9) + off;
const MONTHS = { 3: 'M', '03': 'MM', M: 'MMMMM', Mar: 'MMM', March: 'MMMM' };
const DAYS = { T: 'EEEEE', Tue: 'EEE', Tuesday: 'EEEE' };
export function pattern(locale, o) {
  const f = new Intl.DateTimeFormat(locale, { timeZone: 'America/New_York', ...o });
  const pa = f.formatToParts(A), pb = f.formatToParts(B), pc = f.formatToParts(C);
  let out = '';
  for (let i = 0; i < pa.length; i++) {
    const { type, value } = pa[i];
    let t;
    switch (type) {
      case 'literal': if (/[{}]/.test(value)) throw new Error('brace in literal'); out += value; continue;
      case 'year': t = value.length === 2 ? 'yy' : 'y'; break;
      case 'month': t = MONTHS[value]; break;
      case 'day': t = value.length === 2 ? 'dd' : 'd'; break;
      case 'weekday': t = DAYS[value]; break;
      case 'hour': { const vb = +pb[i].value, vc = pc[i].value; const l = vb >= 13 ? (vc === '24' ? 'k' : 'H') : (vc === '12' ? 'h' : 'K'); t = value.length === 2 ? l + l : l; break; }
      case 'minute': t = value.length === 2 ? 'mm' : 'm'; break;
      case 'second': t = value.length === 2 ? 'ss' : 's'; break;
      case 'dayPeriod': t = 'a'; break;
      case 'fractionalSecond': t = 'S'.repeat(value.length); break;
      case 'timeZoneName': t = TZN[o.timeZoneName] ?? { full: 'zzzz', long: 'z' }[o.timeStyle]; break;
    }
    if (!t) throw new Error(`unknown part ${type}=${value} for ${locale} ${JSON.stringify(o)}`);
    out += '{' + t + '}';
  }
  return out;
}
