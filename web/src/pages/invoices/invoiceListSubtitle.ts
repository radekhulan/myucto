/**
 * Druhý řádek ve sloupci „Klient · Zakázka" seznamu faktur (#522): popis faktury má
 * přednost před zakázkou, bez popisu zůstává zakázka jako dosud.
 */
export interface InvoiceListSubtitle {
  kind: 'description' | 'project'
  text: string
}

export function invoiceListSubtitle(inv: { invoice_description?: string | null; project_name?: string | null }): InvoiceListSubtitle | null {
  const description = inv.invoice_description?.trim()
  if (description) return { kind: 'description', text: description }
  const project = inv.project_name?.trim()
  return project ? { kind: 'project', text: project } : null
}
