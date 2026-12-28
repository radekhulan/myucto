import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { reactive } from 'vue'

// Koncept opravného a dodatečného přiznání: smazání, další dodatečné a dotaz na neuložené údaje.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  get: vi.fn(),
  deleteDraft: vi.fn(),
  confirm: vi.fn(),
  discard: vi.fn(),
}))

vi.mock('@/composables/useConfirmDialog', () => ({ confirmDialog: m.confirm, confirmDiscardChanges: m.discard }))
vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    deleteDraft: m.deleteDraft,
    prefinalizeCheck: vi.fn().mockResolvedValue({ checks: [], can_finalize: true }),
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: vi.fn().mockResolvedValue({ schedules: [] }),
    insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { lookupAres: vi.fn() } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  apiErrorCode: (e: unknown) => String((e as { code?: string })?.code ?? ''),
  accountingPeriodRoute: () => ({ name: 'accounting-periods' }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: vi.fn() }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { taxpayer_type: 'po', ic: '12345679' } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('vue-router', () => ({
  useRoute: () => m.route,
  useRouter: () => ({ replace: vi.fn(), push: vi.fn() }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/composables/useYearOptions', async () => {
  const { computed } = await import('vue')
  return { useYearOptions: () => computed(() => [2026, 2025]) }
})
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return {
    ...actual,
    useI18n: () => ({ t: (key: string) => key, tm: () => [], rt: (v: unknown) => String(v), te: () => false, locale: { value: 'cs' } }),
  }
})

import IncomeTaxReport from '@/pages/reports/IncomeTaxReport.vue'

type Status = 'draft' | 'final'
let additional: Status[] = []

function makeState(variant = 'radne', seq = 1) {
  const list = additional.map((status, i) => ({ variant: 'dodatecne', variant_seq: i + 1, status, updated_at: null }))
  const variantSeq = variant === 'dodatecne' ? (seq || Math.max(1, list.length)) : 1
  return {
    return: {
      year: 2025, type: 'po', variant, variant_seq: variantSeq, row_version: 7, inputs: {},
      status: variant === 'dodatecne' ? additional[variantSeq - 1] ?? 'draft' : 'draft',
      last_submission_id: null, final_snapshot_id: null, finalized_at: null, finalized_by: null, updated_at: null,
    },
    form_code: 'dppdp9', variant, variant_seq: variantSeq, available_variants: list, last_known_tax_suggested: null,
    computed: {
      lines: [], tax: 0, advances_paid: 0, balance_due: 0, projection: null, summary: {}, warnings: [],
      next_advances: { regime: 'none', count: 0, amount: 0, total: 0, note: '' },
    },
    podklady: {
      period: { starts_on: '2025-01-01', ends_on: '2025-12-31' },
      suggestions: { addbacks: [], deductions: [] }, bank_accounts: [], bank_account: null, profile: {},
    },
    warnings: [], tax_losses: { losses: [], available_total: 0, suggested: 0, carry_years: 5 },
    prefinalize_check: null, snapshot: null, constants_year: 2025,
  }
}

let wrapper: VueWrapper | null = null
const page = () => wrapper!
const button = (label: string) => page().findAll('button').find(b => b.text().includes(label))
async function click(label: string) {
  await button(label)!.trigger('click')
  await flushPromises()
}

describe('IncomeTaxReport.vue: koncept opravného a dodatečného přiznání', () => {
  beforeEach(async () => {
    m.route = reactive({ query: { type: 'po', year: '2025' } })
    additional = []
    m.get.mockReset().mockImplementation(async (_type: string, _year: number, variant?: string, seq?: number) => makeState(variant, seq))
    m.deleteDraft.mockReset().mockResolvedValue({})
    m.confirm.mockReset().mockResolvedValue(true)
    m.discard.mockReset().mockResolvedValue(false)
    wrapper = mount(IncomeTaxReport, { attachTo: document.body })
    await flushPromises()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  it('deletes a corrective draft after confirmation and returns to the regular return', async () => {
    expect(button('taxReturn.delete_draft')).toBeUndefined()
    await click('taxReturn.variant_opravne')
    m.confirm.mockResolvedValueOnce(false)
    await click('taxReturn.delete_draft')
    expect(m.deleteDraft).not.toHaveBeenCalled()
    await click('taxReturn.delete_draft')
    expect(m.deleteDraft).toHaveBeenCalledWith('po', 2025, 7, 'opravne', 1)
    expect(m.get.mock.lastCall?.[2] ?? 'radne').toBe('radne')
    expect(button('taxReturn.delete_draft')).toBeUndefined()
  })

  it('offers another additional return only when the previous one is locked', async () => {
    additional = ['draft']
    await click('taxReturn.variant_dodatecne')
    expect(page().get('[data-testid="dodatecne-new"]').attributes('disabled')).toBeDefined()
    expect(page().get('[data-testid="dodatecne-new"]').attributes('title')).toBe('taxReturn.dodatecne_new_blocked')
    await click('taxReturn.variant_radne')
    additional = ['final']
    await click('taxReturn.variant_dodatecne')
    expect(page().get('[data-testid="dodatecne-new"]').attributes('disabled')).toBeUndefined()
  })

  it('asks before switching the kind or the year with unsaved data', async () => {
    await page().get('textarea').setValue('Rozepsaná poznámka')
    const calls = m.get.mock.calls.length
    await click('taxReturn.variant_opravne')
    const year = page().get<HTMLSelectElement>('[data-testid="tax-return-year"]')
    await year.setValue('2026')
    await flushPromises()
    expect(m.discard).toHaveBeenCalledTimes(2)
    expect(m.get.mock.calls.length).toBe(calls)
    expect(year.element.value).toBe('2025')
    m.discard.mockResolvedValue(true)
    await year.setValue('2026')
    await flushPromises()
    expect(m.get.mock.lastCall?.[1]).toBe(2026)
  })
})
