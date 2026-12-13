// Retry a busy service a few times before giving up.
async function withRetry(task, attempts = 4) {
  let lastError;
  for (let attempt = 1; attempt <= attempts; attempt++) {
    try {
      const value = await task(attempt);
      return { ok: true, value, attempt };
    } catch (error) {
      lastError = error;
      console.warn(`attempt ${attempt} failed: ${error.message}`);
    }
  }
  return { ok: false, error: lastError.message, attempt: attempts };
}

const { data } = await tools.list_orders({ perPage: 5 });
const skus = [...new Set(data.flatMap((o) => o.lines.map((l) => l.sku)))].sort();

const first = await withRetry(() => tools.sync_inventory({ skus }), 2);
const second = first.ok ? first : await withRetry(() => tools.sync_inventory({ skus }), 2);

const failing = await withRetry(async (n) => {
  if (n < 10) throw new RangeError(`not yet (${n})`);
  return n;
}, 3);

return { skus, first: first.ok, second, failing };
