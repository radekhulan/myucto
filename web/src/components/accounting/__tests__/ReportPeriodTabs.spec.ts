import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ create: vi.fn(), write: true, error: vi.fn() }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key }),
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => m.write }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: m.error }) }))
vi.mock('@/api/accounting', () => ({ accountingApi: { createPeriod: m.create } }))

import type { AccountingPeriod } from '@/api/accounting'
import ReportPeriodTabs from '../ReportPeriodTabs.vue'

const year = (y: number) => ({ id: y, fiscal_year: y, starts_on: `${y}-01-01`, ends_on: `${y}-12-31`, status: 'open' }) as AccountingPeriod
const tabs = (periods: AccountingPeriod[], periodId: number) => mount(ReportPeriodTabs, { props: { periods, periodId } })

describe('ReportPeriodTabs', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2027-01-01T10:00:00Z'))
    m.write = true
    m.create.mockReset()
    m.error.mockReset()
  })
  afterEach(() => { vi.useRealTimers() })

  it('přepne na jiný rok jedním kliknutím a starší vybraný rok v záložkách zůstane', async () => {
    const wrapper = tabs([2022, 2023, 2024, 2025, 2026, 2027].map(year), 2022)
    expect(wrapper.findAll('[role=tab]').map(tab => tab.text())).toEqual(['2027', '2026', '2025', '2024', '2022'])
    expect(wrapper.get('[aria-selected=true]').text()).toBe('2022')
    await wrapper.get('[data-test=report-period-2026]').trigger('click')
    expect(wrapper.emitted('switch')).toEqual([[2026]])
    expect(wrapper.find('[data-test=report-period-create]').exists()).toBe(false)
  })

  it('chybějící rok založí a rovnou zobrazí', async () => {
    m.create.mockResolvedValue(year(2027))
    const wrapper = tabs([year(2026)], 2026)
    await wrapper.get('[data-test=report-period-create]').trigger('click')
    await flushPromises()
    expect(m.create).toHaveBeenCalledWith({ fiscal_year: 2027, starts_on: '2027-01-01', ends_on: '2027-12-31' })
    expect(wrapper.emitted('created')).toEqual([[year(2027)]])
    expect(wrapper.emitted('switch')).toEqual([[2027]])
  })

  it('odmítnuté založení jen oznámí a bez práva zápisu ho nenabídne', async () => {
    m.create.mockRejectedValue(new Error('ne'))
    const wrapper = tabs([year(2026)], 2026)
    await wrapper.get('[data-test=report-period-create]').trigger('click')
    await flushPromises()
    expect(m.error).toHaveBeenCalled()
    expect(wrapper.emitted('switch')).toBeUndefined()
    m.write = false
    expect(tabs([year(2026)], 2026).html()).toBe('<!--v-if-->')
  })
})
