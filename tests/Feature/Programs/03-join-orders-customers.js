// Join orders with their customers and rank customers by spend.
const { data: orders } = await tools.list_orders({ page: 1, perPage: 50 });
const ids = [...new Set(orders.map((o) => o.customerId))];

const lookups = await Promise.allSettled(ids.map((id) => tools.get_customer({ id })));
const customers = new Map();
const missing = [];
lookups.forEach((result, i) => {
  if (result.status === 'fulfilled') customers.set(ids[i], result.value);
  else missing.push({ id: ids[i], reason: result.reason.message });
});

const spend = new Map();
for (const order of orders) {
  if (order.status === 'refunded') continue;
  spend.set(order.customerId, (spend.get(order.customerId) ?? 0) + order.total);
}

const ranking = [...spend]
  .filter(([id]) => customers.has(id))
  .map(([id, total]) => ({ name: customers.get(id).name, country: customers.get(id).country, total: Math.round(total * 100) / 100 }))
  .sort((a, b) => b.total - a.total)
  .slice(0, 3);

return { customersLooked: ids.length, missing, ranking };
