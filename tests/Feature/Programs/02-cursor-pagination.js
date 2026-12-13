// Follow a cursor until it ends, and keep large orders only.
const large = [];
let cursor = null;
let requests = 0;
while (true) {
  const { items, nextCursor } = await tools.list_orders_after(cursor ? { cursor, limit: 8 } : { limit: 8 });
  requests++;
  for (const order of items) {
    if (order.total >= 150 && order.status !== 'refunded') {
      large.push({ id: order.id, total: order.total, lines: order.lines.length });
    }
  }
  if (!nextCursor) break;
  cursor = nextCursor;
}

large.sort((a, b) => b.total - a.total || a.id - b.id);
const sum = large.reduce((acc, o) => acc + o.total, 0);
console.log(`Read ${requests} pages, kept ${large.length} orders.`);
return {
  requests,
  top: large.slice(0, 5),
  ids: large.map((o) => o.id),
  sum: +sum.toFixed(2),
  hasMultiLine: large.some((o) => o.lines > 1),
};
