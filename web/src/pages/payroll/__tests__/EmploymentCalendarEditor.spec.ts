import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import EmploymentCalendarEditor from '../EmploymentCalendarEditor.vue'

const mock = vi.hoisted(() => ({ draft: vi.fn(), save: vi.fn(), success: vi.fn() }))
vi.mock('@/api/payroll', () => ({ payrollApi: { timeCalendarDraft: mock.draft, saveTimeCalendar: mock.save } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mock.success }) }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key }),
}))

describe('EmploymentCalendarEditor', () => {
  it('uloží upravený týdenní rozvrh od vybraného dne se zachováním výjimek a verzí', async () => {
    const calendar = {
      name: 'Syntetický rozvrh', timezone: 'Europe/Prague', schedule_type: 'regular', valid_from: '2099-01-03', valid_to: null,
      row_version: 4, month_row_version: 6, week_pattern: { 1: 465, 2: 465, 3: 465, 4: 465, 5: 465, 6: 0, 7: 0 },
      days: [{ day_date: '2099-01-15', day_kind: 'workday', planned_minutes: 420 }],
    }
    mock.draft.mockResolvedValue({ ...calendar, month_open: true, current_valid_from: '2098-12-01' })
    mock.save.mockResolvedValue({ id: 8 })
    const wrapper = mount(EmploymentCalendarEditor, {
      props: { employmentId: 7, startDate: '2099-01-03', endDate: null },
      global: { stubs: { DateInput: true, Modal: { template: '<div><slot /></div>' } } },
    })
    await wrapper.get('[data-test="employment-calendar-editor"]').trigger('click')
    await flushPromises()
    expect(mock.draft).toHaveBeenLastCalledWith(7, '2099-01-03')
    await wrapper.get('[data-test="employment-calendar-day-3"]').setValue('7:00')
    await wrapper.get('[data-test="employment-calendar-form"]').trigger('submit')
    await flushPromises()
    expect(mock.save).toHaveBeenCalledWith(7, { ...calendar, week_pattern: { ...calendar.week_pattern, 3: 420 } })
    expect(mock.success).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('první kalendář začne prvním dnem vztahu v měsíci a zadává se v hodinách', async () => {
    mock.draft.mockReset()
    mock.save.mockReset().mockResolvedValue({ id: 9 })
    mock.draft.mockImplementation((_id: number, date: string) => Promise.resolve({
      name: 'Syntetický rozvrh', timezone: 'Europe/Prague', schedule_type: 'regular', valid_from: date, valid_to: null,
      row_version: 0, month_row_version: 0, week_pattern: { 1: 240, 2: 240, 3: 240, 4: 240, 5: 240, 6: 0, 7: 0 },
      days: [], month_open: true, current_valid_from: null,
    }))
    const wrapper = mount(EmploymentCalendarEditor, {
      props: { employmentId: 7, startDate: '2098-01-01', endDate: null, date: '2099-01-21' },
      global: { stubs: { DateInput: true, Modal: { template: '<div><slot /></div>' } } },
    })
    await wrapper.get('[data-test="employment-calendar-editor"]').trigger('click')
    await flushPromises()
    expect(mock.draft).toHaveBeenLastCalledWith(7, '2099-01-01')
    expect(wrapper.text()).toContain('payroll.time.calendar.first_valid_from')
    const monday = wrapper.get('[data-test="employment-calendar-day-1"]')
    expect((monday.element as HTMLInputElement).value).toBe('4')
    await monday.setValue('7,5')
    await wrapper.get('[data-test="employment-calendar-day-2"]').setValue('osm')
    await wrapper.get('[data-test="employment-calendar-form"]').trigger('submit')
    expect(mock.save).not.toHaveBeenCalled()
    await wrapper.get('[data-test="employment-calendar-day-2"]').setValue('8')
    await wrapper.get('[data-test="employment-calendar-form"]').trigger('submit')
    await flushPromises()
    expect(mock.save.mock.calls[0][1]).toMatchObject({ valid_from: '2099-01-01', week_pattern: { 1: 450, 2: 480, 3: 240, 6: 0 } })
    wrapper.unmount()
  })
})
