import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'

const line = (id: number, stock_item_id: number, counted_qty: string | null = null) => ({
  id, stock_take_id: 7, supplier_id: 1, stock_item_id, expected_qty: '2.000', expected_value: '0', counted_qty,
  surplus_unit_cost: null, item_sku: `S${stock_item_id}`, item_name: `Karta ${stock_item_id}`, item_unit: 'ks', diff_qty: null,
})
const take = (lines: ReturnType<typeof line>[]) => ({ id: 7, warehouse_id: 1, take_date: '2026-09-01', status: 'counting', location_id: null, lines })

const mocks = vi.hoisted(() => ({
  getTake: vi.fn(),
  updateTake: vi.fn(),
  scanItems: vi.fn(),
}))
vi.mock('@/api/stock', () => ({ stockApi: {
  listWarehouses: vi.fn(async () => [{ id: 1, name: 'Hlavní', is_active: true }]),
  listLocations: vi.fn(async () => []),
  getTake: mocks.getTake,
  updateTake: mocks.updateTake,
  scanItems: mocks.scanItems,
} }))
vi.mock('@/api/eshop', () => ({ eshopApi: { listCategories: vi.fn(async () => []) } }))
vi.mock('@/api/catalogJobs', () => ({ catalogJobsApi: {} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: () => false }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value }))
vi.mock('vue-router', () => ({ useRoute: () => ({ params: { id: '7' }, query: {} }), useRouter: () => ({ push: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key}:${JSON.stringify(params)}` : key) }) }))
vi.mock('../stockScan', async (importOriginal) => ({ ...(await importOriginal<typeof import('../stockScan')>()), scanFeedback: vi.fn() }))

import TakeWizard from '../TakeWizard.vue'
import StockScanBar from '@/components/stock/StockScanBar.vue'

const mountOptions = { global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } } }
const counted = (wrapper: { find: (s: string) => { element: Element } }, lineId: number) =>
  (wrapper.find(`[data-scan-line="take-${lineId}"] input`).element as HTMLInputElement).value
const item = (id: number) => ({ id, sku: `S${id}`, name: `Karta ${id}`, unit: 'ks', tracking_mode: 'none', vat_rate_id: null, sale_price_without_vat: null })

describe('inventura se čtečkou', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    Element.prototype.scrollIntoView = vi.fn()
    mocks.getTake.mockReset().mockResolvedValue(take([line(1, 10), line(2, 20, '1')]))
    mocks.updateTake.mockReset()
    mocks.scanItems.mockReset()
  })
  afterEach(() => { vi.useRealTimers() })

  it('přičte skeny k řádku a uloží jednou po klidu', async () => {
    mocks.scanItems.mockImplementation(async (code: string) => [item(code === 'B' ? 20 : 10)])
    mocks.updateTake.mockResolvedValue(take([]))
    const wrapper = shallowMount(TakeWizard, mountOptions)
    try {
      await flushPromises()
      const bar = wrapper.findComponent(StockScanBar)
      bar.vm.$emit('scan', 'A')
      bar.vm.$emit('scan', '3*A')
      bar.vm.$emit('scan', 'B')
      await flushPromises()
      expect(counted(wrapper, 1)).toBe('4')
      expect(counted(wrapper, 2)).toBe('2')
      expect(wrapper.find('[data-scan-line="take-2"]').classes()).toContain('bg-success-50/70')
      expect(mocks.updateTake).not.toHaveBeenCalled()
      await vi.advanceTimersByTimeAsync(1600)
      expect(mocks.updateTake).toHaveBeenCalledExactlyOnceWith(7, [
        { id: 1, counted_qty: '4', surplus_unit_cost: null },
        { id: 2, counted_qty: '2', surplus_unit_cost: null },
      ])
    } finally { wrapper.unmount() }
  })

  it('kartu mimo inventuru přidá a nastaví jí naskenovaný počet', async () => {
    mocks.scanItems.mockResolvedValue([item(30)])
    mocks.updateTake.mockResolvedValueOnce(take([line(1, 10), line(2, 20, '1'), line(3, 30)]))
    const wrapper = shallowMount(TakeWizard, mountOptions)
    try {
      await flushPromises()
      wrapper.findComponent(StockScanBar).vm.$emit('scan', '2*C')
      await flushPromises()
      expect(mocks.updateTake).toHaveBeenCalledWith(7, expect.any(Array), [30])
      expect(counted(wrapper, 3)).toBe('2')
    } finally { wrapper.unmount() }
  })

  it('neznámý kód ohlásí a nic neuloží', async () => {
    mocks.scanItems.mockResolvedValue([])
    const wrapper = shallowMount(TakeWizard, mountOptions)
    try {
      await flushPromises()
      const bar = wrapper.findComponent(StockScanBar)
      bar.vm.$emit('scan', 'X')
      await flushPromises()
      expect(bar.props('status')).toEqual({ ok: false, text: 'stock.scan.not_found:{"code":"X"}' })
      await vi.advanceTimersByTimeAsync(1600)
      expect(mocks.updateTake).not.toHaveBeenCalled()
    } finally { wrapper.unmount() }
  })
})
