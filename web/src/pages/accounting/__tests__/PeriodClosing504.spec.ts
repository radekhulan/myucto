import { it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

// ── Mockovaný stav (hoisted, ať na něj mají mock-factory přístup) ─────────────
const m = vi.hoisted(() => ({
  state: vi.fn(),
  preview: vi.fn(),
  runStep: vi.fn(),
  revertStep: vi.fn(),
  listAccounts: vi.fn(),
  start: vi.fn(),
  query: {} as Record<string, string>,
}))

// closingApi — v testu se volá jen state() (na mount); ostatní metody komponenta
// jen referencuje v handlerech (spouští je až akce uživatele), takže stačí vi.fn().
vi.mock('@/api/closing', () => ({
  closingApi: {
    state: m.state,
    runStep: m.runStep,
    revertStep: m.revertStep,
    start: m.start, abort: vi.fn(), fxPreview: vi.fn(), provisionsPreview: vi.fn(),
    estimatesSuggest: vi.fn(), incomeTaxPreview: vi.fn(), smallAssetAccrualPreview: vi.fn(),
    prepaidExpenseAccrualPreview: vi.fn(), profitDistributionPreview: m.preview,
    profitDistribution: vi.fn(), profitDistributionRevert: vi.fn(), createEntry: vi.fn(),
    reverseEntry: vi.fn(), close: vi.fn(), openNext: vi.fn(),
  },
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: { listAccounts: m.listAccounts },
}))

// i18n stub — `t` vrací klíč (na překlady se v testu nespoléháme).
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))

// vue-router — useRoute pro periodId, RouterLink jako jednoduchý stub.
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '1' }, query: m.query }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))

vi.mock('@/stores/auth', () => ({
  // Blok agendy Časové rozlišení (vlastní spec AccrualClosingBlock) tu zůstane skrytý.
  useAuthStore: () => ({ can: () => true, canWrite: () => true, canRead: () => false }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

// formatMoney/formatDate — deterministické (bez Intl), ať asserty čtou syrové hodnoty.
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number | null | undefined) => String(v ?? 0),
  formatDate: (d: string | null | undefined) => String(d ?? ''),
}))

import PeriodClosing from '@/pages/accounting/PeriodClosing.vue'


