import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { h, KeepAlive, ref } from 'vue'
import type { ClosingState, ClosingStep, DeferredTaxPreview, IncomeTaxPreview } from '@/api/closing'

const m = vi.hoisted(() => ({
  state: vi.fn(),
  runStep: vi.fn(),
  revertStep: vi.fn(),
  deferredTaxPreview: vi.fn(),
  incomeTaxPreview: vi.fn(),
  monthlyCheck: vi.fn(),
  provisionsPreview: vi.fn(),
  smallAssetAccrualPreview: vi.fn(),
  listAccounts: vi.fn(),
}))

vi.mock('@/api/closing', () => ({
  closingApi: {
    state: m.state,
    runStep: m.runStep,
    revertStep: m.revertStep,
    deferredTaxPreview: m.deferredTaxPreview,
    incomeTaxPreview: m.incomeTaxPreview, monthlyCheck: m.monthlyCheck,
    start: vi.fn(), abort: vi.fn(), fxPreview: vi.fn(), provisionsPreview: m.provisionsPreview,
    estimatesSuggest: vi.fn(), smallAssetAccrualPreview: m.smallAssetAccrualPreview,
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
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))

vi.mock('@/stores/auth', () => ({
  // Blok agendy Časové rozlišení (vlastní spec AccrualClosingBlock) tu zůstane skrytý.
  useAuthStore: () => ({ can: () => true, canWrite: () => true, canRead: () => false }),
}))

vi.mock('@/components/ai/AiAssistantContextButton.vue', () => ({ default: { template: '<span />' } }))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number | null | undefined) => String(v ?? 0),
  formatDate: (d: string | null | undefined) => String(d ?? ''),
}))

import { closingApi } from '@/api/closing'
import PeriodClosing from '@/pages/accounting/PeriodClosing.vue'

const ORDER_500 = [
  'precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions',
  'income_tax', 'deferred_tax', 'stock', 'close_books', 'open_next',
]

function makeState(overrides: Partial<ClosingState> = {}): ClosingState {
  return {
    step_order: ORDER_500,
    period: { id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'closing', row_version: 7 },
    steps: [],
    stock_step_required: false,
    depreciation_step_required: false,
    can_close: true,
    ...overrides,
  } as unknown as ClosingState
}

function preview(overrides: Partial<DeferredTaxPreview> = {}): DeferredTaxPreview {
  return {
    as_of: '2025-12-31',
    period: { id: 1, fiscal_year: 2025 },
    taxpayer_type: 'po',
    applicable: true,
    computation: {
      rate: 0.21, rate_year: 2026, rate_is_fallback: false,
      titles: [{ key: 'assets', label: 'Dlouhodobý majetek', difference: 100000, kind: 'taxable' }],
      net_difference: 100000, deferred_tax: 21000, kind: 'liability', requires_prudence_check: false, warnings: [],
    },
    balance_481: -5000,
    balance_592: 0,
    movement: 16000,
    existing_entry_id: null,
    existing_amount: null,
    ...overrides,
  }
}

async function select(wrapper: ReturnType<typeof mount>, key: string) {
  const btn = wrapper.findAll('button').find(b => new RegExp(`steps\\.${key}\\.title`).test(b.text()))
  expect(btn).toBeTruthy()
  await btn!.trigger('click')
  await flushPromises()
}

