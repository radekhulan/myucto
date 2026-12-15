import type { BankTransactionSortKey } from '@/api/bank'
import type { ColumnDef } from '@/composables/useTablePrefs'

export type BankTransactionColumnKey =
  | 'date' | 'amount' | 'account' | 'variable_symbol' | 'counterparty'
  | 'message' | 'invoice' | 'status' | 'counter_account'

/** Výchozí pořadí sloupců seznamu pohybů (detail výpisu i „Všechny pohyby"). */
export const BANK_TRANSACTION_COLUMN_KEYS: readonly BankTransactionColumnKey[] = [
  'date', 'amount', 'account', 'variable_symbol', 'counterparty', 'message', 'invoice', 'status', 'counter_account',
]

/** Sloupec → klíč řazení na serveru; sloupce bez klíče řadit nejde. */
export const BANK_TRANSACTION_COLUMN_SORT: Partial<Record<BankTransactionColumnKey, BankTransactionSortKey>> = {
  date: 'posted_at',
  amount: 'amount',
  account: 'account',
  variable_symbol: 'variable_symbol',
  counterparty: 'counterparty',
  invoice: 'invoice',
  status: 'status',
}

/**
 * Sdílená definice sloupců tabulky bankovních pohybů. Náš účet má jen seznam napříč
 * účty a protiúčet jen podvojné účetnictví, proto jsou podmíněné.
 */
export function bankTransactionColumns(options: { account?: () => boolean; counterAccount: () => boolean }): ColumnDef[] {
  return [
    { key: 'date', labelKey: 'bank.date', required: true },
    { key: 'amount', labelKey: 'bank.amount', required: true },
    { key: 'account', labelKey: 'bank.posting.col_account', available: options.account ?? (() => false) },
    { key: 'variable_symbol', labelKey: 'bank.vs_ks' },
    { key: 'counterparty', labelKey: 'bank.counterparty' },
    { key: 'message', labelKey: 'bank.col_message' },
    { key: 'invoice', labelKey: 'bank.invoice' },
    { key: 'status', labelKey: 'invoice.status_label' },
    { key: 'counter_account', labelKey: 'bank.counter_account', available: options.counterAccount },
  ]
}
