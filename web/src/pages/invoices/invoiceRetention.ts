import type { Invoice, InvoicePayload, InvoiceType, RetentionMode } from '@/api/invoices'

/**
 * Pozastávka (zádržné) v editoru vystavené faktury. Výpočet zrcadlí server:
 * procento se bere z „Celkem" (total_with_vat), výsledná částka na 2 desetinná místa,
 * „K úhradě nyní" = k úhradě − pozastávka. Server hodnoty přepočítá a ověří znovu.
 */
export interface RetentionDraft {
  /** Sekce je v editoru zapnutá (uživatel ji zvolil nebo ji doklad už má). */
  enabled: boolean
  /** Doklad měl pozastávku při načtení: vypnutí ji musí na serveru zrušit. */
  stored: boolean
  mode: RetentionMode
  percent: number | null
  amount: number | null
  due_date: string
  note: string
}

export type RetentionField = 'retention_amount' | 'retention_percent' | 'retention_due_date' | 'retention_note'

export const RETENTION_NOTE_MAX = 255

export function emptyRetention(): RetentionDraft {
  return { enabled: false, stored: false, mode: 'percent', percent: null, amount: null, due_date: '', note: '' }
}

/** Pozastávka jde jen na běžnou fakturu, ne na proformu, dobropis ani kalendář. */
export function retentionAllowed(type: InvoiceType | string): boolean {
  return type === 'invoice'
}

export function retentionFromInvoice(inv: Pick<Invoice, 'retention_mode' | 'retention_percent' | 'retention_amount' | 'retention_due_date' | 'retention_note'>): RetentionDraft {
  if (!inv.retention_mode || !(Number(inv.retention_amount) > 0)) return emptyRetention()
  return {
    enabled: true,
    stored: true,
    mode: inv.retention_mode,
    percent: inv.retention_percent ?? null,
    amount: inv.retention_amount ?? null,
    due_date: (inv.retention_due_date ?? '').slice(0, 10),
    note: inv.retention_note ?? '',
  }
}

const round2 = (n: number) => Math.round(n * 100) / 100

/** Částka pozastávky z aktuálního Celkem editoru (u % dopočet, u částky vstup). */
export function retentionAmount(r: RetentionDraft, totalWithVat: number): number {
  if (r.mode === 'percent') {
    const p = Number(r.percent)
    if (!Number.isFinite(p) || p <= 0) return 0
    return round2(totalWithVat * p / 100)
  }
  const a = Number(r.amount)
  return Number.isFinite(a) ? round2(a) : 0
}

/** Klientská validace. Vrací chybový klíč i18n podle pole, prázdný objekt = v pořádku. */
export function retentionErrors(
  r: RetentionDraft,
  totals: { with_vat: number; amount_to_pay: number },
  dueDate: string,
): Partial<Record<RetentionField, string>> {
  const errors: Partial<Record<RetentionField, string>> = {}
  if (!r.enabled) return errors
  if (r.mode === 'percent') {
    const p = Number(r.percent)
    if (r.percent === null || !Number.isFinite(p) || p <= 0 || p >= 100) {
      errors.retention_percent = 'invoice.retention.error_percent'
    }
  }
  const amount = retentionAmount(r, totals.with_vat)
  if (!errors.retention_percent && (amount <= 0 || amount >= totals.amount_to_pay)) {
    errors[r.mode === 'percent' ? 'retention_percent' : 'retention_amount'] = 'invoice.retention.error_amount'
  }
  if (r.due_date && dueDate && r.due_date < dueDate) {
    errors.retention_due_date = 'invoice.retention.error_due_date'
  }
  if (r.note.length > RETENTION_NOTE_MAX) {
    errors.retention_note = 'invoice.retention.error_note'
  }
  return errors
}

/**
 * Klíče pozastávky do payloadu create/update. Bez pozastávky (a bez uložené) se
 * neposílá nic, editor se tak chová přesně jako dřív. Vypnutí nebo změna typu
 * u dokladu s uloženou pozastávkou pošle `retention_mode: null`.
 */
export function retentionPayload(
  r: RetentionDraft,
  type: InvoiceType | string,
  totalWithVat: number,
): Pick<InvoicePayload, 'retention_mode' | 'retention_percent' | 'retention_amount' | 'retention_due_date' | 'retention_note'> {
  if (!r.enabled || !retentionAllowed(type)) {
    return r.stored ? { retention_mode: null } : {}
  }
  return {
    retention_mode: r.mode,
    retention_percent: r.mode === 'percent' ? Number(r.percent) : null,
    retention_amount: retentionAmount(r, totalWithVat),
    retention_due_date: r.due_date || null,
    retention_note: r.note.trim() || null,
  }
}

/** Validační chyby serveru (`fields.retention_*`) k zobrazení u polí sekce. */
export function retentionServerErrors(e: unknown): Partial<Record<RetentionField, string>> {
  const fields = (e as { response?: { data?: { error?: { fields?: Record<string, unknown> } } } })
    ?.response?.data?.error?.fields
  const out: Partial<Record<RetentionField, string>> = {}
  if (!fields || typeof fields !== 'object') return out
  for (const key of ['retention_amount', 'retention_percent', 'retention_due_date', 'retention_note'] as RetentionField[]) {
    const v = fields[key]
    const msg = Array.isArray(v) ? v.find(m => typeof m === 'string' && m) : v
    if (typeof msg === 'string' && msg) out[key] = msg
  }
  return out
}
