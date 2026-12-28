import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { h, KeepAlive, reactive, ref } from 'vue'
import type { PreFinalizeCheckResult, TaxReturnState, taxReturnApi } from '@/api/taxReturn'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

// Každý nález předfinalizační kontroly DPPO má v UI cestu k vyřešení: odkaz nebo akci.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  texts: [] as Array<[string, unknown]>,
  listPeriods: vi.fn(),
  canRead: true,
  denied: '',
  deniedWrite: '',
  saveInputs: vi.fn(),
  finalize: vi.fn(),
  reopen: vi.fn(),
  taxpayerType: 'po' as 'po' | 'fo',
  get: vi.fn(),
  prefinalizeCheck: vi.fn<typeof taxReturnApi.prefinalizeCheck>(),
  saveOpeningLoss: vi.fn(),
  replace: vi.fn(),
  download: vi.fn(),
  reportPdfUrl: vi.fn(),
  generateAdvances: vi.fn(),
  updateAdvanceAmount: vi.fn(),
  unconfirmAdvance: vi.fn(),
  matchAdvances: vi.fn(),
  generateAdvancesForPeriod: vi.fn(),
  confirmAllAdvances: vi.fn(),
  confirmAdvance: vi.fn(),
  createAdvanceOverride: vi.fn(),
  updateAdvanceOverrideEntry: vi.fn(),
  deleteAdvanceOverrideEntry: vi.fn(),
  advances: vi.fn(),
}))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    saveInputs: m.saveInputs,
    finalize: m.finalize,
    reopen: m.reopen,
    generateAdvances: m.generateAdvances,
    updateAdvanceAmount: m.updateAdvanceAmount,
    unconfirmAdvance: m.unconfirmAdvance,
    matchAdvances: m.matchAdvances,
    generateAdvancesForPeriod: m.generateAdvancesForPeriod,
    confirmAllAdvances: m.confirmAllAdvances,
    confirmAdvance: m.confirmAdvance,
    createAdvanceOverride: m.createAdvanceOverride,
    updateAdvanceOverrideEntry: m.updateAdvanceOverrideEntry,
    deleteAdvanceOverrideEntry: m.deleteAdvanceOverrideEntry,
    prefinalizeCheck: m.prefinalizeCheck,
    saveOpeningLoss: m.saveOpeningLoss,
    deleteOpeningLoss: vi.fn(),
    reportPdfUrl: m.reportPdfUrl,
    xmlUrl: () => '/api/tax-return/po/2025/xml',
    previewXmlUrl: () => '/api/tax-return/fo/2025/xml/preview',
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: m.advances,
    insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: m.listPeriods } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => {
    const err = e as { message?: string, response?: { data?: { error?: { message?: string } } } } | undefined
    return String(err?.response?.data?.error?.message ?? err?.message ?? e)
  },
  apiErrorCode: (e: unknown) => String((e as { code?: string })?.code ?? ''),
  accountingPeriodRoute: (fiscalYear?: number) => ({ name: 'accounting-periods', query: { fiscal_year: String(fiscalYear) } }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayerType } }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: (key: string) => m.canRead && key !== m.denied, canWrite: (key: string) => key !== m.deniedWrite }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => m.route,
  useRouter: () => ({ replace: m.replace, push: vi.fn() }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/composables/useYearOptions', async () => {
  const { computed } = await import('vue')
  return { useYearOptions: (_source: string, year: { value: number }) => computed(() => [...new Set([2026, 2025, year.value])]) }
})
// Částečný mock: `createI18n` potřebuje useFormat, `t` vrací klíč.
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return {
    ...actual,
    useI18n: () => ({
      t: (key: string, params?: unknown) => { m.texts.push([key, params]); return key },
      tm: () => [],
      rt: (v: unknown) => String(v),
      te: () => false,
      locale: { value: 'cs' },
    }),
  }
})

import IncomeTaxReport from '@/pages/reports/IncomeTaxReport.vue'

function makeState(type: 'po' | 'fo', status: 'draft' | 'final' = 'draft') {
  return {
    return: {
      year: 2025, type, variant: 'radne', variant_seq: 1, status, row_version: 1, inputs: {},
      last_submission_id: null, final_snapshot_id: null, finalized_at: null, finalized_by: null, updated_at: null,
    },
    form_code: type === 'po' ? 'dppdp9' : 'dpfdp7',
    variant: 'radne',
    variant_seq: 1,
    available_variants: [],
    last_known_tax_suggested: null,
    computed: {
      lines: [], tax: 0, advances_paid: 0, balance_due: 0, projection: null, summary: {}, warnings: [],
      next_advances: { regime: 'none', count: 0, amount: 0, total: 0, note: '' },
    },
    podklady: {
      period: { starts_on: '2025-01-01', ends_on: '2025-12-31' },
      suggestions: { addbacks: [], deductions: [] }, bank_accounts: [], bank_account: null, profile: {},
    },
    warnings: [],
    tax_losses: { losses: [], available_total: 0, suggested: 0, carry_years: 5 },
    prefinalize_check: null as TaxReturnState['prefinalize_check'],
    snapshot: null,
    constants_year: 2025,
  }
}

let wrapper: VueWrapper | null = null

async function mountPage(state: ReturnType<typeof makeState> & Record<string, unknown>) {
  m.get.mockResolvedValue(state)
  wrapper = mount(IncomeTaxReport, { attachTo: document.body })
  await flushPromises()
  return wrapper
}

function checks(list: PreFinalizeCheckResult['checks']): PreFinalizeCheckResult {
  return { checks: list, summary: { ok: 0, warning: list.length, blocker: 0, na: 0 }, can_finalize: true }
}

function link(w: VueWrapper, testid: string) {
  return w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-testid') === testid)
}

