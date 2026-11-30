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
  location_id?: number | null
  location_to_id?: number | null
}

/** Lokace načtená čtečkou: platí pro další skeny, dokud ji skladník nezmění. */
export interface ScanLocations {
  from: number | null
  to: number | null
}

/**
 * Kam načtená karta patří: řádek se stejnou kartou a lokacemi bez vazby na řádek
 * přijaté faktury dostane množství navíc (`merge`), jinak se vyplní prázdný řádek
 * (`fill`) nebo přidá nový (`append`). Karta se šaržemi nebo sériovými čísly se
 * slučuje jen při `mergeTracked` (načtené sériové číslo nebo šarže jde do přiřazení
 * řádku), samotný kód takové karty založí vždy nový řádek.
 */
export function scanTarget(
  lines: ScanLineLike[], itemId: number, trackingMode: string,
  locations: ScanLocations = { from: null, to: null }, mergeTracked = false,
): { kind: 'merge' | 'fill' | 'append'; index: number } {
  if (trackingMode === 'none' || mergeTracked) {
    const same = lines.findIndex(l => l.stock_item_id === itemId && l.tracking_mode === trackingMode && l.purchase_invoice_item_id === null
      && (trackingMode !== 'none' || ((l.location_id ?? null) === locations.from && (l.location_to_id ?? null) === locations.to)))
    if (same >= 0) return { kind: 'merge', index: same }
  }
  const blank = lines.findIndex(l => l.stock_item_id === null)
  if (blank >= 0) return { kind: 'fill', index: blank }
  return { kind: 'append', index: lines.length }
}

export interface ScanLocationLike {
  id: number
  warehouse_id: number
  code: string
  is_active: boolean
}

/**
 * Načtený kód lokace (štítek regálu) ve skladu dokladu. Kód lokace se porovnává
 * bez ohledu na velikost písmen; neaktivní lokace se nenačte.
 */
export function matchLocation<T extends ScanLocationLike>(locations: T[], code: string, warehouseIds: Array<number | null>): T | null {
  const wanted = code.trim().toLocaleLowerCase('cs')
  if (wanted === '') return null
  return locations.find(l => l.is_active && warehouseIds.includes(l.warehouse_id) && l.code.trim().toLocaleLowerCase('cs') === wanted) ?? null
}

export interface ScanAllocationLike {
  quantity: string | number
  serial_number?: string | null
  lot_code?: string | null
  expires_on?: string | null
  location_id?: number | null
  location_to_id?: number | null
}

/**
 * Sériové číslo nebo šarže načtená do řádku. Sériové číslo = 1 kus a na dokladu jen
 * jednou (`duplicate`); stejná šarže na stejné lokaci množství sčítá. Vrací nové
 * množství řádku = součet přiřazení.
 */
export function addTrackingScan(
  allocations: ScanAllocationLike[],
  scan: { tracking_type: 'serial' | 'lot'; serial_number: string | null; lot_code: string | null; expires_on: string | null },
  qty: number,
  locations: ScanLocations,
): { result: 'added' | 'merged' | 'duplicate'; total: string } {
  const total = () => formatQty(allocations.reduce((sum, a) => sum + Number(a.quantity || 0), 0))
  if (scan.tracking_type === 'serial') {
    const serial = (scan.serial_number ?? '').trim()
    if (allocations.some(a => (a.serial_number ?? '').trim().toLowerCase() === serial.toLowerCase())) {
      return { result: 'duplicate', total: total() }
    }
    allocations.push({ quantity: '1', serial_number: serial, lot_code: null, expires_on: null, location_id: locations.from, location_to_id: locations.to })
    return { result: 'added', total: total() }
  }
  const lot = (scan.lot_code ?? '').trim()
  const same = allocations.find(a => (a.lot_code ?? '').trim().toLowerCase() === lot.toLowerCase()
    && (a.location_id ?? null) === locations.from && (a.location_to_id ?? null) === locations.to)
  if (same) {
    same.quantity = formatQty(Number(same.quantity || 0) + qty)
    return { result: 'merged', total: total() }
  }
  // Řádek načtený kódem karty bez šarže: první šarže převezme jeho dosavadní množství.
  const unassigned = allocations.find(a => !(a.lot_code ?? '').trim())
  if (unassigned) {
    unassigned.lot_code = lot
    unassigned.expires_on ??= scan.expires_on
    return { result: 'added', total: total() }
  }
  allocations.push({ quantity: formatQty(qty), serial_number: null, lot_code: lot, expires_on: scan.expires_on, location_id: locations.from, location_to_id: locations.to })
  return { result: 'added', total: total() }
}

/**
 * Řádek příjmu z objednávky. Množství řádku objednávky je v základní jednotce karty
 * (příjemka ho přebírá beze změny jako množství skladového dokladu), takže sken
 * přičítá `scannedBaseQty` a balení se přepočte na základní jednotku.
 */
export interface ReceiptScanLine {
  stock_item_id: number | null
  /** Přijímá se nyní. */
  quantity: string
  /** Zbývá přijmout podle objednávky. */
  remaining: string
}

export type ReceiptLineStatus = 'missing' | 'complete' | 'over'

const QTY_EPSILON = 0.0005

export function receiptLineStatus(line: ReceiptScanLine): ReceiptLineStatus {
  const qty = Number(line.quantity || 0)
  const remaining = Number(line.remaining || 0)
  if (qty > remaining + QTY_EPSILON) return 'over'
  if (qty >= remaining - QTY_EPSILON) return 'complete'
  return 'missing'
}

/**
 * Řádek objednávky pro načtenou kartu: první řádek s kartou, který ještě není plně
 * přijatý; jsou-li všechny plné, první řádek s kartou (přebytek ohlásí stav řádku).
 * Karta mimo objednávku vrací -1.
 */
export function receiptScanTarget(lines: ReceiptScanLine[], itemId: number): number {
  const open = lines.findIndex(l => l.stock_item_id === itemId && receiptLineStatus(l) === 'missing')
  if (open >= 0) return open
  return lines.findIndex(l => l.stock_item_id === itemId)
}

/** Karty z výsledku skenu, které v objednávce jsou (kód může patřit i kartám mimo ni). */
export function receiptScanCandidates<T extends { id: number }>(lines: ReceiptScanLine[], items: T[]): T[] {
  const ids = new Set(lines.map(l => l.stock_item_id))
  return items.filter(i => ids.has(i.id))
}

export interface CountLineLike {
  stock_item_id: number
  counted_qty: string | null
}

/**
 * Řádek inventury pro načtenou kartu: `found` = jediný řádek karty, `missing` = karta
 * v inventuře není, `ambiguous` = víc řádků (šarže, sériová čísla v cyklické inventuře),
 * kde kód karty nerozliší, kam počet patří.
 */
export function countScanTarget(lines: CountLineLike[], itemId: number): { kind: 'found'; index: number } | { kind: 'missing' } | { kind: 'ambiguous' } {
  let index = -1
  for (let i = 0; i < lines.length; i++) {
    if (lines[i].stock_item_id !== itemId) continue
    if (index >= 0) return { kind: 'ambiguous' }
    index = i
  }
  return index >= 0 ? { kind: 'found', index } : { kind: 'missing' }
}

/** Přičte naskenované množství k napočítanému stavu; nevyplněný počet je nula. */
export function addCountedQty(current: string | number | null | undefined, qty: number): string {
  const base = Number(current ?? 0)
  return formatQty((Number.isFinite(base) ? base : 0) + qty)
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
