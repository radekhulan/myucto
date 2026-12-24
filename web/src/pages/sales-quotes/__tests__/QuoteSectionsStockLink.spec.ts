import { expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import type { QuoteItem } from '@/api/salesQuotes'

vi.mock('@/api/stock', () => ({ stockApi: {} }))
vi.mock('@/api/priceList', () => ({ priceListApi: {} }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

import StockItemLink from '@/components/stock/StockItemLink.vue'
import QuoteSections from '../QuoteSections.vue'

const item = (id: string, stock_item_id: number | null): QuoteItem => ({
  id, kind: 'material', description: id, quantity: '1', unit: 'ks', unit_price: '100', discount_percent: '0', vat_rate: '21', stock_item_id,
})

it('odeslaná nabídka vede z položky na skladovou kartu', () => {
  const wrapper = shallowMount(QuoteSections, {
    props: {
      modelValue: [{ id: 's1', title: 'Zboží', kind: 'required', markdown: '', items: [item('Hrnek', 7), item('Doprava', null)] }],
      editable: false, images: [], stockEnabled: true, canUsePriceList: false, stockWarehouses: [], vatRates: [], isVatPayer: true,
      clientId: null, currencyId: 1, currency: 'CZK', pricesIncludeVat: false, reverseCharge: false, accepted: false, acceptedSections: [],
    },
    global: { renderStubDefaultSlot: true },
  })
  const links = wrapper.findAllComponents(StockItemLink)
  expect(links.map(link => [link.props('itemId'), link.text()])).toEqual([[7, 'Hrnek'], [null, 'Doprava']])
  wrapper.unmount()
})
