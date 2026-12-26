import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import type { PeriodRecord, PeriodRecordDifference, PeriodRecordEntry, PeriodRecordInvalidated, PeriodRecordMode, PeriodRecordRow } from '@/api/nonprofitTaxPeriodRecords'
import { dateLabel, decisionFieldLabel, methodLabel, money, regimeLabel, titleLabel } from './j6Labels'
import type { PeriodRecordPlan, PeriodRecordSummary } from './useJ6PeriodRecords'

type Translate = (key: string, params?: Record<string, unknown>) => string

/** Pořadí tříd v přehledu: co se zapíše, co zbývá vyřešit, co se nemění. */
export const PERIOD_RECORD_CLASSES: Record<PeriodRecordMode, readonly string[]> = {
  save: ['new', 'new_with_activity', 'overwrite', 'stale', 'activity_conflict', 'refused', 'link', 'same', 'undecided'],
  apply: ['write', 'update', 'replace', 'link', 'removed', 'confirm_removed', 'refused_removed', 'confirm', 'cancelled', 'refused', 'resave', 'saved_refused', 'manual_refused', 'manual', 'kept', 'same', 'undecided'],
}
/** Řádky, které server jmenuje jen pro informaci: uložením se znovu zavede rozhodnutí, které u období někdo zrušil. */
export const PERIOD_RECORD_RENEWED: readonly string[] = ['new', 'new_with_activity']
const sum = (counts: Record<string, number>, names: readonly string[]) => names.reduce((total, name) => total + (counts[name] ?? 0), 0)

/** Liší se něco, co přepíše (uložení) nebo nahradí (použití) až výslovná volba uživatele? */
export function offersReplace(plan: PeriodRecordPlan): boolean {
  if (plan.funding.some(({ plan: funding }) => plan.mode === 'save' ? sum(funding.counts, ['overwrite', 'new_with_overwrite']) > 0 : funding.replaceable > 0)) return true
  return plan.mode === 'save' ? sum(plan.counts, ['overwrite']) > 0 || plan.activities.some(item => item.class === 'overwrite')
    : plan.replace || plan.replaceable > 0
}
/** Zapíše spuštění s touto volbou něco? */
export function writesSomething(plan: PeriodRecordPlan, replace: boolean): boolean {
  if (plan.funding.some(item => item.plan.changes > 0)) return true
  if (plan.mode === 'save') return sum(plan.counts, ['new', 'link']) > 0 || plan.activities.some(item => ['new', 'link'].includes(item.class)) || (replace && offersReplace(plan))
  return plan.changes > 0
}
/** Mění použití jen části řádků doložení činnosti, na kterém můžou stát i ruční rozhodnutí mimo výběr? */
export function touchesOtherRows(plan: PeriodRecordSummary): boolean {
  return plan.mode === 'apply' && !!(plan.scope.group || plan.scope.source_ids) && plan.activities.some(item => ['update', 'removed'].includes(item.class))
}
/** Třídy, které zápis s touto volbou provedl; ostatní počty výsledku říkají jen, co zůstalo beze změny. */
export function performedClasses(mode: PeriodRecordMode, replace: boolean): readonly string[] {
  if (mode === 'apply') return ['write', 'update', 'replace', 'link', 'removed', 'confirm_removed', 'refused_removed']
  return replace ? ['new', 'new_with_activity', 'overwrite', 'link'] : ['new', 'link']
}
/** Dopad jen těch činností, které průchod s touto volbou zapíše, a rozhodnutí neplatných už teď. */
export function invalidatedByPlan(plan: PeriodRecordPlan, replace: boolean): PeriodRecordInvalidated[] {
  const classes = ['new', 'write', 'update', 'removed', ...(replace ? ['overwrite'] : [])]
  const written = plan.activities.filter(item => classes.includes(item.class)).map(item => item.activity_kind_id)
  return plan.invalidated.filter(item => !item.pending || written.includes(item.activity_kind_id))
}
/** Počet rozhodnutí, která běh uložil nebo zapsal do konceptu. */
export function writtenCount(mode: PeriodRecordMode, counts: Record<string, number>, replace: boolean): number {
  return mode === 'save' ? sum(counts, replace ? ['new', 'new_with_activity', 'overwrite'] : ['new']) : sum(counts, ['write', 'update', 'replace'])
}

/** Důvod chyby v jazyce uživatele: přeložený kód, jinak zpráva serveru. */
export function periodErrorMessage(t: Translate, te: (key: string) => boolean, value: unknown): string {
  const code = apiErrorCode(value)
  const key = code ? 'nonprofitTaxJ6.errors.' + code : value instanceof Error && value.message.startsWith('nonprofitTaxJ6.') ? value.message : ''
  return key && te(key) ? t(key) : apiErrorMessage(value)
}

/** Řádek deníku podle stavu při uložení: datum, účet, částka. */
export function periodRowLabel(t: Translate, locale: string, row: PeriodRecordRow | null, sourceId: string): string {
  const parts = row ? [dateLabel(locale, row.date), row.account_code, row.amount_cents === null ? '' : money(locale, row.amount_cents)].filter(Boolean) : []
  return parts.length ? parts.join(' · ') : t('nonprofitTaxJ6.source.lineLabel', { line: sourceId.replace(/^line:/, '') })
}
/** Doklad a popis zápisu, které rozliší řádky se stejným datem, účtem a částkou. */
export const periodEntryLabel = (entry: PeriodRecordEntry | null | undefined): string => entry ? [entry.document_no, entry.description].filter(Boolean).join(' · ') : ''

