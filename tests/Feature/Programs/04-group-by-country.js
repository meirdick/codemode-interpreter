// Revenue per country, with Map, reduce and Object.groupBy.
const [{ customers }, { data: orders }] = await Promise.all([
  tools.list_customers({}),
  tools.list_orders({ page: 1, perPage: 100 }),
]);
const countryOf = new Map(customers.map((c) => [c.id, c.country]));

const totals = orders.reduce((map, order) => {
  const country = countryOf.get(order.customerId) ?? 'unknown';
  const row = map.get(country) ?? { country, orders: 0, revenue: 0, statuses: new Set() };
  row.orders++;
  row.revenue += order.status === 'refunded' ? 0 : order.total;
  row.statuses.add(order.status);
  return map.set(country, row);
}, new Map());

const table = Array.from(totals.values(), (row) => ({
  ...row,
  revenue: row.revenue.toFixed(2),
  statuses: [...row.statuses].sort().join('/'),
})).sort((a, b) => Number(b.revenue) - Number(a.revenue));

const byStatus = Object.groupBy(orders, (o) => o.status);
const counts = Object.fromEntries(Object.entries(byStatus).map(([status, list]) => [status, list.length]));
const grouped = Map.groupBy(customers, (c) => c.country);

return { table, counts, countries: [...grouped.keys()], largestCountry: [...grouped].sort((a, b) => b[1].length - a[1].length || a[0].localeCompare(b[0]))[0][0] };
