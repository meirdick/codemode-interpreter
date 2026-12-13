// Fetch every product once, four at a time, then total sales per category.
const { data: orders } = await tools.list_orders({ perPage: 100 });
const skus = [...new Set(orders.flatMap((o) => o.lines.map((l) => l.sku)))];

const chunk = (list, size) => Array.from({ length: Math.ceil(list.length / size) }, (_, i) => list.slice(i * size, i * size + size));
const products = new Map();
for (const group of chunk(skus, 4)) {
  const batch = await Promise.all(group.map(async (sku) => {
    const product = await tools.get_product({ sku });
    return [sku, product];
  }));
  batch.forEach(([sku, product]) => products.set(sku, product));
}

const sales = {};
for (const order of orders.filter((o) => o.status !== 'refunded')) {
  for (const { sku, qty, price } of order.lines) {
    const { category } = products.get(sku);
    sales[category] ??= { units: 0, revenue: 0 };
    sales[category].units += qty;
    sales[category].revenue = Math.round((sales[category].revenue + qty * price) * 100) / 100;
  }
}

const best = Object.entries(sales).sort((a, b) => b[1].revenue - a[1].revenue)[0];
return { productCount: products.size, batches: chunk(skus, 4).length, sales, best: best[0] };
