import type { PurchaseAdvanceDeduction } from '@/api/purchaseInvoices'

const round2 = (n: number): number => Math.round(n * 100) / 100

/** Zálohu odečítá konečná faktura odpočtovými řádky: má DDKP, nebo je z počátečních stavů. */
export function deductsByLines(info: PurchaseAdvanceDeduction | null | undefined): boolean {
  return !!info && (info.tax_document || info.opening_balance || info.lines.length > 0)
}

/**
 * Zálohu jde odečíst po částech (zadanou částkou): záloha s DDKP i záloha z počátečních
 * stavů, kterou můžou čerpat i jiné faktury nebo převod. Server pak vrací `total`, `drawn`
 * a `remaining`.
 */
export function partialDeduction(info: PurchaseAdvanceDeduction | null | undefined): boolean {
  return !!info && (info.tax_document || info.opening_balance) && Number(info.total) > 0
}

/** Ze zálohy už nic nezbývá, celou odečítají jiné konečné faktury (nebo převod). */
export function deductionExhausted(info: PurchaseAdvanceDeduction | null | undefined): boolean {
  return !!info && (info.tax_document || info.opening_balance) && Number(info.remaining) <= 0.005
}

/**
 * Výchozí odečítaná částka zálohy: zbytek zálohy, nejvýš částka faktury s DPH, kterou ještě
 * nekryjí jiné odpočty. U vyúčtování s přeplatkem (odpočty smí fakturu převýšit) celý zbytek.
 */
export function defaultDeductionAmount(info: PurchaseAdvanceDeduction | null | undefined, invoiceTotal: number, overpayment = false): number {
  if (!partialDeduction(info)) return 0
  const remaining = Number(info!.remaining)
  if (overpayment) return round2(Math.max(0, remaining))
  return round2(Math.max(0, Math.min(remaining, Number(invoiceTotal) || 0)))
}

/** Zadaná částka je kladná a nejvýš zbytek zálohy (haléřová tolerance jako server). */
export function deductionAmountValid(info: PurchaseAdvanceDeduction | null | undefined, amount: number | null | undefined): boolean {
  if (!partialDeduction(info)) return true
  const value = Number(amount)
  return Number.isFinite(value) && value > 0 && value <= Number(info!.remaining) + 0.01
}

/**
 * Část zálohy převyšuje částku faktury s DPH. Server ji odmítne, kromě odpočtu celého zbytku
 * zálohy a faktury označené jako vyúčtování s přeplatkem.
 */
export function deductionExceedsInvoice(
  info: PurchaseAdvanceDeduction | null | undefined,
  amount: number | null | undefined,
  invoiceTotal: number,
  overpayment = false,
): boolean {
  if (!partialDeduction(info) || overpayment) return false
  const value = Number(amount)
  return value > (Number(invoiceTotal) || 0) + 0.01 && value < Number(info!.remaining) - 0.01
}

/**
 * Řádky načtené bez částky (celý zbytek) stačí, když faktura bere celý zbytek: jinak je pro
 * zadanou částku spočítá server ({@link PurchaseAdvanceDeduction}).
 */
export function cachedLinesCover(info: PurchaseAdvanceDeduction, amount: number | null | undefined): boolean {
  if (!partialDeduction(info)) return true
  return Math.abs(Number(amount) - Number(info.remaining)) < 0.005 && Math.abs(Number(info.amount) - Number(info.remaining)) < 0.005
}
