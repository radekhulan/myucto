import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { routeLocationKey, START_LOCATION } from 'vue-router'

// Banka → Všechny pohyby: návrhy párování načte jeden dávkový požadavek za všechny
// výpisy v seznamu. Dřív šel požadavek na každý výpis a po každém spárování znovu na
// všechny; ve více oknech plochy to vyčerpalo limit čtení (429).

const m = vi.hoisted(() => ({
  listMovements: vi.fn(), batch: vi.fn(), single: vi.fn(), setSuggestions: vi.fn(),
  reload: null as null | (() => Promise<void>),
  refresh: null as null | (() => Promise<void>),
  windowRefresh: null as null | (() => Promise<void>),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1, currentSupplier: { id: 1 } }) }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ hasCommercialFeatures: true, isClientRole: false, canRead: () => false, canWrite: () => false }),
}))
vi.mock('@/api/bankPosting', () => ({ bankPostingApi: { listMovements: m.listMovements, listUnposted: vi.fn() } }))
vi.mock('@/api/bank', () => ({ bankApi: { matchSuggestionsBatch: m.batch, matchSuggestions: m.single } }))
vi.mock('@/composables/useWindowRefresh', () => ({
  useWindowRefresh: (handler: () => Promise<void>) => { m.windowRefresh = handler },
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key }),
}))
vi.mock('@/composables/useBankTransactionActions', () => ({
  useBankTransactionActions: (options: { reload: () => Promise<void>; refresh: () => Promise<void> }) => {
    m.reload = options.reload
    m.refresh = options.refresh
    const matchSuggestions = { value: new Map() }
    m.setSuggestions.mockImplementation((map: Map<number, unknown>) => { matchSuggestions.value = map })
    return { setSuggestions: m.setSuggestions, matchSuggestions }
  },
}))
import UnpostedTransactions from '../UnpostedTransactions.vue'

type Tx = { id: number; statement_id: number; match_status: string }
const txs = (overrides: Partial<Record<number, string>> = {}): Tx[] => [
  { id: 11, statement_id: 1, match_status: overrides[11] ?? 'unmatched' },
  { id: 12, statement_id: 1, match_status: overrides[12] ?? 'unmatched' },
  { id: 21, statement_id: 2, match_status: overrides[21] ?? 'unmatched' },
  { id: 31, statement_id: 3, match_status: overrides[31] ?? 'unmatched' },
]
const page = (items: Tx[], total = items.length) => ({ items, total, per_page: 50, years: [2026], accounts: [] })
const suggestion = (txId: number, id = txId * 10) => ({ id, bank_transaction_id: txId, status: 'pending', candidates: [] })

async function open() {
  const wrapper = mount({ ...UnpostedTransactions, render: () => null }, { props: { scope: 'all' }, global: { provide: { [routeLocationKey]: START_LOCATION } } })
  await flushPromises()
  return wrapper
}

describe('Všechny pohyby: dávkové návrhy párování', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    sessionStorage.clear()
    m.listMovements.mockResolvedValue(page(txs()))
    m.batch.mockResolvedValue({ suggestions: [suggestion(11), suggestion(21), suggestion(31)] })
  })

  it('loads suggestions for every statement on the page with one batch request', async () => {
    const wrapper = await open()
    expect(m.batch).toHaveBeenCalledTimes(1)
    expect(m.batch).toHaveBeenCalledWith([1, 2, 3])
    expect(m.single).not.toHaveBeenCalled()
    expect([...m.setSuggestions.mock.lastCall![0].keys()]).toEqual([11, 21, 31])
    wrapper.unmount()
  })

  it('after a match refreshes only the statement of the changed movement', async () => {
    const wrapper = await open()
    m.listMovements.mockResolvedValue(page(txs({ 21: 'manual' })))
    m.batch.mockResolvedValueOnce({ suggestions: [] })
    await m.reload!()
    await flushPromises()
    expect(m.batch).toHaveBeenCalledTimes(2)
    expect(m.batch).toHaveBeenLastCalledWith([2])
    expect([...m.setSuggestions.mock.lastCall![0].keys()]).toEqual([11, 31])
    wrapper.unmount()
  })

  it('does not request suggestions again when a refresh from another window changes nothing', async () => {
    const wrapper = await open()
    await m.windowRefresh!()
    await m.refresh!()
    await flushPromises()
    expect(m.batch).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('loading the next page asks only for statements not loaded yet', async () => {
    m.listMovements.mockResolvedValueOnce(page(txs(), 100))
    const wrapper = await open()
    const vm = wrapper.vm as unknown as { loadMore: () => Promise<void> }
    m.listMovements.mockResolvedValueOnce(page([{ id: 13, statement_id: 1, match_status: 'unmatched' }, { id: 41, statement_id: 4, match_status: 'unmatched' }], 100))
    m.batch.mockResolvedValueOnce({ suggestions: [suggestion(41)] })
    await vm.loadMore()
    await flushPromises()
    expect(m.batch).toHaveBeenCalledTimes(2)
    expect(m.batch).toHaveBeenLastCalledWith([4])
    expect([...m.setSuggestions.mock.lastCall![0].keys()]).toEqual([11, 21, 31, 41])
    wrapper.unmount()
  })
})
