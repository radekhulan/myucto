import assert from 'node:assert/strict';
import test from 'node:test';
import { TOOLS_BY_NAME } from '../src/tools.mjs';

test('issue_invoice forwards only explicit boolean confirmation of a zero total', async () => {
  const tool = TOOLS_BY_NAME.get('issue_invoice');
  assert.equal(tool.inputSchema.properties.confirm_zero_invoice.type, 'boolean');
  const client = { post: (path, body) => ({ path, body }) };
  for (const confirm of [undefined, false, 'true', 1, true]) {
    const result = await tool.run(client, { id: 8, confirm_zero_invoice: confirm });
    assert.deepEqual(result, { path: '/invoices/8/issue', body: confirm === true ? { confirm_zero_invoice: true } : {} });
  }
});