describe('PeriodClosing.vue - daň z příjmů a odložená daň', () => {
  beforeEach(() => {
    for (const fn of Object.values(m)) fn.mockReset()
    m.listAccounts.mockResolvedValue([])
    m.runStep.mockResolvedValue({})
    m.incomeTaxPreview.mockResolvedValue(null)
    m.monthlyCheck.mockRejectedValue(new Error('Synthetic'))
  })

  it('u 500 nabízí volitelnou odloženou daň hned po splatné dani a zaúčtuje navrženou částku', async () => {
    m.state.mockResolvedValue(makeState())
    m.deferredTaxPreview.mockResolvedValue(preview())
    const wrapper = mount(PeriodClosing)
    await flushPromises()

    const keys = wrapper.findAll('button').map(b => b.text().match(/steps\.(\w+)\.title/)?.[1]).filter(Boolean)
    expect(keys.indexOf('deferred_tax')).toBe(keys.indexOf('income_tax') + 1)

    await select(wrapper, 'deferred_tax')
    expect(m.deferredTaxPreview).toHaveBeenCalledWith(1)
    expect(wrapper.text()).toContain('accounting.closing.steps.deferred_tax.description_500')
    expect(wrapper.text()).toContain('accounting.closing.deferred_tax500.hint')
    expect(wrapper.text()).toContain('Dlouhodobý majetek')

    await wrapper.get('[data-test="deferred-tax-500-book"]').trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'deferred_tax', { row_version: 7, amount: 16000 })
  })

  it('opakované zaúčtování navrhne celou částku, ne nulový rozdíl proti vlastnímu zápisu', async () => {
    const done: ClosingStep = { step_key: 'deferred_tax', status: 'done', payload: { amount: 16000, document_no: 'UZ-1' } as unknown as ClosingStep['payload'], note: null, done_at: '2025-12-31', done_by: 1 }
    m.state.mockResolvedValue(makeState({ steps: [done] }))
    m.deferredTaxPreview.mockResolvedValue(preview({ balance_481: -21000, movement: 0, existing_entry_id: 9, existing_amount: 16000 }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'deferred_tax')

    await wrapper.get('[data-test="deferred-tax-500-book"]').trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'deferred_tax', { row_version: 7, amount: 16000 })
  })

  it('přeskočení odložené daně jde přes potvrzení kroku', async () => {
    m.state.mockResolvedValue(makeState())
    m.deferredTaxPreview.mockResolvedValue(preview())
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'deferred_tax')

    await wrapper.get('[data-test="deferred-tax-500-skip"]').trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'deferred_tax', { row_version: 7, status: 'skipped' })
  })

  it('pohledávku nepošle bez potvrzení posouzení, s ním ano', async () => {
    m.state.mockResolvedValue(makeState())
    m.deferredTaxPreview.mockResolvedValue(preview({ movement: -3000 }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'deferred_tax')

    await wrapper.get('[data-test="deferred-tax-500-prudence"] input').setValue(true)
    await wrapper.get('[data-test="deferred-tax-500-book"]').trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'deferred_tax', { row_version: 7, amount: -3000, prudence_confirmed: true })
  })

  it('daň k přepočtu ukáže v kroku daně i u uzavření knih a jde potvrdit beze změny', async () => {
    const tax: ClosingStep = { step_key: 'income_tax', status: 'done', payload: { amount: 1000 } as unknown as ClosingStep['payload'], note: null, done_at: '2025-12-31', done_by: 1 }
    m.state.mockResolvedValue(makeState({
      steps: [tax],
      can_close: false,
      income_tax_stale: { caused_by: ['stock'], at: '2026-01-10 10:00:00' },
    }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()

    await select(wrapper, 'close_books')
    expect(wrapper.text()).toContain('accounting.closing.close.blocked_income_tax_stale')

    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-stale"]').text()).toContain('accounting.closing.income_tax.stale')
    await wrapper.get('[data-test="income-tax-stale-confirm"]').trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'income_tax', { row_version: 7, status: 'done' })
  })

  it('chybějící posouzení vysvětlí u uzavření knih místo obecné hlášky', async () => {
    m.state.mockResolvedValue(makeState({ can_close: false, close_blockers: ['nonprofit_tax_assessment'] }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'close_books')
    expect(wrapper.text()).toContain('accounting.closing.close.blocked_assessment')
    expect(wrapper.text()).not.toContain('accounting.closing.close.blocked_steps')
  })

  it('zbytek po převzaté uzávěrce vysvětlí u uzavření knih i s účty', async () => {
    m.state.mockResolvedValue(makeState({
      can_close: false, closing_taken_over: true,
      close_blockers: ['closing_taken_over_residual'], taken_over_residual_accounts: ['518', '321'],
    }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'close_books')
    expect(wrapper.text()).toContain('accounting.closing.close.blocked_taken_over_residual')
    expect(wrapper.text()).not.toContain('accounting.closing.close.blocked_assessment')
  })

  function taxPreview(overrides: Partial<IncomeTaxPreview> = {}): IncomeTaxPreview {
    return {
      as_of: '2025-12-31', period: { id: 1, fiscal_year: 2025 }, suggested_amount: 691950,
      suggested_source: 'finalized_return', has_finalized_return: true, taxpayer_type: 'po', applicable: true,
      rate_hint: 0.21, balance_341: -691950, balance_591: 691950, booked_amount: 0, booked_outside_wizard: 0,
      closing_taken_over: false, existing_entry_id: null, existing_amount: null, ...overrides,
    }
  }

  it('neúplné podklady posouzení 504 řeší proklikem na zjištění podkladů a nastavení dimenzí', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'nonprofit_dppo_sources_incomplete', message: 'Synthetic incomplete sources' } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-unavailable-hint"]').text()).toBe('accounting.closing.income_tax.nonprofit_sources_hint')
    const links = wrapper.findAllComponents({ name: 'RouterLink' })
    const fix = links.find(link => link.attributes('data-test') === 'income-tax-unavailable-fix')
    expect(fix?.props('to')).toEqual({ name: 'accounting-nonprofit-tax', params: { id: 1 }, query: { findings: '1' } })
    expect(links.find(link => link.attributes('data-test') === 'income-tax-unavailable-dimensions')?.props('to')).toEqual({ name: 'company-dimensions' })
    expect(links.find(link => link.attributes('data-test') === 'income-tax-unavailable-bulk')?.props('to'))
      .toEqual({ name: 'accounting-nonprofit-tax', params: { id: 1 }, query: { findings: '1', bulk: '1' } })
  })

  it.each([
    ['nonprofit_dppo_assessment_required', true, true], ['nonprofit_dppo_j6_receipt_invalid', true, true],
    ['nonprofit_dppo_legal_profile_required', false, false], ['nonprofit_dppo_profile_conflict', false, true],
    ['nonprofit_dppo_statement_reconciliation_failed', false, false],
  ])('radu potvrdit posouzení ukáže jen u důvodu, který potvrzení řeší, a odmítnuté posouzení pošle ověřit: %s', async (code, hint, verify) => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code, message: 'Synthetic' } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-unavailable"]').text()).toContain('accounting.closing.income_tax.suggestion_unavailable')
    const text = wrapper.find('[data-test="income-tax-unavailable-hint"]')
    expect(text.exists() ? text.text() : null).toBe(hint ? 'accounting.closing.income_tax.nonprofit_assessment_hint' : null)
    // Bez příznaku by stránka ukázala odmítnuté posouzení jako hotové.
    const fix = wrapper.findAllComponents({ name: 'RouterLink' }).find(link => link.attributes('data-test') === 'income-tax-unavailable-fix')
    expect(fix?.props('to')).toEqual({ name: 'accounting-nonprofit-tax', params: { id: 1 }, query: verify ? { verify: '1' } : {} })
  })

  it('odkaz na posouzení v záhlaví chce ověření, jen když průvodce o odmítnutí už ví', async () => {
    const check = (code: string | null) => ({ key: 'nonprofit_tax_assessment', severity: 'warning', ok: code === null,
      value: { applicable: true, complete: code === null, findings: code ? [{ code }] : [] } })
    const link = async ({ snapshot = null, live, blocked = false, tax }: { snapshot?: string | null; live?: string | null; blocked?: boolean; tax?: Partial<IncomeTaxPreview> }) => {
      m.state.mockResolvedValue(makeState({ accounting_framework: 'cz_504', close_blockers: blocked ? ['nonprofit_tax_assessment'] : [],
        steps: [{ step_key: 'precheck', status: 'done', payload: { checks: [check(snapshot)] } }] } as unknown as Partial<ClosingState>))
      if (live === 'offline') m.monthlyCheck.mockRejectedValue(new Error('Synthetic'))
      else m.monthlyCheck.mockResolvedValue({ checks: [check(live ?? null)] })
      m.incomeTaxPreview.mockClear()
      m.incomeTaxPreview.mockResolvedValue(taxPreview(tax))
      const wrapper = mount(PeriodClosing, { global: { stubs: { FxRevaluation504: true, CheckFindings: true } } })
      await flushPromises()
      expect(m.incomeTaxPreview).not.toHaveBeenCalled()
      if (live !== undefined) { await select(wrapper, 'precheck'); expect(m.monthlyCheck).toHaveBeenCalled() }
      if (tax) await select(wrapper, 'income_tax')
      const to = wrapper.findAllComponents({ name: 'RouterLink' }).find(item => item.attributes('data-test') === 'tax-assessment-link')?.props('to')
      wrapper.unmount()
      return to
    }
    const plain = { name: 'accounting-nonprofit-tax', params: { id: 1 }, query: {} }, doubt = { ...plain, query: { verify: '1' } }
    const stale = 'assessment_prior_year_stale'
    const unavailable = (code: string) => ({ suggested_amount: null, suggested_source: null, has_finalized_return: false, suggested_unavailable: { code, message: 'Synthetic' } })
    expect(await link({})).toEqual(plain)
    expect(await link({ snapshot: stale, blocked: true })).toEqual(doubt)
    // Odmítnuté až po čistých kontrolách.
    expect(await link({ blocked: true })).toEqual(doubt)
    // Posouzení potvrzené až po kontrolách: snímek ještě hlásí nález, uzavření už neblokuje.
    expect(await link({ snapshot: 'assessment_missing' })).toEqual(plain)
    // Živé kontroly mají přednost před snímkem.
    expect(await link({ snapshot: stale, live: null, blocked: true })).toEqual(plain)
    expect(await link({ live: stale })).toEqual(doubt)
    expect(await link({ live: 'missing_activity', blocked: true })).toEqual(plain)
    expect(await link({ tax: unavailable('nonprofit_dppo_j6_receipt_invalid') })).toEqual(doubt)
    expect(await link({ tax: unavailable('nonprofit_dppo_sources_incomplete') })).toEqual(plain)
    // Bez živých kontrol rozhoduje blokace uzavření; uzavřené období ji nemá.
    expect(await link({ live: 'offline', blocked: true })).toEqual(doubt)
    expect(await link({ snapshot: stale, live: 'offline' })).toEqual(plain)
    // Dřív spočítaná daň pozdější odmítnutí nepřebije.
    expect(await link({ live: stale, tax: { suggested_source: 'computed_from_assessment' } })).toEqual(doubt)
  })

  it('po návratu z opravy podkladů obnoví návrh daně a zachová ruční částku', async () => {
    m.state.mockResolvedValue(makeState())
    const blocked = taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'nonprofit_dppo_sources_incomplete', message: 'Synthetic incomplete sources' } })
    const ready = taxPreview({ suggested_amount: 2100, suggested_unavailable: null })
    m.incomeTaxPreview.mockResolvedValueOnce(blocked).mockResolvedValueOnce(blocked).mockResolvedValue(ready)
    const visible = ref(true)
    const wrapper = mount({ render: () => h(KeepAlive, null, () => visible.value ? h(PeriodClosing) : null) })
    const comeBack = async () => { visible.value = false; await flushPromises(); visible.value = true; await flushPromises() }
    await flushPromises()
    await comeBack()
    expect(m.incomeTaxPreview).not.toHaveBeenCalled()
    await select(wrapper, 'income_tax')
    const amount = () => wrapper.get<HTMLInputElement>('input[type="number"]')
    await amount().setValue(777)
    await comeBack()
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(true)
    // Oprava v jiné záložce prohlížeče: stránka zůstala otevřená, vrátí se jen viditelnost.
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(false)
    expect(Number(amount().element.value)).toBe(777)
    await comeBack()
    document.dispatchEvent(new Event('visibilitychange'))
    visible.value = false
    await flushPromises()
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.incomeTaxPreview).toHaveBeenCalledTimes(3)
    wrapper.unmount()
  })

  it('obnova návrhu daně na pozadí chybu nehlásí a běžící načtení nezneplatní', async () => {
    m.state.mockResolvedValue(makeState())
    const blocked = (message: string) => taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'nonprofit_dppo_sources_incomplete', message } })
    m.incomeTaxPreview.mockResolvedValueOnce(blocked('Synthetic'))
    const wrapper = mount(PeriodClosing)
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    await flushPromises()
    await select(wrapper, 'income_tax')
    m.state.mockClear()
    m.incomeTaxPreview.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'version_conflict' } } } })
    await back()
    expect(m.state).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(true)
    // Běžící načtení druhý návrat nezdvojí ani nezneplatní.
    let release!: (value: IncomeTaxPreview) => void
    m.incomeTaxPreview.mockClear().mockImplementationOnce(() => new Promise(resolve => { release = resolve })).mockRejectedValue({})
    await back()
    await back()
    expect(m.incomeTaxPreview).toHaveBeenCalledTimes(1)
    release(taxPreview({ suggested_amount: 2100, suggested_unavailable: null }))
    await flushPromises()
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it.each(['odpověď', 'chyba'])('pozdní %s obnovy na pozadí nepřepíše návrh načtený po akci uživatele', async (late) => {
    m.state.mockResolvedValue(makeState())
    const blocked = (message: string) => taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'nonprofit_dppo_sources_incomplete', message } })
    m.incomeTaxPreview.mockResolvedValueOnce(blocked('Synthetic'))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    let settle!: { resolve: (value: IncomeTaxPreview) => void; reject: (error: unknown) => void }
    m.incomeTaxPreview.mockImplementationOnce(() => new Promise((resolve, reject) => { settle = { resolve, reject } }))
      .mockResolvedValueOnce(taxPreview({ suggested_amount: 2100, suggested_unavailable: null }))
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    await (wrapper.vm as unknown as { loadIncomeTax: () => Promise<void> }).loadIncomeTax()
    m.state.mockClear()
    if (late === 'chyba') settle.reject({ response: { status: 409, data: { error: { code: 'version_conflict' } } } })
    else settle.resolve(blocked('Late'))
    await flushPromises()
    expect(m.state).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('jiný důvod bez návrhu daně mimo posouzení 504 proklik nenabízí', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'dppo_inputs_missing', message: 'Synthetic' } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="income-tax-unavailable-fix"]').exists()).toBe(false)
  })

  it('v již schváleném období nenabídne k 931 rozhodnutí za další rok', async () => {
    const state = makeState({ accounting_framework: 'cz_504' })
    state.period.status = 'approved'
    m.state.mockResolvedValue(state)
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'statement_result_pending_approval_unresolved', message: 'Synthetic pending result' } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="income-tax-unavailable-decision"]').exists()).toBe(false)
  })

  it('po rozhodnutí o 931 obnoví návrh daně a po stornu zachová ruční částku i činnost', async () => {
    m.state.mockResolvedValue(makeState({ accounting_framework: 'cz_504' }))
    const pending = taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false, activity_required: true,
      suggested_unavailable: { code: 'statement_result_pending_approval_unresolved', message: 'Synthetic pending result' } })
    m.incomeTaxPreview.mockResolvedValue(pending)
    vi.mocked(closingApi.profitDistributionPreview).mockResolvedValueOnce({
      accounting_framework: 'cz_504', as_of: '2025-01-01', approved_period: null, source: 'opening',
      target_period: { id: 1, fiscal_year: 2025, row_version: 7, starts_on: '2025-01-01', ends_on: '2025-12-31' },
      available_profit: 100, pending_account: '931', cells: [], resources: [], dimension_labels: {}, snapshot_hash: 'test',
      target_roles: [], existing_entry_id: null, decision: null,
    })
    const wrapper = mount(PeriodClosing, { global: { stubs: { ResultDecision504: true } } })
    await flushPromises()
    await select(wrapper, 'income_tax')
    await wrapper.get('[data-test="income-tax-unavailable-decision"]').trigger('click')
    await flushPromises()
    expect(closingApi.profitDistributionPreview).toHaveBeenCalledWith(1)
    m.incomeTaxPreview.mockResolvedValueOnce(taxPreview({ suggested_source: 'computed_from_assessment', has_finalized_return: false, activity_required: true }))
    wrapper.getComponent({ name: 'ResultDecision504' }).vm.$emit('updated')
    await flushPromises()
    expect(wrapper.find('[data-test="income-tax-unavailable"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="income-tax-from-assessment"]').text()).toContain('691950')
    const amount = () => wrapper.get<HTMLInputElement>('input[type="number"]')
    const activity = () => wrapper.get<HTMLInputElement>('input[value="economic"]')
    expect(amount().element.value).toBe('691950')
    await amount().setValue('9200')
    await activity().setValue(true)
    await select(wrapper, 'precheck')
    wrapper.getComponent({ name: 'ResultDecision504' }).vm.$emit('updated')
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.find('[data-test="income-tax-unavailable-decision"]').exists()).toBe(true)
    expect(amount().element.value).toBe('9200')
    expect(activity().element.checked).toBe(true)
  })

  it('neplatné volby přiznání řeší proklikem do přiznání, ne do posouzení 504', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_amount: null, suggested_source: null, has_finalized_return: false,
      suggested_unavailable: { code: 'nonprofit_dppo_reduction_invalid', message: 'Synthetic', origin: 'return_inputs' } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.find('[data-test="income-tax-unavailable-return-hint"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="income-tax-unavailable-fix"]').exists()).toBe(false)
    const link = wrapper.findAllComponents({ name: 'RouterLink' }).find(l => l.attributes('data-test') === 'income-tax-unavailable-return')
    expect(link?.props('to')).toEqual({ name: 'reports-income-tax', query: { year: '2025', type: 'po', tab: 'upravy' } })
  })

  it('u dopočtu řekne, ze kterých voleb přiznání vychází a proč by je finalizace odmítla', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_source: 'computed_from_ledger', has_finalized_return: false,
      suggested_inputs: { variant: 'opravne', variant_seq: 0, status: 'draft', problem: { code: 'synthetic', message: 'Synthetic' } } }))
    let wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-inputs"]').text()).toBe('accounting.closing.income_tax.inputs_used_draft')
    expect(wrapper.get('[data-test="income-tax-inputs-problem"]').getComponent({ name: 'RouterLink' }).props('to'))
      .toEqual({ name: 'reports-income-tax', query: { year: '2025', type: 'po', variant: 'opravne', tab: 'upravy' } })

    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_source: 'computed_from_ledger', has_finalized_return: false, suggested_inputs: null }))
    wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-inputs"]').text()).toBe('accounting.closing.income_tax.inputs_none')
    expect(wrapper.find('[data-test="income-tax-inputs-problem"]').exists()).toBe(false)
  })

  it.each([
    ['radne', 1, {}], ['dodatecne', 2, { variant: 'dodatecne', seq: '2' }],
  ] as const)('odkaz k volbám otevře přiznání, ze kterého dopočet vychází: %s', async (variant, variant_seq, target) => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ suggested_source: 'computed_from_ledger', has_finalized_return: false,
      suggested_inputs: { variant, variant_seq, status: 'draft', problem: { code: 'synthetic', message: 'Synthetic' } } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-inputs-problem"]').getComponent({ name: 'RouterLink' }).props('to'))
      .toEqual({ name: 'reports-income-tax', query: { year: '2025', type: 'po', ...target, tab: 'upravy' } })
  })

  it('v roce s převzatou uzávěrkou daň jen potvrdí, nový předpis nenabídne', async () => {
    m.state.mockResolvedValue(makeState({ closing_taken_over: true }))
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ closing_taken_over: true, booked_amount: 691950, booked_outside_wizard: 691950 }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-booked-outside"]').text()).toContain('accounting.closing.income_tax.booked_taken_over')
    expect(wrapper.find('[data-test="income-tax-book"]').exists()).toBe(false)
    const confirmBtn = wrapper.get('[data-test="income-tax-confirm-booked"]')
    expect(confirmBtn.text()).toContain('accounting.closing.income_tax.confirm_taken_over')
    await confirmBtn.trigger('click')
    await flushPromises()
    expect(m.runStep).toHaveBeenCalledWith(1, 'income_tax', { row_version: 7, status: 'done' })
  })

  it('daň zaúčtovanou ručním zápisem nezdvojí, nabídne potvrzení', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ booked_amount: 691950, booked_outside_wizard: 691950 }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-booked-outside"]').text()).toContain('accounting.closing.income_tax.booked_outside')
    expect(wrapper.get('[data-test="income-tax-confirm-booked"]').text()).toContain('accounting.closing.income_tax.confirm_booked')
    expect(wrapper.find('[data-test="income-tax-book"]').exists()).toBe(false)
  })

  it('drobný rozdíl VH proti přiznání bez dopadu na daň ukáže jen jako informaci', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview({ return_books: { current: false, reason: 'vh_differs_tax_same', vh_difference: 7.95 } }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.get('[data-test="income-tax-return-vh-differs"]').text()).toContain('accounting.closing.income_tax.return_vh_differs')
    expect(wrapper.find('[data-test="income-tax-book"]').exists()).toBe(true)
  })

  it('bez daně zaúčtované jinde nabízí běžné zaúčtování', async () => {
    m.state.mockResolvedValue(makeState())
    m.incomeTaxPreview.mockResolvedValue(taxPreview())
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'income_tax')
    expect(wrapper.find('[data-test="income-tax-booked-outside"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="income-tax-book"]').exists()).toBe(true)
  })

  it('odklad drobného majetku zaúčtovaný jiným zápisem ukáže a znovu ho nenabídne zaúčtovat', async () => {
    m.state.mockResolvedValue(makeState())
    m.smallAssetAccrualPreview.mockResolvedValue({
      as_of: '2025-12-31', period: { id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' },
      mode: 'flat_pct', pct: 50, period_days: 365, items: [], total: 90140.47, materiality: null,
      cards_total: 179271.85, breakdown_501_small_asset: 180280.94, cards_vs_501_diff: -1009.09, existing: null,
      booked_outside: { amount: 90141, entries: [{ entry_id: 5, document_no: 'INT 19', entry_date: '2025-12-31', amount: 90141 }] },
      closing_taken_over: false, post_blocked: 'booked_outside',
    })
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'deferrals')
    expect(wrapper.get('[data-test="small-asset-post-blocked"]').text()).toContain('accounting.closing.small_asset.booked_outside')
    expect(wrapper.find('[data-test="small-asset-post"]').exists()).toBe(false)
  })

  it('převzatou uzávěrku ohlásí bannerem i se zmrazenými dimenzemi', async () => {
    m.state.mockResolvedValue(makeState({ closing_taken_over: true }))
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    const banner = wrapper.get('[data-test="closing-taken-over"]').text()
    expect(banner).toContain('accounting.closing.taken_over.title')
    expect(banner).toContain('accounting.closing.taken_over.dimensions')
  })

  it('bez převzaté uzávěrky banner nezobrazí', async () => {
    m.state.mockResolvedValue(makeState())
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    expect(wrapper.find('[data-test="closing-taken-over"]').exists()).toBe(false)
  })
})

