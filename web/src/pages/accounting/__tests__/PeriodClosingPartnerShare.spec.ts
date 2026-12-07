import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { ClosingState, PartnerSharePreview } from '@/api/closing'

const m = vi.hoisted(() => ({
  state: vi.fn(),
  runStep: vi.fn(),
  revertStep: vi.fn(),
  partnerSharePreview: vi.fn(),
  listAccounts: vi.fn(),
}))

vi.mock('@/api/closing', () => ({
  closingApi: {
    state: m.state,
    runStep: m.runStep,
    revertStep: m.revertStep,
    partnerSharePreview: m.partnerSharePreview,
    deferredTaxPreview: vi.fn(), incomeTaxPreview: vi.fn().mockResolvedValue(null),
    start: vi.fn(), abort: vi.fn(), fxPreview: vi.fn(), provisionsPreview: vi.fn(),
    estimatesSuggest: vi.fn(), smallAssetAccrualPreview: vi.fn(),
    prepaidExpenseAccrualPreview: vi.fn(), profitDistributionPreview: vi.fn(),
    profitDistribution: vi.fn(), profitDistributionRevert: vi.fn(), createEntry: vi.fn(),
    reverseEntry: vi.fn(), close: vi.fn(), openNext: vi.fn(),
  },
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: { listAccounts: m.listAccounts },
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '1' } }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ can: () => true, canWrite: () => true, canRead: () => false }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number | null | undefined) => String(v ?? 0),
  formatDate: (d: string | null | undefined) => String(d ?? ''),
}))

import PeriodClosing from '@/pages/accounting/PeriodClosing.vue'

const ORDER_VOS = [
  'precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions',
  'income_tax', 'deferred_tax', 'stock', 'partner_share', 'close_books', 'open_next',
]

function makeState(overrides: Partial<ClosingState> = {}): ClosingState {
  return {
    step_order: ORDER_VOS,
    partnership: 'vos',
    period: { id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'closing', row_version: 7 },
    steps: [],
    stock_step_required: false,
    depreciation_step_required: false,
    can_close: false,
    ...overrides,
  } as unknown as ClosingState
}

function preview(overrides: Partial<PartnerSharePreview> = {}): PartnerSharePreview {
  return {
    as_of: '2025-12-31',
    period: { id: 1, fiscal_year: 2025 },
    applicable: true,
    not_applicable_reason: null,
    form: 'vos',
    profit_before_tax: 6000,
    profit_after_tax: 6000,
    share: 1,
    share_explicit: true,
    required_amount: 6000,
    booked_outside: 0,
    booked_outside_entries: [],
    to_book: 6000,
    kind: 'profit',
    debit_account: '596',
    credit_account: '364',
    partner_account: '364',
    partners: [
      { name: 'Společník A', share_pct: 60, amount: 3600, account_code: '364.001', account_exists: false },
      { name: 'Společník B', share_pct: 40, amount: 2400, account_code: '364.002', account_exists: true },
    ],
    partners_input: [{ name: 'Společník A', share_pct: 60 }, { name: 'Společník B', share_pct: 40 }],
    partners_source: 'previous_period',
    equal_split: false,
    warnings: [],
    blockers: [],
    stale: false,
    ...overrides,
  }
}

async function select(wrapper: ReturnType<typeof mount>, key: string) {
  const btn = wrapper.findAll('button').find(b => new RegExp(`steps\\.${key}\\.title`).test(b.text()))
  expect(btn).toBeTruthy()
  await btn!.trigger('click')
  await flushPromises()
}

