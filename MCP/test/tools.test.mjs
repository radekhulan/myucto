import assert from 'node:assert/strict';
import test from 'node:test';

import { ToolArgumentsError, validateToolArguments } from '../src/tool-args.mjs';
import { TOOLS, TOOLS_BY_NAME } from '../src/tools.mjs';

class FakeClient {
  constructor(responses = {}) {
    this.responses = responses;
    this.calls = [];
  }

  response(method, path) {
    return this.responses[`${method} ${path}`] ?? { ok: true };
  }

  async get(path, query, tool) {
    this.calls.push({ method: 'GET', path, query, tool });
    return this.response('GET', path);
  }

  async post(path, body, tool) {
    this.calls.push({ method: 'POST', path, body, tool });
    return this.response('POST', path);
  }

  async postRead(path, body, tool) {
    this.calls.push({ method: 'POST_READ', path, body, tool });
    return this.response('POST_READ', path);
  }

  async put(path, body, tool) {
    this.calls.push({ method: 'PUT', path, body, tool });
    return this.response('PUT', path);
  }

  async patch(path, body, tool) {
    this.calls.push({ method: 'PATCH', path, body, tool });
    return this.response('PATCH', path);
  }

  async del(path, tool, query) {
    this.calls.push({ method: 'DELETE', path, query, tool });
    return this.response('DELETE', path);
  }
}

const tool = (name) => {
  const found = TOOLS_BY_NAME.get(name);
  assert.ok(found, `Nástroj ${name} musí existovat.`);
  return found;
};

test('katalog má unikátní názvy a nové domény', () => {
  assert.equal(new Set(TOOLS.map(({ name }) => name)).size, TOOLS.length);
  for (const name of [
    'save_project', 'project_profitability', 'get_document', 'link_document',
    'save_logbook_car', 'save_logbook_trip', 'save_logbook_fueling', 'logbook_summary',
    'list_payroll_people', 'get_payroll_person', 'change_payroll_salary',
    'list_payroll_components', 'create_payroll_input', 'get_payroll_salary_result',
    'save_payroll_time_entry', 'create_payroll_absence',
  ]) {
    assert.ok(TOOLS_BY_NAME.has(name), name);
  }
  assert.equal(tool('project_profitability').write, false);
  assert.equal(tool('logbook_summary').write, false);
  assert.equal(tool('delete_logbook_trip').destructive, true);
  assert.equal(tool('get_payroll_salary_result').write, false);
  assert.equal(tool('change_payroll_salary').write, true);
  for (const forbidden of [
    'calculate_payroll_run', 'approve_payroll_run', 'post_payroll_run',
    'prepare_payroll_payments', 'close_payroll_run', 'send_payroll_submission',
    'decide_payroll_absence', 'cancel_payroll_absence',
  ]) {
    assert.equal(TOOLS_BY_NAME.has(forbidden), false, forbidden);
  }
});

test('kontrola skladového účetnictví čte jen k zadanému datu', async () => {
  const client = new FakeClient();
  const report = tool('stock_accounting_report');
  const args = { date: '2099-12-31' };
  await report.run(client, validateToolArguments(report, args), report.name);
  assert.equal(report.write, false);
  assert.deepEqual(client.calls, [
    { method: 'GET', path: '/stock/reports/accounting', query: args, tool: report.name },
  ]);
});

test('ocenění skladu předává volitelný filtr kategorie', async () => {
  const client = new FakeClient();
  const valuation = tool('stock_valuation');
  const args = { warehouse_id: 3, date: '2099-01-31' };
  await valuation.run(client, validateToolArguments(valuation, { ...args, category_id: 7 }), valuation.name);
  await valuation.run(client, validateToolArguments(valuation, args), valuation.name);
  assert.deepEqual(client.calls, [
    { method: 'GET', path: '/stock/reports/valuation', query: { ...args, category_id: 7 }, tool: valuation.name },
    { method: 'GET', path: '/stock/reports/valuation', query: { ...args, category_id: undefined }, tool: valuation.name },
  ]);
  assert.throws(() => validateToolArguments(valuation, { category_id: 0 }), ToolArgumentsError);
});

test('změna mzdy od data posílá jen povolená pole do nové verze', async () => {
  const client = new FakeClient({
    'GET /payroll/people/7': {
      person: {
        id: 7,
        employments: [{
          id: 11,
          row_version: 4,
          monthly_gross_minor: 5000000,
          terms: [{
            id: 20,
            effective_from: '2026-01-01',
            effective_to: null,
            planned_start_on: '2026-01-01',
            weekly_hours: '40.00',
            workload_basis_points: 10000,
            social_insurance_participation: 'automatic',
            health_insurance_participation: 'automatic',
            tax_regime: 'advance',
            tax_declaration_signed: true,
            is_primary: true,
          }],
        }],
      },
    },
  });

  await tool('change_payroll_salary').run(client, {
    employee_id: 7,
    employment_id: 11,
    change_kind: 'new_terms',
    effective_from: '2026-09-01',
    monthly_gross_minor: 5500000,
    reason: 'Navýšení sjednané mzdy',
  }, 'change_payroll_salary');

  assert.deepEqual(client.calls.map(({ method, path }) => [method, path]), [
    ['GET', '/payroll/people/7'],
    ['PUT', '/payroll/employments/11/terms'],
  ]);
  assert.deepEqual(client.calls[1].body, {
    change_reason: 'Navýšení sjednané mzdy',
    row_version: 4,
    monthly_gross_minor: 5500000,
    effective_from: '2026-09-01',
  });
});

test('oprava mzdy používá aktuální verzi bez data účinnosti', async () => {
  const client = new FakeClient({
    'GET /payroll/people/7': {
      person: { id: 7, employments: [{ id: 11, row_version: 4 }] },
    },
  });

  await tool('change_payroll_salary').run(client, {
    employee_id: 7,
    employment_id: 11,
    change_kind: 'correction',
    monthly_gross_minor: 5500000,
    reason: 'Oprava chybně zadané mzdy',
  }, 'change_payroll_salary');

  assert.deepEqual(client.calls.map(({ method, path }) => [method, path]), [
    ['GET', '/payroll/people/7'],
    ['PATCH', '/payroll/employments/11/terms/current'],
  ]);
  assert.deepEqual(client.calls[1].body, {
    change_reason: 'Oprava chybně zadané mzdy',
    row_version: 4,
    monthly_gross_minor: 5500000,
  });
});

