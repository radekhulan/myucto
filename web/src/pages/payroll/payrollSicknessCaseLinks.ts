import type { LocationQuery, RouteLocationRaw } from 'vue-router'
import type { AbsenceType, PayrollAbsence } from '@/api/payrollAbsences'
import type { PayrollSicknessBenefitKind } from '@/api/payrollSicknessCases'
import { isCalendarIsoDate } from '@/utils/date'
import { payrollQueryId, payrollQueryValue } from './payrollAgendaLinks'

const absenceBenefitKinds: Partial<Record<AbsenceType, PayrollSicknessBenefitKind>> = {
  dpn: 'NEM',
  quarantine: 'NEM',
  ocr: 'OSE',
  long_term_care: 'DLO',
  ppm: 'PPM',
  paternity: 'OPP',
}
const linkedBenefitKinds = new Set<string>(Object.values(absenceBenefitKinds))

export interface SicknessAbsenceContext {
  absenceId: number
  employmentId: number
  caseId: number | null
  benefitKind: string
  from: string
  to: string
}

export function sicknessCaseFromAbsence(
  absence: PayrollAbsence, caseId?: number | null,
): RouteLocationRaw | null {
  const benefit = absenceBenefitKinds[absence.absence_type]
  if (!benefit) return null
  return {
    name: 'payroll-submissions-tab',
    params: { tab: 'sickness' },
    query: {
      environment: 'production',
      period: absence.date_from.slice(0, 7),
      absence: String(absence.id),
      employment: String(absence.employment_id),
      case: caseId ? String(caseId) : undefined,
      benefit,
      from: absence.date_from,
      to: absence.date_to,
    },
  }
}

export function sicknessAbsenceContext(query: LocationQuery): SicknessAbsenceContext | null {
  const absenceId = payrollQueryId(query, 'absence')
  const employmentId = payrollQueryId(query, 'employment')
  const benefitKind = payrollQueryValue(query, 'benefit')
  const from = payrollQueryValue(query, 'from')
  const to = payrollQueryValue(query, 'to')
  if (absenceId === null || employmentId === null || benefitKind === null || !linkedBenefitKinds.has(benefitKind)
    || from === null || to === null || !isCalendarIsoDate(from) || !isCalendarIsoDate(to) || to < from) return null
  return { absenceId, employmentId, caseId: payrollQueryId(query, 'case'), benefitKind, from, to }
}

export function withoutSicknessAbsenceContext(query: LocationQuery): LocationQuery {
  const { absence, employment, case: caseId, benefit, from, to, ...remaining } = query
  return remaining
}
