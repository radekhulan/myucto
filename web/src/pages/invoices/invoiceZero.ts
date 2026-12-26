import type { Invoice, InvoiceItem } from '@/api/invoices'
import { amountItems } from '@/utils/invoiceTextRow'

type InvoiceAmounts = Pick<Invoice, 'invoice_type' | 'parent_invoice_id' | 'advance_paid_amount' | 'is_zero_invoice'>
  & { items: InvoiceItem[] }

export function hasAdvanceLink(invoice: InvoiceAmounts): boolean {
  return !!invoice.parent_invoice_id || invoice.items?.some(item => Number(item.advance_invoice_id) > 0)
}

export function zeroInvoice(invoice: InvoiceAmounts, amount: number): boolean {
  if (invoice.is_zero_invoice != null) return invoice.is_zero_invoice
  if (invoice.invoice_type !== 'invoice' || Number(amount) !== 0
    || hasAdvanceLink(invoice) || Number(invoice.advance_paid_amount ?? 0) !== 0) return false
  const lines = amountItems(invoice.items ?? [])
  if (lines.some(item => item.manual_price && !Number(item.unit_price_without_vat))) return false
  return lines.some(item => item.item_kind !== 'discount' && item.description?.trim()
    && Number(item.quantity) > 0 && item.unit_price_without_vat != null
    && String(item.unit_price_without_vat).trim() !== '' && Number(item.unit_price_without_vat) >= 0)
}
