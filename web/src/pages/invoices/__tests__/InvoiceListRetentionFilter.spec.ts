import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref } from 'vue'

const mocks = vi.hoisted(() => ({
  list: vi.fn(),
  tagsEnabled: true,
  apply: null as ((query: Record<string, string>) => void) | null,
  getQuery: null as (() => Record<string, string>) | null,
}))
vi.mock('@/api/invoices', async original => {
  const actual = await original<typeof import('@/api/invoices')>()
  return { ...actual, invoicesApi: { ...actual.invoicesApi, listGrouped: mocks.list } }
})
vi.mock('@/api/entityTags', async original => ({
  ...await original<typeof import('@/api/entityTags')>(),
  tagsById: async () => [{ id: 23, name: 'Hosting' }, { id: 42, name: 'Servis' }],
}))
vi.mock('@/api/clients', () => ({ clientsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: async () => [] } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: async () => [] } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { tags_enabled: mocks.tagsEnabled } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useYearOptions', () => ({ useYearOptions: () => [] }))
vi.mock('@/composables/useListKeyboard', () => ({ useListKeyboard: () => ({ activeIndex: -1 }) }))
vi.mock('@/composables/useUserPrefs', () => ({ ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined), getPagePrefs: () => ref({}) }))
vi.mock('@/composables/useTablePrefs', () => ({ useTablePrefs: () => ({
  columns: [], sort: ref(null), flag: () => true, isVisible: () => false,
}) }))
vi.mock('@/composables/useSavedFilters', () => ({
  useSavedFilters: (_page: string, opts: { getQuery: () => Record<string, string>, applyQuery: (query: Record<string, string>) => void }) => {
    mocks.apply = opts.applyQuery
    mocks.getQuery = opts.getQuery
    return { applyDefaultIfAny: async () => false }
  },
  savedFilterTone: () => 'neutral',
}))
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({
    enabled: { value: true }, load: () => Promise.resolve(),
    valueById: { value: new Map([[5, { id: 5, type_id: 1 }]]) },
    typeById: { value: new Map([[1, { id: 1, name: 'Projekt' }]]) },
    valueLabel: (id: number) => (id === 5 ? 'P5 – Projekt pět' : `#${id}`),
  }),
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))
import InvoiceList from '../InvoiceList.vue'

async function open(query: Record<string, string> = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices', component: { render: () => null } }] })
  await router.push({ path: '/invoices', query })
  const wrapper = mount({ ...InvoiceList, render: () => null }, { global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

type Vm = {
  retentionOpenOnly: boolean
  activeFilterCount: number
  filterChips: { key: string, label?: string, value: string }[]
  clearFilter: (key: string) => void
  invoiceBookUrl: (format: 'pdf' | 'xlsx') => string
}

// Filtr „Otevřené pozastávky" se chová jako sousední „Po splatnosti": URL, chip, kniha i uložený filtr.
describe('vydané faktury – filtr otevřených pozastávek', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    mocks.tagsEnabled = true
    mocks.list.mockReset().mockResolvedValue({ data: [], meta: { total: 0, pages: 1 } })
  })
  afterEach(() => { vi.useRealTimers() })

  it('převezme filtr z URL, pošle ho seznamu i knize a ukáže chip', async () => {
    const { wrapper } = await open({ retention: 'open' })
    const vm = wrapper.vm as unknown as Vm
    expect(vm.retentionOpenOnly).toBe(true)
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ retention: 'open', year: undefined }))
    expect(vm.activeFilterCount).toBe(1)
    expect(vm.filterChips.find(c => c.key === 'retention')?.value).toBe('invoice.retention.filter_open')
    expect(mocks.getQuery!()).toEqual({ retention: 'open' })
    expect(new URL(vm.invoiceBookUrl('pdf'), 'https://x.test').searchParams.get('filter[retention]')).toBe('open')
    wrapper.unmount()
  })

  it('zapnutí zapíše URL a smazání chipu filtr zruší', async () => {
    const { wrapper, router } = await open()
    const vm = wrapper.vm as unknown as Vm
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ retention: undefined }))
    vm.retentionOpenOnly = true
    await flushPromises()
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ retention: 'open' }))
    expect(router.currentRoute.value.query.retention).toBe('open')
    vm.clearFilter('retention')
    await flushPromises()
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ retention: undefined }))
    expect(router.currentRoute.value.query.retention).toBeUndefined()
    wrapper.unmount()
  })
})
