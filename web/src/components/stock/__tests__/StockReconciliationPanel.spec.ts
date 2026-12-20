import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StockReconciliationPanel from '@/components/stock/StockReconciliationPanel.vue'
import cs from '@/i18n/cs.json'

const reconcile = vi.hoisted(() => vi.fn())
vi.mock('@/api/stock', () => ({ stockApi: { reconcile } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => false, canWrite: () => false }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatDate: String }))

function render(initialDate?: string) {
  return mount(StockReconciliationPanel, {
    props: { initialDate },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { RouterLink: true, DateInput: { template: '<input @input="$emit(\'update:modelValue\', $event.target.value)" />' } },
    },
  })
}

describe('StockReconciliationPanel', () => {
  beforeEach(() => reconcile.mockReset())

  it('only loads the optional check on demand and does not present method B as a mismatch', async () => {
    reconcile.mockResolvedValue({ method: 'B' })
    const wrapper = render()
    expect(reconcile).not.toHaveBeenCalled()
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain(cs.stock.perpetual.period_b)
    expect(wrapper.find('table').exists()).toBe(false)
  })

  it('lists account details and missing documents without offering unauthorized invoice links', async () => {
    reconcile.mockResolvedValue({
      method: 'A', ok: false, rows: { goods: { account: '132', stock: 4400, book: 4000, difference: 400, accounts: { '132001': 4000 } } },
      pending: { '131': -11000 }, missing: [{ id: 33, doc_number: 'P33' }],
      items: [{ code: '131', entry_date: '2026-03-10', document_no: 'F11', purchase_invoice_id: 11, balance: -11000 }],
    })
    const wrapper = render('2026-12-31')
    await flushPromises()
    expect(reconcile).toHaveBeenCalledWith('2026-12-31')
    expect(wrapper.text()).toContain(cs.stock.perpetual.failed)
    expect(wrapper.text()).toContain('132001')
    expect(wrapper.text()).toContain('-11000')
    expect(wrapper.findAll('router-link-stub')).toHaveLength(1)
    expect(wrapper.text()).toContain('F11')
  })

  it('discards late results for a previous date and keeps a failed check visible', async () => {
    let finish!: (value: unknown) => void
    reconcile.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    const wrapper = render('2026-12-31')
    await wrapper.get('input').setValue('2027-01-01')
    reconcile.mockRejectedValueOnce(new Error('timeout'))
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    finish({ method: 'B' })
    await flushPromises()
    expect(reconcile).toHaveBeenLastCalledWith('2027-01-01')
    expect(wrapper.get('[role="alert"]').text()).toBe(cs.stock.perpetual.load_error)
    expect(wrapper.text()).not.toContain(cs.stock.perpetual.period_b)
  })
})
