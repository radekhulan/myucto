import type { PeriodFundingEntries, PeriodFundingItem, PeriodFundingKind, PeriodFundingReason, PeriodFundingUnused } from '@/api/nonprofitTaxPeriodFunding'
import type { PeriodRecordFunding, PeriodRecordMode } from '@/api/nonprofitTaxPeriodRecords'
import { money } from './j6Labels'
import { periodEntryLabel } from './j6PeriodRecords'

type Translate = (key: string, params?: Record<string, unknown>) => string

export const PERIOD_FUNDING_KINDS: readonly PeriodFundingKind[] = ['pool', 'link']
/** Pořadí tříd v přehledu: co se zapíše, co zbývá vyřešit, co se nemění. */
export const PERIOD_FUNDING_CLASSES: Record<PeriodRecordMode, readonly string[]> = {
  save: ['new', 'new_with_overwrite', 'overwrite', 'stale', 'conflict', 'refused', 'absent', 'link', 'same'],
  apply: ['write', 'update', 'replace', 'link', 'removed', 'confirm_removed', 'conflict_removed', 'confirm', 'conflict', 'cancelled', 'resave', 'manual', 'kept', 'same'],
}

/** Řádek deníku podle dokladu a popisu, bez nich číslem řádku. */
export function fundingLineLabel(t: Translate, id: string, entries: PeriodFundingEntries | undefined): string {
  return periodEntryLabel((entries as Record<string, never> | undefined)?.[id]) || t('nonprofitTaxJ6.source.lineLabel', { line: id.replace(/^line:/, '') })
}
/** Fond podle druhu a zdroje, vazba podle obou konců. */
export function fundingKeyLabel(t: Translate, kind: PeriodFundingKind, key: string, entries: PeriodFundingEntries | undefined): string {
  const [first = '', second = ''] = key.split('|')
  return kind === 'pool' ? `${t('nonprofitTaxJ6.funding.poolKinds.' + first)} · ${fundingLineLabel(t, second, entries)}`
    : `${fundingLineLabel(t, first, entries)} → ${fundingLineLabel(t, second, entries)}`
}
export function fundingReasonText(t: Translate, reason: PeriodFundingReason, entries: PeriodFundingEntries | undefined): string {
  const text = t('nonprofitTaxPeriodRecords.funding.why.' + reason.reason)
  const what = reason.pool ? fundingKeyLabel(t, 'pool', reason.pool, entries) : reason.source_id ? fundingLineLabel(t, reason.source_id, entries) : ''
  return what ? `${what}: ${text}` : text
}
/** Uznatelná část čerpání vazby; nezadaný údaj (chybí nebo je null) se odliší od nuly. */
export function deductibleFundedText(t: Translate, locale: string, payload: { deductible_funded_cents?: number | null }): string {
  return payload.deductible_funded_cents == null ? t('nonprofitTaxJ6.funding.deductibleMissing')
    : t('nonprofitTaxJ6.funding.deductibleStated', { amount: money(locale, payload.deductible_funded_cents) })
}
/** Obsah uloženého záznamu: u fondu zdroj, vratky a čistá částka, u vazby její částka a uznatelná část. */
export function fundingContent(t: Translate, locale: string, record: PeriodRecordFunding): string {
  const amounts = record.record_kind === 'pool'
    ? t('nonprofitTaxPeriodRecords.funding.poolAmounts', { members: record.row.member_count, source: money(locale, record.row.source_cents), refund: money(locale, record.row.refund_cents), net: money(locale, record.row.net_cents) })
    : money(locale, record.payload.amount_cents) + ' · ' + deductibleFundedText(t, locale, record.payload)
  return [amounts, record.payload.evidence].filter(Boolean).join(' · ')
}

export type FundingAction = 'apply' | 'save' | 'take' | 'cancel'
/** Co s nepoužitým záznamem: použít, převzít k úpravě, uložit znovu; zrušit jde každý platný. Co vyřeší použití celého konceptu, radí jen to. */
export function unusedActions(row: PeriodFundingUnused): FundingAction[] {
  const active = row.saved?.state === 'active'
  // Samotný platný záznam jde použít, jen když jeho opory sedí.
  const usable = !active || !row.reasons.length
  const steps: FundingAction[] = row.reason === 'other_posture' ? ['take'] : row.reason === 'support' ? (row.settles ? [] : ['save']) : [...(usable ? ['apply' as const] : []), ...(row.saved ? ['take' as const] : [])]
  return active ? [...steps, 'cancel'] : steps
}
/** Akce u řádku náhledu celého konceptu; co jde provést hromadně, tlačítko u řádku nemá. */
export function planActions(mode: PeriodRecordMode, item: PeriodFundingItem): FundingAction[] {
  if (!item.saved) return []
  if (mode === 'save') return item.class === 'absent' ? ['take', 'cancel'] : []
  if (['confirm', 'confirm_removed', 'conflict', 'conflict_removed'].includes(item.class)) return ['take', 'cancel']
  return ['cancelled', 'removed'].includes(item.class) ? ['take'] : []
}
