import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import type { PeriodRecord, PeriodRecordInvalidated, PeriodRecordMode, PeriodRecordRow } from '@/api/nonprofitTaxPeriodRecords'
import { dateLabel, money } from './j6Labels'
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
  return plan.mode === 'save' ? sum(plan.counts, ['overwrite']) > 0 || plan.activities.some(item => item.class === 'overwrite')
    : plan.replace || plan.replaceable > 0
}
/** Zapíše spuštění s touto volbou něco? */
export function writesSomething(plan: PeriodRecordPlan, replace: boolean): boolean {
  if (plan.mode === 'save') return sum(plan.counts, ['new', 'link']) > 0 || plan.activities.some(item => ['new', 'link'].includes(item.class)) || (replace && offersReplace(plan))
  return plan.changes > 0
}
/** Mění použití jen části řádků doložení činnosti, na kterém můžou stát i ruční rozhodnutí mimo výběr? */
export function touchesOtherRows(plan: PeriodRecordSummary): boolean {
  return plan.mode === 'apply' && !!(plan.scope.group || plan.scope.source_ids) && plan.activities.some(item => ['update', 'removed'].includes(item.class))
}
/** Třídy, které zápis vyřídil: ve výsledku se řádky už jmenovitě nevypisují, zůstávají jen ty, u nichž je co řešit. */
export function settledClasses(mode: PeriodRecordMode, replace: boolean): readonly string[] {
  if (mode === 'apply') return ['write', 'update', 'replace', 'link']
  return replace ? ['new', 'new_with_activity', 'overwrite', 'link'] : ['new', 'link']
}
/** Třídy, jejichž rozhodnutí použití z konceptu odebere. */
export const PERIOD_RECORD_REMOVED: readonly string[] = ['removed', 'confirm_removed', 'refused_removed']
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
