// Read every page of orders and sum the revenue per status.
const perPage = 10;
let page = 1;
let totalPages = 1;
const orders = [];
do {
  const result = await tools.list_orders({ page, perPage });
  orders.push(...result.data);
  totalPages = result.totalPages;
  page++;
} while (page <= totalPages);

const byStatus = {};
for (const order of orders) {
  const entry = (byStatus[order.status] ??= { count: 0, revenue: 0 });
  entry.count += 1;
  entry.revenue += order.total;
}
for (const status of Object.keys(byStatus)) {
  byStatus[status].revenue = Math.round(byStatus[status].revenue * 100) / 100;
}

const paid = byStatus.paid ?? { count: 0, revenue: 0 };
return {
  pagesRead: page - 1,
  orderCount: orders.length,
  byStatus,
  averagePaidOrder: Number((paid.revenue / paid.count).toFixed(2)),
  firstId: orders[0].id,
  lastId: orders.at(-1).id,
};
