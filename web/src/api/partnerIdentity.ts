import { api } from './client'

/** Proč nejde údaje na dokladu měnit: stornováno, podané období DPH, uzavřené účetní období. */
export interface PartnerChangeBlock {
  reason: 'cancelled' | 'filed' | 'period_closed'
  /** Podané přiznání / KH, např. „KH 2026-11“ (jen u reason = filed). */
  filed: string | null
}

/**
 * Údaje partnera uložené na dokladu (snapshot) proti aktuální kartě. DIČ dokladu je to,
 * které jde do Knihy DPH a KH (VatLedgerService). Vrací ho detail dokladu
 * (`vendor_dic_check` u přijatých, `client_dic_check` u vydaných).
 */
export interface PartnerDocumentCheck {
  invoice_id: number
  source: 'purchase' | 'sale'
  partner_id: number
  partner_name: string
  document_ic: string | null
  document_dic: string | null
  card_ic: string | null
  card_dic: string | null
  /** Doklad má vlastní uložené údaje partnera (koncept vydané faktury je nemá). */
  has_snapshot: boolean
  country_iso2: string | null
  /** Problém DIČ dokladu pro KH: cizí prefix, cizí země, neplatný český tvar. */
  issue: 'foreign_prefix' | 'foreign_country' | 'invalid_format' | null
  differs_from_card: boolean
  identity_differs: boolean
  can_take_card: boolean
  blocked: PartnerChangeBlock | null
}

export type PartnerField = 'company_name' | 'first_name' | 'last_name' | 'ic' | 'dic' | 'street' | 'city' | 'zip' | 'country_iso2'

export interface PartnerCardComparison {
  fields: { field: PartnerField; document: string | null; card: string | null; differs: boolean }[]
  same: boolean
  blocked: PartnerChangeBlock | null
  blocked_message: string | null
}

export interface PartnerFromCardResult {
  changed: boolean
  message?: string
}

export type PartnerDocumentKind = 'purchase' | 'sale'

const base = (kind: PartnerDocumentKind, id: number) =>
  kind === 'purchase' ? `/purchase-invoices/${id}/vendor-from-card` : `/invoices/${id}/client-from-card`

export const partnerIdentityApi = {
  preview: (kind: PartnerDocumentKind, id: number) =>
    api.get<PartnerCardComparison>(base(kind, id)).then(r => r.data),
  apply: (kind: PartnerDocumentKind, id: number) =>
    api.post<PartnerFromCardResult>(base(kind, id), {}).then(r => r.data),
}

/** Doklad, který po změně DIČ na kartě ještě nese staré DIČ. */
export interface ClientDocumentDicRow {
  source: 'purchase' | 'sale'
  invoice_id: number
  doc_number: string
  tax_date: string | null
  status: string
  document_dic: string | null
  /** `filed:<podání>` nebo `period_closed`; null = doklad jde aktualizovat. */
  blocked_reason: string | null
}

export interface ClientDocumentDicPreview {
  old_dic: string
  new_dic: string | null
  documents: ClientDocumentDicRow[]
  updatable: number
}

export const clientDocumentDicApi = {
  preview: (clientId: number, oldDic: string) =>
    api.get<ClientDocumentDicPreview>(`/clients/${clientId}/document-dic`, { params: { old_dic: oldDic } }).then(r => r.data),
  apply: (clientId: number, oldDic: string, ids?: { purchase: number[]; sale: number[] }) =>
    api.post<{ updated: number; skipped: number }>(`/clients/${clientId}/document-dic`, { old_dic: oldDic, ...(ids ? { ids } : {}) }).then(r => r.data),
}
