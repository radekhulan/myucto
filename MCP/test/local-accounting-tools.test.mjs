import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { MyUctoClient } from '../src/client.mjs';
import { runHosted } from '../src/hosted-core.mjs';
import { createLocalAccountingTools, listLocalAccountingTools } from '../src/local-accounting-tools.mjs';
import { callLocalTool } from '../src/local-call.mjs';

const SUPPLIER = { id: 7, company_name: 'Test účetní firmy' };
const MOVEMENT = {
  id: 11, source: 'statement', posted_at: '2026-03-22', amount: -545.55, amount_czk: -545.55, currency: 'CZK',
  description: 'Syntetický pohyb', match_status: 'unmatched', original_amount: null, original_currency: null,
};
const POSTING_PREVIEW = { bank_account_code: '221.100', matched: false, lines: [], resolved: true, reason: null };
const JOURNAL = {
  entry_date: '2026-03-22', document_no: 'TEST-001', description: 'Doplňující zápis',
  pairs: [{ debit_account_code: '518', credit_account_code: '379', amount: 25.75, is_red_storno: true }],
};
const BANK_POST = { id: 11, debit_account_code: '518', credit_account_code: '221' };
const SET_AMOUNT = { id: 11, amount: '21.78', currency: 'eur' };
const names = ['post_bank_transaction', 'set_bank_transaction_original_amount', 'create_journal_entry'];

function identity({ systemWrite = true, supplierId = 7, scope = 'read_write', tokenSupplierId = 7 } = {}) {
  return {
    auth_method: 'bearer', supplier: { ...SUPPLIER, id: supplierId },
    token: { scope, supplier_id: tokenSupplierId, system_write: systemWrite },
  };
}

function apiFixture() {
  const calls = [];
  const data = {
    '/auth/api-me': identity(),
    '/accounting/entry-form': { entry_form: 'single', history: [{ valid_from: '2026-04-01', entry_form: 'single' }] },
    '/bank-transactions/11': { ...MOVEMENT },
    '/bank-transactions/11/posting-preview': { ...POSTING_PREVIEW },
    '/bank-transactions/11/post': { journal_entry_id: 91, document_no: 'TEST-BANK-1' },
    '/bank-transactions/11/original-amount': {
      original_amount: -21.78, original_currency: 'EUR', posting: { action: 'posted', journal_entry_id: 91 },
    },
    '/accounting/journal': { id: 92, document_no: JOURNAL.document_no },
  };
  let writeFailure = 0;
  const client = new MyUctoClient({
    baseUrl: 'https://example.test/api/v1', token: 'mi_pat_synthetic', supplierId: 7, maxRps: 0, version: 'test',
    fetcher: async (url, init) => {
      assert.equal(init.headers['X-Supplier-Id'], '7');
      const path = url.pathname.replace(/^\/api\/v1/, '');
      assert.ok(Object.hasOwn(data, path), path);
      const body = init.body ? JSON.parse(init.body) : undefined;
      calls.push({ method: init.method, path, body });
      if (init.method !== 'GET' && writeFailure) return new Response('', { status: writeFailure });
      return Response.json(data[path]);
    },
  });
  const tools = createLocalAccountingTools();
  const context = { client, toolsByName: new Map(tools.map((tool) => [tool.name, tool])), readOnly: false };
  return {
    client, tools, calls, data,
    call: (name, args) => callLocalTool(context, name, args),
    writes: () => calls.filter(({ method }) => method !== 'GET'),
    failWritesWith: (status) => { writeFailure = status; },
  };
}

const resultOf = (reply) => {
  assert.equal(reply.isError, undefined, reply.content[0].text);
  return reply.structuredContent;
};
const errorOf = (reply) => {
  assert.equal(reply.isError, true, reply.content[0].text);
  return reply.content[0].text;
};

test('pouze skutečný plný zápis s určenou firmou se nabídne a ověří i při přímém volání', async () => {
  const fixture = apiFixture();
  assert.deepEqual((await listLocalAccountingTools(fixture.client, fixture.tools)).map(({ name }) => name), names);
  for (const options of [{ systemWrite: false }, { scope: 'read' }, { supplierId: 8 }]) {
    fixture.data['/auth/api-me'] = identity(options);
    assert.deepEqual(await listLocalAccountingTools(fixture.client, fixture.tools), []);
    assert.match(errorOf(await fixture.call('create_journal_entry', JOURNAL)), /již povolený plný zápis/);
  }
  assert.deepEqual(fixture.writes(), []);
  const unboundClient = (supplierId) => ({ supplierId, get: async () => identity({ tokenSupplierId: null }) });
  assert.equal((await listLocalAccountingTools(unboundClient(7), fixture.tools)).length, 3);
  assert.deepEqual(await listLocalAccountingTools(unboundClient(null), fixture.tools), []);
});

