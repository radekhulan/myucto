import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StockPurchaseMatchingPanel from '../StockPurchaseMatchingPanel.vue'
import cs from '@/i18n/cs.json'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('@/api/client', () => ({ api }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (n: number) => n.toFixed(2), formatNumber: String, formatDate: String }))

const detail = {
  enabled: true,
  items: [{ id: 1, stock_item_id: 3, description: 'Sklo', remaining_qty: '10.000', remaining_value: '100.01' }],
  receipts: [{ id: 5, stock_item_id: 3, name: 'Sklo', remaining_qty: '10.000', remaining_value: '100.00' }],
  matches: [],
}

async function render(canWrite = true) {
  const wrapper = mount(StockPurchaseMatchingPanel, {
    props: { invoiceId: 7, canWrite },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { RouterLink: true },
    },
  })
  await flushPromises()
  return wrapper
}

describe('StockPurchaseMatchingPanel', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.get.mockImplementation(async () => ({ data: structuredClone(detail) }))
  })

  it('does not show actions for method B or read-only users', async () => {
    api.get.mockResolvedValueOnce({ data: { enabled: false } })
    expect((await render()).find('section').exists()).toBe(false)
    expect((await render(false)).find('form').exists()).toBe(false)
  })

  it('requires a valid dated allocation before confirmation and sends the date and impact', async () => {
    api.get.mockImplementation(async () => ({ data: { ...structuredClone(detail), dated_costs_enabled: true } }))
    const wrapper = await render()
    await wrapper.get('select').setValue('1')
    await wrapper.get('input[maxlength]').setValue('P-01')
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await wrapper.findAll('select')[1]!.setValue('5')
    await wrapper.get('input[inputmode="decimal"]').setValue('10')
    const difference = {
      code: 'stock.error.stock_match_price_difference', invoice_amount: '100.01', receipt_amount: '100.00', difference: '0.01',
      correction_date: '2026-02-01',
    }
    api.post.mockRejectedValueOnce({ response: { data: { error: difference } } })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('NaN')
    api.post.mockRejectedValueOnce({ response: { data: { error: {
      ...difference, expected_impact: 'd'.repeat(64), stock_value: '0.00', expense_value: '0.01',
    } } } })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Změna nákladů 0.01')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(api.post).toHaveBeenLastCalledWith('/purchase-invoices/7/stock-matches', expect.objectContaining({
      correction_date: '2026-02-01', expected_impact: 'd'.repeat(64), expected_difference: '0.01', correct_price: true,
    }))
  })

  it('shows even a one-cent difference before allowing revaluation and sends the confirmed amount', async () => {
    const wrapper = await render()
    await wrapper.get('select').setValue('1')
    await wrapper.get('input[maxlength]').setValue('P-01')
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await wrapper.findAll('select')[1]!.setValue('5')
    await wrapper.get('input[inputmode]').setValue('10,000')
    api.post.mockRejectedValueOnce({ response: { data: { error: {
      code: 'stock.error.stock_match_price_difference', invoice_amount: '100.01', receipt_amount: '100.00', difference: '0.01',
    } } } })
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain('0.01')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(api.post).toHaveBeenLastCalledWith('/purchase-invoices/7/stock-matches', expect.objectContaining({
      quantity: '10.000', correct_price: true, expected_difference: '0.01', request_id: expect.any(String),
    }))
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })
})
