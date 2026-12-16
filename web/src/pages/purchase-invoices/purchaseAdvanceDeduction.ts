import type { PurchaseAdvanceDeduction } from '@/api/purchaseInvoices'

const round2 = (n: number): number => Math.round(n * 100) / 100

/** Zálohu odečítá konečná faktura odpočtovými řádky: má DDKP, nebo je z počátečních stavů. */
export function deductsByLines(info: PurchaseAdvanceDeduction | null | undefined): boolean {
  return !!info && (info.tax_document || info.lines.length > 0)
}

/** Ze zálohy s DDKP už nic nezbývá, celou odečítají jiné konečné faktury. */
export function deductionExhausted(info: PurchaseAdvanceDeduction | null | undefined): boolean {
  return !!info && info.tax_document && Number(info.remaining) <= 0.005
}

/**
 * Výchozí odečítaná částka zálohy s DDKP: zbytek zálohy, nejvýš částka faktury s DPH, kterou
 * ještě nekryjí jiné odpočty. Záloha z počátečních stavů se odečítá celá (navržený řádek).
 */
export function defaultDeductionAmount(info: PurchaseAdvanceDeduction | null | undefined, invoiceTotal: number): number {
  if (!info?.tax_document) return 0
  return round2(Math.max(0, Math.min(Number(info.remaining), Number(invoiceTotal) || 0)))
}

/** Zadaná částka je kladná a nejvýš zbytek zálohy (haléřová tolerance jako server). */
export function deductionAmountValid(info: PurchaseAdvanceDeduction | null | undefined, amount: number | null | undefined): boolean {
  if (!info?.tax_document) return true
  const value = Number(amount)
  return Number.isFinite(value) && value > 0 && value <= Number(info.remaining) + 0.01
}

/**
 * Část zálohy převyšuje částku faktury s DPH. Server ji odmítne, kromě odpočtu celého zbytku
 * zálohy (vyúčtování s přeplatkem).
 */
export function deductionExceedsInvoice(info: PurchaseAdvanceDeduction | null | undefined, amount: number | null | undefined, invoiceTotal: number): boolean {
  if (!info?.tax_document) return false
  const value = Number(amount)
  return value > (Number(invoiceTotal) || 0) + 0.01 && value < Number(info.remaining) - 0.01
}

/**
 * Řádky načtené bez částky (celý zbytek) stačí, když faktura bere celý zbytek: jinak je pro
 * zadanou částku spočítá server ({@link PurchaseAdvanceDeduction}).
 */
export function cachedLinesCover(info: PurchaseAdvanceDeduction, amount: number | null | undefined): boolean {
  if (!info.tax_document) return true
  return Math.abs(Number(amount) - Number(info.remaining)) < 0.005 && Math.abs(Number(info.amount) - Number(info.remaining)) < 0.005
}
