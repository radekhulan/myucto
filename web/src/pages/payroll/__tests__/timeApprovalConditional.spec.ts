import { describe, expect, it } from 'vitest'
import type { PayrollJmhzWorkSummaryPreview } from '@/api/payroll'
import { bulkConditionalBlocker, conditionalPayload, suggestedConditional } from '../timeApprovalConditional'

function preview(suggestions: Partial<PayrollJmhzWorkSummaryPreview['suggestions']>, over: Partial<PayrollJmhzWorkSummaryPreview> = {}): PayrollJmhzWorkSummaryPreview {
  return {
    derivation_version: 'jmhz-work-month.v12', control_catalog_key: null, control_manifest_sha256: null, source_snapshot_sha256: 'a'.repeat(64),
    suggestions: { standard_fund_hours: null, agreed_fund_hours: '168', weekly_work_hours: '40', evidence_days: 21, worked_hours: '128',
      unworked_hours_occurred: null, work_obstacles_occurred: null, unworked_total_hours: null, unworked_paid_hours: null,
      dpn_without_employer_compensation_hours: null, dpn_with_employer_compensation_hours: null, vacation_hours: null, care_hours: null,
      employee_obstacle_paid_hours: null, employer_obstacle_hours: null, maternity_hours: null, paternity_hours: null, parental_hours: null,
      unpaid_leave_hours: null, unexcused_hours: null, compensatory_time_off_hours: null, holiday_time_off_hours: null, ...suggestions },
    issues: [], requires_unworked_hours_followup: true, absence_types: ['vacation'], ...over,
  }
}

describe('podmíněné bloky souhrnu JMHZ z návrhu serveru', () => {
  it('měsíc bez absencí odpovídá „ne" i bez návrhu interakce', () => {
    const value = suggestedConditional(preview({}, { requires_unworked_hours_followup: false, absence_types: [] }))
    expect([value.unworkedOccurred, value.obstaclesOccurred]).toEqual([false, false])
    expect(bulkConditionalBlocker(preview({}, { requires_unworked_hours_followup: false }))).toBeNull()
  })

  it('doloženou dovolenou převezme celou, nepřítomnost bez návrhu nechá na účetní', () => {
    const vacation = preview({ unworked_hours_occurred: true, work_obstacles_occurred: false, unworked_total_hours: '40', unworked_paid_hours: '40', vacation_hours: '40', holiday_time_off_hours: '8' })
    expect(bulkConditionalBlocker(vacation)).toBeNull()
    expect(conditionalPayload(vacation, suggestedConditional(vacation))).toMatchObject({
      unworked_hours_occurred: true, work_obstacles_occurred: false, unworked_total_hours: '40', vacation_hours: '40', holiday_time_off_hours: '8', employer_obstacle_hours: null,
    })
    expect(bulkConditionalBlocker(preview({}))).toBe('undetermined')
    expect(() => conditionalPayload(preview({}), suggestedConditional(preview({})))).toThrow()
  })

  it('neúplný návrh (překážka bez druhu, neodpracované bez úhrnu) dávka nepřevezme', () => {
    expect(bulkConditionalBlocker(preview({ unworked_hours_occurred: false, work_obstacles_occurred: true }))).toBe('incomplete')
    expect(bulkConditionalBlocker(preview({ unworked_hours_occurred: true, work_obstacles_occurred: false, vacation_hours: '8' }))).toBe('incomplete')
  })

  it('sváteční volno posílá jen souhrn, který ho zná', () => {
    const older = preview({ unworked_hours_occurred: true, work_obstacles_occurred: false, unworked_total_hours: '8', vacation_hours: '8', holiday_time_off_hours: '8' }, { derivation_version: 'jmhz-work-month.v10' })
    expect(conditionalPayload(older, suggestedConditional(older))).not.toHaveProperty('holiday_time_off_hours')
  })
})
