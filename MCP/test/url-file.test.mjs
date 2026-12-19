import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import test from 'node:test';

import {
  assertFetchableUrl, denyListFromEnv, downloadUrl, filenameFromDisposition, guardedLookup, isBlockedAddress,
  isBlockedHostname,
} from '../src/url-file.mjs';

test('neveřejné adresy jsou zakázané, veřejné povolené', () => {
  for (const ip of [
    '127.0.0.1', '10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.1.5', '169.254.169.254', '100.64.0.1',
    '0.0.0.0', '224.0.0.1', '255.255.255.255', '198.18.0.1', '::1', '::', 'fe80::1', 'fd00::1', 'fc00::5',
    '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '::127.0.0.1', '::7f00:1', 'ff02::1', 'nesmysl', '',
    '::ffff:0:127.0.0.1', '::ffff:0:7f00:1', '64:ff9b::a', '168.63.129.16',
  ]) {
    assert.equal(isBlockedAddress(ip), true, ip);
  }
  for (const ip of ['8.8.8.8', '1.1.1.1', '172.32.0.1', '100.128.0.1', '2a00:1450:4001:82a::200e', '::ffff:8.8.8.8', '64:ff9b::808:808']) {
    assert.equal(isBlockedAddress(ip), false, ip);
  }
});

test('interní jména a adresy URL se odmítnou ještě před připojením', () => {
  for (const host of ['localhost', 'LOCALHOST.', 'app.localhost', 'nas.local', 'db.internal', 'router.home.arpa']) {
    assert.equal(isBlockedHostname(host), true, host);
  }
  assert.equal(isBlockedHostname('example.com'), false);

  for (const [url, message] of [
    ['ftp://example.com/a.pdf', /jen http a https/],
    ['file:///etc/passwd', /jen http a https/],
    ['http://user:pass@example.com/a.pdf', /přihlašovací údaje/],
    ['http://127.0.0.1/a.pdf', /neveřejné sítě/],
    ['http://[::1]/a.pdf', /neveřejné sítě/],
    ['http://[::ffff:0:127.0.0.1]/a.pdf', /neveřejné sítě/],
    ['http://169.254.169.254/latest/meta-data', /neveřejné sítě/],
    ['http://2130706433/a.pdf', /neveřejné sítě/],
    ['http://0x7f.1/a.pdf', /neveřejné sítě/],
    ['http://localhost/a.pdf', /neveřejné sítě/],
    ['http://db.internal/a.pdf', /neveřejné sítě/],
    ['http://example.com:8080/a.pdf', /jen porty 80 a 443/],
    ['https://example.com:22/a.pdf', /jen porty 80 a 443/],
    ['nesmysl', /není platná adresa/],
  ]) {
    assert.throws(() => assertFetchableUrl(url), message, url);
  }
  assert.equal(assertFetchableUrl('https://example.com/faktura.pdf').hostname, 'example.com');
  assert.equal(assertFetchableUrl('http://example.com:80/f.pdf').hostname, 'example.com');
});

test('vlastní veřejné adresy hostingu zakáže MYUCTO_URL_FETCH_DENY', () => {
  const deny = denyListFromEnv('203.0.113.7, 2001:db8:1::/48');
  assert.equal(isBlockedAddress('8.8.4.4', deny), false);
  const own = denyListFromEnv('8.8.4.4, 2a00:1450::/32');
  assert.equal(isBlockedAddress('8.8.4.4', own), true);
  assert.equal(isBlockedAddress('::ffff:8.8.4.4', own), true);
  assert.equal(isBlockedAddress('2a00:1450:4001:82a::200e', own), true);
  assert.equal(isBlockedAddress('1.1.1.1', own), false);
  // Rozbitá konfigurace stahování vypne, místo aby položku potichu přeskočila.
  assert.equal(denyListFromEnv('8.8.4.4, nesmysl'), null);
  assert.equal(isBlockedAddress('1.1.1.1', null), true);
  assert.notEqual(denyListFromEnv(''), null);
});

test('lookup odmítne jméno, které se přeloží na neveřejnou adresu', async () => {
  const resolve = (answers) => (host, opts, cb) => cb(null, answers);
  const lookup = (answers) => new Promise((ok, fail) => {
    guardedLookup(isBlockedAddress, resolve(answers))('faktury.example', {}, (err, address) => (err ? fail(err) : ok(address)));
  });
  assert.equal(await lookup([{ address: '93.184.216.34', family: 4 }]), '93.184.216.34');
  await assert.rejects(lookup([{ address: '10.0.0.7', family: 4 }]), (err) => err.code === 'URL_BLOCKED' && !/10\.0/.test(err.message));
  // Stačí jediná neveřejná adresa mezi více záznamy.
  await assert.rejects(lookup([{ address: '93.184.216.34', family: 4 }, { address: '127.0.0.1', family: 4 }]), /neveřejné sítě/);
  // Nepřeložené jméno má stejnou hlášku jako neveřejné (nic neprozradí o vnitřním DNS).
  await assert.rejects(new Promise((ok, fail) => {
    guardedLookup(isBlockedAddress, (h, o, cb) => cb(Object.assign(new Error('ENOTFOUND'), { code: 'ENOTFOUND' })))('db', {}, (err) => (err ? fail(err) : ok()));
  }), /neveřejné sítě/);
});