test('výsledek mzdy se dohledá přes nejnovější revizi měsíce', async () => {
  const client = new FakeClient({
    'GET /payroll/runs': { runs: [{ id: 3, revision_id: 19, period_start: '2026-08-01' }] },
    'GET /payroll/revisions/19/net-results/7': { net_result: { net_pay_minor: 4123400 } },
  });

  const result = await tool('get_payroll_salary_result').run(client, {
    employee_id: 7,
    period: '2026-08',
  }, 'get_payroll_salary_result');

  assert.equal(result.net_result.net_pay_minor, 4123400);
  assert.deepEqual(client.calls[0].query, { period: '2026-08', limit: 200, offset: 0 });
  assert.equal(client.calls[1].path, '/payroll/revisions/19/net-results/7');
});

test('úprava zakázky zachová nezadaná pole úplného PUT payloadu', async () => {
  const current = {
    client_id: 8,
    name: 'Původní zakázka',
    status: 'active',
    payment_due_days: 14,
    billing_emails: [{ email: 'billing@example.test', position: 1 }],
    billing_emails_mode: 'replace',
  };
  const client = new FakeClient({ 'GET /projects/42': current });

  await tool('save_project').run(client, { id: 42, name: 'Nový název' }, 'save_project');

  assert.deepEqual(client.calls.map(({ method, path }) => [method, path]), [
    ['GET', '/projects/42'],
    ['PUT', '/projects/42'],
  ]);
  assert.deepEqual(client.calls[1].body, { ...current, name: 'Nový název' });
});

test('nová zakázka vyžaduje klienta, název a splatnost', async () => {
  const client = new FakeClient();
  await assert.rejects(
    tool('save_project').run(client, { name: 'Neúplná' }, 'save_project'),
    /client_id, payment_due_days/,
  );
  assert.equal(client.calls.length, 0);
});

test('detail dokumentu načte vytěžený text jen na výslovné vyžádání', async () => {
  const client = new FakeClient({
    'GET /documents/7': { id: 7, title: 'Smlouva' },
    'GET /documents/7/text': { content: 'Vytěžený text', has_more: false },
  });

  const result = await tool('get_document').run(client, {
    id: 7,
    include_text: true,
    text_offset: 100,
    text_max_chars: 5000,
  }, 'get_document');

  assert.equal(result.extracted_text.content, 'Vytěžený text');
  assert.deepEqual(client.calls[1], {
    method: 'GET',
    path: '/documents/7/text',
    query: { offset: 100, max_chars: 5000 },
    tool: 'get_document',
  });
});

test('odpojení dokumentu vyžaduje potvrzení a posílá vazbu v query', async () => {
  const preview = { id: 7, title: 'Smlouva' };
  const client = new FakeClient({ 'GET /documents/7': preview });
  const args = { id: 7, entity_type: 'project', entity_id: 42 };

  await assert.rejects(tool('unlink_document').run(client, args, 'unlink_document'), /NEPROVEDENO/);
  assert.equal(client.calls.some(({ method }) => method === 'DELETE'), false);

  await tool('unlink_document').run(client, { ...args, confirm: true }, 'unlink_document');
  assert.deepEqual(client.calls.at(-1), {
    method: 'DELETE',
    path: '/documents/7/links',
    query: { entity_type: 'project', entity_id: 42 },
    tool: 'unlink_document',
  });
});

test('AI nesmí založit jízdu bez výslovně vybrané kategorie', async () => {
  const client = new FakeClient();
  await assert.rejects(
    tool('save_logbook_trip').run(client, {
      car_id: 3,
      trip_date: '2026-08-24',
      distance_km: 25,
    }, 'save_logbook_trip'),
    /category_id/,
  );
  assert.equal(client.calls.length, 0);

  await tool('save_logbook_trip').run(client, {
    car_id: 3,
    trip_date: '2026-08-24',
    category_id: 2,
    distance_km: 25,
    origin: 'Praha',
    destination: 'Kolín',
  }, 'save_logbook_trip');
  assert.equal(client.calls[0].path, '/logbook/trips');
});

test('úprava tankování zachová původní hodnoty', async () => {
  const current = {
    car_id: 3,
    fueled_date: '2026-08-20',
    fuel_type: 'diesel',
    quantity: 40,
    unit: 'l',
    unit_price: 38,
    amount_with_vat: 1520,
    currency: 'CZK',
    station: 'Původní stanice',
  };
  const client = new FakeClient({ 'GET /logbook/fuelings/9': current });

  await tool('save_logbook_fueling').run(client, { id: 9, station: 'Nová stanice' }, 'save_logbook_fueling');
  assert.deepEqual(client.calls[1].body, { ...current, station: 'Nová stanice' });
});

test('filtry dodavatele a nepřiřazeného vozidla patří k tankování', async () => {
  const client = new FakeClient();
  await tool('list_logbook_fuelings').run(client, {
    vendor_id: 18,
    unassigned: true,
  }, 'list_logbook_fuelings');

  assert.equal(client.calls[0].path, '/logbook/fuelings');
  assert.equal(client.calls[0].query.vendor_id, 18);
  assert.equal(client.calls[0].query.unassigned, 1);
  assert.equal(tool('list_logbook_trips').inputSchema.properties.vendor_id, undefined);
});

test('dávkový detail zboží používá čtecí POST a omezené schéma', async () => {
  const client = new FakeClient();
  const batch = tool('get_products_batch');

  await batch.run(client, {
    ids: [11, 12],
    fields: ['sku', 'availability'],
    locales: ['cs', 'en'],
    currencies: ['CZK'],
    warehouse_ids: [3],
  }, 'get_products_batch');

  assert.equal(batch.write, false);
  assert.equal(batch.inputSchema.properties.ids.maxItems, 500);
  assert.equal(batch.inputSchema.properties.ids.uniqueItems, true);
  assert.equal(batch.inputSchema.properties.fields.minItems, 1);
  assert.equal(batch.inputSchema.properties.locales.maxItems, 20);
  assert.equal(batch.inputSchema.properties.locales.minItems, 1);
  assert.equal(batch.inputSchema.properties.locales.items.pattern, '^[a-z]{2}(?:-[A-Z]{2})?$');
  assert.equal(batch.inputSchema.properties.currencies.maxItems, 10);
  assert.equal(batch.inputSchema.properties.currencies.minItems, 1);
  assert.equal(batch.inputSchema.properties.currencies.items.pattern, '^[A-Za-z]{3}$');
  assert.equal(batch.inputSchema.properties.warehouse_ids.maxItems, 50);
  assert.equal(batch.inputSchema.properties.warehouse_ids.minItems, 1);
  assert.deepEqual(client.calls, [{
    method: 'POST_READ',
    path: '/catalog/products/batch',
    body: {
      ids: [11, 12],
      fields: ['sku', 'availability'],
      locales: ['cs', 'en'],
      currencies: ['CZK'],
      warehouse_ids: [3],
    },
    tool: 'get_products_batch',
  }]);
});

