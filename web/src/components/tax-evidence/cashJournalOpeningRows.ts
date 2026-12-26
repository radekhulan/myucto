import type { OpeningAccount, OpeningEntry, OpeningReport, OpeningChange } from '@/api/cashJournalOpenings'

export interface OpeningRow extends OpeningAccount {
  original?: OpeningEntry
  amount: string
  czk: string
  note: string
  proof?: File
  removeProof: boolean
  cancel: boolean
}

export function openingRows(report: OpeningReport): OpeningRow[] {
  const active = new Map(report.history
    .filter(entry => entry.effective_on === report.effective_on && entry.active && !entry.cancelled)
    .map(entry => [entry.account_key, entry]))
  return report.accounts.map(account => {
    const original = active.get(account.account_key)
    return {
      ...account, original,
      amount: original ? String(original.amount) : '',
      czk: original ? String(original.amount_czk) : '',
      note: original?.note ?? '',
      removeProof: false, cancel: false,
    }
  })
}

function decimal(text: string): string | null {
  const value = text.trim().replace(',', '.')
  if (!/^-?(?:\d{1,12}|\d{1,3}(?:[ \u00a0\u202f]\d{3}){1,3})(?:\.\d{1,2})?$/.test(value)) return null
  return Number(value.replace(/\s/g, '')).toFixed(2)
}

export function rowPreview(row: OpeningRow) {
  const amount = decimal(row.amount)
  const czk = row.currency === 'CZK' ? amount : decimal(row.czk)
  const original = row.original
  const changed = row.cancel || !!row.proof || row.removeProof || row.note.trim() !== (original?.note ?? '').trim() ||
    (original
      ? amount === null || czk === null || Number(amount) !== Number(original.amount) || Number(czk) !== Number(original.amount_czk)
      : !!row.amount.trim() || (row.currency !== 'CZK' && !!row.czk.trim()))
  const invalid = changed && !row.cancel && (amount === null || czk === null || Math.sign(Number(amount)) !== Math.sign(Number(czk)))
  const proposed = row.cancel || !changed && !original ? Number(row.previous_czk) : Number(czk)
  const was = Number(original?.amount_czk ?? row.previous_czk)
  const difference = (Math.round(proposed * 100) - Math.round(was * 100)) / 100
  const statementDiffers = !row.cancel && row.statement_amount != null && amount !== null && Number(amount) !== Number(row.statement_amount)
  let change: OpeningChange | null = null
  if (row.cancel) change = { account_key: row.account_key, cancel: true }
  else if (changed && !invalid && amount !== null && czk !== null) {
    change = { account_key: row.account_key, amount, amount_czk: czk, note: row.note.trim() }
    if (row.proof) change.proof = row.proof
    else if (row.removeProof) change.remove_proof = true
  }
  return { row, changed, invalid, was, proposed, difference, statementDiffers, change, amount }
}

export function totalsByInstrument(previews: ReturnType<typeof rowPreview>[], closing: OpeningReport['prior_closing']) {
  return (['cash', 'bank'] as const).map(instrument => {
    const relevant = previews.filter(p => p.row.instrument === instrument)
    const total = relevant.reduce((sum, p) => sum + Math.round(p.proposed * 100), 0)
    const prior = closing?.[instrument]
    const mismatch = prior != null && Math.round(prior * 100) !== total
    return { instrument, total: total / 100, prior, mismatch, invalid: relevant.some(p => p.invalid) }
  })
}
