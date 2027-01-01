import type { BankTransaction, BankTransactionSortKey } from '@/api/bank'
import { formatDate, formatMoney } from '@/composables/useFormat'
import type { ColumnDef } from '@/composables/useTablePrefs'
import type { PermissionKey } from '@/security/permissions'
import { formatAccountNumber } from '@/utils/bankAccount'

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

/** Text sloupce v seznamu vedle formuláře; stav si každá stránka překládá sama. */
export function bankTransactionCellText(
  tx: BankTransaction & { account_number?: string; bank_code?: string | null; account_label?: string | null },
  key: string,
  currency: string,
  statusLabel: (status: string) => string,
  canRead: (permission: PermissionKey) => boolean,
): string {
  switch (key as BankTransactionColumnKey) {
    case 'date': return formatDate(tx.posted_at)
    case 'amount': return formatMoney(tx.amount, tx.currency ?? currency)
    case 'account': return tx.account_label || formatAccountNumber(tx.account_number, tx.bank_code)
    case 'variable_symbol': return [tx.variable_symbol || (tx.constant_symbol ? '–' : ''), tx.constant_symbol].filter(Boolean).join(' / ')
    case 'counterparty': return tx.counterparty_name
      || (tx.counterparty_account ? [tx.counterparty_account, tx.counterparty_bank].filter(Boolean).join('/') : '')
    case 'message': return tx.description || ''
    case 'invoice': return invoiceText(tx, canRead)
    case 'status': return statusLabel(tx.match_status)
    case 'counter_account': return tx.posting?.counter_account_codes?.join(', ') || ''
    default: return ''
  }
}

/** Číslo dokladu vidí jen ten, kdo smí číst jeho agendu, stejně jako v tabulce pohybů. */
function invoiceText(tx: BankTransaction, canRead: (permission: PermissionKey) => boolean): string {
  if (tx.matched_invoices?.length && canRead('invoices')) return tx.matched_invoices.map(i => i.varsymbol || `#${i.invoice_id}`).join(', ')
  if (tx.matched_purchase_invoices?.length && canRead('purchase_invoices')) return tx.matched_purchase_invoices.map(i => i.ref || `#${i.purchase_invoice_id}`).join(', ')
  if (tx.matched_invoice_id && canRead('invoices')) return tx.matched_varsymbol || `#${tx.matched_invoice_id}`
  if (tx.matched_purchase_invoice_id && canRead('purchase_invoices')) return tx.matched_purchase_ref || `#${tx.matched_purchase_invoice_id}`
  if (!canRead('other_items')) return ''
  return tx.matched_other_items?.map(i => i.document_no || `#${i.other_item_id}`).join(', ') ?? ''
}

/** Pole podmínkového filtru seznamu, které odpovídá sloupci. */
export const BANK_TRANSACTION_COLUMN_FILTER: Partial<Record<BankTransactionColumnKey, string>> = {
  date: 'booked', amount: 'amount', variable_symbol: 'variable_symbol', counterparty: 'partner',
  account: 'own_account', message: 'description', status: 'status',
}