const EXCERPT = 160
const LEAD = 40
/** Dlouhé texty zkrácené kolem prvního rozdílu, aby byl na obou stranách vidět; `more` = liší se i za zobrazenou částí. */
export function differingExcerpts(first: string, second: string): { texts: [string, string]; more: boolean } {
  const [a, b] = [Array.from(first), Array.from(second)]
  const shorter = Math.min(a.length, b.length)
  let same = 0
  while (same < shorter && a[same] === b[same]) same++
  let tail = 0
  while (tail < shorter - same && a[a.length - 1 - tail] === b[b.length - 1 - tail]) tail++
  const start = Math.max(a.length, b.length) <= EXCERPT ? 0 : Math.max(0, same - LEAD)
  const cut = (text: string[]) => (start > 0 ? '…' : '') + text.slice(start, start + EXCERPT).join('') + (text.length > start + EXCERPT ? '…' : '')
  return { texts: [cut(a), cut(b)], more: Math.max(a.length, b.length) - tail > start + EXCERPT }
}
const RECEIPT_LINE = 'facts.receipt.line_id'
const FACT_LABELS: Record<string, string> = { [RECEIPT_LINE]: 'receiptLine', 'facts.receipt.regime': 'receiptRegime', 'facts.receipt.treatment_evidence': 'receiptTreatmentEvidence' }
function differenceField(t: Translate, te: (key: string) => boolean, field: string): string {
  if (field === 'cohorts' || field.startsWith('cohorts.')) return [t('nonprofitTaxJ6.cohort'), field.slice('cohorts.'.length)].filter(Boolean).join(' ')
  if (field === 'facts' || field === 'facts.receipt') return t('nonprofitTaxPeriodRecords.differences.facts')
  const label = FACT_LABELS[field] ? t('nonprofitTaxJ6.' + FACT_LABELS[field]) : decisionFieldLabel(t, te, field)
  // Pole, které editor nezná, nemá popisek a vrátil by se jeho interní klíč.
  return label === field || label === field.slice('facts.'.length) ? t('nonprofitTaxPeriodRecords.differences.other') : label
}
function differenceValue(t: Translate, te: (key: string) => boolean, locale: string, field: string, value: unknown, entry?: PeriodRecordEntry | null): string {
  if (field === RECEIPT_LINE && typeof value === 'number') return [t('nonprofitTaxJ6.source.lineLabel', { line: value }), periodEntryLabel(entry)].filter(Boolean).join(' · ')
  if (typeof value === 'boolean') return t(value ? 'nonprofitTaxJ6.yes' : 'nonprofitTaxJ6.no')
  if (typeof value === 'number' && field.endsWith('_cents')) return money(locale, value)
  if (typeof value !== 'string') return JSON.stringify(value)
  if (field === 'title') return titleLabel(t, te, value)
  if (field === 'final_regime' || field === 'facts.receipt.regime') return regimeLabel(t, te, value)
  if (field === 'final_method') return methodLabel(t, te, value)
  if (field === 'facts.income_treatment' && te('nonprofitTaxJ6.incomeTreatments.' + value)) return t('nonprofitTaxJ6.incomeTreatments.' + value)
  return value
}
/** Rozdíly mezi konceptem a uloženým: název pole a obě hodnoty. Dvě různé hodnoty se nikdy nevypíšou stejně. */
export function differenceTexts(t: Translate, te: (key: string) => boolean, locale: string, items: readonly PeriodRecordDifference[]): { field: string; draft: string; saved: string; more: boolean }[] {
  return items.map(item => {
    const sides = [item.draft, item.saved]
    let texts = sides.map((value, index) => value === undefined ? '' : differenceValue(t, te, locale, item.field, value, index ? item.saved_entry : item.draft_entry))
    if (texts[0] === texts[1]) texts = sides.map(value => value === undefined ? '' : JSON.stringify(value))
    const shown = differingExcerpts(texts[0]!, texts[1]!)
    const [draft, saved] = sides.map((value, index) => value === undefined ? t('nonprofitTaxPeriodRecords.differences.missing')
      : value === '' || (Array.isArray(value) && !value.length) ? t('nonprofitTaxPeriodRecords.differences.empty') : t('nonprofitTaxPeriodRecords.differences.quoted', { value: shown.texts[index] }))
    return { field: differenceField(t, te, item.field), draft: draft!, saved: saved!, more: shown.more }
  })
}
/** Uloženo pro jiný stav řádku: tehdejší popis a rozdíl, který z data, účtu a částky vidět není. */
export function savedForLabel(t: Translate, locale: string, saved: PeriodRecordRow, row: PeriodRecordRow, sourceId: string, kindLabel: (id: string) => string): string {
  const before = periodRowLabel(t, locale, saved, sourceId)
  const kind = saved.activity_kind_id === null ? '' : String(saved.activity_kind_id)
  let text = t('nonprofitTaxPeriodRecords.savedFor', { row: before })
  if (kind !== String(row.activity_kind_id ?? '')) text += ' ' + t('nonprofitTaxPeriodRecords.savedForKind', { kind: kind ? kindLabel(kind) : t('nonprofitTaxPeriodRecords.noKind') })
  else if (before === periodRowLabel(t, locale, row, sourceId)) text += ' ' + t('nonprofitTaxPeriodRecords.savedForOther')
  return text
}
/** Postavení poplatníka z klíče `rules:<druh>` nebo `manual:<druh>`. */
export function periodPosture(record: Pick<PeriodRecord, 'posture_key'>): { kind: string; manual: boolean } {
  const [method, kind = ''] = record.posture_key.split(':')
  return { kind, manual: method === 'manual' }
}