it('routes the actual period page to the 504 result decision without shareholder fields', async () => {
  m.state.mockResolvedValue({ accounting_framework: 'cz_504', period: { id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'approved', row_version: 1 }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.preview.mockResolvedValue({ accounting_framework: 'cz_504', as_of: '2026-12-31', cells: [], dimension_labels: {}, resources: [], target_roles: [], snapshot_hash: 'test', decision: null, existing_entry_id: null, target_period: { id: 2, fiscal_year: 2026, row_version: 1, starts_on: '2026-01-01', ends_on: '2026-12-31' } })
  const wrapper = mount(PeriodClosing)
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text() === 'accounting.closing.profit_distribution.open')!.trigger('click')
  await flushPromises()
  expect(wrapper.find('[data-testid="result-decision-504"]').exists()).toBe(true)
  expect(wrapper.text()).not.toContain('accounting.closing.profit_distribution.withholding_rate')
  expect(wrapper.text()).not.toContain('accounting.closing.profit_distribution.shareholder_row_hint')
})

it('opens the first-year result decision when starting the closing finds an undecided result', async () => {
  m.state.mockResolvedValue({ accounting_framework: 'cz_504', period: { id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open', row_version: 3 }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.start.mockRejectedValue({ response: { status: 422, data: { error: { code: 'profit_not_distributed', message: 'Synthetic undecided result' } } } })
  m.preview.mockResolvedValue({ accounting_framework: 'cz_504', as_of: '2026-12-31', approved_period: null, source: 'opening', source_fiscal_year: 2025, pending_account: '931',
    cells: [], dimension_labels: {}, resources: [], target_roles: [], snapshot_hash: 'test', decision: null, existing_entry_id: null,
    target_period: { id: 1, fiscal_year: 2026, row_version: 3, starts_on: '2026-01-01', ends_on: '2026-12-31' } })
  const wrapper = mount(PeriodClosing)
  await flushPromises()
  expect(wrapper.find('[data-testid="result-decision-504"]').exists()).toBe(false)
  await wrapper.findAll('button').find(button => button.text() === 'accounting.closing.start')!.trigger('click')
  await flushPromises()
  expect(m.start).toHaveBeenCalledWith(1, 3)
  expect(wrapper.find('[data-testid="result-decision-504"]').exists()).toBe(true)
  expect(wrapper.find('[data-test="result-decision-504-opening-source"]').exists()).toBe(true)
})

it('opens the result decision directly when coming from the tax return', async () => {
  m.state.mockResolvedValue({ accounting_framework: 'cz_504', period: { id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open', row_version: 3 }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.preview.mockResolvedValue({ accounting_framework: 'cz_504', as_of: '2026-12-31', cells: [], dimension_labels: {}, resources: [], target_roles: [], snapshot_hash: 'test', decision: null, existing_entry_id: null,
    target_period: { id: 1, fiscal_year: 2026, row_version: 3, starts_on: '2026-01-01', ends_on: '2026-12-31' } })
  m.query.decision = '1'
  try {
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    expect(wrapper.find('[data-testid="result-decision-504"]').exists()).toBe(true)
  } finally { delete m.query.decision }
})

it('keeps the reason on the card when the previous year is not approved yet', async () => {
  m.state.mockResolvedValue({ accounting_framework: 'cz_504', period: { id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open', row_version: 3 }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'profit_distribution_requires_approved_period', message: 'Synthetic approval reason' } } } })
  m.query.decision = '1'
  try {
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    const blocked = wrapper.get('[data-test="profit-distribution-blocked"]')
    expect(blocked.text()).toContain('Synthetic approval reason')
    expect(blocked.getComponent({ name: 'RouterLink' }).props('to')).toEqual({ name: 'accounting-periods' })
  } finally { delete m.query.decision }
})

it('points to the framework conversion when the pending result comes from a 500 to 504 conversion', async () => {
  m.state.mockResolvedValue({ accounting_framework: 'cz_504', period: { id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open', row_version: 3 }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'accounting_framework_transition_not_supported', message: 'Synthetic transition' } } } })
  m.query.decision = '1'
  try {
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    const blocked = wrapper.get('[data-test="profit-distribution-blocked"]')
    expect(blocked.text()).toContain('accounting.closing.profit_distribution.after_conversion')
    expect(blocked.getComponent({ name: 'RouterLink' }).props('to')).toEqual({ name: 'accounting-framework-conversion' })
  } finally { delete m.query.decision }
})

it('does not blame the user when the year is closed after the decision was recorded', async () => {
  const period = { id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', row_version: 3 }
  m.state.mockResolvedValueOnce({ accounting_framework: 'cz_504', period: { ...period, status: 'open' }, steps: [] })
    .mockResolvedValue({ accounting_framework: 'cz_504', period: { ...period, status: 'closed' }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.preview.mockResolvedValue({ accounting_framework: 'cz_504', as_of: '2026-12-31', cells: [], dimension_labels: {}, resources: [], target_roles: [], snapshot_hash: 'test', decision: null, existing_entry_id: null,
    target_period: { ...period } })
  m.query.decision = '1'
  try {
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await (wrapper.vm as unknown as { load: () => Promise<void> }).load()
    await flushPromises()
    expect(wrapper.find('[data-test="profit-distribution-card"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="decision-target-closed"]').exists()).toBe(false)
  } finally { delete m.query.decision }
})

it.each(['closed', 'reviewed', 'approved'])('explains that the decision can no longer be recorded in a %s year', async (status) => {
  m.state.mockResolvedValue({ accounting_framework: 'cz_504', period: { id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', status, row_version: 3 }, steps: [] })
  m.listAccounts.mockResolvedValue([])
  m.preview.mockClear()
  m.query.decision = '1'
  try {
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    expect(wrapper.find('[data-test="decision-target-closed"]').exists()).toBe(true)
    expect(m.preview).not.toHaveBeenCalled()
  } finally { delete m.query.decision }
})

const pending504 = (over: Record<string, unknown> = {}) => ({
  accounting_framework: 'cz_504', row_version: 4, can_close: false, close_blockers: [],
  period: { id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'closing', row_version: 4 },
  steps: ['precheck', 'fx_revaluation', 'estimates', 'deferrals', 'income_tax'].map(step_key => ({ step_key, status: 'done', payload: null }))
    .concat([{ step_key: 'provisions', status: 'pending', payload: null }]),
  ...over,
})
const stubs = { LegalProvisions504: true, AssetReserve504: true }

it('lets a nonprofit confirm or skip the provisions step that closing the books requires', async () => {
  m.state.mockResolvedValue(pending504())
  m.listAccounts.mockResolvedValue([])
  m.runStep.mockResolvedValue({})
  const wrapper = mount(PeriodClosing, { global: { stubs } })
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text().includes('accounting.closing.steps.close_books.title'))!.trigger('click')
  await wrapper.get('[data-test="close-goto-provisions"]').trigger('click')
  expect(wrapper.find('[data-test="provisions504-confirm"]').exists()).toBe(true)
  await wrapper.get('[data-test="provisions504-skip"]').trigger('click')
  await flushPromises()
  expect(m.runStep).toHaveBeenCalledWith(1, 'provisions', { row_version: 4, status: 'skipped' })
})

it('offers only the confirmation once a legal reserve decision is recorded in the step', async () => {
  const state = pending504()
  m.state.mockResolvedValue({ ...state, steps: state.steps.map(step => step.step_key === 'provisions' ? { ...step, payload: { entries: [{ entry_id: 5 }] } } : step) })
  m.listAccounts.mockResolvedValue([])
  const wrapper = mount(PeriodClosing, { global: { stubs } })
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text().includes('accounting.closing.steps.provisions.title'))!.trigger('click')
  expect(wrapper.find('[data-test="provisions504-confirm"]').exists()).toBe(true)
  expect(wrapper.find('[data-test="provisions504-skip"]').exists()).toBe(false)
})

it('links the missing tax assessment straight from closing the books', async () => {
  m.state.mockResolvedValue(pending504({ close_blockers: ['nonprofit_tax_assessment'] }))
  m.listAccounts.mockResolvedValue([])
  const wrapper = mount(PeriodClosing, { global: { stubs } })
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text().includes('accounting.closing.steps.close_books.title'))!.trigger('click')
  const link = wrapper.findAllComponents({ name: 'RouterLink' }).find(item => item.attributes('data-test') === 'close-goto-assessment')!
  expect(link.props('to')).toMatchObject({ name: 'accounting-nonprofit-tax', params: { id: 1 } })
})
