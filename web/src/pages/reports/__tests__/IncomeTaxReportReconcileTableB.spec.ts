import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { reactive } from 'vue'
import type { TaxReturnState, taxReturnApi } from '@/api/taxReturn'

// Porovnání s podaným přiznáním: řádky II. oddílu a zvlášť tabulka B přílohy č. 1 (odpisy).
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  listPeriods: vi.fn(),
  canRead: true,
  taxpayerType: 'po' as 'po' | 'fo',
  get: vi.fn(),
  prefinalizeCheck: vi.fn<typeof taxReturnApi.prefinalizeCheck>(),
  download: vi.fn(),
  reportPdfUrl: vi.fn(),
  reconcile: vi.fn(),
  filedImportPreview: vi.fn(),
  filedImport: vi.fn(),
}))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    prefinalizeCheck: m.prefinalizeCheck,
    reportPdfUrl: m.reportPdfUrl,
    reconcile: m.reconcile,
    filedImportPreview: m.filedImportPreview,
    filedImport: m.filedImport,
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
  wrapper = mount(IncomeTaxReport, { attachTo: document.body })
  await flushPromises()
  return wrapper
}

function diff(rows: { line: number, label: string, our: number, filed: number }[]) {
  const out = rows.map(r => ({ line: r.line, code: String(r.line), label: r.label, our_value: r.our, filed_value: r.filed,
    diff: r.our - r.filed, match: Math.abs(r.our - r.filed) <= 1, filed_present: true }))
  const mismatched = out.filter(r => !r.match).length
  return { rows: out, matched: out.length - mismatched, mismatched, max_abs_diff: 0, max_abs_diff_line: null }
}

describe('IncomeTaxReport.vue: porovnání s podaným přiznáním', () => {
  beforeEach(() => {
    m.route = reactive({ query: { type: 'po', year: '2025' } })
    m.listPeriods.mockReset().mockResolvedValue([])
    m.canRead = true
    m.taxpayerType = 'po'
    m.get.mockReset()
    m.reconcile.mockReset()
    m.filedImportPreview.mockReset()
    m.filedImport.mockReset()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  const preview = {
    current: { exists: false, row_version: 0 }, filing: { dapdpp_forma: 'B' },
    losses: { year_loss: 0, applied: 0 }, proposed: {}, diff: diff([]), notices: [], input_mismatches: 0,
  }
  async function pick(w: VueWrapper, name: string) {
    const input = w.get('[data-testid="reconcile-file"]')
    const file = new File(['<x/>'], name)
    Object.defineProperty(input.element, 'files', { configurable: true, value: [file] })
    await input.trigger('change')
    return file
  }

  it('umožní převzetí po načtení, hlídá rozepsaná data a pošle verzi náhledu', async () => {
    const w = await mountPage(makeState('po'))
    m.filedImportPreview.mockResolvedValue(preview)
    m.filedImport.mockResolvedValue({ ...preview, status: 'created' })
    const file = await pick(w, 'a.xml')
    await w.get('[data-testid="filed-import-preview"]').trigger('click')
    await flushPromises()
    const apply = w.get('[data-testid="filed-import-apply"]')
    expect(apply.attributes('disabled')).toBeUndefined()
    const page = w.vm as unknown as { inputs: Record<string, unknown> }
    page.inputs.notes = 'Rozepsáno'
    await flushPromises()
    expect(apply.attributes('disabled')).toBeDefined()
    page.inputs.notes = ''
    await flushPromises()
    await apply.trigger('click')
    await flushPromises()
    expect(m.filedImport).toHaveBeenCalledWith(2025, file, 'radne', undefined, 0)
  })

  it('nehlásí úspěch při blokované ztrátě a rozlišuje úplnou shodu v náhledu', async () => {
    const w = await mountPage(makeState('po'))
    m.filedImportPreview.mockResolvedValueOnce({ ...preview, blocked: 'Ztráta už je evidovaná' }).mockResolvedValueOnce(preview)
    await pick(w, 'ztrata.xml')
    await w.get('[data-testid="filed-import-preview"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="filed-import-apply"]').attributes('disabled')).toBeDefined()
    const blocked = w.get('[data-testid="filed-import"]').text()
    expect(blocked).toContain('Ztráta už je evidovaná')
    expect(blocked).not.toContain('taxReturn.filed_import_input_match')
    expect(blocked).not.toContain('taxReturn.reconcile_all_match')
    await pick(w, 'shoda.xml')
    await w.get('[data-testid="filed-import-preview"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="filed-import"]').text()).toContain('taxReturn.reconcile_all_match')
  })

  it('výměna XML zruší předchozí náhled i opožděnou odpověď', async () => {
    const w = await mountPage(makeState('po'))
    m.filedImportPreview.mockResolvedValueOnce(preview)
    await pick(w, 'a.xml')
    await w.get('[data-testid="filed-import-preview"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="filed-import"]').exists()).toBe(true)
    await pick(w, 'b.xml')
    expect(w.find('[data-testid="filed-import"]').exists()).toBe(false)
    let finish!: (value: typeof preview) => void
    m.filedImportPreview.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    await w.get('[data-testid="filed-import-preview"]').trigger('click')
    await pick(w, 'c.xml')
    finish(preview)
    await flushPromises()
    expect(w.find('[data-testid="filed-import"]').exists()).toBe(false)
  })

  it('shows the depreciation table of the filing as its own section', async () => {
    m.reconcile.mockResolvedValue({
      filing: { verze_pis: '09.01', dapdpp_forma: 'B', typ_zo: 'A', zdobd_od: '2025-01-01', zdobd_do: '2025-12-31', supplier: { ic: '', dic: '', name: '' }, rate_pct: 21 },
      amendment: { kc_dppiv1: null, kc_dppiv2: null, kc_dppiv3: null, d_zjist: '' },
      extra: {},
      diff: diff([{ line: 10, label: 'VH', our: 100, filed: 100 }]),
      table_b: diff([{ line: 9, label: 'Fotovoltaika', our: 0, filed: 500 }, { line: 11, label: 'Úhrn', our: 0, filed: 500 }]),
      warnings: [], variant: 'radne', variant_seq: 1, return_status: null,
    })
    const w = await mountPage(makeState('po'))
    const input = w.get('[data-testid="reconcile-file"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['<x/>'], 'podani.xml')] })
    await input.trigger('change')
    await w.get('[data-testid="reconcile-run"]').trigger('click')
    await flushPromises()

    const section = w.get('[data-testid="reconcile-section-table_b"]')
    expect(section.text()).toContain('taxReturn.reconcile_table_b_title')
    expect(w.text()).toContain('Fotovoltaika')
    expect(w.text()).toContain('taxReturn.reconcile_all_match')
    expect(w.text()).toContain('taxReturn.reconcile_summary')
  })
})
