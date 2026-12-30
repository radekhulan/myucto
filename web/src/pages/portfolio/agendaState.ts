import type { AgendaPeriod } from '@/api/portfolioAgendas'

export type AgendaTone = 'danger' | 'warning' | 'accent' | 'primary' | 'success' | 'neutral'
export const AGENDA_FILTERS = ['all', 'attention', 'overdue', 'unpaid', 'to_pay', 'waiting', 'open', 'done'] as const
export type AgendaFilter = typeof AGENDA_FILTERS[number]

const FAILED = ['rejected', 'invalid']

/** Barva stavu agendy, bez ohledu na úhradu. */
export function statusTone(period: AgendaPeriod): AgendaTone {
  if (period.completed) return 'success'
  if (period.attention === 'overdue' || FAILED.includes(period.source_status ?? '')) return 'danger'
  if (period.attention === 'upcoming') return 'warning'
  if (period.manual_status === 'waiting') return 'accent'
  if (period.manual_status || period.source_status === 'generated' || period.source_status === 'in_progress') return 'primary'
  return 'neutral'
}

export function paymentTone(period: AgendaPeriod): AgendaTone {
  switch (period.payment?.status) {
    case 'unpaid': return 'danger'
    case 'to_pay':
    case 'unverified': return 'warning'
    case 'ordered': return 'primary'
    case 'paid':
    case 'confirmed': return 'success'
    default: return 'neutral'
  }
}

/** Barva celé buňky: rozhoduje to naléhavější ze stavu a úhrady. */
export function cellTone(period: AgendaPeriod): AgendaTone {
  const tones = [statusTone(period), paymentTone(period)]
  for (const tone of ['danger', 'warning'] as const) if (tones.includes(tone)) return tone
  return period.completed && tones[1] === 'primary' ? 'primary' : tones[0]!
}

export function awaitsPayment(period: AgendaPeriod): boolean {
  return ['to_pay', 'ordered', 'unverified'].includes(period.payment?.status ?? '')
}

export function matchesFilter(period: AgendaPeriod, filter: AgendaFilter): boolean {
  switch (filter) {
    case 'attention': return cellTone(period) === 'danger' || period.attention !== null
    case 'overdue': return period.attention === 'overdue'
    case 'unpaid': return period.payment?.status === 'unpaid'
    case 'to_pay': return awaitsPayment(period)
    case 'waiting': return !period.completed && period.manual_status === 'waiting'
    case 'open': return !period.completed
    case 'done': return period.completed
    default: return true
  }
}

export function outstanding(period: AgendaPeriod): number {
  return period.payment && (period.payment.status === 'unpaid' || awaitsPayment(period))
    ? Math.max(0, period.payment.amount - period.payment.paid_amount) : 0
}

/** Pořadí podle naléhavosti: nejdřív nezaplacené a po termínu, pak nejbližší termín. */
export function urgency(periods: AgendaPeriod[]): [number, number, number] {
  let danger = 0
  let warning = 0
  let days = Number.MAX_SAFE_INTEGER
  for (const period of periods) {
    const tone = cellTone(period)
    if (tone === 'danger') danger++
    if (tone === 'warning') warning++
    if (!period.completed && period.days_until_deadline !== null) days = Math.min(days, period.days_until_deadline)
  }
  return [-danger, -warning, days]
}

export const TONE_BADGE: Record<AgendaTone, string> = {
  danger: 'bg-danger-50 text-danger-700 ring-danger-200',
  warning: 'bg-warning-50 text-warning-800 ring-warning-200',
  accent: 'bg-accent-50 text-accent-700 ring-accent-200',
  primary: 'bg-primary-50 text-primary-700 ring-primary-200',
  success: 'bg-success-50 text-success-700 ring-success-200',
  neutral: 'bg-neutral-100 text-neutral-700 ring-neutral-200',
}

export const TONE_CELL: Record<AgendaTone, string> = {
  danger: 'border-l-danger-500 bg-danger-50/60',
  warning: 'border-l-warning-500 bg-warning-50/60',
  accent: 'border-l-accent-500 bg-accent-50/50',
  primary: 'border-l-primary-500 bg-primary-50/50',
  success: 'border-l-success-500 bg-success-50/50',
  neutral: 'border-l-neutral-300',
}

export const TONE_BAR: Record<AgendaTone, string> = {
  danger: 'bg-danger-500',
  warning: 'bg-warning-500',
  accent: 'bg-accent-500',
  primary: 'bg-primary-500',
  success: 'bg-success-500',
  neutral: 'bg-neutral-300',
}
