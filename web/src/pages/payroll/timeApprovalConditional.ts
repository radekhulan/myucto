import type { PayrollJmhzWorkSummaryPreview } from '@/api/payroll'

/**
 * Podmíněné bloky souhrnu JMHZ (IN07/IN08 a hodiny 10275–10280, 10471/10472)
 * předvyplněné z návrhu serveru. Jedno místo pro schválení jednoho vztahu
 * i pro hromadné schválení: obě cesty berou stejná čísla ze stejného návrhu
 * a stejně posuzují, jestli je souhrn úplný.
 *
 * Server hodiny nepřítomností dopočítá z publikovaných směn, ze kterých
 * vznikla náhrada mzdy. Neumí-li absenci doložit, nechá obě odpovědi `null`
 * a rozhodnutí zůstává na účetní (jen jednotlivé schválení).
 */
type Suggestions = PayrollJmhzWorkSummaryPreview['suggestions']

export const CONDITIONAL_HOURS_FIELDS = [
  'unworked_total_hours',
  'unworked_paid_hours',
  'dpn_without_employer_compensation_hours',
  'dpn_with_employer_compensation_hours',
  'vacation_hours',
  'care_hours',
  'maternity_hours',
  'paternity_hours',
  'parental_hours',
  'unpaid_leave_hours',
  'unexcused_hours',
  'compensatory_time_off_hours',
  'holiday_time_off_hours',
] as const
export const OBSTACLE_HOURS_FIELDS = ['employee_obstacle_paid_hours', 'employer_obstacle_hours'] as const

export type ConditionalHoursField = typeof CONDITIONAL_HOURS_FIELDS[number] | typeof OBSTACLE_HOURS_FIELDS[number]

export interface SuggestedConditional {
  unworkedOccurred: boolean | null
  obstaclesOccurred: boolean | null
  hours: Record<ConditionalHoursField, string | null>
}

/** Placené sváteční volno znají jen souhrny v11/v12 a jen když ho server v návrhu posílá. */
export function supportsHolidayTimeOff(preview: PayrollJmhzWorkSummaryPreview | null | undefined): boolean {
  return preview !== null && preview !== undefined
    && ['jmhz-work-month.v11', 'jmhz-work-month.v12'].includes(preview.derivation_version)
    && Object.hasOwn(preview.suggestions, 'holiday_time_off_hours')
}

/**
 * Předvyplnění podmíněných bloků. Měsíc bez absencí má odpověď „ne" i tehdy,
 * když návrh interakce nepřišel — plyne rovnou z `requires_unworked_hours_followup`.
 * Hodiny se berou jen pro odpověď „ano", jinak zůstávají prázdné.
 */
export function suggestedConditional(preview: PayrollJmhzWorkSummaryPreview | null | undefined): SuggestedConditional {
  const suggestions: Partial<Suggestions> = preview?.suggestions ?? {}
  const withoutAbsences = preview !== null && preview !== undefined && !preview.requires_unworked_hours_followup
  const unworkedOccurred = suggestions.unworked_hours_occurred ?? (withoutAbsences ? false : null)
  const obstaclesOccurred = unworkedOccurred === null
    ? null
    : (suggestions.work_obstacles_occurred ?? (withoutAbsences ? false : null))
  const hours = Object.fromEntries([...CONDITIONAL_HOURS_FIELDS, ...OBSTACLE_HOURS_FIELDS].map(field => [field, null])) as Record<ConditionalHoursField, string | null>
  if (unworkedOccurred === true) {
    for (const field of CONDITIONAL_HOURS_FIELDS) {
      if (field === 'holiday_time_off_hours' && !supportsHolidayTimeOff(preview)) continue
      hours[field] = suggestions[field] ?? null
    }
  }
  if (obstaclesOccurred === true) {
    for (const field of OBSTACLE_HOURS_FIELDS) hours[field] = suggestions[field] ?? null
  }
  return { unworkedOccurred, obstaclesOccurred, hours }
}

/**
 * Stejná brána jako tlačítko schválení jednoho vztahu: obě otázky zodpovězené,
 * u neodpracovaných hodin úhrn, u překážek aspoň jeden druh.
 */
export function conditionalComplete(value: SuggestedConditional): boolean {
  const filled = (field: ConditionalHoursField) => Boolean(value.hours[field]?.trim())
  return value.unworkedOccurred !== null
    && value.obstaclesOccurred !== null
    && (!value.unworkedOccurred || filled('unworked_total_hours'))
    && (!value.obstaclesOccurred || filled('employee_obstacle_paid_hours') || filled('employer_obstacle_hours'))
}

/**
 * Proč měsíc nejde schválit hromadně jen podle návrhu serveru, nebo `null`.
 * `undetermined` = server absenci neumí doložit (odpověď je na účetní),
 * `incomplete` = návrh je neúplný (chybí úhrn nebo druh překážky).
 */
export function bulkConditionalBlocker(preview: PayrollJmhzWorkSummaryPreview): 'undetermined' | 'incomplete' | null {
  const value = suggestedConditional(preview)
  if (value.unworkedOccurred === null || value.obstaclesOccurred === null) return 'undetermined'
  return conditionalComplete(value) ? null : 'incomplete'
}

/**
 * Pole podmíněných bloků do požadavku na schválení (prázdné hodnoty jako `null`).
 * Jen pro zodpovězený návrh ({@link bulkConditionalBlocker} vrací `null`); nezodpovězenou
 * otázku za účetní nedoplní.
 */
export function conditionalPayload(preview: PayrollJmhzWorkSummaryPreview, value: SuggestedConditional) {
  if (value.unworkedOccurred === null || value.obstaclesOccurred === null) {
    throw new Error('Podmíněné bloky souhrnu JMHZ nejsou zodpovězené.')
  }
  const hour = (field: ConditionalHoursField) => {
    const normalized = value.hours[field]?.trim() ?? ''
    return normalized === '' ? null : normalized
  }
  return {
    unworked_hours_occurred: value.unworkedOccurred as boolean,
    work_obstacles_occurred: value.obstaclesOccurred as boolean,
    unworked_total_hours: hour('unworked_total_hours'),
    unworked_paid_hours: hour('unworked_paid_hours'),
    dpn_without_employer_compensation_hours: hour('dpn_without_employer_compensation_hours'),
    dpn_with_employer_compensation_hours: hour('dpn_with_employer_compensation_hours'),
    vacation_hours: hour('vacation_hours'),
    care_hours: hour('care_hours'),
    employee_obstacle_paid_hours: hour('employee_obstacle_paid_hours'),
    employer_obstacle_hours: hour('employer_obstacle_hours'),
    maternity_hours: hour('maternity_hours'),
    paternity_hours: hour('paternity_hours'),
    parental_hours: hour('parental_hours'),
    unpaid_leave_hours: hour('unpaid_leave_hours'),
    unexcused_hours: hour('unexcused_hours'),
    compensatory_time_off_hours: hour('compensatory_time_off_hours'),
    ...(supportsHolidayTimeOff(preview) ? { holiday_time_off_hours: hour('holiday_time_off_hours') } : {}),
  }
}
