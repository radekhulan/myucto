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
    await wrapper.get('[data-test="employment-calendar-day-3"]').setValue('420')
    await wrapper.get('[data-test="employment-calendar-form"]').trigger('submit')
    await flushPromises()
    expect(mock.save).toHaveBeenCalledWith(7, { ...calendar, week_pattern: { ...calendar.week_pattern, 3: 420 } })
    expect(mock.success).toHaveBeenCalledOnce()
    wrapper.unmount()
  })
})
