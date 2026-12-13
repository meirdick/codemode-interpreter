// Clean customer contact data with regular expressions.
const { customers } = await tools.list_customers({});
const emailPattern = /^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}$/i;

const cleaned = customers.map(({ id, name, email, phone }) => {
  const normalized = email.trim().toLowerCase();
  const digits = phone.replace(/\D/g, '');
  const [, user, domain] = normalized.match(/^([^@]+)@(.+)$/) ?? [];
  return {
    id,
    initials: name.split(/\s+/).map((part) => part[0]).join(''),
    email: emailPattern.test(normalized) ? normalized : null,
    user: user ?? null,
    domain: domain?.replace(/^@/, '') ?? null,
    phone: digits.replace(/^(\d{2})(\d)(\d{3})(\d{4})$/, '+$1 $2 $3 $4'),
  };
});

const seen = new Set();
const duplicates = cleaned.filter((c) => c.email && (seen.has(c.email) ? true : (seen.add(c.email), false))).map((c) => c.id);
const domains = cleaned.reduce((acc, c) => {
  const tld = c.domain?.split('.').pop();
  if (tld) acc[tld] = (acc[tld] ?? 0) + 1;
  return acc;
}, {});

const slug = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
return { cleaned: cleaned.slice(0, 3), invalid: cleaned.filter((c) => !c.email).map((c) => c.id), duplicates, domains, slugs: ['Ève Moreau!', '  Dev  Patel '].map(slug) };
