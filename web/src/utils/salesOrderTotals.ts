import type { SalesOrder, SalesOrderLine } from '@/api/salesOrders'

export interface OrderTotals { net: number; gross: number }

/** Na haléře. Půlhaléř rozhoduje stejně jako round() v PHP, jinak by se obrazovka od PDF občas lišila o haléř. */
function round2(n: number): number {
  const abs = Math.abs(n)
  const cents = Math.floor(abs * 100)
  return Math.sign(n) * (abs >= (cents + 0.5) / 100 ? cents + 1 : cents) / 100
}

/** Částky řádku objednávky (zrcadlí SalesOrderService::lineTotals na serveru). Rozepsané číslo se počítá jako nula. */
export function orderLineTotals(quantity: string, unitPrice: string, discountPercent: string, vatRate: string | number, pricesIncludeVat: boolean): OrderTotals {
  const base = round2(Number(quantity) * Number(unitPrice) * (1 - Number(discountPercent) / 100) || 0)
  const rate = Number(vatRate) || 0
  if (pricesIncludeVat) return { net: round2(base / (1 + rate / 100)), gross: base }
  return { net: base, gross: round2(base + round2(base * rate / 100)) }
}

/** Uvolněné množství řádku. Zrušení uvolní celou rezervaci, zrušená objednávka si proto nechává původní částky. */
export function releasedQty(order: SalesOrder, line: SalesOrderLine): number {
  return order.commercial_status === 'cancelled' ? 0 : Number(line.qty_released ?? 0)
}

/** Uložený řádek bez uvolněných kusů (zrcadlí SalesOrderService::withoutReleased, ze kterého se tiskne PDF). */
export function remainingLineTotals(order: SalesOrder, line: SalesOrderLine): OrderTotals {
  const released = releasedQty(order, line)
  if (!(released > 0)) return { net: Number(line.total_without_vat), gross: Number(line.total_with_vat) }
  const remaining = Math.max(0, Number(line.quantity) - released).toFixed(3)
  return orderLineTotals(remaining, line.unit_price, line.discount_percent, line.vat_rate_snapshot, order.prices_include_vat)
}

export function sumOrderTotals(rows: OrderTotals[]): OrderTotals {
  return { net: round2(rows.reduce((sum, row) => sum + row.net, 0)), gross: round2(rows.reduce((sum, row) => sum + row.gross, 0)) }
}
