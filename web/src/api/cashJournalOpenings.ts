import { api } from './client'
import { downloadApiFile } from '@/utils/downloadFile'

interface Account {
  account_key: string
  instrument: 'bank' | 'cash'
  label: string
  currency: string
}

export interface OpeningAccount extends Account {
  previous_czk: number
  statement_amount: number | null
  statement_date: string | null
}

export interface OpeningEntry extends Account {
  id: number
  effective_on: string
  amount: number
  amount_czk: number
  note: string
  active: boolean
  cancelled: boolean
  created_at: string
  created_by: number | null
  proof_name: string | null
}

export interface OpeningReport {
  effective_on: string
  revision: number
  locked: boolean
  lock_reason?: string | null
  accounts: OpeningAccount[]
  history: OpeningEntry[]
  prior_closing: { cash: number; bank: number } | null
}

export interface ImportedOpening {
  account_key: string
  amount: string
  amount_czk: string | null
}

export type OpeningChange = { account_key: string } & (
  { cancel: true } | { amount: string; amount_czk: string; note: string; remove_proof?: boolean; proof?: File }
)

const url = '/tax-evidence/cash-journal/openings'
const multipart = { headers: { 'Content-Type': 'multipart/form-data' } }

export const cashJournalOpeningsApi = {
  async get(effective_on: string) {
    return (await api.get<OpeningReport>(url, { params: { effective_on } })).data
  },
  async preview(effectiveOn: string, file: File) {
    const data = new FormData()
    data.set('effective_on', effectiveOn)
    data.set('file', file)
    return (await api.post<{ rows: ImportedOpening[] }>(url + '/import', data, multipart)).data.rows
  },
  async save(report: OpeningReport, changes: OpeningChange[]) {
    const data = new FormData()
    data.set('effective_on', report.effective_on)
    data.set('revision', String(report.revision))
    data.set('proof_count', String(changes.filter(change => 'proof' in change && change.proof).length))
    data.set('rows', JSON.stringify(changes.map((change, index) => {
      if ('cancel' in change) return change
      const { proof, ...fields } = change
      if (proof) data.set('proof_' + index, proof)
      return fields
    })))
    return (await api.post<{ saved: number }>(url, data, multipart)).data
  },
  proof(entry: OpeningEntry) {
    return downloadApiFile(url + '/' + entry.id + '/proof', entry.proof_name ?? 'proof')
  },
}
