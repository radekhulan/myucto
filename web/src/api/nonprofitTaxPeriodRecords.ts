import { api } from './client'
import { options } from './nonprofitTaxJ6'
import type { J6TaxActivity, J6TaxDecision, J6TaxFundingLink, J6TaxPool } from './nonprofitTaxJ6Types'

/** Uložit rozhodnutí konceptu k období, nebo použít uložená v konceptu. */
export type PeriodRecordMode = 'save' | 'apply'
/** Celý koncept, jedna skupina řádků, nebo vyjmenované řádky (nejvýš 500). */
export interface PeriodRecordScope { group?: string; source_ids?: string[] }
/** Řádek deníku v době uložení. */
export interface PeriodRecordRow {
  line_id: number | null; account_code: string | null; date: string | null; kind: string | null; amount_cents: number | null
  activity: string | null; activity_kind_id: number | string | null; tax_regime: string | null; group: string
}
/** Doklad a popis zápisu podle dnešního deníku; null = řádek v deníku už není. */
export interface PeriodRecordEntry { document_no: string | null; description: string | null }
/** Pole, ve kterém se obsah konceptu liší od uloženého; chybějící strana = pole v záznamu není. `*_entry` = doklad odkazovaného řádku přijetí. */
export interface PeriodRecordDifference { field: string; draft?: unknown; saved?: unknown; draft_entry?: PeriodRecordEntry | null; saved_entry?: PeriodRecordEntry | null }
interface PeriodRecordBase {
  id: number; record_key: string; version_no: number; state: 'active' | 'cancelled'
  note: string | null; author: string | null; created_at: string; posture_key: string
}
/** Fond nebo vazba financování; doklady podle `line:<id>`, prázdnou mapu posílá PHP jako []. */
export type PeriodRecordFunding = PeriodRecordBase & { entries?: Record<string, PeriodRecordEntry> | [] } & (
  /** `dependents` = kolik platných vazeb na fondu stojí. */
  | { record_kind: 'pool'; payload: J6TaxPool; row: { member_count: number; net_cents: number; source_cents: number; refund_cents: number }; dependents?: number }
  | { record_kind: 'link'; payload: J6TaxFundingLink; row: { pools: string[]; deductible_cents: number | null; released_cents: number } })
export type PeriodRecord =
  | PeriodRecordFunding
  /** `funding` = klíče platných fondů a vazeb, které na rozhodnutí stojí (historie je nenese). */
  | PeriodRecordBase & { record_kind: 'decision'; payload: J6TaxDecision; row: PeriodRecordRow; entry?: PeriodRecordEntry | null; funding?: { pool: string[]; link: string[] } }
  /** `dependents` = kolik platných rozhodnutí období na doložení činnosti stojí (historie ho nenese). */
  | PeriodRecordBase & { record_kind: 'activity'; payload: J6TaxActivity; row: null; dependents?: number }
/** `check` = ověření podkladů seznamu zaniklých pro další stránku. */
export interface PeriodRecordPage { head: number; rows: PeriodRecord[]; next: number | null; check?: string | null }

export interface PeriodRecordSaved<P> {
  id: number; version_no: number; state: 'active' | 'cancelled'; payload: P; row: PeriodRecordRow | null; author: string | null; created_at: string; note: string | null
}
export interface PeriodRecordItem {
  source_id: string; class: string; row: PeriodRecordRow; title: string | null; saved: PeriodRecordSaved<J6TaxDecision> | null
  error: { code: string; field: string | null; message: string } | null
  entry?: PeriodRecordEntry | null
  differences?: PeriodRecordDifference[]
  /** Odmítnuté rozhodnutí, které je u období uložené ve stejné podobě. */
  same?: boolean
  /** Uložené nebo zrušené rozhodnutí vzniklo pro jiný stav řádku, než je dnes. */
  row_changed?: boolean
  /** Uložené nejde použít a pravidly neprojde ani ponechané ruční rozhodnutí. */
  own_refused?: boolean
}
export interface PeriodRecordActivityItem { activity_kind_id: string; class: string; saved: PeriodRecordSaved<J6TaxActivity> | null; removed_cohorts?: string[]; differences?: PeriodRecordDifference[] }
/** Výsledek jednoho kroku; `next` = pokračování, null = hotovo. */
export interface PeriodRecordStep {
  counts: Record<string, number>; items: PeriodRecordItem[]; activities: PeriodRecordActivityItem[]; next: number | null; revision: number; head: number
  /** Kolik záznamů krok zapíše, odebere nebo spojí s uloženými. */
  changes: number
}
/** Rozhodnutí, která kvůli doložení činnosti neplatí; `pending` = jen když se tato činnost zapíše (je v `activities` některého kroku). */
export interface PeriodRecordInvalidated { activity_kind_id: string; decisions: number; pending: boolean }
/** Krok náhledu; ověření podkladů a dotčená rozhodnutí nese jen první. */
export interface PeriodRecordPlanStep extends PeriodRecordStep {
  posture: string; check: string | null; invalidated: PeriodRecordInvalidated[] | null
  /** Uložení části řádků: klíče platných fondů a vazeb, které stojí na dosavadní podobě rozhodnutí. */
  affected_funding?: { pool: string[]; link: string[] }
}
export interface PeriodRecordPlanRequest extends PeriodRecordScope { revision: number; replace: boolean; after?: number; expected_head?: number }
export interface PeriodRecordWriteRequest extends PeriodRecordScope { revision: number; replace: boolean; after?: number; expected_head: number; check: string }
export interface PeriodRecordFilter { kind?: 'decision' | 'activity' | 'pool' | 'link' | 'all'; group?: string; posture?: string; state?: 'cancelled' }

const base = (period: number) => `/accounting/periods/${period}/nonprofit-tax`

export const nonprofitTaxPeriodRecordsApi = {
  list: (supplier: number, period: number, filter: PeriodRecordFilter = {}, after?: number | null) => api.get<PeriodRecordPage>(`${base(period)}/period-records`,
    { ...options(supplier), params: { ...filter, ...(after ? { after } : {}), limit: 100 } }).then(r => r.data),
  history: (supplier: number, period: number, id: number) => api.get<{ versions: PeriodRecord[] }>(`${base(period)}/period-records/${id}/history`, options(supplier)).then(r => r.data.versions),
  cancel: (supplier: number, period: number, body: { ids: number[]; note: string; expected_head: number }) => api.post<{ head: number }>(`${base(period)}/period-records/cancel`, body, options(supplier)).then(r => r.data),
  plan: (supplier: number, period: number, draft: number, mode: PeriodRecordMode, body: PeriodRecordPlanRequest) => api.post<PeriodRecordPlanStep>(`${base(period)}/drafts/${draft}/period-records/${mode}-plan`, body, options(supplier)).then(r => r.data),
  write: (supplier: number, period: number, draft: number, mode: PeriodRecordMode, body: PeriodRecordWriteRequest) => api.post<PeriodRecordStep>(`${base(period)}/drafts/${draft}/period-records/${mode}`, body, options(supplier)).then(r => r.data),
  vanished: (supplier: number, period: number, draft: number, after?: number | null, check?: string | null) => api.get<PeriodRecordPage>(`${base(period)}/drafts/${draft}/period-records/vanished`,
    { ...options(supplier), params: { ...(after ? { after } : {}), ...(check ? { check } : {}) } }).then(r => r.data),
}
