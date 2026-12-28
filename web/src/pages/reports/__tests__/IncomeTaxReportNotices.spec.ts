import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { reactive } from 'vue'
import type { PreFinalizeCheckResult, TaxReturnState, taxReturnApi } from '@/api/taxReturn'

// Upozornění v detailu DPPO: finalizované přiznání, jehož účetnictví se po finalizaci
// změnilo, a neúplná projekce uzávěrky, když náhled některého kroku selhal.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  listPeriods: vi.fn(),
  canRead: true,
  taxpayerType: 'po' as 'po' | 'fo',
  get: vi.fn(),
  prefinalizeCheck: vi.fn<typeof taxReturnApi.prefinalizeCheck>(),
  download: vi.fn(),
  reportPdfUrl: vi.fn(),
  saveInputs: vi.fn(),
  lookupAres: vi.fn(),
}))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    saveInputs: m.saveInputs,
    prefinalizeCheck: m.prefinalizeCheck,
    reportPdfUrl: m.reportPdfUrl,
    xmlUrl: () => '/api/tax-return/po/2025/xml',
    previewXmlUrl: () => '/api/tax-return/fo/2025/xml/preview',
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: vi.fn().mockResolvedValue({ schedules: [] }),
    insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: m.listPeriods } }))
vi.mock('@/api/clients', () => ({ clientsApi: { lookupAres: m.lookupAres } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  apiErrorCode: (e: unknown) => String((e as { code?: string })?.code ?? ''),
  accountingPeriodRoute: (fiscalYear?: number) => ({ name: 'accounting-periods', query: { fiscal_year: String(fiscalYear) } }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayerType, ic: '12345679' } }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: () => m.canRead, canWrite: () => true }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => m.route,
  useRouter: () => ({ replace: vi.fn(), push: vi.fn() }),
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

describe('IncomeTaxReport.vue: upozornění DPPO', () => {
  beforeEach(() => {
    m.route = reactive({ query: { type: 'po', year: '2025' } })
    m.listPeriods.mockReset().mockResolvedValue([])
    m.canRead = true
    m.taxpayerType = 'po'
    m.get.mockReset()
    m.prefinalizeCheck.mockReset()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  it('shows a blocking pre-finalize check and refreshes it when the browser tab is visible again', async () => {
    const blocked: PreFinalizeCheckResult = {
      checks: [{ key: 'draft_assets_551', severity: 'blocker', ok: false, value: { assets: 1, amount: 12000, taken_over: 12000 } }],
      summary: { ok: 0, warning: 0, blocker: 1, na: 0 },
      can_finalize: false,
    }
    const w = await mountPage({ ...makeState('po'), prefinalize_check: blocked })
    expect(w.find('[data-test="prefinalize-blockers"]').exists()).toBe(true)
    // Blokace má cestu k vyřešení: hromadné zařazení převzatých karet za rok přiznání.
    const resolve = w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-testid') === 'draft-assets-resolve')
    expect(resolve?.props('to')).toMatchObject({ name: 'accounting-assets', query: { status: 'taken_over_draft' } })
    expect(String((resolve?.props('to') as { query: Record<string, string> }).query.taken_over_year)).toMatch(/^\d{4}$/)

    m.prefinalizeCheck.mockResolvedValue({
      checks: [{ key: 'draft_assets_551', severity: 'warning', ok: true, value: { assets: 0, amount: 0, taken_over: 0 } }],
      summary: { ok: 1, warning: 0, blocker: 0, na: 0 },
      can_finalize: true,
    })
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.prefinalizeCheck).toHaveBeenCalled()
    expect(w.find('[data-test="prefinalize-blockers"]').exists()).toBe(false)
  })

  it('leads from the decree that blocks finalization to the settings', async () => {
    const w = await mountPage({ ...makeState('po'), prefinalize_check: {
      checks: [
        { key: 'accounting_decree_xml', severity: 'blocker', ok: false, value: { decree: '501' } },
        { key: 'unsupported_accounting_decree_unsupported', severity: 'warning', ok: false, value: { message: 'Závěrka', action: 'EPO' } },
      ],
      summary: { ok: 0, warning: 1, blocker: 1, na: 0 }, can_finalize: false,
    } })
    const link = w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-testid') === 'accounting-decree-settings')
    expect(link?.props('to')).toEqual({ name: 'admin-settings', query: { tab: 'accounting' }, hash: '#settings-accounting-decree' })
    // Varování o povolené finalizaci by blokaci odporovalo.
    expect(w.text()).not.toContain('taxReturn.unsupported_warning_hint')
  })

  it('lets the undecided return type be chosen or verified in ARES', async () => {
    const state = { ...makeState('po'), prefinalize_check: {
      checks: [{ key: 'unsupported_return_type_undecided', severity: 'warning', ok: false, value: { message: 'První období', action: 'Vyberte typ' } }],
      summary: { ok: 0, warning: 1, blocker: 0, na: 0 }, can_finalize: true,
    } } as ReturnType<typeof makeState> & { prefinalize_check: PreFinalizeCheckResult }
    const w = await mountPage(state)
    m.lookupAres.mockResolvedValue({})
    await w.get('[data-testid="return-type-ares"]').trigger('click')
    await flushPromises()
    expect(m.lookupAres).toHaveBeenCalledWith('12345679')
    expect(m.get).toHaveBeenCalledTimes(2)

    m.saveInputs.mockResolvedValue({ ...state, prefinalize_check: null })
    await w.get('[data-testid="return-type-choose-M"]').trigger('click')
    await flushPromises()
    expect(m.saveInputs.mock.calls[0]![2]).toMatchObject({ return_type: 'M' })
    expect(w.find('[data-testid="return-type-actions"]').exists()).toBe(false)
  })

  it('gives every DPFO pre-finalize finding a path to fix it', async () => {
    m.route = reactive({ query: { type: 'fo', year: '2025' } })
    m.taxpayerType = 'fo'
    const checks: PreFinalizeCheckResult = {
      checks: [
        { key: 'cash_journal', severity: 'warning', ok: false, value: { message: 'Nezařazený pohyb', count: 3, sources: [{ source_type: 'bank', source_id: 7, date: '2025-03-01' }] } },
        { key: 'bank_allocation_exceeds_movement', severity: 'warning', ok: false, value: { message: 'Převis', count: 1, sources: [{ source_type: 'bank', source_id: 9, date: '2025-04-01' }] } },
        { key: 'dpfo_expense_mode', severity: 'warning', ok: false, value: { expense_mode: 'pausal', expense_rate: 60 } },
        { key: 'tax_evidence_closing', severity: 'warning', ok: false, value: null },
        { key: 'dpfo_expense_mode_mixed', severity: 'blocker', ok: false, value: { message: 'Sjednoťte způsob' } },
        { key: 'tax_office_code', severity: 'warning', ok: false, value: { office: '2000', workplace: '' } },
      ],
      summary: { ok: 0, warning: 4, blocker: 1, na: 0 },
      can_finalize: true,
    }
    const w = await mountPage({ ...makeState('fo'), prefinalize_check: checks })

    const links = w.findAllComponents({ name: 'RouterLink' }).filter(c => c.attributes('data-test') === 'prefinalize-open-cash-journal')
    expect(links).toHaveLength(2)
    expect(links[0].props('to')).toEqual({ name: 'tax-evidence-cash-journal', query: { year: '2025', classification: 'nezarazeno' } })
    expect(links[1].props('to')).toEqual({ name: 'tax-evidence-cash-journal', query: { year: '2025', source_type: 'bank', source_id: '9' } })
    expect(w.findAll('[data-test="prefinalize-open-profile"]')).toHaveLength(3)
    const settings = w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-test') === 'prefinalize-open-settings')
    expect(settings?.props('to')).toEqual({ name: 'admin-settings', query: { tab: 'accounting' } })
    expect(w.text()).toContain('taxReturn.check_issue_count')
    // Neznámý klíč nálezu nesmí zobrazit holý překladový klíč.
    expect(w.text()).not.toContain('taxReturn.check_cash_journal')
  })

  it('offers the settings link for an invalid tax office code in DPPO too', async () => {
    const checks: PreFinalizeCheckResult = {
      checks: [
        { key: 'tax_office_code', severity: 'warning', ok: false, value: { office: '2707', workplace: '', problem: 'office_unknown' } },
      ],
      summary: { ok: 0, warning: 1, blocker: 0, na: 0 },
      can_finalize: true,
    }
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks })

    const settings = w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-test') === 'prefinalize-open-settings')
    expect(settings?.props('to')).toEqual({ name: 'admin-settings', query: { tab: 'accounting' } })
    expect(w.text()).toContain('taxReturn.check_tax_office_detail')
  })

  it('links a missing authorised person of DPPO to company settings', async () => {
    const checks: PreFinalizeCheckResult = {
      checks: [{ key: 'corporate_signer', severity: 'warning', ok: false, value: null }],
      summary: { ok: 0, warning: 1, blocker: 0, na: 0 },
      can_finalize: true,
    }
    const w = await mountPage({ ...makeState('po'), prefinalize_check: checks })

    const link = w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-testid') === 'corporate-signer-settings')
    expect(link?.props('to')).toEqual({ name: 'admin-settings', query: { tab: 'accounting' }, hash: '#settings-signer' })
    expect(w.text()).toContain('taxReturn.check_corporate_signer_missing')
  })

  it('warns when the books changed after the return was finalized', async () => {
    const w = await mountPage({ ...makeState('po', 'final'), books_current: false })
    expect(w.find('[data-test="books-changed"]').text()).toContain('taxReturn.books_changed_after_final')
  })

  it('shows a small profit difference that keeps the tax as info, not as stale books', async () => {
    const w = await mountPage({
      ...makeState('po', 'final'), books_current: false, books_current_reason: 'vh_differs_tax_same',
      books_vh: { stored: 3295583.22, current: 3295591.17, difference: 7.95 },
    })
    expect(w.find('[data-test="books-vh-differs"]').text()).toContain('taxReturn.books_vh_differs_tax_same')
    expect(w.find('[data-test="books-changed"]').exists()).toBe(false)
  })

  it('stays quiet while the books match or cannot be judged', async () => {
    for (const current of [true, null]) {
      const w = await mountPage({ ...makeState('po', 'final'), books_current: current })
      expect(w.find('[data-test="books-changed"]').exists()).toBe(false)
      w.unmount()
      wrapper = null
    }
  })

  it('lists closing steps missing from the projection', async () => {
    const state = makeState('po')
    state.podklady = { ...state.podklady, closing_projection: { items: [], warnings: [{ source: 'fx', reason: 'Chybí kurz ČNB' }] } } as typeof state.podklady
    const w = await mountPage(state)
    const box = w.find('[data-test="projection-warnings"]')
    expect(box.text()).toContain('taxReturn.projection_incomplete')
    expect(box.text()).toContain('taxReturn.proj_fx: Chybí kurz ČNB')
  })
})
