import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, shallowMount } from '@vue/test-utils'

const { overview, cashflow } = vi.hoisted(() => ({ overview: vi.fn(), cashflow: vi.fn() }))
const supplier = vi.hoisted(() => ({ company_name: 'Testovací firma', dashboard_work_reports: true }))
vi.mock('@/api/dashboard', () => ({ dashboardApi: { overview, cashflow } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ hasSupplier: true, currentSupplier: supplier }) }))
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

function mountDashboard() {
  return mount(Dashboard, { global: { stubs: {
    ActionItemsWidget: true, TaxCalendarWidget: true, TaxNetWidget: true, TaxAdvancesWidget: true,
    SparklineChart: true, TopClientsPieChart: true, WorkReportModal: true, DashboardLayoutToolbar: true,
  } } })
}

describe('dashboard onboarding', () => {
  it.each([false, true])('shows initial setup only without received invoices: has_purchase_invoices=%s', async hasPurchases => {
    overview.mockResolvedValue({ ...exampleOverview(hasPurchases), cashflow_forecast: [] })
    cashflow.mockClear()
    const wrapper = shallowMount(Dashboard)
    await flushPromises()
    expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(!hasPurchases)
    expect(wrapper.find('h1').exists()).toBe(hasPurchases)
    if (hasPurchases) expect(wrapper.find('h1').text()).toBe('Testovací firma')
    expect(cashflow).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('shows the overview while the forecast is pending and can retry the forecast on its own', async () => {
    overview.mockResolvedValue(exampleOverview(true))
    let fail: () => void = () => {}
    cashflow.mockImplementationOnce(() => new Promise((_, reject) => {
      fail = () => reject(new Error('Unavailable'))
    })).mockResolvedValueOnce([{ currency: 'CZK', in_30: 23756 }])

    const wrapper = mountDashboard()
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

  it.each([true, false])('respects the company setting for the default work reports block: %s', async enabled => {
    supplier.dashboard_work_reports = enabled
    overview.mockResolvedValue({
      ...exampleOverview(true),
      cashflow_forecast: [],
      draft_invoices: [{ id: 123, client_id: 7, client_company_name: 'Syntetický odběratel', total_with_vat: 100, currency: 'CZK' }],
    })
    const wrapper = mountDashboard()
    try {
      await flushPromises()
      expect(wrapper.text().includes('dashboard.work_reports.title')).toBe(enabled)
    } finally {
      wrapper.unmount()
      supplier.dashboard_work_reports = true
    }
  })
})
