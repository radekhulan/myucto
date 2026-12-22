import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StockAccountingMethodSettings from '@/components/settings/StockAccountingMethodSettings.vue'
import type { StockAccountingMethodState } from '@/api/settings'
import cs from '@/i18n/cs.json'

const api = vi.hoisted(() => ({
  getStockAccountingMethod: vi.fn(),
  previewStockAccountingMethod: vi.fn(),
  updateStockAccountingMethod: vi.fn(),
}))
vi.mock('@/components/stock/StockAnalyticsSettings.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/settings/StockDirectConsumptionSettings.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/api/settings', () => ({ settingsApi: api }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))

const initial: StockAccountingMethodState = {
  supplier_id: 7,
  method: 'B',
  history: [],
  revision: 'r1',
  stock_accounting_enabled: true,
  open_periods: [{ fiscal_year: 2099, starts_on: '2099-07-01', ends_on: '2100-06-30' }],
}

function render(props: Partial<InstanceType<typeof StockAccountingMethodSettings>['$props']> = {}) {
  return mount(StockAccountingMethodSettings, {
    props: { supplierId: 7, stockSaved: true, canChange: true, ...props },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { StockDirectConsumptionSettings: true, StockAnalyticsSettings: true, RouterLink: true, ConfirmDialog: { template: '<button data-test="confirm" @click="$emit(\'confirm\')" />' } },
    },
  })
}

describe('StockAccountingMethodSettings', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.getStockAccountingMethod.mockResolvedValue(initial)
    api.previewStockAccountingMethod.mockResolvedValue({ supplier_id: 7, method: 'A', starts_on: '2099-07-01', as_of: '2099-06-30',
      rows: [], accounts: {}, blocked: false, hash: 'checked' })
  })

  it('explains both options and saves a planned A transition with the expected company and revision', async () => {
    api.updateStockAccountingMethod.mockResolvedValue({ ...initial, revision: 'r2', history: [{
      id: 21, method: 'A', starts_on: '2099-07-01', created_at: '2098-12-01 09:00:00', created_by: 3,
    }] })
    const wrapper = render()
    await flushPromises()
    expect(wrapper.text()).toContain('Způsob B (výchozí, doporučený)')
    expect(wrapper.text()).toContain('Účetní FIFO')
    expect(wrapper.text()).toContain('Příjemky převedou hodnotu na účty zásob')
    expect(wrapper.get('[data-test="stock-method-current"]').text()).toContain('způsob B')
    await wrapper.get('[data-test="stock-method-A"]').setValue(true)
    expect(wrapper.get('[data-test="stock-method-save"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="stock-method-preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="stock-method-save"]').trigger('click')
    expect(api.updateStockAccountingMethod).not.toHaveBeenCalled()
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.updateStockAccountingMethod).toHaveBeenCalledWith(7, '2099-07-01', 'A', 'r1',
      { analytics: false, settlements: false, tax: false, fulfillment: false, integrations: false, consumption: false }, '', 'checked')
    expect(wrapper.text()).toContain('Naplánováno od')
    expect(wrapper.get('[data-test="stock-method-current"]').text()).toContain('způsob B')
    expect(wrapper.emitted('loaded')).toEqual([[false], [true]])
  })

  it('shows only enabled workflows as tabs and switches between both sections', async () => {
    api.getStockAccountingMethod.mockResolvedValue({ ...initial, method: 'A',
      history: [{ starts_on: '2099-07-01', method: 'A' }],
      features: { analytics: true, settlements: false, tax: false, fulfillment: false, integrations: false, consumption: true } })
    const wrapper = render()
    await flushPromises()
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(2)
    const tab = wrapper.findAll('[role="tab"]')[1]!
    await tab.trigger('click')
    expect(tab.attributes('aria-selected')).toBe('true')
    await wrapper.get('[data-test="stock-feature-consumption"]').trigger('click')
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(1)
    expect(wrapper.get('[role="tab"]').attributes('aria-selected')).toBe('true')
  })

  it('uses the setting of the selected fiscal period when switching dates', async () => {
    api.getStockAccountingMethod.mockResolvedValue({ ...initial,
      history: [{ starts_on: '2099-07-01', method: 'A' }],
      open_periods: [
        { ...initial.open_periods[0], tax: true },
        { fiscal_year: 2100, starts_on: '2100-07-01', ends_on: '2101-06-30', tax: false },
      ],
    })
    const wrapper = render()
    await flushPromises()
    const option = '[data-test="stock-feature-tax"]'
    expect(wrapper.get(option).attributes('aria-checked')).toBe('true')
    await wrapper.get(option).trigger('click')
    expect(wrapper.get('[data-test="stock-method-save"]').attributes('disabled')).toBeUndefined()
    await wrapper.get('[data-test="stock-method-period"]').setValue('2100-07-01')
    expect(wrapper.get(option).attributes('aria-checked')).toBe('false')
    expect(wrapper.get('[data-test="stock-method-save"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="stock-method-period"]').setValue('2099-07-01')
    expect(wrapper.get(option).attributes('aria-checked')).toBe('true')
  })

  it('hides options for B and stops the change on an unresolved stock difference', async () => {
    api.previewStockAccountingMethod.mockResolvedValue({ supplier_id: 7, method: 'A', starts_on: '2099-07-01',
      as_of: '2099-06-30', rows: [], accounts: {}, invalid_positions: 1, blocked: true })
    const wrapper = render()
    await flushPromises()
    expect(wrapper.find('[role="switch"]').exists()).toBe(false)
    await wrapper.get('[data-test="stock-method-A"]').setValue(true)
    expect(wrapper.findAll('[role="switch"]')).toHaveLength(6)
    await wrapper.get('[data-test="stock-method-preview"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('vyrovnejte rozdíly')
    expect(wrapper.get('[data-test="stock-method-save"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="stock-method-B"]').setValue(true)
    expect(wrapper.find('[data-test="stock-transition"]').exists()).toBe(false)
  })

  it('disables the A option when the selected period is in framework 504', async () => {
    const wrapper = render({ frameworkHistory: [{
      id: 5, accounting_framework: 'cz_504', effective_from: '1900-01-01', created_by: 2, created_at: '',
    }] })
    await flushPromises()
    expect(wrapper.get('[data-test="stock-method-A"]').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('pouze v účetním rámci vyhlášky 500/2002 Sb.')
  })

  it('reloads stale settings and displays the reason when a concurrent change is rejected', async () => {
    api.updateStockAccountingMethod.mockRejectedValue({ response: { data: { error: { code: 'stock_method_stale' } } } })
    const wrapper = render()
    await flushPromises()
    await wrapper.get('[data-test="stock-method-A"]').setValue(true)
    expect(wrapper.get('[data-test="stock-method-save"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="stock-method-preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="stock-method-save"]').trigger('click')
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.getStockAccountingMethod).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[role="alert"]').text()).toContain('Nastavení mezitím změnil jiný uživatel')
  })
})
