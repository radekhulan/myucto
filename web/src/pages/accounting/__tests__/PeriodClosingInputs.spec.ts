import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { ClosingState } from '@/api/closing'

const m = vi.hoisted(() => ({
  state: vi.fn(),
  runStep: vi.fn(),
  fxPreview: vi.fn(),
  incomeTaxPreview: vi.fn(),
  smallAssetAccrualPreview: vi.fn(),
  prepaidExpenseAccrualPreview: vi.fn(),
  deferredRevenueAccrualPreview: vi.fn(),
  profitDistributionPreview: vi.fn(),
  profitDistribution: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
}))

vi.mock('@/api/closing', () => ({
  closingApi: {
    state: m.state, runStep: m.runStep, fxPreview: m.fxPreview, incomeTaxPreview: m.incomeTaxPreview,
    smallAssetAccrualPreview: m.smallAssetAccrualPreview, prepaidExpenseAccrualPreview: m.prepaidExpenseAccrualPreview,
    deferredRevenueAccrualPreview: m.deferredRevenueAccrualPreview,
    profitDistributionPreview: m.profitDistributionPreview, profitDistribution: m.profitDistribution,
    fxDecisions: vi.fn().mockResolvedValue([]), monthlyCheck: vi.fn().mockRejectedValue(new Error('Synthetic')),
    revertStep: vi.fn(), start: vi.fn(), abort: vi.fn(), provisionsPreview: vi.fn(), estimatesSuggest: vi.fn(),
    profitDistributionRevert: vi.fn(), createEntry: vi.fn(), reverseEntry: vi.fn(), close: vi.fn(), openNext: vi.fn(),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: vi.fn().mockResolvedValue([]) } }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '1' } }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ can: () => true, canWrite: () => true, canRead: () => false }),
}))
vi.mock('@/components/ai/AiAssistantContextButton.vue', () => ({ default: { template: '<span />' } }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: m.error, warning: m.warning, info: vi.fn() }),
}))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number | null | undefined) => String(v ?? 0),
  formatDate: (d: string | null | undefined) => String(d ?? ''),
}))

import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import PeriodClosing from '@/pages/accounting/PeriodClosing.vue'

interface BankRow { account_code: string; currency_code: string; foreign_balance: number | null | '' }
interface PageVm {
  bankRows: BankRow[]
  bookFx: () => void
  loadFxPreview: (withRows: boolean) => Promise<void>
  saAccrualForm: { mode: string; pct: number | null | ''; materiality_limit: number | null }
  runSmallAssetAccrual: () => void
  loadSmallAssetAccrual: () => Promise<void>
  loadPrepaidExpenseAccrual: () => Promise<void>
  loadDeferredRevenueAccrual: () => Promise<void>
  openProfitDistribution: () => Promise<void>
  runProfitDistribution: () => void
  pdWithholdingRate: number | ''
  pdDecisionDate: string
}

function rejected(status: number, code: string, message: string) {
  return { response: { status, data: { error: { code, message } } } }
}

async function mountPage(status = 'closing') {
  m.state.mockResolvedValue({
    period: { id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status, row_version: 7 },
    steps: [], stock_step_required: false, depreciation_step_required: false, can_close: true,
  } as unknown as ClosingState)
  const wrapper = mount(PeriodClosing)
  await flushPromises()
  return { wrapper, vm: wrapper.vm as unknown as PageVm }
}

