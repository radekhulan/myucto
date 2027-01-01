import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import { journalEntryLink, journalSourceLink } from '@/utils/journalSourceLink'
import type { FundingReasonCode, FundingWorkGroup, FundingWorkSource, FundingWorkTotals } from '@/api/nonprofitFundingWork'

/** Důvody, které jen informují: výsledek zdroje nemění a do „Ke kontrole“ se nepočítají. */
export const INFO_REASONS: FundingReasonCode[] = ['later_correction', 'earlier_correction', 'unlinked_correction', 'discount_elsewhere']
/** Důvody celého zdroje, ne jednoho dokladu. */
export const SOURCE_REASONS: FundingReasonCode[] = ['value_unavailable', 'value_outside_branch', 'income_review']

export function useFundingMoney() {
 const { locale } = useI18n()
 return (cents: number | null | undefined) => cents == null ? '—' : new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}

/** Čím se náklad liší v potvrzeném posouzení J6; prázdné = neliší se, nebo se nesrovnává. */
export function useAssessedNote() {
 const { t } = useI18n(), money = useFundingMoney()
 return (assessed: number | undefined, cents: number) => assessed === undefined || assessed === cents || assessed === 0 && cents < 0 ? '' : assessed === 0 ? t('nonprofitFunding.work.assessedCostNone') : t('nonprofitFunding.work.assessedCost', { amount: money(assessed) })
}

export function amountText(cents: number): string { return (cents / 100).toFixed(2) }

/** Důvody dokladu; prázdný seznam posílá server jako pole. */
export function groupReasons(group: FundingWorkGroup): Array<{ code: FundingReasonCode; cents: number; info: boolean }> {
 return (Object.entries(group.reasons) as Array<[FundingReasonCode, number]>).map(([code, cents]) => ({ code, cents, info: INFO_REASONS.includes(code) }))
}

/** Kolik věcí brání konečnému výsledku; u zdroje bez podmínek počet vazeb ke kontrole. */
export function reviewCount(totals: FundingWorkTotals): number {
 return totals.dimension ? totals.dimension.reasons.reduce((sum, r) => sum + (r.open ? r.count : 0), 0) : totals.review_count
}

/** Uznatelná dotace závisí na nákladech akce. */
export function hasShare(source: Pick<FundingWorkSource, 'max_share_percent' | 'action_budget_cents'>): boolean {
 return source.max_share_percent != null || source.action_budget_cents != null
}

/** Podíl bez zbytečných nul: „60.0000“ → „60“. */
export function percentText(value: string): string { return value.includes('.') ? value.replace(/\.?0+$/, '') : value }

/** Prvotní doklad, a když stránku nemá, jeho zápis v deníku. */
export function groupLink(group: FundingWorkGroup): RouteLocationRaw | null {
 if (!group.entry_id) return null
 return (group.entry && journalSourceLink(group.entry)) || journalEntryLink(group.entry_id)
}

export function groupDocument(group: FundingWorkGroup): string { return group.entry?.document_no || `#${group.document_id}` }
