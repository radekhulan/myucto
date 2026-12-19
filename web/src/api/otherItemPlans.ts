import { api } from './client'

export interface OtherItemSchedule {
  id: number
  source_item_id: number | null
  frequency: 'monthly' | 'quarterly' | 'yearly'
  anchor_on: string
  due_days: number
  ends_on: string | null
  next_index: number
  status: 'active' | 'paused'
  auto_post: boolean
  template: Record<string, unknown>
  created_at?: string
  /** Kdo rozvrh založil (null = neznámý nebo smazaný uživatel). */
  created_by_name?: string | null
  source_document_no?: string | null
  /** Datum příští položky; null u pozastaveného rozvrhu a po konci opakování. */
  next_on?: string | null
  /** Název příští položky po dosazení šablony; null spolu s next_on. */
  next_title?: string | null
  /** Rozvrh po konci opakování (i pozastavený): další položka nevznikne. */
  finished?: boolean
  /** Zdrojová položka je aktivní (koncept, potvrzená, zaúčtovaná); po stornu rozvrh další položky nevytvoří. */
  source_active?: boolean
  occurrences?: Array<{ occurrence_index: number; item_id: number; issued_on: string; status: string; document_no?: string | null }>
}

/** Šablona názvu výskytů: zástupné znaky jako u opakované faktury a volitelné srovnání M/RRRR v názvu. */
export interface OtherItemScheduleTitleSettings {
  title_template: string | null
  title_sync_period: boolean
}

export type OtherItemInstallmentStatus = 'unpaid' | 'partial' | 'paid' | 'overdue'

export interface OtherItemInstallment {
  id?: number
  position?: number
  due_on: string
  amount: number
  /** Rozdělená splátka úvěru: jistina, úrok a poplatek (součet = amount); null = nerozdělená. */
  principal_amount?: number | null
  interest_amount?: number | null
  fee_amount?: number | null
  /** Daňově uznatelná část úroku v Kč (daňová evidence); null = nevyplněno, 0 = celý úrok nedaňový. */
  deductible_interest_amount?: number | null
  /** Jen uložené splátky: uhrazeno, zbývá a stav podle přiřazených úhrad. */
  paid_amount?: number
  remaining_amount?: number
  remaining_principal?: number
  status?: OtherItemInstallmentStatus
}

export interface OtherItemLoanPlanInput {
  principal?: number
  annual_rate: number
  count: number
  first_due_on: string
  frequency: 'monthly' | 'quarterly'
  method: 'annuity' | 'linear'
  fee?: number
}

export const otherItemPlansApi = {
  schedules: (sourceItemId?: number) => api.get<{ items: OtherItemSchedule[] }>('/accounting/other-items/schedules',
    sourceItemId ? { params: { source_item_id: sourceItemId } } : undefined).then(r => r.data.items),
  schedule: (id: number) => api.get<OtherItemSchedule>(`/accounting/other-items/schedules/${id}`).then(r => r.data),
  createSchedule: (itemId: number, payload: { frequency: OtherItemSchedule['frequency']; ends_on: string | null; auto_post?: boolean }
    & Partial<OtherItemScheduleTitleSettings>) =>
    api.post<OtherItemSchedule>(`/accounting/other-items/${itemId}/schedule`, payload).then(r => r.data),
  setTitle: (id: number, payload: OtherItemScheduleTitleSettings) =>
    api.put<OtherItemSchedule>(`/accounting/other-items/schedules/${id}/title`, payload).then(r => r.data),
  /** Náhled názvu nejbližší položky; má-li položka rozvrh, bere jeho příští termín a frequency/ends_on ignoruje. */
  titlePreview: (itemId: number, params: OtherItemScheduleTitleSettings
    & { frequency?: OtherItemSchedule['frequency']; ends_on?: string | null }) =>
    api.get<{ title: string; issued_on: string }>(`/accounting/other-items/${itemId}/schedule/title-preview`, {
      params: { ...params, title_template: params.title_template ?? '', title_sync_period: params.title_sync_period ? 1 : 0,
        ends_on: params.ends_on || undefined },
    }).then(r => r.data),
  generate: (id: number, through: string) =>
    api.post<{ created_ids: number[]; posted_ids: number[]; schedule: OtherItemSchedule }>(`/accounting/other-items/schedules/${id}/generate`, { through }).then(r => r.data),
  setStatus: (id: number, status: OtherItemSchedule['status'], auto_post?: boolean) =>
    api.put<OtherItemSchedule>(`/accounting/other-items/schedules/${id}/status`, { status, ...(auto_post === undefined ? {} : { auto_post }) }).then(r => r.data),
  deleteSchedule: (id: number) => api.delete(`/accounting/other-items/schedules/${id}`).then(() => undefined),
  installments: (itemId: number) => api.get<{ items: OtherItemInstallment[] }>(`/accounting/other-items/${itemId}/installments`).then(r => r.data.items),
  setInstallments: (itemId: number, items: OtherItemInstallment[]) =>
    api.put<{ items: OtherItemInstallment[] }>(`/accounting/other-items/${itemId}/installments`, { items }).then(r => r.data.items),
  /** Mění jen daňově uznatelnou část úroku; jde i u kalendáře zamčeného úhradou. */
  setDeductibleInterest: (itemId: number, items: { id: number; deductible_interest_amount: number | null }[]) =>
    api.put<{ items: OtherItemInstallment[] }>(`/accounting/other-items/${itemId}/installments/deductible-interest`, { items }).then(r => r.data.items),
  planLoan: (itemId: number, payload: OtherItemLoanPlanInput) =>
    api.post<{ items: OtherItemInstallment[] }>(`/accounting/other-items/${itemId}/installments/plan`, payload).then(r => r.data.items),
}