describe('PeriodClosing.vue - neúplné vstupy a skutečný důvod chyby', () => {
  beforeEach(() => {
    for (const fn of Object.values(m)) fn.mockReset()
    m.runStep.mockResolvedValue({})
    m.fxPreview.mockResolvedValue({ bank: { lines: [] }, proposals: [] })
  })

  it('u odmítnutí 409 ukáže důvod serveru, ne souběžnou změnu období', async () => {
    const { vm } = await mountPage()
    m.state.mockClear()
    m.runStep.mockRejectedValueOnce(rejected(409, 'legal_closing_revert_required', 'Nejprve stornujte doložená rozhodnutí.'))
    vm.bookFx()
    await flushPromises()
    expect(m.error).toHaveBeenCalledWith('Nejprve stornujte doložená rozhodnutí.')
    expect(m.state).toHaveBeenCalled()

    m.error.mockClear()
    m.runStep.mockRejectedValueOnce(rejected(409, 'version_conflict', 'Synthetic'))
    vm.bookFx()
    await flushPromises()
    expect(m.error).toHaveBeenCalledWith('accounting.closing.errors.version_conflict')
  })

  it('chybějící účet pojmenuje server, obecný překlad jeho číslo nezakryje', () => {
    expect(cs.accounting.closing.errors).not.toHaveProperty('missing_account')
    expect(en.accounting.closing.errors).not.toHaveProperty('missing_account')
  })

  it.each<BankRow>([
    { account_code: '221001', currency_code: 'EUR', foreign_balance: '' },
    { account_code: '221001', currency_code: 'EUR', foreign_balance: null },
    { account_code: '', currency_code: 'EUR', foreign_balance: 100 },
  ])('neúplný řádek devizového účtu nezaúčtuje ani tiše nevynechá: %o', async (row) => {
    const { vm } = await mountPage()
    vm.bankRows.push(row)
    vm.bookFx()
    await vm.loadFxPreview(true)
    await flushPromises()
    expect(m.runStep).not.toHaveBeenCalled()
    expect(m.fxPreview).not.toHaveBeenCalled()
    expect(m.warning).toHaveBeenCalledWith('accounting.closing.fx.bank_row_incomplete')
  })

  it('prázdný řádek přeskočí a výslovnou nulu odešle', async () => {
    const { vm } = await mountPage()
    vm.bankRows.push({ account_code: '221001', currency_code: 'eur', foreign_balance: 0 }, { account_code: '', currency_code: '', foreign_balance: null })
    vm.bookFx()
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'fx_revaluation', {
      row_version: 7, bank_rows: [{ account_code: '221001', currency_code: 'EUR', foreign_balance: 0 }],
    })
  })

  it('prázdné paušální procento drobného majetku neodešle jako nulu', async () => {
    const { vm } = await mountPage()
    Object.assign(vm.saAccrualForm, { mode: 'flat_pct', pct: '', materiality_limit: 1000 })
    vm.runSmallAssetAccrual()
    await flushPromises()
    expect(m.runStep).not.toHaveBeenCalled()
    expect(m.warning).toHaveBeenCalledWith('accounting.closing.small_asset.pct_invalid')
  })

  it.each([
    ['smallAssetAccrualPreview', 'loadSmallAssetAccrual'],
    ['prepaidExpenseAccrualPreview', 'loadPrepaidExpenseAccrual'],
    ['deferredRevenueAccrualPreview', 'loadDeferredRevenueAccrual'],
  ] as const)('náhled %s ukáže důvod odmítnutí serverem', async (api, load) => {
    const { vm } = await mountPage()
    m[api].mockRejectedValueOnce(rejected(422, 'validation_failed', 'Konkrétní důvod.'))
    await vm[load]()
    expect(m.error).toHaveBeenCalledWith('Konkrétní důvod.')
  })

  it('bez sazby srážkové daně rozdělení neodešle, výslovnou nulu ano', async () => {
    const { vm } = await mountPage('open')
    m.profitDistributionPreview.mockResolvedValue({
      approved_period: null, source: 'opening', source_fiscal_year: 2024,
      target_period: { id: 1, fiscal_year: 2025, row_version: 7, starts_on: '2025-01-01', ends_on: '2025-12-31' },
      balance_431: -1000, available_profit: 1000, retained_profit: 0, uncovered_loss: 0,
      distributable_resources: 1000, is_loss: false, withholding_rate: 0.15, existing_entry_id: null,
    })
    m.profitDistribution.mockResolvedValue({})
    await vm.openProfitDistribution()
    vm.pdDecisionDate = '2025-06-30'
    vm.pdWithholdingRate = ''
    vm.runProfitDistribution()
    await flushPromises()
    expect(m.profitDistribution).not.toHaveBeenCalled()
    expect(m.warning).toHaveBeenCalledWith('accounting.closing.profit_distribution.rate_invalid')

    vm.pdWithholdingRate = 0
    vm.runProfitDistribution()
    await flushPromises()
    expect(m.profitDistribution).toHaveBeenCalledWith(1, expect.objectContaining({ withholding_rate: 0 }))
  })

  it.each([
    [{ suggested_source: 'finalized_return', suggested_amount: 2100, has_finalized_return: true }, false],
    [{ suggested_source: 'computed_from_ledger', suggested_amount: 2100, has_finalized_return: false }, false],
    [{ suggested_source: null, suggested_amount: null, has_finalized_return: false }, true],
  ])('výzvu k ručnímu zadání daně ukáže jen bez návrhu: %o', async (tax, shown) => {
    m.incomeTaxPreview.mockResolvedValue({
      period: { id: 1, fiscal_year: 2025 }, applicable: true, balance_341: 0, balance_591: 0, ...tax,
    })
    const { wrapper } = await mountPage()
    await wrapper.findAll('button').find(b => /steps\.income_tax\.title/.test(b.text()))!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('591:')
    expect(wrapper.text().includes('accounting.closing.income_tax.no_return')).toBe(shown)
  })
})
