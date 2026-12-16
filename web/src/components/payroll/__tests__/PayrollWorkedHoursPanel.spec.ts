import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { PayrollManualTimeSummaryPayload, PayrollWorkedTime } from '@/api/payroll'
import PayrollWorkedHoursPanel from '../PayrollWorkedHoursPanel.vue'

const mocks = vi.hoisted(() => ({ save: vi.fn(), saveEntry: vi.fn(), timeMonth: vi.fn(), approve: vi.fn(), hourlyEvidence: vi.fn(), saveEvidence: vi.fn(), reopen: vi.fn(), restore: vi.fn(), history: vi.fn(), switchToEntries: vi.fn(), toastSuccess: vi.fn() }))
vi.mock('@/api/payroll', () => ({ payrollApi: { saveManualTimeSummary: mocks.save, saveTimeEntry: mocks.saveEntry, timeMonth: mocks.timeMonth, approveTimeMonth: mocks.approve, hourlyEvidence: mocks.hourlyEvidence, saveHourlyEvidence: mocks.saveEvidence, reopenTimeMonth: mocks.reopen, restoreTimeWorkSource: mocks.restore, timeHistory: mocks.history, switchTimeToEntries: mocks.switchToEntries } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.toastSuccess, error: vi.fn(), warning: vi.fn(), info: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: Record<string, unknown>) => values ? `${key}${JSON.stringify(values)}` : key }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value, formatDateTime: (value: string) => value, formatMoneyMinor: (value: number) => String(value) }))

const evidenceMounts = { count: 0 }
function evidence(overrides: Partial<PayrollWorkedTime> = {}): PayrollWorkedTime {
  return { month: null, manual_summary: null, suggested_segments: [{ date_from: '2026-11-01', date_to: '2026-11-15' }, { date_from: '2026-11-16', date_to: '2026-11-30' }], worked_duration_units: null, overtime_duration_units: null, worked_days: null, jmhz_confirmed: false, ...overrides }
}
function panel(value = evidence(), props: Record<string, unknown> = {}) {
  return mount(PayrollWorkedHoursPanel, { props: { employmentId: 12, fullName: 'Syntetická Osoba', period: '2026-11', value, closed: false, canWrite: true, canApprove: true, canReopen: true, ...props }, global: { stubs: {
    RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
    PayrollHourlyEvidencePanel: { props: ['employmentId'], setup() { evidenceMounts.count += 1 }, template: '<div data-test="hourly-evidence-stub" />' },
    Modal: { props: ['title'], template: '<div data-test="modal-stub"><slot /></div>' },
    DateInput: true,
    PayrollHourlyWagePreviewView: true,
  } } })
}

