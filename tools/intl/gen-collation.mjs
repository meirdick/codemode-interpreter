// Prints the data of AsciiCollation (localeCompare without the intl extension), from node:
// printable ASCII in ICU root order, grouped by primary weight, and the characters that
// ignorePunctuation ignores. Run: node tools/intl/gen-collation.mjs
const chars = []; for (let c = 0x20; c < 0x7f; c++) chars.push(String.fromCharCode(c));
const sorted = [...chars].sort((a, b) => a.localeCompare(b) || (a < b ? -1 : 1));
const groups = [];
for (const c of sorted) {
  const last = groups[groups.length - 1];
  if (last && last[0].localeCompare(c, 'en', { sensitivity: 'base' }) === 0) last.push(c); else groups.push([c]);
}
const variable = chars.filter((c) => ('a' + c + 'b').localeCompare('ab', 'en', { ignorePunctuation: true }) === 0);
// Within a group the tertiary order (lower case first, as in root).
for (const g of groups) g.sort((a, b) => a.localeCompare(b));
console.log(JSON.stringify({ groups: groups.map((g) => g.join('')), variable: variable.join('') }));
