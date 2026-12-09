import { describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'

const { summary, overview, cashflow } = vi.hoisted(() => ({ summary: vi.fn(), overview: vi.fn(), cashflow: vi.fn() }))
vi.mock('@/api/dashboard', () => ({ dashboardApi: { summary, overview, cashflow } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ hasSupplier: true, currentSupplier: { company_name: 'Testovací firma' } }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }), RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyWhole: String, formatDate: String, formatNumber: String }))

import Dashboard from '../Dashboard.vue'

function exampleOverview(hasPurchases: boolean) {
  return {
    has_purchase_invoices: hasPurchases,
    kpi: { issued_count_ytd: 0, purchase_count_ytd: 0, per_currency: [], overdue_per_currency: [] },
    overdue: [], unpaid_upcoming: [], draft_invoices: [], top_clients_12m: [],
    revenue_by_month: [], purchase_costs_by_month: [], due_buckets: [],
  }
}

describe('dashboard onboarding', () => {
  it.each([false, true])('shows initial setup only without received invoices: has_purchase_invoices=%s', async hasPurchases => {
    const data = { ...exampleOverview(hasPurchases), cashflow_forecast: [] }
    summary.mockResolvedValue(data)
    overview.mockResolvedValue(data)
    cashflow.mockReset().mockResolvedValue([])
    const wrapper = shallowMount(Dashboard)
    await flushPromises()
    expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(!hasPurchases)
    expect(wrapper.find('h1').exists()).toBe(hasPurchases)
    if (hasPurchases) expect(wrapper.find('h1').text()).toBe('Testovací firma')
    wrapper.unmount()
  })

  it('shows the overview while the forecast is pending and can retry the forecast on its own', async () => {
    overview.mockResolvedValue(exampleOverview(true))
    let fail: () => void = () => {}
    cashflow.mockImplementationOnce(() => new Promise((_, reject) => {
      fail = () => reject(new Error('Unavailable'))
    })).mockResolvedValueOnce([{ currency: 'CZK', in_30: 23756 }])

    const wrapper = shallowMount(Dashboard)
    await flushPromises()
    expect(wrapper.get('h1').text()).toBe('Testovací firma')
    expect(wrapper.get('[role="status"]').text()).toBe('dashboard.loading_data')

    fail()
    await flushPromises()
    const retry = wrapper.get('[role="status"]').element.parentElement?.querySelector('button')
    expect(retry?.textContent).toBe('common.retry')
    retry?.click()
    await flushPromises()
    expect(wrapper.get('h1').text()).toBe('Testovací firma')
    expect(wrapper.text()).toContain('23756')
    wrapper.unmount()
  })

  it('requests overview and cashflow together without waiting for the overview', async () => {
    let resolveOverview: (value: unknown) => void = () => {}
    overview.mockReset().mockImplementation(() => new Promise(resolve => { resolveOverview = resolve }))
    cashflow.mockReset().mockResolvedValue([{ currency: 'CZK', in_30: 4321 }])

    const wrapper = shallowMount(Dashboard)
    expect(overview).toHaveBeenCalledTimes(1)
    expect(cashflow).toHaveBeenCalledTimes(1)

    resolveOverview(exampleOverview(true))
    await flushPromises()
    expect(wrapper.get('h1').text()).toBe('Testovací firma')
    expect(wrapper.text()).toContain('4321')
    expect(cashflow).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('an empty company ignores the forecast and a failed forecast does not break the overview', async () => {
    overview.mockReset().mockResolvedValue(exampleOverview(false))
    cashflow.mockReset().mockRejectedValue(new Error('Unavailable'))

    const wrapper = shallowMount(Dashboard)
    await flushPromises()
    expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(true)
    expect(wrapper.text()).not.toContain('common.retry')
    wrapper.unmount()
  })
})
