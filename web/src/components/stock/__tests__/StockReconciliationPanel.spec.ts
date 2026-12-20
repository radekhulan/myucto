import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({ reconcile: vi.fn(), canRead: vi.fn() }))
vi.mock('@/api/stock', () => ({ stockApi: { reconcile: mocks.reconcile } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: mocks.canRead, canWrite: () => false }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value,
  formatMoney: (value: number) => value.toFixed(2),
}))

import StockReconciliationPanel from '../StockReconciliationPanel.vue'

const report = {
  method: 'A', as_of: '2098-12-31', ok: false,
  rows: {}, pending: {}, missing: [], items: [], has_more: false, analytics_enabled: true,
  analytics: [
    { kind: 'goods', account: '132.101', stock: 100, book: 90, difference: 10 },
    { kind: 'goods', account: '132.102', stock: 40, book: 50, difference: -10 },
  ],
}

describe('StockReconciliationPanel', () => {
  it('je vždy rozbalený a zobrazuje i vzájemně se kompenzující rozdíly analytik', async () => {
    mocks.canRead.mockReturnValue(true)
    mocks.reconcile.mockResolvedValue(report)
    const wrapper = mount(StockReconciliationPanel, { props: { initialDate: '2098-12-31' }, global: { stubs: ['DateInput', 'RouterLink'] } })
    await flushPromises()
    expect(mocks.reconcile).toHaveBeenLastCalledWith('2098-12-31')
    const analytics = wrapper.get('[data-test="stock-accounting-analytics"]')
    expect(analytics.text()).toContain('132.101')
    expect(analytics.text()).toContain('132.102')
    expect(analytics.text()).toContain('10.00')
    expect(analytics.text()).toContain('-10.00')
    expect(wrapper.findAll('[role="tab"]').map(tab => tab.text())).toEqual([
      'stock.acquisition.summary', 'stock.acquisition.sources',
    ])
    await wrapper.setProps({ settlements: true })
    expect(wrapper.findAll('[role="tab"]').at(-1)?.text()).toBe('stock.acquisition.cases')
  })

  it('při způsobu B a bez oprávnění k přijatým fakturám záložku případů nezpřístupní', async () => {
    mocks.canRead.mockReturnValue(false)
    mocks.reconcile.mockResolvedValueOnce(report)
    const wrapper = mount(StockReconciliationPanel, { props: { settlements: true }, global: { stubs: ['DateInput', 'RouterLink'] } })
    await flushPromises()
    expect(wrapper.findAll('[role="tab"]').map(tab => tab.text())).toEqual([
      'stock.acquisition.summary', 'stock.opening_review.title',
    ])
    await wrapper.setProps({ settlements: false })
    expect(wrapper.findAll('[role="tab"]').map(tab => tab.text())).toEqual(['stock.acquisition.summary'])
    wrapper.unmount()

    mocks.canRead.mockReturnValue(true)
    mocks.reconcile.mockResolvedValueOnce({ method: 'B', as_of: '2098-12-31' })
    const b = mount(StockReconciliationPanel, { props: { settlements: true }, global: { stubs: ['DateInput', 'RouterLink'] } })
    await flushPromises()
    expect(b.findAll('[role="tab"]')).toHaveLength(0)
    expect(b.text()).toContain('stock.perpetual.period_b')
  })
})
