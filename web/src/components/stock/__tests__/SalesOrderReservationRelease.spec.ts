import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({ release: vi.fn(), canWrite: vi.fn(() => true) }))

vi.mock('@/api/salesOrders', () => ({ salesOrdersApi: { releaseReservation: mocks.release } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: () => 'request failed' }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: mocks.canWrite }) }))
vi.mock('vue-i18n', async importOriginal => ({ ...(await importOriginal<typeof import('vue-i18n')>()), useI18n: () => ({ t: (key: string) => key }) }))

import SalesOrderReservationRelease from '../SalesOrderReservationRelease.vue'

const line = (over: Record<string, unknown> = {}) => ({
  id: 1, line_uuid: 'line-1', description: 'Zboží', quantity: '5.000',
  qty_reserved: '5.000', qty_consumed: '0.000', qty_released: '1.500', qty_releasable: '3.500', ...over,
})
const order = (over: Record<string, unknown> = {}) => ({
  id: 42, commercial_status: 'confirmed', invoice_id: null, fulfillment_task_id: null, fulfillment_task_status: null, lines: [line()], ...over,
})
const mountIt = (o: unknown) => mount(SalesOrderReservationRelease, {
  props: { order: o as never },
  global: { directives: { 'select-on-focus': {} } },
})

describe('SalesOrderReservationRelease', () => {
  beforeEach(() => {
    mocks.release.mockReset()
    mocks.canWrite.mockReset()
    mocks.canWrite.mockReturnValue(true)
    vi.stubGlobal('confirm', vi.fn(() => true))
  })

  it('shows formatted reserved, issued and released quantities per line', () => {
    const text = mountIt(order()).text()
    expect(text).not.toContain('5.000')
    expect(text).toMatch(/1[,.]5/)
    expect(text).toMatch(/3[,.]5/)
  })

  it('shows the line amount without the released quantity', () => {
    const priced = line({ unit_price: '100.000000', discount_percent: '0', vat_rate_snapshot: '21.00', total_without_vat: '500.00', total_with_vat: '605.00' })
    expect(mountIt(order({ currency_code: 'CZK', prices_include_vat: false, lines: [priced] })).text()).toMatch(/350[,.]00/)
    expect(mountIt(order({ currency_code: 'CZK', prices_include_vat: true, lines: [{ ...priced, qty_released: '0.000' }] })).text()).toMatch(/605[,.]00/)
  })

  it('releases the entered quantity after confirmation and emits the updated order', async () => {
    const updated = order({ lines: [line({ qty_released: '3.500', qty_releasable: '1.500' })] })
    mocks.release.mockResolvedValue(updated)
    const wrapper = mountIt(order())
    await wrapper.find('input').setValue('2.000')
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(mocks.release).toHaveBeenCalledWith(42, 'line-1', '2.000')
    expect(wrapper.emitted('updated')?.[0]).toEqual([updated])
  })

  it('accepts a decimal comma and rejects more than three decimals', async () => {
    mocks.release.mockResolvedValue(order())
    const wrapper = mountIt(order())
    await wrapper.find('input').setValue('1,2345')
    expect(wrapper.find('button').attributes('disabled')).toBeDefined()
    await wrapper.find('input').setValue('1,5')
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(mocks.release).toHaveBeenCalledWith(42, 'line-1', '1.500')
  })

  it('does nothing when the user declines the confirmation', async () => {
    vi.stubGlobal('confirm', vi.fn(() => false))
    const wrapper = mountIt(order())
    await wrapper.find('input').setValue('1')
    await wrapper.find('button').trigger('click')
    expect(mocks.release).not.toHaveBeenCalled()
  })

  it('offers no action when an invoice or an active picking task exists, and hides for non-confirmed orders and set lines', () => {
    expect(mountIt(order({ invoice_id: 7 })).find('button').exists()).toBe(false)
    expect(mountIt(order({ fulfillment_task_id: 3, fulfillment_task_status: 'picking' })).find('button').exists()).toBe(false)
    expect(mountIt(order({ commercial_status: 'draft' })).find('table').exists()).toBe(false)
    expect(mountIt(order({ lines: [line({ qty_reserved: null })] })).find('table').exists()).toBe(false)
  })

  it('allows release when the picking task was cancelled, like the server', () => {
    const wrapper = mountIt(order({ fulfillment_task_id: 3, fulfillment_task_status: 'cancelled' }))
    expect(wrapper.find('button').exists()).toBe(true)
    expect(wrapper.text()).toContain('sales_orders.release_hint')
  })

  it('is hidden without the stock.orders.write permission', () => {
    mocks.canWrite.mockReturnValue(false)
    expect(mountIt(order()).find('section').exists()).toBe(false)
    expect(mocks.canWrite).toHaveBeenCalledWith('stock.orders.write')
  })
})
