import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const mocks = vi.hoisted(() => ({ release: vi.fn() }))

vi.mock('@/api/salesOrders', () => ({ salesOrdersApi: { releaseReservation: mocks.release } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: () => 'request failed' }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import SalesOrderReservationRelease from '../SalesOrderReservationRelease.vue'

const line = (over: Record<string, unknown> = {}) => ({
  id: 1, line_uuid: 'line-1', description: 'Zboží', quantity: '5.000',
  qty_reserved: '5.000', qty_consumed: '0.000', qty_released: '1.000', qty_releasable: '4.000', ...over,
})
const order = (over: Record<string, unknown> = {}) => ({
  id: 42, commercial_status: 'confirmed', invoice_id: null, fulfillment_task_id: null, lines: [line()], ...over,
})
const mountIt = (o: unknown) => mount(SalesOrderReservationRelease, {
  props: { order: o as never },
  global: { directives: { 'select-on-focus': {} } },
})

describe('SalesOrderReservationRelease', () => {
  beforeEach(() => { mocks.release.mockReset(); vi.stubGlobal('confirm', vi.fn(() => true)) })

  it('shows reserved, issued and released quantities per line', () => {
    const text = mountIt(order()).text()
    expect(text).toContain('5.000')
    expect(text).toContain('1.000')
    expect(text).toContain('4.000')
  })

  it('releases the entered quantity after confirmation and emits the updated order', async () => {
    const updated = order({ lines: [line({ qty_released: '3.000', qty_releasable: '2.000' })] })
    mocks.release.mockResolvedValue(updated)
    const wrapper = mountIt(order())
    await wrapper.find('input').setValue('2.000')
    await wrapper.find('button').trigger('click')
    await flushPromises()
    expect(mocks.release).toHaveBeenCalledWith(42, 'line-1', '2.000')
    expect(wrapper.emitted('updated')?.[0]).toEqual([updated])
  })

  it('does nothing when the user declines the confirmation', async () => {
    vi.stubGlobal('confirm', vi.fn(() => false))
    const wrapper = mountIt(order())
    await wrapper.find('input').setValue('1')
    await wrapper.find('button').trigger('click')
    expect(mocks.release).not.toHaveBeenCalled()
  })

  it('offers no action when an invoice exists, and hides for non-confirmed orders and set lines', () => {
    expect(mountIt(order({ invoice_id: 7 })).find('button').exists()).toBe(false)
    expect(mountIt(order({ fulfillment_task_id: 3 })).find('button').exists()).toBe(false)
    expect(mountIt(order({ commercial_status: 'draft' })).find('table').exists()).toBe(false)
    expect(mountIt(order({ lines: [line({ qty_reserved: null })] })).find('table').exists()).toBe(false)
  })
})