test('dávkové ceny posílají výchozí měnu CZK čtecím POSTem', async () => {
  const client = new FakeClient();

  await tool('get_product_prices_batch').run(client, {
    items: [{ id: 11, qty: '2.5' }, { id: 12, qty: '1' }],
    on_date: '2026-09-09',
  }, 'get_product_prices_batch');

  assert.equal(tool('get_product_prices_batch').write, false);
  assert.equal(tool('get_product_prices_batch').inputSchema.properties.items.maxItems, 500);
  assert.equal(
    tool('get_product_prices_batch').inputSchema.properties.items.items.properties.qty.pattern,
    '^[0-9]{1,11}(?:\\.[0-9]{1,3})?$',
  );
  assert.deepEqual(client.calls, [{
    method: 'POST_READ',
    path: '/catalog/prices/batch',
    body: {
      items: [{ id: 11, qty: '2.5' }, { id: 12, qty: '1' }],
      currency: 'CZK',
      on_date: '2026-09-09',
    },
    tool: 'get_product_prices_batch',
  }]);
});

test('katalogové filtry a průběh úlohy používají čtecí API', async () => {
  const client = new FakeClient();
  await tool('list_products').run(client, { manufacturer_id: 2, vendor_id: 3, category_id: 4, tag_ids: [5, 6], missing: ['image'], active: false }, 'list_products');
  assert.equal(client.calls[0].query.manufacturer_id, 2);
  assert.equal(client.calls[0].query.vendor_id, 3);
  assert.equal(client.calls[0].query.category_id, 4);
  assert.equal(client.calls[0].query.tag_ids, '5,6');
  assert.equal(client.calls[0].query.missing, 'image');
  assert.equal(client.calls[0].query.active, 0);
  await tool('get_catalog_facets').run(client, { manufacturer_id: 2, limit: 50 }, 'get_catalog_facets');
  assert.equal(client.calls[1].path, '/catalog/facets');
  assert.equal(client.calls[1].query.limit, 50);
  await tool('get_catalog_job').run(client, { id: 7 }, 'get_catalog_job');
  assert.equal(client.calls[2].path, '/eshop/jobs/7');
  assert.equal(tool('get_catalog_facets').write, false);
  assert.equal(tool('get_catalog_job').write, false);
});

test('cenové hladiny, balení, individuální ceny a ceník jsou jen ke čtení', () => {
  for (const name of [
    'get_product_packaging', 'get_product_customer_prices', 'get_product_price_levels',
    'quote_product_prices', 'list_price_levels', 'get_price_level', 'list_packaging_units',
    'list_sales_currencies', 'list_eshop_locales', 'list_currencies',
    'get_product_tracking', 'list_stock_locations',
    'list_sales_orders', 'get_sales_order', 'sales_order_shortages',
    'list_cycle_counts', 'get_cycle_count',
    'list_price_list_items', 'get_price_list_item', 'resolve_price_list_item',
  ]) {
    assert.equal(tool(name).write, false, name);
    assert.equal(tool(name).destructive, undefined, name);
  }
  // Odkaz z popisu jiného nástroje musí vést na existující nástroj.
  assert.match(tool('purchase_orders_create').inputSchema.properties.currency_id.description, /list_currencies/);
});

test('úprava poznámky objednávky nepřepisuje řádky ani zbytek hlavičky', async () => {
  const client = new FakeClient();
  const update = tool('purchase_orders_update');
  await update.run(client, validateToolArguments(update, { id: 8, note: 'Ráno' }), update.name);
  assert.deepEqual(client.calls, [{ method: 'PUT', path: '/stock/purchase-orders/8', body: { note: 'Ráno' }, tool: update.name }]);
});

test('nacenění pro odběratele volá čtecí POST s výchozí měnou CZK', async () => {
  const client = new FakeClient();
  const quote = tool('quote_product_prices');

  await quote.run(client, {
    client_id: 8,
    date: '2026-09-13',
    lines: [{ stock_item_id: 11, quantity: '10', unit: 'KT' }],
  }, 'quote_product_prices');

  assert.equal(quote.inputSchema.properties.lines.maxItems, 500);
  assert.deepEqual(quote.inputSchema.required, ['lines']);
  assert.deepEqual(client.calls, [{
    method: 'POST_READ',
    path: '/stock/items/quote',
    body: {
      client_id: 8,
      date: '2026-09-13',
      currency: 'CZK',
      lines: [{ stock_item_id: 11, quantity: '10', unit: 'KT' }],
    },
    tool: 'quote_product_prices',
  }]);
});

test('detail cenové hladiny přidá pravidla, jen když nejsou výslovně vypnutá', async () => {
  const client = new FakeClient({
    'GET /eshop/price-levels/3': { id: 3, code: 'GOLD', name: 'Gold' },
    'GET /eshop/price-levels/3/rules': [{ id: 1, match_type: 'category', match_id: 4 }],
  });

  const withRules = await tool('get_price_level').run(client, { id: 3 }, 'get_price_level');
  assert.deepEqual(withRules.rules, [{ id: 1, match_type: 'category', match_id: 4 }]);
  assert.equal(withRules.code, 'GOLD');

  const bare = await tool('get_price_level').run(client, { id: 3, include_rules: false }, 'get_price_level');
  assert.equal(bare.rules, undefined);
  assert.deepEqual(client.calls.map(({ path }) => path), [
    '/eshop/price-levels/3', '/eshop/price-levels/3/rules', '/eshop/price-levels/3',
  ]);
});

