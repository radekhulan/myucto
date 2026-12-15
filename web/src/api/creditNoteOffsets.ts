import { api } from './client'

/** Zápočet dobropisu proti opravované faktuře (issue #140). */
export type CreditNoteOffsetDocType = 'invoice' | 'purchase_invoice'

export interface CreditNoteOffset {
  id: number
  doc_type: CreditNoteOffsetDocType
  invoice_id: number
  credit_note_id: number
  amount: number
  offset_on: string
  invoice_number: string | null
  credit_note_number: string | null
}

/** Otevřená faktura partnera, proti které jde dobropis započíst podle dohody o zápočtu. */
export interface CreditNoteOffsetTarget {
  id: number
  number: string
  issue_date: string
  due_date: string | null
  remaining: number
  is_parent: boolean
}

export interface CreditNoteOffsetState {
  offsets: CreditNoteOffset[]
  /** Jde započíst s opravovanou fakturou k datu dobropisu. */
  can_offset: boolean
  reason: string | null
  /** Podvojné účetnictví: lze vybrat cílovou fakturu a datum dohody. */
  can_choose_target?: boolean
  targets?: CreditNoteOffsetTarget[]
  amount?: number | null
  default_offset_on?: string | null
  default_target_id?: number | null
}

export interface CreditNoteOffsetApplyBody {
  target_invoice_id?: number | null
  offset_on?: string | null
}

function base(docType: CreditNoteOffsetDocType, id: number): string {
  return docType === 'invoice'
    ? `/invoices/${id}/credit-note-offset`
    : `/purchase-invoices/${id}/credit-note-offset`
}

export const creditNoteOffsetsApi = {
  get: (docType: CreditNoteOffsetDocType, id: number) =>
    api.get<CreditNoteOffsetState>(base(docType, id)).then(r => r.data),
  apply: (docType: CreditNoteOffsetDocType, id: number, body?: CreditNoteOffsetApplyBody) =>
    api.post<CreditNoteOffsetState>(base(docType, id), body ?? {}).then(r => r.data),
  revert: (docType: CreditNoteOffsetDocType, id: number) =>
    api.delete<CreditNoteOffsetState>(base(docType, id)).then(r => r.data),
}
