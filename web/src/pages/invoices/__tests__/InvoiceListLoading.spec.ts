import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { nextTick, ref } from 'vue'

const mocks = vi.hoisted(() => ({
  list: vi.fn(),
  issue: vi.fn(),
  defaultQuery: null as Record<string, string> | null,
  apply: null as ((query: Record<string, string>) => void) | null,
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: { listGrouped: mocks.list, issue: mocks.issue } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: async () => ({ data: [] }) } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: async () => [] } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: async () => [] } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => false }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({}) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn(), warning: vi.fn() }) }))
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

describe('invoice list loading', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    mocks.defaultQuery = null
    mocks.list.mockReset().mockResolvedValue({ data: [], meta: { total: 0, pages: 1 } })
  })
  afterEach(() => { vi.useRealTimers() })

  it('requires explicit consent before issuing any rows in a batch with a zero invoice', async () => {
    const { wrapper } = await open()
    const prompt = vi.spyOn(window, 'confirm')
    try {
      const vm = wrapper.vm as unknown as {
        groups: { invoices: Record<string, unknown>[] }[]
        selectedIds: number[]
        bulkIssue(): Promise<void>
        rowStatus(row: Record<string, unknown>): string
      }
      vm.groups = [{ invoices: [
        { id: 1, status: 'draft', invoice_type: 'invoice', amount_to_pay: 100 },
        { id: 2, status: 'draft', invoice_type: 'invoice', amount_to_pay: 0, is_zero_invoice: true },
        { id: 3, status: 'draft', invoice_type: 'invoice', amount_to_pay: 0, parent_invoice_id: 7, is_zero_invoice: false },
      ] }]
      vm.selectedIds = [1, 2, 3]
      prompt.mockReturnValueOnce(true).mockReturnValueOnce(false)
      await vm.bulkIssue()
      expect(prompt).toHaveBeenLastCalledWith(expect.stringContaining('zeroInvoice.confirm_bulk'))
      expect(mocks.issue).not.toHaveBeenCalled()
      prompt.mockReturnValue(true)
      await vm.bulkIssue()
      expect(mocks.issue.mock.calls).toEqual([[1], [2, { confirm_zero_invoice: true }], [3]])
      expect(vm.rowStatus({ status: 'paid', nothing_to_pay: true })).toBe('no_payment')
      expect(vm.rowStatus({ status: 'paid', nothing_to_pay: false, payment_status: 'overpaid' })).toBe('overpaid')
      expect(vm.rowStatus({ status: 'draft', nothing_to_pay: true })).toBe('draft')
    } finally {
      prompt.mockRestore()
      wrapper.unmount()
    }
  })

  it.each<Record<string, string>>([{}, { q: 'synthetic', revenue_category: '7', month: '2' }])('hydrates URL once without a delayed search request: %j', async query => {
    const { wrapper } = await open(query)
    await vi.advanceTimersByTimeAsync(350)
    expect(mocks.list).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('preserves the unscheduled draft drilldown across URL synchronization and clears its chip', async () => {
    const { wrapper, router } = await open({ cashflow_draft_unscheduled: '1', currency: 'EUR' })
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ cashflow_draft_unscheduled: true, currency: 'EUR', year: undefined }))
    const vm = wrapper.vm as unknown as { search: string; clearFilter: (key: string) => void }
    vm.search = 'synthetic'
    await nextTick()
    await vi.advanceTimersByTimeAsync(300)
    expect(router.currentRoute.value.query.cashflow_draft_unscheduled).toBe('1')
    vm.clearFilter('cashflow_draft_unscheduled')
    await flushPromises()
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ cashflow_draft_unscheduled: undefined }))
    wrapper.unmount()
  })

  it('applies a saved default and another saved view once each', async () => {
    mocks.defaultQuery = { q: 'default', revenue_category: '7' }
    const { wrapper } = await open()
    await vi.advanceTimersByTimeAsync(350)
    expect(mocks.list).toHaveBeenCalledTimes(1)
    mocks.apply!({ q: 'view', booked: '0' })
    await flushPromises()
    await vi.advanceTimersByTimeAsync(350)
    expect(mocks.list).toHaveBeenCalledTimes(2)
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ q: 'view', booked: '0' }))
    wrapper.unmount()
  })

  it('preserves a saved month when replacing a date range', async () => {
    const { wrapper, router } = await open({ from: '2026-01-01', to: '2026-03-31' })
    mocks.apply!({ year: '2026', month: '2' })
    await flushPromises()
    expect(mocks.list).toHaveBeenCalledTimes(2)
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ year: 2026, month: 2 }))
    expect(router.currentRoute.value.query).toEqual({ year: '2026', month: '2' })
    wrapper.unmount()
  })

  it('debounces typing and cancels that delay when a saved view is applied', async () => {
    const { wrapper } = await open()
    const vm = wrapper.vm as unknown as { search: string }
    vm.search = 'first'
    await nextTick()
    vm.search = 'second'
    await nextTick()
    await vi.advanceTimersByTimeAsync(300)
    expect(mocks.list).toHaveBeenCalledTimes(2)
    vm.search = 'pending'
    await nextTick()
    mocks.apply!({ status: 'paid' })
    await flushPromises()
    await vi.advanceTimersByTimeAsync(350)
    expect(mocks.list).toHaveBeenCalledTimes(3)
    wrapper.unmount()
  })

  it('counts loaded rows, not the whole-month count of a partially loaded month', async () => {
    const invoices = Array.from({ length: 50 }, (_, i) => ({ id: i + 1, status: 'issued', invoice_type: 'invoice' }))
    mocks.list.mockReset().mockResolvedValue({
      data: [
        { month: '2026-12', count: 30, totals_per_currency: [], invoices: invoices.slice(0, 30) },
        { month: '2026-11', count: 24, totals_per_currency: [], invoices: invoices.slice(30) },
      ],
      meta: { total: 136, page: 1, pages: 3 },
    })
    const { wrapper } = await open()
    const vm = wrapper.vm as unknown as { loadedCount: number; workRows: unknown[] }
    expect(vm.workRows).toHaveLength(50)
    expect(vm.loadedCount).toBe(50)
    wrapper.unmount()
  })

  it('shows the search text as a chip that its × and „Zrušit vše“ clear, including the URL', async () => {
    const { wrapper, router } = await open({ q: 'synthetic', status: 'paid' })
    const vm = wrapper.vm as unknown as {
      filterChips: { key: string; value: string }[]; clearFilter: (key: string) => void; clearAllFilters: () => void
      search: string; statusFilter: string
    }
    expect(vm.filterChips.find(c => c.key === 'search')).toMatchObject({ value: 'synthetic' })
    vm.clearFilter('search')
    await flushPromises()
    await vi.advanceTimersByTimeAsync(350)
    expect(vm.search).toBe('')
    expect(vm.statusFilter).toBe('paid')
    expect(router.currentRoute.value.query.q).toBeUndefined()
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ q: undefined, status: 'paid' }))
    vm.search = 'again'
    await nextTick()
    await vi.advanceTimersByTimeAsync(350)
    vm.clearAllFilters()
    await flushPromises()
    await vi.advanceTimersByTimeAsync(350)
    expect([vm.search, vm.statusFilter]).toEqual(['', ''])
    expect(router.currentRoute.value.query).toEqual({})
    expect(vm.filterChips).toEqual([])
    wrapper.unmount()
  })

  it('resets through the menu once and keeps manual filters reactive', async () => {
    const { wrapper, router } = await open({ q: 'synthetic', status: 'paid' })
    await router.push('/invoices')
    await flushPromises()
    await vi.advanceTimersByTimeAsync(350)
    expect(mocks.list).toHaveBeenCalledTimes(2)
    const vm = wrapper.vm as unknown as { statusFilter: string }
    vm.statusFilter = 'issued'
    await flushPromises()
    expect(mocks.list).toHaveBeenCalledTimes(3)
    expect(mocks.list).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'issued' }))
    wrapper.unmount()
  })
})