describe('PeriodClosing.vue - opravné položky', () => {
  beforeEach(() => {
    for (const fn of Object.values(m)) fn.mockReset()
    m.listAccounts.mockResolvedValue([])
    m.runStep.mockResolvedValue({})
    m.monthlyCheck.mockRejectedValue(new Error('Synthetic'))
    m.state.mockResolvedValue(makeState())
    m.provisionsPreview.mockResolvedValue({
      as_of: '2025-12-31',
      items: [{
        invoice_id: 5, document_no: 'FV-5', partner_name: 'Test s.r.o.', due_date: '2024-01-31', months_overdue: 23, remaining: 60000,
        legal_section: '8a', suggested_legal_pct: 0.5, suggested_legal_amount: 30000, suggested_acct_amount: 0,
        existing: { entry_id: 9, legal_amount: 30000, acct_amount: 0, legal_section: '8a' },
      }],
      pagination: { page: 1, per_page: 50, total: 1 },
    })
  })

  async function openProvisions() {
    const wrapper = mount(PeriodClosing)
    await flushPromises()
    await select(wrapper, 'provisions')
    return wrapper
  }
  const book = async (wrapper: ReturnType<typeof mount>) => {
    await wrapper.findAll('button').find(b => b.text().includes('provisions.book_page'))!.trigger('click')
    await flushPromises()
  }

  it('nečitelnou částku neodešle jako nulu, která by zápis zrušila', async () => {
    const wrapper = await openProvisions()
    const field = wrapper.get('[data-testid="provision-legal-5"]')
    Object.defineProperty(field.element, 'validity', { configurable: true, value: { badInput: true } })
    await field.setValue('')
    await book(wrapper)
    expect(m.runStep).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('accounting.closing.provisions.not_number')

    Object.defineProperty(field.element, 'validity', { configurable: true, value: { badInput: false } })
    await field.setValue('25000')
    await book(wrapper)
    expect(m.runStep).toHaveBeenCalledWith(1, 'provisions', expect.objectContaining({
      items: [{ invoice_id: 5, document_no: 'FV-5', legal_amount: 25000, acct_amount: 0, legal_section: '8a' }],
    }))
  })

  it('částku odmítnutou serverem označí u pole, dokud ji účetní neopraví', async () => {
    m.runStep.mockRejectedValue({ response: { status: 422, data: { error: { code: 'provisions_invalid', message: 'x', fields: { 'items.0.legal_amount': ['Částku zadejte kladně, nebo nulu.'] } } } } })
    const wrapper = await openProvisions()
    const field = wrapper.get('[data-testid="provision-legal-5"]')
    await field.setValue('-1')
    await book(wrapper)
    expect(wrapper.text()).toContain('Částku zadejte kladně, nebo nulu.')
    await field.setValue('1')
    expect(wrapper.text()).not.toContain('Částku zadejte kladně, nebo nulu.')
  })
})
