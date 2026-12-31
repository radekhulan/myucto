import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({ list: vi.fn(), create: vi.fn(), success: vi.fn() }))

vi.mock('@/api/payrollAbsences', () => ({ payrollAbsenceApi: { leaveCarryover: m.list, createLeaveCarryover: m.create } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => `${key} ${JSON.stringify(params ?? {})}` }) }))

import PayrollLeaveCarryoverCard from '../PayrollLeaveCarryoverCard.vue'

const item = (employment_id: number, minutes: number, state: string) =>
  ({ employment_id, employee_name: `Osoba ${employment_id}`, employment_code: 'A', minutes, state })

describe('PayrollLeaveCarryoverCard', () => {
  beforeEach(() => vi.clearAllMocks())

  it('převede jen vybrané připravené zůstatky a dá vědět rodiči', async () => {
    m.list.mockResolvedValueOnce([item(1, 5_760, 'ready'), item(2, -480, 'overdrawn'), item(3, -960, 'entitlement_missing')])
      .mockResolvedValueOnce([item(1, 5_760, 'done')])
    m.create.mockResolvedValue(1)
    const wrapper = mount(PayrollLeaveCarryoverCard, { props: { year: 2027, canWrite: true } })
    await flushPromises()

    expect(wrapper.get('[data-test="leave-carryover-1"]').text()).toContain('96:00')
    expect(wrapper.get('[data-test="leave-carryover-3"]').text()).toContain('"hours":"16:00"')
    expect(wrapper.get<HTMLInputElement>('[data-test="leave-carryover-2"] input').element.disabled).toBe(true)

    await wrapper.get('[data-test="leave-carryover-3"] button').trigger('click')
    expect(wrapper.emitted('openYear')).toEqual([[2026]])

    await wrapper.get('[data-test="leave-carryover-apply"]').trigger('click')
    await flushPromises()
    expect(m.create).toHaveBeenCalledWith({ year: 2027, items: [{ employment_id: 1, minutes: 5_760 }] })
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.find('[data-test="leave-carryover-apply"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('carryover.all_done')
  })

  it('víc než 500 vztahů převede po dávkách, které server přijme', async () => {
    m.list.mockResolvedValueOnce(Array.from({ length: 501 }, (_, index) => item(index + 1, 480, 'ready')))
      .mockResolvedValueOnce([])
    m.create.mockImplementation(async (payload: { items: unknown[] }) => payload.items.length)
    const wrapper = mount(PayrollLeaveCarryoverCard, { props: { year: 2027, canWrite: true } })
    await flushPromises()
    await wrapper.get('[data-test="leave-carryover-apply"]').trigger('click')
    await flushPromises()
    expect(m.create.mock.calls.map(([payload]) => payload.items.length)).toEqual([500, 1])
    expect(m.success.mock.calls[0]?.[0]).toContain('"count":501')
  })

  it('bez zůstatků se nezobrazí a chybu serveru ukáže', async () => {
    m.list.mockResolvedValueOnce([])
    const wrapper = mount(PayrollLeaveCarryoverCard, { props: { year: 2027, canWrite: true } })
    await flushPromises()
    expect(wrapper.find('[data-test="leave-carryover"]').exists()).toBe(false)

    m.list.mockRejectedValueOnce({ response: { data: { error: { message: 'Rok není platný.' } } } })
    await wrapper.setProps({ year: 2028 })
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('Rok není platný.')
  })
})
