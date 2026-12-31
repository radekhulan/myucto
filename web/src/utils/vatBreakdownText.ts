import { formatMoney, formatNumber } from '@/composables/useFormat'

export function vatBreakdownText(rows: Array<{ rate: number; base: number; vat: number }> | undefined, currency: string): string {
  return (rows ?? [])
    .map(row => `${row.rate} %: ${formatNumber(row.base, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} + ${formatMoney(row.vat, currency)}`)
    .join(' · ')
}
