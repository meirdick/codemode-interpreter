// Sort orders by several keys and number the result.
const { data } = await tools.list_orders({ perPage: 100 });
const statusRank = { pending: 0, paid: 1, shipped: 2, refunded: 3 };

const sorted = data.toSorted((a, b) =>
  statusRank[a.status] - statusRank[b.status] ||
  b.placedAt.localeCompare(a.placedAt) ||
  a.id - b.id
);

const pick = sorted.slice(0, 6).map((o, i) => `${i + 1}. #${o.id} ${o.status.padEnd(8)} ${o.placedAt.slice(0, 10)} ${o.total.toFixed(2).padStart(7)}`);

const byLines = [...data]
  .sort((a, b) => b.lines.length - a.lines.length)
  .filter((o, i, all) => o.lines.length === all[0].lines.length)
  .map((o) => o.id);

const skus = data.flatMap((o) => o.lines.map((l) => l.sku));
const skuCounts = {};
for (const sku of skus) skuCounts[sku] = (skuCounts[sku] ?? 0) + 1;
const popular = Object.entries(skuCounts).sort(([a, x], [b, y]) => y - x || (a < b ? -1 : 1)).slice(0, 3);

return { pick, firstOfMostLines: byLines.slice(0, 4), mostLinesCount: byLines.length, popular, unchanged: data[0].id === 1001 };
