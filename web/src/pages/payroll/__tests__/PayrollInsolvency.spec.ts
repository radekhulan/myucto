import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import type { EnforcementMonthEvidence, InsolvencyOptions } from '@/api/payrollEnforcement'

const m = vi.hoisted(() => ({
  insolvencyOptions: vi.fn(),
  insolvencyEvidence: vi.fn(),
  saveInsolvencyEvidence: vi.fn(),
  cancelInsolvency: vi.fn(),
  person: vi.fn(),
  documentSearch: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
}))

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: { person: '3', period: '2026-06' } }),
}))

vi.mock('@/api/payrollEnforcement', () => ({
  payrollEnforcementApi: {
    insolvencyOptions: m.insolvencyOptions,
    insolvencyEvidence: m.insolvencyEvidence,
    saveInsolvencyEvidence: m.saveInsolvencyEvidence,
    cancelInsolvency: m.cancelInsolvency,
  },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    peoplePage: vi.fn().mockResolvedValue({ items: [], total: 0 }),
    person: m.person,
  },
}))

vi.mock('@/api/documents', () => ({ documentsApi: { search: m.documentSearch } }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: () => true, canWrite: () => true }),
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.success, error: m.error, warning: m.warning }),
}))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, locale: ref('cs') }),
}))

import PayrollInsolvency from '@/pages/payroll/PayrollInsolvency.vue'

function evidence(overrides: Partial<EnforcementMonthEvidence> = {}): EnforcementMonthEvidence {
  return {
    id: 1,
    employee_id: 3,
    period_start: '2026-06-01',
    claim_register_evidence_complete: false,
    dependants_evidence_complete: false,
    spouse_evidence_complete: false,
    pension_evidence: 'unknown',
    has_multiple_payers: false,
    protected_amount_override_minor_units: null,
    protected_amount_override_verified: false,
    insolvency_mode: 'approved_standard',
    insolvency_decision_verified: true,
    insolvency_recipient_verified: true,
    insolvency_payment_instruction_id: 10,
    insolvency_employment_id: 20,
    insolvency_institution_account_id: 30,
    insolvency_decision_document_id: 40,
    insolvency_payment_instruction_hash: 'a'.repeat(64),
    court_determined_amount_minor_units: null,
    row_version: 2,
    ...overrides,
  }
}

const options: InsolvencyOptions = {
  employments: [{
    id: 20,
    code: 'HPP',
    relation_type: 'employment',
    status: 'active',
    start_date: '2026-01-01',
    actual_start_date: '2026-01-01',
    end_date: null,
  }],
  recipient_accounts: [
    {
      id: 30,
      institution_id: 300,
      institution_code: 'INS-A',
      institution_name: 'Správce A',
      bank_account_masked: '••••/0100',
      currency_code: 'CZK',
      variable_symbol: null,
      specific_symbol: null,
      constant_symbol: null,
      valid_from: '2026-01-01',
      valid_to: null,
      source_kind: 'official_document',
      source_reference: 'synthetic:a',
      verified_on: '2026-01-02',
      row_version: 1,
    },
    {
      id: 31,
      institution_id: 301,
      institution_code: 'INS-B',
      institution_name: 'Správce B',
      bank_account_masked: '••••/0300',
      currency_code: 'CZK',
      variable_symbol: null,
      specific_symbol: null,
      constant_symbol: null,
      valid_from: '2026-01-01',
      valid_to: null,
      source_kind: 'official_document',
      source_reference: 'synthetic:b',
      verified_on: '2026-01-02',
      row_version: 1,
    },
  ],
}

