import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { defineComponent, h, KeepAlive, nextTick, ref, type Component } from 'vue'

// Výchozí rozsah stránek podle běžícího účetního období. Stránky, API i composable jsou skutečné, podvržené je jen spojení.
const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/api/client', async importOriginal => ({ ...await importOriginal<typeof import('@/api/client')>(), api: http }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, tm: () => [], rt: String, locale: ref('cs') }),
}))
vi.mock('@/composables/useUserPrefs', async importOriginal => ({
  ...await importOriginal<typeof import('@/composables/useUserPrefs')>(), ensurePrefsLoaded: () => Promise.resolve(),
}))

vi.mock('@/composables/useDimensions', async importOriginal => ({
  ...await importOriginal<typeof import('@/composables/useDimensions')>(),
  useDimensions: () => ({ enabled: ref(true), canEdit: ref(true), types: ref([]), typesFor: () => [], load: () => Promise.resolve(), ensureLoaded: () => Promise.resolve() }),
}))

import { useSupplierStore } from '@/stores/supplier'
import CashBook from '../CashBook.vue'
import CashRegister from '../CashRegister.vue'
import AccountDetail from '../AccountDetail.vue'
import SmallAssets from '../SmallAssets.vue'
import JournalRebook from '../JournalRebook.vue'
import DimensionProfit from '../DimensionProfit.vue'
import BankBulkPanel from '@/components/accounting/BankBulkPanel.vue'
import DimensionRulesPanel from '@/components/dimensions/DimensionRulesPanel.vue'

const TODAY = '2026-03-15'
const period = (fiscal_year: number, starts_on: string, ends_on: string) => ({ id: fiscal_year, supplier_id: 1, fiscal_year, starts_on, ends_on, status: 'open' })
const FISCAL = [period(2025, '2025-07-01', '2026-06-30'), period(2024, '2024-07-01', '2025-06-30')]
const CALENDAR = [period(2026, '2026-01-01', '2026-12-31'), period(2025, '2025-01-01', '2025-12-31')]
let periods: unknown[] | null = []

const RESPONSES: Array<[RegExp, () => unknown]> = [
  [/\/accounting\/periods$/, () => periods],
  [/\/cash-registers$/, () => [{ id: 7, name: 'Pokladna', account_code: '211', is_default: true, currency: 'CZK' }]],
  [/\/cash-registers\/7\/book$/, () => ({ register: {}, opening_balance: 0, income_total: 0, expense_total: 0, closing_balance: 0, balance_negative: false, total: 0, page: 1, per_page: 50, items: [] })],
  [/\/cash-documents$/, () => ({ items: [], data: [], total: 0, page: 1, per_page: 50 })],
  [/\/reports\/account-statement\/\d+$/, () => ({ items: [], total: 0 })],
  [/\/accounting\/accounts\/\d+$/, () => ({
    account: { id: 1, code: '311', name: 'Účet', is_active: true, is_synthetic: true, parent: null }, parent: null, period: null, children: [],
    totals: { opening_balance: 0, turnover_md: 0, turnover_d: 0, closing_balance: 0, line_count: 0 },
  })],
  [/\/accounting\/accounts$/, () => []],
  [/\/small-assets$/, () => ({ items: [], total: 0, per_page: 50, locations: [], years: [] })],
  [/\/(bank-bulk|journal-rebook)$/, () => ({ can_run: true, can_match: true, limit: 500, match_limit: 100, accounts: [], jobs: [] })],
  [/\/clients$/, () => ({ data: [] })],
]
function respond(url: string) {
  const data = RESPONSES.find(([pattern]) => pattern.test(url))?.[1]() ?? []
  return url.endsWith('/accounting/periods') && periods === null ? Promise.reject(new Error('403')) : Promise.resolve({ data })
}

let wrapper: VueWrapper | null = null
async function open(page: Component, fiscalStartMonth: number, query: Record<string, string> = {}) {
  setActivePinia(createPinia())
  useSupplierStore().setAvailable([{ id: 1, accounting_mode: 'double_entry', fiscal_year_start_month: fiscalStartMonth }] as never, 1)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/page/:accountId', component: page }, { path: '/:rest(.*)*', component: page }] })
  await router.push({ path: '/page/1', query })
  wrapper = mount(page, { shallow: true, global: { plugins: [router], stubs: {
    RouterLink: true, EmptyState: true,
    Modal: { template: '<div><slot /><slot name="footer" /></div>' },
    DateInput: { props: ['modelValue'], emits: ['update:modelValue', 'change'], template: '<input data-date :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' },
  } } })
  await flushPromises()
  if (page === SmallAssets) await wrapper.findAll('button').find(b => b.text().includes('accounting.small_assets.reports'))!.trigger('click')
  return wrapper
}
const dates = () => wrapper!.findAll<HTMLInputElement>('input[data-date]').map(input => input.element.value)

