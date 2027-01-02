import { api } from './client'
import { downloadApiFile } from '@/utils/downloadFile'
import type { PackageOptions, PackageStarted, FundingKind } from './nonprofitFunding'

/** Pracovní evidence čerpání dotací (#403): interní routy /accounting/periods/{id}/funding-work. */
export type FundingWorkState = 'ok' | 'changed' | 'removed' | 'reversed'
export interface FundingWorkPeriod { id: number; starts_on: string; ends_on: string; status: string }
export interface FundingWorkLine {
 id: number; entry_id: number; period_id: number; account_id: number; account_code: string; account_name: string; side: 'debit' | 'credit'
 amount_cents: number; date: string; document_no: string | null; description: string | null; source_type: string; source_id: number | null
 posted: boolean; reversed: boolean; is_reversal: boolean; activity_kind_id: number | null
}
/** Podklady okna ruční částky za doklad a účet, stejné, jaké ověří uložení. */
export interface FundingWorkManualState { net_cents: number; dimension_cents: number; claimed_cents: number; action_cents: number; available_cents: number; unresolved_cents: number; exception: FundingManualAmount | null }
export interface FundingWorkCandidate extends FundingWorkLine { manual?: FundingWorkManualState; allocated_cents?: number; capacity_cents?: number; confirmed_source_key?: string | null; credit_notes?: number }
export interface FundingCondition { type_id: number; value_id: number }
export interface FundingConditions { action: FundingCondition[]; funded: FundingCondition[] }
/** Položka rozpočtu: aspoň jeden limit, jsou-li oba, platí nižší. */
export interface FundingBudgetItem { title: string; account_prefixes: string[]; limit_cents: number | null; limit_percent: string | null }
/** Náklady z dimenzí a položky rozpočtu; starší rozhraní je neposílá a server je pak nemění. */
export interface FundingDimensionSettings {
 conditions?: FundingConditions; action_account_prefixes?: string[]; action_budget_cents?: number | null; max_share_percent?: string | null; budget_items?: FundingBudgetItem[]
}
export interface FundingWorkSourceInput extends FundingDimensionSettings {
 provider_id: number; kind: FundingKind; title: string; contract_ref: string | null; budget_cents: number; valid_from: string; valid_to: string
 activity_kind_ids: number[]; account_prefixes: string[]; legacy_source_key: string | null
}
export interface FundingWorkSource extends FundingWorkSourceInput {
 id: number; period_id: number; provider_label: string; status: 'active' | 'cancelled'; row_version: number; created_at: string; updated_at: string | null
}
export type FundingReasonCode = 'value_unavailable' | 'value_outside_branch' | 'income_review' | 'cost_review' | 'exception_stale' | 'exception_account' | 'overclaimed' | 'group_unreadable'
 | 'unresolved_correction' | 'later_correction' | 'earlier_correction' | 'unlinked_correction' | 'discount_elsewhere'
