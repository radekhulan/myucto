import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StockAccountingMethodSettings from '@/components/settings/StockAccountingMethodSettings.vue'
import type { StockAccountingMethodState } from '@/api/settings'
import cs from '@/i18n/cs.json'

const api = vi.hoisted(() => ({
  getStockAccountingMethod: vi.fn(),
  updateStockAccountingMethod: vi.fn(),
}))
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
    props: { supplierId: 7, canChange: true, ...props },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { RouterLink: true, ConfirmDialog: { template: '<button data-test="confirm" @click="$emit(\'confirm\')" />' } },
    },
  })
}

describe('StockAccountingMethodSettings', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.getStockAccountingMethod.mockResolvedValue(initial)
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
    await wrapper.get('[data-test="stock-method-save"]').trigger('click')
    expect(api.updateStockAccountingMethod).not.toHaveBeenCalled()
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.updateStockAccountingMethod).toHaveBeenCalledWith(7, '2099-07-01', 'A', 'r1')
    expect(wrapper.text()).toContain('Naplánováno od')
    expect(wrapper.get('[data-test="stock-method-current"]').text()).toContain('způsob B')
    expect(wrapper.emitted('loaded')).toEqual([[false], [true]])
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
    await wrapper.get('[data-test="stock-method-save"]').trigger('click')
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(api.getStockAccountingMethod).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[role="alert"]').text()).toContain('Nastavení mezitím změnil jiný uživatel')
  })
})
