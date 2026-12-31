import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick, ref } from 'vue'

const mocks = vi.hoisted(() => ({
  list: vi.fn(),
  defaultQuery: null as Record<string, string> | null,
  apply: null as ((query: Record<string, string>) => void) | null,
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: { listGrouped: mocks.list } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: async () => [] } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: async () => [] } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => false }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({}) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useYearOptions', () => ({ useYearOptions: () => [] }))
vi.mock('@/composables/useListKeyboard', () => ({ useListKeyboard: () => ({ activeIndex: -1 }) }))
vi.mock('@/composables/useUserPrefs', () => ({ ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined), getPagePrefs: () => ref({}) }))
vi.mock('@/composables/useTablePrefs', () => ({ useTablePrefs: () => ({
  columns: [], sort: ref(null), flag: () => true, isVisible: () => false,
}) }))
vi.mock('@/composables/useSavedFilters', () => ({
  useSavedFilters: (_page: string, opts: { applyQuery: (query: Record<string, string>) => void }) => {
    mocks.apply = opts.applyQuery
    return {
      applyDefaultIfAny: async () => {
        if (!mocks.defaultQuery) return false
        opts.applyQuery(mocks.defaultQuery)
        return true
      },
    }
  },
  savedFilterTone: () => 'neutral',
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

const row = (id: number, extra: Record<string, unknown> = {}) => ({
  id, varsymbol: `2099${id}`, invoice_type: 'invoice', status: 'sent', currency: 'CZK',
  total_without_vat: 1000, total_vat: 210, total_with_vat: 1210, amount_to_pay: 1210,
  issue_date: '2099-01-10', tax_date: '2099-01-10', due_date: '2099-01-24', client_company_name: 'Synthetic', ...extra,
})
const page = (rows: ReturnType<typeof row>[]) => ({
  data: [{ month: '2099-01', count: rows.length, totals_per_currency: [], invoices: rows }], meta: { total: rows.length, pages: 1 },
})

describe('součet vybraných vydaných faktur', () => {
  beforeEach(() => {
    mocks.defaultQuery = null
    mocks.list.mockReset()
  })

  it('sčítá výběr za měnu bez DPH a s DPH, dobropis odečte, storno vynechá a výběr mimo načtené řádky drží', async () => {
    mocks.list.mockResolvedValue(page([
      row(1),
      row(2, { invoice_type: 'credit_note', total_without_vat: 100, total_with_vat: 121 }),
      row(3, { currency: 'EUR', total_without_vat: 50.1, total_with_vat: 60.62 }),
      row(4, { status: 'cancelled' }),
      row(5),
    ]))
    const { wrapper } = await open()
    const vm = wrapper.vm as unknown as { selectedIds: number[]; selectedTotals: unknown; search: string }
    expect(vm.selectedTotals).toEqual([])
    vm.selectedIds = [1, 2, 3, 4]
    await nextTick()
    expect(vm.selectedTotals).toEqual([
      { currency: 'CZK', without_vat: 900, with_vat: 1089 },
      { currency: 'EUR', without_vat: 50.1, with_vat: 60.62 },
    ])
    // Filtr vrátí jiné řádky; vybrané doklady se dál počítají z posledního známého stavu.
    mocks.list.mockResolvedValue(page([row(5)]))
    vm.search = 'jiný'
    await new Promise(resolve => setTimeout(resolve, 350))
    await flushPromises()
    expect(mocks.list).toHaveBeenCalledTimes(2)
    expect(vm.selectedTotals).toEqual([
      { currency: 'CZK', without_vat: 900, with_vat: 1089 },
      { currency: 'EUR', without_vat: 50.1, with_vat: 60.62 },
    ])
    vm.selectedIds = [3]
    await nextTick()
    expect(vm.selectedTotals).toEqual([{ currency: 'EUR', without_vat: 50.1, with_vat: 60.62 }])
    wrapper.unmount()
  })
})
