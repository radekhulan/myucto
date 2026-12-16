import type { AdvanceFromPaymentRow, AdvancesFromPaymentsSummary } from '@/api/bank'

export type AdvanceRowState = 'ready' | 'created' | 'skipped'
export type AdvanceTab = AdvanceRowState | 'all'

/** Výchozí dávka jednoho požadavku na provedení (shodně s `AdvancesFromPaymentsAction::MAX_EXECUTE`). */
export const ADVANCES_EXECUTE_CHUNK = 25

export function chunkRows<T>(rows: T[], size = ADVANCES_EXECUTE_CHUNK): T[][] {
  const out: T[][] = []
  const step = Math.max(1, size)
  for (let i = 0; i < rows.length; i += step) out.push(rows.slice(i, i + step))
  return out
}

/**
 * Stav řádku pro záložky a štítek. Po dokončení zůstává „připravená" platba, kterou
 * server nezpracoval (přerušená dávka), mezi přeskočenými, ať je vidět, že nevznikla.
 */
export function rowState(row: AdvanceFromPaymentRow, finished = false): AdvanceRowState {
  if (row.created) return 'created'
  return row.ready && !finished ? 'ready' : 'skipped'
}

/** Řádky náhledu nahradí výsledky zpracovaných plateb, pořadí zůstává. */
export function mergeRows(base: AdvanceFromPaymentRow[], updates: AdvanceFromPaymentRow[]): AdvanceFromPaymentRow[] {
  const byId = new Map(updates.map(r => [r.transaction_id, r]))
  return base.map(r => byId.get(r.transaction_id) ?? r)
}

/** Souhrn přes všechny řádky (stejně jako server pro jednu dávku). */
export function summarizeRows(rows: AdvanceFromPaymentRow[], outgoing = 0): AdvancesFromPaymentsSummary {
  const ready = rows.filter(r => r.ready)
  return {
    incoming: rows.length,
    ready: ready.length,
    skipped: rows.length - ready.length,
    outgoing,
    ready_amount: Math.round(ready.reduce((sum, r) => sum + Number(r.amount), 0) * 100) / 100,
    tax_documents: ready.filter(r => r.tax_document).length,
    created: rows.filter(r => r.created).length,
  }
}

export function countByTab(rows: AdvanceFromPaymentRow[], finished: boolean): Record<AdvanceTab, number> {
  const counts: Record<AdvanceTab, number> = { ready: 0, created: 0, skipped: 0, all: rows.length }
  for (const row of rows) counts[rowState(row, finished)]++
  return counts
}

export function filterByTab(rows: AdvanceFromPaymentRow[], tab: AdvanceTab, finished: boolean): AdvanceFromPaymentRow[] {
  return tab === 'all' ? rows : rows.filter(r => rowState(r, finished) === tab)
}
