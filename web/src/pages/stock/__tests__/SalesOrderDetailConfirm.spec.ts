import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({ get: vi.fn(), update: vi.fn(), confirm: vi.fn(), toastError: vi.fn() }))

vi.mock('@/api/salesOrders', () => ({ salesOrdersApi: { get: mocks.get, update: mocks.update, confirm: mocks.confirm } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn(async () => ({ data: [] })) } }))
vi.mock('@/api/stock', () => ({ stockApi: { listWarehouses: vi.fn(async () => []), searchItems: vi.fn(async () => []) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: vi.fn(async () => []), vatRates: vi.fn(async () => []) } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: () => 'request failed' }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: mocks.toastError }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: number) => String(value), formatNumber: (value: number) => String(value) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'stock-sales-order-detail', params: { id: '42' } }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import SalesOrderDetail from '../SalesOrderDetail.vue'

const order = (status: string, quantity: string, version: number) => ({
  id: 42, order_number: 'SO-42', client_id: 10, client_name: 'Dealer', commercial_status: status, payment_status: 'unpaid',
  fulfillment_status: 'unfulfilled', allocation_policy: 'all_or_nothing', currency_id: 1, currency_code: 'CZK', prices_include_vat: false,
  exchange_rate: null, reservation_expires_at: null, row_version: version, reservations: [], total_with_vat: '0.00',
  lines: [{ line_uuid: 'u1', description: 'Klíčenka', stock_item_id: 1, warehouse_id: 2, sku_snapshot: 'K', unit: 'ks', quantity, unit_price: '77.530000', discount_percent: '0.0000', vat_rate_id: 4, vat_rate_snapshot: '21.00', product_snapshot: {}, component_snapshot: [] }],
})

async function open() {
  const wrapper = shallowMount(SalesOrderDetail, { global: { directives: { 'select-on-focus': {} } } }) as VueWrapper
  await flushPromises()
  return wrapper
}
async function run(wrapper: VueWrapper, key: string) {
  await (wrapper.findComponent(ActionBar).props('actions') as ActionItem[]).find(action => action.key === key)!.run?.()
  await flushPromises()
}
const quantity = (w: VueWrapper) => w.find('tbody tr input')

describe('SalesOrderDetail confirm', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    mocks.get.mockResolvedValue(order('draft', '2.000', 1))
    mocks.confirm.mockResolvedValue(order('confirmed', '1.000', 3))
  })

  it('saves unsaved changes before it confirms the order', async () => {
    const wrapper = await open()
    await quantity(wrapper).setValue('1')
    mocks.get.mockResolvedValue(order('draft', '1.000', 2))
    await run(wrapper, 'confirm')
    expect(mocks.update).toHaveBeenCalledWith(42, expect.objectContaining({ row_version: 1, lines: [expect.objectContaining({ quantity: '1' })] }))
    expect(mocks.confirm).toHaveBeenCalledWith(42)
    expect(mocks.update.mock.invocationCallOrder[0]!).toBeLessThan(mocks.confirm.mock.invocationCallOrder[0]!)
  })

  it('does not rewrite an untouched draft', async () => {
    await run(await open(), 'confirm')
    expect(mocks.update).not.toHaveBeenCalled()
    expect(mocks.confirm).toHaveBeenCalledWith(42)
  })

  it('does not confirm when the changes cannot be saved, and keeps them in the form', async () => {
    mocks.update.mockRejectedValue(new Error('conflict'))
    const wrapper = await open()
    await quantity(wrapper).setValue('1')
    await run(wrapper, 'confirm')
    expect(mocks.confirm).not.toHaveBeenCalled()
    expect(mocks.toastError).toHaveBeenCalledWith('request failed')
    expect((quantity(wrapper).element as HTMLInputElement).value).toBe('1')
  })

  it('continues from the saved version when the reservation fails', async () => {
    mocks.confirm.mockRejectedValueOnce(new Error('shortage'))
    const wrapper = await open()
    await quantity(wrapper).setValue('1')
    mocks.get.mockResolvedValue(order('draft', '1.000', 2))
    await run(wrapper, 'confirm')
    await run(wrapper, 'save')
    expect(mocks.update).toHaveBeenLastCalledWith(42, expect.objectContaining({ row_version: 2 }))
  })
})
