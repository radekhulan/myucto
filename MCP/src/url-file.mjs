/**
 * Stažení souboru z URL pro nahrávací nástroje (`content_url`).
 *
 * Asistenti mají na vstup nástroje limit desítek kB, takže běžné PDF faktury
 * v `content_base64` neprojde. S `content_url` si soubor stáhne MCP server sám.
 *
 * Server ale nesmí sloužit jako proxy do vnitřní sítě (SSRF), proto:
 *  - jen http a https, bez přihlašovacích údajů v URL,
 *  - odmítnou se loopback, privátní, link-local (cloud metadata), CGNAT,
 *    multicast a rezervované adresy, i když k nim vede DNS jméno: kontrola
 *    běží ve vlastním `lookup` při každém připojení, takže DNS rebinding mezi
 *    kontrolou a spojením nepomůže,
 *  - jména `localhost`, `*.localhost`, `*.local`, `*.internal`, `*.home.arpa`,
 *  - jen porty 80 a 443: na vlastní veřejné IP serveru jde spojení přes `lo`
 *    a firewall ho nezastaví, ostatní služby hostu proto zůstávají mimo dosah;
 *    vlastní veřejné adresy hostingu zakáže `MYUCTO_URL_FETCH_DENY` (CIDR, čárkou),
 *  - přesměrování se sledují ručně (nejvýš 5) a každé se ověří znovu,
 *  - celkový časový limit a strop velikosti z `Content-Length` i během čtení.
 */

import { lookup as dnsLookup } from 'node:dns';
import http from 'node:http';
import https from 'node:https';
import { BlockList, isIP } from 'node:net';

export const URL_FETCH_TIMEOUT_MS = 30_000;
export const URL_FETCH_MAX_REDIRECTS = 5;

const BLOCKED = new BlockList();
for (const [net, prefix] of [
  ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
  ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
  ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
  // Azure WireServer: veřejná adresa dostupná jen z VM, vrací konfiguraci hostitele.
  ['168.63.129.16', 32],
]) BLOCKED.addSubnet(net, prefix, 'ipv4');
for (const [net, prefix] of [
  ['::', 96], ['::1', 128], ['::ffff:0:0:0', 96], ['64:ff9b:1::', 48], ['100::', 64],
  ['2001::', 32], ['2001:db8::', 32], ['2002::', 16], ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8],
]) BLOCKED.addSubnet(net, prefix, 'ipv6');

const BLOCKED_SUFFIXES = ['.localhost', '.local', '.internal', '.home.arpa'];
const ALLOWED_PORTS = new Set(['', '80', '443']);
const UNREACHABLE = 'adresa neexistuje, nebo míří do neveřejné sítě.';