/** Hrazeno v položce rozpočtu; `limit_cents` je platný limit, `counted_cents` částka po něm. */
export interface FundingItemTotals { title: string; account_prefixes: string[]; limit_cents: number; claimed_cents: number; counted_cents: number; remaining_cents: number; over_cents: number }
/** Uznatelná dotace; `action_cents` null = zdroj s vazbami náklady akce nezná, položky jen u zdroje, který je má. */
export interface FundingEligibleTotals {
 claimed_cents: number; action_cents: number | null; eligible_cents: number; share_cents: number | null; decided_by: Array<'granted' | 'share' | 'funded'>
 exceeded_cents: number; return_cents: number | null; pay_cents: number | null; final: boolean; blocked: boolean
 reasons: Array<{ code: FundingReasonCode; class: string; open: boolean; count: number; cents: number }>
 limited_cents?: number; outside_cents?: number; items?: FundingItemTotals[]
}
/** Náklady zdroje z dimenzí jsou null, dokud se nedočtou; `dimension` zdroj bez podmínek nemá, s položkami rozpočtu má místo něj `eligible`. */
export interface FundingWorkTotals {
 budget_cents: number; received_cents: number; allocated_cents: number | null; documented_cents: number | null; remaining_cents: number | null
 review_count: number; review_cents: number; income_count: number; allocation_count: number | null; dimension?: FundingEligibleTotals | null; eligible?: FundingEligibleTotals
}
export interface FundingManualAmount { id: number; amount_cents: number; action_cents: number | null; unresolved_cents: number; reason: string | null; row_version: number }
/** Náklad zdroje z dimenzí: jeden doklad a účet. */
export interface FundingWorkGroup {
 key: string; document_key: string; document_type: string; document_id: number; entry_id: number; date: string; account_id: number; account_code: string
 entry: { document_no: string | null; description: string | null; source_type: string; source_id: number | null } | null
 net_cents: number; dimension_cents: number; claimed_cents: number; action_cents: number; origin: 'dimension' | 'manual'; later_cents: number; unresolved_cents: number
 exception: FundingManualAmount | null; reasons: Partial<Record<FundingReasonCode, number>> | []; overlap_sources: Array<{ id: number; title: string }>
 lines: Array<{ line_id: number; entry_id: number }>
 /** Čerpání nákladu v potvrzeném J6, jen když se součet zdroje liší; 0 = v posouzení není. */
 assessed_cents?: number
}
interface FundingWorkLink {
 id: number; source_id: number; line_id: number | null; linked_line_id: number; entry_id: number; account_id: number; account_code: string | null
 entry_source_type: string | null; entry_source_id: number | null; entry_date: string; row_version: number; amount_cents: number; state: FundingWorkState
 review_reason: string | null; document_no: string | null; line: FundingWorkLine | null; relink_candidates?: FundingWorkLine[]; confirmed_source_key?: string | null
}
export type FundingWorkIncome = FundingWorkLink
export interface FundingWorkAllocation extends FundingWorkLink { line_amount_cents: number; note: string | null; payment_state?: 'paid' | 'partial' | 'unpaid' | null; assessed_cents?: number }
export interface FundingWorkHistory { id: number; income_id: number | null; allocation_id: number | null; action: string; before: Record<string, unknown> | null; after: Record<string, unknown> | null; reason: string | null; created_at: string; actor: string | null }
export interface FundingWorkOverview { period: FundingWorkPeriod; editable: boolean; totals_batch?: number; sources: Array<FundingWorkSource & { totals: FundingWorkTotals; costs_pending?: boolean }> }
export interface FundingWorkSourceTotals { period_id: number; sources: Array<{ id: number; row_version: number; totals: FundingWorkTotals }> }
export interface FundingWorkDetail {
 period: FundingWorkPeriod; editable: boolean; source: FundingWorkSource; totals: FundingWorkTotals
 incomes: FundingWorkIncome[]; allocations: FundingWorkAllocation[]; allocations_page: number; allocations_more: boolean
 costs_pending?: boolean; assessed_pending?: boolean; groups?: FundingWorkGroup[]; groups_more?: boolean; history: FundingWorkHistory[]
 /** Čerpání zdroje v posledním potvrzeném posouzení J6; `cents` null = posouzení nejde ověřit, `exact` false = částky nákladů porovnat nešlo, sedí součet. */
 assessed?: { state: 'same' | 'different' | 'outdated' | 'shared'; cents: number | null; expected_cents: number; shared?: boolean; exact?: boolean; extra?: FundingAssessedExtra } | null
}
/** Náklady, které potvrzené posouzení ze zdroje čerpá a v Grantech u něj nejsou; `rows` jen prvních 50. */
export interface FundingAssessedExtra { count: number; cents: number; rows: Array<{ line_id: number; date: string; document_no: string | null; account_code: string; description: string | null; cents: number }> }
/** Údaje průběžného zdroje pro formulář potvrzeného zdroje. */
export interface FundingWorkPrefill {
 id: number; kind: FundingKind; title: string; contract_ref: string | null; provider_id: number; provider_label: string; budget_cents: number; valid_from: string; valid_to: string
 account_prefixes: string[]; income_line_ids: number[]; account_codes: string[]; activity_kind_ids: number[]
}
export interface FundingWorkChoices {
 providers: Array<{ id: number; label: string }>; providers_more: boolean; activities: Array<{ id: number; label: string }>
 accounts: Array<{ code: string; label: string }>; confirmed_sources: Array<{ key: string; label: string }>
}
/** Vedle zdrojů z dimenzí se hledá po částech: `next` je místo, odkud pokračovat, `searched_to` den, kam hledání došlo. */
export interface FundingWorkCandidates { rows: FundingWorkCandidate[]; more: boolean; next?: string | null; searched_to?: string | null }
export type FundingDecision = 'keep' | 'remove'
export interface FundingPreviewDocument { type: string; id: number; document_symbol: string | null }
export interface FundingPreviewLink {
 allocation_id: number; document_key: string; account_id: number; account_code: string | null; document_no: string | null; date: string; amount_cents: number; review_reason: string | null
 decision: FundingDecision | null; linked_cents: number; dimension_cents: number; outcome: 'matches' | 'exception' | 'removed' | 'undecided'
}
export interface FundingPreviewException {
 exception_id: number; reason: string | null; decision: FundingDecision | null; keep_blocked?: 'zero' | 'no_line' | 'capacity' | null; before_cents: number; after_cents: number
 action_before_cents: number; action_after_cents: number; account_code: string | null; document_key: string; amount_cents: number; action_cents?: number; document?: FundingPreviewDocument
}
export interface FundingWorkPreview { before: FundingWorkTotals | null; after: FundingWorkTotals; links: FundingPreviewLink[]; exceptions: FundingPreviewException[]; preview_hash: string }
export interface FundingDecisions { review_links: Array<{ allocation_id: number; decision: FundingDecision }>; review_exceptions: Array<{ exception_id: number; decision: FundingDecision }> }
export type FundingManualTarget = { document_key: string; account_id: number } | { line_id: number }
export interface FundingManualInput { amount_cents: number; action_cents: number | null; unresolved_cents: number; seen_net_cents: number; seen_claimed_cents: number; seen_action_cents: number; reason: string | null; expected_version: number | null }
export interface FundingWorkAllocationItem { line_id: number; amount_cents: number; note?: string | null }