test('skladové čtecí nástroje posílají správné cesty a filtry', async () => {
  const client = new FakeClient();
  await tool('get_product_packaging').run(client, { id: 5 }, 'get_product_packaging');
  await tool('get_product_customer_prices').run(client, { id: 5 }, 'get_product_customer_prices');
  await tool('get_product_price_levels').run(client, { id: 5 }, 'get_product_price_levels');
  await tool('list_price_levels').run(client, { active_only: true }, 'list_price_levels');
  await tool('list_sales_orders').run(client, {
    query: 'OBJ-1', fulfillment_status: 'reserved', shortage: true, limit: 20,
  }, 'list_sales_orders');
  await tool('resolve_price_list_item').run(client, {
    id: 9, currency_id: 2, client_id: 8, prices_include_vat: true,
  }, 'resolve_price_list_item');
  await tool('list_price_list_items').run(client, { currency: 'EUR', prices_include_vat: false }, 'list_price_list_items');

  assert.deepEqual(client.calls.map(({ path }) => path), [
    '/stock/items/5/packaging',
    '/stock/items/5/customer-prices',
    '/stock/items/5/price-levels',
    '/eshop/price-levels',
    '/stock/sales-orders',
    '/price-list-items/9/resolve',
    '/price-list-items',
  ]);
  assert.equal(client.calls[3].query.active, true);
  assert.deepEqual(client.calls[4].query, {
    q: 'OBJ-1',
    commercial_status: undefined,
    payment_status: undefined,
    fulfillment_status: 'reserved',
    shortage: true,
    limit: 20,
    offset: undefined,
  });
  assert.equal(client.calls[5].query.currency_id, 2);
  assert.equal(client.calls[5].query.client_id, 8);
  assert.equal(client.calls[6].query.currency, 'EUR');
  assert.equal(client.calls[6].query.prices_include_vat, 0);
});

// ── Úprava konceptu faktury (#112) ─────────────────────────────────────────

const draftInvoice = (overrides = {}) => ({
  id: 42,
  status: 'draft',
  invoice_type: 'invoice',
  client_id: 8,
  project_id: 3,
  issue_date: '2026-09-30',
  tax_date: '2026-09-30',
  due_date: '2026-10-14',
  currency_id: 1,
  currency: 'CZK',
  reverse_charge: false,
  prices_include_vat: false,
  language: 'cs',
  note_above_items: null,
  note_below_items: 'Děkujeme',
  discount_percent: 10,
  payment_method: 'bank_transfer',
  rounding_mode: 'none',
  varsymbol: null,
  vat_classification_code: '1',
  items: [
    {
      id: 101, description: 'Licence', quantity: 1, duration_minutes: null, unit: 'ks',
      unit_price_without_vat: 12000, vat_rate_id: 1, order_index: 0, item_kind: 'standard',
      vat_classification_code: '1', stock_item_id: null, warehouse_id: null,
      small_asset_id: null, asset_id: null, accrual_from: '2026-10-01', accrual_to: '2027-09-30',
      oss_applicable: false, oss_consumer_country: null, total_with_vat: 14520,
      revenue_account_code: '604.100', counter_account_code: '315', posting_rule_key: 'licence.sw',
      seller_item_code: 'LIC-1', manual_price: false,
    },
    {
      id: 102, description: 'Konzultace', quantity: 2, duration_minutes: 120, unit: 'h',
      unit_price_without_vat: 1500, vat_rate_id: 1, order_index: 1, item_kind: 'standard',
      vat_classification_code: '1', stock_item_id: null, warehouse_id: null,
      small_asset_id: null, asset_id: null, accrual_from: null, accrual_to: null,
      oss_applicable: false, oss_consumer_country: null,
      linked_work_report_id: 77, work_report_billing_key: 'band:1',
    },
    {
      id: 103, description: 'E-kniha', quantity: 1, duration_minutes: null, unit: 'ks',
      unit_price_without_vat: 300, vat_rate_id: 5, order_index: 2, item_kind: 'standard',
      vat_classification_code: null, stock_item_id: 9, warehouse_id: 2,
      small_asset_id: null, asset_id: null, accrual_from: null, accrual_to: null,
      oss_applicable: true, oss_consumer_country: 'DE', oss_rate_type: 'reduced',
      oss_supply_type: 'services', oss_needs_manual_review: false,
    },
    { id: 104, description: 'Sleva 10 %', quantity: 1, unit: 'ks', unit_price_without_vat: -1230,
      vat_rate_id: 1, order_index: 3, item_kind: 'discount' },
  ],
  ...overrides,
});

const draftClient = (invoice = draftInvoice()) => new FakeClient({
  'GET /invoices/42': invoice,
  'PUT /invoices/42': { id: 42, status: 'draft', total_with_vat: 9999 },
});

const putOf = (client) => {
  const puts = client.calls.filter((call) => call.method === 'PUT');
  assert.equal(puts.length, 1, 'Má proběhnout právě jeden PUT.');
  assert.equal(puts[0].path, '/invoices/42');
  return puts[0].body;
};

test('úpravy konceptu jsou zápisové a odebrání položky vyžaduje potvrzení', () => {
  for (const name of ['update_invoice', 'add_invoice_item', 'update_invoice_item', 'remove_invoice_item']) {
    assert.equal(tool(name).write, true, name);
  }
  assert.equal(tool('remove_invoice_item').destructive, true);
  assert.equal(tool('update_invoice_item').destructive, undefined);
  // Textový řádek (`kind: "text"`) potřebuje jen popis; ostatní pole hlídá nástroj sám.
  assert.deepEqual(tool('add_invoice_item').inputSchema.required, ['description']);
  assert.ok(tool('remove_invoice_item').inputSchema.properties.confirm);
});

