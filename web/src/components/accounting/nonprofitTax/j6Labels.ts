import { dimensionsApi, type DimensionValue } from '@/api/dimensions'
import type { J6ActivityKindRef, J6DraftHeader, J6LineContext } from '@/api/nonprofitTaxJ6Types'

type Translate = (key: string, params?: Record<string, unknown>) => string
type Exists = (key: string) => boolean

/** Přeložený kód (režim, metoda, titul) se zachovaným kódem, pokud překlad chybí. */
export function codeLabel(t: Translate, te: Exists, prefix: string, code: string | null | undefined): string {
  if (code === null || code === undefined || code === '') return ''
  return te(prefix + '.' + code) ? t(prefix + '.' + code) : code
}
export const regimeLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'nonprofitTax.regimes', code)
export const titleLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'nonprofitTax.titles', code)
/** Počítá se v tomto konceptu roční test činností? Jen u úzkého základu daně a bez ruční metody. */
export const hasAnnualTest = (header: J6DraftHeader | null | undefined) => header?.profile?.kind === 'narrow_vpp' && !header.method
/**
 * Nápověda k titulu nákladu podle postavení konceptu: do ročního testu činností vstoupí náklad jen u úzkého základu
 * a s titulem `nonbusiness_cost` (J6AuthoritativeCalculator::classifyDecision). Ruční metoda test nepočítá, nápovědu nemá.
 */
export function expenseTitleHint(t: Translate, te: Exists, expense: boolean, header: J6DraftHeader | null | undefined): string {
  if (!expense || !header?.profile || header.method) return ''
  return t('nonprofitTaxJ6.expenseTitleHint.' + (hasAnnualTest(header) ? 'narrow' : 'other'),
    { nonbusiness: titleLabel(t, te, 'nonbusiness_cost'), cost: titleLabel(t, te, 'cost') })
}
export const activityLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'dimensions.system_values.activity', code)
export const methodLabel = (t: Translate, te: Exists, code: string | null | undefined) => codeLabel(t, te, 'nonprofitTaxJ6.restore.methods', code)

/** Popisek faktu rozhodnutí (`facts.<klíč>`), bez překladu klíč. */
export function factFieldLabel(t: Translate, te: Exists, key: string): string {
  return te('nonprofitTax.facts.' + key) ? t('nonprofitTax.facts.' + key) : te('nonprofitTaxJ6.factFields.' + key) ? t('nonprofitTaxJ6.factFields.' + key) : key
}
/** Pole chyby řádku, jehož druh činnosti nemá v konceptu doložení: náprava je v záložce Činnosti, ne v rozhodnutí. */
export const ACTIVITY_KIND_FIELD = 'activity_kind_id'
const DECISION_FIELD_KEYS: Record<string, string> = {
  title: 'nonprofitTaxJ6.titleField', evidence: 'nonprofitTaxJ6.evidence', legal_basis: 'nonprofitTaxJ6.legalBasis', cohort: 'nonprofitTaxJ6.cohort',
  deductible_cents: 'nonprofitTaxJ6.deductibleBeforeFunding', final_regime: 'nonprofitTaxJ6.regime', final_method: 'nonprofitTaxJ6.finalMethod',
  [ACTIVITY_KIND_FIELD]: 'nonprofitTaxJ6.activityKind',
}
/** Popisek pole rozhodnutí podle cesty z chyby serveru (`error.field`, např. `facts.claim_exemption`); null = bez pole. */
export function decisionFieldLabel(t: Translate, te: Exists, path: string | null | undefined): string {
  if (!path) return ''
  if (path.startsWith('facts.')) return factFieldLabel(t, te, path.slice('facts.'.length))
  return DECISION_FIELD_KEYS[path] ? t(DECISION_FIELD_KEYS[path]!) : path
}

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
/** Okamžik záznamu, který server vrací v UTC bez zóny, v místním čase. */
export function utcDateTimeLabel(locale: string, value: string): string {
  const at = new Date(value.slice(0, 19).replace(' ', 'T') + 'Z')
  if (Number.isNaN(at.getTime())) return value
  return new Intl.DateTimeFormat(locale, { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(at)
}

/**
 * Uložený odkaz na řádek deníku (`line:<id>`) jako doklad, popis a datum podle současného deníku (mapa `lines` stránky);
 * bez kontextu (řádek už v deníku není) zůstane číslo řádku.
 */
export function journalLineLabel(t: Translate, locale: string, id: string, context: J6LineContext | null | undefined): string {
  const match = /^line:(\d+)$/.exec(id)
  const fallback = match ? t('nonprofitTaxJ6.source.lineLabel', { line: match[1] }) : id
  return context ? [context.document_no || fallback, context.description, dateLabel(locale, context.date)].filter(Boolean).join(' · ') : fallback
}
