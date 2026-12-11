import type { AdvanceVsBulkResult, AdvanceVsPreviewRow } from '@/api/invoices'

/** Dávka jednoho požadavku hromadného odečtení záloh podle VS (shodně s `AdvanceVsDrawdown::MAX_INVOICES`). */
export const ADVANCE_VS_CHUNK = 50

export function chunkIds(ids: number[], size = ADVANCE_VS_CHUNK): number[][] {
  const out: number[][] = []
  for (let i = 0; i < ids.length; i += size) out.push(ids.slice(i, i + size))
  return out
}

/** Souhrn přes všechny dávky (stejně jako server pro jednu dávku). */
export function summarizeRows(rows: AdvanceVsPreviewRow[]): AdvanceVsBulkResult['summary'] {
  const ready = rows.filter(r => r.ready)
  return {
    invoices: rows.length,
    ready: ready.length,
    applied: rows.filter(r => r.applied).length,
    skipped: rows.length - ready.length,
    advances: ready.reduce((n, r) => n + r.advances.length, 0),
    advances_gross: Math.round(ready.reduce((s, r) => s + Number(r.advances_gross), 0) * 100) / 100,
    overpayments: ready.filter(r => Number(r.overpayment) > 0).length,
  }
}

/** Řádky náhledu nahradí výsledky zpracovaných faktur, pořadí zůstává. */
export function mergeRows(base: AdvanceVsPreviewRow[], updates: AdvanceVsPreviewRow[]): AdvanceVsPreviewRow[] {
  const byId = new Map(updates.map(r => [r.invoice_id, r]))
  return base.map(r => byId.get(r.invoice_id) ?? r)
}