test('změna ceny jedné položky zachová ostatní řádky i jejich skrytá pole', async () => {
  const client = draftClient();
  const result = await tool('update_invoice_item').run(client, {
    invoice_id: 42, row: 1, unit_price_without_vat: 1800,
  }, 'update_invoice_item');

  const body = putOf(client);
  // Hlavička jde celá, jinak by ji PUT přepsal výchozími hodnotami.
  assert.equal(body.client_id, 8);
  assert.equal(body.project_id, 3);
  assert.equal(body.currency_id, 1);
  assert.equal(body.note_below_items, 'Děkujeme');
  assert.equal(body.discount_percent, 10);
  assert.equal(body.exchange_rate, undefined, 'Kurz se bez pokynu neposílá, jinak by se zamkl.');
  // Slevový řádek generuje server, zpět se neposílá.
  assert.equal(body.items.length, 3);
  // BEZ OPRAVY PADÁ: účty, předkontace, kód zboží a vazba na výkaz se při úpravě konceptu ztrácely.
  assert.deepEqual(body.items[0], {
    id: 101, description: 'Licence', quantity: 1, duration_minutes: null, unit: 'ks',
    unit_price_without_vat: 1800, vat_rate_id: 1, order_index: 0, item_kind: 'standard', vat_classification_code: '1',
    stock_item_id: null, warehouse_id: null, small_asset_id: null, asset_id: null,
    accrual_from: '2026-10-01', accrual_to: '2027-09-30',
    oss_applicable: false, oss_consumer_country: null,
    revenue_account_code: '604.100', counter_account_code: '315', posting_rule_key: 'licence.sw',
    seller_item_code: 'LIC-1', manual_price: false,
  });
  assert.equal(body.items[1].linked_work_report_id, 77);
  assert.equal(body.items[1].work_report_billing_key, 'band:1');
  assert.equal(body.items[1].id, 102);
  assert.equal(body.items[1].duration_minutes, 120);
  assert.equal(body.items[2].oss_consumer_country, 'DE');
  assert.equal(body.items[2].oss_rate_type, 'reduced');
  assert.equal(body.items[2].stock_item_id, 9);
  assert.equal(body.items[2].warehouse_id, 2);
  assert.equal(body.items[2].order_index, 2);
  assert.equal(result.row, 1);
  assert.equal(result.before.unit_price_without_vat, 12000);
  assert.deepEqual(result.invoice, { id: 42, status: 'draft', total_with_vat: 9999 });
});

test('změna sazby nechá server odvodit zařazení jen u upravené položky', async () => {
  const client = draftClient();
  await tool('update_invoice_item').run(client, { invoice_id: 42, item_id: 103, vat_rate_id: 1 }, 'update_invoice_item');

  const body = putOf(client);
  assert.equal(body.items[2].vat_rate_id, 1);
  assert.equal('vat_classification_code' in body.items[2], false);
  assert.equal('oss_applicable' in body.items[2], false);
  assert.equal('oss_consumer_country' in body.items[2], false);
  assert.equal(body.items[2].stock_item_id, 9);
  assert.equal(body.items[0].vat_classification_code, '1');
  assert.equal(body.items[0].oss_applicable, false);
});

test('změna množství časové položky přepočítá délku v minutách', async () => {
  const client = draftClient();
  await tool('update_invoice_item').run(client, { invoice_id: 42, row: 2, quantity: 3.5 }, 'update_invoice_item');
  const body = putOf(client);
  assert.equal(body.items[1].quantity, 3.5);
  assert.equal(body.items[1].duration_minutes, 210);
});

test('prázdný text zruší časové rozlišení položky', async () => {
  const client = draftClient();
  await tool('update_invoice_item').run(client, { invoice_id: 42, row: 1, accrual_from: '', accrual_to: '' }, 'update_invoice_item');
  const body = putOf(client);
  assert.equal(body.items[0].accrual_from, null);
  assert.equal(body.items[0].accrual_to, null);
});

test('přidání položky ji vloží na zadané místo a přečísluje pořadí', async () => {
  const client = draftClient();
  const result = await tool('add_invoice_item').run(client, {
    invoice_id: 42, description: 'Doprava', quantity: 1, unit_price_without_vat: 350, vat_rate_id: 1, position: 2,
  }, 'add_invoice_item');

  const body = putOf(client);
  assert.deepEqual(body.items.map((item) => [item.description, item.order_index]), [
    ['Licence', 0], ['Doprava', 1], ['Konzultace', 2], ['E-kniha', 3],
  ]);
  // Nová položka nemá OSS ani klasifikaci, ty odvodí server.
  assert.deepEqual(body.items[1], {
    description: 'Doprava', quantity: 1, unit: 'ks', unit_price_without_vat: 350, vat_rate_id: 1, order_index: 1,
  });
  assert.equal(body.items[0].accrual_to, '2027-09-30');
  assert.equal(result.added.row, 2);
});

test('odebrání položky bez potvrzení nic nezmění', async () => {
  const client = draftClient();
  await assert.rejects(
    tool('remove_invoice_item').run(client, { invoice_id: 42, row: 3 }, 'remove_invoice_item'),
    /NEPROVEDENO.*E-kniha/s,
  );
  assert.equal(client.calls.some((call) => call.method === 'PUT'), false);
});

test('odebrání položky s potvrzením pošle zbylé řádky beze změny', async () => {
  const client = draftClient();
  const result = await tool('remove_invoice_item').run(client, { invoice_id: 42, row: 3, confirm: true }, 'remove_invoice_item');
  const body = putOf(client);
  assert.deepEqual(body.items.map((item) => item.description), ['Licence', 'Konzultace']);
  assert.equal(body.items[0].accrual_from, '2026-10-01');
  assert.equal(result.removed.description, 'E-kniha');
});

const textRow = (overrides = {}) => ({
  id: 104, description: 'Oddíl B: montáž', quantity: 0, duration_minutes: null, unit: '',
  unit_price_without_vat: 0, vat_rate_id: 1, order_index: 3, item_kind: 'text',
  vat_classification_code: null, stock_item_id: null, warehouse_id: null,
  small_asset_id: null, asset_id: null, accrual_from: null, accrual_to: null,
  oss_applicable: false, oss_consumer_country: null, ...overrides,
});

test('textový řádek přežije úpravu jiné položky jako textový', async () => {
  const invoice = draftInvoice();
  invoice.items = [...invoice.items, textRow()];
  const client = draftClient(invoice);
  await tool('update_invoice_item').run(client, { invoice_id: 42, row: 1, unit_price_without_vat: 1800 }, 'update_invoice_item');

  const body = putOf(client);
  assert.equal(body.items.length, 4);
  assert.equal(body.items[3].item_kind, 'text');
  assert.equal(body.items[3].description, 'Oddíl B: montáž');
});

test('textový řádek se přidá jen s popisem na zadané místo', async () => {
  const client = draftClient();
  const result = await tool('add_invoice_item').run(client, {
    invoice_id: 42, kind: 'text', description: '  Materiál  ', position: 2,
  }, 'add_invoice_item');

  const body = putOf(client);
  assert.deepEqual(body.items[1], { item_kind: 'text', description: 'Materiál', order_index: 1 });
  assert.equal(body.items.length, 4);
  assert.equal(result.added.row, 2);
});

