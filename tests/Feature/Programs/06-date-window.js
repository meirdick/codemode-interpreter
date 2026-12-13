// Orders of the last 30 days and orders per month, from the host's today.
const { today } = await tools.get_context({});
const end = new Date(`${today}T23:59:59.999Z`);
const start = new Date(end);
start.setUTCDate(start.getUTCDate() - 30);

const { data: orders } = await tools.list_orders({ perPage: 100 });
const recent = orders.filter((o) => {
  const placed = new Date(o.placedAt);
  return placed >= start && placed <= end;
});

const perMonth = {};
for (const o of orders) {
  const d = new Date(o.placedAt);
  const key = `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`;
  perMonth[key] = (perMonth[key] ?? 0) + 1;
}

const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const byWeekday = orders.reduce((acc, o) => {
  const day = weekdays[new Date(o.placedAt).getUTCDay()];
  acc[day] = (acc[day] ?? 0) + 1;
  return acc;
}, {});

const newest = orders.reduce((a, b) => (Date.parse(a.placedAt) > Date.parse(b.placedAt) ? a : b));
const daysSinceNewest = Math.floor((end - new Date(newest.placedAt)) / 86_400_000);

return {
  window: [start.toISOString(), end.toISOString()],
  recentIds: recent.map((o) => o.id),
  perMonth,
  byWeekday,
  newest: { id: newest.id, on: new Date(newest.placedAt).toDateString() },
  daysSinceNewest,
};
