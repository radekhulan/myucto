import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({
  searchItems: vi.fn(),
  quoteItems: vi.fn(),
  currencies: vi.fn(),
  listClients: vi.fn(),
  get: vi.fn(),
  update: vi.fn(),
  create: vi.fn(),
}))

vi.mock('@/api/salesOrders', () => ({
  salesOrdersApi: {
    get: mocks.get,
    update: mocks.update,
    create: mocks.create,
    confirm: vi.fn(),
    cancel: vi.fn(),
    invoice: vi.fn(),
    payment: vi.fn(),
  },
}))
vi.mock('@/api/clients', () => ({ clientsApi: { list: mocks.listClients } }))
vi.mock('@/api/stock', () => ({ stockApi: { listWarehouses: vi.fn(async () => []), searchItems: mocks.searchItems, quoteItems: mocks.quoteItems } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: mocks.currencies, vatRates: vi.fn(async () => [{ id: 4, rate_percent: 21 }]) } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: () => 'request failed' }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: number) => String(value), formatNumber: (value: number) => String(value) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ name: 'stock-sales-order-detail', params: { id: '42' } }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import SalesOrderDetail from '../SalesOrderDetail.vue'

const order = {
  id: 42, order_number: 'SO-42', client_id: 10, client_name: 'Odběratel mimo první výsledky',
  commercial_status: 'draft', payment_status: 'unpaid', fulfillment_status: 'unfulfilled', allocation_policy: 'all_or_nothing',
  currency_id: 1, prices_include_vat: false, exchange_rate: null, reservation_expires_at: null, row_version: 1, reservations: [],
  lines: [{ line_uuid: 'u1', description: 'Uložené zboží', stock_item_id: 501, warehouse_id: 2, sku_snapshot: 'SKU-501', unit: 'ks', quantity: '1.000', unit_price: '10.000000', discount_percent: '0.00', vat_rate_id: 4, product_snapshot: {}, component_snapshot: [] }],
}

type Select = { props: (key: string) => unknown; vm: { $emit: (event: string, ...args: unknown[]) => void } }
const selects = (w: VueWrapper) => w.findAllComponents(SearchableSelect) as unknown as Select[]

