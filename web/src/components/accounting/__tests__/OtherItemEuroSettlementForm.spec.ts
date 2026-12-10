import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import OtherItemEuroSettlementForm from '../OtherItemEuroSettlementForm.vue'
import type { EuroSettlementEvaluation } from '@/utils/otherItemEuroSettlement'

const m = vi.hoisted(() => ({ bankCandidates: vi.fn() }))
vi.mock('@/api/otherItems', () => ({ otherItemsApi: { bankCandidates: m.bankCandidates } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number, currency = 'CZK') => `${v} ${currency}`,
  formatNumber: (v: number) => String(v),
}))

const primary = { itemId: 9, label: 'OP-2099-1', payable: 100, requiresComponents: false, allowsComponents: true }
const second = { type: 'other_item', id: 11, ref: 'OP-2099-2', amount: 30, currency: 'EUR', party: 'Syntetický partner',
  requires_payment_components: false, allows_payment_components: true }

function lastResult(wrapper: ReturnType<typeof mount>): EuroSettlementEvaluation {
  const events = wrapper.emitted('change') as EuroSettlementEvaluation[][]
  return events[events.length - 1][0]
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
  m.bankCandidates.mockReset()
  m.bankCandidates.mockResolvedValue([second, { ...second, id: 9 }, { ...second, id: 12, currency: 'CZK' }])
})
afterEach(() => vi.useRealTimers())

describe('OtherItemEuroSettlementForm', () => {
  it('rozdělí eurový pohyb mezi dvě položky a ukáže, kolik zbývá', async () => {
    const wrapper = mount(OtherItemEuroSettlementForm, { props: { txId: 41, txAmount: -130, txCurrency: 'EUR', primary } })
    expect(lastResult(wrapper)).toMatchObject({ valid: false, unallocatedEur: 30 })

    await wrapper.get('[data-test="eur-settlement-add"]').trigger('click')
    await flushPromises()
    expect(m.bankCandidates).toHaveBeenCalledWith(41, '')
    // Nabízí jen jiné EUR položky, ne tu, která už v rozdělení je, ani korunovou.
    const offered = wrapper.findAll('[data-test="eur-settlement-candidate"]')
    expect(offered).toHaveLength(1)
    await offered[0].trigger('click')

    expect(wrapper.findAll('[data-test="eur-settlement-row"]')).toHaveLength(2)
    expect(wrapper.get('[data-test="eur-settlement-unallocated"]').text()).toContain('0 EUR')
    expect(lastResult(wrapper)).toMatchObject({ valid: true,
      payload: { foreign_amount: 100, items: [{ other_item_id: 11, foreign_amount: 30 }] } })

    await wrapper.get('[data-test="eur-settlement-remove"]').trigger('click')
    expect(wrapper.findAll('[data-test="eur-settlement-row"]')).toHaveLength(1)
    expect(lastResult(wrapper).valid).toBe(false)
  })

  it('u korunového pohybu ukáže kurz banky a chybu řádku nad zbytek položky', async () => {
    const wrapper = mount(OtherItemEuroSettlementForm, { props: { txId: 43, txAmount: -2620, txCurrency: 'CZK', primary } })
    expect(wrapper.get('[data-test="eur-settlement-rate"]').text()).toContain('26.2')
    expect(lastResult(wrapper)).toMatchObject({ valid: true, payload: { foreign_amount: 100 } })
    await wrapper.get('[data-test="foreign_amount"]').setValue(150)
    expect(wrapper.get('[data-test="eur-settlement-row-error"]').text()).toBe('other_items.eur_settlement.amount_over_remaining')
    expect(lastResult(wrapper).valid).toBe(false)
  })

  it('chybu hledání dalších položek ukáže u formuláře', async () => {
    m.bankCandidates.mockRejectedValue({ response: { data: { error: { message: 'Chybí oprávnění.' } } } })
    const wrapper = mount(OtherItemEuroSettlementForm, { props: { txId: 41, txAmount: -130, txCurrency: 'EUR', primary } })
    await wrapper.get('[data-test="eur-settlement-add"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="eur-settlement-search-error"]').text()).toBe('Chybí oprávnění.')
  })
})
