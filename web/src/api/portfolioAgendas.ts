import { api } from './client'

export type AgendaCadence = 'monthly' | 'quarterly' | 'yearly'
export type AgendaManualStatus = 'waiting' | 'in_progress' | 'ready' | 'submitted' | 'done'
export type AgendaSourceStatus = 'submitted' | 'accepted' | 'closed' | 'posted' | 'paid' | 'in_progress' | 'bookings_exist'
  | 'generated' | 'invalid' | 'rejected'
export type AgendaPaymentStatus = 'paid' | 'confirmed' | 'to_pay' | 'ordered' | 'unpaid' | 'unverified' | 'refund'
export type AgendaDefaultReason = 'saved_period' | 'filing' | 'accounting' | 'payroll' | 'jmhz' | 'tax_advances'
  | 'closing' | 'corporate_tax' | 'personal_tax' | 'double_entry' | 'oss' | 'corporate_vat' | 'vat'
  | 'employment' | 'payroll_statement' | 'withholding' | 'self_employed' | 'summary_history'
export type AgendaAutoReason = AgendaDefaultReason | 'validity_ended' | 'statement_abolished'

export interface AgendaRule {
  effective_from: string
  enabled: boolean
  cadence: AgendaCadence
  reminder_days: number
  default_deadline_days: number | null
  row_version: number
  default_reason?: AgendaDefaultReason
}

export interface AgendaPeriodUpdate {
  period_start: string
  cadence: AgendaCadence
  manual_status: AgendaManualStatus | null
  deadline_override: string | null
  deadline_reason: string | null
  note: string | null
  row_version: number
}

export interface AgendaPayment {
  status: AgendaPaymentStatus
  amount: number
  paid_amount: number
  due_on: string | null
  paid_at: string | null
  ordered_at: string | null
  link: string
}

export interface AgendaPeriod extends Omit<AgendaPeriodUpdate, 'period_start'> {
  start: string
  end: string
  source_status: AgendaSourceStatus | null
  source_at: string | null
  source_count: number | null
  source_link: string | null
  agenda_link: string | null
  payment: AgendaPayment | null
  default_reason: AgendaDefaultReason | null
  completed: boolean
  attention: 'overdue' | 'upcoming' | null
  computed_deadline: string | null
  deadline: string | null
  days_until_deadline: number | null
}

export interface CompanyAgenda {
  periods: AgendaPeriod[]
  rule: AgendaRule | null
  total: number
  completed: number
}

export interface AgendaDefinition {
  code: string
  cadences: AgendaCadence[]
}

export interface AgendaCompany {
  id: number
  name: string
  ic: string | null
  can_edit: boolean
  agendas: Record<string, CompanyAgenda>
}

export interface AgendaBoard {
  companies: AgendaCompany[]
  catalog: AgendaDefinition[]
  year: number
  month: number | null
  today: string
}

export interface AgendaAutoProposal {
  company_id: number
  company_name: string
  agenda: string
  effective_from: string
  enabled: boolean
  cadence: AgendaCadence
  reason: AgendaAutoReason
}

export interface AgendaAutoSetupResult {
  year: number
  dry_run: boolean
  proposals: AgendaAutoProposal[]
  companies: number
  rules: number
  skipped: { company_id: number; company_name: string; agenda: string; error: string }[]
}

export const portfolioAgendasApi = {
  overview: (year: number, month: number | null) =>
    api.get<AgendaBoard>('/portfolio/agendas', { params: { year, ...(month !== null ? { month } : {}) } }).then(r => r.data),
  saveRule: (companyId: number, agendaCode: string, input: AgendaRule) =>
    api.put(`/portfolio/agendas/${companyId}/${agendaCode}/rule`, input),
  savePeriod: (companyId: number, agendaCode: string, input: AgendaPeriodUpdate) =>
    api.put(`/portfolio/agendas/${companyId}/${agendaCode}/period`, input),
  autoSetup: (year: number, dryRun: boolean) =>
    api.post<AgendaAutoSetupResult>('/portfolio/agendas/auto-setup', { year, dry_run: dryRun }).then(r => r.data),
}
