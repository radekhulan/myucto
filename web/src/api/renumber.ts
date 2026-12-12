import { api } from './client'

/**
 * Přečíslování dokladů měsíce v agendách s ročními řadami (pokladna, ostatní
 * pohledávky a závazky, interní doklady). Přijaté doklady mají vlastní endpoint
 * v `purchaseInvoicesApi` (renumberPreview / renumber).
 */
export type RenumberAgenda = 'cash' | 'other_receivable' | 'other_payable' | 'internal'

export type RenumberReason =
  | 'year_closed' | 'period_closed' | 'period_closing' | 'date_locked'
  | 'manual_number' | 'cash_in' | 'eet' | 'vat_document' | 'linked_invoice'

export interface AgendaRenumberRow {
  id: number
  number: string
  date: string
  partner: string
  description: string
  amount: number
  currency: string
  status: string
  doc_type?: 'in' | 'out'
  kind?: string
  new_number?: string
  series?: string
  changed?: boolean
  reason?: RenumberReason
}

export interface AgendaRenumberPlan {
  period: string
  period_to?: string
  plan_hash?: string
  changes: AgendaRenumberRow[]
  kept: AgendaRenumberRow[]
  blocked: AgendaRenumberRow[]
}

export interface RenumberSelection {
  period_to?: string
  number_series_id?: number
  plan_hash?: string
}

export interface AgendaRenumberScope extends RenumberSelection {
  register_id?: number
  internal_receipts?: 1
}

function target(agenda: RenumberAgenda, scope: AgendaRenumberScope): { url: string, params: Record<string, string | number> } {
  switch (agenda) {
    case 'cash':
      return { url: '/accounting/cash-documents/renumber', params: { register_id: scope.register_id ?? 0 } }
    case 'other_receivable':
      return { url: '/accounting/other-items/renumber', params: { side: 'receivable' } }
    case 'other_payable':
      return { url: '/accounting/other-items/renumber', params: { side: 'payable' } }
    case 'internal':
      return { url: '/accounting/internal-documents/renumber', params: {} }
  }
}

export const renumberApi = {
  preview: (agenda: RenumberAgenda, period: string, scope: AgendaRenumberScope = {}) => {
    const { url, params } = target(agenda, scope)
    return api.get<AgendaRenumberPlan>(url, { params: { ...scope, ...params, period } }).then(r => r.data)
  },

  renumber: (agenda: RenumberAgenda, period: string, scope: AgendaRenumberScope = {}) => {
    const { url, params } = target(agenda, scope)
    return api.post<AgendaRenumberPlan & { renumbered: number }>(url, { ...scope, ...params, period }).then(r => r.data)
  },
}
