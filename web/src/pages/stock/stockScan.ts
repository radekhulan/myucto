import type { StockItemSearchResult } from '@/api/stock'

/**
 * Vstup ze čtečky (klávesnicový režim, DataWedge pošle kód a Enter). Před kód lze
 * ručně napsat násobek: `5*8590000000048` = pět kusů (nebo pět balení u EAN balení).
 */
export interface ParsedScan {
  code: string
  multiplier: number
}

const MULTIPLIER = /^(\d{1,6}(?:[.,]\d{1,3})?)\s*[*xX×]\s*(.+)$/

export function parseScanInput(raw: string): ParsedScan | null {
  const text = raw.trim()
  if (text === '') return null
  const m = MULTIPLIER.exec(text)
  if (m) {
    const multiplier = Number(m[1].replace(',', '.'))
    const code = m[2].trim()
    if (code !== '' && multiplier > 0) return { code, multiplier }
  }
  return { code: text, multiplier: 1 }
}

/** Množství v základní jednotce karty: načtený EAN balení násobí poměrem balení. */
export function scannedBaseQty(item: StockItemSearchResult, multiplier: number): number {
  const unit = item.matched_unit ? item.units?.find(u => u.unit_code === item.matched_unit) : undefined
  const factor = unit ? Number(unit.numerator) / Number(unit.denominator) : 1
  return roundQty(multiplier * (Number.isFinite(factor) && factor > 0 ? factor : 1))
}

export function roundQty(value: number): number {
  return Math.round(value * 1000) / 1000
}

/** Množství řádku jako string bez zbytečných nul (`2`, `1.5`, `0.125`). */
export function formatQty(value: number): string {
  return String(roundQty(value))
}

export interface ScanLineLike {
  stock_item_id: number | null
  qty: string
  tracking_mode: string
  purchase_invoice_item_id: number | null
}

/**
 * Kam načtená karta patří: řádek se stejnou kartou bez sledování šarží a sériových
 * čísel a bez vazby na řádek přijaté faktury dostane množství navíc (`merge`), jinak
 * se vyplní prázdný řádek (`fill`) nebo přidá nový (`append`).
 */
export function scanTarget(lines: ScanLineLike[], itemId: number, trackingMode: string): { kind: 'merge' | 'fill' | 'append'; index: number } {
  if (trackingMode === 'none') {
    const same = lines.findIndex(l => l.stock_item_id === itemId && l.tracking_mode === 'none' && l.purchase_invoice_item_id === null)
    if (same >= 0) return { kind: 'merge', index: same }
  }
  const blank = lines.findIndex(l => l.stock_item_id === null)
  if (blank >= 0) return { kind: 'fill', index: blank }
  return { kind: 'append', index: lines.length }
}

/** Krok tlačítek −/+ podle jednotky: celé jednotky, u jemnějších jednotek nejmenší krok. */
export function stepQty(current: string, delta: number): string {
  const next = roundQty(Number(current || 0) + delta)
  return formatQty(next < 0 ? 0 : next)
}

/**
 * Zvuk a vibrace po skenu. Čtečky Zebra pípnou samy při načtení, tohle oznamuje
 * výsledek v aplikaci (nalezeno / nenalezeno), aby se skladník nemusel dívat na displej.
 */
let audio: AudioContext | null = null
export function scanFeedback(ok: boolean): void {
  try {
    navigator.vibrate?.(ok ? 40 : [90, 60, 90])
  } catch { /* nepodporováno */ }
  try {
    const Ctx = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
    if (!Ctx) return
    audio ??= new Ctx()
    const osc = audio.createOscillator()
    const gain = audio.createGain()
    osc.frequency.value = ok ? 1320 : 220
    gain.gain.value = 0.08
    osc.connect(gain).connect(audio.destination)
    osc.start()
    osc.stop(audio.currentTime + (ok ? 0.07 : 0.3))
  } catch { /* bez zvuku */ }
}
