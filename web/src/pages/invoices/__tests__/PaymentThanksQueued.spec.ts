import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick, ref } from 'vue'

const mocks = vi.hoisted(() => ({
  list: vi.fn(),
  markPaid: vi.fn(),
  success: vi.fn(),
  warning: vi.fn(),
  defaultQuery: null as Record<string, string> | null,
  apply: null as ((query: Record<string, string>) => void) | null,
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: { listGrouped: mocks.list, markPaid: mocks.markPaid } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: async () => [] } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: async () => [] } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { payment_thanks_enabled: true } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), warning: mocks.warning, success: mocks.success }) }))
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
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => key + (params ? JSON.stringify(params) : '') }),
}))
import InvoiceList from '../InvoiceList.vue'

async function open(query: Record<string, string> = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices', component: { render: () => null } }] })
  await router.push({ path: '/invoices', query })
  const wrapper = mount({ ...InvoiceList, render: () => null }, { global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

type BulkState = {
  groups: unknown[]
  selectedIds: number[]
  bulkMarkPaidRows: { id: number }[] | null
  bulkMarkPaid: () => void
  runBulkMarkPaid: (payload: {
    paidAt: string; sendThanks: boolean; payments: { id: number; eet?: Record<string, string> }[]
  }) => Promise<void>
}

describe('payment thanks queued response', () => {
  afterEach(() => { mocks.markPaid.mockReset(); mocks.success.mockReset(); mocks.warning.mockReset() })

  it('counts queued thanks separately from sent messages', async () => {
    mocks.list.mockResolvedValue({ data: [], meta: { total: 0, pages: 1 } })
    mocks.markPaid.mockResolvedValue({ payment_thanks: { status: 'queued', reason: 'awaiting_commit' } })
    const { wrapper } = await open()
    const vm = wrapper.vm as unknown as BulkState
    vm.groups = [{ invoices: [{ id: 101, status: 'issued', invoice_type: 'invoice', amount_to_pay: 49.99, total_with_vat: 49.99 }] }]
    vm.selectedIds = [101]
    await nextTick()
    vm.bulkMarkPaid()
    const payload = { paidAt: '2026-12-22', sendThanks: true, payments: [{ id: 101 }] }
    await Promise.all([vm.runBulkMarkPaid(payload), vm.runBulkMarkPaid(payload)])
    expect(mocks.markPaid).toHaveBeenCalledTimes(1)
    expect(mocks.success).toHaveBeenCalledWith(expect.stringContaining('invoice.bulk_thanks_queued{"n":1}'))
    expect(mocks.success).toHaveBeenCalledWith(expect.stringContaining('invoice.bulk_thanks_summary{"sent":0,"failed":0}'))
    wrapper.unmount()
  })

  it('hromadné označení nejdřív otevře okno a teprve potvrzení zapíše datum a okolnosti', async () => {
    mocks.list.mockResolvedValue({ data: [], meta: { total: 0, pages: 1 } })
    mocks.markPaid.mockResolvedValueOnce({}).mockRejectedValueOnce({ response: { data: { error: { message: 'Uzamčeno' } } } })
    const { wrapper } = await open()
    const vm = wrapper.vm as unknown as BulkState
    const row = { status: 'issued', invoice_type: 'invoice', amount_to_pay: 100, total_with_vat: 100 }
    vm.groups = [{ invoices: [{ ...row, id: 101, varsymbol: '2601001' }, { ...row, id: 102, varsymbol: '2601002' }, { ...row, id: 103, status: 'paid' }] }]
    vm.selectedIds = [101, 102, 103]
    await nextTick()
    vm.bulkMarkPaid()
    expect(vm.bulkMarkPaidRows?.map(r => r.id)).toEqual([101, 102])
    expect(mocks.markPaid).not.toHaveBeenCalled()

    const eet = { channel: 'cash_on_delivery', contact_context: 'remote' }
    await vm.runBulkMarkPaid({ paidAt: '2026-12-22', sendThanks: false, payments: [{ id: 101, eet }, { id: 102 }] })
    expect(mocks.markPaid.mock.calls).toEqual([[101, '2026-12-22', { eet }], [102, '2026-12-22', {}]])
    expect(vm.bulkMarkPaidRows).toBeNull()
    expect(vm.selectedIds).toEqual([])
    expect(mocks.warning).toHaveBeenCalledWith(expect.stringContaining('2601002: Uzamčeno'))
    wrapper.unmount()
  })
})
