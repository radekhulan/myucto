import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StockReturnMatchingPanel from '../StockReturnMatchingPanel.vue'
import cs from '@/i18n/cs.json'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('@/api/client', () => ({ api }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (n: number) => n.toFixed(2), formatNumber: String, formatDate: String }))

const amounts = { stock_amount: '200.00', credit_amount: '160.00', difference: '40.00' }
const detail = {
  enabled: true, credit_entry_date: '2026-03-01',
  items: [{ id: 1, stock_item_id: 3, description: 'Sklo', remaining_qty: '2.000', remaining_value: '160.00' }],
  returns: [{ id: 5, stock_item_id: 3, doc_number: 'V-12', doc_date: '2026-03-02', name: 'Sklo', remaining_qty: '3.000', remaining_value: '300.00' }],
  matches: [],
}

async function render(canWrite = true) {
  const wrapper = mount(StockReturnMatchingPanel, {
    props: { invoiceId: 7, canWrite },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { RouterLink: true, DateInput: true },
    },
  })
  await flushPromises()
  return wrapper
}

describe('StockReturnMatchingPanel', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.get.mockResolvedValue({ data: detail })
  })

  it('hides the panel when disabled, preserves history and respects read-only access', async () => {
    api.get.mockResolvedValueOnce({ data: { ...detail, enabled: false } })
    expect((await render()).find('section').exists()).toBe(false)
    expect((await render(false)).find('form').exists()).toBe(false)
    api.get.mockResolvedValueOnce({ data: { ...detail, enabled: false, items: [], matches: [
      { id: 13, entry_date: '2026-03-02', doc_number: 'V-12', quantity: '2.000', ...amounts },
    ] } })
    const history = await render(false)
    expect(history.text()).toContain('40.00')
    expect(history.find('form').exists()).toBe(false)
    expect(history.text()).not.toContain('Zrušit spárování')
  })

  it('requires a new preview after an edit and confirms only the reviewed amount', async () => {
    const wrapper = await render()
    await wrapper.get('select').setValue('1')
    await wrapper.get('input[maxlength]').setValue('V-12')
    await wrapper.get('fieldset button').trigger('click')
    await flushPromises()
    await wrapper.findAll('select')[1]!.setValue('5')
    const quantity = wrapper.get('input[inputmode="decimal"]')
    expect((quantity.element as HTMLInputElement).value).toBe('2')
    const data = { ...amounts, preview_hash: 'c'.repeat(64), lines: [
      { account_code: '504', side: 'debit', amount: '40.00' },
      { account_code: '131', side: 'credit', amount: '40.00' },
    ] }
    api.post.mockResolvedValue({ data })
    const submit = async () => { await wrapper.get('form').trigger('submit'); await flushPromises() }
    await submit()
    const path = '/purchase-invoices/7/stock-return-matches'
    expect(api.post).toHaveBeenLastCalledWith(path + '/preview', expect.objectContaining({ quantity: '2', entry_date: '2026-03-02' }))
    expect(wrapper.get('[role="status"]').text()).toContain('MD 504')
    expect(wrapper.get('[role="status"]').text()).toContain('D 131')
    await quantity.setValue('1,5')
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    await submit()
    expect(api.post).toHaveBeenLastCalledWith(path + '/preview', expect.objectContaining({ quantity: '1.5' }))
    await submit()
    expect(api.post).toHaveBeenLastCalledWith(path, expect.objectContaining({
      quantity: '1.5', preview_hash: data.preview_hash, request_id: expect.any(String),
    }))
  })
})