describe('SalesOrderDetail pickers', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.get.mockResolvedValue(order)
    mocks.listClients.mockResolvedValue({ data: [] })
    mocks.searchItems.mockResolvedValue([])
    mocks.currencies.mockResolvedValue([{ id: 1, code: 'CZK' }, { id: 2, code: 'EUR' }])
    mocks.quoteItems.mockResolvedValue({ lines: [{ key: 'l', unit_price: '100.000000' }] })
  })

  it('shows the saved customer and item without any search result', async () => {
    const wrapper = shallowMount(SalesOrderDetail) as VueWrapper
    await flushPromises()
    const [customer, item] = selects(wrapper)
    expect(customer!.props('selectedOption')).toEqual({ value: 10, label: 'Odběratel mimo první výsledky' })
    expect(item!.props('selectedOption')).toEqual({ value: 501, label: 'SKU-501 - Uložené zboží' })
    expect(mocks.searchItems).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps the picked customer label after a further search', async () => {
    mocks.get.mockResolvedValue({ ...order, client_id: 10, client_name: 'Odběratel mimo první výsledky' })
    mocks.listClients.mockResolvedValueOnce({ data: [{ id: 99, company_name: 'Nový odběratel' }] }).mockResolvedValueOnce({ data: [{ id: 5, company_name: 'Jiný' }] })
    const wrapper = shallowMount(SalesOrderDetail) as VueWrapper
    await flushPromises()
    const customer = selects(wrapper)[0]!
    customer.vm.$emit('search', 'nov')
    await flushPromises()
    customer.vm.$emit('update:modelValue', 99)
    customer.vm.$emit('search', 'jin')
    await flushPromises()
    expect(selects(wrapper)[0]!.props('selectedOption')).toEqual({ value: 99, label: 'Nový odběratel' })
    wrapper.unmount()
  })

  it('searches customers and items remotely and fills the line from the picked item', async () => {
    mocks.listClients.mockResolvedValue({ data: [{ id: 99, company_name: 'Nový odběratel', ic: '123' }] })
    mocks.searchItems.mockResolvedValue([{ id: 777, sku: 'NEW', name: 'Nové zboží', unit: 'm', vat_rate_id: 5 }])
    const wrapper = shallowMount(SalesOrderDetail) as VueWrapper
    await flushPromises()
    const [customer, item] = selects(wrapper)

    customer!.vm.$emit('search', 'nov')
    await flushPromises()
    expect(mocks.listClients).toHaveBeenLastCalledWith({ q: 'nov', role: 'customers', per_page: 30 })
    expect(selects(wrapper)[0]!.props('options')).toEqual([{ value: 99, label: 'Nový odběratel', secondary: '123' }])

    item!.vm.$emit('search', 'new')
    await flushPromises()
    expect(mocks.searchItems).toHaveBeenLastCalledWith('new', 30, 2)
    item!.vm.$emit('update:modelValue', 777)
    await flushPromises()
    const line = selects(wrapper)[1]!
    expect(line.props('modelValue')).toBe(777)
    expect(line.props('selectedOption')).toEqual({ value: 777, label: 'NEW - Nové zboží' })
    wrapper.unmount()
  })

  async function pick(order_: Record<string, unknown>, found: Record<string, unknown>) {
    mocks.get.mockResolvedValue(order_)
    mocks.searchItems.mockResolvedValue([{ id: 777, sku: 'NEW', name: 'Nové zboží', unit: 'ks', vat_rate_id: 5, sale_price_without_vat: '80.000000', effective_price: '90.000000', ...found }])
    const wrapper = shallowMount(SalesOrderDetail) as VueWrapper
    await flushPromises()
    const item = selects(wrapper)[1]!
    item.vm.$emit('search', 'new')
    await flushPromises()
    item.vm.$emit('update:modelValue', 777)
    await flushPromises()
    return wrapper
  }
  const linePrice = (w: VueWrapper) => (w.vm as unknown as { lines: { unit_price: string }[] }).lines[0]!.unit_price

  it('shows the stock state badge in the item options', async () => {
    const wrapper = await pick(order, { qty: '3', is_stocked: true })
    expect(selects(wrapper)[1]!.props('options')).toEqual([expect.objectContaining({ badge: 'stock.availability.in_stock', badgeTone: 'neutral' })])
    wrapper.unmount()
  })

  it('prices the picked item for the customer, net and gross', async () => {
    let wrapper = await pick(order, {})
    expect(mocks.quoteItems).toHaveBeenCalledWith(expect.objectContaining({ client_id: 10, currency: 'CZK' }))
    expect(linePrice(wrapper)).toBe('100.000000')
    wrapper.unmount()
    wrapper = await pick({ ...order, prices_include_vat: true }, {})
    expect(linePrice(wrapper)).toBe('121.000000')
    wrapper.unmount()
  })

  it('falls back to the effective price when the quote has no price', async () => {
    mocks.quoteItems.mockResolvedValue({ lines: [{ key: 'l', unit_price: null }] })
    const wrapper = await pick(order, {})
    expect(linePrice(wrapper)).toBe('90.000000')
    wrapper.unmount()
  })

  it('keeps the price untouched in a foreign currency without a quote', async () => {
    mocks.quoteItems.mockResolvedValue({ lines: [{ key: 'l', unit_price: null }] })
    const wrapper = await pick({ ...order, currency_id: 2 }, {})
    expect(mocks.quoteItems).toHaveBeenCalledWith(expect.objectContaining({ currency: 'EUR', convert_from_czk: true }))
    expect(linePrice(wrapper)).toBe('10.000000')
    wrapper.unmount()
  })
})
