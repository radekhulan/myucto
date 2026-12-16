import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, shallowMount } from '@vue/test-utils'

const { overview, cashflow, canWrite } = vi.hoisted(() => ({ overview: vi.fn(), cashflow: vi.fn(), canWrite: vi.fn(() => true) }))
const personal = vi.hoisted(() => ({ layout: vi.fn(), catalog: vi.fn(), query: vi.fn(), save: vi.fn() }))
vi.mock('@/dashboard/api', () => ({ dashboardLayoutApi: personal }))
vi.mock('@/i18n', () => ({ ensureNamespaces: vi.fn().mockResolvedValue(undefined) }))
const supplier = vi.hoisted(() => ({ company_name: 'Testovací firma', dashboard_work_reports: true }))
vi.mock('@/api/dashboard', () => ({ dashboardApi: { overview, cashflow } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 1 }, canWrite, canRead: () => true }) }))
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
    OnboardingGuide: true, ActionItemsWidget: true, TaxCalendarWidget: true, TaxNetWidget: true, TaxAdvancesWidget: true,
    SparklineChart: true, TopClientsPieChart: true, WorkReportModal: true, DashboardLayoutToolbar: true,
  } } })
}

describe('dashboard onboarding', () => {
  beforeEach(() => {
    canWrite.mockReturnValue(true)
    personal.layout.mockResolvedValue({ layout: null, revision: '0' })
    personal.catalog.mockResolvedValue({ board: 'home', widgets: [] })
    personal.query.mockResolvedValue({ widgets: {} })
    cashflow.mockReset().mockResolvedValue([])
  })

  it.each([false, true])('shows initial setup only without received invoices: has_purchase_invoices=%s', async hasPurchases => {
    overview.mockResolvedValue({ ...exampleOverview(hasPurchases), cashflow_forecast: [] })
    cashflow.mockReset().mockResolvedValue([])
    const wrapper = shallowMount(Dashboard)
    await flushPromises()
    expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(!hasPurchases)
    expect(wrapper.find('h1').exists()).toBe(hasPurchases)
    if (hasPurchases) expect(wrapper.find('h1').text()).toBe('Testovací firma')
    wrapper.unmount()
  })

  it.each([
    { hasData: false, writer: true, messagesOnly: true },
    { hasData: false, writer: false, messagesOnly: true },
    { hasData: true, writer: false, messagesOnly: true },
    { hasData: true, writer: true, messagesOnly: false },
  ])('zobrazí zprávy právě jednou ve výchozím přehledu ($hasData, $writer)', async ({ hasData, writer, messagesOnly }) => {
    canWrite.mockReturnValue(writer)
    overview.mockResolvedValue({ ...exampleOverview(hasData), cashflow_forecast: [] })
    const wrapper = mountDashboard()
    try {
      await flushPromises()
      const feeds = wrapper.findAllComponents({ name: 'ActionItemsWidget' })
      expect(feeds).toHaveLength(1)
      expect(feeds[0]!.props('messagesOnly')).toBe(messagesOnly)
    } finally { wrapper.unmount() }
  })

  it('keeps the guide, editor and saved widgets available for a company without documents', async () => {
    overview.mockResolvedValue(exampleOverview(false))
    const widget = { id: 'my-kpis', kind: 'widget', type: 'business.kpi', span: 6, height: 'auto', options: {} }
    personal.catalog.mockResolvedValue({ board: 'home', widgets: [
      { type: widget.type, titleKey: 'kpi', descriptionKey: 'kpi.help', options: {} },
      { type: 'actions.todo', titleKey: 'todo', descriptionKey: 'todo.help', options: {} },
    ] })
    const actions = { id: 'section-actions', kind: 'section', type: 'actions', span: 12, height: 'auto', options: {} }
    personal.layout.mockResolvedValue({ layout: { schemaVersion: 2, items: [actions, widget] }, revision: '1' })
    personal.save.mockImplementation(async (_board, layout) => ({ layout, revision: '2' }))
    personal.query.mockResolvedValue({ widgets: { 'my-kpis': { status: 'empty' } } })
    const wrapper = mount(Dashboard, { global: { stubs: {
      OnboardingGuide: true, EmptyState: true, ActionItemsWidget: true, TaxCalendarWidget: true,
      Modal: { template: '<div role="dialog"><slot /><slot name="footer" /></div>' },
    } } })
    try {
      await flushPromises(); await vi.dynamicImportSettled(); await flushPromises()
      expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(true)
      expect(wrapper.find('[data-layout-widget="my-kpis"]').exists()).toBe(true)
      expect(wrapper.findAllComponents({ name: 'ActionItemsWidget' })).toHaveLength(1)
      const edit = wrapper.findAll('button').find(button => button.text() === 'dashboardBoard.edit')
      expect(edit).toBeDefined()
      await edit!.trigger('click')
      await vi.dynamicImportSettled(); await flushPromises()
      const editor = wrapper.get('[role="dialog"]')
      const todo = editor.findAll('article').find(card => card.text().includes('todo.help'))!
      expect(todo.get('button').attributes('disabled')).toBeDefined()
      const kpi = editor.findAll('article').find(card => card.text().includes('kpi.help'))!
      await kpi.get('button').trigger('click')
      await editor.findAll('button').find(button => button.text() === 'dashboardBoard.save')!.trigger('click')
      await flushPromises(); await vi.dynamicImportSettled(); await flushPromises()
      expect(personal.save).toHaveBeenCalledWith('home', expect.objectContaining({ items: [
        actions, widget, expect.objectContaining({ type: 'business.kpi' }),
      ] }), '1')
      expect(wrapper.findAll('[data-layout-widget]')).toHaveLength(2)
      expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(true)
    } finally { wrapper.unmount() }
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

  it('requests overview and cashflow together without waiting for the overview', async () => {
    let resolveOverview: (value: unknown) => void = () => {}
    overview.mockReset().mockImplementation(() => new Promise(resolve => { resolveOverview = resolve }))
    cashflow.mockReset().mockResolvedValue([{ currency: 'CZK', in_30: 4321 }])

    const wrapper = mountDashboard()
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

    const wrapper = mountDashboard()
    await flushPromises()
    expect(wrapper.findComponent({ name: 'OnboardingGuide' }).exists()).toBe(true)
    expect(wrapper.text()).not.toContain('common.retry')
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