test('název souboru z Content-Disposition', () => {
  assert.equal(filenameFromDisposition('attachment; filename="faktura 12.pdf"'), 'faktura 12.pdf');
  assert.equal(filenameFromDisposition("attachment; filename*=UTF-8''faktura%20%C4%8D.pdf; filename=\"f.pdf\""), 'faktura č.pdf');
  assert.equal(filenameFromDisposition('inline'), null);
  assert.equal(filenameFromDisposition(undefined), null);
});

/** Lokální server pro test stahování; jeho adresa 127.0.0.1 je v testu výjimečně povolená. */
async function withServer(handler, fn) {
  const server = createServer(handler);
  await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
  const base = `http://files.test:${server.address().port}`;
  const resolve = (host, opts, cb) => cb(null, [{ address: '127.0.0.1', family: 4 }]);
  const ports = new Set(['', '80', '443', String(server.address().port)]);
  const options = { maxBytes: 1024, resolve, ports, isBlocked: (ip) => ip !== '127.0.0.1' && isBlockedAddress(ip) };
  try {
    await fn(base, options);
  } finally {
    await new Promise((ok) => server.close(ok));
  }
}

test('stažení sleduje přesměrování, vrátí obsah, typ a název', async () => {
  await withServer((req, res) => {
    if (req.url === '/a') { res.writeHead(302, { Location: '/b' }); return res.end(); }
    if (req.url === '/b') { res.writeHead(301, { Location: '/soubory/faktura%20FV12.pdf?x=1' }); return res.end(); }
    res.writeHead(200, { 'Content-Type': 'application/pdf; charset=binary' });
    return res.end('%PDF-1.7 test');
  }, async (base, options) => {
    const file = await downloadUrl(`${base}/a`, options);
    assert.equal(file.bytes.toString(), '%PDF-1.7 test');
    assert.equal(file.contentType, 'application/pdf');
    assert.equal(file.filename, 'faktura FV12.pdf');
    assert.match(file.url, /\/soubory\/faktura%20FV12\.pdf\?x=1$/);
  });
});

test('přesměrování na neveřejnou adresu, příliš mnoho přesměrování, chyba HTTP a stropy', async () => {
  let hops = 0;
  await withServer((req, res) => {
    if (req.url === '/meta') { res.writeHead(302, { Location: 'http://169.254.169.254/latest/meta-data' }); return res.end(); }
    if (req.url === '/private-name') { res.writeHead(302, { Location: 'http://db.internal/x.pdf' }); return res.end(); }
    if (req.url === '/loop') { hops++; res.writeHead(302, { Location: '/loop' }); return res.end(); }
    if (req.url === '/missing') { res.writeHead(404); return res.end(); }
    if (req.url === '/declared') { res.writeHead(200, { 'Content-Length': '5000' }); return res.end('x'.repeat(5000)); }
    if (req.url === '/chunked') { res.writeHead(200); res.write('x'.repeat(800)); return res.end('y'.repeat(800)); }
    if (req.url === '/empty') { res.writeHead(200); return res.end(); }
    return res.end('ok');
  }, async (base, options) => {
    await assert.rejects(downloadUrl(`${base}/meta`, options), /neveřejné sítě/);
    await assert.rejects(downloadUrl(`${base}/private-name`, options), /neveřejné sítě/);
    await assert.rejects(downloadUrl(`${base}/loop`, options), /přesměrovává víc než 5×/);
    assert.equal(hops, 6);
    await assert.rejects(downloadUrl(`${base}/missing`, options), /HTTP 404/);
    await assert.rejects(downloadUrl(`${base}/declared`, options), /strop je 0 MB|strop je/);
    await assert.rejects(downloadUrl(`${base}/chunked`, options), /větší než strop/);
    await assert.rejects(downloadUrl(`${base}/empty`, options), /prázdný/);
  });
});

test('bez výjimky pro testovací adresu se lokální server stáhnout nedá', async () => {
  await withServer((req, res) => res.end('%PDF'), async (base, options) => {
    await assert.rejects(
      downloadUrl(`${base}/f.pdf`, { maxBytes: options.maxBytes, resolve: options.resolve, ports: options.ports }),
      /neveřejné sítě/,
    );
  });
});

test('stažení po limitu času skončí srozumitelnou chybou', async () => {
  await withServer((req, res) => { res.writeHead(200); res.write('x'); }, async (base, options) => {
    await assert.rejects(downloadUrl(`${base}/slow`, { ...options, timeoutMs: 200 }), /nestihlo limit/);
  });
});

test('po přesměrování a chybové odpovědi se spojení hned zavře (nevisí na pomalém těle)', async () => {
  const open = new Set();
  await withServer((req, res) => {
    open.add(res);
    res.on('close', () => open.delete(res));
    if (req.url === '/redir') { res.writeHead(302, { Location: '/ok.pdf' }); }
    else if (req.url === '/err') { res.writeHead(500); }
    else { res.writeHead(200); return res.end('%PDF'); }
    const timer = setInterval(() => res.write('x'), 50);
    res.on('close', () => clearInterval(timer));
    return undefined;
  }, async (base, options) => {
    await downloadUrl(`${base}/redir`, options);
    await assert.rejects(downloadUrl(`${base}/err`, options), /HTTP 500/);
    await new Promise((ok) => setTimeout(ok, 200));
    assert.equal(open.size, 0, 'žádné spojení nezůstalo otevřené');
  });
});