test('vzdálený katalog a přímé vzdálené volání účetní zápisy nenabízejí', async () => {
  const fetcher = () => assert.fail('Vzdálené volání nemá oslovit API.');
  for (const scope of ['read_write', 'system_write']) {
    const listed = await runHosted({ operation: 'list', scope }, fetcher);
    for (const name of names) {
      assert.ok(!listed.tools.some((tool) => tool.name === name), name);
      const called = await runHosted({ operation: 'call', scope, name, arguments: { confirm: true } }, fetcher);
      assert.match(errorOf(called), /Neznámý nástroj/);
    }
  }
});

test('ruční kontace se odešle jen po potvrzení stejného stále platného podkladu', async () => {
  const fixture = apiFixture();
  const name = 'post_bank_transaction';
  const preview = resultOf(await fixture.call(name, BANK_POST));
  assert.equal(preview.confirmed, false);
  assert.equal(preview.preview.amount_czk, 545.55);
  assert.equal(preview.preview.bank_account_for_221, '221.100');
  assert.deepEqual(preview.preview.input, { debit_account_code: '518', credit_account_code: '221' });
  assert.deepEqual(fixture.writes(), []);

  const confirmed = { ...BANK_POST, confirm: true, preview_id: preview.preview_id };
  assert.match(errorOf(await fixture.call(name, { ...confirmed, debit_account_code: '568' })), /Podklady nebo vstup se změnily/);
  fixture.data['/bank-transactions/11/posting-preview'].bank_account_code = '221.200';
  assert.match(errorOf(await fixture.call(name, confirmed)), /Podklady nebo vstup se změnily/);
  const updated = resultOf(await fixture.call(name, BANK_POST));
  assert.deepEqual(fixture.writes(), []);
  const done = resultOf(await fixture.call(name, { ...confirmed, preview_id: updated.preview_id }));
  assert.equal(done.result.journal_entry_id, 91);
  assert.deepEqual(fixture.writes(), [{
    method: 'POST', path: '/bank-transactions/11/post', body: { debit_account_code: '518', credit_account_code: '221' },
  }]);
});

test('zaúčtovaný nebo spárovaný pohyb nedostane potvrditelný náhled ruční kontace', async () => {
  const fixture = apiFixture();
  const name = 'post_bank_transaction';
  fixture.data['/bank-transactions/11'].posting = { status: 'posted' };
  assert.match(errorOf(await fixture.call(name, BANK_POST)), /už je zaúčtovaný/);
  fixture.data['/bank-transactions/11'].posting = null;
  fixture.data['/bank-transactions/11'].match_status = 'manual';
  assert.match(errorOf(await fixture.call(name, BANK_POST)), /pohyb bez vazby/);
  assert.deepEqual(fixture.writes(), []);
});

test('původní částka zobrazí předchozí hodnotu a znaménko a při změně podkladu zastaví zápis', async () => {
  const fixture = apiFixture();
  const name = 'set_bank_transaction_original_amount';
  Object.assign(fixture.data['/bank-transactions/11'], { original_amount: '-20.00', original_currency: 'EUR' });
  const preview = resultOf(await fixture.call(name, SET_AMOUNT));
  assert.equal(preview.preview.original_amount_before, '-20.00');
  assert.equal(preview.preview.original_amount_after, -21.78);
  assert.equal(preview.preview.original_currency_after, 'EUR');
  assert.match(preview.preview.limitations, /přepsat zaúčtování/);
  const confirmed = { ...SET_AMOUNT, confirm: true, preview_id: preview.preview_id };
  fixture.data['/bank-transactions/11'].original_amount = '-20.15';
  assert.match(errorOf(await fixture.call(name, confirmed)), /Podklady nebo vstup se změnily/);
  assert.match(errorOf(await fixture.call(name, { ...SET_AMOUNT, currency: 'CZK' })), /odlišná od měny/);
  assert.match(errorOf(await fixture.call(name, { ...SET_AMOUNT, amount: 5.005 })), /dvěma desetinnými místy/);
  assert.match(errorOf(await fixture.call(name, { ...SET_AMOUNT, amount: '20.15' })), /už má zadanou/);
  const updated = resultOf(await fixture.call(name, SET_AMOUNT));
  assert.deepEqual(fixture.writes(), []);
  const done = resultOf(await fixture.call(name, { ...confirmed, preview_id: updated.preview_id }));
  assert.equal(done.result.original_amount, -21.78);
  assert.equal(done.result.posting.journal_entry_id, 91);
  assert.deepEqual(fixture.writes(), [{
    method: 'PUT', path: '/bank-transactions/11/original-amount', body: { amount: '21.78', currency: 'EUR' },
  }]);
});

test('při neznámé původní hodnotě ze starého API se zápis nenabídne', async () => {
  const fixture = apiFixture();
  delete fixture.data['/bank-transactions/11'].original_amount;
  assert.match(errorOf(await fixture.call('set_bank_transaction_original_amount', SET_AMOUNT)), /API neposkytlo současnou původní částku/);
  assert.deepEqual(fixture.writes(), []);
});

