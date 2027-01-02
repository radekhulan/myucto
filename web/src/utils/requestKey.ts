/** Náhodný identifikátor požadavku. `crypto.randomUUID` prohlížeč nabízí jen přes HTTPS a na localhostu, aplikace ale běží i na HTTP v místní síti. */
export function requestKey(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID()
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('')
}