const PAGES: Array<[string, Component, boolean]> = [
  ['CashBook', CashBook, true], ['CashRegister', CashRegister, false], ['AccountDetail', AccountDetail, false],
  ['SmallAssets', SmallAssets, false], ['JournalRebook', JournalRebook, false], ['DimensionProfit', DimensionProfit, false],
  ['BankBulkPanel', BankBulkPanel, false], ['DimensionRulesPanel', DimensionRulesPanel, false],
]

describe('výchozí rozsah podle účetního období', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(`${TODAY}T10:00:00Z`) })
    http.get.mockReset().mockImplementation(respond)
    http.post.mockReset().mockImplementation(respond)
  })
  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.useRealTimers()
  })

  it.each(PAGES)('%s: hospodářský rok 7/2025 až 6/2026', async (_name, page, untilToday) => {
    periods = FISCAL
    await open(page, 7)
    expect(dates()).toEqual(expect.arrayContaining(['2025-07-01', untilToday ? TODAY : '2026-06-30']))
    expect(dates()).not.toContain('2026-01-01')
  })

  it.each(PAGES)('%s: hranice bere z období, i když nastavení firmy zůstalo na lednu', async (_name, page, untilToday) => {
    periods = FISCAL
    await open(page, 1)
    expect(dates()).toEqual(expect.arrayContaining(['2025-07-01', untilToday ? TODAY : '2026-06-30']))
  })

  it.each(PAGES)('%s: kalendářní rok beze změny', async (_name, page, untilToday) => {
    periods = CALENDAR
    await open(page, 1)
    expect(dates()).toEqual(expect.arrayContaining(['2026-01-01', untilToday ? TODAY : '2026-12-31']))
  })

  it.each(PAGES)('%s: bez práva k obdobím platí nastavení firmy', async (_name, page, untilToday) => {
    periods = null
    await open(page, 7)
    expect(dates()).toEqual(expect.arrayContaining(['2025-07-01', untilToday ? TODAY : '2026-06-30']))
  })

  it.each([['CashBook', CashBook, /\/book$/], ['AccountDetail', AccountDetail, /\/accounts\/1$/], ['CashRegister', CashRegister, /\/cash-documents$/]] as Array<[string, Component, RegExp]>)(
    '%s: první dotaz na server už má správný rozsah', async (_name, page, url) => {
      periods = FISCAL
      await open(page, 1)
      const calls = http.get.mock.calls.filter(([path]) => url.test(path))
      expect(calls.length).toBeGreaterThan(0)
      expect(calls.map(([, config]) => config.params.from)).toEqual(calls.map(() => '2025-07-01'))
    })

  it.each([['AccountDetail', AccountDetail, { from: '2026-01-01', to: '2026-12-31' }], ['DimensionProfit', DimensionProfit, { from: '2026-01-01', to: '2026-12-31' }],
    ['JournalRebook', JournalRebook, { date_from: '2026-01-01', date_to: '2026-12-31' }]] as Array<[string, Component, Record<string, string>]>)(
    '%s: rozsah z odkazu nepřepíše', async (_name, page, query) => {
      periods = FISCAL
      await open(page, 1, query)
      expect(dates()).toEqual(expect.arrayContaining(['2026-01-01', '2026-12-31']))
    })

  it('po návratu v KeepAlive převezme nově založené období, vlastní rozsah uživatele nechá', async () => {
    periods = CALENDAR
    const shown = ref(true)
    const host = defineComponent({ render: () => h(KeepAlive, null, () => shown.value ? h(BankBulkPanel) : null) })
    setActivePinia(createPinia())
    useSupplierStore().setAvailable([{ id: 1, accounting_mode: 'double_entry', fiscal_year_start_month: 1 }] as never, 1)
    wrapper = mount(host, { global: { stubs: { ActionBar: true, ConfirmDialog: true, ChartAccountSelect: true, DocumentLinkPicker: true, PaginationBar: true,
      DateInput: { props: ['modelValue'], emits: ['update:modelValue'], template: '<input data-date :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />' } } } })
    await flushPromises()
    expect(dates()).toEqual(['2026-01-01', '2026-12-31'])

    const leaveAndReturn = async () => { shown.value = false; await nextTick(); shown.value = true; await flushPromises() }
    periods = FISCAL
    await leaveAndReturn()
    expect(dates()).toEqual(['2025-07-01', '2026-06-30'])

    await wrapper.findAll('input[data-date]')[0]!.setValue('2025-10-01')
    periods = CALENDAR
    await leaveAndReturn()
    expect(dates()).toEqual(['2025-10-01', '2026-06-30'])
  })
})
