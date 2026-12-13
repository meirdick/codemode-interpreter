// Build a plain text invoice for one order.
async () => {
  const { data } = await tools.list_orders({ page: 2, perPage: 5 });
  const order = data.find((o) => o.lines.length === 3) ?? data[0];
  const customer = await tools.get_customer({ id: order.customerId });
  const products = await Promise.all(order.lines.map((l) => tools.get_product({ sku: l.sku })));

  const money = (n) => n.toLocaleString('en-US', { style: 'currency', currency: 'EUR' });
  const rows = order.lines.map((line, i) => {
    const title = products[i].title.length > 14 ? products[i].title.slice(0, 13) + '…' : products[i].title;
    return `${title.padEnd(15)}${String(line.qty).padStart(3)} x ${money(line.price).padStart(8)} = ${money(line.qty * line.price).padStart(9)}`;
  });
  const width = Math.max(...rows.map((r) => r.length));
  const date = new Date(order.placedAt).toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
  const [first, ...rest] = customer.name.split(' ');

  const lines = [
    `Invoice #${order.id}`.toUpperCase(),
    `For: ${rest.join(' ')}, ${first} <${customer.email.trim().toLowerCase()}>`,
    `Date: ${date}`,
    '-'.repeat(width),
    ...rows,
    '-'.repeat(width),
    `${'Total'.padEnd(width - 9)}${money(order.total).padStart(9)}`,
    `Status: ${order.status[0].toUpperCase()}${order.status.slice(1)}`,
  ];
  return { text: lines.join('\n'), width, lineCount: lines.length };
};