/** Osm 16bitových skupin IPv6 adresy (včetně zápisu s IPv4 na konci), nebo null. */
function ipv6Groups(ip) {
  let text = ip.toLowerCase();
  const v4 = /(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(text);
  if (v4) {
    const b = v4.slice(1).map(Number);
    if (b.some((n) => n > 255)) return null;
    text = `${text.slice(0, v4.index)}${((b[0] << 8) | b[1]).toString(16)}:${((b[2] << 8) | b[3]).toString(16)}`;
  }
  const halves = text.split('::');
  if (halves.length > 2) return null;
  const head = halves[0] === '' ? [] : halves[0].split(':');
  const tail = halves.length === 2 && halves[1] !== '' ? halves[1].split(':') : [];
  const fill = halves.length === 2 ? 8 - head.length - tail.length : 0;
  if (fill < 0 || (halves.length === 1 && head.length !== 8)) return null;
  const groups = [...head, ...Array(fill).fill('0'), ...tail].map((g) => parseInt(g, 16));
  return groups.length === 8 && groups.every((g) => Number.isInteger(g) && g >= 0 && g <= 0xffff) ? groups : null;
}

/**
 * IPv4 uložená v posledních 32 bitech IPv6: mapovaná `::ffff:0:0/96`, přeložená
 * `::ffff:0:0:0/96` a NAT64 `64:ff9b::/96`. Jinak null.
 */
function embeddedIpv4(ip) {
  const g = ipv6Groups(ip);
  if (g === null) return null;
  const zero = (from, to) => g.slice(from, to).every((x) => x === 0);
  const mapped = zero(0, 5) && g[5] === 0xffff;
  const translated = zero(0, 4) && g[4] === 0xffff && g[5] === 0;
  const nat64 = g[0] === 0x64 && g[1] === 0xff9b && zero(2, 6);
  if (!mapped && !translated && !nat64) return null;
  return [g[6] >> 8, g[6] & 255, g[7] >> 8, g[7] & 255].join('.');
}

/**
 * Vlastní veřejné adresy hostingu z `MYUCTO_URL_FETCH_DENY` („203.0.113.7, 2001:db8::/48").
 * Neplatná položka se nepřeskočí potichu: rozbitá konfigurace stahování vypne úplně.
 */
export function denyListFromEnv(value = process.env.MYUCTO_URL_FETCH_DENY) {
  const list = new BlockList();
  for (const raw of String(value ?? '').split(',').map((v) => v.trim()).filter(Boolean)) {
    const [net, bits] = raw.split('/');
    const family = isIP(net);
    const max = family === 4 ? 32 : 128;
    const prefix = bits === undefined ? max : Number(bits);
    if (family === 0 || !Number.isInteger(prefix) || prefix < 0 || prefix > max) {
      return null;
    }
    list.addSubnet(net, prefix, family === 4 ? 'ipv4' : 'ipv6');
  }
  return list;
}

const DENY = denyListFromEnv();

/** Smí se na adresu připojit? Neplatná adresa je zakázaná. */
export function isBlockedAddress(ip, deny = DENY) {
  const address = String(ip ?? '').replace(/^\[|\]$/g, '').split('%')[0];
  const family = isIP(address);
  if (deny === null) return true;
  if (family === 4) return BLOCKED.check(address, 'ipv4') || deny.check(address, 'ipv4');
  if (family === 6) {
    const v4 = embeddedIpv4(address);
    if (v4 !== null) return BLOCKED.check(v4, 'ipv4') || deny.check(v4, 'ipv4');
    return BLOCKED.check(address, 'ipv6') || deny.check(address, 'ipv6');
  }
  return true;
}

export function isBlockedHostname(hostname) {
  const host = String(hostname ?? '').toLowerCase().replace(/\.$/, '');
  return host === '' || host === 'localhost' || BLOCKED_SUFFIXES.some((s) => host.endsWith(s));
}

/**
 * `lookup` pro http(s).request: přeloží jméno a odmítne ho, když kterákoli
 * z adres patří do zakázaných rozsahů.
 */
export function guardedLookup(isBlocked = isBlockedAddress, resolve = dnsLookup) {
  return (hostname, options, callback) => {
    const cb = typeof options === 'function' ? options : callback;
    const opts = typeof options === 'object' && options !== null ? options : {};
    resolve(hostname, { ...opts, all: true }, (err, addresses) => {
      // Jedna hláška pro nepřeložené i neveřejné jméno: rozdíl by prozradil vnitřní DNS.
      const refused = () => Object.assign(new Error(UNREACHABLE), { code: 'URL_BLOCKED' });
      if (err) return cb(refused());
      const list = Array.isArray(addresses) ? addresses : [{ address: addresses, family: opts.family || 4 }];
      if (list.length === 0 || list.some((a) => isBlocked(a.address))) return cb(refused());
      if (opts.all) return cb(null, list);
      return cb(null, list[0].address, list[0].family);
    });
  };
}

function urlError(message) {
  return Object.assign(new Error(message), { code: 'URL_REJECTED' });
}

/** Ověří adresu jednoho kroku stahování ještě před připojením. */
export function assertFetchableUrl(raw, isBlocked = isBlockedAddress, ports = ALLOWED_PORTS) {
  let url;
  try {
    url = raw instanceof URL ? raw : new URL(String(raw ?? '').trim());
  } catch {
    throw urlError('content_url není platná adresa URL.');
  }
  if (url.protocol !== 'http:' && url.protocol !== 'https:') {
    throw urlError(`content_url podporuje jen http a https, ne ${url.protocol.replace(':', '')}.`);
  }
  if (url.username !== '' || url.password !== '') {
    throw urlError('content_url nesmí obsahovat přihlašovací údaje.');
  }
  if (!ports.has(url.port)) {
    throw urlError(`content_url smí používat jen porty 80 a 443, ne ${url.port}.`);
  }
  const host = url.hostname.replace(/^\[|\]$/g, '');
  if (isIP(host) !== 0) {
    if (isBlocked(host)) throw urlError('content_url odmítnuto: míří do neveřejné sítě.');
  } else if (isBlockedHostname(host)) {
    throw urlError('content_url odmítnuto: míří do neveřejné sítě.');
  }
  return url;
}

function headerValue(value) {
  return Array.isArray(value) ? value[0] : value;
}

/** Název z `Content-Disposition` (RFC 6266, `filename*` má přednost). */
export function filenameFromDisposition(header) {
  const value = headerValue(header);
  if (typeof value !== 'string') return null;
  const star = /filename\*\s*=\s*([^;]+)/i.exec(value);
  if (star) {
    const m = /^[^']*'[^']*'(.+)$/.exec(star[1].trim().replace(/^"|"$/g, ''));
    if (m) {
      try {
        return decodeURIComponent(m[1]);
      } catch {
        // Neplatné kódování: zkusí se obyčejný filename.
      }
    }
  }
  const plain = /filename\s*=\s*("([^"]*)"|[^;]+)/i.exec(value);
  if (!plain) return null;
  return (plain[2] ?? plain[1]).trim() || null;
}

/** Poslední část cesty URL, nebo null. */
export function filenameFromUrl(url) {
  const last = url.pathname.split('/').filter(Boolean).pop();
  if (!last) return null;
  try {
    return decodeURIComponent(last);
  } catch {
    return last;
  }
}

/**
 * Stáhne soubor z veřejné URL.
 *
 * @param {string} rawUrl
 * @param {{maxBytes: number, timeoutMs?: number, maxRedirects?: number,
 *          isBlocked?: (ip: string) => boolean, resolve?: Function, ports?: Set<string>}} options
 * @returns {Promise<{bytes: Buffer, contentType: string|null, filename: string|null, url: string}>}
 */
export async function downloadUrl(rawUrl, {
  maxBytes, timeoutMs = URL_FETCH_TIMEOUT_MS, maxRedirects = URL_FETCH_MAX_REDIRECTS,
  isBlocked = isBlockedAddress, resolve = dnsLookup, ports = ALLOWED_PORTS,
} = {}) {
  if (!Number.isFinite(maxBytes) || maxBytes <= 0) throw new Error('Chybí strop velikosti souboru.');
  const lookup = guardedLookup(isBlocked, resolve);
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  const maxMb = Math.round(maxBytes / 1024 / 1024);
  try {
    let url = assertFetchableUrl(rawUrl, isBlocked, ports);
    for (let hop = 0; ; hop++) {
      const response = await requestOnce(url, lookup, controller.signal);
      const status = response.statusCode ?? 0;
      if (status >= 300 && status < 400 && response.headers.location) {
        // Tělo přesměrování se nečte: resume() by ho stahoval i po skončení funkce, bez limitu.
        response.destroy();
        if (hop >= maxRedirects) throw urlError(`content_url přesměrovává víc než ${maxRedirects}×.`);
        url = assertFetchableUrl(new URL(response.headers.location, url), isBlocked, ports);
        continue;
      }
      if (status < 200 || status >= 300) {
        response.destroy();
        throw urlError(`Stažení z content_url selhalo: server vrátil HTTP ${status}.`);
      }
      const declared = Number(headerValue(response.headers['content-length']));
      if (Number.isFinite(declared) && declared > maxBytes) {
        response.destroy();
        throw urlError(`Soubor z content_url má ${Math.round(declared / 1024)} kB, strop je ${maxMb} MB.`);
      }
      const chunks = [];
      let size = 0;
      for await (const chunk of response) {
        size += chunk.length;
        if (size > maxBytes) {
          response.destroy();
          throw urlError(`Soubor z content_url je větší než strop ${maxMb} MB.`);
        }
        chunks.push(chunk);
      }
      if (size === 0) throw urlError('Soubor z content_url je prázdný.');
      const type = headerValue(response.headers['content-type']);
      return {
        bytes: Buffer.concat(chunks, size),
        contentType: typeof type === 'string' ? type.split(';')[0].trim().toLowerCase() || null : null,
        filename: filenameFromDisposition(response.headers['content-disposition']) ?? filenameFromUrl(url),
        url: url.href,
      };
    }
  } catch (err) {
    if (controller.signal.aborted) {
      throw urlError(`Stažení z content_url nestihlo limit ${Math.round(timeoutMs / 1000)} s.`);
    }
    if (err?.code === 'URL_REJECTED') throw err;
    if (err?.code === 'URL_BLOCKED') throw urlError(`content_url odmítnuto: ${UNREACHABLE}`);
    throw urlError(`Stažení z content_url selhalo: ${err?.message ?? err}`);
  } finally {
    clearTimeout(timer);
    // Zavře i spojení, které nějakou cestou zůstalo otevřené.
    controller.abort();
  }
}

function requestOnce(url, lookup, signal) {
  const transport = url.protocol === 'https:' ? https : http;
  return new Promise((resolve, reject) => {
    const req = transport.request(url, {
      method: 'GET',
      agent: false,
      lookup,
      signal,
      headers: { 'User-Agent': 'myucto-mcp', Accept: '*/*', 'Accept-Encoding': 'identity' },
    }, resolve);
    req.on('error', reject);
    req.end();
  });
}
