import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive, ref } from 'vue'

const m = vi.hoisted(() => ({ list: vi.fn(), replace: vi.fn(), route: undefined as any }))
vi.mock('@/api/purchaseOrders', () => ({ purchaseOrdersApi: { list: m.list } }))
vi.mock('@/api/stock', () => ({ stockApi: { listWarehouses: vi.fn().mockResolvedValue([{ id: 3, name: 'Hlavní' }]), getItem: vi.fn().mockResolvedValue({ id: 7, sku: 'A-1' }) } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value, formatMoney: (value: number) => String(value) }))
vi.mock('@/composables/useRowLink', () => ({ useRowLink: () => vi.fn() }))
vi.mock('@/composables/useTablePrefs', () => ({ useTablePrefs: () => ({ densityClass: ref(''), isVisible: () => true }) }))
vi.mock('@/composables/useSavedFilters', () => ({
  useSavedFilters: () => ({ filters: ref([]), activeId: ref(null), applyDefaultIfAny: async () => false }), savedFilterTone: () => 'neutral',
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({ useRoute: () => m.route, useRouter: () => ({ replace: m.replace }), RouterLink: { template: '<a><slot /></a>' } }))

import PurchaseOrderList from '../PurchaseOrderList.vue'

describe('PurchaseOrderList: filtry v adrese', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.replace.mockImplementation(async ({ query }) => { m.route.query = query })
    m.list.mockResolvedValue({ items: [], total: 120, limit: 50, offset: 0 })
  })

  const open = () => mount(PurchaseOrderList, { global: { directives: { 'column-labels': {} }, stubs: {
    FilterBar: { props: ['chips'], template: '<div><i v-for="chip in chips" :key="chip.key" data-test="chip">{{ chip.value }}</i><slot name="primary" /><slot /></div>' },
    SavedFiltersMenu: true, ColumnPicker: true, DensityToggle: true, EmptyState: true, DateInput: true,
  } } })

  it('odkaz Na cestě z karty ukáže jen objednávky s tou kartou', async () => {
    m.route = reactive({ query: { stock_item_id: '7' } as Record<string, string> })
    const wrapper = open()
    await flushPromises()
    expect(m.list).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ stock_item_id: 7 }))
    expect(wrapper.get('[data-test="chip"]').text()).toBe('A-1')
  })

  it('po uzavření poslední otevřené objednávky na stránce se vrátí na předchozí stránku', async () => {
    m.route = reactive({ query: { state: 'open', page: '3' } as Record<string, string> })
    m.list.mockResolvedValue({ items: [], total: 100, limit: 50 })
    const wrapper = open()
    await flushPromises()
    expect(m.list).toHaveBeenLastCalledWith(expect.objectContaining({ open: true, offset: 50 }))
    expect(m.route.query).toEqual({ state: 'open', page: '2' })
    wrapper.unmount()
  })

  it('po návratu z objednávky obnoví filtry i stránku', async () => {
    m.route = reactive({ query: { state: 'open', warehouse_id: '3', page: '2' } as Record<string, string> })
    const wrapper = open()
    await flushPromises()
    expect(m.list).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ open: true, warehouse_id: 3, offset: 50 }))
    await wrapper.get('input[type="search"]').setValue('OBJ')
    await flushPromises()
    expect(m.route.query).toEqual({ state: 'open', warehouse_id: '3', q: 'OBJ' })
  })
})
