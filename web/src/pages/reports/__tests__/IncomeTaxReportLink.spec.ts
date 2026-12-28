import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'

// Odkaz na konkrétní přiznání (`variant`, `seq`) a hlášená chyba načtení uzávěrky daňové evidence. Router je skutečný.
const m = vi.hoisted(() => ({
  get: vi.fn(), listPeriods: vi.fn(), closing: vi.fn(), warning: vi.fn(), confirm: vi.fn(), taxpayerType: 'po', mode: 'double_entry',
  yearsLoaded: (_years: number[]) => {},
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: m.warning }) }))
vi.mock('@/composables/useConfirm', () => ({ useConfirm: () => ({ confirm: m.confirm }) }))
vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get, prefinalizeCheck: vi.fn().mockResolvedValue(null), reportPdfUrl: vi.fn(), xmlUrl: () => '/xml', previewXmlUrl: () => '/preview',
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: vi.fn().mockResolvedValue({ schedules: [] }), insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: m.listPeriods } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: m.closing } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  accountingPeriodRoute: () => ({ path: '/periods' }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: vi.fn() }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayerType, accounting_mode: m.mode } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/composables/useYearOptions', async () => {
  const { computed, ref } = await import('vue')
  const fromApi = ref<number[]>([])
  m.yearsLoaded = years => { fromApi.value = years }
  return { useYearOptions: (_source: string, year: { value: number }) => computed(() => [...new Set([...fromApi.value, 2026, 2025, 2024, year.value])]) }
})
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, tm: () => [], rt: String, te: () => false, locale: { value: 'cs' } }),
}))

import IncomeTaxReport from '@/pages/reports/IncomeTaxReport.vue'

const available = [
  { variant: 'radne', variant_seq: 1, status: 'final' }, { variant: 'opravne', variant_seq: 1, status: 'draft' },
  { variant: 'dodatecne', variant_seq: 1, status: 'final' }, { variant: 'dodatecne', variant_seq: 2, status: 'draft' },
]
let status = 'draft'
function makeState(type: string, year: number, variant: string, seq?: number) {
  const variant_seq = variant === 'dodatecne' ? seq || 2 : 1
  return {
    return: { year, type, variant, variant_seq, status, row_version: 1, inputs: {}, last_submission_id: null, final_snapshot_id: null, finalized_at: null, finalized_by: null, updated_at: null },
    form_code: type === 'po' ? 'dppdp9' : 'dpfdp7', variant, variant_seq, available_variants: available, last_known_tax_suggested: null,
    computed: {
      lines: [], tax: 0, advances_paid: 0, balance_due: 0, projection: null, summary: {}, warnings: [],
      next_advances: { regime: 'none', count: 0, amount: 0, total: 0, note: '' },
    },
    podklady: {
      accounting_mode: m.mode, period: year > 9999 ? { starts_on: '2026-07-01', ends_on: '2027-06-30' } : { starts_on: `${year}-01-01`, ends_on: `${year}-12-31` },
      suggestions: { addbacks: [], deductions: [] }, bank_accounts: [], bank_account: null, profile: {},
    },
    warnings: [], tax_losses: { losses: [], available_total: 0, suggested: 0, carry_years: 5 },
    prefinalize_check: null, snapshot: null, constants_year: year,
  }
}

let wrapper: VueWrapper | null = null
let router: Router
async function open(query: Record<string, string>) {
  router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/reports/income-tax', component: IncomeTaxReport }, { path: '/:rest(.*)*', component: { template: '<i />' } }] })
  await router.push({ path: '/reports/income-tax', query })
  wrapper = mount(IncomeTaxReport, { attachTo: document.body, global: { plugins: [router], stubs: { Modal: true } } })
  await flushPromises()
  return wrapper
}
const loaded = () => m.get.mock.calls.map(([, year, variant, seq]) => [year, variant, seq])

beforeEach(() => {
  m.get.mockReset().mockImplementation((type, year, variant, seq) => Promise.resolve(makeState(type, year, variant, seq)))
  m.closing.mockReset()
  m.listPeriods.mockReset().mockResolvedValue([])
  m.warning.mockReset()
  m.confirm.mockReset().mockResolvedValue(true)
  m.taxpayerType = 'po'
  m.mode = 'double_entry'
  status = 'draft'
})
afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  document.body.innerHTML = ''
})