describe('PayrollInsolvency', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.person.mockResolvedValue({ id: 3, full_name: 'Syntetická osoba' })
    m.insolvencyOptions.mockResolvedValue(options)
    m.insolvencyEvidence.mockResolvedValue(evidence())
    m.saveInsolvencyEvidence.mockImplementation(async (_id, _period, payload) => ({
      ...evidence(),
      ...payload,
      row_version: 3,
    }))
    m.cancelInsolvency.mockResolvedValue(evidence({ insolvency_mode: 'none' }))
    m.documentSearch.mockResolvedValue([])
  })

  it('works without an enforcement case and replays the immutable instruction', async () => {
    const wrapper = mount(PayrollInsolvency)
    await flushPromises()

    expect(m.insolvencyOptions).toHaveBeenCalledWith(3, '2026-06')
    await wrapper.get('[data-test="insolvency-save"]').trigger('click')
    await flushPromises()

    expect(m.saveInsolvencyEvidence).toHaveBeenCalledWith(
      3,
      '2026-06',
      expect.objectContaining({ insolvency_payment_instruction_id: 10 }),
    )
  })

  it('drops the old instruction id when the payment target changes', async () => {
    const wrapper = mount(PayrollInsolvency)
    await flushPromises()

    await wrapper.get('[data-test="insolvency-account"]').setValue('31')
    await wrapper.get('[data-test="insolvency-save"]').trigger('click')
    await flushPromises()

    expect(m.saveInsolvencyEvidence).toHaveBeenCalledWith(
      3,
      expect.any(String),
      expect.objectContaining({
        insolvency_institution_account_id: 31,
        insolvency_payment_instruction_id: null,
      }),
    )
  })

  /*
   * Uložit se u schváleného oddlužení zašedne, dokud nejsou pracovní vztah, účet
   * správce a rozhodnutí pohromadě. Bez věty pod tlačítkem to byla mrtvá plocha:
   * účetní neměla jak zjistit, KTERÝ z těch tří údajů chybí.
   */
  it('names the missing piece of the approved instruction under the disabled save', async () => {
    m.insolvencyEvidence.mockResolvedValue(evidence({
      insolvency_payment_instruction_id: null,
      insolvency_decision_document_id: null,
    }))
    const wrapper = mount(PayrollInsolvency)
    await flushPromises()

    const save = wrapper.get('[data-test="insolvency-save"]')
    expect(save.attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-test="insolvency-save-blocked"]').text())
      .toBe('payroll.insolvency.blocked.document')
  })

  /*
   * Soudem určená splátka (§ 398 odst. 5 IZ) je od nálezu N-09 vstupem
   * výpočtu, takže bez ní nemá co uložit — a účetní se to dozví hned tady,
   * ne až po spuštění mzdového běhu.
   */
  it('blocks the court-determined mode until the instalment is filled in', async () => {
    m.insolvencyEvidence.mockResolvedValue(evidence({
      insolvency_mode: 'court_determined_amount',
      court_determined_amount_minor_units: null,
    }))
    const wrapper = mount(PayrollInsolvency)
    await flushPromises()

    expect(wrapper.get('[data-test="insolvency-save"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-test="insolvency-save-blocked"]').text())
      .toBe('payroll.insolvency.blocked.court_amount')
  })

  /*
   * Soudem určená splátka se sráží pro insolvenčního správce
   * (§ 406 odst. 3 písm. d) IZ), takže potřebuje týž neměnný platební pokyn
   * jako standardní oddlužení — vztah, účet i rozhodnutí zůstávají na
   * obrazovce viditelné a odesílají se s ověřením.
   */
  it('saves the court-determined mode with the instalment and the payment target', async () => {
    m.insolvencyEvidence.mockResolvedValue(evidence({
      insolvency_mode: 'court_determined_amount',
      court_determined_amount_minor_units: 500_000,
    }))
    const wrapper = mount(PayrollInsolvency)
    await flushPromises()

    await wrapper.get('[data-test="insolvency-court-amount"]').setValue('5 000')
    expect(wrapper.get('[data-test="insolvency-employment"]').isVisible()).toBe(true)
    expect(wrapper.get('[data-test="insolvency-save"]').attributes('disabled')).toBeUndefined()
    await wrapper.get('[data-test="insolvency-save"]').trigger('click')
    await flushPromises()

    expect(m.saveInsolvencyEvidence).toHaveBeenCalledWith(
      3,
      '2026-06',
      expect.objectContaining({
        court_determined_amount_minor_units: 500_000,
        insolvency_decision_verified: true,
        insolvency_recipient_verified: true,
        insolvency_employment_id: 20,
        insolvency_institution_account_id: 30,
        insolvency_decision_document_id: 40,
        insolvency_payment_instruction_id: 10,
      }),
    )
  })

  /*
   * Hláška „Doplňte jej v Nastavení mezd" nechala účetní hledat, kde přesně.
   * Účet správce je „Jiný příjemce" v Platebních účtech institucí, odkaz vede rovnou tam.
   */
  it('links to the institution accounts when no administrator account exists', async () => {
    m.insolvencyOptions.mockResolvedValue({ ...options, recipient_accounts: [] })
    m.insolvencyEvidence.mockResolvedValue(evidence({
      insolvency_institution_account_id: null,
      insolvency_payment_instruction_id: null,
    }))
    const RouterLinkStub = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
    const wrapper = mount(PayrollInsolvency, { global: { stubs: { RouterLink: RouterLinkStub } } })
    await flushPromises()

    const target = JSON.stringify({ path: '/payroll/settings', query: { tab: 'institutions' } })
    const link = wrapper.get('[data-test="insolvency-open-accounts"]')
    expect(link.attributes('data-to')).toBe(target)
    const blocked = wrapper.get('[data-test="insolvency-save-blocked"]')
    expect(blocked.text()).toContain('payroll.insolvency.blocked.account')
    expect(blocked.find('a').attributes('data-to')).toBe(target)
  })

  it('reloads evidence and options after a row-version conflict', async () => {
    m.saveInsolvencyEvidence.mockRejectedValueOnce({
      response: { data: { error: { code: 'row_version_conflict' } } },
    })
    const wrapper = mount(PayrollInsolvency)
    await flushPromises()
    m.insolvencyOptions.mockClear()
    m.insolvencyEvidence.mockClear()

    await wrapper.get('[data-test="insolvency-save"]').trigger('click')
    await flushPromises()

    expect(m.insolvencyOptions).toHaveBeenCalledOnce()
    expect(m.insolvencyEvidence).toHaveBeenCalledOnce()
    expect(m.warning).toHaveBeenCalled()
  })
})
