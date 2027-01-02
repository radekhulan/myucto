import { api } from './client'
import { options } from './nonprofitTaxJ6'
import type { PeriodFundingEntries } from './nonprofitTaxPeriodFunding'

/** Ponechat částku konceptu, nebo použít čerpání z Grantů. */
export type TakeoverChoice = 'keep' | 'use'
export interface TakeoverReason {
  reason: string; code?: string | null; cents?: number; free_cents?: number; line_id?: number; correction_line_id?: number; pools?: string[]; incomes?: string[]; costs?: string[]
}
export interface TakeoverLink {
  /** `line:<výnos>|line:<náklad>` */
  key: string
  /** `gone` = vazba konceptu, kterou čerpání už nezná. */
  state: 'new' | 'same' | 'lower' | 'higher' | 'gone'
  choice: TakeoverChoice | null
  /** Částka nákladu v Grantech před rozdělením; null = vazba v čerpání není. */
  claimed_cents: number | null
  cents: number; draft_cents: number | null
  /** Částka po zápisu, 0 = vazba se odebere. */
  final_cents: number
  /** Co k uznatelné části doplní účetní; null = nic. */
  deductible: { decided: boolean; min_cents: number | null; max_cents: number | null } | null
}
export interface TakeoverSource {
  id: number; title: string; contract_ref: string | null; state: 'ready' | 'blocked'
  received_cents: number; eligible_cents: number | null; cents: number
  /** Čerpání zdroje v konceptu po převzetí podle voleb a výnos, který z něj zbude. Platí, až jsou všechny částky rozhodnuté. */
  final_cents: number; unused_cents: number
  blocks: TakeoverReason[]; notices: { code: string; cents: number }[]; skipped: (TakeoverReason & { key: string })[]
  /** Rozdělení uznatelné dotace na náklady mění základ daně. */
  affects_base: boolean
  /** Řádky oprav bez vazby na původní doklad, zda jdou do společného fondu a zda některý zůstane mimo fondy. */
  unlinked: number[]; joined: boolean; unpooled: boolean
  /** Dobropisy bez vazby k nehrazené části akce, které v konceptu nejsou ve fondu. */
  outside: number[]
  links: TakeoverLink[]
}
export interface TakeoverPlan {
  sources: TakeoverSource[]
  pools: { key: string; source_id: number; members: string[]; added: string[] }[]
  /** Záporné řádky mimo fondy, kvůli kterým J6 odmítne každé financování. */
  corrections: { count: number; rows: { source_id: string; kind: 'revenue' | 'expense'; account_code: string | null; cents: number }[] }
  entries: PeriodFundingEntries
  hash: string; revision: number
}
export interface TakeoverChoices { links: Record<string, TakeoverChoice>; sources: Record<number, TakeoverChoice>; pools: number[] }
interface TakeoverBody { revision: number; sources: number[]; choices: TakeoverChoices }

const base = (period: number, draft: number) => `/accounting/periods/${period}/nonprofit-tax/drafts/${draft}/funding-takeover`

/** Převzetí průběžného čerpání z Grantů do konceptu J6. */
export const nonprofitTaxFundingTakeoverApi = {
  plan: (supplier: number, period: number, draft: number, body: TakeoverBody) => api.post<TakeoverPlan>(`${base(period, draft)}-plan`, body, options(supplier)).then(r => r.data),
  write: (supplier: number, period: number, draft: number, body: TakeoverBody & { hash: string }) =>
    api.post<{ revision: number; written: number; removed: number; pools: number }>(base(period, draft), body, options(supplier)).then(r => r.data),
}
