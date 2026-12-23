import type {
  ProcurementContractType, ProcurementKind, ProcurementLineInput, ProcurementLookups, ProcurementStatus,
} from '@/api/procurement'
import { isCalendarIsoDate } from '@/utils/date'

export const procurementStatuses: ProcurementStatus[] = ['draft', 'pending', 'approved', 'rejected', 'closed', 'cancelled']
export const contractTypes: ProcurementContractType[] = ['fixed', 'recurring', 'milestone', 'framework']

export const fieldClass = 'w-full min-w-0 rounded-md border border-neutral-300 bg-surface px-2.5 py-2 text-sm disabled:bg-neutral-50 disabled:text-neutral-600'
export const labelClass = 'grid min-w-0 content-start gap-1 text-sm font-medium text-neutral-700'

export function procurementBack(kind: ProcurementKind | undefined = 'order') {
  return { name: 'procurement', query: kind === 'contract' ? { tab: 'contracts' } : {} }
}

export function procurementDetail(id: number, lineId?: number) {
  return { name: 'procurement-detail', params: { id }, hash: lineId ? `#line-${lineId}` : undefined }
}

export function dimensionLabel(dimensions: ProcurementLookups['dimensions'], id: number): string {
  const dimension = dimensions.find(item => item.id === id)
  return dimension ? `${dimension.type_name} · ${dimension.code} ${dimension.name}` : `#${id}`
}

export function emptyLine(requester: number | null, dimensions: number[]): ProcurementLineInput {
  return {
    description: '', unit: '', mode: 'quantity', quantity: 1, unit_price: '', vat_rate: 0,
    requester_id: requester, dimension_ids: [...dimensions], due_date: null, delivery_date: null,
  }
}

export function paymentDates(first: string, count: number, monthStep: number): string[] {
  if (!isCalendarIsoDate(first) || !Number.isInteger(count) || count < 1 || count > 60 || !Number.isInteger(monthStep) || monthStep < 1) return []
  const [year = 0, month = 1, day = 1] = first.split('-').map(Number)
  return Array.from({ length: count }, (_, index) => {
    const next = new Date(Date.UTC(year, month - 1 + index * monthStep, 1))
    const lastDay = new Date(Date.UTC(next.getUTCFullYear(), next.getUTCMonth() + 1, 0)).getUTCDate()
    return [String(next.getUTCFullYear()).padStart(4, '0'), String(next.getUTCMonth() + 1).padStart(2, '0'), String(Math.min(day, lastDay)).padStart(2, '0')].join('-')
  })
}

export function secureAttachment(value: string | null | undefined): string | undefined {
  if (!value) return undefined
  try {
    const url = new URL(value)
    return url.protocol === 'https:' && !url.username && !url.password ? url.href : undefined
  } catch {
    return undefined
  }
}