test('běžná položka bez množství, ceny nebo sazby se nepřidá', async () => {
  for (const missing of ['quantity', 'unit_price_without_vat', 'vat_rate_id']) {
    const args = { invoice_id: 42, description: 'Doprava', quantity: 1, unit_price_without_vat: 350, vat_rate_id: 1 };
    delete args[missing];
    const client = draftClient();
    await assert.rejects(tool('add_invoice_item').run(client, args, 'add_invoice_item'), new RegExp(missing === 'quantity' ? 'Množství' : missing === 'vat_rate_id' ? 'sazb' : 'cen', 'i'), missing);
    assert.equal(client.calls.some((call) => call.method === 'PUT'), false, missing);
  }
});

test('textovému řádku jde změnit jen text', async () => {
  const invoice = draftInvoice();
  invoice.items = [...invoice.items, textRow()];
  const client = draftClient(invoice);
  await assert.rejects(
    tool('update_invoice_item').run(client, { invoice_id: 42, row: 4, quantity: 2 }, 'update_invoice_item'),
    /Textový řádek/,
  );
  assert.equal(client.calls.some((call) => call.method === 'PUT'), false);

  await tool('update_invoice_item').run(client, { invoice_id: 42, row: 4, description: 'Oddíl C' }, 'update_invoice_item');
  assert.equal(putOf(client).items[3].description, 'Oddíl C');
});

test('poslední položku vedle textových řádků odebrat nejde', async () => {
  const invoice = draftInvoice();
  invoice.items = [invoice.items[0], textRow()];
  const client = draftClient(invoice);
  await assert.rejects(
    tool('remove_invoice_item').run(client, { invoice_id: 42, row: 1, confirm: true }, 'remove_invoice_item'),
    /jen tuto položku/,
  );
  assert.equal(client.calls.some((call) => call.method === 'PUT'), false);
});

test('jedinou položku odebrat nejde', async () => {
  const single = draftInvoice();
  single.items = [single.items[0]];
  const client = draftClient(single);
  await assert.rejects(
    tool('remove_invoice_item').run(client, { invoice_id: 42, row: 1, confirm: true }, 'remove_invoice_item'),
    /jen tuto položku/,
  );
  assert.equal(client.calls.some((call) => call.method === 'PUT'), false);
});

test('úprava hlavičky změní jen zadaná pole a zachová položky', async () => {
  const client = draftClient();
  const result = await tool('update_invoice').run(client, {
    invoice_id: 42, due_date: '2026-10-28', note: 'Splatnost prodloužena',
  }, 'update_invoice');

  const body = putOf(client);
  assert.deepEqual(body, { due_date: '2026-10-28', note_below_items: 'Splatnost prodloužena' });
  assert.deepEqual(result.changed, { due_date: '2026-10-28', note_below_items: 'Splatnost prodloužena' });
});

test('změna DUZP nechá server znovu odvodit zařazení všech položek', async () => {
  const client = draftClient();
  await tool('update_invoice').run(client, { invoice_id: 42, tax_date: '2027-01-05' }, 'update_invoice');
  const body = putOf(client);
  for (const item of body.items) {
    assert.equal('vat_classification_code' in item, false);
    assert.equal('oss_applicable' in item, false);
  }
  assert.equal(body.items[0].accrual_from, '2026-10-01');
});

/** BEZ OPRAVY PADÁ: MCP poslal kód měny bez `currency_id` a server doplnil uloženou měnu, změna se tiše neprovedla. */
test('změna měny pošle kód s currency_id null a zakázku jde odebrat nulou', async () => {
  const client = draftClient();
  await tool('update_invoice').run(client, { invoice_id: 42, currency: 'eur', project_id: 0 }, 'update_invoice');
  const body = putOf(client);
  assert.equal(body.currency, 'EUR');
  assert.equal(body.currency_id, null);
  assert.equal(body.project_id, null);
});

test('stejná měna se jako změna neposílá', async () => {
  const client = draftClient();
  await tool('update_invoice').run(client, { invoice_id: 42, currency: 'czk', due_date: '2026-11-01' }, 'update_invoice');
  const body = putOf(client);
  assert.equal('currency_id' in body, false);
  assert.equal('currency' in body, false);
});

/** BEZ OPRAVY PADÁ: hlavička nesla uložený kód DPH i po změně přenesené povinnosti a server ho nepřepočítal. */
test('změna přenesené povinnosti nepošle starý kód DPH hlavičky ani položek', async () => {
  const client = draftClient();
  await tool('update_invoice').run(client, { invoice_id: 42, reverse_charge: true }, 'update_invoice');
  const body = putOf(client);
  assert.equal('vat_classification_code' in body, false);
  assert.equal('vat_classification_code' in body.items[0], false);
  assert.equal(body.items[0].revenue_account_code, '604.100', 'Účty položek odvozování nezahodí.');
});

test('změna kategorie tržby nepošle starý text kategorie', async () => {
  const client = draftClient(draftInvoice({ revenue_category: 'Stará', revenue_category_id: 4 }));
  await tool('update_invoice').run(client, { invoice_id: 42, revenue_category_id: 5 }, 'update_invoice');
  const body = putOf(client);
  assert.equal(body.revenue_category_id, 5);
  assert.equal('revenue_category' in body, false);
});

test('účet, předkontaci a kód DPH položky jde nastavit i zrušit prázdným textem', async () => {
  const client = draftClient();
  await tool('update_invoice_item').run(client, {
    invoice_id: 42, row: 1, revenue_account_code: '', posting_rule_key: 'licence.hw', vat_classification_code: '1m',
  }, 'update_invoice_item');
  const body = putOf(client);
  assert.equal(body.items[0].revenue_account_code, null);
  assert.equal(body.items[0].posting_rule_key, 'licence.hw');
  assert.equal(body.items[0].vat_classification_code, '1m');
  assert.equal(body.items[0].counter_account_code, '315');
});

test('pokladnu jde vybrat jen k platbě v hotovosti', async () => {
  const client = draftClient();
  await assert.rejects(
    tool('update_invoice').run(client, { invoice_id: 42, cash_register_id: 3 }, 'update_invoice'),
    /jen k platbě v hotovosti/,
  );
  await tool('update_invoice').run(client, {
    invoice_id: 42, payment_method: 'cash', cash_register_id: 3, rounding_mode: 'whole_czk', number_series_id: 6,
  }, 'update_invoice');
  const body = putOf(client);
  assert.equal(body.payment_method, 'cash');
  assert.equal(body.cash_register_id, 3);
  assert.equal(body.rounding_mode, 'whole_czk');
  assert.equal(body.number_series_id, 6);
});

