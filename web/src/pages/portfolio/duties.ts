import type { AgendaPeriod, ObligationSummary, SetupIssue } from '@/api/portfolioAgendas'
import type { AgendaTone } from './agendaState'

/** Filtr dlaždic nad přehledem: agenda s nedořešeným podáním, nezaplacená daň, blízký termín. */
export const DUTY_FILTERS = ['vat', 'control_report', 'summary_report', 'oss', 'jmhz', 'income_tax', 'unpaid', 'soon', 'setup'] as const
export type DutyFilter = typeof DUTY_FILTERS[number]
export type Duties = Record<string, ObligationSummary>

/** Firma má nastavení neúplné: podání by EPO odmítlo, nebo se mzdy vedou mimo MyÚčto. */
export type Setup = SetupIssue[] | undefined

export function countSetup(all: Setup[], payroll: boolean): number {
  return all.filter(issues => issues?.some(issue => (issue.code === 'payroll_missing') === payroll)).length
}

/** Kolik údajů firmě chybí k podání (mzdy vedené jinde podání nebrání). */
export function filingBlockers(issues: Setup): number {
  return (issues ?? []).filter(issue => issue.code !== 'payroll_missing').length
}

const INCOME_TAX = ['corporate_tax', 'personal_tax']

export const DUTY_TONE: Record<ObligationSummary['state'], AgendaTone> = {
  missing: 'danger', unconfirmed: 'warning', soon: 'warning', planned: 'neutral', done: 'success', untracked: 'neutral',
}

export function dutyCodes(filter: DutyFilter): string[] {
  return filter === 'income_tax' ? INCOME_TAX : [filter]
}

/** Podání po termínu: nepodané, nebo připravené a nikým nepotvrzené. Zálohy na daň se nepodávají. */
function late(duties: Duties | undefined, filter: DutyFilter, state: 'missing' | 'unconfirmed'): boolean {
  return dutyCodes(filter).some(code => duties?.[code]?.state === state)
}

export function countLate(all: (Duties | undefined)[], filter: DutyFilter, state: 'missing' | 'unconfirmed'): number {
  return all.filter(duties => late(duties, filter, state)).length
}

export function unpaidOf(duties: Duties | undefined): { amount: number; count: number } {
  const unpaid = Object.values(duties ?? {}).filter(duty => duty.unpaid?.status === 'unpaid')
  return { amount: unpaid.reduce((sum, duty) => sum + duty.unpaid!.amount, 0), count: unpaid.length }
}

export function matchesDuty(duties: Duties | undefined, filter: DutyFilter, setup?: Setup): boolean {
  if (filter === 'setup') return !!setup?.length
  if (filter === 'unpaid') return unpaidOf(duties).count > 0
  if (filter === 'soon') return Object.values(duties ?? {}).some(duty => duty.state === 'soon')
  return late(duties, filter, 'missing') || late(duties, filter, 'unconfirmed')
}

/** Pořadí firem: nepodané, nezaplacené, nepotvrzené, blízký termín. */
export function dutyScore(duties: Duties | undefined): number {
  return Object.values(duties ?? {}).reduce((score, duty) => score
    + (duty.state === 'missing' ? 1000 : duty.state === 'unconfirmed' ? 60 : duty.state === 'soon' ? 10 : 0)
    + (duty.unpaid?.status === 'unpaid' ? 500 : 0), 0)
}

/** Krátké označení období: 11/26, Q4/26, 2026. */
export function periodShort({ start, cadence }: Pick<AgendaPeriod, 'start' | 'cadence'>): string {
  const month = Number(start.slice(5, 7))
  if (cadence === 'yearly') return start.slice(0, 4)
  return `${cadence === 'quarterly' ? `Q${Math.ceil(month / 3)}` : month}/${start.slice(2, 4)}`
}

/** 25. 1. */
export function dayShort(date: string | null): string {
  return date ? `${Number(date.slice(8, 10))}. ${Number(date.slice(5, 7))}.` : ''
}
