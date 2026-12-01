const service = 'https://ags.cuzk.gov.cz/arcgis/rest/services/RUIAN/MapServer/'

export interface RuianAddress {
  code: string
  address: string
}

async function request(path: string, params: Record<string, string>, signal: AbortSignal) {
  const url = new URL(path, service)
  url.search = new URLSearchParams({ ...params, f: 'json' }).toString()
  const response = await fetch(url, { signal, credentials: 'omit', referrerPolicy: 'no-referrer' })
  if (!response.ok) throw new Error('ČÚZK: ' + response.status)
  const data = await response.json()
  // ArcGIS vrací chyby služby i s HTTP 200.
  if (data.error) throw new Error('ČÚZK: ' + data.error.code)
  return data
}

export async function searchRuianAddresses(text: string, signal: AbortSignal): Promise<RuianAddress[]> {
  const { suggestions } = await request('exts/GeocodeSOE/tables/1/suggest', { text, maxSuggestions: '5' }, signal)
  const ids: string[] = []
  for (const suggestion of suggestions) {
    if (!suggestion.isCollection && /^\d+$/.test(suggestion.magicKey)) ids.push(String(suggestion.magicKey))
  }
  if (!ids.length) return []

  // magicKey je OBJECTID v mapové vrstvě. Ukládá se až atribut kod konkrétního místa.
  const { features } = await request('1/query', {
    objectIds: ids.join(','), outFields: 'objectid,kod,adresa', returnGeometry: 'false',
  }, signal)
  const addresses = new Map<string, RuianAddress>()
  for (const { attributes } of features) {
    if (/^[1-9]\d{0,8}$/.test(attributes.kod) && typeof attributes.adresa === 'string' && attributes.adresa.trim()) {
      addresses.set(String(attributes.objectid), { code: String(attributes.kod), address: attributes.adresa })
    }
  }
  return ids.flatMap(id => addresses.get(id) ?? [])
}
