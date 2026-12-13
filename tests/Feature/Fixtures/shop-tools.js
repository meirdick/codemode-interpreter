// The tools of Support/ShopTools.php in JavaScript, for node as oracle.
const data = require('./shop.json');
const fail = (message) => { throw new Error(message); };
let flakyCalls = 0;
const reports = [];
const plain = (value) => JSON.parse(JSON.stringify(value));
const impl = {
  get_context: () => ({ today: data.today, currency: 'EUR' }),
  list_orders: ({ page = 1, perPage = 10 }) => ({
    data: data.orders.slice((page - 1) * perPage, page * perPage),
    page,
    totalPages: Math.ceil(data.orders.length / perPage),
  }),
  list_orders_after: ({ cursor, limit = 8 }) => {
    const start = cursor ? data.orders.findIndex((o) => o.id === Number(cursor.slice(2))) + 1 : 0;
    const items = data.orders.slice(start, start + limit);
    return { items, nextCursor: start + limit < data.orders.length ? 'o-' + items[items.length - 1].id : null };
  },
  list_customers: () => ({ customers: data.customers }),
  get_customer: ({ id }) => data.customers.find((c) => c.id === id) ?? fail(`Customer ${id} not found.`),
  get_product: ({ sku }) => data.products.find((p) => p.sku === sku) ?? fail(`Product ${sku} not found.`),
  get_exchange_rate: ({ from, to }) => {
    const rates = { EUR: 1, USD: 1.0825, GBP: 0.8571 };
    return to in rates ? { from, to, rate: rates[to] } : fail(`Unknown currency ${to}.`);
  },
  sync_inventory: ({ skus = [] }) => {
    flakyCalls++;
    return flakyCalls < 3 ? fail('Service busy, try again.') : { synced: skus.length, attempt: flakyCalls };
  },
  send_report: (args) => { reports.push(args); return { id: 'rep-' + reports.length, accepted: true, lines: (args.lines ?? []).length }; },
};
const calls = [];
const tools = Object.fromEntries(Object.entries(impl).map(([name, fn]) => [name, async (args = {}) => {
  calls.push(name);
  return plain(fn(plain(args)));
}]));
module.exports = { tools, calls, reports };