describe('PeriodClosing.vue - převod podílu společníkům', () => {
  beforeEach(() => {
    for (const fn of Object.values(m)) fn.mockReset()
    m.listAccounts.mockResolvedValue([])
    m.runStep.mockResolvedValue({})
  })

  it('u v.o.s. nabízí krok před uzavřením knih, ukáže rozpis a předpis a zaúčtuje seznam společníků', async () => {
    m.state.mockResolvedValue(makeState())
    m.partnerSharePreview.mockResolvedValue(preview())
    const wrapper = mount(PeriodClosing)
    await flushPromises()

    const keys = wrapper.findAll('button').map(b => b.text().match(/steps\.(\w+)\.title/)?.[1]).filter(Boolean)
    expect(keys.indexOf('partner_share')).toBe(keys.indexOf('close_books') - 1)

    await select(wrapper, 'partner_share')
    expect(m.partnerSharePreview).toHaveBeenCalledWith(1, undefined)
    const split = wrapper.get('[data-test="partner-share-split"]').text()
    expect(split).toContain('364.001')
    expect(split).toContain('accounting.closing.partner_share.new_account')
    const entry = wrapper.get('[data-test="partner-share-lines"]').text()
    expect(entry).toContain('596')
    expect(entry).toContain('364.002')

    await wrapper.get('[data-test="partner-share-book"]').trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'partner_share', {
      row_version: 7,
      partners: [{ name: 'Společník A', share_pct: 60 }, { name: 'Společník B', share_pct: 40 }],
    })
  })

  it('u s.r.o. krok v průvodci není', async () => {
    m.state.mockResolvedValue(makeState({ partnership: null, step_order: ORDER_VOS.filter(k => k !== 'partner_share') as ClosingState['step_order'] }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    expect(wrapper.text()).not.toContain('steps.partner_share.title')
  })

  it('blokující krok nabídne přechod na něj a zaúčtování nepustí', async () => {
    m.state.mockResolvedValue(makeState())
    m.partnerSharePreview.mockResolvedValue(preview({
      blockers: [{ code: 'steps_first', steps: ['income_tax'], message: 'Nejdřív dokončete kroky: Daň z příjmů.' }],
    }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'partner_share')

    expect(wrapper.get('[data-test="partner-share-book"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="partner-share-goto-income_tax"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="partner-share"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('accounting.closing.steps.income_tax.description')
  })

  it('k.s. bez zadaného podílu odkáže na přiznání, kde se procento zadává', async () => {
    m.state.mockResolvedValue(makeState({ partnership: 'ks' }))
    m.partnerSharePreview.mockResolvedValue(preview({ form: 'ks', share: 0.5, share_explicit: false, to_book: 3000, warnings: ['statutory_share'] }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'partner_share')

    expect(wrapper.get('[data-test="partner-share-pct"]').text()).toBe('50 %')
    const link = wrapper.get('[data-test="partner-share-tax-return-link"]')
    expect(JSON.parse(link.attributes('data-to')!)).toEqual({ name: 'reports-income-tax', query: { year: '2025', type: 'po', tab: 'upravy' } })
  })

  it('změněný seznam společníků se musí přepočítat, než jde zaúčtovat', async () => {
    m.state.mockResolvedValue(makeState())
    m.partnerSharePreview.mockResolvedValue(preview())
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'partner_share')

    await wrapper.get('[data-test="partner-share-add"]').trigger('click')
    const inputs = wrapper.findAll('[data-test="partner-share-partner"]')
    await inputs[2]!.find('input[type="text"]').setValue('Společník C')
    expect(wrapper.get('[data-test="partner-share-book"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-test="partner-share-recalc"]').trigger('click')
    await flushPromises()
    expect(m.partnerSharePreview).toHaveBeenLastCalledWith(1, [
      { name: 'Společník A', share_pct: 60 }, { name: 'Společník B', share_pct: 40 }, { name: 'Společník C', share_pct: null },
    ])
    expect(wrapper.get('[data-test="partner-share-book"]').attributes('disabled')).toBeUndefined()
  })

  it('převod, který neodpovídá výsledku, u uzavření knih vede zpět na krok', async () => {
    m.state.mockResolvedValue(makeState({
      close_blockers: ['partner_share_stale'],
      steps: [{ step_key: 'partner_share', status: 'done', payload: null, note: null, done_at: '2025-12-31', done_by: 1 }],
    }))
    m.partnerSharePreview.mockResolvedValue(preview({ stale: true, booked_own: 5500 }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'close_books')

    expect(wrapper.text()).toContain('accounting.closing.close.blocked_partner_share_stale')
    await wrapper.get('[data-test="close-goto-partner-share"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="partner-share-stale"]').exists()).toBe(true)
  })
})
