// Prints the CURRENCIES constant of NumberFormat: en-US currency prefix and digits from
// node 26, for each code that differs from the default (code + U+00A0, 2 digits).
// Run: node tools/intl/gen-currencies.mjs
const out = [];
for (const c of Intl.supportedValuesOf('currency')) {
  const f = new Intl.NumberFormat('en-US', { style: 'currency', currency: c });
  const prefix = f.formatToParts(1).filter((p) => p.type === 'currency' || p.type === 'literal').map((p) => p.value).join('');
  const digits = f.resolvedOptions().maximumFractionDigits;
  const php = '"' + prefix.replace(/[\\"$]/g, (m) => '\\' + m).replace(/\u00a0/g, '\\u{a0}') + '"';
  if (prefix !== c + '\u00a0' || digits !== 2) out.push(`'${c}' => [${php}, ${digits}]`);
}
console.log(out.join(', '));
