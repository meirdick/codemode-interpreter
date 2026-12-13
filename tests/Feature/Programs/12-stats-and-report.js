// Order statistics per status, sent to a report tool.
const { data: orders } = await tools.list_orders({ perPage: 100 });
const { currency } = await tools.get_context({});

const quantile = (sorted, q) => {
  const pos = (sorted.length - 1) * q;
  const base = Math.floor(pos);
  const next = sorted[base + 1] ?? sorted[base];
  return sorted[base] + (pos - base) * (next - sorted[base]);
};
const round2 = (n) => Math.round(n * 100) / 100;

const groups = Map.groupBy(orders, (o) => o.status);
const stats = [...groups].map(([status, list]) => {
  const totals = list.map((o) => o.total).sort((a, b) => a - b);
  const mean = totals.reduce((a, b) => a + b, 0) / totals.length;
  const variance = totals.reduce((acc, t) => acc + (t - mean) ** 2, 0) / totals.length;
  return {
    status,
    n: totals.length,
    min: totals[0],
    max: Math.max(...totals),
    mean: round2(mean),
    median: round2(quantile(totals, 0.5)),
    p90: round2(quantile(totals, 0.9)),
    stdDev: round2(Math.sqrt(variance)),
  };
}).sort((a, b) => a.status.localeCompare(b.status));

const lines = stats.map((s) => `${s.status}: ${s.n} orders, mean ${s.mean} ${currency}, median ${s.median}`);
const receipt = await tools.send_report({ title: 'Order statistics', lines, generatedFor: stats.length });
return { stats, receipt };
