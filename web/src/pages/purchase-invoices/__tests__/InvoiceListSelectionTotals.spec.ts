import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick, ref } from 'vue'

const mocks = vi.hoisted(() => ({
  list: vi.fn(),
  defaultQuery: null as Record<string, string> | null,
  apply: null as ((query: Record<string, string>) => void) | null,
}))
vi.mock('@/api/purchaseInvoices', () => ({
  purchaseInvoicesApi: { listGrouped: mocks.list, listImportBatches: async () => [], get: vi.fn() },
}))
vi.mock('@/api/clients', () => ({ clientsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/projects', () => ({ projectsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/accounting', () => ({ accountingApi: {}, postingErrorI18nKey: () => '' }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isClientRole: false, canRead: () => true, canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({}) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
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
      activeId: { value: null },
      filters: { value: [] },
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
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))
import InvoiceList from '../InvoiceList.vue'

async function open(query: Record<string, string> = {}, renderUi = false) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/purchase-invoices', component: { render: () => null } }, { path: '/purchase-invoices/new', component: { render: () => null } }] })
  await router.push({ path: '/purchase-invoices', query })
  const wrapper = mount(renderUi ? InvoiceList : { ...InvoiceList, render: () => null }, { global: {
    plugins: [router],
    directives: { 'column-labels': {} },
    stubs: renderUi ? {
      SavedFiltersMenu: true, ColumnPicker: true, DensityToggle: true,
      TableColorsMenu: true, DocumentListViewMenu: true, SearchableSelect: true, DateInput: true,
      BulkActionBar: true, InvoiceCalendar: true,
    } : {},
  } })
  await flushPromises()
  return { wrapper, router }
}

const row = (id: number, extra: Record<string, unknown> = {}) => ({
  id, varsymbol: `P2099${id}`, vendor_invoice_number: `SYN-${id}`, document_kind: 'invoice', status: 'received', currency: 'CZK',
  total_without_vat: 1000, total_vat: 210, total_with_vat: 1210, amount_to_pay: 1210,
  issue_date: '2099-01-10', due_date: '2099-01-24', vendor_company_name: 'Synthetic', ...extra,
})
const page = (rows: ReturnType<typeof row>[]) => ({
  data: [{ month: '2099-01', count: rows.length, totals_per_currency: [], invoices: rows }], meta: { total: rows.length, pages: 1 },
})

describe('součet vybraných přijatých faktur', () => {
  beforeEach(() => {
    mocks.defaultQuery = null
    mocks.list.mockReset()
  })

  it('sčítá výběr za měnu bez DPH a s DPH včetně záporného dobropisu, a storno vynechá', async () => {
    mocks.list.mockResolvedValue(page([
      row(1),
      row(2, { document_kind: 'credit_note', total_without_vat: -100, total_with_vat: -121 }),
      row(3, { currency: 'EUR', total_without_vat: 10, total_with_vat: 12.1 }),
      row(4, { status: 'cancelled' }),
    ]))
    const { wrapper } = await open()
    const vm = wrapper.vm as unknown as { selectedIds: number[]; selectedTotals: unknown }
    vm.selectedIds = [1, 2, 3, 4]
    await nextTick()
    const expected = [
      { currency: 'CZK', without_vat: 900, with_vat: 1089 },
      { currency: 'EUR', without_vat: 10, with_vat: 12.1 },
    ]
    expect(vm.selectedTotals).toEqual(expected)
    vm.selectedIds = [2]
    await nextTick()
    expect(vm.selectedTotals).toEqual([{ currency: 'CZK', without_vat: -100, with_vat: -121 }])
    wrapper.unmount()
  })
})
