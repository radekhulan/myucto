import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ replenishment: vi.fn(), exportUrl: vi.fn() }))
vi.mock('@/api/purchaseOrders', () => ({ purchaseOrdersApi: { replenishment: m.replenishment } }))
vi.mock('@/api/stock', () => ({
  stockApi: { listWarehouses: vi.fn().mockResolvedValue([{ id: 3, name: 'Hlavní' }]), reportExportUrl: m.exportUrl },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: number) => String(value) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))

import Replenishment from '../Replenishment.vue'

const row = {
  stock_item_id: 7, sku: 'A-1', name: 'Filtr', unit: 'ks', on_hand: '1', reserved: '0', in_transit: '0', min_qty: '5',
  suggested_qty: '4', preferred_vendor: null,
}
const open = async () => {
  const wrapper = mount(Replenishment, { global: { stubs: {
    FilterBar: { template: '<div><slot /></div>' }, EmptyState: true, RouterLink: { template: '<a><slot /></a>' },
    ActionBar: { props: ['actions'], template: '<div><a v-for="a in actions" :key="a.key" :data-key="a.key" :data-disabled="a.disabled" :href="a.href">{{ a.label }}</a></div>' },
  } } })
  await flushPromises()
  return wrapper
}

describe('Doplnění zásob: export do Excelu', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.exportUrl.mockImplementation((name, format, filters) => `${name}.${format}?${JSON.stringify(filters)}`)
  })

  it('stáhne návrh se stejnými filtry, jaké jsou na obrazovce, i pro karty bez dodavatele', async () => {
    m.replenishment.mockResolvedValue({ items: [row], total: 1 })
    const wrapper = await open()
    await wrapper.get('select').setValue('3')
    await wrapper.get('input[type="checkbox"]').setValue(true)
    await wrapper.get('input[type="number"]').setValue('1.5')

    const link = wrapper.get('[data-key="export"]').attributes()
    expect(link.href).toBe('replenishment.xlsx?{"warehouse_id":3,"below_min":true,"coefficient":1.5}')
    expect(link['data-disabled']).toBe('false')
  })

  it('bez návrhu není co stahovat', async () => {
    m.replenishment.mockResolvedValue({ items: [], total: 0 })
    const wrapper = await open()
    expect(wrapper.get('[data-key="export"]').attributes('data-disabled')).toBe('true')
  })
})