test('vystavenou fakturu úpravy odmítnou ještě před zápisem', async () => {
  for (const [name, args] of [
    ['update_invoice', { invoice_id: 42, due_date: '2026-11-01' }],
    ['add_invoice_item', { invoice_id: 42, description: 'X', quantity: 1, unit_price_without_vat: 1, vat_rate_id: 1 }],
    ['update_invoice_item', { invoice_id: 42, row: 1, quantity: 2 }],
    ['remove_invoice_item', { invoice_id: 42, row: 1, confirm: true }],
  ]) {
    const client = draftClient(draftInvoice({ status: 'issued', varsymbol: '20260042' }));
    await assert.rejects(tool(name).run(client, args, name), /není koncept.*dobropis/s, name);
    assert.equal(client.calls.some((call) => call.method === 'PUT'), false, name);
  }
});

test('koncept podle odběratele: při více konceptech se nehádá', async () => {
  const client = new FakeClient({
    'GET /clients': { data: [{ id: 8, company_name: 'ACME s.r.o.' }] },
    'GET /invoices': { data: [{ id: 42 }, { id: 43 }] },
  });
  await assert.rejects(
    tool('update_invoice').run(client, { client: 'ACME', due_date: '2026-11-01' }, 'update_invoice'),
    /Konceptů je víc: #42, #43/,
  );
  assert.equal(client.calls.some((call) => call.method === 'PUT'), false);
});

for (const changeKind of ['new_terms', 'correction']) {
  test(`hodinový vztah odmítne měsíční změnu ${changeKind} před jakýmkoli zápisem`, async () => {
    const client = new FakeClient({ 'GET /payroll/people/7': { person: { id: 7, employments: [{ id: 11, row_version: 4, terms: [{ remuneration_type: 'hourly', hourly_rate_minor: 18050 }] }] } } });
    await assert.rejects(tool('change_payroll_salary').run(client, { employee_id: 7, employment_id: 11, change_kind: changeKind, effective_from: '2026-12-01', monthly_gross_minor: 5000000, reason: 'Syntetická změna' }, 'change_payroll_salary'), /hodinové odměňování.*pouze měsíční mzdu/s);
    assert.deepEqual(client.calls.map(({ method }) => method), ['GET']);
  });
}
for (const mode of [null, 'monthly']) {
  test(`měsíční změna zachová dosavadní režim ${mode}`, async () => {
    const client = new FakeClient({ 'GET /payroll/people/7': { person: { id: 7, employments: [{ id: 11, row_version: 4, terms: [{ remuneration_type: mode }] }] } } });
    await tool('change_payroll_salary').run(client, { employee_id: 7, employment_id: 11, change_kind: 'correction', monthly_gross_minor: 5000000, reason: 'Syntetická oprava' }, 'change_payroll_salary');
    assert.equal(client.calls[1].method, 'PATCH');
    assert.equal(Object.hasOwn(client.calls[1].body, 'remuneration_type'), false);
    assert.equal(client.calls[1].body.monthly_gross_minor, 5000000);
  });
}
test('detail zaměstnance předá nullable režim, sazbu a druh podkladu bez odvození měsíční mzdy', async () => {
  const detail = { person: { id: 7, employments: [{ id: 11, monthly_gross_minor: null, terms: [{ remuneration_type: 'hourly', hourly_rate_minor: 18050, remuneration_basis_kind: 'agreement', remuneration_basis: 'Syntetická dohoda' }] }, { id: 12, monthly_gross_minor: null, terms: [{ remuneration_type: null, hourly_rate_minor: null }] }] } };
  const client = new FakeClient({ 'GET /payroll/people/7': detail });
  assert.deepEqual(await tool('get_payroll_person').run(client, { employee_id: 7 }, 'get_payroll_person'), detail);
});
test('založení osoby nenutí měsíční režim a nepředstírá podporu hodinového založení', async () => {
  const client = new FakeClient();
  await tool('create_payroll_person').run(client, { full_name: 'Syntetická Osoba', birth_number: '9001010007', relation_type: 'dpp', planned_start_on: '2026-12-15' }, 'create_payroll_person');
  assert.equal(Object.hasOwn(client.calls[0].body, 'remuneration_type'), false);
  assert.equal(client.calls[0].body.monthly_gross, undefined);
  assert.equal(tool('create_payroll_person').inputSchema.properties.hourly_rate_minor, undefined);
  assert.match(tool('get_payroll_person').description, /NULL\/monthly\/hourly/);
});

test('mzdy předají filtr nálezu včetně období a data výplaty', async () => {
  const client = new FakeClient();
  const list = tool('list_payroll_people');
  const args = { filter: 'run_finding', finding: 'missing_data', period: '2026-10', payment_date: '2026-11-15' };
  await list.run(client, validateToolArguments(list, args), list.name);
  assert.deepEqual(client.calls[0].query, { ...args, q: undefined, limit: undefined, offset: undefined });
  assert.throws(() => validateToolArguments(list, { ...args, period: '2026-13' }), ToolArgumentsError);
});

test('založení osoby bez rodného čísla předá údaje a rozliší neurčenou a zkrácenou týdenní dobu', async () => {
  const client = new FakeClient();
  const create = tool('create_payroll_person');
  const base = {
    full_name: 'Syntetická Osoba', birth_surname: 'Testovací', relation_type: 'dpp',
    planned_start_on: '2026-11-01', fixed_term_end_on: '2026-12-31',
    work_place: 'Brno', regular_workplace: 'Brno',
  };
  for (const weekly_hours of [null, '37.50', 42]) {
    const args = { ...base, weekly_hours };
    await create.run(client, validateToolArguments(create, args), create.name);
    assert.deepEqual(JSON.parse(JSON.stringify(client.calls.at(-1).body)), args);
  }
  for (const invalid of [{ weekly_hours: 0 }, { weekly_hours: 169 }, { weekly_hours: '0.123' },
    { full_name: 'A'.repeat(192) }, { first_name: 'A'.repeat(97) }, { last_name: 'A'.repeat(97) },
    { birth_surname: 'A'.repeat(97) }, { monthly_gross: 10000001 }]) {
    assert.throws(() => validateToolArguments(create, { ...base, ...invalid }), ToolArgumentsError);
  }
});

