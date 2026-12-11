import { dimensionsApi, type DimensionValue } from '@/api/dimensions'
import type { J6ActivityKindRef } from '@/api/nonprofitTaxJ6Types'

type Translate = (key: string, params?: Record<string, unknown>) => string
type Exists = (key: string) => boolean

/** Přeložený kód (režim, metoda, titul) se zachovaným kódem, pokud překlad chybí. */
export function codeLabel(t: Translate, te: Exists, prefix: string, code: string | null | undefined): string {
  if (code === null || code === undefined || code === '') return ''
  return te(prefix + '.' + code) ? t(prefix + '.' + code) : code
}
export const regimeLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'nonprofitTax.regimes', code)
export const titleLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'nonprofitTax.titles', code)
export const methodLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'nonprofitTaxJ6.restore.methods', code)

/** Název druhu činnosti „kód – název“, bez číselníku jen přeložený zástupný text s id. */
export function activityKindLabel(t: Translate, ref: J6ActivityKindRef | DimensionValue | null | undefined, id: number | string | null | undefined): string {
  if (ref && (ref.name || ref.code)) return [ref.code, ref.name].filter(Boolean).join(' – ')
  if (id === null || id === undefined || id === '') return ''
  return t('nonprofitTaxJ6.activityKindUnknown', { id: String(id) })
}

/**
 * Všechny hodnoty dimenze druhu činnosti (osa `activity_kind`) firmy, i deaktivované: posouzení minulého
 * období musí ukázat název druhu, který firma mezitím vyřadila. Nabídky výběru berou jen aktivní (`activeKinds`).
 */
export async function loadActivityKinds(): Promise<DimensionValue[]> {
  const overview = await dimensionsApi.overview()
  const type = overview.types.find(candidate => candidate.system_key === 'activity_kind')
  return type ? overview.values.filter(value => value.type_id === type.id) : []
}
export const activeKinds = (kinds: DimensionValue[]): DimensionValue[] => kinds.filter(kind => kind.is_active)

export function money(locale: string, cents: number | null | undefined): string {
  if (typeof cents !== 'number') return '—'
  return new Intl.NumberFormat(locale, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}
export function dateLabel(locale: string, value: string | null | undefined): string {
  if (!value) return ''
  return new Intl.DateTimeFormat(locale).format(new Date(value + 'T00:00:00'))
}
