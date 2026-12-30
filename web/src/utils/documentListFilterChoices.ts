import type { DocumentListAgenda } from '@/composables/useDocumentListFilters'

/**
 * Pole Pokročilých filtrů s pevným číselníkem. Server drží a porovnává kód (`paid`, `bank_transfer`),
 * uživatel vybírá a vidí název stejný jako ve sloupci seznamu.
 */
interface ChoiceList { values: readonly string[], key: (value: string) => string }

const PAYMENT_METHODS: ChoiceList = {
  values: ['bank_transfer', 'direct_debit', 'card', 'cash', 'cash_on_delivery', 'offset', 'other'], key: value => `payment_method.${value}`,
}

const CHOICES: Record<DocumentListAgenda, Record<string, ChoiceList>> = {
  issued: {
    kind: { values: ['invoice', 'proforma', 'tax_document', 'credit_note', 'cancellation', 'penalty', 'payment_calendar', 'rent_calendar', 'advance_calendar'],
      key: value => `type.${value}` },
    status: { values: ['draft', 'issued', 'sent', 'reminded', 'paid', 'cancelled'], key: value => `status.${value}` },
    payment_method: PAYMENT_METHODS,
  },
  purchase: {
    kind: { values: ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'], key: value => `purchase_invoice.document_kind.${value}` },
    status: { values: ['draft', 'received', 'booked', 'paid', 'cancelled'], key: value => `purchase_invoice.status.${value}` },
    vat_deduction: { values: ['full', 'none', 'proportional', 'reduced'], key: value => `purchase_invoice.vat_deduction.${value}` },
    payment_method: PAYMENT_METHODS,
  },
  cash: {
    kind: { values: ['in', 'out'], key: value => `cash.type.${value}` },
    status: { values: ['draft', 'posted', 'reversed'], key: value => `cash.status.${value}` },
  },
  internal: {
    kind: { values: ['other', 'offset', 'reclassification', 'write_off', 'fx_difference', 'correction', 'accrual'], key: value => `internal_documents.kind.${value}` },
    status: { values: ['draft', 'posted', 'reversed'], key: value => `internal_documents.status.${value}` },
  },
  bank: {
    direction: { values: ['in', 'out'], key: value => `document_list_filter.direction.${value}` },
    status: { values: ['unmatched', 'auto_exact', 'auto_partial', 'manual', 'ignored'], key: value => `bank.match_status.${value}` },
  },
  journal: {
    status: { values: ['draft', 'posted', 'reversed'], key: value => `accounting.journal.${value === 'reversed' ? 'reversed_badge' : value}` },
    source: {
      values: ['invoice', 'purchase_invoice', 'bank', 'cash', 'other_item', 'manual', 'settlement', 'offset', 'card_settlement', 'card_writeoff', 'gopay',
        'payroll', 'payroll_payment', 'payroll_travel', 'payroll_accident_insurance', 'asset', 'asset_disposal', 'depreciation', 'small_asset_accrual',
        'stock', 'vat_clearing', 'income_tax', 'deferred_tax', 'fx_revaluation', 'provision', 'prepaid_expense_accrual', 'deferred_revenue_accrual',
        'accrual_release', 'accrual_termination', 'profit_distribution', 'partner_share', 'opening', 'closing'],
      key: value => `accounting.journal.source.${value}`,
    },
  },
}

export function documentFilterChoices(agenda: DocumentListAgenda, field: string): readonly string[] | undefined {
  return CHOICES[agenda][field]?.values
}

export function documentFilterValueLabel(translate: (key: string) => string, agenda: DocumentListAgenda, field: string, value: string): string {
  const key = CHOICES[agenda][field]?.key(value)
  if (!key) return value
  const label = translate(key)
  return label === key ? value : label
}