describe('IncomeTaxReport.vue: přiznání z adresy', () => {
  it.each([
    [{ variant: 'opravne' }, [2025, 'opravne', undefined], { variant: 'opravne' }],
    [{ variant: 'dodatecne', seq: '1' }, [2025, 'dodatecne', 1], { variant: 'dodatecne', seq: '1' }],
    [{ variant: 'dodatecne' }, [2025, 'dodatecne', 0], { variant: 'dodatecne', seq: '2' }],
    [{ variant: 'dodatecne', seq: 'abc' }, [2025, 'dodatecne', 0], { variant: 'dodatecne', seq: '2' }],
  ])('otevře existující přiznání %o', async (query, request, url) => {
    await open({ type: 'po', year: '2025', tab: 'upravy', ...query } as Record<string, string>)
    expect(loaded().at(-1)).toEqual(request)
    expect(router.currentRoute.value.query).toEqual({ type: 'po', year: '2025', tab: 'upravy', ...url })
    expect(m.warning).not.toHaveBeenCalled()
  })

  it('neexistující přiznání nezaloží, ukáže řádné a řekne to', async () => {
    await open({ type: 'po', year: '2025', variant: 'dodatecne', seq: '7' })
    expect(loaded()).toEqual([[2025, 'radne', undefined]])
    expect(m.warning).toHaveBeenCalledWith('taxReturn.requested_missing')
    expect(router.currentRoute.value.query).toEqual({ type: 'po', year: '2025' })
  })

  it.each([[{}], [{ variant: 'radne' }], [{ variant: '<b>' }]])('bez platného druhu %o zůstane řádné', async (query) => {
    await open({ type: 'po', year: '2025', ...query } as Record<string, string>)
    expect(loaded()).toEqual([[2025, 'radne', undefined]])
    expect(m.warning).not.toHaveBeenCalled()
  })

  it('odkaz na jiné přiznání přepne už otevřenou stránku', async () => {
    await open({ type: 'po', year: '2025' })
    await router.push({ query: { type: 'po', year: '2025', variant: 'dodatecne', seq: '1' } })
    await flushPromises()
    expect(loaded().at(-1)).toEqual([2025, 'dodatecne', 1])
    await router.push({ query: { type: 'po', year: '2025' } })
    await flushPromises()
    expect(loaded().at(-1)).toEqual([2025, 'radne', undefined])
  })

  it('druhé období téhož roku (2026/2) načte pod jeho kódem a ukáže označením, ne kódem', async () => {
    m.listPeriods.mockResolvedValue([
      { id: 1, fiscal_year: 2026, label: '2026', starts_on: '2026-01-01', ends_on: '2026-06-30', status: 'open' },
      { id: 2, fiscal_year: 20262, label: '2026/2', starts_on: '2026-07-01', ends_on: '2027-06-30', status: 'open' },
    ])
    await open({ type: 'po', year: '20262' })
    expect(loaded()).toEqual([[20262, 'radne', undefined]])
    expect(router.currentRoute.value.query).toEqual({ type: 'po', year: '20262' })
    expect(wrapper!.text()).toContain('2026/2')
    expect(wrapper!.text()).not.toContain('20262')
  })

  it('druhé období z odkazu nepřepíše seznam roků, který dorazí dřív než účetní období', async () => {
    let periodsLoaded: (periods: unknown[]) => void = () => {}
    m.listPeriods.mockReturnValue(new Promise(resolve => { periodsLoaded = resolve }))
    await open({ type: 'po', year: '20262' })
    m.yearsLoaded([2023])
    await flushPromises()
    expect(router.currentRoute.value.query.year).toBe('20262')
    periodsLoaded([
      { id: 1, fiscal_year: 2026, label: '2026', starts_on: '2026-01-01', ends_on: '2026-06-30', status: 'open' },
      { id: 2, fiscal_year: 20262, label: '2026/2', starts_on: '2026-07-01', ends_on: '2027-06-30', status: 'open' },
    ])
    await flushPromises()
    expect(loaded()).toEqual([[20262, 'radne', undefined]])
    m.yearsLoaded([])
  })

  it('jiná změna adresy otevřené přiznání nenačítá znovu', async () => {
    await open({ type: 'po', year: '2025', variant: 'opravne' })
    const calls = m.get.mock.calls.length
    await router.replace({ query: { ...router.currentRoute.value.query, tab: 'export' } })
    await flushPromises()
    expect(m.get.mock.calls.length).toBe(calls)
  })

  it('odkaz s jiným rokem i druhem otevře obojí', async () => {
    await open({ type: 'po', year: '2025' })
    await router.push({ query: { type: 'po', year: '2024', variant: 'opravne' } })
    await flushPromises()
    expect(loaded().at(-1)).toEqual([2024, 'opravne', undefined])
    expect(router.currentRoute.value.query).toEqual({ type: 'po', year: '2024', variant: 'opravne' })
  })
})

describe('IncomeTaxReport.vue: uzávěrka daňové evidence', () => {
  beforeEach(() => { m.taxpayerType = 'fo'; m.mode = 'tax_evidence' })

  it.each(['draft', 'final'])('chybu načtení ukáže a dovolí načíst znovu, přiznání %s', async (state) => {
    status = state
    m.closing.mockRejectedValueOnce(new Error('Synthetic outage')).mockResolvedValue({
      status: 'draft', checklist: {}, opening_balances: {}, closing_balances: {}, adjustments: [], row_version: 1,
    })
    const w = await open({ type: 'fo', year: '2025', tab: 'upravy' })
    const failed = w.get('[data-test="tax-closing-failed"]')
    expect(failed.text()).toContain('taxReturn.closing_load_failed')
    expect(failed.text()).toContain('Synthetic outage')
    expect(w.text()).not.toContain('taxReturn.de_closing_title')

    const retry = failed.get<HTMLButtonElement>('[data-test="empty-state-cta"]')
    expect(retry.element.matches(':disabled')).toBe(false)
    await retry.trigger('click')
    await flushPromises()
    expect(m.closing).toHaveBeenCalledTimes(2)
    expect(w.find('[data-test="tax-closing-failed"]').exists()).toBe(false)
    expect(w.text()).toContain('taxReturn.de_closing_title')
  })
})
