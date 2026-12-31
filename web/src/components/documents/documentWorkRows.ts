import type { RouteLocationRaw } from 'vue-router'

export interface DocumentWorkRow {
  id: number
  /** Text sloupce hlavní tabulky; prázdnou hodnotu doplní seznam. */
  cell: (key: string) => string | null | undefined
  to?: RouteLocationRaw
}

const NUMERIC_COLUMNS = new Set([
  'amount', 'amount_czk', 'base', 'vat', 'total', 'balance', 'paid_total', 'paid_amount', 'remaining_amount', 'exchange_rate', 'entry_id',
])

export function isNumericWorkColumn(key: string): boolean {
  return NUMERIC_COLUMNS.has(key)
}
