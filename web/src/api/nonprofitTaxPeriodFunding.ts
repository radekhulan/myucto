import { api } from './client'
import { options } from './nonprofitTaxJ6'
import type { PeriodRecordEntry, PeriodRecordFunding, PeriodRecordMode } from './nonprofitTaxPeriodRecords'

/** Fond financování, nebo vazba výnosu na náklad. */
export type PeriodFundingKind = 'pool' | 'link'
/** Doklady řádků podle `line:<id>`; prázdnou mapu posílá PHP jako []. */
export type PeriodFundingEntries = Record<string, PeriodRecordEntry> | []
/** Proč záznam nesedí: řádek, na kterém stojí, nebo fond pod vazbou. */
export interface PeriodFundingReason { source_id?: string; pool?: string; reason: string }
export interface PeriodFundingItem {
  record_kind: PeriodFundingKind; record_key: string; class: string
  /** Fondy, které drží některého ze členů. */
  conflicts: string[]
  /** Nejvýš 100 důvodů z `reason_count`. */
  reasons: PeriodFundingReason[]; reason_count: number
  error: { code: string; field: string | null; message: string } | null
  saved: PeriodRecordFunding | null
}
export interface PeriodFundingStep {
  counts: Record<string, number>; items: PeriodFundingItem[]; entries: PeriodFundingEntries; item_count: number
  /** Zásahy s danou volbou a odlišné ruční záznamy, které by volba nahradila. */
  changes: number; replaceable: number
  revision: number; head: number
}
export interface PeriodFundingPlan extends PeriodFundingStep { check: string }
export interface PeriodFundingWrite extends PeriodFundingStep { done: number; remaining: number }
/** Uložený záznam, který koncept nepoužívá v platné podobě. */
export interface PeriodFundingUnused {
  record_kind: PeriodFundingKind; record_key: string; reason: 'missing' | 'outdated' | 'support' | 'other_posture'
  reasons: PeriodFundingReason[]; reason_count: number; saved: PeriodRecordFunding | null
  /** Opory teď nesedí, ale použití uložených s celým konceptem záznam vyřeší. */
  settles: boolean
}
export interface PeriodFundingMissing {
  count: number
  /** Otisk seznamu, který potvrzení konceptu vrací jako výslovný souhlas. */
  hash: string | null
  rows: PeriodFundingUnused[]; entries: PeriodFundingEntries; next: number | null; head: number
}
export interface PeriodFundingCost { deductible_cents: number | null; released_cents: number }
/** Co se od uložení změnilo; částky nese i zaniklý řádek. */
export interface PeriodFundingTakePlan {
  record: PeriodRecordFunding
  changes: (PeriodFundingReason & { saved_cents: number | null; current_cents: number | null })[]
  change_count: number; entries: PeriodFundingEntries
  conflicts: string[]
  /** Převzetí nahradí odlišný ruční záznam konceptu. */
  replaces: boolean
  cost?: { saved: PeriodFundingCost; current: PeriodFundingCost }
  revision: number; head: number
}

const base = (period: number, draft: number) => `/accounting/periods/${period}/nonprofit-tax/drafts/${draft}/period-funding`

/** Fondy a vazby uložené k období; seznam, historii a zrušení mají společné s rozhodnutími. */
export const nonprofitTaxPeriodFundingApi = {
  plan: (supplier: number, period: number, draft: number, kind: PeriodFundingKind, mode: PeriodRecordMode, body: { revision: number; replace: boolean; key?: string }) =>
    api.post<PeriodFundingPlan>(`${base(period, draft)}/${kind}/${mode}-plan`, body, options(supplier)).then(r => r.data),
  /** Zapíše další dávku; volá se, dokud `remaining` není 0. */
  write: (supplier: number, period: number, draft: number, kind: PeriodFundingKind, mode: PeriodRecordMode,
    body: { revision: number; replace: boolean; expected_head: number; check: string; key?: string }) =>
    api.post<PeriodFundingWrite>(`${base(period, draft)}/${kind}/${mode}`, body, options(supplier)).then(r => r.data),
  takePlan: (supplier: number, period: number, draft: number, body: { revision: number; record_id: number }) =>
    api.post<PeriodFundingTakePlan>(`${base(period, draft)}/take-plan`, body, options(supplier)).then(r => r.data),
  take: (supplier: number, period: number, draft: number, body: { revision: number; record_id: number; replace: boolean; expected_head: number }) =>
    api.post<{ revision: number; head: number }>(`${base(period, draft)}/take`, body, options(supplier)).then(r => r.data),
  missing: (supplier: number, period: number, draft: number, offset = 0) =>
    api.get<PeriodFundingMissing>(`${base(period, draft)}/missing`, { ...options(supplier), params: offset ? { offset } : {} }).then(r => r.data),
}
