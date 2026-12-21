import { api } from './client'

export interface CutoffEvidence {
  line: { id: number; doc_number: string; sku: string; name: string; line_no: number; unit: string; quantity: string }
  evidence: Array<{
    id: number; decision_on: string; quantity: string; amount: string | null; evidence: string; removed_on: string | null
    invoice_id: number | null; invoice_number: string | null; journal_entry_id: number | null; document_no: string | null
  }>
  invoice_lines: Array<{ id: number; invoice_number: string; order_index: number; description: string; quantity: string | null; unit: string }>
}

export const stockCutoffEvidenceApi = {
  list: (date: string, line_id: number, invoice_id?: number) =>
    api.get<CutoffEvidence>('/stock/reports/cutoff/evidence', { params: { date, line_id, invoice_id } }).then(r => r.data),
  record: (input: {
    date: string; line_id: number; quantity: string; evidence: string
    invoice_item_id?: number; journal_entry_id?: number; amount?: string
  }) => api.post<{ id: number }>('/stock/reports/cutoff/evidence', input).then(r => r.data),
  remove: (id: number, date: string) => api.post('/stock/reports/cutoff/evidence/' + id + '/remove', { date }),
}
