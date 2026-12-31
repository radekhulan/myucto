import { describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref } from 'vue'

// Interní poznámka (#389): volitelný sloupec seznamu jen se zapnutou volbou firmy,
// výchozí skrytý; na kartě telefonu hodnota z listového API.

const mocks = vi.hoisted(() => ({
  columns: [] as Array<{ key: string; defaultHidden?: boolean; available?: () => boolean }>,
  visible: new Set<string>(),
  enabled: false,
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: { listGrouped: async () => ({ data: [], meta: { total: 0, pages: 1 } }) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: async () => [] } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: async () => [] } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { invoice_internal_note_enabled: mocks.enabled } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useYearOptions', () => ({ useYearOptions: () => [] }))
vi.mock('@/composables/useListKeyboard', () => ({ useListKeyboard: () => ({ activeIndex: -1 }) }))
vi.mock('@/composables/useUserPrefs', () => ({ ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined), getPagePrefs: () => ref({}) }))
vi.mock('@/composables/useTablePrefs', () => ({ useTablePrefs: (_page: string, columns: Array<{ key: string; defaultHidden?: boolean }>) => {
  mocks.columns = columns
  return { columns, sort: ref(null), flag: () => true, isVisible: (key: string) => mocks.visible.has(key), orderedColumns: ref(columns) }
} }))
vi.mock('@/composables/useSavedFilters', () => ({
  useSavedFilters: () => ({ applyDefaultIfAny: async () => false }),
  savedFilterTone: () => 'neutral',
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))
import InvoiceList from '../InvoiceList.vue'

async function open() {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices', component: { render: () => null } }] })
  await router.push('/invoices')
  const wrapper = mount({ ...InvoiceList, render: () => null }, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

describe('InvoiceList — sloupec interní poznámky', () => {
  it('bez zapnuté volby sloupec nenabízí', async () => {
    mocks.enabled = false
    const wrapper = await open()
    const column = mocks.columns.find(c => c.key === 'internal_note')
    expect(column?.defaultHidden).toBe(true)
    expect(column?.available?.()).toBe(false)
    wrapper.unmount()
  })

  it('se zapnutou volbou ho nabídne a na kartě ukáže poznámku', async () => {
    mocks.enabled = true
    mocks.visible = new Set(['internal_note'])
    const wrapper = await open()
    expect(mocks.columns.find(c => c.key === 'internal_note')?.available?.()).toBe(true)
    const vm = wrapper.vm as unknown as { mobileExtraFields: (inv: Record<string, unknown>) => Array<{ key: string; value: string }> }
    expect(vm.mobileExtraFields({ internal_note: 'Platí přes leasing', currency: 'CZK' }).find(f => f.key === 'internal_note')?.value).toBe('Platí přes leasing')
    expect(vm.mobileExtraFields({ internal_note: null, currency: 'CZK' }).find(f => f.key === 'internal_note')?.value).toBe('—')
    mocks.visible = new Set()
    wrapper.unmount()
  })
})
