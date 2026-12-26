import { useI18n } from 'vue-i18n'

export interface NonprofitTaxPriorYear { period_id?: number; starts_on: string; ends_on: string; entry_ids: number[]; source_count: number; entry_count?: number }
interface NonprofitTaxFinding { code?: unknown; asserted?: unknown; expected?: unknown; message?: unknown; prior_years?: unknown }

function day(value: string): string {
  const date = new Date(value.slice(0, 10) + 'T00:00:00')
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString('cs-CZ')
}
/** Dřívější rok, na jehož zdroj posouzení navazuje, a účetní zápisy zdroje. */
export function priorYearLabel(year: NonprofitTaxPriorYear): string {
  const period = day(year.starts_on) + '–' + day(year.ends_on)
  if (year.entry_ids.length === 0) return period
  return period + ' (' + year.entry_ids.map(id => '#' + id).join(', ') + ((year.entry_count ?? year.source_count) > year.entry_ids.length ? ', …' : '') + ')'
}

/**
 * Text zjištění kontroly daňového posouzení (NonprofitTaxAssessmentGuard) i s údaji, které nese. Jediné místo pro uzávěrku,
 * měsíční kontrolu i box „Postup“. `unknown` = text kódu bez překladu v `checks`; výchozí je kód sám.
 */
export function useNonprofitTaxFindingText() {
  const { t, te } = useI18n()
  // Popisky postavení jsou v `checks` (stránka uzávěrky jmenný prostor nonprofitTaxJ6 nenačítá).
  function postureLabel(kind: unknown): string {
    if (typeof kind !== 'string') return t('checks.nonprofit_tax_findings.postureManual')
    return te('checks.nonprofit_tax_findings.postures.' + kind) ? t('checks.nonprofit_tax_findings.postures.' + kind) : kind
  }
  return (finding: unknown, unknown: (code: string) => string = code => code): string | null => {
    const f = finding as NonprofitTaxFinding | null
    if (!f || typeof f !== 'object' || typeof f.code !== 'string') return null
    const known = te('checks.nonprofit_tax_findings.' + f.code)
    // Hláška serveru (česky) jen tam, kde kód nemá překlad (stejně jako u ostatních zjištění).
    if (f.code === 'legal_profile_unavailable' && !known && typeof f.message === 'string' && f.message !== '') return f.message
    const base = known ? t('checks.nonprofit_tax_findings.' + f.code) : unknown(f.code)
    if (f.code === 'assessment_legal_profile_conflict' && typeof f.expected === 'string') {
      return base + ' (' + t('checks.nonprofit_tax_findings.posture', { asserted: postureLabel(f.asserted), expected: postureLabel(f.expected) }) + ')'
    }
    if (f.code === 'assessment_prior_year_stale' && Array.isArray(f.prior_years)) {
      return base + ': ' + (f.prior_years as NonprofitTaxPriorYear[]).map(priorYearLabel).join('; ')
    }
    return base
  }
}