describe('IncomeTaxReport.vue: cesta k vyřešení nálezů', () => {
  beforeEach(() => {
    sessionStorage.clear()
    m.advances.mockReset().mockResolvedValue({ schedules: [] })
    m.route = reactive({ query: { type: 'po', year: '2025' } })
    m.listPeriods.mockReset().mockResolvedValue([])
    m.canRead = true
    m.denied = ''
    m.deniedWrite = ''
    m.saveInputs.mockReset()
    m.finalize.mockReset()
    m.taxpayerType = 'po'
    m.get.mockReset()
    m.prefinalizeCheck.mockReset()
    m.saveOpeningLoss.mockReset()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  it('links a missing accounting period, legal form and booked depreciation to the place where they are fixed', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'period_status', severity: 'warning', ok: false, value: { status: 'missing' } },
      { key: 'legal_form', severity: 'warning', ok: false, value: { legal_form: null } },
      { key: 'depreciation_551', severity: 'warning', ok: false, value: { turnover: 1000, accounting_entries: 0, diff: 1000 } },
    ]) })
    expect(link(w, 'period-status-link')?.props('to')).toMatchObject({ name: 'accounting-periods', query: { fiscal_year: '2025' } })
    expect(link(w, 'legal-form-settings')?.props('to')).toMatchObject({ name: 'admin-settings', query: { tab: 'company' } })
    expect(link(w, 'depreciation-551-assets')?.props('to')).toMatchObject({ name: 'accounting-assets' })
    expect(link(w, 'depreciation-551-journal')?.props('to')).toMatchObject({
      name: 'accounting-journal', query: { account_from: '551', account_to: '551', date_from: '2025-01-01', date_to: '2025-12-31' },
    })
  })

  it('offers creating the period or importing the filed return for a corporate return without an accounting period', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: { ...checks([
      { key: 'period_status', severity: 'blocker', ok: false, value: { status: 'missing', filed_import: true } },
    ]), summary: { ok: 0, warning: 0, blocker: 1, na: 0 }, can_finalize: false } })
    expect(w.text()).toContain('taxReturn.check_period_missing_blocked')
    expect(link(w, 'period-status-link')?.props('to')).toMatchObject({ name: 'accounting-periods', query: { fiscal_year: '2025' } })
    const importButton = w.find('[data-testid="period-status-filed-import"]')
    expect(importButton.exists()).toBe(true)
    await importButton.trigger('click')
    await flushPromises()
    expect(m.replace).toHaveBeenCalledWith({ query: expect.objectContaining({ tab: 'export' }) })
    expect(w.find('[data-testid="filed-return-box"]').isVisible()).toBe(true)
  })

  it('keeps only the period link for a warning without the filed return import', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'period_status', severity: 'warning', ok: false, value: { status: 'missing' } },
    ]) })
    expect(w.text()).toContain('taxReturn.check_period_missing')
    expect(w.find('[data-testid="period-status-filed-import"]').exists()).toBe(false)
  })

  it('takes donations from account 543 and opens the loss register from a blocked loss deduction', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'donations_543', severity: 'warning', ok: false, value: { turnover: 25000, donations_input: 0, diff: 25000 } },
      { key: 'loss_allocation', severity: 'blocker', ok: false, value: { code: 'loss_allocation_insufficient', message: 'Odečet převyšuje evidenci.' } },
    ]) })
    await w.find('[data-testid="donations-543-apply"]').trigger('click')
    await flushPromises()
    expect(w.findAll('input').some(i => (i.element as HTMLInputElement).value === '25000')).toBe(true)
    expect(w.text()).toContain('Odečet převyšuje evidenci.')
    m.replace.mockReset()
    await w.find('[data-testid="loss-allocation-open"]').trigger('click')
    expect(m.replace).toHaveBeenCalledWith({ query: expect.objectContaining({ tab: 'upravy' }) })
  })

  it('úpravu snížení otevře v novém okně a jen s právem na účetnictví', async () => {
    const invalid = { preliminary: true, invalid_inputs: [{ kind: 'reduction', id: '', code: 'nonprofit_dppo_reduction_exceeded', message: 'Syntetický důvod', amount: 100000, limit: 80000, value: 100000, removal: { nonprofit: { reduction_kc: 0 } } }] }
    const find = (w: VueWrapper) => w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-test') === 'invalid-input-edit-reduction')
    const w = await mountPage({ ...makeState('po'), ...invalid })
    expect(find(w)!.props('to')).toMatchObject({ name: 'accounting-nonprofit-dppo' })
    expect(find(w)!.attributes('target')).toBe('_blank')
    // Přehled DPPO upravuje jen řádné přiznání, u opravného by odkaz vedl jinam.
    await w.findAll('button').find(b => b.text() === 'taxReturn.variant_opravne')!.trigger('click')
    await flushPromises()
    expect(find(w)).toBeUndefined()
    w.unmount()
    m.denied = 'accounting'
    const denied = await mountPage({ ...makeState('po'), ...invalid })
    expect(find(denied)).toBeUndefined()
    expect(denied.find('[data-test=invalid-input-remove-reduction]').exists()).toBe(true)
  })

  it('zápornou ruční položku označí, radí podle seznamu a po odmítnutí nechá formulář rozepsaný', async () => {
    const base = makeState('po')
    const inputs = {
      manual_increase_items: [{ text: 'Kladná', amount: 100, kind: '' }, { text: 'Záporná', amount: -100, kind: '' }],
      manual_decrease_items: [{ text: 'Snižující', amount: -1, kind: '' }],
      donation_items: [{ text: 'Dar', amount: -5000 }, { text: 'Zaokrouhlená nula', amount: -0.004 }],
    }
    const w = await mountPage({ ...base, return: { ...base.return, inputs } })
    const errors = () => w.findAll('[data-testid=item-error]')
    expect(errors().map(e => e.text())).toEqual(['taxReturn.item_error.negative_donation', 'taxReturn.item_error.negative_increase', 'taxReturn.item_error.negative_decrease'])
    const invalid = w.findAll('input[aria-invalid=true]')
    expect(invalid.map(i => i.attributes('aria-describedby'))).toEqual(errors().map(e => e.attributes('id')))

    m.get.mockClear()
    m.saveInputs.mockRejectedValue(Object.assign(new Error('Syntetické odmítnutí'), { code: 'tax_return_items_invalid' }))
    const save = async () => {
      await (w.vm as unknown as { save: () => Promise<void> }).save()
      await flushPromises()
    }
    m.saveInputs.mockClear()
    await save()
    expect(w.text()).toContain('taxReturn.item_error.not_saved')
    expect(m.saveInputs).not.toHaveBeenCalled()
    expect((invalid[1]!.element as HTMLInputElement).value).toBe('-100')
    for (const input of invalid) await input.setValue('100')
    expect(errors()).toHaveLength(0)
    // Odmítne-li uložení až server, formulář se také nenačte znovu.
    await save()
    expect(m.saveInputs).toHaveBeenCalledTimes(1)
    expect(w.text()).toContain('Syntetické odmítnutí')
    expect(m.get).not.toHaveBeenCalled()
    expect((invalid[1]!.element as HTMLInputElement).value).toBe('100')
  })

  it('označí příliš vysokou částku a seznam nad 200 položek, prázdné řádky do počtu nebere', async () => {
    const base = makeState('po')
    const items = (count: number) => Array.from({ length: count }, (_, i) => ({ text: `Dar ${i}`, amount: 2000 }))
    const mountWith = (donation_items: unknown[], amount: number) => mountPage({ ...base, return: { ...base.return, inputs: { donation_items, manual_increase_items: [{ text: 'A', amount }] } } } as never)
    const ok = await mountWith([...items(200), { text: '', amount: 0 }], 1_000_000_000_000)
    expect(ok.find('[data-testid=items-limit-error]').exists()).toBe(false)
    expect(ok.find('[data-testid=item-error]').exists()).toBe(false)
    ok.unmount()
    const over = await mountWith(items(201), 1_000_000_000_001)
    expect(over.findAll('[data-testid=items-limit-error]').map(e => e.text())).toEqual(['taxReturn.item_error.too_many_donations'])
    expect(over.findAll('[data-testid=item-error]').map(e => e.text())).toEqual(['taxReturn.item_error.too_large'])
  })

  // Hlášky u polí hlídá i server (StorableAmount); formulář je ukáže hned a neplatné přiznání neodešle.
  const amountErrors = (w: VueWrapper) => w.findAll('[data-testid=amount-error]').map(e => e.text())
  const saveForm = async (w: VueWrapper) => {
    await (w.vm as unknown as { save: () => Promise<void> }).save()
    await flushPromises()
  }

  it('DPPO: zápornou a příliš vysokou částku označí u pole, spojí s hláškou a neuloží', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, return: { ...base.return, inputs: { loss_carryforward: -5, donations: -1, rnd_deduction: 1_000_000_000_001,
      education_deduction: 1_000_000_000_000, stopped_execution_credit: -0.004, disabled_employees_avg: -0.5, tax_paid_advances: -3 } } } as never)
    expect(amountErrors(w)).toEqual(['taxReturn.amount_error.negative_loss', 'taxReturn.amount_error.negative_amount', 'taxReturn.amount_error.too_large',
      'taxReturn.amount_error.employees', 'taxReturn.amount_error.negative_amount'])
    const invalid = w.findAll('input[aria-invalid=true]')
    expect(invalid.map(i => i.attributes('aria-describedby'))).toEqual(w.findAll('[data-testid=amount-error]').map(e => e.attributes('id')))
    await saveForm(w)
    expect(m.saveInputs).not.toHaveBeenCalled()
    expect(w.text()).toContain('taxReturn.amount_error.not_saved')
    for (const input of invalid) await input.setValue('2')
    expect(amountErrors(w)).toEqual([])
    m.saveInputs.mockResolvedValue(base)
    await saveForm(w)
    expect(m.saveInputs.mock.calls[0]![2]).toMatchObject({ loss_carryforward: 2, donations: 2, rnd_deduction: 2, disabled_employees_avg: 2, tax_paid_advances: 2 })
  })

  it('DPFO: hlídá oddíly, položky § 10 i jejich počet', async () => {
    m.taxpayerType = 'fo'
    m.route.query.type = 'fo'
    const base = makeState('fo')
    const inputs = { s6_employment: { income: -1, withholding: -1 }, s8_capital: { base: -1 }, s9_rental: { income: -1, expenses: -1, expense_mode: 'pausal' }, s16a_separate_base: -1,
      loss_carryforward: -1, tax_paid_advances: -1, social_paid_advances: -1, health_paid_advances: -1, s7_payroll_gross: -1,
      s10_items: [{ kind_code: 'A', code: '', text: '', income: 5, expenses: 0 }, { kind_code: 'A', code: '', text: '', income: -5, expenses: -5 }] }
    const w = await mountPage({ ...base, return: { ...base.return, inputs } } as never)
    const n = 'taxReturn.amount_error.negative_'
    expect(amountErrors(w).sort()).toEqual([...Array(7).fill(n + 'amount'), n + 'expense', n + 'expense', n + 'income', n + 'income', n + 'loss', n + 'withholding'].sort())
    // Paušál zamyká výdaje § 9, neplatnou hodnotu ale musí jít opravit.
    expect(w.findAll('input[aria-invalid=true]').every(i => !(i.element as HTMLInputElement).disabled)).toBe(true)
    await saveForm(w)
    expect(m.saveInputs).not.toHaveBeenCalled()
    w.unmount()
    const long = await mountPage({ ...base, return: { ...base.return, inputs: { s10_items: Array.from({ length: 201 }, () => ({ kind_code: 'A', income: 1, expenses: 0 })) } } } as never)
    expect(long.find('[data-testid=items-limit-error]').text()).toBe('taxReturn.item_error.too_many')
    await saveForm(long)
    expect(m.saveInputs).not.toHaveBeenCalled()
  })

  it('nečitelný text pole neuloží jako nulu, dosazená částka označení zruší', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, tax_losses: { ...base.tax_losses, suggested: 700 } } as never)
    const input = w.findAllComponents({ name: 'TaxAmountInput' })[0]!.get('input')
    Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: true } })
    await input.setValue('')
    await flushPromises()
    // Opuštění pole nesmí nečitelný text smazat.
    const writes: string[] = []
    Object.defineProperty(input.element, 'value', { configurable: true, get: () => '', set: v => writes.push(v) })
    await input.trigger('change')
    delete (input.element as unknown as Record<string, unknown>).value
    expect(writes).toEqual([])
    expect(amountErrors(w)).toEqual(['taxReturn.item_error.not_number'])
    await saveForm(w)
    expect(m.saveInputs).not.toHaveBeenCalled()
    // Nové načtení (jiný rok, typ i varianta) nesmí označení převzít.
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await w.findAll('button').find(b => b.text() === 'taxReturn.variant_opravne')!.trigger('click')
    await vi.waitFor(() => expect(amountErrors(w)).toEqual([]))
    await flushPromises()
    const fresh = w.findAllComponents({ name: 'TaxAmountInput' })[0]!.get('input')
    Object.defineProperty(fresh.element, 'validity', { configurable: true, value: { badInput: true } })
    await fresh.setValue('')
    expect(amountErrors(w)).toEqual(['taxReturn.item_error.not_number'])
    Object.defineProperty(fresh.element, 'validity', { configurable: true, value: { badInput: false } })
    ;(w.vm as unknown as { applyLossSuggestion: () => void }).applyLossSuggestion()
    await flushPromises()
    expect(amountErrors(w)).toEqual([])
  })

  it('označení položky § 10 zmizí s jejím odebráním', async () => {
    m.taxpayerType = 'fo'
    m.route.query.type = 'fo'
    const base = makeState('fo')
    const w = await mountPage({ ...base, return: { ...base.return, inputs: { s10_items: [{ kind_code: 'A', income: -1, expenses: 0 }, { kind_code: 'B', income: 7, expenses: 0 }] } } } as never)
    expect(amountErrors(w)).toEqual(['taxReturn.amount_error.negative_income'])
    const second = w.findAllComponents({ name: 'TaxAmountInput' }).map(c => c.get('input').element as HTMLInputElement).find(e => e.value === '7')!
    await w.findAll('button').find(b => b.text().includes('common.delete'))!.trigger('click')
    expect(amountErrors(w)).toEqual([])
    expect(document.body.contains(second)).toBe(true)
  })

  it('poslední známá daň smí být záporná jen u DPFO (daňový bonus)', async () => {
    for (const [type, errors] of [['fo', ['taxReturn.amount_error.negative_loss']], ['po', ['taxReturn.amount_error.negative_amount', 'taxReturn.amount_error.negative_loss']]] as const) {
      m.taxpayerType = type
      m.route.query.type = type
      const base = makeState(type)
      const state = { ...base, variant: 'dodatecne', return: { ...base.return, variant: 'dodatecne', inputs: { last_known_tax: -15000, last_known_loss: -5 } } }
      const w = await mountPage(state as never)
      await w.findAll('button').find(b => b.text() === 'taxReturn.variant_dodatecne')!.trigger('click')
      await flushPromises()
      expect(amountErrors(w)).toEqual(errors)
      w.unmount()
    }
  })

  it('nečitelný text v zahraničních příjmech a u komanditní společnosti neuloží jako prázdno', async () => {
    const base = makeState('po')
    const computed = { ...base.computed, summary: { ...(base.computed as any)?.summary, partnership: 'ks' } }
    const state = { ...base, year: 2026, computed, return: { ...base.return, year: 2026, computed, inputs: {
      foreign_tax_states: [{ country: 'SK', income: 1000, expenses: 5, tax: 10 }], foreign_exempt_items: [{ country: 'SK', text: 'Ztráta', amount: -500 }] } } }
    const w = await mountPage(state as never)
    // Ztráta stálé provozovny smí být záporná.
    expect(amountErrors(w)).toEqual([])
    for (const [selector, key] of [['[data-testid=foreign-credit] [data-field=expenses]', 'taxReturn.item_error.not_number'],
      ['[data-field=full]', 'taxReturn.item_error.not_number'], ['[data-test=general-partner-share]', 'taxReturn.amount_error.percent']] as const) {
      const input = w.get(selector)
      const badInput = (value: boolean) => Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: value } })
      badInput(true)
      await input.setValue('')
      expect(amountErrors(w)).toEqual([key])
      await saveForm(w)
      expect(m.saveInputs).not.toHaveBeenCalled()
      badInput(false)
      await input.setValue('7')
      expect(amountErrors(w)).toEqual([])
    }
  })

  it('uloženou neplatnou částku nepustí do finalizace ani do převzetí podaného přiznání', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, return: { ...base.return, inputs: { disabled_employees_avg: 5_000_000 } } } as never)
    expect((w.vm as unknown as { filingDirty: boolean }).filingDirty).toBe(true)
    await (w.vm as unknown as { finalize: () => Promise<void> }).finalize()
    expect(m.finalize).not.toHaveBeenCalled()
    expect(w.text()).toContain('taxReturn.amount_error.not_saved')
  })

  it('text, který není číslo, neuloží jako nulu; prázdné pole projde', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, return: { ...base.return, inputs: { manual_increase_items: [{ text: 'A', amount: 5 }] } } } as never)
    m.saveInputs.mockReset().mockResolvedValue(base)
    const input = w.get('input[aria-label="taxReturn.item_amount"]')
    const type = async (badInput: boolean) => {
      Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput } })
      await input.setValue('')
    }
    const save = async () => {
      await (w.vm as unknown as { save: () => Promise<void> }).save()
      await flushPromises()
    }
    await type(true)
    // Opuštění pole nesmí nečitelný text smazat: Vue by do něj zapsalo prázdnou hodnotu.
    const writes: string[] = []
    Object.defineProperty(input.element, 'value', { configurable: true, get: () => '', set: v => writes.push(v) })
    await input.trigger('change')
    delete (input.element as unknown as Record<string, unknown>).value
    expect(writes).toEqual([])
    expect(w.findAll('[data-testid=item-error]').map(e => e.text())).toEqual(['taxReturn.item_error.not_number'])
    await save()
    expect(m.saveInputs).not.toHaveBeenCalled()
    await type(false)
    expect(w.find('[data-testid=item-error]').exists()).toBe(false)
    await save()
    expect(m.saveInputs).toHaveBeenCalledTimes(1)
  })

  it('označení nečitelné částky patří položce: přežije neúspěšné odstranění, zmizí s řádkem i s novou částkou', async () => {
    const base = makeState('po')
    const mountItems = (inputs: Record<string, unknown>, extra = {}) => mountPage({ ...base, ...extra, return: { ...base.return, inputs } } as never)
    const fields = (w: VueWrapper) => w.findAll('input[aria-label="taxReturn.item_amount"]')
    const unreadable = async (w: VueWrapper, index: number) => {
      const input = fields(w)[index]!
      Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: true } })
      await input.setValue('')
    }
    const errors = (w: VueWrapper) => w.findAll('[data-testid=item-error]').map(e => e.text())

    const removed = await mountItems({ donation_items: [{ text: 'Nečitelný', amount: 1 }, { text: 'Druhý', amount: '' }] })
    await unreadable(removed, 0)
    const second = fields(removed)[1]!.element
    await removed.findAll('button').find(b => b.text() === '×')!.trigger('click')
    expect(errors(removed)).toEqual([])
    expect(fields(removed).map(f => f.element)).toEqual([second])
    removed.unmount()

    const line130 = await mountItems({ manual_decrease_items: [{ text: 'Ř. 130', amount: 1, line: 130 }] })
    await unreadable(line130, 0)
    expect(errors(line130)).toEqual(['taxReturn.item_error.not_number'])
    ;(line130.vm as unknown as { setLine130: (amount: number) => void }).setLine130(500)
    await flushPromises()
    expect(errors(line130)).toEqual([])
    line130.unmount()

    m.saveInputs.mockReset().mockRejectedValue(Object.assign(new Error('Syntetické odmítnutí'), { code: 'synthetic_refused' }))
    const kept = await mountItems({ donation_items: [{ text: 'Dar', amount: 1 }] }, { preliminary: true, invalid_inputs: [{ kind: 'donations', id: '', code: 'nonprofit_dppo_donation_ineligible',
      message: 'Syntetický důvod', amount: 1, limit: null, value: null, removal: { donations: 0, donation_items: [] } }] })
    await unreadable(kept, 0)
    await kept.get('[data-test=invalid-input-remove-donations]').trigger('click')
    await kept.get('[data-test=invalid-input-confirm-donations]').trigger('click')
    await flushPromises()
    expect(m.saveInputs).toHaveBeenCalledTimes(1)
    expect(errors(kept)).toEqual(['taxReturn.item_error.not_number'])
    kept.unmount()

    // Jiná neplatná položka odstranění zastaví ještě před zápisem a dary se vrátí.
    m.saveInputs.mockClear()
    const blocked = await mountItems({ donation_items: [{ text: 'Dar', amount: 3000 }], manual_increase_items: [{ text: 'A', amount: -5 }] }, { preliminary: true, invalid_inputs: [{ kind: 'donations', id: '', code: 'nonprofit_dppo_donation_ineligible',
      message: 'Syntetický důvod', amount: 1, limit: null, value: null, removal: { donations: 0, donation_items: [] } }] })
    await blocked.get('[data-test=invalid-input-remove-donations]').trigger('click')
    await blocked.get('[data-test=invalid-input-confirm-donations]').trigger('click')
    await flushPromises()
    expect(m.saveInputs).not.toHaveBeenCalled()
    expect(blocked.text()).toContain('taxReturn.item_error.not_saved')
    expect((fields(blocked)[0]!.element as HTMLInputElement).value).toBe('3000')
  })

  it('finalizace s neplatnou ruční položkou nic neuloží ani nefinalizuje', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, return: { ...base.return, inputs: { manual_increase_items: [{ text: 'A', amount: 5 }] } } } as never)
    m.saveInputs.mockReset()
    m.finalize.mockReset()
    await w.get('input[aria-label="taxReturn.item_amount"]').setValue('-5')
    await (w.vm as unknown as { finalize: () => Promise<void> }).finalize()
    expect(m.saveInputs).not.toHaveBeenCalled()
    expect(m.finalize).not.toHaveBeenCalled()
  })

  it('u přiznání 504 neradí přesun záporné položky do druhého seznamu', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, podklady: { ...base.podklady, accounting_decree: '504' },
      return: { ...base.return, inputs: { manual_increase_items: [{ text: 'Záporná', amount: -100 }] } } } as never)
    expect(w.findAll('[data-testid=item-error]').map(e => e.text())).toEqual(['taxReturn.item_error.nonprofit'])
    w.unmount()
    const long = await mountPage({ ...base, podklady: { ...base.podklady, accounting_decree: '504' },
      return: { ...base.return, inputs: { manual_decrease_items: Array.from({ length: 201 }, () => ({ text: 'A', amount: 1 })) } } } as never)
    expect(long.findAll('[data-testid=items-limit-error]').map(e => e.text())).toEqual(['taxReturn.item_error.nonprofit'])
  })

  it('po neuloženém odstranění vrátí původní hodnotu', async () => {
    const base = makeState('po')
    const w = await mountPage({ ...base, return: { ...base.return, inputs: { loss_carryforward: 50000 } }, preliminary: true,
      invalid_inputs: [{ kind: 'loss_carryforward', id: '', code: 'loss_allocation_insufficient', message: 'Syntetický důvod', amount: 50000, limit: null, value: 50000, removal: { loss_carryforward: 0 } }] })
    m.saveInputs.mockRejectedValue({ response: { status: 422, data: { error: { code: 'synthetic_refused', message: 'Syntetické odmítnutí' } } } })
    const remove = async () => {
      await w.get('[data-test=invalid-input-remove-loss_carryforward]').trigger('click')
      await w.get('[data-test=invalid-input-confirm-loss_carryforward]').trigger('click')
      await flushPromises()
    }
    await remove()
    const sent = () => m.saveInputs.mock.calls.map(call => call.find((a: unknown) => typeof a === 'object' && a !== null && 'loss_carryforward' in a)?.loss_carryforward)
    expect(sent()).toEqual([0])
    // Další uložení stránky pošle zase uloženou hodnotu, ne tiché odstranění.
    await (w.vm as unknown as { save?: () => Promise<void> }).save?.()
    await flushPromises()
    expect(sent()).toEqual([0, 50000])
  })

  it('po konfliktu při odstranění převezme načtené hodnoty a potvrzení upozorní na uložení celé stránky', async () => {
    const base = makeState('po')
    const stale = (loss: number, version: number) => ({ ...base, return: { ...base.return, row_version: version, inputs: { loss_carryforward: loss } }, preliminary: true,
      invalid_inputs: [{ kind: 'loss_carryforward' as const, id: '', code: 'loss_allocation_insufficient', message: 'Syntetický důvod', amount: loss, limit: null, value: loss, removal: { loss_carryforward: 0 } }] })
    const w = await mountPage(stale(50000, 1))
    m.saveInputs.mockRejectedValue(Object.assign(new Error('Syntetický konflikt'), { code: 'version_conflict' }))
    m.get.mockResolvedValue(stale(70000, 2))
    await w.get('[data-test=invalid-input-remove-loss_carryforward]').trigger('click')
    expect(w.text()).toContain('taxReturn.invalid_inputs.confirm_page')
    await w.get('[data-test=invalid-input-confirm-loss_carryforward]').trigger('click')
    await flushPromises()
    m.saveInputs.mockClear()
    await (w.vm as unknown as { save?: () => Promise<void> }).save?.()
    expect(m.saveInputs.mock.calls[0]).toEqual(expect.arrayContaining([expect.objectContaining({ loss_carryforward: 70000 }), 2]))
  })

  it('u neplatných uložených údajů ukáže důvod i částku', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'invalid_inputs', severity: 'blocker', ok: false, value: { issues: ['Syntetický důvod 100 000 / 80 000'] } },
    ]) })
    expect(w.text()).toContain('Syntetický důvod 100 000 / 80 000')
  })

  it('neúplná příloha závěrky 504 ukáže počet částí a odkaz k doplnění', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'nonprofit_notes', severity: 'blocker', ok: false, value: { missing: 30, period_id: 77 } },
    ]) })
    expect(w.text()).toContain('taxReturn.check_nonprofit_notes_missing')
    expect(w.find('[data-testid="nonprofit-notes-open"]').exists()).toBe(true)
  })

  it('lists claims after the deduction deadline and opens table F', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'deduction_deadline', severity: 'blocker', ok: false, value: { issues: ['Ř. 242, nárok za rok 2020.', 'Ř. 243, nárok za rok 2021.'] } },
    ]) })
    expect(w.text()).toContain('Ř. 242, nárok za rok 2020.')
    expect(w.text()).toContain('Ř. 243, nárok za rok 2021.')
    m.replace.mockReset()
    await w.find('[data-testid="deduction-deadline-open"]').trigger('click')
    expect(m.replace).toHaveBeenCalledWith({ query: expect.objectContaining({ tab: 'upravy' }) })
  })

  it.each([['cost_corrections', 'blocker'], ['cost_corrections_review', 'warning']] as const)('lists cost corrections of %s under their message and links to the tax assessment', async (key, severity) => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key, severity, ok: false, value: { issues: ['Nastavte uznatelnou část podle původního nákladu.', 'Opravte účet dokladu.', 'Období je uzavřené.'], period_id: 77, items: [
        { reason: 'forced', issue: 'Opravte účet dokladu.', line_id: 6, document: 'PF-2', date: '2025-08-02', account_code: '518', amount: -50 },
        { reason: 'lowered', issue: 'Nastavte uznatelnou část podle původního nákladu.', line_id: 5, document: 'PF-1', date: '2025-08-01', account_code: '518', amount: -119 },
      ] } },
    ]) })
    const [lowered, forced, locked] = w.findAll('[data-testid="cost-corrections-issue"]').map((issue) => issue.text())
    for (const part of ['Nastavte uznatelnou část podle původního nákladu.', 'PF-1', '518', '119']) expect(lowered).toContain(part)
    expect(lowered).not.toContain('PF-2')
    expect(forced).toContain('Opravte účet dokladu.')
    expect(forced).toContain('PF-2')
    expect(locked).toBe('Období je uzavřené.')
    expect(w.get('[data-testid="cost-corrections-open"]').attributes('target')).toBe('_blank')
  })

  it('keeps the cost correction finding visible without linking to inaccessible accounting', async () => {
    m.denied = 'accounting'
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks([
      { key: 'cost_corrections', severity: 'blocker', ok: false, value: { issues: ['Opravte původní náklad.'], period_id: 77 } },
    ]) })
    expect(w.text()).toContain('Opravte původní náklad.')
    expect(w.find('[data-testid="cost-corrections-open"]').exists()).toBe(false)
  })

  it('records a loss from the years before MyÚčto in the loss register', async () => {
    m.saveOpeningLoss.mockResolvedValue({ losses: [], available_total: 0, suggested: 0, carry_years: 5 })
    const w = await mountPage(makeState('po'))
    await w.find('[data-testid="tax-loss-add"]').trigger('click')
    const form = w.find('[data-testid="tax-loss-form"]')
    const inputs = form.findAll('input')
    await inputs[0].setValue(2022)
    await inputs[3].setValue(150000)
    await inputs[4].setValue(40000)
    await inputs[5].setValue(2023)
    await inputs[6].setValue('Podané přiznání za rok 2022')
    await form.trigger('submit')
    await flushPromises()
    expect(m.saveOpeningLoss).toHaveBeenCalledWith('po', 2025, 2022, {
      amount: 150000, applied_before: 40000, applied_until_year: 2023,
      starts_on: '2022-01-01', ends_on: '2022-12-31', reason: 'Podané přiznání za rok 2022',
    })
  })

  it('offers the loss exception of a public benefit company', async () => {
    const state = makeState('po')
    state.podklady = { ...state.podklady, legal_form: '141' } as typeof state.podklady
    const w = await mountPage(state)
    expect(w.find('[data-testid="loss-exception-34-3"] select').exists()).toBe(true)
  })

  describe('chyba výpočtu neziskové organizace', () => {
    const period = { id: 8, supplier_id: 1, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31', status: 'open' }
    async function mountError(code: string) {
      m.get.mockRejectedValue({ message: 'Chybí posouzení', code })
      wrapper = mount(IncomeTaxReport, { attachTo: document.body })
      await flushPromises()
      return wrapper
    }
    beforeEach(() => { m.listPeriods.mockResolvedValue([{ ...period, id: 9, fiscal_year: 2026 }, period]) })

    it('opens the nonprofit corporate tax workspace of the same period', async () => {
      const w = await mountError('nonprofit_dppo_assessment_required')
      expect(link(w, 'nonprofit-dppo-link')?.props('to')).toEqual({ name: 'accounting-nonprofit-dppo', query: { period: '8' } })
      expect(link(w, 'nonprofit-findings-link')).toBeUndefined()
    })

    it('passes the year when the periods are not available', async () => {
      m.listPeriods.mockRejectedValue(new Error('synthetic'))
      const w = await mountError('nonprofit_dppo_sources_incomplete')
      expect(link(w, 'nonprofit-dppo-link')?.props('to')).toEqual({ name: 'accounting-nonprofit-dppo', query: { year: '2025' } })
      expect(link(w, 'nonprofit-findings-link')).toBeUndefined()
    })

    it('leads incomplete sources straight to the findings of the assessment', async () => {
      const w = await mountError('nonprofit_dppo_sources_incomplete')
      expect(link(w, 'nonprofit-findings-link')?.props('to')).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '8' }, query: { findings: '1' } })
      expect(link(w, 'nonprofit-findings-link')?.attributes('target')).toBeUndefined()
      expect(link(w, 'nonprofit-dppo-link')).toBeUndefined()
    })

    it.each(['save', 'finalize'] as const)('offers the same way out next to the kept inputs when %s fails', async (action) => {
      m.saveInputs.mockReset().mockResolvedValue(makeState('po'))
      const request = action === 'save' ? m.saveInputs : m.finalize
      request.mockReset().mockRejectedValue({ message: 'Neúplné členění', code: 'nonprofit_dppo_sources_incomplete' })
      const w = await mountPage(makeState('po'))
      await (w.vm as unknown as Record<typeof action, () => Promise<void>>)[action]()
      await flushPromises()
      expect(request).toHaveBeenCalledTimes(1)
      expect(link(w, 'nonprofit-findings-link')?.props('to')).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '8' }, query: { findings: '1' } })
      expect(link(w, 'nonprofit-findings-link')?.attributes('target')).toBe('_blank')
    })

    it.each([
      ['save', 'nonprofit_dppo_j6_receipt_invalid'], ['finalize', 'nonprofit_dppo_j6_receipt_invalid'],
      ['save', 'nonprofit_dppo_profile_conflict'], ['finalize', 'nonprofit_dppo_profile_conflict'],
      ['save', 'loss_allocation_insufficient'], ['finalize', 'loss_already_applied'], ['save', 'nonprofit_tax_joint_changed'],
      ['save', 'tax_return_busy'], ['finalize', 'tax_return_busy'],
    ] as const)('keeps the unsaved inputs when %s ends with the 409 calculation error %s', async (action, code) => {
      const failure = { message: 'Synthetic calculation error', code, response: { status: 409 } }
      const kept = makeState('po')
      m.saveInputs.mockReset().mockResolvedValue({ ...kept, return: { ...kept.return, inputs: { notes: 'Synthetic unsaved note' } } })
      const request = action === 'save' ? m.saveInputs : m.finalize
      request.mockReset().mockRejectedValue(failure)
      const w = await mountPage(makeState('po'))
      const page = w.vm as unknown as Record<typeof action, () => Promise<void>> & { inputs: Record<string, unknown> }
      page.inputs.notes = 'Synthetic unsaved note'
      await flushPromises()
      m.get.mockClear().mockRejectedValue(failure)
      await page[action]()
      await flushPromises()
      expect(request).toHaveBeenCalledTimes(1)
      expect(m.get).not.toHaveBeenCalled()
      expect(page.inputs.notes).toBe('Synthetic unsaved note')
      expect(w.text()).toContain('Synthetic calculation error')
      expect(link(w, 'nonprofit-dppo-link')?.attributes('target')).toBe(code.startsWith('nonprofit_dppo') ? '_blank' : undefined)
    })

    it.each([
      ['save', 'version_conflict'], ['save', 'return_finalized'], ['finalize', 'already_final'], ['finalize', 'nonprofit_dppo_filing_proof_changed'],
    ] as const)('still reloads the return when %s ends with %s', async (action, code) => {
      m.saveInputs.mockReset().mockResolvedValue(makeState('po'))
      const request = action === 'save' ? m.saveInputs : m.finalize
      request.mockReset().mockRejectedValue({ message: 'Synthetic conflict', code, response: { status: 409 } })
      const w = await mountPage(makeState('po'))
      m.get.mockClear()
      await (w.vm as unknown as Record<typeof action, () => Promise<void>>)[action]()
      await flushPromises()
      expect(m.get).toHaveBeenCalledTimes(1)
    })

    it('po střetu verzí při ukládání nefinalizuje nově načtenou verzi jiného uživatele', async () => {
      const state = makeState('po')
      const w = await mountPage(state)
      m.saveInputs.mockRejectedValueOnce({ message: 'Konflikt verzí', code: 'version_conflict', response: { status: 409 } })
      m.get.mockResolvedValue({ ...state, return: { ...state.return, row_version: 2, inputs: { notes: 'Jiná úprava' } } })
      m.finalize.mockResolvedValue(state)
      const page = w.vm as unknown as { inputs: Record<string, unknown>; finalize: () => Promise<void> }
      page.inputs.notes = 'Vlastní změna'
      await flushPromises()
      await page.finalize()
      await flushPromises()
      expect(m.finalize).not.toHaveBeenCalled()
      expect(page.inputs.notes).toBe('Jiná úprava')
      expect(w.text()).toContain('Konflikt verzí')
    })

    it.each(['generateAdvances', 'matchAdvances'] as const)('%s shows the server message, not the HTTP status', async (action) => {
      m[action].mockReset().mockRejectedValue({
        message: 'Request failed with status code 409',
        response: { status: 409, data: { error: { code: 'tax_return_busy', message: 'Synthetic busy' } } },
      })
      const w = await mountPage(makeState('po'))
      const page = w.vm as unknown as Record<typeof action, () => Promise<void>> & { advancesMsg: string }
      await page[action]()
      await flushPromises()
      expect(page.advancesMsg).toBe('Synthetic busy')
    })

    it.each([['saveEditAmount', 'updateAdvanceAmount'], ['unconfirmAdvance', 'unconfirmAdvance']] as const)('%s clears the busy message when the repeated attempt succeeds', async (action, call) => {
      m[call].mockReset()
        .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'tax_return_busy', message: 'Synthetic busy' } } } })
        .mockResolvedValueOnce({ schedules: [] })
      const w = await mountPage(makeState('po'))
      const page = w.vm as unknown as Record<typeof action, (a: { id: number }) => Promise<void>> & { advancesMsg: string }
      await page[action]({ id: 1 })
      expect(page.advancesMsg).toBe('Synthetic busy')
      await page[action]({ id: 1 })
      expect(page.advancesMsg).toBe('')
    })

    describe('hláška záloh po úspěšné akci', () => {
      const matched = {
        matched: 2, suggested: 0, totals: { tax: 100, social: 0, health: 0 }, details: [{ amount_mismatch: true, suggested: false }],
        applied: [], skipped_existing: ['tax'], conflict: false, return_prefilled: true,
      }
      const matchMessage = 'taxReturn.advances_matched taxReturn.advances_suggestion_kept taxReturn.advances_amount_mismatch'
      const row = (id: number, due: string) => ({ id, advance_kind: 'tax', amount: 100, due_date: due, status: 'planned', paid_amount: 0 })
      type Page = Record<'matchAdvances' | 'generateAdvances' | 'generateAdvancesForPeriod' | 'confirmAllAdvances' | 'saveOverrideEntry', () => Promise<void>>
        & { deleteOverrideEntry: (o: { id: number }) => Promise<void>; year: number }

      beforeEach(() => {
        m.advances.mockReset().mockResolvedValue({ schedules: [{ id: 1, advance_kind: 'tax', amount: 100, due_date: '2025-06-15', status: 'planned', paid_amount: 0 }] })
        m.matchAdvances.mockReset().mockResolvedValue(matched)
        m.generateAdvances.mockReset().mockResolvedValue({ tax: 4, social: 0, health: 0 })
        m.generateAdvancesForPeriod.mockReset().mockResolvedValue({ tax: 1, social: 12, health: 12 })
        m.texts.length = 0
        m.confirmAllAdvances.mockReset().mockResolvedValue({ schedules: [], confirmed: 1, return_prefilled: true })
        m.createAdvanceOverride.mockReset().mockResolvedValue({ overrides: [], schedules: [] })
        m.deleteAdvanceOverrideEntry.mockReset().mockResolvedValue({ overrides: [], schedules: [] })
      })

      async function matchedPage() {
        const w = await mountPage(makeState('po'))
        m.get.mockClear()
        const page = w.vm as unknown as Page
        await page.matchAdvances()
        await flushPromises()
        return { w, page }
      }

      it('výsledek párování zůstane i po obnovení předpisů a přiznání', async () => {
        const { w } = await matchedPage()
        expect(m.advances).toHaveBeenCalledTimes(1)
        expect(m.get).toHaveBeenCalledTimes(1)
        expect(w.text()).toContain(matchMessage)
      })

      it.each([
        ['generateAdvancesForPeriod', 'taxReturn.advances_generated'],
        ['generateAdvances', 'taxReturn.advances_generated'],
        ['confirmAllAdvances', 'taxReturn.advances_confirmed_all'],
      ] as const)('%s nahradí předchozí hlášku vlastní', async (action, message) => {
        const { w, page } = await matchedPage()
        await page[action]()
        await flushPromises()
        expect(w.text()).toContain(message)
        expect(w.text()).not.toContain('taxReturn.advances_matched')
      })

      it.each([
        ['generateAdvances', { year: '2026', n: 4 }], ['generateAdvancesForPeriod', { year: '2025', n: 25 }],
      ] as const)('%s ohlásí rok a počet předpisů', async (action, params) => {
        const w = await mountPage(makeState('po'))
        await (w.vm as unknown as Page)[action]()
        await flushPromises()
        expect(w.text()).toContain('taxReturn.advances_generated')
        expect(m.texts).toContainEqual(['taxReturn.advances_generated', params])
      })

      it('bez nové platby ohlásí platby spárované už dřív, ručně potvrzené nepočítá', async () => {
        const paid = (id: number, source: string) => ({ ...row(id, '2025-06-15'), status: 'paid', paid_source: source })
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, details: [], skipped_existing: [], return_prefilled: false })
        m.advances.mockResolvedValue({ schedules: [paid(1, 'bank'), paid(2, 'manual'), { ...row(3, '2025-12-15'), paid_source: 'bank' }] })
        const { w } = await matchedPage()
        expect(w.text()).toContain('taxReturn.advances_matched_already')
        expect(m.texts).toContainEqual(['taxReturn.advances_matched_already', { n: 1 }])
      })

      it.each([
        ['ručně potvrzený', { status: 'paid', paid_source: 'manual' }], ['nezaplacený', { paid_source: 'bank' }],
      ])('bez jakékoli platby neohlásí nulu (%s předpis)', async (_, state) => {
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, details: [], skipped_existing: [], return_prefilled: false })
        m.advances.mockResolvedValue({ schedules: [{ ...row(1, '2025-06-15'), ...state }] })
        const { w } = await matchedPage()
        expect(w.text()).toContain('taxReturn.advances_matched_none')
      })

      it('dřív spárovanou platbu s nesouhlasící částkou nehlásí bez upozornění', async () => {
        const paid = { ...row(1, '2025-06-15'), status: 'paid', paid_source: 'bank' }
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, details: [], skipped_existing: [], return_prefilled: false })
        m.advances.mockResolvedValue({ schedules: [{ ...paid, match_confidence: 'uncertain' }] })
        const { w, page } = await matchedPage()
        expect(w.text()).toContain('taxReturn.advances_matched_already taxReturn.advances_amount_mismatch')
        m.advances.mockResolvedValue({ schedules: [{ ...paid, match_confidence: 'exact' }] })
        await page.matchAdvances()
        await flushPromises()
        expect(w.text()).not.toContain('taxReturn.advances_amount_mismatch')
      })

      it('navrženou platbu nevydává za spárovanou a řekne, o kterou jde', async () => {
        const suggestion = { amount_mismatch: true, suggested: true, due_date: '2025-06-16', expected_amount: 150000, paid_amount: 60000 }
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, suggested: 1, skipped_existing: [], details: [suggestion] })
        const { w } = await matchedPage()
        const item = m.texts.find(([key]) => key === 'taxReturn.advances_suggested_item')?.[1] as Record<string, string>
        expect(item.due).toContain('2025')
        expect(item.expected.replace(/\D/g, '')).toContain('150000')
        expect(item.paid.replace(/\D/g, '')).toContain('60000')
        expect(m.texts).toContainEqual(['taxReturn.advances_suggested', { list: 'taxReturn.advances_suggested_item' }])
        expect(w.text()).toContain('taxReturn.advances_suggested')
        expect(w.text()).not.toContain('taxReturn.advances_matched')
        expect(w.text()).not.toContain('taxReturn.advances_amount_mismatch')
      })

      // Server u finálního přiznání vrací zaplacené zálohy jako nezapsané, i když je přiznání už obsahuje.
      it('u finálního přiznání vyzve k porovnání a netvrdí, že zálohy v přiznání chybí', async () => {
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, details: [], skipped_existing: ['tax'], return_prefilled: false })
        const w = await mountPage(makeState('po', 'final'))
        await (w.vm as unknown as Page).matchAdvances()
        await flushPromises()
        expect(w.text()).toContain('taxReturn.advances_suggestion_kept')
        const used = m.texts.filter(([key]) => key.startsWith('taxReturn.advances_')).map(([key]) => key.replace('taxReturn.', ''))
        const shown = (texts: Record<string, unknown>) => used.map(key => String(texts[key])).join(' ')
        expect(shown(cs.taxReturn)).toContain('Porovnejte s přiznáním zaplacené zálohy podle evidence')
        expect(shown(cs.taxReturn)).not.toMatch(/nezapsal|není rozpracované|zůstala zachována/)
        expect(shown(en.taxReturn)).toContain('Compare the return with the paid advances on record')
        expect(shown(en.taxReturn)).not.toMatch(/not written|not a draft|was kept/)
      })

      it('u návrhu mimo tabulku řekne, ve kterém roce předpis upravit', async () => {
        const suggestion = { schedule_id: 9, amount_mismatch: true, suggested: true, due_date: '2025-03-17', expected_amount: 100, paid_amount: 50 }
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, suggested: 1, skipped_existing: [], details: [suggestion] })
        const { w, page } = await matchedPage()
        expect(w.text()).toContain('taxReturn.advances_suggested_previous')
        expect(m.texts).toContainEqual(['taxReturn.advances_suggested_previous', { previous: '2024', year: '2025' }])
        m.advances.mockResolvedValue({ schedules: [row(9, '2025-03-17')] })
        await page.matchAdvances()
        await flushPromises()
        expect(w.text()).toContain('taxReturn.advances_suggested')
        expect(w.text()).not.toContain('taxReturn.advances_suggested_previous')
      })

      it('bez zálohy ohlásí, že žádný předpis nevznikl', async () => {
        m.generateAdvances.mockResolvedValue({ tax: 0, social: 0, health: 0 })
        const w = await mountPage(makeState('po'))
        await (w.vm as unknown as Page).generateAdvances()
        await flushPromises()
        expect(m.texts).toContainEqual(['taxReturn.advances_generated_none', { year: '2026' }])
      })

      it('když se předpisy neobnoví, netvrdí, že není co párovat', async () => {
        m.matchAdvances.mockResolvedValue({ ...matched, matched: 0, details: [], skipped_existing: [], return_prefilled: false })
        m.advances.mockRejectedValue({ message: 'Synthetic load error' })
        const { w } = await matchedPage()
        expect(w.text()).toContain('taxReturn.advances_matched Synthetic load error')
      })

      it('selhání obnovy předpisů po párování není vidět jako prázdný seznam bez vysvětlení', async () => {
        m.advances.mockRejectedValue({ message: 'Synthetic load error' })
        const { w } = await matchedPage()
        expect(w.text()).toContain(`${matchMessage} Synthetic load error`)
      })

      it.each([
        ['matchAdvances', 'matchAdvances', matched], ['generateAdvances', 'generateAdvances', { tax: 4, social: 0, health: 0 }],
        ['generateAdvancesForPeriod', 'generateAdvancesForPeriod', { tax: 4, social: 0, health: 0 }],
        ['confirmAllAdvances', 'confirmAllAdvances', { schedules: [row(1, '2025-06-15')], confirmed: 1, return_prefilled: true }],
        ['saveEditAmount', 'updateAdvanceAmount', { schedules: [row(1, '2025-06-15')] }],
        ['confirmAdvance', 'confirmAdvance', { schedules: [row(1, '2025-06-15')], return_prefilled: true }],
        ['unconfirmAdvance', 'unconfirmAdvance', { schedules: [row(1, '2025-06-15')] }],
        ['reloadAdvances', 'advances', { schedules: [row(1, '2025-06-15')] }],
      ] as const)('pozdní výsledek %s se po přepnutí roku ani typu neukáže', async (action, call, result) => {
        for (const change of [{ year: 2026 }, { type: 'fo' }]) {
          for (const fails of [false, true]) {
            m.advances.mockReset().mockResolvedValue({ schedules: [] })
            let settle = () => {}
            m[call].mockReset().mockReturnValueOnce(new Promise((resolve, reject) => {
              settle = () => fails ? reject({ message: 'Synthetic late error' }) : resolve(result)
            }))
            const w = await mountPage(makeState('po'))
            const page = w.vm as unknown as Record<typeof action, (a: { id: number }) => Promise<void>>
              & { advancesMsg: string; advancesBusy: boolean; advances: unknown[]; year: number; type: string }
            const running = page[action]({ id: 1 })
            Object.assign(page, change)
            await flushPromises()
            settle()
            await running
            await flushPromises()
            expect(page.advancesMsg).toBe('')
            expect(page.advancesBusy).toBe(false)
            expect(page.advances).toEqual([])
            w.unmount()
          }
        }
      })

      it.each(['matchAdvances', 'generateAdvancesForPeriod', 'generateAdvances'] as const)('%s po přepnutí roku načte předpisy nového roku', async (action) => {
        let settle = () => {}
        m[action].mockReset().mockReturnValue(new Promise(resolve => { settle = () => resolve(matched) }))
        const w = await mountPage(makeState('po'))
        m.advances.mockImplementation(async (_type: string, year: number) => ({ schedules: [row(year, `${year}-06-15`)] }))
        const page = w.vm as unknown as Page & { reloadAdvances: () => Promise<void> }
        await page.reloadAdvances()
        expect(w.text()).toContain('2025-06-15')
        const running = page[action]()
        page.year = 2026
        await flushPromises()
        settle()
        await running
        await flushPromises()
        expect(w.text()).toContain('2026-06-15')
        expect(w.text()).not.toContain('2025-06-15')
      })

      it.each([{ year: 2026 }, { type: 'fo' }])('po změně na %o nezůstanou předpisy ani rozepsaná částka předchozího roku', async (change) => {
        const w = await mountPage(makeState('po'))
        const page = w.vm as unknown as { reloadAdvances: () => Promise<void>; startEditAmount: (a: object) => void; editingAmountId: number | null }
        await page.reloadAdvances()
        page.startEditAmount(row(1, '2025-06-15'))
        expect(w.text()).toContain('2025-06-15')
        expect(w.text()).toContain('taxReturn.advances_confirm_all')
        Object.assign(page, change)
        await flushPromises()
        expect(w.text()).not.toContain('2025-06-15')
        expect(w.text()).not.toContain('taxReturn.advances_confirm_all')
        expect(page.editingAmountId).toBeNull()
      })

      it('přepnutí roku během obnovy předpisů nenačte přiznání nového roku podruhé', async () => {
        const w = await mountPage(makeState('po'))
        let settle = () => {}
        m.advances.mockReturnValue(new Promise(resolve => { settle = () => resolve({ schedules: [] }) }))
        const page = w.vm as unknown as Page
        const running = page.matchAdvances()
        await flushPromises()
        expect(m.advances).toHaveBeenCalledTimes(1)
        m.get.mockClear()
        page.year = 2026
        await flushPromises()
        settle()
        await running
        await flushPromises()
        expect(m.get).toHaveBeenCalledTimes(1)
      })

      describe('skutečně zaplacená částka', () => {
        const paid = (extra: object) => ({ ...row(1, '2025-06-15'), status: 'paid', paid_amount: 60, paid_on: '2025-06-10', paid_source: 'bank', ...extra })
        async function rowsPage(schedules: object[]) {
          m.advances.mockResolvedValue({ schedules })
          m.confirmAdvance.mockReset()
          m.unconfirmAdvance.mockReset()
          const w = await mountPage(makeState('po'))
          await (w.vm as unknown as { reloadAdvances: () => Promise<void> }).reloadAdvances()
          await flushPromises()
          m.get.mockClear()
          return w
        }

        it('potvrzení nabídne předpis a splatnost, odešle upravenou částku a nezahodí rozepsané změny', async () => {
          const w = await rowsPage([row(1, '2025-06-15'), row(2, '2025-12-15')])
          const page = w.vm as unknown as { inputs: Record<string, unknown> }
          page.inputs.notes = 'Rozepsaná poznámka'
          await w.findAll('[data-testid=advance-confirm]')[0].trigger('click')
          expect(m.confirmAdvance).not.toHaveBeenCalled()
          const amount = w.get('[data-testid=advance-payment-amount]')
          expect((amount.element as HTMLInputElement).value).toBe('100')
          await amount.setValue('60')
          m.confirmAdvance.mockResolvedValue({ schedules: [paid({ paid_source: 'manual', match_confidence: 'exact' })], return_prefilled: true })
          await w.get('[data-testid=advance-payment-form]').trigger('submit')
          await flushPromises()
          expect(m.confirmAdvance).toHaveBeenCalledWith('po', 2025, 1, 60, '2025-06-15')
          expect(m.get).toHaveBeenCalledTimes(1)
          expect(page.inputs.notes).toBe('Rozepsaná poznámka')
          expect(w.find('[data-testid=advance-payment-form]').exists()).toBe(false)
        })

        it('chybu serveru ukáže u pole a formulář nechá otevřený', async () => {
          const w = await rowsPage([row(1, '2025-06-15')])
          await w.get('[data-testid=advance-confirm]').trigger('click')
          m.confirmAdvance.mockRejectedValue({ response: { data: { error: { message: 'Obecná hláška', fields: { amount: 'Synthetic amount error' } } } } })
          await w.get('[data-testid=advance-payment-form]').trigger('submit')
          await flushPromises()
          expect(w.get('[data-testid=amount-error]').text()).toBe('Synthetic amount error')
        })

        it('platbu z banky s jinou částkou jde potvrdit ve skutečné výši nebo zrušit, jistou jen zrušit', async () => {
          const w = await rowsPage([paid({ match_confidence: 'uncertain' })])
          expect(w.find('[data-testid=advance-uncertain]').exists()).toBe(true)
          m.confirmAdvance.mockResolvedValue({ schedules: [paid({ match_confidence: 'exact' })], return_prefilled: true })
          await w.get('[data-testid=advance-confirm-bank]').trigger('click')
          await flushPromises()
          expect(m.confirmAdvance).toHaveBeenCalledWith('po', 2025, 1, undefined, undefined)
          expect(w.find('[data-testid=advance-confirm-bank]').exists()).toBe(false)
          expect(w.get('[data-testid=advance-unconfirm]').text()).toBe('taxReturn.advance_unmatch')
          m.get.mockClear()
          m.unconfirmAdvance.mockResolvedValue({ schedules: [row(1, '2025-06-15')], return_prefilled: true })
          await w.get('[data-testid=advance-unconfirm]').trigger('click')
          await flushPromises()
          expect(m.unconfirmAdvance).toHaveBeenCalledWith('po', 2025, 1)
          expect(m.get).toHaveBeenCalledTimes(1)
          expect(w.find('[data-testid=advance-confirm]').exists()).toBe(true)
        })
      })

      describe('nepřepočtené roky po změně rozhodnutí', () => {
        const failed = { overrides: [], schedules: [], recalculated_years: [2025], failed_years: [{ year: 2026, code: 'missing_tax_constants', message: 'Synthetic reason' }] }

        it.each([
          ['saveOverrideEntry', 'createAdvanceOverride', 'taxReturn.advances_override_saved_partial'],
          ['deleteOverrideEntry', 'deleteAdvanceOverrideEntry', 'taxReturn.advances_override_deleted_partial'],
        ] as const)('%s netvrdí přepočet a rok s důvodem ukazuje, dokud se přepočet nepovede', async (action, call, message) => {
          m[call].mockResolvedValue(failed)
          let w = await mountPage(makeState('po'))
          await (w.vm as unknown as Record<typeof action, (o: { id: number }) => Promise<void>>)[action]({ id: 7 })
          await flushPromises()
          expect(w.text()).toContain(message)
          expect(w.get('[data-testid=advance-rebuild-2026]').text()).toContain('Synthetic reason')
          expect(link(w, 'advance-rebuild-return-2026')?.props('to')).toEqual({ query: { type: 'po', year: '2025' } })
          expect(link(w, 'advance-rebuild-constants-2026')?.props('to')).toEqual({ name: 'admin-tax-constants' })

          // Server je vrátí jen jednou, upozornění proto přežije nové otevření stránky.
          w.unmount()
          w = await mountPage(makeState('po'))
          m.generateAdvancesForPeriod.mockRejectedValueOnce({ message: 'Synthetic second reason' })
          await w.get('[data-testid=advance-rebuild-retry-2026]').trigger('click')
          await flushPromises()
          expect(m.generateAdvancesForPeriod).toHaveBeenCalledWith('po', 2026)
          expect(w.get('[data-testid=advance-rebuild-2026]').text()).toContain('Synthetic second reason')
          await w.get('[data-testid=advance-rebuild-retry-2026]').trigger('click')
          await flushPromises()
          expect(w.find('[data-testid=advance-rebuild-failures]').exists()).toBe(false)
          w.unmount()
          w = await mountPage(makeState('po'))
          expect(w.find('[data-testid=advance-rebuild-failures]').exists()).toBe(false)
        })

        it('upozornění je vidět i u přiznání, které nejde načíst, a jde skrýt', async () => {
          m.createAdvanceOverride.mockResolvedValue(failed)
          let w = await mountPage(makeState('po'))
          await (w.vm as unknown as Page).saveOverrideEntry()
          await flushPromises()
          w.unmount()
          m.get.mockReset().mockRejectedValue({ message: 'Synthetic load error' })
          w = wrapper = mount(IncomeTaxReport, { attachTo: document.body })
          await flushPromises()
          await w.get('[data-testid=advance-rebuild-dismiss-2026]').trigger('click')
          expect(w.find('[data-testid=advance-rebuild-failures]').exists()).toBe(false)
        })
      })

      it.each([
        ['saveOverrideEntry', 'taxReturn.advances_override_saved'], ['deleteOverrideEntry', 'taxReturn.advances_override_deleted'],
      ] as const)('%s: vlastní hláška zůstane po obnově předpisů', async (action, message) => {
        const w = await mountPage(makeState('po'))
        await (w.vm as unknown as Record<typeof action, (o: { id: number }) => Promise<void>>)[action]({ id: 7 })
        await flushPromises()
        expect(m.advances).toHaveBeenCalledTimes(1)
        expect(w.text()).toContain(message)
      })

      it.each([
        ['tlačítko Obnovit', (w: VueWrapper) => w.findAll('button').find(b => b.text() === 'taxReturn.reload')!.trigger('click')],
        ['uložení rozhodnutí FÚ', (_: VueWrapper, page: Page) => page.saveOverrideEntry()],
        ['smazání rozhodnutí FÚ', (_: VueWrapper, page: Page) => page.deleteOverrideEntry({ id: 7 })],
        ['změna roku', (_: VueWrapper, page: Page) => { page.year = 2026 }],
      ] as const)('%s předchozí hlášku smaže', async (_name, act) => {
        const { w, page } = await matchedPage()
        await act(w, page)
        await flushPromises()
        expect(w.text()).not.toContain('taxReturn.advances_matched')
      })
    })

    it.each(['finalize', 'reopen'] as const)('clears the busy message when the repeated %s succeeds', async (action) => {
      const done = makeState('po')
      m.saveInputs.mockReset().mockResolvedValue(done)
      m[action].mockReset()
        .mockRejectedValueOnce({ message: 'Synthetic busy', code: 'tax_return_busy', response: { status: 409 } })
        .mockResolvedValueOnce(done)
      const w = await mountPage(makeState('po'))
      const page = w.vm as unknown as Record<typeof action, () => Promise<void>> & { dirty: boolean }
      await page[action]()
      await flushPromises()
      expect(w.text()).toContain('Synthetic busy')
      // Bez rozepsaných změn se před finalizací neukládá, hlášku tedy musí smazat akce sama.
      page.dirty = false
      await page[action]()
      await flushPromises()
      expect(m[action]).toHaveBeenCalledTimes(2)
      expect(w.text()).not.toContain('Synthetic busy')
    })

    it.each([
      ['tax_return_busy', 0], ['version_conflict', 1], ['not_final', 1],
    ] as const)('after a failed reopen with %s loads the return %i times', async (code, loads) => {
      m.reopen.mockReset().mockRejectedValue({ message: 'Synthetic conflict', code, response: { status: 409 } })
      const w = await mountPage(makeState('po'))
      m.get.mockClear()
      await (w.vm as unknown as { reopen: () => Promise<void> }).reopen()
      await flushPromises()
      expect(m.get).toHaveBeenCalledTimes(loads)
      if (loads === 0) expect(w.text()).toContain('Synthetic conflict')
    })

    it.each(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_assessment_required'])('offers no link without the accounting permission (%s)', async (code) => {
      m.denied = 'accounting'
      const w = await mountError(code)
      expect(w.text()).toContain('Chybí posouzení')
      expect(link(w, 'nonprofit-findings-link')).toBeUndefined()
      expect(link(w, 'nonprofit-dppo-link')).toBeUndefined()
    })
  })

  it('points a pending prior-year result to the result decision of the same year', async () => {
    m.get.mockRejectedValue({ message: 'Výsledek čeká na rozhodnutí', code: 'statement_result_pending_approval_unresolved' })
    m.listPeriods.mockResolvedValue([
      { id: 8, fiscal_year: 2024, starts_on: '2024-01-01', ends_on: '2024-12-31' },
      { id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' },
    ])
    wrapper = mount(IncomeTaxReport, { attachTo: document.body })
    await flushPromises()
    expect(link(wrapper, 'result-decision-link')?.props('to')).toEqual({ name: 'accounting-period-closing', params: { id: '9' }, query: { decision: '1' } })
    expect(link(wrapper, 'result-decision-link')?.attributes('target')).toBeUndefined()
    expect(link(wrapper, 'nonprofit-dppo-link')).toBeUndefined()
  })

  it('reloads a blocked return when returning from the result decision without reloading a draft', async () => {
    m.get.mockRejectedValueOnce({ message: 'Výsledek čeká na rozhodnutí', code: 'statement_result_pending_approval_unresolved' })
      .mockResolvedValue(makeState('po'))
    m.listPeriods.mockResolvedValue([{ id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }])
    const visible = ref(true)
    wrapper = mount({ render: () => h(KeepAlive, null, () => visible.value ? h(IncomeTaxReport) : null) }, { attachTo: document.body })
    await flushPromises()
    expect(link(wrapper, 'result-decision-link')).toBeDefined()
    for (let i = 0; i < 2; i++) {
      visible.value = false
      await flushPromises()
      visible.value = true
      await flushPromises()
      expect(m.get).toHaveBeenCalledTimes(2)
      expect(link(wrapper, 'result-decision-link')).toBeUndefined()
      expect(wrapper.text()).not.toContain('Výsledek čeká na rozhodnutí')
    }
  })

  it.each(['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_j6_receipt_invalid', 'nonprofit_dppo_assessment_required'])('reloads a blocked return when returning from the nonprofit sources or assessment: %s', async (code) => {
    m.get.mockRejectedValueOnce({ message: 'Podklady k opravě', code }).mockResolvedValue(makeState('po'))
    m.listPeriods.mockResolvedValue([{ id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }])
    const visible = ref(true)
    wrapper = mount({ render: () => h(KeepAlive, null, () => visible.value ? h(IncomeTaxReport) : null) }, { attachTo: document.body })
    await flushPromises()
    expect(wrapper.text()).toContain('Podklady k opravě')
    for (let i = 0; i < 2; i++) {
      visible.value = false
      await flushPromises()
      visible.value = true
      await flushPromises()
      expect(m.get).toHaveBeenCalledTimes(2)
      expect(wrapper.text()).not.toContain('Podklady k opravě')
    }
  })

  it('keeps the reason but hides the result decision link without the closing permission', async () => {
    m.deniedWrite = 'accounting.periods.close'
    m.get.mockRejectedValue({ message: 'Výsledek čeká na rozhodnutí', code: 'statement_result_pending_approval_unresolved' })
    m.listPeriods.mockResolvedValue([{ id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }])
    wrapper = mount(IncomeTaxReport, { attachTo: document.body })
    await flushPromises()
    expect(wrapper.text()).toContain('Výsledek čeká na rozhodnutí')
    expect(link(wrapper, 'result-decision-link')).toBeUndefined()
  })

  it.each(['save', 'finalize'] as const)('keeps the unsaved inputs and opens the result decision in a new tab when %s fails', async (action) => {
    const kept = makeState('po')
    m.listPeriods.mockResolvedValue([{ id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }])
    m.saveInputs.mockResolvedValue({ ...kept, return: { ...kept.return, inputs: { notes: 'Synthetic unsaved note' } } })
    const request = action === 'save' ? m.saveInputs : m.finalize
    request.mockReset().mockRejectedValue({ message: 'Výsledek čeká na rozhodnutí', code: 'statement_result_pending_approval_unresolved', response: { status: 422 } })
    const w = await mountPage(makeState('po'))
    const page = w.vm as unknown as Record<typeof action, () => Promise<void>> & { inputs: Record<string, unknown> }
    page.inputs.notes = 'Synthetic unsaved note'
    await flushPromises()
    m.get.mockClear()
    await page[action]()
    await flushPromises()
    expect(request).toHaveBeenCalledTimes(1)
    expect(m.get).not.toHaveBeenCalled()
    expect(page.inputs.notes).toBe('Synthetic unsaved note')
    expect(link(w, 'result-decision-link')?.attributes('target')).toBe('_blank')
  })

  it.each([
    ['nonprofit_dppo_sources_incomplete', 'ok', null], ['statement_result_pending_approval_unresolved', 'ok', null],
    ['nonprofit_dppo_sources_incomplete', 'nonprofit_dppo_assessment_required', 'Aktuální důvod'],
    ['nonprofit_tax_joint_changed', 'ok', null], ['nonprofit_dppo_sources_incomplete', 'loss_allocation_insufficient', 'Aktuální důvod'],
    ['nonprofit_dppo_sources_incomplete', 'network', 'Původní důvod'], ['nonprofit_dppo_reduction_exceeded', 'ok', 'Původní důvod'],
    ['nonprofit_dppo_notes_required', 'ok', 'Původní důvod'], ['nonprofit_tax_saving_already_used', 'ok', 'Původní důvod'],
    ['nonprofit_tax_facts_incomplete', 'ok', 'Původní důvod'],
  ] as const)('rechecks the reason after returning from the new tab and keeps the unsaved inputs: %s → %s', async (code, result, shown) => {
    m.saveInputs.mockReset().mockRejectedValue({ message: 'Původní důvod', code, response: { status: 422 } })
    const w = await mountPage(makeState('po'))
    const page = w.vm as unknown as { save: () => Promise<void>; inputs: Record<string, unknown> }
    page.inputs.notes = 'Synthetic unsaved note'
    await flushPromises()
    await page.save()
    await flushPromises()
    expect(w.text()).toContain('Původní důvod')
    m.get.mockClear()
    m.prefinalizeCheck.mockReset()
    if (result === 'ok') m.prefinalizeCheck.mockResolvedValue(checks([]))
    else m.prefinalizeCheck.mockRejectedValue(result === 'network' ? { message: 'Network' } : { message: 'Aktuální důvod', code: result })
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.prefinalizeCheck).toHaveBeenCalledTimes(1)
    for (const text of ['Původní důvod', 'Aktuální důvod', 'Network']) expect(w.text().includes(text)).toBe(text === shown)
    expect(m.get).not.toHaveBeenCalled()
    expect(page.inputs.notes).toBe('Synthetic unsaved note')
  })

  it('reloads the amounts and the filing proof after returning to a return without unsaved changes', async () => {
    m.finalize.mockReset().mockRejectedValue({ message: 'Podklady k opravě', code: 'nonprofit_dppo_sources_incomplete', response: { status: 422 } })
    m.saveInputs.mockReset().mockResolvedValue({ ...makeState('po'), nonprofit_filing_proof_hash: 'old-proof' })
    const w = await mountPage(makeState('po'))
    const page = w.vm as unknown as { finalize: () => Promise<void>; state: { nonprofit_filing_proof_hash?: string } }
    await page.finalize()
    await flushPromises()
    expect(w.text()).toContain('Podklady k opravě')
    m.prefinalizeCheck.mockReset().mockResolvedValue(checks([]))
    m.get.mockClear().mockResolvedValue({ ...makeState('po'), nonprofit_filing_proof_hash: 'new-proof' })
    const probe = w.findAll('input, textarea, select').at(-1)!.element
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.get).toHaveBeenCalledTimes(1)
    expect(w.text()).not.toContain('Podklady k opravě')
    expect(page.state.nonprofit_filing_proof_hash).toBe('new-proof')
    // Stránka zůstala připojená: rozepsané formuláře mimo vstupy přiznání se obnovou neztratí.
    expect(probe.isConnected).toBe(true)
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.get).toHaveBeenCalledTimes(1)
  })

  it('keeps an edit made while the new amounts are loading after the return', async () => {
    m.finalize.mockReset().mockRejectedValue({ message: 'Podklady k opravě', code: 'nonprofit_dppo_sources_incomplete', response: { status: 422 } })
    m.saveInputs.mockReset().mockResolvedValue(makeState('po'))
    const w = await mountPage(makeState('po'))
    const page = w.vm as unknown as { finalize: () => Promise<void>; inputs: Record<string, unknown> }
    await page.finalize()
    await flushPromises()
    m.prefinalizeCheck.mockReset().mockResolvedValue(checks([]))
    let release!: (value: TaxReturnState) => void
    m.get.mockClear().mockImplementationOnce(() => new Promise(resolve => { release = resolve }))
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.get).toHaveBeenCalledTimes(1)
    page.inputs.notes = 'Synthetic late note'
    release(makeState('po') as unknown as TaxReturnState)
    await flushPromises()
    expect(page.inputs.notes).toBe('Synthetic late note')
    expect(w.text()).not.toContain('Podklady k opravě')
  })

  it('does not write a late check of another year into the loaded return', async () => {
    const w = await mountPage(makeState('po'))
    const page = w.vm as unknown as { load: () => Promise<void>; state: { prefinalize_check?: PreFinalizeCheckResult } }
    let release!: (value: PreFinalizeCheckResult) => void
    m.prefinalizeCheck.mockReset().mockImplementationOnce(() => new Promise(resolve => { release = resolve }))
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    m.get.mockResolvedValue({ ...makeState('po'), prefinalize_check: checks([]) })
    await page.load()
    release({ ...checks([]), can_finalize: false })
    await flushPromises()
    expect(page.state.prefinalize_check?.can_finalize).toBe(true)
  })

  it('links the result decision also when the pending result appears while saving', async () => {
    m.listPeriods.mockResolvedValue([{ id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }])
    m.saveInputs.mockRejectedValue({ message: 'Výsledek čeká na rozhodnutí', code: 'statement_result_pending_approval_unresolved' })
    const w = await mountPage(makeState('po'))
    await (w.vm as unknown as { save: () => Promise<void> }).save()
    await flushPromises()
    expect(m.saveInputs).toHaveBeenCalled()
    expect(link(w, 'result-decision-link')?.props('to')).toMatchObject({ params: { id: '9' } })
    // Jiná chyba proklik na rozhodnutí nezdědí.
    m.download.mockRejectedValue({ message: 'Export selhal', code: 'xml_build_failed' })
    await (w.vm as unknown as { downloadReportPdf: () => Promise<void> }).downloadReportPdf()
    await flushPromises()
    expect(w.text()).toContain('Export selhal')
    expect(link(w, 'result-decision-link')).toBeUndefined()
  })
})
