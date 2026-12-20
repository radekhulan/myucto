import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({ recordReview: vi.fn() }))
vi.mock('@/api/accounting', () => ({ accountingApi: {} }))
vi.mock('@/api/stockAcquisition', () => ({ stockAcquisitionApi: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value,
  formatMoney: (value: number) => value.toFixed(2),
}))


import StockAcquisitionReviewPanel from '../StockAcquisitionReviewPanel.vue'

describe('StockAcquisitionReviewPanel', () => {
  it('po schválení uzávěrky odešle doložené posouzení bez nabídky přepsání ceny', async () => {
    mocks.recordReview.mockResolvedValue({ id: 21 })
    const wrapper = mount(StockAcquisitionReviewPanel, {
      props: {
        date: '2099-01-05', canWrite: true, reviews: [],
        record: {
          id: 7, kind: 'unbilled', purchase_invoice_item_id: null, stock_document_line_id: 5, decision_on: '2098-12-31',
          expected_on: null, evidence: 'Dodací list', quantity: '10.000', amount: '10000.00', released_quantity: '0',
          released_amount: '0', status: 'confirmed', acquisition_account: '131', settlement_account: '389',
        },
        context: { period_ends_on: '2098-12-31', period_status: 'approved', period_locked: true, can_correct: false },
      },
      global: { stubs: ['DateInput', 'RouterLink'] },
    })
    await wrapper.get('button').trigger('click')
    expect(wrapper.find('option[value="controlled_correction"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('stock.acquisition.review.approved')
    await wrapper.get('input[type="number"]').setValue('500')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    const notes = wrapper.findAll('textarea')
    for (const [index, note] of ['Faktura z ledna', 'Uzavřeno', 'Dopad 500', 'Předáno k posouzení'].entries()) {
      await notes[index]!.setValue(note)
    }
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(mocks.recordReview).toHaveBeenCalledWith(7, expect.objectContaining({
      difference_amount: '500', relates_to_year_end: true, prior_period_impact: 'Uzavřeno',
      current_period_impact: 'Dopad 500', decision: 'under_review',
    }))
    expect(wrapper.emitted('saved')).toHaveLength(1)
  })
})
