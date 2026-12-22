import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parseDocument, visit } from 'yaml';
import { TOOLS } from '../src/tools.mjs';
import { recordToolCalls } from '../tool-recording.mjs';

const document = parseDocument(readFileSync(new URL('../../api/openapi.yaml', import.meta.url), 'utf8'));
assert.deepEqual(document.errors, []);
const api = document.toJS();

function resolve(schema) {
  if (!schema?.$ref) return schema;
  const target = schema.$ref.split('/').slice(1).reduce((obj, key) => obj?.[key], api);
  assert.ok(target, schema.$ref);
  return target;
}

test('OpenAPI nemá klíče bez hodnoty ani neplatné odkazy', () => {
  visit(document, {
    Pair(_, pair) {
      assert.ok(pair.value && !(pair.value.value === null && pair.value.source === ''), 'Prázdná hodnota klíče ' + pair.key);
      if (pair.key.value === '$ref') resolve({ $ref: pair.value.value });
    },
  });
});

const routes = Object.entries(api.paths).map(([path, item]) => {
  const pattern = path.split('/').map((part) => part.startsWith('{') ? '[^/]+' : part.replaceAll('.', '\\.')).join('/');
  return { path, item, pattern: new RegExp('^' + pattern + '$'), variables: path.split('{').length - 1 };
}).sort((a, b) => a.variables - b.variables);

function fields(schema) {
  const resolved = resolve(schema);
  const props = {};
  for (const kind of ['allOf', 'oneOf', 'anyOf']) {
    for (const branch of resolved?.[kind] ?? []) Object.assign(props, fields(branch));
  }
  return Object.assign(props, resolved?.properties);
}

function checkFields(value, schema, label) {
  if (!value || typeof value !== 'object') return;
  if (Array.isArray(value)) {
    for (const entry of value) checkFields(entry, resolve(schema)?.items, label + '[]');
    return;
  }
  const props = fields(schema);
  for (const key of resolve(schema)?.required ?? []) assert.ok(Object.hasOwn(value, key), label + ' vyžaduje ' + key);
  if (!Object.keys(props).length && resolve(schema)?.additionalProperties !== false) return;
  for (const [key, entry] of Object.entries(value)) {
    assert.ok(Object.hasOwn(props, key), label + '.' + key);
    checkFields(entry, props[key], label + '.' + key);
  }
}

function checkRequest(name, { method, path, data }) {
  const verb = method.toLowerCase();
  const route = routes.find(({ pattern, item }) => item[verb] && pattern.test(path.split('?')[0]));
  const label = [name, method, path].join(' ');
  assert.ok(route, label);
  const operation = route.item[verb];
  if (method === 'GET' || method === 'DELETE') {
    const params = [...(route.item.parameters ?? []), ...(operation.parameters ?? [])].map(resolve);
    const query = {};
    for (const { name, schema, in: location } of params) {
      if (location !== 'query') continue;
      const filter = /^(\w+)\[(\w+)\]$/.exec(name);
      if (filter) {
        const group = query[filter[1]] ??= { properties: {} };
        group.properties[filter[2]] = schema;
      } else {
        query[name] = schema;
      }
    }
    checkFields(data, { properties: query, additionalProperties: false }, label);
  } else if (data && Object.keys(data).length) {
    const schema = resolve(operation.requestBody)?.content?.['application/json']?.schema;
    assert.ok(schema, label);
    checkFields(data, schema, label);
  }
}

test('Náhled příjemky nabízí stejné volby v MCP i v obou tvarech REST požadavku', () => {
  const tool = TOOLS.find(({ name }) => name === 'preview_stock_receipt_import');
  const { config, options } = fields(api.components.schemas.StockReceiptImportPreviewRequest);
  assert.deepEqual(resolve(options), resolve(fields(config).options));
  const expected = Object.keys(fields(options)).sort();
  assert.ok(expected.includes('create_missing_manufacturers'));
  assert.ok(expected.includes('create_missing_attribute_options'));
  assert.deepEqual(Object.keys(tool.inputSchema.properties.options.properties).sort(), expected);
});

test('HTTP požadavky celého katalogu MCP používají cesty a pole z OpenAPI', async () => {
  for (const tool of TOOLS) {
    const requests = await recordToolCalls(tool, { tolerant: true, withRequests: true });
    assert.ok(requests.length, tool.name);
    for (const request of JSON.parse(JSON.stringify(requests))) checkRequest(tool.name, request);
  }
});
