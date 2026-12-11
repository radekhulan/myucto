import assert from 'node:assert/strict';
import test from 'node:test';
import { runHosted } from '../src/hosted-core.mjs';

// Čerpání víc záloh jednou fakturou: procento plnění, částka bez DPH a odebrání jedné zálohy.

const tools = ['apply_invoice_advance_drawdown', 'remove_invoice_advance_drawdown',
  'get_invoice_advance_drawdown_suggestions', 'apply_invoice_advance_drawdown_full',
  'preview_invoice_advance_drawdown_by_vs', 'apply_invoice_advance_drawdown_by_vs'];
const input = { scope: 'read_write', boundSupplierId: 1, lockedSupplierId: 1,
  apiUrl: 'https://portal.example.test/api/v1', token: 'synthetic-token', allowedTools: tools };
const invoice = { id: 7, status: 'draft', invoice_type: 'invoice', currency: 'CZK', parent_invoice_id: null, items: [] };
const vsPreview = { invoices: [], summary: { invoices: 2, ready: 1, applied: 0, skipped: 1, advances: 3, advances_gross: 4500, overpayments: 1 } };

async function call(name, args, readInvoice = invoice) {
  const calls = [];
  const result = await runHosted({ ...input, operation: 'call', name, arguments: args }, async (url, options) => {
    const parsed = new URL(url);
    calls.push({ method: options.method, path: parsed.pathname, query: Object.fromEntries(parsed.searchParams),
      body: options.body ? JSON.parse(options.body) : null });
    if (parsed.pathname.endsWith('/by-vs/preview')) return new Response(JSON.stringify(vsPreview));
    return new Response(JSON.stringify(options.method === 'GET' ? readInvoice : { synthetic: true }));
  });
  return { result, calls };
}

test('apply_invoice_advance_drawdown pošle procento plnění faktury', async () => {
  const { result, calls } = await call('apply_invoice_advance_drawdown', { id: 7, proforma_id: 8, percent: 30 });
  assert.equal(result.isError, undefined, JSON.stringify(result));
  assert.deepEqual(calls.at(-1), { method: 'POST', path: '/api/v1/invoices/7/advance-drawdown', query: {}, body: { proforma_id: 8, percent: 30 } });
});

test('apply_invoice_advance_drawdown pošle částku bez DPH', async () => {
  const { calls } = await call('apply_invoice_advance_drawdown', { id: 7, proforma_id: 8, amount: 5000, basis: 'net' });
  assert.deepEqual(calls.at(-1).body, { proforma_id: 8, amount: 5000, basis: 'net' });
});

test('remove_invoice_advance_drawdown odebere jen zadanou zálohu', async () => {
  const { result, calls } = await call('remove_invoice_advance_drawdown', { id: 7, proforma_id: 8, confirm: true });
  assert.equal(result.isError, undefined, JSON.stringify(result));
  assert.deepEqual(calls.map(c => [c.method, c.path, c.query]), [
    ['GET', '/api/v1/invoices/7', {}],
    ['DELETE', '/api/v1/invoices/7/advance-drawdown', { proforma_id: '8' }],
  ]);
});

test('remove_invoice_advance_drawdown bez potvrzení nic neodebere a pojmenuje zálohu', async () => {
  const { result, calls } = await call('remove_invoice_advance_drawdown', { id: 7, proforma_id: 8 });
  assert.equal(result.isError, true);
  assert.match(result.content[0].text, /zálohy #8/);
  assert.deepEqual(calls.map(c => c.method), ['GET']);
});

test('get_invoice_advance_drawdown_suggestions jen čte návrh podle VS', async () => {
  const { result, calls } = await call('get_invoice_advance_drawdown_suggestions', { id: 7 });
  assert.equal(result.isError, undefined, JSON.stringify(result));
  assert.deepEqual(calls, [{ method: 'GET', path: '/api/v1/invoices/7/advance-drawdown/suggestions', query: {}, body: null }]);
});

test('apply_invoice_advance_drawdown_full bez potvrzení nic neodečte a pojmenuje fakturu i zálohy', async () => {
  const issued = { ...invoice, status: 'issued', varsymbol: '2026001', total_with_vat: 1000 };
  const { result, calls } = await call('apply_invoice_advance_drawdown_full', { id: 7, proforma_ids: [8, 9] }, issued);
  assert.equal(result.isError, true);
  assert.match(result.content[0].text, /záloh #8, #9/);
  assert.match(result.content[0].text, /č\. 2026001/);
  assert.deepEqual(calls.map(c => [c.method, c.path]), [['GET', '/api/v1/invoices/7']]);
});

test('apply_invoice_advance_drawdown_full s potvrzením pošle celé zálohy a náhradu hlavičky', async () => {
  const { result, calls } = await call('apply_invoice_advance_drawdown_full',
    { id: 7, proforma_ids: [8, 9], replace_header_advance: true, confirm: true });
  assert.equal(result.isError, undefined, JSON.stringify(result));
  assert.deepEqual(calls.map(c => [c.method, c.path]), [
    ['GET', '/api/v1/invoices/7'],
    ['POST', '/api/v1/invoices/7/advance-drawdown/full'],
  ]);
  assert.deepEqual(calls.at(-1).body, { proforma_ids: [8, 9], replace_header_advance: true });
});

test('preview_invoice_advance_drawdown_by_vs nic nemění a nepotřebuje potvrzení', async () => {
  const { result, calls } = await call('preview_invoice_advance_drawdown_by_vs', { invoice_ids: [7, 11] });
  assert.equal(result.isError, undefined, JSON.stringify(result));
  assert.deepEqual(calls, [{ method: 'POST', path: '/api/v1/invoices/advance-drawdown/by-vs/preview', query: {},
    body: { invoice_ids: [7, 11] } }]);
});

test('apply_invoice_advance_drawdown_by_vs bez potvrzení vrátí jen shrnutí náhledu', async () => {
  const { result, calls } = await call('apply_invoice_advance_drawdown_by_vs', { invoice_ids: [7, 11] });
  assert.equal(result.isError, true);
  assert.match(result.content[0].text, /připraveno 1 z 2 faktur, 3 záloh za 4500\.00 s DPH, přeplatek u 1 faktur/);
  assert.deepEqual(calls.map(c => [c.method, c.path]), [['POST', '/api/v1/invoices/advance-drawdown/by-vs/preview']]);
});

test('apply_invoice_advance_drawdown_by_vs s potvrzením odečte zálohy', async () => {
  const { result, calls } = await call('apply_invoice_advance_drawdown_by_vs', { invoice_ids: [7, 11], confirm: true });
  assert.equal(result.isError, undefined, JSON.stringify(result));
  assert.deepEqual(calls.map(c => [c.method, c.path, c.body]), [
    ['POST', '/api/v1/invoices/advance-drawdown/by-vs/preview', { invoice_ids: [7, 11] }],
    ['POST', '/api/v1/invoices/advance-drawdown/by-vs/apply', { invoice_ids: [7, 11] }],
  ]);
});
