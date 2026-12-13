// Look up customers; some do not exist. Keep going and report the errors.
const wanted = [1, 9, 3, 42, 5];
const found = [];
const errors = [];

for (const id of wanted) {
  try {
    const customer = await tools.get_customer({ id });
    if (!customer.email.includes('@') || customer.email.includes('@@')) {
      throw new TypeError(`Customer ${id} has a bad email: ${customer.email.trim()}`);
    }
    found.push(customer.name);
  } catch (error) {
    errors.push({ id, kind: error.name, message: error.message, isTypeError: error instanceof TypeError });
  } finally {
    console.log(`checked ${id}`);
  }
}

let rateError = null;
try {
  await tools.get_exchange_rate({ from: 'EUR', to: 'XYZ' });
} catch (e) {
  rateError = e instanceof Error ? e.message : String(e);
}

const usd = await tools.get_exchange_rate({ from: 'EUR', to: 'USD' }).catch(() => ({ rate: 1 }));
return { found, errors, rateError, usdRate: usd.rate, summary: `${found.length} ok, ${errors.length} failed` };