test('zápis do deníku podmiňuje vyvážený náhled ve formě platné k datu a potvrzení se nesmí opakovat', async () => {
  const fixture = apiFixture();
  const name = 'create_journal_entry';
  const invalid = { entry_date: JOURNAL.entry_date, lines: [
    { account_code: '518', side: 'debit', amount: 1.01 }, { account_code: '379', side: 'credit', amount: 1 },
  ] };
  assert.match(errorOf(await fixture.call(name, invalid)), /MD 1.01 Kč, Dal 1.00 Kč/);
  assert.match(errorOf(await fixture.call(name, { ...JOURNAL, entry_date: '2026-02-31' })), /Datum zápisu není platné/);
  assert.match(errorOf(await fixture.call(name, { ...invalid, pairs: JOURNAL.pairs })), /buď lines, nebo pairs/);
  assert.match(errorOf(await fixture.call(name, { ...JOURNAL, confirm: true })), /náhled chybí/);
  const preview = resultOf(await fixture.call(name, JOURNAL));
  const samePreview = resultOf(await fixture.call(name, JOURNAL));
  assert.equal(preview.preview.entry_form, 'composite');
  assert.equal(preview.preview.debit_total_czk, '-25.75');
  assert.equal(preview.preview.credit_total_czk, '-25.75');
  assert.deepEqual(fixture.writes(), []);

  const confirm = { ...JOURNAL, confirm: true };
  const confirmations = await Promise.all([
    fixture.call(name, { ...confirm, preview_id: preview.preview_id }),
    fixture.call(name, { ...confirm, preview_id: samePreview.preview_id }),
  ]);
  assert.equal(confirmations.filter((reply) => reply.isError === true).length, 1);
  const success = resultOf(confirmations.find((reply) => !reply.isError));
  assert.equal(success.result.id, 92);
  assert.deepEqual(fixture.writes(), [{ method: 'POST', path: '/accounting/journal', body: JOURNAL }]);
});

test('po nejistém výsledku se POST deníku automaticky neopakuje ani podruhé se stejným náhledem', async () => {
  const fixture = apiFixture();
  const name = 'create_journal_entry';
  const preview = resultOf(await fixture.call(name, JOURNAL));
  const confirm = { ...JOURNAL, confirm: true, preview_id: preview.preview_id };
  fixture.failWritesWith(503);
  assert.match(errorOf(await fixture.call(name, confirm)), /Výsledek zápisu je nejistý.*Před dalším pokusem ověřte/);
  assert.match(errorOf(await fixture.call(name, confirm)), /náhled chybí, vypršel nebo už byl použit/);
  assert.equal(fixture.writes().length, 1);
});

test('úspěšný HTTP status bez identifikátoru zápisu se nevydává za provedenou operaci', async () => {
  const fixture = apiFixture();
  const name = 'create_journal_entry';
  const preview = resultOf(await fixture.call(name, JOURNAL));
  fixture.data['/accounting/journal'] = {};
  const confirmed = await fixture.call(name, { ...JOURNAL, confirm: true, preview_id: preview.preview_id });
  assert.match(errorOf(confirmed), /Výsledek zápisu je nejistý/);
  assert.equal(fixture.writes().length, 1);
});

test('lokální stdio vyžaduje zapnutí a respektuje režim pouze pro čtení', async (t) => {
  let capabilityReads = 0;
  const api = createServer((request, response) => {
    assert.equal(request.url, '/api/v1/auth/api-me');
    assert.equal(request.method, 'GET');
    capabilityReads++;
    response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(identity()));
  });
  await new Promise((resolve) => api.listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise((resolve) => api.close(resolve)));

  const entrypoint = fileURLToPath(new URL('../src/index.mjs', import.meta.url));
  const stubUpdates = `data:text/javascript,${encodeURIComponent(`
    const original = globalThis.fetch;
    globalThis.fetch = (url, ...args) => String(url).startsWith('http://127.0.0.1:')
      ? original(url, ...args) : Promise.resolve(new Response('', { status: 503 }));
  `)}`;

  for (const [enabled, readOnly] of [['0', '0'], ['1', '1'], ['1', '0']]) {
    const transport = new StdioClientTransport({
      command: process.execPath, args: ['--import', stubUpdates, entrypoint], stderr: 'ignore',
      env: {
        MYUCTO_API_URL: `http://127.0.0.1:${api.address().port}/api/v1`, MYUCTO_API_TOKEN: 'mi_pat_synthetic',
        MYUCTO_ENABLE_ACCOUNTING_WRITES: enabled, MYUCTO_READ_ONLY: readOnly,
      },
    });
    const client = new Client({ name: 'test', version: '1' });
    try {
      await client.connect(transport);
      const visible = (await client.listTools()).tools.filter(({ name }) => names.includes(name)).map(({ name }) => name);
      if (enabled === '1' && readOnly === '0') {
        assert.deepEqual(visible, names);
      } else {
        assert.deepEqual(visible, []);
        const reply = await client.callTool({ name: 'create_journal_entry', arguments: JOURNAL });
        assert.match(errorOf(reply), /Neznámý nástroj/);
      }
    } finally {
      await client.close();
    }
  }
  assert.equal(capabilityReads, 1);
});
