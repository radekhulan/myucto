import type { AdvanceDrawdownCandidate, InvoiceAdvanceDrawdownSummary } from '@/api/invoices'

/** Zadání čerpané částky: s DPH, bez DPH, nebo procento z plnění faktury (s DPH). */
export type AdvanceDrawdownMode = 'gross' | 'net' | 'percent'

/** Výchozí procento z plnění faktury (typická záloha). */
export const DEFAULT_DRAWDOWN_PERCENT = 30

const round2 = (n: number): number => Math.round(n * 100) / 100

/**
 * Plnění faktury, které ještě nekryjí odpočty záloh (bez zálohy `exceptProformaId`,
 * jejíž čerpání se právě upravuje), v základu režimu.
 */
export function uncoveredSupply(
  summary: InvoiceAdvanceDrawdownSummary | null | undefined,
  basis: 'gross' | 'net',
  exceptProformaId: number | null = null,
): number {
  if (!summary) return 0
  const key = basis === 'net' ? 'base' : 'gross'
  const covered = summary.drawdowns
    .filter(d => d.proforma_id !== exceptProformaId)
    .reduce((sum, d) => sum + Number(d[key] ?? 0), 0)
  return round2(Number(summary.supply[key] ?? 0) - covered)
}

/**
 * Výchozí částka čerpání zálohy: co z ní koncept čerpá teď, jinak zbytek zálohy, nejvýš
 * plnění faktury, které ještě nekryjí ostatní zálohy. Celý zůstatek zálohy se nenabízí,
 * když převyšuje plnění faktury.
 */
export function defaultDrawdownAmount(
  candidate: AdvanceDrawdownCandidate,
  mode: AdvanceDrawdownMode,
  summary: InvoiceAdvanceDrawdownSummary | null | undefined,
): number {
  if (mode === 'percent') return DEFAULT_DRAWDOWN_PERCENT
  const drawn = Number(mode === 'net' ? (candidate.drawn_base ?? 0) : (candidate.drawn ?? 0))
  if (drawn > 0.005) return round2(drawn)
  const available = Number(mode === 'net' ? (candidate.available_base ?? candidate.available) : candidate.available)
  if (!summary) return round2(available)
  return round2(Math.max(0, Math.min(available, uncoveredSupply(summary, mode, candidate.id))))
}

/** Záložky dialogu: odečíst vybrané zálohy celé, nebo jednu zálohu zčásti. */
export type AdvanceDrawdownTab = 'whole' | 'part'
export const ADVANCE_DRAWDOWN_TABS: readonly AdvanceDrawdownTab[] = ['whole', 'part']

/** Zálohu jde odečíst celou: úhrada je zaúčtovaná, nečerpá ji saldokonto a zbývá z ní něco k čerpání. */
export function wholeDrawdownSelectable(candidate: AdvanceDrawdownCandidate): boolean {
  return candidate.receipt_posted !== false && candidate.saldo_blocked !== true && Number(candidate.available) > 0.005
}

/**
 * Výchozí výběr celých záloh: zálohy navržené podle VS, jinak ty, které faktura už čerpá.
 */
export function defaultWholeSelection(candidates: AdvanceDrawdownCandidate[]): number[] {
  const selectable = candidates.filter(wholeDrawdownSelectable)
  const suggested = selectable.filter(c => c.suggested)
  if (suggested.length > 0) return suggested.map(c => c.id)
  return selectable.filter(c => Number(c.drawn) > 0.005).map(c => c.id)
}

/** Všechny zálohy, které jde odečíst celé (tlačítko „Odečíst všechny zbývající zálohy"). */
export function allRemainingSelection(candidates: AdvanceDrawdownCandidate[]): number[] {
  return candidates.filter(wholeDrawdownSelectable).map(c => c.id)
}

export interface WholeDrawdownPreview {
  /** Plnění faktury s DPH. */
  supply: number
  /** Odpočty záloh po odečtení vybraných záloh celých (včetně zálohy v hlavičce, zůstane-li). */
  deductions: number
  /** K úhradě po odečtení; záporné = přeplatek k vrácení. */
  result: number
  overpayment: number
}

/**
 * Náhled vyúčtování po odečtení vybraných záloh celých: ostatní odpočty zůstanou, vybrané
 * zálohy se čerpají celým zbytkem a hlavičková „Zaplaceno zálohou" se odečte, pokud ji
 * odpočty nenahradí.
 */
export function wholeDrawdownPreview(
  summary: InvoiceAdvanceDrawdownSummary | null | undefined,
  candidates: AdvanceDrawdownCandidate[],
  selectedIds: number[],
  headerAdvance = 0,
): WholeDrawdownPreview {
  const selected = new Set(selectedIds)
  const supply = round2(Number(summary?.supply.gross ?? 0))
  const kept = (summary?.drawdowns ?? [])
    .filter(d => !selected.has(d.proforma_id))
    .reduce((sum, d) => sum + Number(d.gross ?? 0), 0)
  const drawn = candidates
    .filter(c => selected.has(c.id))
    .reduce((sum, c) => sum + Number(c.available ?? 0), 0)
  const deductions = round2(kept + drawn + Math.max(0, Number(headerAdvance) || 0))
  const result = round2(supply - deductions)
  return { supply, deductions, result, overpayment: result < -0.005 ? round2(-result) : 0 }
}
