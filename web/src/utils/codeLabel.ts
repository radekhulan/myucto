type Translate = (key: string) => string

const warned = new Set<string>()

/**
 * Popisek kódové hodnoty (stav, zdroj, role…) z i18n klíče `${prefix}.${code}`.
 * Chybí-li překlad, vrátí syrový kód, aby UI nespadlo, a ve vývoji to jednou ohlásí
 * v konzoli. Pokrytí enumů z databáze hlídá test enumI18nCoverage.
 */
export function codeLabel(t: Translate, prefix: string, code: string | null | undefined): string {
  if (code === null || code === undefined || code === '') return ''
  const key = `${prefix}.${code}`
  const value = t(key)
  if (value !== key) return value
  if (import.meta.env.DEV && import.meta.env.MODE !== 'test' && !warned.has(key)) {
    warned.add(key)
    console.warn(`[i18n] chybí popisek kódu: ${key}`)
  }
  return code
}

/** Popisek typu zdroje zápisu deníku nebo typu propojeného dokladu. */
export function journalSourceLabel(t: Translate, type: string | null | undefined): string {
  return codeLabel(t, 'accounting.journal.source', type)
}
