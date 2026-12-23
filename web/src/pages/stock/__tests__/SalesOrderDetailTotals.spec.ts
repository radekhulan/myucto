import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('@/api/salesOrders', () => ({ salesOrdersApi: { get: mocks.get } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn(async () => ({ data: [] })) } }))
vi.mock('@/api/stock', () => ({ stockApi: { listWarehouses: vi.fn(async () => []), searchItems: vi.fn(async () => []) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: vi.fn(async () => [{ id: 1, code: 'CZK' }]), vatRates: vi.fn(async () => [{ id: 4, rate_percent: 21 }]) } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: () => 'request failed' }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: number, code: string) => `${value.toFixed(2)} ${code}`, formatNumber: (value: number) => String(value) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'stock-sales-order-detail', params: { id: '42' } }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import SalesOrderReservationRelease from '@/components/stock/SalesOrderReservationRelease.vue'
import StockItemLink from '@/components/stock/StockItemLink.vue'
import SalesOrderDetail from '../SalesOrderDetail.vue'

const line = (uuid: string, quantity: string, price: string, net: string, vat: string, gross: string, released: string | null) => ({
  line_uuid: uuid, description: uuid, stock_item_id: 1, warehouse_id: 2, sku_snapshot: uuid, unit: 'ks',
  quantity, unit_price: price, discount_percent: '0.0000', vat_rate_id: 4, vat_rate_snapshot: '21.00',
  total_without_vat: net, total_vat: vat, total_with_vat: gross, qty_released: released, product_snapshot: {}, component_snapshot: [],
})
const order = (status: string, keyring: string, hoodie: string) => ({
  id: 42, order_number: '003', client_id: 10, client_name: 'Dealer', commercial_status: status, payment_status: 'unpaid',
  fulfillment_status: 'reserved', allocation_policy: 'all_or_nothing', currency_id: 1, currency_code: 'CZK', prices_include_vat: false,
  exchange_rate: null, reservation_expires_at: null, row_version: 1, reservations: [],
  total_without_vat: '2078.07', total_vat: '436.40', total_with_vat: '2514.47',
  lines: [
    line('keyring', '2.000', '77.530000', '155.06', '32.56', '187.62', keyring),
    line('shirt', '1.000', '446.080000', '446.08', '93.68', '539.76', '0.000'),
    line('hoodie', '1.000', '1476.930000', '1476.93', '310.16', '1787.09', hoodie),
  ],
})

async function open(data: unknown) {
  mocks.get.mockResolvedValue(data)
  const wrapper = shallowMount(SalesOrderDetail, { global: { directives: { 'select-on-focus': {} } } }) as VueWrapper
  await flushPromises()
  return wrapper
}
const total = (w: VueWrapper) => w.find('[data-test="order-total"]').text()
const rows = (w: VueWrapper) => w.findAll('[data-test="line-total"]').map(cell => cell.text())

describe('SalesOrderDetail stock card links', () => {
  it('links the lines of a confirmed order to their stock cards, a draft opens them in a new tab next to the pickers', async () => {
    const confirmed = await open(order('confirmed', '0.000', '0.000'))
    expect(confirmed.findAllComponents(StockItemLink).map(link => link.props('itemId'))).toEqual([1, 1, 1])
    const draft = await open(order('draft', '0.000', '0.000'))
    expect(confirmed.findComponent(StockItemLink).props('newTab')).toBe(false)
    expect(draft.findAllComponents(StockItemLink).map(link => link.props('newTab'))).toEqual([true, true, true])
  })
})

describe('SalesOrderDetail totals', () => {
  beforeEach(() => vi.clearAllMocks())

  it('leaves released pieces out of the line totals and the order total, like the PDF', async () => {
    const wrapper = await open(order('confirmed', '1.000', '1.000'))
    expect(rows(wrapper)).toEqual(['155.06 CZK77.53 CZK', '446.08 CZK', '1476.93 CZK0.00 CZK'])
    expect(wrapper.findAll('[data-test="line-total"] s').map(s => s.text())).toEqual(['155.06 CZK', '1476.93 CZK'])
    expect(total(wrapper)).toContain('523.61 CZK')
    expect(total(wrapper)).toContain('633.57 CZK')
  })

  it('updates the total right after a release', async () => {
    const wrapper = await open(order('confirmed', '0.000', '0.000'))
    expect(total(wrapper)).toContain('2514.47 CZK')
    wrapper.findComponent(SalesOrderReservationRelease).vm.$emit('updated', order('confirmed', '1.000', '0.000'))
    await flushPromises()
    expect(total(wrapper)).toContain('2420.66 CZK')
  })

  it('keeps the original total of a cancelled order, whose whole reservation was released', async () => {
    const wrapper = await open(order('cancelled', '2.000', '1.000'))
    expect(total(wrapper)).toContain('2514.47 CZK')
    expect(wrapper.find('[data-test="line-total"] s').exists()).toBe(false)
  })

  it('recalculates a draft while editing, before it is saved', async () => {
    const draft = order('draft', '0.000', '0.000')
    const wrapper = await open({ ...draft, lines: draft.lines.map(l => ({ ...l, qty_released: null })) })
    expect(total(wrapper)).toContain('2514.47 CZK')
    await wrapper.find('tbody tr input').setValue('1')
    expect(rows(wrapper)[0]).toBe('77.53 CZK')
    expect(total(wrapper)).toContain('2420.66 CZK')
    await wrapper.findAll('tbody tr')[2]!.find('button').trigger('click')
    expect(total(wrapper)).toContain('633.57 CZK')
  })
})
