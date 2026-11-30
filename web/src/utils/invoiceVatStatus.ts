export type InvoiceVatStatus = { is_vat_payer?: boolean; is_identified?: boolean }

export function invoiceVatStatusFromSnapshot(snapshot: string | null | undefined): InvoiceVatStatus | null {
  if (!snapshot) return null
  try {
    const data = JSON.parse(snapshot) as { is_vat_payer?: unknown; is_identified?: unknown } | null
    return {
      is_vat_payer: typeof data?.is_vat_payer === 'boolean' ? data.is_vat_payer : undefined,
      is_identified: typeof data?.is_identified === 'boolean' ? data.is_identified : undefined,
    }
  } catch {
    return null
  }
}