test('mzdový vstup zachová ruční původy při založení a dovolí částečnou opravu bez změny původu', async () => {
  const client = new FakeClient();
  const create = tool('create_payroll_input');
  const update = tool('update_payroll_input');
  const base = { employee_id: 7, employment_id: 11, component_id: 5, period: '2026-12', amount_minor: 13000 };
  for (const source_kind of [undefined, 'manual', 'correction']) {
    const args = source_kind ? { ...base, source_kind } : base;
    await create.run(client, validateToolArguments(create, args), create.name);
    assert.equal(client.calls.at(-1).body.source_kind, source_kind ?? 'manual');
  }
  for (const source_kind of ['travel', 'import', 'recurring', 'absence', 'time']) {
    assert.throws(() => validateToolArguments(create, { ...base, source_kind }), ToolArgumentsError);
  }
  const patch = { row_version: 2, source_period: null, quantity_milliunits: null, external_id: null };
  await update.run(client, validateToolArguments(update, { id: 8, ...patch }), update.name);
  assert.equal(client.calls.at(-1).path, '/payroll/inputs/8');
  assert.deepEqual(JSON.parse(JSON.stringify(client.calls.at(-1).body)), patch);
  assert.throws(() => validateToolArguments(update, { id: 8, ...patch, source_kind: 'manual' }), ToolArgumentsError);
  assert.throws(() => validateToolArguments(update, { id: 8, ...patch, external_id: 'a'.repeat(191) }), ToolArgumentsError);
});

test('absence předá údaje pro mateřskou, ošetřovné a placené překážky bez povinného průměru při zápisu', async () => {
  const client = new FakeClient();
  const create = tool('create_payroll_absence');
  const base = { employment_id: 11, date_from: '2026-10-12', date_to: '2026-10-13' };
  for (const details of [
    { absence_type: 'ppm', expected_childbirth_date: '2026-11-23', childbirth_date: '2026-11-22' },
    { absence_type: 'ocr', lone_carer: true },
    { absence_type: 'employee_obstacle', obstacle_kind: 'medical_examination' },
    { absence_type: 'employer_obstacle', obstacle_kind: 'partial_unemployment', compensation_rate_basis_points: 7500, compensation_rate_reason: 'Vnitřní předpis' },
    { absence_type: 'employee_obstacle_unpaid' }, { absence_type: 'public_function' },
    { absence_type: 'invalid_termination' }, { absence_type: 'holiday_compensatory_time_off' },
  ]) {
    const args = { ...base, ...details };
    await create.run(client, validateToolArguments(create, args), create.name);
    assert.equal(client.calls.at(-1).path, '/payroll/time/absences');
    assert.deepEqual(JSON.parse(JSON.stringify(client.calls.at(-1).body)), {
      ...args, timezone_name: 'Europe/Prague', partial_first_minutes: null, partial_last_minutes: null,
      average_snapshot_id: null, note: null,
    });
  }
  for (const invalid of [{ obstacle_kind: 'unknown' }, { compensation_rate_basis_points: 5999 },
    { compensation_rate_basis_points: 10001 }, { compensation_rate_reason: 'a'.repeat(501) }]) {
    assert.throws(() => validateToolArguments(create, { ...base, absence_type: 'employer_obstacle', ...invalid }), ToolArgumentsError);
  }
});

const storedStockLine = {
  id: 31, stock_item_id: 8, qty: '1.000', unit_cost: '120.00', sku: 'SYN-8',
  invoice_item_id: null, purchase_invoice_item_id: 9, purchase_order_line_id: 10,
  source_description: 'Syntetická položka', source_qty: '1.000', fill_intrastat: true,
  tracking_allocations: [{
    quantity: '1.000', stock_tracking_unit_id: null, serial_number: 'SYN-1',
    lot_code: null, expires_on: null, location_id: 3, location_to_id: null,
  }],
};

test('editace skladového řádku doplní vynechané zdrojové vazby a alokace z detailu', async () => {
  const client = new FakeClient({ 'GET /stock/documents/7': { lines: [storedStockLine] } });
  const update = tool('update_stock_document');
  const lines = [{ id: 31, stock_item_id: 8, qty: '1.000', note: 'Nová poznámka' }, { stock_item_id: 11, qty: 2 }];
  await update.run(client, validateToolArguments(update, { id: 7, lines }), update.name);
  const { id, sku, ...writableLine } = storedStockLine;
  assert.deepEqual(client.calls, [
    { method: 'GET', path: '/stock/documents/7', query: null, tool: update.name },
    { method: 'PUT', path: '/stock/documents/7', body: {
      lines: [{ ...writableLine, note: 'Nová poznámka' }, lines[1]],
    }, tool: update.name },
  ]);
});

test('editace skladového dokladu odmítne neúplný seznam s chybějící vazbou nebo alokací', async () => {
  const client = new FakeClient({ 'GET /stock/documents/7': { lines: [storedStockLine] } });
  const update = tool('update_stock_document');
  const args = { id: 7, lines: [{ stock_item_id: 8, qty: 1 }] };
  await assert.rejects(update.run(client, validateToolArguments(update, args), update.name), /řádek #31.*vazbu nebo alokaci/);
  assert.deepEqual(client.calls.map(({ method }) => method), ['GET']);
});

test('editace skladového dokladu respektuje výslovně zadané hodnoty a samostatná změna hlavičky nečte řádky', async () => {
  const client = new FakeClient({ 'GET /stock/documents/7': { lines: [storedStockLine] } });
  const update = tool('update_stock_document');
  const args = { id: 7, lines: [{
    id: 31, stock_item_id: 8, qty: 1, tracking_allocations: [], purchase_order_line_id: null,
  }] };
  await update.run(client, validateToolArguments(update, args), update.name);
  assert.deepEqual(client.calls[1].body.lines[0].tracking_allocations, []);
  assert.equal(client.calls[1].body.lines[0].purchase_order_line_id, null);
  client.calls.length = 0;
  await update.run(client, { id: 7, description: 'Nový popis' }, update.name);
  assert.deepEqual(client.calls, [
    { method: 'PUT', path: '/stock/documents/7', body: { description: 'Nový popis' }, tool: update.name },
  ]);
});