const options = (supplier: number) => ({ headers: { 'X-Supplier-Id': String(supplier) } })
const base = (period: number) => `/accounting/periods/${period}/funding-work`

export const fundingWorkApi = {
 overview: (supplier: number, period: number) => api.get<FundingWorkOverview>(base(period), options(supplier)).then(r => r.data),
 totals: (supplier: number, period: number, sources: number[]) => api.get<FundingWorkSourceTotals>(`${base(period)}/totals`, { ...options(supplier), params: { sources: sources.join(',') } }).then(r => r.data),
 choices: (supplier: number, period: number, search = '') => api.get<FundingWorkChoices>(`${base(period)}/choices`, { ...options(supplier), params: { search } }).then(r => r.data),
 incomeCandidates: (supplier: number, period: number, source: number, search: string, page: number) => api.get<FundingWorkCandidates>(`${base(period)}/sources/${source}/income-candidates`, { ...options(supplier), params: { search, page } }).then(r => r.data),
 costCandidates: (supplier: number, period: number, source: number, search: string, page: number, after?: string) => api.get<FundingWorkCandidates>(`${base(period)}/sources/${source}/cost-candidates`, { ...options(supplier), params: { search, page, ...(after ? { after } : {}) } }).then(r => r.data),
 /** `costs = false` náklady z dimenzí nepočítá, detail je hned a částky jsou null. */
 detail: (supplier: number, period: number, source: number, page = 1, costs = true) => api.get<FundingWorkDetail>(`${base(period)}/sources/${source}`, { ...options(supplier), params: { page, ...(costs ? {} : { costs: 0 }) } }).then(r => r.data),
 prefill: (supplier: number, period: number, source: number) => api.get<FundingWorkPrefill>(`${base(period)}/sources/${source}/confirmed-prefill`, options(supplier)).then(r => r.data),
 documentList: (supplier: number, period: number, source: number) => downloadApiFile(`${base(period)}/sources/${source}/document-list`, 'soupiska-dokladu.xlsx', options(supplier).headers),
 startPackage: (supplier: number, period: number, source: number, body: PackageOptions) => api.post<PackageStarted>(`${base(period)}/sources/${source}/document-package/start`, body, options(supplier)).then(r => r.data),
 create: (supplier: number, period: number, body: FundingWorkSourceInput & { idempotency_key: string }) => api.post<FundingWorkDetail>(`${base(period)}/sources`, body, options(supplier)).then(r => r.data),
 update: (supplier: number, period: number, source: number, body: FundingWorkSourceInput & { expected_version: number; reason: string; preview_hash?: string } & Partial<FundingDecisions>) => api.put<FundingWorkDetail>(`${base(period)}/sources/${source}`, body, options(supplier)).then(r => r.data),
 /** Náhled uložení, nic neuloží; `source_id` null = nový zdroj. */
 preview: (supplier: number, period: number, body: FundingWorkSourceInput & { source_id: number | null; expected_version?: number; idempotency_key?: string } & FundingDecisions) => api.post<FundingWorkPreview>(`${base(period)}/sources/preview`, body, options(supplier)).then(r => r.data),
 saveManual: (supplier: number, period: number, source: number, body: FundingManualInput & FundingManualTarget) => api.put<FundingWorkDetail>(`${base(period)}/sources/${source}/exceptions`, body, options(supplier)).then(r => r.data),
 removeManual: (supplier: number, period: number, id: number, expected_version: number, reason: string) => api.post<FundingWorkDetail>(`${base(period)}/exceptions/${id}/remove`, { expected_version, reason }, options(supplier)).then(r => r.data),
 cancel: (supplier: number, period: number, source: number, expected_version: number, reason: string) => api.post<FundingWorkDetail>(`${base(period)}/sources/${source}/cancel`, { expected_version, reason }, options(supplier)).then(r => r.data),
 addIncomes: (supplier: number, period: number, source: number, line_ids: number[]) => api.post<FundingWorkDetail>(`${base(period)}/sources/${source}/incomes`, { line_ids }, options(supplier)).then(r => r.data),
 removeIncome: (supplier: number, period: number, income: number, expected_version: number, reason: string) => api.post<FundingWorkDetail>(`${base(period)}/incomes/${income}/remove`, { expected_version, reason }, options(supplier)).then(r => r.data),
 relinkIncome: (supplier: number, period: number, income: number, line_id: number, expected_version: number) => api.post<FundingWorkDetail>(`${base(period)}/incomes/${income}/relink`, { line_id, expected_version }, options(supplier)).then(r => r.data),
 allocate: (supplier: number, period: number, source: number, items: FundingWorkAllocationItem[]) => api.post<FundingWorkDetail>(`${base(period)}/sources/${source}/allocations`, { items }, options(supplier)).then(r => r.data),
 updateAllocation: (supplier: number, period: number, allocation: number, amount_cents: number, note: string | null, expected_version: number) => api.put<FundingWorkDetail>(`${base(period)}/allocations/${allocation}`, { amount_cents, note, expected_version }, options(supplier)).then(r => r.data),
 removeAllocation: (supplier: number, period: number, allocation: number, expected_version: number, reason: string) => api.post<FundingWorkDetail>(`${base(period)}/allocations/${allocation}/remove`, { expected_version, reason }, options(supplier)).then(r => r.data),
 relinkAllocation: (supplier: number, period: number, allocation: number, line_id: number, amount_cents: number | null, expected_version: number) => api.post<FundingWorkDetail>(`${base(period)}/allocations/${allocation}/relink`, { line_id, amount_cents, expected_version }, options(supplier)).then(r => r.data),
}
