import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { h, KeepAlive, reactive, ref } from 'vue'
import type { PreFinalizeCheckResult, TaxReturnState, taxReturnApi } from '@/api/taxReturn'

// Každý nález předfinalizační kontroly DPPO má v UI cestu k vyřešení: odkaz nebo akci.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  listPeriods: vi.fn(),
  canRead: true,
  deniedWrite: '',
  saveInputs: vi.fn(),
  taxpayerType: 'po' as 'po' | 'fo',
  get: vi.fn(),
  prefinalizeCheck: vi.fn<typeof taxReturnApi.prefinalizeCheck>(),
  saveOpeningLoss: vi.fn(),
  replace: vi.fn(),
  download: vi.fn(),
  reportPdfUrl: vi.fn(),
}))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    saveInputs: m.saveInputs,
    prefinalizeCheck: m.prefinalizeCheck,
    saveOpeningLoss: m.saveOpeningLoss,
    deleteOpeningLoss: vi.fn(),
    reportPdfUrl: m.reportPdfUrl,
    xmlUrl: () => '/api/tax-return/po/2025/xml',
    previewXmlUrl: () => '/api/tax-return/fo/2025/xml/preview',
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: vi.fn().mockResolvedValue({ schedules: [] }),
    insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: m.listPeriods } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  apiErrorCode: (e: unknown) => String((e as { code?: string })?.code ?? ''),
  accountingPeriodRoute: (fiscalYear?: number) => ({ name: 'accounting-periods', query: { fiscal_year: String(fiscalYear) } }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayerType } }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: () => m.canRead, canWrite: (key: string) => key !== m.deniedWrite }),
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
      t: (key: string) => key,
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
    m.route = reactive({ query: { type: 'po', year: '2025' } })
    m.listPeriods.mockReset().mockResolvedValue([])
    m.canRead = true
    m.deniedWrite = ''
    m.saveInputs.mockReset()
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

  it('points a nonprofit calculation error to the nonprofit corporate tax workspace', async () => {
    m.get.mockRejectedValue({ message: 'Chybí posouzení', code: 'nonprofit_dppo_sources_incomplete' })
    wrapper = mount(IncomeTaxReport, { attachTo: document.body })
    await flushPromises()
    expect(link(wrapper, 'nonprofit-dppo-link')?.props('to')).toMatchObject({ name: 'accounting-nonprofit-dppo' })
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

  it('keeps the reason but hides the result decision link without the closing permission', async () => {
    m.deniedWrite = 'accounting.periods.close'
    m.get.mockRejectedValue({ message: 'Výsledek čeká na rozhodnutí', code: 'statement_result_pending_approval_unresolved' })
    m.listPeriods.mockResolvedValue([{ id: 9, fiscal_year: 2025, starts_on: '2025-01-01', ends_on: '2025-12-31' }])
    wrapper = mount(IncomeTaxReport, { attachTo: document.body })
    await flushPromises()
    expect(wrapper.text()).toContain('Výsledek čeká na rozhodnutí')
    expect(link(wrapper, 'result-decision-link')).toBeUndefined()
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
