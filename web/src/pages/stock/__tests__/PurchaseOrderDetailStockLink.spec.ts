import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'

const line = {
  id: 1, stock_item_id: 7, sku: 'HR-1', item_name: 'Hrnek', vendor_sku: null, description: 'Hrnek od dodavatele', unit: 'ks',
  qty_ordered: '2.000', unit_price: '100.0000', vat_rate_id: 4, expected_date: null, note: null, qty_confirmed: null,
  qty_received: '0.000', qty_effective: '2.000', qty_remaining: '2.000', has_over_delivery: false,
}
const order = {
  id: 42, supplier_id: 1, vendor_id: 3, order_number: 'OBJ-1', vendor_reference: null, order_date: '2026-12-01', expected_date: null,
  warehouse_id: 2, currency_id: 1, exchange_rate: null, state: 'sent', total_without_vat: '200.00', total_with_vat: '242.00',
  note: null, internal_note: null, lines: [line], invoice_links: [], receipts: [], suggested_receipts: [],
}

vi.mock('@/api/purchaseOrders', () => ({ purchaseOrdersApi: new Proxy({}, { get: (_t, key) => vi.fn(async () => (key === 'get' ? order : [])) }) }))
vi.mock('@/api/stock', () => ({ stockApi: { listWarehouses: vi.fn(async () => []) } }))
vi.mock('@/api/client', () => ({ api: { get: vi.fn(async () => ({ data: {} })) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: vi.fn(async () => [{ id: 1, code: 'CZK' }]), vatRates: vi.fn(async () => []), units: vi.fn(async () => []) } }))
vi.mock('@/composables/usePurchaseApprovalCount', () => ({ usePurchaseApprovalCount: () => ({ procurementEnabled: { value: false } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ hasCommercialFeatures: true, canRead: () => true, canWrite: () => true, user: { id: 1 } }) }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'stock-purchase-order-detail', params: { id: '42' }, query: {} }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

import StockItemLink from '@/components/stock/StockItemLink.vue'
import PurchaseOrderDetail from '../PurchaseOrderDetail.vue'

afterEach(() => { order.state = 'sent' })

it('odeslaná objednávka dodavateli vede z řádku na skladovou kartu', async () => {
  const wrapper = shallowMount(PurchaseOrderDetail, { global: { renderStubDefaultSlot: true } })
  await flushPromises()
  const links = wrapper.findAllComponents(StockItemLink)
  expect(links.map(link => [link.props('itemId'), link.text()])).toEqual([[7, 'HR-1 - Hrnek']])
  wrapper.unmount()
})

it('rozepsaná objednávka otevře kartu v nové záložce, ať se neztratí řádky', async () => {
  order.state = 'draft'
  const wrapper = shallowMount(PurchaseOrderDetail, { global: { renderStubDefaultSlot: true } })
  await flushPromises()
  const links = wrapper.findAllComponents(StockItemLink)
  expect(links.map(link => [link.props('itemId'), link.props('newTab')])).toEqual([[7, true]])
  wrapper.unmount()
})