describe('PayrollWorkedHoursPanel: Počítat ze směn', () => {
  beforeEach(() => vi.clearAllMocks())
  const imported = () => evidence({ month: { id: 10, employment_id: 12, period_start: '2026-11-01', status: 'open', revision_no: 1, row_version: 4, approved_at: null, reopened_at: null, reopen_reason: null, work_source: 'import_summary' } as PayrollWorkedTime['month'] })

  it('u importovaného měsíce po potvrzení v dialogu zruší vstupy z importu a přepne na směny', async () => {
    mocks.switchToEntries.mockResolvedValue({ month: { id: 10, status: 'open', revision_no: 2, row_version: 5, work_source: 'entries' }, changed: true, cancelled_input_ids: [7, 8] })
    const wrapper = panel(imported(), { canWriteInputs: true })
    await wrapper.get('[data-test="switch-to-entries"]').trigger('click')
    expect(mocks.switchToEntries).not.toHaveBeenCalled()
    await wrapper.get('[data-test="switch-to-entries-confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.switchToEntries).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 4 })
    expect(mocks.toastSuccess).toHaveBeenCalledWith(expect.stringContaining('"count":2'))
    expect(wrapper.emitted('updated')).toHaveLength(1)
  })

  it('odmítnutí kvůli schváleným vstupům ukáže v dialogu důvod ze serveru', async () => {
    mocks.switchToEntries.mockRejectedValue({ response: { status: 409, data: { error: { code: 'import_inputs_approved', message: 'Měsíc má 1 schválených nebo zamčených mzdových vstupů z importu docházky.' } } } })
    const wrapper = panel(imported(), { canWriteInputs: true })
    await wrapper.get('[data-test="switch-to-entries"]').trigger('click')
    await wrapper.get('[data-test="switch-to-entries-confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="switch-to-entries-error"]').text()).toContain('schválených nebo zamčených')
    expect(wrapper.emitted('updated')).toBeUndefined()
  })

  it('bez práva na mzdové vstupy akci nenabízí', () => {
    const wrapper = panel(imported(), { canWriteInputs: false })
    expect(wrapper.find('[data-test="switch-to-entries"]').exists()).toBe(false)
  })

  it('vztah bez hodinové odměny a měsíční mzdy přepne na směny a importované částky ponechá', async () => {
    mocks.switchToEntries.mockResolvedValue({ month: { id: 10, status: 'open', revision_no: 2, row_version: 5, work_source: 'entries' }, changed: true, cancelled_input_ids: [], created_entry_ids: [] })
    const wrapper = panel({ ...imported(), import_amounts_keepable: true }, { canWriteInputs: false })
    expect(wrapper.find('[data-test="switch-to-entries"]').exists()).toBe(false)
    await wrapper.get('[data-test="switch-to-entries-keep"]').trigger('click')
    expect(wrapper.get('[data-test="switch-to-entries-text"]').text()).toContain('switch_to_entries.keep.text')
    expect(wrapper.find('[data-test="switch-to-entries-take-over"]').exists()).toBe(false)
    await wrapper.get('[data-test="switch-to-entries-confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.switchToEntries).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 4, keep_import_inputs: true })
    expect(mocks.toastSuccess).toHaveBeenCalledWith('payroll.worked_hours.switch_to_entries.keep.done')
  })

  it('publikovaný rozpis nabídne převzít jako odpracovaný čas, předem zaškrtnuté', async () => {
    mocks.switchToEntries.mockResolvedValue({ month: { id: 10, status: 'open', revision_no: 2, row_version: 5, work_source: 'entries' }, changed: true, cancelled_input_ids: [], created_entry_ids: [31, 32] })
    const wrapper = panel({ ...imported(), import_amounts_keepable: true, published_shift_count: 2 })
    await wrapper.get('[data-test="switch-to-entries-keep"]').trigger('click')
    const checkbox = wrapper.get<HTMLInputElement>('[data-test="switch-to-entries-take-over"]')
    expect(checkbox.element.checked).toBe(true)
    await wrapper.get('[data-test="switch-to-entries-confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.switchToEntries).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 4, keep_import_inputs: true, take_over_shifts: true })
    expect(mocks.toastSuccess).toHaveBeenCalledWith(expect.stringContaining('"count":2'))

    mocks.switchToEntries.mockClear()
    await wrapper.get('[data-test="switch-to-entries-keep"]').trigger('click')
    await wrapper.get('[data-test="switch-to-entries-take-over"]').setValue(false)
    await wrapper.get('[data-test="switch-to-entries-confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.switchToEntries).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 4, keep_import_inputs: true })
  })
})
async function fill(wrapper: ReturnType<typeof panel>, first = '0:01', second = '0,001') {
  await wrapper.get('[data-test="worked-hours-duration-0"]').setValue(first)
  await wrapper.get('[data-test="worked-hours-duration-1"]').setValue(second)
  await wrapper.get('[data-test="worked-hours-reason"]').setValue('Syntetický výkaz')
}

describe('PayrollWorkedHoursPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.save.mockImplementation(async (_period: string, payload: PayrollManualTimeSummaryPayload) => ({
      month: { id: 10, status: 'open', revision_no: 1, row_version: 1, work_source: 'manual_summary' },
      manual_summary: { id: 20, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: payload.reason, segments: payload.segments },
    }))
    mocks.timeMonth.mockResolvedValue({ items: [] })
    mocks.approve.mockResolvedValue({ id: 10, status: 'approved', revision_no: 1, row_version: 2, work_source: 'manual_summary' })
    mocks.reopen.mockResolvedValue({ id: 10, status: 'open', revision_no: 2, row_version: 3, work_source: 'manual_summary' })
    mocks.restore.mockResolvedValue({ month: { id: 10, status: 'open', revision_no: 2, row_version: 2, work_source: 'entries' } })
    mocks.history.mockResolvedValue({ items: [{ period: '2026-11', manual_summary_history_truncated: true, manual_summary_history: [{ id: 1, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: 'Původní syntetický výkaz', created_by: 7, created_by_name: 'Syntetický Uživatel', created_at: '2026-11-30 12:00:00', segments: [{ date_from: '2026-11-01', date_to: '2026-11-30', worked_duration_units: 53, overtime_duration_units: null, worked_days: null }] }] }] })
  })
  it('nenabízí odpracované hodiny ani dny z kalendáře a vyžaduje odpracovanou dobu každého úseku', async () => {
    const wrapper = panel()
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '')
    expect(wrapper.get('[data-test="worked-hours-days-0"]').element).toHaveProperty('value', '')
    await wrapper.get('[data-test="worked-hours-reason"]').setValue('Podklad')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="worked-hours-segment-error-0"]').text()).toContain('duration_invalid')
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').classes()).toContain('border-danger-500')
  })
  it('uloží přesně minutu a tisícinu, neodvozuje dny a schválení vede do docházky se souhrnem JMHZ', async () => {
    const wrapper = panel()
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledWith('2026-11', expect.objectContaining({ employment_id: 12, row_version: 0, replace_source: false, segments: [
      { date_from: '2026-11-01', date_to: '2026-11-15', worked_duration_units: 50, overtime_duration_units: null, worked_days: null },
      { date_from: '2026-11-16', date_to: '2026-11-30', worked_duration_units: 3, overtime_duration_units: null, worked_days: null },
    ] }))
    expect(wrapper.get('[data-test="worked-hours-current"]').text()).toContain('0:01:03.6')
    const approve = wrapper.get('[data-test="worked-hours-approve"]')
    expect(JSON.parse(approve.attributes('data-to')!)).toEqual({ name: 'payroll-time', query: { period: '2026-11', employment: '12', confirm_jmhz: '1' } })
    await approve.trigger('click')
    await flushPromises()
    expect(mocks.approve).not.toHaveBeenCalled()
    expect(approve.text()).toContain('payroll.worked_hours.approve')
  })
  it('schválí podklady dohody na místě až po výslovném potvrzení JMHZ', async () => {
    mocks.timeMonth.mockResolvedValue({ items: [{
      employment: { id: 12 }, month: { status: 'open', work_source: 'manual_summary', row_version: 1 },
      jmhz_work_summary: { preview: { issues: [], requires_unworked_hours_followup: true, absence_types: [], source_snapshot_sha256: 'c'.repeat(64),
        suggestions: { standard_fund_hours: '160', agreed_fund_hours: '7.5', weekly_work_hours: '99', worked_hours: '7.5' } } },
    }] })
    const wrapper = panel(evidence(), { agreement: true, canReadEvidence: true })
    await fill(wrapper, '7:30', '0')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(mocks.timeMonth).toHaveBeenCalledWith('2026-11', false, { limit: 1 }, 12)
    expect(wrapper.get('[data-test="worked-hours-approve-inline"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="worked-hours-inline-approval"]').trigger('submit')
    expect(mocks.approve).not.toHaveBeenCalled()
    await wrapper.get('[data-test="worked-hours-no-absences"]').setValue(true)
    await wrapper.get('[data-test="worked-hours-inline-approval"]').trigger('submit')
    await flushPromises()
    expect(mocks.approve).toHaveBeenCalledOnce()
    expect(mocks.approve).toHaveBeenCalledWith('2026-11', expect.objectContaining({ employment_id: 12, row_version: 1, jmhz_work_summary: expect.objectContaining({
      source_snapshot_sha256: 'c'.repeat(64), weekly_work_hours: '99', worked_hours: '7.5', standard_fund_hours: '160',
      unworked_hours_occurred: false, work_obstacles_occurred: false, vacation_hours: null,
    }) }))
    expect(wrapper.find('[data-test="worked-hours-jmhz-pending"]').exists()).toBe(false)
  })
  it('ponechá absenci na plném schválení docházky', async () => {
    mocks.timeMonth.mockResolvedValue({ items: [{ employment: { id: 12 }, month: { status: 'open', work_source: 'manual_summary', row_version: 1 },
      jmhz_work_summary: { preview: { issues: [], requires_unworked_hours_followup: true, absence_types: ['vacation'], suggestions: {} } } }] })
    const wrapper = panel(evidence(), { agreement: true, canReadEvidence: true })
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="worked-hours-approve-inline"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="worked-hours-inline-approval"]').text()).toContain('inline.needs_detail')
    expect(mocks.approve).not.toHaveBeenCalled()
  })
  it('uloží běžný měsíc dohody včetně souhrnu JMHZ a při opakování nevytvoří novou revizi hodin ani příplatků', async () => {
    const dateRange = { date_from: '2026-11-01', date_to: '2026-11-30' }
    const premiumSegment = { ...dateRange, night_duration_units: 0, weekend_duration_units: 0, holiday_work_duration_units: 0,
      difficult_exposures: [], holiday_work_days: [], overtime_work_days: [] }
    const noPremiums = { work_source: 'manual_summary', can_write: true, work_source_hash: 'b'.repeat(64),
      options: { time_off_absences: [] }, segments_suggested: [{ ...dateRange, overtime_duration_units: 0 }] }
    mocks.hourlyEvidence.mockResolvedValueOnce({ ...noPremiums, evidence: null, row_version: 0 })
    mocks.hourlyEvidence.mockResolvedValueOnce({ ...noPremiums, evidence: { premium_segments: [premiumSegment] }, row_version: 1 })
    mocks.saveEvidence.mockResolvedValue({})
    mocks.timeMonth.mockResolvedValue({ items: [{
      employment: { id: 12 }, month: { status: 'open', work_source: 'manual_summary', row_version: 1 },
      jmhz_work_summary: { preview: { issues: [], absence_types: [], source_snapshot_sha256: 'c'.repeat(64),
        suggestions: { standard_fund_hours: '160', agreed_fund_hours: '7.5', weekly_work_hours: '99', worked_hours: '7.5' } } },
    }] })
    mocks.approve.mockRejectedValueOnce(new Error('Syntetický dočasný problém'))
    const wrapper = panel(evidence({ suggested_segments: [dateRange] }), { agreement: true, canReadEvidence: true, hourlyEnabled: true })
    await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
    await wrapper.get('[data-test="worked-hours-save-and-approve"]').trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledOnce()
    expect(mocks.saveEvidence).toHaveBeenCalledOnce()
    expect(mocks.saveEvidence).toHaveBeenCalledWith(12, expect.objectContaining({ premium_segments: [premiumSegment], nonworked_holidays: null }))
    expect(wrapper.get('[data-test="worked-hours-approval-error"]').text()).toContain('Syntetický dočasný problém')
    expect(wrapper.get('[data-test="worked-hours-approval-error"]').text()).toContain('inline.saved_pending')
    expect(wrapper.get('[data-test="worked-hours-save-and-approve"]').text()).toContain('inline.quick_retry')
    expect(wrapper.emitted('updated')).toHaveLength(1)

    await wrapper.get('[data-test="worked-hours-save-and-approve"]').trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledOnce()
    expect(mocks.saveEvidence).toHaveBeenCalledOnce()
    expect(mocks.approve).toHaveBeenCalledTimes(2)
    expect(mocks.approve).toHaveBeenLastCalledWith('2026-11', expect.objectContaining({ jmhz_work_summary: expect.objectContaining({ worked_hours: '7.5' }) }))
    expect(wrapper.find('[data-test="worked-hours-save-and-approve"]').exists()).toBe(false)
    expect(wrapper.emitted('updated')).toHaveLength(2)
  })

  describe('opravené hodiny dohody s dříve uloženými příplatky', () => {
    const dateRange = { date_from: '2026-11-01', date_to: '2026-11-30' }
    const zeroSegment = { ...dateRange, night_duration_units: 0, weekend_duration_units: 0, holiday_work_duration_units: 0,
      difficult_exposures: [], holiday_work_days: [], overtime_work_days: [] }
    const state = (segment: typeof zeroSegment) => ({ work_source: 'manual_summary', can_write: true, work_source_hash: 'b'.repeat(64),
      options: { time_off_absences: [] }, segments_suggested: [{ ...dateRange, overtime_duration_units: 0 }], row_version: 2,
      evidence: { id: 5, revision_no: 2, reason: 'Původní doložení', work_source_hash: 'd'.repeat(64), premium_segments: [segment],
        nonworked_holidays: null, holiday_time_off_grants: null, overtime_time_off_allocations: null } })
    beforeEach(() => {
      mocks.saveEvidence.mockResolvedValue({})
      mocks.timeMonth.mockResolvedValue({ items: [{
        employment: { id: 12 }, month: { status: 'open', work_source: 'manual_summary', row_version: 1 },
        jmhz_work_summary: { preview: { issues: [], absence_types: [], source_snapshot_sha256: 'c'.repeat(64),
          suggestions: { standard_fund_hours: '160', agreed_fund_hours: '7.5', weekly_work_hours: '99', worked_hours: '7.5' } } },
      }] })
    })

    it('po změně hodin bez nového potvrzení nepřepíše nuly, neschválí ani nepřejde dál', async () => {
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
      try {
        mocks.hourlyEvidence.mockResolvedValue(state(zeroSegment))
        const wrapper = panel(evidence({ suggested_segments: [dateRange] }), { agreement: true, canReadEvidence: true, hourlyEnabled: true, canAdvance: true })
        await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
        await wrapper.get('[data-test="worked-hours-save-next"]').trigger('click')
        await flushPromises()
        expect(confirm).toHaveBeenCalledOnce()
        expect(mocks.saveEvidence).not.toHaveBeenCalled()
        expect(mocks.approve).not.toHaveBeenCalled()
        expect(wrapper.emitted('advance')).toBeUndefined()
        expect(wrapper.emitted('updated')).toHaveLength(1)
      } finally {
        confirm.mockRestore()
      }
    })

    it('po potvrzení nulových příplatků k opraveným hodinám měsíc schválí', async ({ onTestFinished }) => {
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
      onTestFinished(() => confirm.mockRestore())
      mocks.hourlyEvidence.mockResolvedValue(state(zeroSegment))
      const wrapper = panel(evidence({ suggested_segments: [dateRange] }), { agreement: true, canReadEvidence: true, hourlyEnabled: true })
      await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
      await wrapper.get('[data-test="worked-hours-save-and-approve"]').trigger('click')
      await flushPromises()
      expect(mocks.saveEvidence).toHaveBeenCalledOnce()
      expect(confirm).toHaveBeenCalledOnce()
      expect(mocks.saveEvidence).toHaveBeenCalledWith(12, expect.objectContaining({ row_version: 2, work_source_hash: 'b'.repeat(64),
        reason: 'payroll.worked_hours.inline.quick_resave_reason', premium_segments: [zeroSegment] }))
      expect(mocks.approve).toHaveBeenCalledOnce()
      expect(wrapper.find('[data-test="worked-hours-approval-error"]').exists()).toBe(false)
    })

    it('nenulové příplatky k dřívějším hodinám nepřepíše a pošle do detailu', async () => {
      mocks.hourlyEvidence.mockResolvedValue(state({ ...zeroSegment, night_duration_units: 3000 }))
      const wrapper = panel(evidence({ suggested_segments: [dateRange] }), { agreement: true, canReadEvidence: true, hourlyEnabled: true })
      await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
      await wrapper.get('[data-test="worked-hours-save-and-approve"]').trigger('click')
      await flushPromises()
      expect(mocks.saveEvidence).not.toHaveBeenCalled()
      expect(mocks.approve).not.toHaveBeenCalled()
      expect(wrapper.get('[data-test="worked-hours-approval-error"]').text()).toContain('inline.quick_needs_detail')
    })
  })

  it('schválený měsíc s neúplným náhledem výslovně upozorní a nabídne zadání příplatků', () => {
    const approved = evidence({ month: { id: 10, status: 'approved', revision_no: 1, row_version: 2, work_source: 'manual_summary' }, worked_duration_units: 22500 })
    const preview = { payable_total_minor: null, complete: false, blockers: [{ code: 'hourly_premium_evidence_missing', message: 'Chybí příplatky', context: {} }] }
    const wrapper = panel(approved, { agreement: true, canReadEvidence: true, hourlyEnabled: true, hourlyPreview: preview })
    expect(wrapper.get('[data-test="worked-hours-approved-incomplete"]').text()).toContain('payroll.worked_hours.approved_incomplete')
    expect(wrapper.get('[data-test="worked-hours-approved-premiums"]').text()).toContain('payroll.worked_hours.enter_premiums')
    expect(wrapper.find('[data-test="worked-hours-open-premiums"]').exists()).toBe(false)
    const complete = panel(approved, { agreement: true, canReadEvidence: true, hourlyEnabled: true, hourlyPreview: { payable_total_minor: null, complete: true, blockers: [] } })
    expect(complete.find('[data-test="worked-hours-approved-incomplete"]').exists()).toBe(false)
  })

  it('obnovu dat, která přišla během ukládání, dožene hned po jeho skončení', async () => {
    let finish: (value: unknown) => void = () => undefined
    mocks.reopen.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
    const approved = evidence({ month: { id: 10, status: 'approved', revision_no: 1, row_version: 2, work_source: 'manual_summary' }, worked_duration_units: 3000 })
    const wrapper = panel(approved)
    await wrapper.get('[data-test="worked-hours-edit"]').trigger('click')
    await wrapper.get('[data-test="worked-hours-reopen-reason"]').setValue('Oprava')
    await wrapper.get('[data-test="worked-hours-reopen-form"]').trigger('submit')
    const refreshed = evidence({ month: { id: 10, status: 'open', revision_no: 2, row_version: 4, work_source: 'manual_summary' }, worked_duration_units: 6000 })
    await wrapper.setProps({ value: refreshed })
    finish({ id: 10, status: 'open', revision_no: 2, row_version: 3, work_source: 'manual_summary' })
    await flushPromises()
    expect(wrapper.get('[data-test="worked-hours-current"]').text()).toContain('2:00')
  })

  it('při zaznamenané absenci ponechá uložené hodiny a nepřepíše důkazy nulami', async () => {
    mocks.timeMonth.mockResolvedValue({ items: [{
      employment: { id: 12 }, month: { status: 'open', work_source: 'manual_summary', row_version: 1 },
      jmhz_work_summary: { preview: { issues: [], absence_types: ['vacation'], suggestions: {} } },
    }] })
    const wrapper = panel(evidence({ suggested_segments: [{ date_from: '2026-11-01', date_to: '2026-11-30' }] }),
      { agreement: true, canReadEvidence: true, hourlyEnabled: true })
    await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
    await wrapper.get('[data-test="worked-hours-save-and-approve"]').trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledOnce()
    expect(mocks.saveEvidence).not.toHaveBeenCalled()
    expect(mocks.approve).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="worked-hours-approval-error"]').text()).toContain('inline.quick_needs_detail')
    expect(wrapper.get('[data-test="worked-hours-approval-details"]').attributes('open')).toBeDefined()
    expect(wrapper.find('[data-test="worked-hours-save-and-approve"]').exists()).toBe(false)
  })
  it('běžná dohoda nabídne hlavně hodiny, volitelné dny a schválení', async () => {
    const wrapper = panel(evidence({ suggested_segments: [{ date_from: '2026-11-01', date_to: '2026-11-30' }] }),
      { agreement: true, canReadEvidence: true, hourlyEnabled: true })
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').attributes('placeholder')).toContain('example_hours')
    expect(wrapper.get('[data-test="worked-hours-days-0"]').element).toHaveProperty('value', '')
    expect(wrapper.get('[data-test="worked-hours-overtime-0"]').element.closest('label')?.parentElement?.style.display).toBe('none')
    expect(wrapper.get('[data-test="worked-hours-reason"]').element.closest('label')?.style.display).toBe('none')
    expect(wrapper.get('[data-test="worked-hours-save-and-approve"]').text()).toContain('inline.quick_approve')
    expect(wrapper.get('[data-test="worked-hours-save"]').text()).toContain('save_only')
    await wrapper.get('[data-test="worked-hours-extra"]').trigger('click')
    expect(wrapper.get('[data-test="worked-hours-overtime-0"]').element.closest('label')?.parentElement?.style.display).not.toBe('none')
    expect(wrapper.get('[data-test="worked-hours-reason"]').element.closest('label')?.style.display).not.toBe('none')
  })
  it('z importu předvyplní přesné hodiny do jediného úseku a požádá o potvrzení', async () => {
    const value = evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 7, work_source: 'import_summary' },
      import_suggestion: { content_sha256: 'a'.repeat(64), worked_duration_units: 22503, overtime_duration_units: null, worked_days: null },
      suggested_segments: [{ date_from: '2026-11-01', date_to: '2026-11-30' }],
    })
    const wrapper = panel(value, { agreement: true, canWriteInputs: true })
    expect(JSON.parse(wrapper.get('[data-test="worked-hours-import-inputs"]').attributes('data-to')!)).toEqual({
      name: 'payroll-components', query: { tab: 'inputs', period: '2026-11', employment: '12' },
    })
    await wrapper.get('[data-test="worked-hours-prefill-import"]').trigger('click')
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '7,501')
    expect(wrapper.get('[data-test="worked-hours-days-0"]').element).toHaveProperty('value', '')
    expect(wrapper.get('[data-test="worked-hours-overtime-0"]').element).toHaveProperty('value', '')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    await wrapper.get('[data-test="worked-hours-replace"]').setValue(true)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).toHaveBeenCalledWith('2026-11', expect.objectContaining({ row_version: 7, replace_source: true, import_source_sha256: 'a'.repeat(64),
      segments: [{ date_from: '2026-11-01', date_to: '2026-11-30', worked_duration_units: 22503, overtime_duration_units: null, worked_days: null }],
    }))
    expect(panel(evidence({ month: value.month, import_suggestion: value.import_suggestion })).find('[data-test="worked-hours-prefill-import"]').exists()).toBe(false)
  })

  it('převzaté hodiny běžné dohody schválí společně se souhrnem až po potvrzení zdroje a přesčasu', async () => {
    const dateRange = { date_from: '2026-11-01', date_to: '2026-11-30' }
    const hash = 'a'.repeat(64)
    const value = evidence({ month: { id: 10, status: 'open', revision_no: 2, row_version: 7, work_source: 'import_summary' },
      suggested_segments: [dateRange],
      import_suggestion: { content_sha256: hash, worked_duration_units: 9000, overtime_duration_units: null, worked_days: 3, ordinary_month_candidate: true },
    })
    const props = { agreement: true, hourlyEnabled: true, canReadEvidence: true }
    const wrapper = panel(value, props)
    const quick = '[data-test="worked-hours-save-and-approve"]'
    await wrapper.get('[data-test="worked-hours-prefill-import"]').trigger('click')
    await wrapper.get('[data-test="worked-hours-replace"]').setValue(true)
    expect(wrapper.find(quick).exists()).toBe(false)
    await wrapper.get('[data-test="worked-hours-confirm-zero-overtime"]').trigger('click')
    mocks.hourlyEvidence.mockResolvedValue({ work_source: 'manual_summary', can_write: true, work_source_hash: hash, row_version: 0,
      evidence: null, options: { time_off_absences: [] }, segments_suggested: [{ ...dateRange, overtime_duration_units: 0 }] })
    mocks.timeMonth.mockResolvedValue({ items: [{ employment: { id: 12 }, month: { status: 'open', work_source: 'manual_summary', row_version: 1 },
      jmhz_work_summary: { preview: { issues: [], absence_types: [], source_snapshot_sha256: hash,
        suggestions: { standard_fund_hours: '160', agreed_fund_hours: '7.5', weekly_work_hours: '2.5', worked_hours: '3' } } } }] })
    await wrapper.get(quick).trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledWith('2026-11', expect.objectContaining({ replace_source: true, import_source_sha256: hash,
      segments: [{ ...dateRange, worked_duration_units: 9000, overtime_duration_units: 0, worked_days: 3 }] }))
    expect(mocks.saveEvidence).toHaveBeenCalledOnce()
    expect(mocks.approve).toHaveBeenCalledOnce()

    const complex = panel({ ...value, import_suggestion: { ...value.import_suggestion!, ordinary_month_candidate: false } }, props)
    await complex.get('[data-test="worked-hours-prefill-import"]').trigger('click')
    await complex.get('[data-test="worked-hours-replace"]').setValue(true)
    await complex.get('[data-test="worked-hours-overtime-0"]').setValue('0:00')
    expect(complex.find(quick).exists()).toBe(false)
  })
  it('u desetinného zápisu ukáže převod na hodiny a minuty, aby se 7.30 nespletlo se 7:30', async () => {
    const wrapper = panel()
    await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7.30')
    expect(wrapper.get('[data-test="worked-hours-duration-preview-0"]').text()).toContain('"value":"7:18"')
    await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
    expect(wrapper.find('[data-test="worked-hours-duration-preview-0"]').exists()).toBe(false)
  })
  it('po uložení hodin znovu načte evidenci příplatků s novým otiskem zdroje', async () => {
    evidenceMounts.count = 0
    const wrapper = panel(evidence(), { hourlyEnabled: true, canReadEvidence: true, agreement: true })
    expect(evidenceMounts.count).toBe(0)
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(evidenceMounts.count).toBe(1)
    const updated = evidence({ month: { id: 10, status: 'open', revision_no: 2, row_version: 12, work_source: 'manual_summary' } })
    await wrapper.setProps({ value: updated })
    expect(evidenceMounts.count).toBe(2)
  })
  it('potvrzenou nulu odliší od nezjištěného přesčasu a dnů', async () => {
    const wrapper = panel()
    await fill(wrapper, '0', '0')
    await wrapper.get('[data-test="worked-hours-overtime-0"]').setValue('0')
    await wrapper.get('[data-test="worked-hours-days-0"]').setValue('0')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save.mock.calls[0]![1].segments).toMatchObject([{ worked_duration_units: 0, overtime_duration_units: 0, worked_days: 0 }, { worked_duration_units: 0, overtime_duration_units: null, worked_days: null }])
  })
  it('u nové dohody předvyplní nulový přesčas a nechá odpracovanou dobu i dny otevřené', async () => {
    const wrapper = panel(evidence(), { agreement: true })
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '')
    expect(wrapper.get('[data-test="worked-hours-days-0"]').element).toHaveProperty('value', '')
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save.mock.calls[0]![1].segments).toMatchObject([
      { worked_duration_units: 50, overtime_duration_units: 0, worked_days: null },
      { worked_duration_units: 3, overtime_duration_units: 0, worked_days: null },
    ])
  })
  it('u dohody s evidovaným souhrnem nulu nedoplní místo uloženého neznámého přesčasu', () => {
    const wrapper = panel(evidence({
      month: { id: 10, status: 'open', revision_no: 1, row_version: 3, work_source: 'manual_summary' },
      manual_summary: {
        id: 20, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: 'Pracovní výkaz',
        segments: [{ date_from: '2026-11-01', date_to: '2026-11-15', worked_duration_units: 3000, overtime_duration_units: null, worked_days: 1 }],
      },
    }), { agreement: true })
    expect(wrapper.get('[data-test="worked-hours-overtime-0"]').element).toHaveProperty('value', '')
  })
  it('nahrazení importu vyžaduje samostatný souhlas a důvod; zdroje nesčítá', async () => {
    const wrapper = panel(evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 7, work_source: 'import_summary' }, worked_duration_units: 90000 }), { agreement: true })
    expect(wrapper.get('[data-test="worked-hours-overtime-0"]').element).toHaveProperty('value', '')
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="worked-hours-error"]').text()).toContain('replace_required')
    await wrapper.get('[data-test="worked-hours-replace"]').setValue(true)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).toHaveBeenCalledWith('2026-11', expect.objectContaining({ row_version: 7, replace_source: true }))
    expect(mocks.save.mock.calls[0]![1].segments[0].worked_duration_units).toBe(50)
  })
  it('zápisové právo mzdových vstupů samo nepovoluje měnit hodiny', () => {
    const wrapper = panel(evidence(), { canWrite: false })
    expect(wrapper.find('[data-test="worked-hours-save"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="worked-hours-duration-0"]').exists()).toBe(false)
  })
  it('schválené podklady lze upravit až po oprávněném znovuotevření s důvodem', async () => {
    const wrapper = panel(evidence({ month: { id: 10, status: 'approved', revision_no: 1, row_version: 2, work_source: 'manual_summary' } }))
    expect(wrapper.find('[data-test="worked-hours-save"]').exists()).toBe(false)
    await wrapper.get('[data-test="worked-hours-edit"]').trigger('click')
    expect(wrapper.get('[data-test="worked-hours-reopen"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="worked-hours-reopen-reason"]').setValue('   ')
    expect(wrapper.get('[data-test="worked-hours-reopen"]').attributes('disabled')).toBeDefined()
    expect(mocks.reopen).not.toHaveBeenCalled()
    await wrapper.get('[data-test="worked-hours-reopen-reason"]').setValue('x')
    await wrapper.get('[data-test="worked-hours-reopen-form"]').trigger('submit')
    await flushPromises()
    expect(mocks.reopen).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 2, reason: 'x' })
    expect(wrapper.find('[data-test="worked-hours-save"]').exists()).toBe(true)
  })
  it('po znovuotevření uloží denní záznam a umožní schválit měsíc ve stejném panelu', async () => {
    const month = { id: 10, revision_no: 2, row_version: 3, status: 'open', work_source: 'entries' } as const
    const savedMonth = { ...month, row_version: 4 }
    const preview = { issues: [], absence_types: [], source_snapshot_sha256: 'd'.repeat(64),
      suggestions: { standard_fund_hours: '160', agreed_fund_hours: '3', weekly_work_hours: '99', worked_hours: '3' } }
    mocks.reopen.mockResolvedValue(month)
    mocks.saveEntry.mockResolvedValue({ month: savedMonth })
    mocks.timeMonth.mockResolvedValueOnce({ items: [{
      employment: { id: 12 }, entries: [], month, jmhz_work_summary: { preview: null },
    }] }).mockResolvedValueOnce({ items: [{
      employment: { id: 12 }, entries: [], month: savedMonth, jmhz_work_summary: { preview },
    }] })
    const wrapper = panel(evidence({ month: { ...month, status: 'approved', row_version: 2 } }), { canReadEvidence: true })
    expect(wrapper.find('[data-test="daily-hours-inline"]').exists()).toBe(false)
    await wrapper.get('[data-test="worked-hours-edit"]').trigger('click')
    await wrapper.get('[data-test="worked-hours-reopen-reason"]').setValue('Doplnění výkazu')
    await wrapper.get('[data-test="worked-hours-reopen-form"]').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[data-test="daily-hours-inline"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="worked-hours-duration-0"]').exists()).toBe(false)
    await wrapper.get('[data-test="daily-hours-start"]').setValue('09:00')
    await wrapper.get('[data-test="daily-hours-end"]').setValue('12:00')
    await wrapper.get('[data-test="daily-hours-inline"] form').trigger('submit')
    await flushPromises()
    expect(mocks.saveEntry).toHaveBeenCalledWith({
      employment_id: 12, category: 'regular', starts_at: '2026-11-01T09:00:00+01:00',
      ends_at: '2026-11-01T12:00:00+01:00', timezone: 'Europe/Prague', break_minutes: 0,
      supersedes_id: null, row_version: 0, month_row_version: 3,
    })
    expect(mocks.approve).not.toHaveBeenCalled()
    await wrapper.get('[data-test="daily-hours-approve"]').trigger('click')
    await flushPromises()
    expect(mocks.approve).toHaveBeenCalledWith('2026-11', expect.objectContaining({ row_version: 4,
      jmhz_work_summary: expect.objectContaining({ worked_hours: '3', source_snapshot_sha256: 'd'.repeat(64) }) }))
  })

  it.each([{ canApprove: false }, { canReopen: false }, { closed: true }])('respektuje oprávnění a uzavřený mzdový měsíc %j', props => {
    const wrapper = panel(evidence({ month: { id: 10, status: 'approved', revision_no: 1, row_version: 2, work_source: 'manual_summary' } }), props)
    if (props.canReopen === false || props.closed) expect(wrapper.find('[data-test="worked-hours-reopen"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="worked-hours-approve"]').exists()).toBe(false)
  })
  it('z importovaného souhrnu lze přímo obnovit denní záznamy bez mezikroku s ručními hodinami', async () => {
    const wrapper = panel(evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 7, work_source: 'import_summary' }, available_sources: ['entries', 'import_summary'] }))
    expect(wrapper.get('[data-test="worked-hours-restore-source"]').findAll('option')).toHaveLength(1)
    await wrapper.get('[data-test="worked-hours-restore-reason"]').setValue('Návrat k denní evidenci')
    await wrapper.get('[data-test="worked-hours-restore-confirm"]').setValue(true)
    await wrapper.get('[data-test="worked-hours-restore"]').trigger('click')
    await flushPromises()
    expect(mocks.restore).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 7, reason: 'Návrat k denní evidenci', replace_source: true, source: 'entries' })
    expect(mocks.save).not.toHaveBeenCalled()
  })
  it('obnoví původní zdroj jen s výslovným souhlasem a důvodem', async () => {
    const wrapper = panel()
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="worked-hours-restore-source"]').findAll('option')).toHaveLength(1)
    await wrapper.get('[data-test="worked-hours-restore-reason"]').setValue('Vrácení k denním záznamům')
    await wrapper.get('[data-test="worked-hours-restore"]').trigger('click')
    expect(mocks.restore).not.toHaveBeenCalled()
    await wrapper.get('[data-test="worked-hours-restore-confirm"]').setValue(true)
    await wrapper.get('[data-test="worked-hours-restore"]').trigger('click')
    await flushPromises()
    expect(mocks.restore).toHaveBeenCalledWith('2026-11', { employment_id: 12, row_version: 1, reason: 'Vrácení k denním záznamům', replace_source: true, source: 'entries' })
  })
  it('odmítne přesčas větší než odpracovaná doba a nekonzistentní počet dnů', async () => {
    const wrapper = panel()
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-overtime-0"]').setValue('1')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="worked-hours-overtime-0"]').classes()).toContain('border-danger-500')
    await wrapper.get('[data-test="worked-hours-overtime-0"]').setValue('0')
    await wrapper.get('[data-test="worked-hours-days-0"]').setValue('0')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="worked-hours-segment-error-0"]').text()).toContain('days_invalid')
    expect(wrapper.find('[data-test="worked-hours-segment-error-1"]').exists()).toBe(false)
  })
  it('chybu druhého úseku ukáže u něj, ne u prvního', async () => {
    const wrapper = panel()
    await fill(wrapper, '7:30', 'nesmysl')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="worked-hours-segment-error-0"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="worked-hours-segment-error-1"]').text()).toContain('duration_invalid')
    expect(wrapper.find('[data-test="worked-hours-error"]').exists()).toBe(false)
    await wrapper.get('[data-test="worked-hours-duration-1"]').setValue('7:30')
    expect(wrapper.find('[data-test="worked-hours-segment-error-1"]').exists()).toBe(false)
  })
  it('při prvním zadání uloží souhrn bez důvodu; server doplní výchozí', async () => {
    const wrapper = panel()
    const reasonLabel = wrapper.get('[data-test="worked-hours-reason"]').element.parentElement
    expect(reasonLabel?.style.display).toBe('none')
    await wrapper.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
    await wrapper.get('[data-test="worked-hours-duration-1"]').setValue('7:30')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledWith('2026-11', expect.objectContaining({ reason: null, replace_source: false }))
    expect(wrapper.find('[data-test="worked-hours-error"]').exists()).toBe(false)
  })
  it('při změně uloženého souhrnu i při náhradě zdroje důvod vyžaduje', async () => {
    const saved = panel(evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 3, work_source: 'manual_summary' }, manual_summary: { id: 20, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: null, segments: [{ date_from: '2026-11-01', date_to: '2026-11-15', worked_duration_units: 50, overtime_duration_units: null, worked_days: null }, { date_from: '2026-11-16', date_to: '2026-11-30', worked_duration_units: 50, overtime_duration_units: null, worked_days: null }] } }))
    expect(saved.find('[data-test="worked-hours-reason-optional"]').exists()).toBe(false)
    await saved.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
    await saved.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(saved.get('[data-test="worked-hours-error"]').text()).toContain('reason_required')
    const replacing = panel(evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 7, work_source: 'import_summary' } }))
    await replacing.get('[data-test="worked-hours-duration-0"]').setValue('7:30')
    await replacing.get('[data-test="worked-hours-duration-1"]').setValue('7:30')
    await replacing.get('[data-test="worked-hours-replace"]').setValue(true)
    await replacing.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save).not.toHaveBeenCalled()
    expect(replacing.get('[data-test="worked-hours-error"]').text()).toContain('reason_required')
  })
  it('první zadání bez důvodu ukáže v historii přeloženým popiskem', async () => {
    mocks.history.mockResolvedValueOnce({ items: [{ period: '2026-11', manual_summary_history_truncated: false, manual_summary_history: [{ id: 1, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: null, created_by: 7, created_by_name: 'Syntetický Uživatel', created_at: '2026-11-30 12:00:00', segments: [] }] }] })
    const wrapper = panel(evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 2, work_source: 'manual_summary' } }))
    await wrapper.get('[data-test="worked-hours-history-open"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="worked-hours-history-revision"]').text()).toContain('payroll.worked_hours.initial_reason')
  })
  it('neschválí otevřený ruční podklad bez schvalovacího práva', async () => {
    const value = evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 2, work_source: 'manual_summary' }, manual_summary: { id: 20, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: 'Podklad', segments: [] } })
    const wrapper = panel(value, { canApprove: false, canWrite: false })
    expect(wrapper.find('[data-test="worked-hours-approve"]').exists()).toBe(false)
  })
  it('při nezměněném smíšeném zlomku zachová původní jednotky', async () => {
    const value = evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 2, work_source: 'manual_summary' }, manual_summary: { id: 20, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: 'Podklad', segments: [{ date_from: '2026-11-01', date_to: '2026-11-15', worked_duration_units: 53, overtime_duration_units: null, worked_days: null }] } })
    const wrapper = panel(value)
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '0:01:03.6')
    await wrapper.get('[data-test="worked-hours-reason"]').setValue('Oprava podkladu')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save.mock.calls[0]![1].segments[0].worked_duration_units).toBe(53)
  })
  it('historii načte až na vyžádání pouze pro vybraný měsíc a ukáže autora, důvod i původní hodiny', async () => {
    const wrapper = panel(evidence({ month: { id: 10, status: 'open', revision_no: 1, row_version: 2, work_source: 'manual_summary' } }))
    expect(mocks.history).not.toHaveBeenCalled()
    await wrapper.get('[data-test="worked-hours-history-open"]').trigger('click')
    await flushPromises()
    expect(mocks.history).toHaveBeenCalledWith(12, { from: '2026-11', to: '2026-11', limit: 1, manual_summary_offset: 0 })
    expect(wrapper.get('[data-test="worked-hours-history-revision"]').text()).toContain('Syntetický Uživatel')
    expect(wrapper.get('[data-test="worked-hours-history-revision"]').text()).toContain('Původní syntetický výkaz')
    expect(wrapper.get('[data-test="worked-hours-history-revision"]').text()).toContain('0:01:03.6')
    expect(wrapper.get('[data-test="worked-hours-history"]').text()).toContain('history_truncated')
    await wrapper.get('[data-test="worked-hours-history-open"]').trigger('click')
    await wrapper.get('[data-test="worked-hours-history-open"]').trigger('click')
    expect(mocks.history).toHaveBeenCalledTimes(1)
    await wrapper.get('[data-test="worked-hours-history-older"]').trigger('click')
    await flushPromises()
    expect(mocks.history).toHaveBeenLastCalledWith(12, { from: '2026-11', to: '2026-11', limit: 1, manual_summary_offset: 20 })
    await wrapper.get('[data-test="worked-hours-history-newer"]').trigger('click')
    await flushPromises()
    expect(mocks.history).toHaveBeenLastCalledWith(12, { from: '2026-11', to: '2026-11', limit: 1, manual_summary_offset: 0 })
  })
  it('zachová jemnější platné členění existujícího souhrnu beze slévání hodin', async () => {
    const saved = [{ date_from: '2026-11-01', date_to: '2026-11-07', worked_duration_units: 3000, overtime_duration_units: null, worked_days: null }, { date_from: '2026-11-08', date_to: '2026-11-15', worked_duration_units: 6000, overtime_duration_units: null, worked_days: null }]
    const wrapper = panel(evidence({ manual_summary: { id: 1, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: 'Výkaz', segments: saved } }))
    expect(wrapper.findAll('[data-test="worked-hours-segment"]')).toHaveLength(2)
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '1:00')
    expect(wrapper.get('[data-test="worked-hours-duration-1"]').element).toHaveProperty('value', '2:00')
    expect(wrapper.find('[data-test="worked-hours-segmentation-warning"]').exists()).toBe(false)
    await wrapper.get('[data-test="worked-hours-reason"]').setValue('Kontrola výkazu')
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    expect(mocks.save.mock.calls[0]![1].segments).toEqual(saved)
  })
  it('při změně hranic podmínek vyžádá nové rozdělení a původní hodiny viditelně zachová', () => {
    const wrapper = panel(evidence({ manual_summary: { id: 1, time_month_revision_no: 1, content_sha256: 'a'.repeat(64), reason: 'Výkaz', segments: [{ date_from: '2026-11-01', date_to: '2026-11-30', worked_duration_units: 9000, overtime_duration_units: null, worked_days: null }] } }))
    expect(wrapper.get('[data-test="worked-hours-segmentation-warning"]').text()).toContain('3:00')
    expect(wrapper.findAll('[data-test="worked-hours-segment"]')).toHaveLength(2)
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '')
    expect(wrapper.get('[data-test="worked-hours-duration-1"]').element).toHaveProperty('value', '')
  })
  it('chybu konfliktu zobrazí a rozepsané hodiny zachová', async () => {
    mocks.save.mockRejectedValue(new Error('Konflikt verze'))
    const wrapper = panel()
    await fill(wrapper)
    await wrapper.get('[data-test="worked-hours-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="worked-hours-error"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="worked-hours-duration-0"]').element).toHaveProperty('value', '0:01')
  })
})
