import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({ overview: vi.fn(), quote: vi.fn(), save: vi.fn(), detail: vi.fn(), canWrite: vi.fn() }))
vi.mock('@/api/stockAcquisition', () => ({ stockAcquisitionApi: mocks }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: mocks.canWrite }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value,
  formatMoney: (value: number) => value.toFixed(2),
  formatNumber: (value: number) => value.toString(),
}))

import StockAcquisitionCasesPanel from '../StockAcquisitionCasesPanel.vue'

const date = '2098-12-31'
const source = {
  kind: 'transit', line_id: 7, source_document_id: 13, source_on: '2098-12-10', age_days: 21,
  description: 'Zboží v přepravě', available_quantity: '4.000', available_amount: '110.00',
  account_code: '131', unit: 'kg',
}

describe('StockAcquisitionCasesPanel', () => {
  it('nabídne návrh až při zapnuté volbě a částečné množství odešle jako desetinný text', async () => {
    mocks.canWrite.mockReturnValue(true)
    mocks.overview.mockResolvedValue({
      new_cases_enabled: true, people: [], sources: { items: [source], has_more: false },
      cases: { items: [], has_more: false },
    })
    mocks.quote.mockResolvedValue({ ...source, quantity: '4.000', amount: '110.00', settlement_account: '139', conflicts: [] })
    mocks.save.mockResolvedValue({ id: 8 })
    mocks.detail.mockResolvedValue({
      case: { id: 8, kind: 'transit', purchase_invoice_item_id: 7, quantity: '2.125', amount: '58.44',
        decision_on: date, status: 'draft', evidence: 'Dodací list 9' },
      events: [], release_candidates: [],
    })
    const wrapper = mount(StockAcquisitionCasesPanel, {
      props: { date, view: 'sources' }, global: { stubs: ['DateInput', 'RouterLink'] },
    })
    await flushPromises()
    expect(wrapper.text()).toContain(source.description)
    expect(wrapper.text()).not.toContain('stock.acquisition.propose')

    await wrapper.setProps({ settlements: true })
    const propose = wrapper.findAll('button').find(button => button.text() === 'stock.acquisition.propose')
    expect(propose).toBeDefined()
    await propose!.trigger('click')
    await flushPromises()
    expect(mocks.quote).toHaveBeenCalledWith('transit', 7, date)
    await wrapper.get('input[type="number"]').setValue('2.125')
    await wrapper.get('textarea').setValue('Dodací list 9')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.save).toHaveBeenCalledWith(expect.objectContaining({
      kind: 'transit', line_id: 7, date, quantity: '2.125', evidence: 'Dodací list 9',
    }))
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(mocks.detail).toHaveBeenCalledWith(8, date)
    const confirmButton = wrapper.findAll('button').find(button => button.text() === 'stock.acquisition.confirm')
    expect(confirmButton?.attributes('disabled')).toBeUndefined()
    expect(confirmButton).toBeDefined()
  })
})
