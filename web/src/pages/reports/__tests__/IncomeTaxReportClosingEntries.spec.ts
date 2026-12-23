import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { reactive } from 'vue'
import type { PreFinalizeCheckResult, TaxReturnState, taxReturnApi } from '@/api/taxReturn'

// Předfinalizační kontrola DPPO: uzávěrka původního systému převedená jako ruční zápis
// (closing_entries_misclassified) blokuje finalizaci a nabízí přeznačení z UI.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  listPeriods: vi.fn(),
  canRead: true,
  taxpayerType: 'po' as 'po' | 'fo',
  get: vi.fn(),
  prefinalizeCheck: vi.fn<typeof taxReturnApi.prefinalizeCheck>(),
  download: vi.fn(),
  reportPdfUrl: vi.fn(),
  relabel: vi.fn(),
}))
vi.mock('@/api/closing', () => ({ closingApi: { relabelTakenOverClosing: m.relabel } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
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
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  accountingPeriodRoute: (fiscalYear?: number) => ({ name: 'accounting-periods', query: { fiscal_year: String(fiscalYear) } }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayerType } }),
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
  wrapper = mount(IncomeTaxReport, { attachTo: document.body, global: { stubs: { Modal: { template: '<div><slot /><slot name="footer" /></div>' } } } })
  await flushPromises()
  return wrapper
}

describe('IncomeTaxReport.vue: uzávěrkové zápisy mimo uzávěrkový typ', () => {
  beforeEach(() => {
    m.route = reactive({ query: { type: 'po', year: '2025' } })
    m.listPeriods.mockReset().mockResolvedValue([])
    m.canRead = true
    m.taxpayerType = 'po'
    m.get.mockReset()
    m.prefinalizeCheck.mockReset()
    m.relabel.mockReset()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  it('blokuje finalizaci, odkáže zápisy do deníku a po přeznačení načte přiznání znovu', async () => {
    const blocked: PreFinalizeCheckResult = {
      checks: [{ key: 'closing_entries_misclassified', severity: 'blocker', ok: false, value: {
        period_id: 5, count: 1, transfers_pl: 1, amount: 20000, relabel_ids: [41],
        items: [{ doc_type: 'journal_entry', doc_id: 41, doc_no: 'ZAV0001', doc_date: '2025-12-31', note: 'Převod nákladů a výnosů', amount: 20000, transfers_pl: true, relabelable: true }],
      } }],
      summary: { ok: 0, warning: 0, blocker: 1, na: 0 },
      can_finalize: false,
    }
    const w = await mountPage({ ...makeState('po'), prefinalize_check: blocked })
    expect(w.find('[data-test="prefinalize-blockers"]').exists()).toBe(true)
    expect(w.text()).toContain('taxReturn.check_closing_entries_misclassified')
    const link = w.findAllComponents({ name: 'RouterLink' }).find(c => c.text().includes('ZAV0001'))
    expect(link?.props('to')).toEqual({ name: 'accounting-journal', query: { entry_id: 41 } })

    m.relabel.mockResolvedValue({ period_id: 5, entry_ids: [41], revert: false })
    const calls = m.get.mock.calls.length
    await w.get('[data-test="closing-misclassified-relabel"]').trigger('click')
    await w.get('[data-test="closing-misclassified-reason"]').setValue('Uzávěrka z původního programu')
    await w.get('[data-test="closing-misclassified-confirm"]').trigger('click')
    await flushPromises()
    expect(m.relabel).toHaveBeenCalledWith(5, [41], 'Uzávěrka z původního programu')
    expect(m.get.mock.calls.length).toBeGreaterThan(calls)
  })

  it('u nevyrovnané rozvahy v příloze vede na neuzavřený rok i na rozvahu', async () => {
    const balance = (prior_year: number | null): PreFinalizeCheckResult => ({
      checks: [{ key: 'balance_sheet_balanced', severity: 'warning', ok: false, value: {
        period_id: 7, as_of: '2025-12-31', assets: 500, liabilities: 530.5, diff: -30.5, prior_year,
      } }],
      summary: { ok: 0, warning: 1, blocker: 0, na: 0 },
      can_finalize: true,
    })
    const target = (w: VueWrapper, id: string) => w.findAllComponents({ name: 'RouterLink' }).find(c => c.attributes('data-testid') === id)?.props('to')

    let w = await mountPage({ ...makeState('po'), prefinalize_check: balance(2024) })
    expect(w.text()).toContain('taxReturn.check_balance_prior_open')
    expect(target(w, 'balance-sheet-prior-period')).toEqual({ name: 'accounting-periods', query: { fiscal_year: '2024' } })
    expect(target(w, 'balance-sheet-open')).toEqual({ name: 'accounting-balance-sheet', query: { period_id: '7' } })
    w.unmount()

    w = await mountPage({ ...makeState('po'), prefinalize_check: balance(null) })
    expect(w.text()).toContain('taxReturn.check_balance_unknown')
    expect(target(w, 'balance-sheet-prior-period')).toBeUndefined()
    expect(target(w, 'balance-sheet-open')).toEqual({ name: 'accounting-balance-sheet', query: { period_id: '7' } })
  })
})
