import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import type {
  EnforcementCaseDetail,
  EnforcementCaseParty,
  EnforcementCaseSummary,
  EnforcementClaimBreakdown,
  EnforcementDependant,
  EnforcementMonthEvidence,
} from '@/api/payrollEnforcement'

const m = vi.hoisted(() => ({
  routeQuery: {} as Record<string, string | string[]>,
  routerReplace: vi.fn(),
  casesPage: vi.fn(),
  detail: vi.fn(),
  parties: vi.fn(),
  claimBreakdowns: vi.fn(),
  recipientInstructions: vi.fn(),
  appendRecipientInstruction: vi.fn(),
  appendClaimBreakdown: vi.fn(),
  documentSearch: vi.fn(),
  monthEvidence: vi.fn(),
  dependants: vi.fn(),
  addDependant: vi.fn(),
  updateDependant: vi.fn(),
  deleteDependant: vi.fn(),
  peoplePage: vi.fn(),
  person: vi.fn(),
  institutionAccounts: vi.fn(),
  deleteCase: vi.fn(),
  updateClaim: vi.fn(),
  deleteClaim: vi.fn(),
  transition: vi.fn(),
  terminationNotices: vi.fn(),
  recipients: vi.fn(),
  canRead: vi.fn(),
  canWrite: vi.fn(),
  error: vi.fn(),
  success: vi.fn(),
}))

// Stránka čte předvýběr z adresy (odkaz z karty zaměstnance), takže potřebuje
// router. Originál se rozprostře, ať zůstanou i ostatní exporty (RouterLink).
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: m.routeQuery }),
  useRouter: () => ({ replace: m.routerReplace }),
}))

vi.mock('@/api/payrollEnforcement', () => ({
  pensionEvidenceValues: ['unknown', 'none', 'verified'],
  spousePensionEvidenceOptions: ['documented', 'not_documented'],
  spousePensionHolderOptions: ['debtor', 'spouse_partner'],
  spousePensionKindOptions: [
    'old_age',
    'invalidity_second_degree',
    'invalidity_third_degree',
    'orphan',
  ],
  payrollEnforcementApi: {
    casesPage: m.casesPage,
    detail: m.detail,
    parties: m.parties,
    claimBreakdowns: m.claimBreakdowns,
    recipientInstructions: m.recipientInstructions,
    appendParty: vi.fn(),
    appendClaimBreakdown: m.appendClaimBreakdown,
    appendRecipientInstruction: m.appendRecipientInstruction,
    create: vi.fn(),
    addClaim: vi.fn(),
    updateClaim: m.updateClaim,
    deleteClaim: m.deleteClaim,
    updateEvidence: vi.fn(),
    transition: m.transition,
    terminationNotices: m.terminationNotices,
    deleteCase: m.deleteCase,
    monthEvidence: m.monthEvidence,
    saveMonthEvidence: vi.fn(),
    dependants: m.dependants,
    addDependant: m.addDependant,
    updateDependant: m.updateDependant,
    deleteDependant: m.deleteDependant,
  },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    peoplePage: m.peoplePage,
    person: m.person,
    institutionAccounts: m.institutionAccounts,
  },
}))

vi.mock('@/api/dataBox', () => ({
  dataBoxApi: { recipients: m.recipients },
}))

vi.mock('@/api/documents', () => ({
  documentsApi: { search: m.documentSearch },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: m.canRead, canWrite: m.canWrite }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ error: m.error, success: m.success, warning: vi.fn() }),
}))

// `useFormat` (sdílené formátování) táhne @/i18n, které volá skutečné
// `createI18n` — továrna proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, locale: ref('cs') }),
}))

// `useTablePrefs` jde přes Pinii a API; v testu stačí prázdné výchozí předvolby.
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: () => Promise.resolve(),
    getPagePrefs: () => computed(() => ({})),
    patchPagePrefs: () => {},
  }
})

import EnforcementCases from '@/pages/payroll/EnforcementCases.vue'
import PayrollPersonSearchSelect from '@/components/payroll/PayrollPersonSearchSelect.vue'

function summary(overrides: Partial<EnforcementCaseSummary> = {}): EnforcementCaseSummary {
  return {
    id: 11,
    employee_id: 3,
    full_name: 'Syntetický Povinný',
    case_kind: 'enforcement',
    status: 'received',
    effective_from: '2026-05-01',
    effective_to: null,
    evidence_complete: false,
    recipient_verified: false,
    row_version: 1,
    claim_count: 1,
    outstanding_minor_units: 250_000,
    created_at: '2026-05-01 08:00:00',
    updated_at: '2026-05-01 08:00:00',
    ...overrides,
  }
}

function page(cases: EnforcementCaseSummary[], total = cases.length, offset = 0) {
  return { cases, total, limit: 20, offset }
}

function detailOf(item: EnforcementCaseSummary): EnforcementCaseDetail {
  return {
    ...item,
    recipient_institution_id: null,
    claims: [],
    events: [],
    ledger: [],
    settlement: {
      claims: [],
      original_minor: 0,
      withheld_minor: 0,
      held_minor: 0,
      administrator_minor: 0,
      liability_minor: 0,
      settled_minor: 0,
      outstanding_minor: 0,
      remaining_to_withhold_minor: 0,
      remaining_minor: 0,
    },
  }
}

function verifiedClaim(): EnforcementCaseDetail['claims'][number] {
  return {
    id: 51,
    case_id: 11,
    legal_basis: 'statutory',
    category: 'non_priority',
    outstanding_minor_units: 250_000,
    maintenance_weight_minor_units: null,
    priority_date: '2026-05-01',
    first_payer_delivered_on: '2026-05-01',
    order_issued_on: '2026-05-01',
    legal_title_verified: true,
    order_or_notice_delivered: true,
    priority_classification_verified: true,
    agreement_verified: false,
    due_monetary_claim_verified: true,
    is_active: true,
    row_version: 1,
  }
}

function monthEvidenceOf(
  overrides: Partial<EnforcementMonthEvidence> = {},
): EnforcementMonthEvidence {
  return {
    id: 5,
    employee_id: 3,
    period_start: '2026-06-01',
    claim_register_evidence_complete: false,
    dependants_evidence_complete: false,
    spouse_evidence_complete: false,
    pension_evidence: 'unknown',
    has_multiple_payers: false,
    protected_amount_override_minor_units: null,
    protected_amount_override_verified: false,
    insolvency_mode: 'none',
    insolvency_decision_verified: false,
    insolvency_recipient_verified: false,
    insolvency_payment_instruction_id: null,
    insolvency_employment_id: null,
    insolvency_institution_account_id: null,
    insolvency_decision_document_id: null,
    insolvency_payment_instruction_hash: null,
    court_determined_amount_minor_units: null,
    row_version: 1,
    ...overrides,
  }
}

function dependantOf(overrides: Partial<EnforcementDependant> = {}): EnforcementDependant {
  return {
    id: 1,
    employee_id: 3,
    dependant_kind: 'dependant',
    // Platnost od roku 2020 do odvolání, ať test nezávisí na tom, kdy běží.
    valid_from: '2020-01-01',
    valid_to: null,
    eligibility_verified: true,
    excluded_for_maintenance: false,
    // Doložení důchodu podle nař. vlády č. 441/2024 Sb. U dítěte je bez významu;
    // testy manžela si ho přebijí přes overrides.
    quarter_pension_evidence: 'not_documented',
    quarter_pension_holder: null,
    quarter_pension_kind: null,
    quarter_pension_documented_on: null,
    row_version: 1,
    ...overrides,
  }
}

function mountPage() {
  return mount(EnforcementCases, { global: { stubs: { RouterLink: true } } })
}

/** Rozbalí jediný případ v seznamu a počká na doplňkové dotazy panelu. */
async function expandFirstCase(wrapper: ReturnType<typeof mountPage>) {
  await wrapper.get('[data-test="enforcement-detail-11"]').trigger('click')
  await flushPromises()
}

afterEach(() => {
  vi.useRealTimers()
})

describe('EnforcementCases', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.routeQuery = {}
    m.canRead.mockReturnValue(true)
    m.canWrite.mockReturnValue(true)
    m.casesPage.mockResolvedValue(page([summary()]))
    m.detail.mockImplementation(async () => detailOf(summary()))
    m.parties.mockResolvedValue([])
    m.claimBreakdowns.mockResolvedValue([])
    m.recipientInstructions.mockResolvedValue([])
    m.appendRecipientInstruction.mockResolvedValue({
      id: 93,
      revision_no: 2,
      effective_from: '2026-05-01',
      recipient_party_id: 72,
      payment_account_id: 91,
      source_document_id: 83,
      change_reason: 'Změna instrukce podle nového rozhodnutí.',
      created_at: '2026-05-01 08:00:00',
    })
    m.documentSearch.mockResolvedValue([])
    m.peoplePage.mockResolvedValue({ items: [], total: 0, limit: 25, offset: 0 })
    m.person.mockResolvedValue({ id: 3, full_name: 'Syntetický Povinný' })
    m.institutionAccounts.mockResolvedValue([])
    m.deleteCase.mockResolvedValue({ deleted: true, id: 11 })
    m.updateClaim.mockResolvedValue(verifiedClaim())
    m.deleteClaim.mockResolvedValue({
      deleted: true,
      id: 51,
      case_id: 11,
      case_row_version: 2,
    })
    m.monthEvidence.mockResolvedValue(monthEvidenceOf())
    m.dependants.mockResolvedValue([])
    m.terminationNotices.mockResolvedValue({ notices: [], preview: null, blocked_reason: 'Poměr trvá.' })
    m.recipients.mockResolvedValue([])
  })

  it('v pohybech srážek uvede měsíc a odliší pohyb nahrazený opravou mzdy', async () => {
    const entry = {
      claim_id: 51, month_result_id: 1, entry_kind: 'withheld' as const, amount_minor_units: 370_900,
      actor_user_id: null, decision_event_id: null, created_at: '2027-01-11 10:18:32', period_start: '2027-01-01',
    }
    m.detail.mockResolvedValue({
      ...detailOf(summary()),
      ledger: [{ ...entry, id: 2, is_superseded: false }, { ...entry, id: 1, is_superseded: true }],
    })
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const rows = wrapper.findAll('[data-test="enforcement-ledger-entry"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('2027')
    expect(rows[0].text()).not.toContain('payroll.enforcement.ledger_superseded')
    expect(rows[1].text()).toContain('payroll.enforcement.ledger_superseded')
    expect(rows[1].get('dd').classes()).toContain('line-through')
    wrapper.unmount()
  })

  it('shows documented parties and the immutable claim breakdown in the case detail', async () => {
    const claim = verifiedClaim()
    m.detail.mockResolvedValue({ ...detailOf(summary()), claims: [claim] })
    m.parties.mockResolvedValue([{
      id: 71,
      party_role: 'executor',
      revision_no: 2,
      effective_from: '2026-05-01',
      party_name: 'Syntetický exekutor',
      party_reference: 'TEST-EX-1',
      source_document_id: 81,
      created_at: '2026-05-01 08:00:00',
    } satisfies EnforcementCaseParty])
    m.claimBreakdowns.mockResolvedValue([{
      id: 72,
      revision_no: 1,
      principal_minor_units: 200_000,
      interest_minor_units: 25_000,
      costs_minor_units: 25_000,
      maintenance_minor_units: 0,
      total_minor_units: 250_000,
      source_document_id: 82,
      change_reason: null,
      created_at: '2026-05-01 08:00:00',
    } satisfies EnforcementClaimBreakdown])

    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const facts = wrapper.get('[data-test="enforcement-legal-facts"]')
    expect(facts.text()).toContain('Syntetický exekutor')
    expect(facts.text()).toContain('TEST-EX-1')
    expect(m.parties).toHaveBeenCalledWith(11)
    expect(m.claimBreakdowns).toHaveBeenCalledWith(11, 51)
    wrapper.unmount()
  })

  it('records a documented recipient instruction only through current legal party, verified account and DMS evidence', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const claim = verifiedClaim()
    m.detail.mockResolvedValue({ ...detailOf(summary()), claims: [claim] })
    m.parties.mockResolvedValue([
      {
        id: 71,
        party_role: 'executor',
        revision_no: 1,
        effective_from: '2026-05-01',
        party_name: 'Syntetický exekutor',
        party_reference: 'TEST-EX-1',
        source_document_id: 81,
        created_at: '2026-05-01 08:00:00',
      },
      {
        id: 72,
        party_role: 'beneficiary',
        revision_no: 1,
        effective_from: '2026-05-01',
        party_name: 'Syntetický oprávněný',
        party_reference: 'TEST-OPR-1',
        source_document_id: 82,
        created_at: '2026-05-01 08:00:00',
      },
    ] satisfies EnforcementCaseParty[])
    m.institutionAccounts.mockResolvedValue([{
      id: 91,
      supplier_id: 1,
      institution_id: 9,
      institution_type: 'other_recipient',
      institution_code: 'SYNTH-RECIPIENT',
      institution_name: 'Syntetický exekutor',
      bank_account: '1000000005/0100',
      bank_account_masked: '******0005/0100',
      currency_code: 'CZK',
      variable_symbol: '1234567890',
      specific_symbol: '55',
      constant_symbol: null,
      valid_from: '2026-01-01',
      valid_to: null,
      source_kind: 'manual_verified',
      source_reference: 'synthetic-test',
      verified_on: '2026-01-01',
      verified_by: 1,
      row_version: 1,
      created_at: '2026-01-01 00:00:00',
      updated_at: '2026-01-01 00:00:00',
    }])
    m.recipientInstructions.mockResolvedValueOnce([{
      id: 90,
      revision_no: 1,
      effective_from: '2026-05-01',
      recipient_party_id: 71,
      party_role: 'executor',
      party_name: 'Syntetický exekutor',
      payment_account_id: 91,
      source_document_id: 81,
      change_reason: 'Původní doložená instrukce.',
      created_at: '2026-05-01 08:00:00',
    }]).mockResolvedValueOnce([{
      id: 93,
      revision_no: 2,
      effective_from: '2026-05-01',
      recipient_party_id: 72,
      party_role: 'beneficiary',
      party_name: 'Syntetický oprávněný',
      payment_account_id: 91,
      source_document_id: 83,
      change_reason: 'Změna instrukce podle nového rozhodnutí.',
      created_at: '2026-05-01 08:00:00',
    }])
    m.documentSearch.mockResolvedValue([{
      id: 83,
      title: 'Syntetické rozhodnutí o změně účtu',
      doc_type: 'pdf',
    }])

    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const facts = wrapper.get('[data-test="enforcement-legal-facts"]')
    expect(facts.get('[data-test="recipient-instruction-history"]').text())
      .toContain('Původní doložená instrukce.')
    await facts.get('[data-test="add-recipient-instruction"]').trigger('click')
    await facts.get('[data-test="recipient-instruction-party"]').setValue('72')
    await facts.get('[data-test="recipient-instruction-account"]').setValue('91')
    await facts.get('[data-test="recipient-instruction-document"]').setValue('Syntetické')
    await flushPromises()
    await vi.advanceTimersByTimeAsync(300)
    await flushPromises()
    await facts.get('[data-test="recipient-instruction-document-83"]').trigger('click')
    await facts.get('[data-test="recipient-instruction-reason"]')
      .setValue('Změna instrukce podle nového rozhodnutí.')
    await facts.get('[data-test="recipient-instruction-form"]').trigger('submit')
    await flushPromises()

    expect(m.appendRecipientInstruction).toHaveBeenCalledWith(11, {
      effective_from: expect.any(String),
      recipient_party_id: 72,
      payment_account_id: 91,
      source_document_id: 83,
      change_reason: 'Změna instrukce podle nového rozhodnutí.',
    })
    expect(m.success).toHaveBeenCalledWith(
      'payroll.enforcement.legal_facts.recipient_instruction_saved',
    )
    expect(facts.get('[data-test="recipient-instruction-history"]').text())
      .toContain('Změna instrukce podle nového rozhodnutí.')
    wrapper.unmount()
  })

  it('offers deletion for an unused received case even after draft evidence changed', async () => {
    const unused = summary({
      claim_count: 0,
      outstanding_minor_units: 0,
      recipient_verified: true,
      row_version: 3,
    })
    m.casesPage.mockResolvedValue(page([unused]))
    m.detail.mockResolvedValue(detailOf(unused))
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const action = wrapper.findComponent({ name: 'ActionBar' })
      .props('actions').find((item: any) => item.key === 'delete')
    expect(action).toMatchObject({ variant: 'danger', tier: 'overflow', show: true })
    wrapper.unmount()
  })

  it('v seznamu ukáže, kolik zbývá srazit, ne původní výši pohledávky', async () => {
    m.casesPage.mockResolvedValue(page([summary({ remaining_to_withhold_minor: 190_000 })]))
    const wrapper = mountPage()
    await flushPromises()
    const text = wrapper.text().replace(/\s/g, '')
    expect(text).toContain('1900,00')
    expect(text).not.toContain('2500,00')
    wrapper.unmount()
  })

  it('confirms deletion and sends the current row version', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const unused = summary({ claim_count: 0, outstanding_minor_units: 0, row_version: 3 })
    m.casesPage.mockResolvedValue(page([unused]))
    m.detail.mockResolvedValue(detailOf(unused))
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const action = wrapper.findComponent({ name: 'ActionBar' })
      .props('actions').find((item: any) => item.key === 'delete')
    await action.run()
    await flushPromises()

    expect(window.confirm).toHaveBeenCalledWith('payroll.enforcement.delete_confirm')
    expect(m.deleteCase).toHaveBeenCalledWith(11, 3)
    expect(m.success).toHaveBeenCalledWith('payroll.enforcement.case_deleted')
    expect(wrapper.find('[data-test="enforcement-detail-panel"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('vede nový prázdný případ jediným srozumitelným dalším krokem', async () => {
    const unused = summary({ claim_count: 0, outstanding_minor_units: 0 })
    m.casesPage.mockResolvedValue(page([unused]))
    m.detail.mockResolvedValue(detailOf(unused))
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    expect(wrapper.get('[data-test="enforcement-next-step"]').text())
      .toContain('payroll.enforcement.next_steps.add_claim.title')
    await wrapper.get('[data-test="enforcement-next-step-action"]').trigger('click')

    expect(wrapper.find('[data-test="enforcement-claim-form"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('odkaz z mzdového běhu otevře jediný případ osoby na měsíční kontrole', async () => {
    m.routeQuery = { person: '7', period: '2026-12', section: 'monthly' }
    const scrolled = vi.fn()
    Element.prototype.scrollIntoView = scrolled
    const active = summary({ status: 'withhold_and_hold', evidence_complete: true })
    m.casesPage.mockResolvedValue(page([active]))
    m.detail.mockResolvedValue({ ...detailOf(active), claims: [verifiedClaim()] })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.detail).toHaveBeenCalledWith(active.id)
    expect(wrapper.find('[data-test="enforcement-detail-panel"]').exists()).toBe(true)
    expect(scrolled).toHaveBeenCalled()
    wrapper.unmount()
  })

  it('před zahájením srážek vede na doplnění chybějící strany případu', async () => {
    const received = summary({ status: 'received', evidence_complete: true })
    m.casesPage.mockResolvedValue(page([received]))
    m.detail.mockResolvedValue({ ...detailOf(received), claims: [verifiedClaim()] })
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)
    await flushPromises()

    expect(wrapper.get('[data-test="enforcement-next-step"]').text())
      .toContain('payroll.enforcement.next_steps.add_parties.title')
    await wrapper.get('[data-test="enforcement-next-step-action"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="enforcement-legal-facts"]').text())
      .toContain('payroll.enforcement.legal_facts.party_name')
    wrapper.unmount()
  })

  it('nechá datum doručení při zakládání opravit před uložením', async () => {
    const unused = summary({ claim_count: 0, outstanding_minor_units: 0 })
    m.casesPage.mockResolvedValue(page([unused]))
    m.detail.mockResolvedValue(detailOf(unused))
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)
    await wrapper.get('[data-test="enforcement-next-step-action"]').trigger('click')

    const input = wrapper.get('[data-test="first-payer-delivered-on"]')
    expect(input.attributes('readonly')).toBeUndefined()
    await input.setValue('2026-05-20')
    expect(input.attributes('readonly')).toBeUndefined()
    await input.setValue('2026-05-21')
    // Pole přijme i ISO ze schránky, ale zobrazuje datum v jazyce aplikace.
    expect((input.element as HTMLInputElement).value).toBe('21. 05. 2026')
    wrapper.unmount()
  })

  it('nabídne navigační akci i pro neúplnou pohledávku a podklady', async () => {
    const incompleteClaim = summary({ claim_count: 1 })
    m.casesPage.mockResolvedValue(page([incompleteClaim]))
    m.detail.mockResolvedValue({
      ...detailOf(incompleteClaim),
      claims: [{ ...verifiedClaim(), priority_date: null }],
    })
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    expect(wrapper.get('[data-test="enforcement-next-step"]').text())
      .toContain('payroll.enforcement.next_steps.verify_claims.title')
    expect(wrapper.get('[data-test="enforcement-next-step-action"]').text())
      .toContain('payroll.enforcement.next_steps.verify_claims.action')
    wrapper.unmount()

    const incompleteEvidence = summary({ claim_count: 1, evidence_complete: false })
    m.casesPage.mockResolvedValue(page([incompleteEvidence]))
    m.detail.mockResolvedValue({
      ...detailOf(incompleteEvidence),
      claims: [verifiedClaim()],
    })
    const evidenceWrapper = mountPage()
    await flushPromises()
    await expandFirstCase(evidenceWrapper)

    expect(evidenceWrapper.get('[data-test="enforcement-next-step"]').text())
      .toContain('payroll.enforcement.next_steps.verify_evidence.title')
    expect(evidenceWrapper.get('[data-test="enforcement-next-step-action"]').text())
      .toContain('payroll.enforcement.next_steps.verify_evidence.action')
    evidenceWrapper.unmount()
  })

  it('u neúplné pohledávky vyjmenuje jen to, co chybí', async () => {
    m.casesPage.mockResolvedValue(page([summary({ claim_count: 1 })]))
    m.detail.mockResolvedValue({
      ...detailOf(summary({ claim_count: 1 })),
      claims: [{ ...verifiedClaim(), id: 41, order_issued_on: null }, { ...verifiedClaim(), id: 42 }],
    })
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const vm = wrapper.vm as unknown as { claimMissing: (claim: unknown) => string[] }
    expect(wrapper.find('[data-test="claim-missing-41"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="claim-missing-42"]').exists()).toBe(false)
    expect(vm.claimMissing({ ...verifiedClaim(), order_issued_on: null })).toEqual(['payroll.enforcement.order_issued_on'])
    expect(vm.claimMissing({ ...verifiedClaim(), legal_basis: 'voluntary_agreement', agreement_verified: false, order_issued_on: null }))
      .toEqual(['payroll.enforcement.verification.agreement'])
    wrapper.unmount()
  })

  it('umožní opravit a smazat rozpracovanou pohledávku před zahájením srážení', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const received = summary({ claim_count: 1 })
    const claim = verifiedClaim()
    const initial = { ...detailOf(received), claims: [claim] }
    const corrected = {
      ...initial,
      claims: [{ ...claim, outstanding_minor_units: 123_400 }],
    }
    const withoutClaim = {
      ...detailOf({ ...received, claim_count: 0, outstanding_minor_units: 0 }),
      claims: [],
    }
    m.casesPage.mockResolvedValue(page([received]))
    m.detail
      .mockResolvedValueOnce(initial)
      .mockResolvedValueOnce(corrected)
      .mockResolvedValueOnce(withoutClaim)

    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    await wrapper.get('[data-test="edit-claim-51"]').trigger('click')
    expect((wrapper.get('[data-test="claim-amount"]').element as HTMLInputElement).value)
      .toBe('2500')
    await wrapper.get('[data-test="claim-amount"]').setValue('1234')
    await wrapper.get('[data-test="enforcement-claim-form"]').trigger('submit')
    await flushPromises()

    expect(m.updateClaim).toHaveBeenCalledWith(11, 51, expect.objectContaining({
      outstanding_minor_units: 123_400,
      row_version: 1,
    }))
    expect(m.success).toHaveBeenCalledWith('payroll.enforcement.claim_updated')

    await wrapper.get('[data-test="delete-claim-51"]').trigger('click')
    await flushPromises()
    expect(m.deleteClaim).toHaveBeenCalledWith(11, 51, 1)
    expect(m.success).toHaveBeenCalledWith('payroll.enforcement.claim_deleted')
    expect(wrapper.find('[data-test="delete-claim-51"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('schová méně časté stavové změny, ale ponechá je dostupné', async () => {
    const active = summary({
      status: 'remit',
      evidence_complete: true,
      recipient_verified: true,
    })
    m.casesPage.mockResolvedValue(page([active]))
    m.detail.mockResolvedValue({
      ...detailOf(active),
      claims: [verifiedClaim()],
      recipient_institution_id: 9,
    })
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    expect(wrapper.get('[data-test="enforcement-next-step"]').text())
      .toContain('payroll.enforcement.next_steps.monthly_check.title')
    expect(wrapper.get('[data-test="enforcement-next-step-action"]').text())
      .toContain('payroll.enforcement.next_steps.monthly_check.action')
    expect(wrapper.find('[data-test="enforcement-state-actions"]').exists()).toBe(false)

    await wrapper.get('[data-test="enforcement-state-actions-toggle"]').trigger('click')
    expect(wrapper.get('[data-test="enforcement-state-actions"]').text())
      .toContain('payroll.enforcement.commands.defer_no_withholding')
    expect(wrapper.get('[data-test="enforcement-state-actions"]').text())
      .toContain('payroll.enforcement.commands.stop')
    wrapper.unmount()
  })

  it('ukáže účet se symboly a oddělí zůstatek ke sražení od zůstatku k odeslání', async () => {
    const active = summary({ status: 'remit', evidence_complete: true, recipient_verified: true })
    m.institutionAccounts.mockResolvedValue([{
      id: 91,
      supplier_id: 1,
      institution_id: 9,
      institution_type: 'other_recipient',
      institution_code: 'SYNTH-EXE',
      institution_name: 'Syntetický exekutor',
      bank_account: '1000000005/0100',
      bank_account_masked: '******0005/0100',
      currency_code: 'CZK',
      variable_symbol: '1234567890',
      specific_symbol: '55',
      constant_symbol: null,
      valid_from: '2026-01-01',
      valid_to: null,
      source_kind: 'manual_verified',
      source_reference: 'synthetic-test',
      verified_on: '2026-01-01',
      verified_by: 1,
      row_version: 1,
      created_at: '2026-01-01 00:00:00',
      updated_at: '2026-01-01 00:00:00',
    }])
    m.detail.mockResolvedValue({
      ...detailOf(active),
      recipient_institution_id: 9,
      settlement: {
        claims: [{
          claim_id: 51,
          category: 'non_priority',
          priority_date: '2026-05-01',
          is_active: true,
          original_minor: 300_00,
          outstanding_minor: 300_00,
          withheld_minor: 300_00,
          held_minor: 0,
          liability_minor: 300_00,
          settled_minor: 100_00,
          remaining_to_withhold_minor: 0,
          remaining_minor: 200_00,
        }],
        original_minor: 300_00,
        withheld_minor: 300_00,
        held_minor: 0,
        liability_minor: 300_00,
        settled_minor: 100_00,
        outstanding_minor: 300_00,
        remaining_to_withhold_minor: 0,
        remaining_minor: 200_00,
      },
    })

    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    expect(wrapper.text()).toContain('Syntetický exekutor · 1000000005/0100 · VS 1234567890 · SS 55')
    expect(wrapper.text()).toContain('payroll.enforcement.settlement.original')
    expect(wrapper.text()).toContain('payroll.enforcement.settlement.remaining_to_withhold')
    expect(wrapper.text()).toContain('payroll.enforcement.settlement.remaining')
    wrapper.unmount()
  })

  it('localizes the reason why a used case can no longer be deleted', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const unused = summary({ claim_count: 0, outstanding_minor_units: 0, row_version: 3 })
    m.casesPage.mockResolvedValue(page([unused]))
    m.detail.mockResolvedValue(detailOf(unused))
    m.deleteCase.mockRejectedValue({
      response: {
        data: {
          error: {
            code: 'enforcement_case_delete_blocked',
            message: 'Případ nelze smazat, protože už vstoupil do výpočtu.',
            blocker: 'allocation_exists',
            suggestion: 'stop',
          },
        },
      },
    })
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    const action = wrapper.findComponent({ name: 'ActionBar' })
      .props('actions').find((item: any) => item.key === 'delete')
    await action.run()
    await flushPromises()

    expect(m.error).toHaveBeenCalledWith(
      'payroll.enforcement.delete_blocked.allocation_exists',
    )
    wrapper.unmount()
  })

  /*
   * Server strop drží tvrdě. Kdyby si stránka řekla o „všechno", dostala by
   * prvních padesát případů a o zbytku by mlčela — firma se šedesáti exekucemi
   * by se o deseti z nich nedozvěděla.
   */
  it('asks the server for one bounded page instead of everything', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(m.casesPage).toHaveBeenCalledTimes(1)
    expect(m.casesPage.mock.calls[0][0]).toEqual({ limit: 20, offset: 0 })
    wrapper.unmount()
  })

  it('použije hledací výběr pro filtr i nový případ místo úplného seznamu osob', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.findAllComponents(PayrollPersonSearchSelect)).toHaveLength(1)
    const filterInput = wrapper.get('[data-test="enforcement-employee-filter"] input')
    expect((filterInput.element as HTMLInputElement).value).toBe('')
    expect(filterInput.attributes('placeholder')).toBe('payroll.enforcement.all_employees')
    await wrapper.get('button[aria-expanded="false"]').trigger('click')
    expect(wrapper.findAllComponents(PayrollPersonSearchSelect)).toHaveLength(2)
    expect(wrapper.find('select[data-test="enforcement-employee-filter"]').exists()).toBe(false)
    const requiredPicker = wrapper.findAllComponents(PayrollPersonSearchSelect)[0]
    expect(requiredPicker.get('input').attributes('required')).toBeDefined()
    expect(requiredPicker.get('input').attributes('aria-required')).toBe('true')
    wrapper.unmount()
  })

  it('zachová deep-link osoby ve filtru i mimo první stránku našeptávače', async () => {
    m.routeQuery = { person: '87' }
    m.person.mockResolvedValue({ id: 87, full_name: 'Povinný z odkazu' })
    const wrapper = mountPage()
    await flushPromises()

    expect(m.casesPage).toHaveBeenCalledWith({ employee_id: 87, limit: 20, offset: 0 })
    expect(m.person).toHaveBeenCalledWith(87)
    expect((wrapper.get('[data-test="enforcement-employee-filter"] input').element as HTMLInputElement).value)
      .toBe('Povinný z odkazu')
    wrapper.unmount()
  })

  it('vydá depozit insolvenčnímu správci s rozhodnutím, účtem správce a důvodem', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const remitting = summary({ status: 'remit', evidence_complete: true, recipient_verified: true })
    m.casesPage.mockResolvedValue(page([remitting]))
    m.detail.mockResolvedValue({
      ...detailOf(remitting),
      settlement: { ...detailOf(remitting).settlement, held_minor: 381_200 },
    })
    m.institutionAccounts.mockResolvedValue([{
      id: 91,
      institution_id: 9,
      institution_type: 'other_recipient',
      institution_code: 'ISPRAVCE',
      institution_name: 'Syntetický insolvenční správce',
      bank_account: '1000000005/0100',
      bank_account_masked: '****0005/0100',
      variable_symbol: null,
      specific_symbol: null,
      constant_symbol: null,
    }])
    m.documentSearch.mockResolvedValue([{ id: 83, title: 'Schválení oddlužení', doc_type: 'pdf' }])
    m.transition.mockResolvedValue({ ...detailOf(remitting), status: 'deferred_no_withholding' })

    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)
    await wrapper.get('[data-test="enforcement-state-actions-toggle"]').trigger('click')
    const handover = wrapper.findAll('[data-test="enforcement-state-actions"] button')
      .find(button => button.text().includes('payroll.enforcement.commands.release_to_administrator'))
    expect(handover).toBeDefined()
    await handover!.trigger('click')

    const apply = wrapper.get('[data-test="transition-apply"]')
    expect(apply.attributes('disabled')).toBeDefined()
    await wrapper.get('form input[type="search"]').setValue('Schválení')
    await flushPromises()
    await vi.advanceTimersByTimeAsync(300)
    await flushPromises()
    await wrapper.get('form ul button').trigger('click')
    await wrapper.get('form textarea').setValue('Schváleno oddlužení.')
    expect(wrapper.get('[data-test="transition-apply-blocked"]').text())
      .toBe('payroll.enforcement.administrator_account_missing')
    await wrapper.get('[data-test="administrator-account"]').setValue(91)
    await wrapper.get('[data-test="transition-apply"]').trigger('submit')
    await flushPromises()

    expect(m.transition).toHaveBeenCalledWith(11, 'release_to_administrator', expect.objectContaining({
      decision_document_id: 83,
      reason: 'Schváleno oddlužení.',
      administrator_account_id: 91,
    }))
    wrapper.unmount()
  })

  it('ukáže oznámení o skončení poměru v detailu exekuce', async () => {
    const wrapper = mountPage()
    await flushPromises()
    await expandFirstCase(wrapper)

    expect(m.terminationNotices).toHaveBeenCalledWith(11)
    expect(wrapper.get('[data-test="termination-notice-blocked"]').text()).toBe('Poměr trvá.')
    wrapper.unmount()
  })

  it('otevře detail případu z prokliku varování mzdového běhu', async () => {
    m.routeQuery = { person: '3', case: '11' }
    const wrapper = mountPage()
    await flushPromises()

    expect(m.casesPage).toHaveBeenCalledWith({ employee_id: 3, limit: 20, offset: 0 })
    expect(m.detail).toHaveBeenCalledWith(11)
    wrapper.unmount()
  })

  it('pages through the list and re-asks the server with the new offset', async () => {
    m.casesPage.mockResolvedValue(page(
      Array.from({ length: 20 }, (_, index) => summary({ id: index + 1 })),
      45,
    ))

    const wrapper = mountPage()
    await flushPromises()

    const pager = wrapper.findComponent({ name: 'PaginationBar' })
    expect(pager.exists()).toBe(true)
    expect(pager.props('total')).toBe(45)

    pager.vm.$emit('update:page', 2)
    await flushPromises()

    expect(m.casesPage).toHaveBeenCalledTimes(2)
    expect(m.casesPage.mock.calls[1][0]).toEqual({ limit: 20, offset: 20 })
    wrapper.unmount()
  })

  it('hides the pager when a single page holds everything', async () => {
    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-test="enforcement-pagination"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('returns to the first page when the status filter narrows the list', async () => {
    m.casesPage.mockResolvedValue(page(
      Array.from({ length: 20 }, (_, index) => summary({ id: index + 1 })),
      45,
    ))

    const wrapper = mountPage()
    await flushPromises()

    wrapper.findComponent({ name: 'PaginationBar' }).vm.$emit('update:page', 2)
    await flushPromises()
    expect(m.casesPage.mock.calls[1][0]).toEqual({ limit: 20, offset: 20 })

    await wrapper.get('[data-test="enforcement-status-filter"]').setValue('paid')
    await flushPromises()

    expect(m.casesPage.mock.calls[2][0]).toEqual({ status: 'paid', limit: 20, offset: 0 })
    wrapper.unmount()
  })

  /*
   * Rozbalený detail patří k řádku seznamu. Na druhé stránce ten řádek není,
   * takže by panel visel u případu, který na obrazovce nikde není.
   */
  it('collapses the expanded case when the user leaves its page', async () => {
    m.casesPage.mockResolvedValue(page(
      Array.from({ length: 20 }, (_, index) => summary({ id: index + 1 })),
      45,
    ))

    const wrapper = mountPage()
    await flushPromises()

    await wrapper.get('[data-test="enforcement-detail-1"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="enforcement-detail-panel"]').exists()).toBe(true)

    wrapper.findComponent({ name: 'PaginationBar' }).vm.$emit('update:page', 2)
    await flushPromises()

    expect(wrapper.find('[data-test="enforcement-detail-panel"]').exists()).toBe(false)
    wrapper.unmount()
  })

  /*
   * Prázdný seznam a nenačtený seznam vedou uživatele k opačnému jednání
   * (založ případ vs. zkus to znovu), takže je nesmí kreslit stejně.
   */
  it('offers a retry instead of an empty state when the page fails to load', async () => {
    m.casesPage.mockRejectedValue(new Error('network'))

    const wrapper = mountPage()
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('payroll.enforcement.empty_title')
    expect(m.error).toHaveBeenCalledWith('payroll.enforcement.load_failed')
    wrapper.unmount()
  })

  // Hledání lidí se načítá až při otevření našeptávače; jeho výpadek nesmí
  // potopit stránkovaný seznam případů.
  it('keeps the paged list when only the people search fails', async () => {
    m.peoplePage.mockRejectedValue(new Error('network'))

    const wrapper = mountPage()
    await flushPromises()
    await wrapper.get('[data-test="enforcement-employee-filter"] input').trigger('focus')
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Syntetický Povinný')
    expect(wrapper.find('[data-test="enforcement-employee-filter"] [role="alert"]').exists()).toBe(true)
    wrapper.unmount()
  })

  /*
   * Rozsah měsíční evidence zrcadlí GarnishmentCalculator::evidenceScope().
   * Panel má tři checkboxy, ale ne jedno pravidlo: rejstřík pohledávek se váže
   * na to, jestli je z čeho srážet, kdežto nároky na to, jestli je někdo
   * uplatňuje — a při souběhu plátců je určuje soud. Obrazovka o rozsahu
   * nerozhoduje, jen nesmí pobízet k potvrzení, které nic nedokládá.
   */
  describe('rozsah měsíční evidence', () => {
    it('oddělí běžnou měsíční kontrolu od výjimek a správy vyživovaných osob', async () => {
      m.monthEvidence.mockResolvedValue(monthEvidenceOf({
        has_multiple_payers: true,
        insolvency_mode: 'court_determined_amount',
        court_determined_amount_minor_units: 12_345,
      }))
      m.dependants.mockResolvedValue([dependantOf()])

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      expect(wrapper.find('[data-test="month-evidence-claim_register"]').exists()).toBe(true)
      expect(wrapper.find('[data-test="month-exceptions-panel"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="dependants-panel"]').exists()).toBe(false)
      expect(wrapper.get('[data-test="month-exceptions-summary"]').text())
        .toContain('payroll.enforcement.monthly_exceptions.summary_active')
      expect(wrapper.get('[data-test="month-exceptions-values"]').text())
        .toContain('payroll.enforcement.month_evidence.insolvency_court')
      expect(wrapper.get('[data-test="dependants-summary"]').text())
        .toContain('payroll.enforcement.dependants_summary')

      await wrapper.get('[data-test="month-exceptions-toggle"]').trigger('click')
      await wrapper.get('input[type="month"]').setValue('2025-12')
      await flushPromises()
      const exceptions = wrapper.get('[data-test="month-exceptions-panel"]')
      expect(exceptions.find('[data-test="month-evidence-multiple-payers"]').exists()).toBe(true)
      expect(exceptions.find('[data-test="insolvency-mode-impact"]').exists()).toBe(false)
      expect(exceptions.get('[data-test="open-insolvency-workspace"]').attributes('to'))
        .toBe('/payroll/insolvency?person=3&period=2025-12')

      await wrapper.get('[data-test="dependants-toggle"]').trigger('click')
      expect(wrapper.get('[data-test="dependants-panel"]').text())
        .toContain('payroll.enforcement.dependant_kind.dependant')
      wrapper.unmount()
    })

    /*
     * Vyživovaná osoba se zapisovala s DNEŠNÍ platností a opravit to nešlo
     * vůbec. Nezabavitelnou částku přitom řídí `valid_from`, takže překlep
     * znamenal sraženou částku proti zákonu.
     */
    it('opraví platnost vyživované osoby beze změny ostatních polí', async () => {
      m.dependants.mockResolvedValue([dependantOf()])
      m.updateDependant.mockResolvedValue(dependantOf({ valid_from: '2026-06-01' }))

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)
      await wrapper.get('[data-test="dependants-toggle"]').trigger('click')

      await wrapper.get('[data-test="dependant-edit-1"]').trigger('click')
      const validFrom = wrapper.get('[data-test="dependant-form"] input[type="date"]')
      expect((validFrom.element as HTMLInputElement).value).toBe('2020-01-01')
      await validFrom.setValue('2026-06-01')
      await wrapper.get('[data-test="dependant-form"]').trigger('submit')
      await flushPromises()

      expect(m.addDependant).not.toHaveBeenCalled()
      expect(m.updateDependant).toHaveBeenCalledWith(3, 1, expect.objectContaining({
        valid_from: '2026-06-01',
        row_version: 1,
      }))
      wrapper.unmount()
    })

    it('smaže omylem zapsanou vyživovanou osobu po potvrzení', async () => {
      m.dependants.mockResolvedValue([dependantOf()])
      m.deleteDependant.mockResolvedValue({ deleted: true, id: 1 })
      const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)
      await wrapper.get('[data-test="dependants-toggle"]').trigger('click')

      await wrapper.get('[data-test="dependant-delete-1"]').trigger('click')
      await flushPromises()

      expect(m.deleteDependant).toHaveBeenCalledWith(3, 1, 1)
      confirm.mockRestore()
      wrapper.unmount()
    })

    it('greys out all three confirmations for a person without a live case', async () => {
      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      for (const key of ['claim_register', 'dependants', 'spouse']) {
        expect(wrapper.get(`[data-test="month-evidence-${key}"]`).attributes('disabled'))
          .toBeDefined()
      }
      expect(wrapper.get('[data-test="month-evidence-claim_register-note"]').text())
        .toBe('payroll.enforcement.month_evidence.scope.claim_register_idle')
      expect(wrapper.get('[data-test="month-evidence-dependants-note"]').text())
        .toBe('payroll.enforcement.month_evidence.scope.allowance_not_claimed')
      wrapper.unmount()
    })

    it('keeps all three confirmations live for a person with a withholding case', async () => {
      const live = summary({
        status: 'withhold_and_hold',
        effective_from: '2020-01-01',
        effective_to: null,
      })
      m.casesPage.mockResolvedValue(page([live]))
      m.detail.mockImplementation(async () => detailOf(live))
      m.dependants.mockResolvedValue([
        dependantOf(),
        dependantOf({ id: 2, dependant_kind: 'spouse_partner' }),
      ])

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      for (const key of ['claim_register', 'dependants', 'spouse']) {
        expect(wrapper.get(`[data-test="month-evidence-${key}"]`).attributes('disabled'))
          .toBeUndefined()
        expect(wrapper.find(`[data-test="month-evidence-${key}-note"]`).exists()).toBe(false)
      }
      wrapper.unmount()
    })

    /*
     * Uplatněný a nedoložený nárok v měsíci bez srážky je třetí stav, ne „není
     * co dokládat": nezabavitelná částka drží i strop dobrovolné dohody
     * o srážkách (§ 148 odst. 2 zákoníku práce), takže tenhle checkbox musí
     * zůstat k vyplnění — a musí být vidět proč.
     */
    it('keeps an undocumented allowance actionable in a month without withholding', async () => {
      m.dependants.mockResolvedValue([dependantOf()])

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      expect(wrapper.get('[data-test="month-evidence-dependants"]').attributes('disabled'))
        .toBeUndefined()
      expect(wrapper.get('[data-test="month-evidence-dependants-note"]').text())
        .toBe('payroll.enforcement.month_evidence.scope.nothing_withheld')
      // Rejstřík se řídí jiným pravidlem a bez pohledávky dokládat nemá co.
      expect(wrapper.get('[data-test="month-evidence-claim_register"]').attributes('disabled'))
        .toBeDefined()
      wrapper.unmount()
    })

    // Při souběhu plátců určuje nezabavitelnou částku soud — uplatněný nárok
    // proto vypadne z rozsahu, ačkoli je uplatněný.
    it('drops the allowances out of scope when multiple payers pay the income', async () => {
      m.monthEvidence.mockResolvedValue(monthEvidenceOf({ has_multiple_payers: true }))
      m.dependants.mockResolvedValue([dependantOf()])

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      expect(wrapper.get('[data-test="month-evidence-dependants"]').attributes('disabled'))
        .toBeDefined()
      expect(wrapper.get('[data-test="month-evidence-dependants-note"]').text())
        .toBe('payroll.enforcement.month_evidence.scope.allowance_multiple_payers')
      wrapper.unmount()
    })

    /*
     * Rozsah se váže na VŠECHNY případy osoby, ne na filtrovanou stránku
     * seznamu — u člověka se dvěma exekucemi by filtr na jeden stav schoval
     * ten, ze kterého se sráží.
     */
    it('asks for the whole person instead of trusting the filtered page', async () => {
      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      expect(m.casesPage).toHaveBeenCalledWith({ employee_id: 3, limit: 100, offset: 0 })
      wrapper.unmount()
    })

    // Nenačtený seznam případů nesmí nic zešednout: obrazovka by tvrdila, že
    // není co dokládat, a přitom by o případech osoby nevěděla nic.
    it('keeps the confirmations live when the person lookup fails', async () => {
      m.casesPage.mockImplementation(async (params: { employee_id?: number }) =>
        params?.employee_id ? Promise.reject(new Error('network')) : page([summary()]))
      m.dependants.mockResolvedValue([dependantOf()])

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      expect(wrapper.get('[data-test="month-evidence-claim_register"]').attributes('disabled'))
        .toBeUndefined()
      expect(wrapper.get('[data-test="month-evidence-dependants"]').attributes('disabled'))
        .toBeUndefined()
      wrapper.unmount()
    })
  })

  describe('doložené právní skutečnosti', () => {
    const eligibleAccount = {
      id: 91,
      supplier_id: 1,
      institution_id: 9,
      institution_type: 'other_recipient',
      institution_code: 'SYNTH-RECIPIENT',
      institution_name: 'Syntetický exekutor',
      bank_account: '1000000005/0100',
      bank_account_masked: '******0005/0100',
      currency_code: 'CZK',
      variable_symbol: null,
      specific_symbol: null,
      constant_symbol: null,
      valid_from: '2020-01-01',
      valid_to: null,
      source_kind: 'manual_verified',
      source_reference: 'synthetic-test',
      verified_on: '2020-01-01',
      verified_by: 1,
      row_version: 1,
      created_at: '2020-01-01 00:00:00',
      updated_at: '2020-01-01 00:00:00',
    }
    const executorParty: EnforcementCaseParty = {
      id: 71,
      party_role: 'executor',
      revision_no: 1,
      effective_from: '2020-01-01',
      party_name: 'Syntetický exekutor',
      party_reference: 'TEST-EX-1',
      source_document_id: 81,
      created_at: '2020-01-01 08:00:00',
    }

    /*
     * Tlačítko se řídilo VŠEMI účty firmy (pojišťovny, cizí měny), zatímco výběr
     * ve formuláři nabízí jen ověřený CZK účet typu „jiný příjemce". Svítilo tedy
     * i tam, kde se instrukce uložit nedala, a hláška pod ním tvrdila opak.
     */
    it('nenabídne platební instrukci, když firma nemá ověřený CZK účet jiného příjemce', async () => {
      m.parties.mockResolvedValue([executorParty])
      m.institutionAccounts.mockResolvedValue([
        { ...eligibleAccount, id: 92, institution_type: 'health_insurer' },
        { ...eligibleAccount, id: 93, currency_code: 'EUR' },
      ])

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      const facts = wrapper.get('[data-test="enforcement-legal-facts"]')
      expect(facts.get('[data-test="add-recipient-instruction"]').attributes('disabled'))
        .toBeDefined()
      expect(facts.get('[data-test="recipient-account-missing"]').find('[data-test="recipient-account-settings"]').exists()).toBe(true)
      wrapper.unmount()
    })

    /*
     * Většina rozhodnutí úroky, náklady ani výživné nevyčísluje. Vynutit tam ručně
     * napsanou nulu byla povinnost, kterou si aplikace vymyslela sama — kontrola
     * proti evidované částce zůstává (součet musí sedět na korunu).
     */
    it('bere prázdné složky rozpadu jako nulu', async () => {
      vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
      const claim = verifiedClaim()
      m.detail.mockResolvedValue({ ...detailOf(summary()), claims: [claim] })
      m.claimBreakdowns.mockResolvedValue([])
      m.documentSearch.mockResolvedValue([
        { id: 83, title: 'Syntetické rozhodnutí', doc_type: 'pdf' },
      ])
      m.appendClaimBreakdown.mockResolvedValue({
        id: 99,
        revision_no: 1,
        principal_minor_units: 250_000,
        interest_minor_units: 0,
        costs_minor_units: 0,
        maintenance_minor_units: 0,
        total_minor_units: 250_000,
        source_document_id: 83,
        change_reason: null,
        created_at: '2026-05-01 08:00:00',
      } satisfies EnforcementClaimBreakdown)

      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      const facts = wrapper.get('[data-test="enforcement-legal-facts"]')
      await facts.get('[data-test="add-breakdown-51"]').trigger('click')
      for (const field of ['interest', 'costs', 'maintenance']) {
        const input = facts.get(`[data-test="breakdown-${field}"]`)
        expect(input.attributes('required')).toBeUndefined()
        await input.setValue('')
      }
      await facts.get('[data-test="enforcement-breakdown-form"] input[type="search"]')
        .setValue('Syntetické')
      await flushPromises()
      await vi.advanceTimersByTimeAsync(300)
      await flushPromises()
      await facts.get('[data-test="enforcement-breakdown-form"] ul button').trigger('click')
      await facts.get('[data-test="enforcement-breakdown-form"]').trigger('submit')
      await flushPromises()

      expect(m.appendClaimBreakdown).toHaveBeenCalledWith(11, 51, expect.objectContaining({
        principal_minor_units: 250_000,
        interest_minor_units: 0,
        costs_minor_units: 0,
        maintenance_minor_units: 0,
      }))
      wrapper.unmount()
    })

    /*
     * Zdrojový dokument zůstává povinný (NOT NULL + DB trigger na živý dokument
     * se sedícím SHA-256) — nově je ale vidět, že právě on chybí.
     */
    it('řekne u zašedlého uložení strany, že chybí zdrojový dokument', async () => {
      m.parties.mockResolvedValue([executorParty])
      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      const facts = wrapper.get('[data-test="enforcement-legal-facts"]')
      await facts.get('[data-test="add-enforcement-party"]').trigger('click')
      await facts.get('[data-test="enforcement-party-form"] input[maxlength="255"]')
        .setValue('Syntetický soud')

      expect(facts.get('[data-test="party-blocked"]').text())
        .toBe('payroll.enforcement.legal_facts.blocked.document')
      wrapper.unmount()
    })
  })

  /*
   * Měsíční podklady se ukládají přes `payroll.enforcement` (WRITE) A přes
   * `payroll.insolvency`. Panel se ale zpřístupňoval jen podle druhého práva,
   * takže uživatel s právem jen ke čtení exekucí odklikal potvrzení, dal Uložit
   * a dostal 403 z API — tlačítko slibovalo něco, o čem se předem vědělo,
   * že spadne.
   */
  describe('práva u měsíčních podkladů', () => {
    it('nenabídne uložení měsíční evidence bez práva zápisu do exekucí', async () => {
      m.canWrite.mockImplementation((scope: string) => scope !== 'payroll.enforcement')
      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)

      expect(wrapper.get('[data-test="month-evidence-save"]').attributes('disabled')).toBeDefined()
      expect(wrapper.get('[data-test="month-evidence-blocked"]').text())
        .toBe('payroll.enforcement.month_evidence_read_only')
      expect(wrapper.get('[data-test="month-evidence-claim_register"]').attributes('disabled'))
        .toBeDefined()

      await wrapper.get('[data-test="dependants-toggle"]').trigger('click')
      expect(wrapper.find('[data-test="dependant-kind"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="dependants-read-only"]').exists()).toBe(true)
      wrapper.unmount()
    })

    /*
     * Ručně zadaná nezabavitelná částka padala až v `minorUnits()` po kliknutí
     * na Uložit — účetní dostala toast bez vazby na políčko.
     */
    it('pojmenuje neplatnou nezabavitelnou částku u pole, ne až v toastu', async () => {
      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)
      await wrapper.get('[data-test="month-exceptions-toggle"]').trigger('click')
      await wrapper.get('[data-test="month-evidence-protected-override"]').setValue('nevím')

      expect(wrapper.find('[data-test="protected-override-invalid"]').exists()).toBe(true)
      expect(wrapper.get('[data-test="month-evidence-save"]').attributes('disabled')).toBeDefined()
      expect(wrapper.get('[data-test="month-evidence-blocked"]').text())
        .toBe('payroll.enforcement.validation.amount')
      wrapper.unmount()
    })
  })

  /*
   * Nař. vlády č. 441/2024 Sb. — od 1. 1. 2025 se manžel do nezabavitelné
   * částky nezapočítává automaticky. Formulář se proto ptá na doložení
   * důchodu, ale JEN u manžela/partnera: u dítěte se podmínka neuplatní
   * a pole navíc by při 500 zaměstnancích znamenalo 500 zbytečných kliků.
   */
  describe('doložení důchodu u manžela/partnera', () => {
    async function openDependants() {
      const wrapper = mountPage()
      await flushPromises()
      await expandFirstCase(wrapper)
      await wrapper.get('[data-test="dependants-toggle"]').trigger('click')
      return wrapper
    }

    it('ptá se na důchod jen u manžela, ne u dítěte', async () => {
      const wrapper = await openDependants()

      expect(wrapper.find('[data-test="spouse-pension-fields"]').exists()).toBe(false)
      await wrapper.get('[data-test="dependant-kind"]').setValue('spouse_partner')
      expect(wrapper.get('[data-test="spouse-pension-fields"]').text())
        .toContain('payroll.enforcement.spouse_pension.why')
      wrapper.unmount()
    })

    /*
     * `unknown` je stav starších záznamů, ne odpověď. Kdyby ho výběr nabízel,
     * účetní by mohla vyrobit nový záznam, který jí shodí měsíc se srážkou do
     * ručního posouzení — a ještě by to vypadalo jako legitimní volba.
     */
    it('nenabízí „nedoplněno" jako volbu', async () => {
      const wrapper = await openDependants()
      await wrapper.get('[data-test="dependant-kind"]').setValue('spouse_partner')

      const values = wrapper.get('[data-test="spouse-pension-evidence"]')
        .findAll('option').map(option => option.attributes('value'))
      expect(values).toEqual(['documented', 'not_documented'])
      wrapper.unmount()
    })

    it('pošle u doloženého důchodu držitele, druh i datum', async () => {
      m.addDependant.mockResolvedValue({})
      const wrapper = await openDependants()
      await wrapper.get('[data-test="dependant-kind"]').setValue('spouse_partner')
      await wrapper.get('[data-test="spouse-pension-evidence"]').setValue('documented')
      await wrapper.get('[data-test="spouse-pension-holder"]').setValue('spouse_partner')
      await wrapper.get('[data-test="spouse-pension-kind"]')
        .setValue('invalidity_third_degree')
      await wrapper.get('[data-test="spouse-pension-documented-on"]').setValue('2025-03-04')

      await wrapper.get('[data-test="dependants-panel"] form').trigger('submit')
      await flushPromises()

      expect(m.addDependant).toHaveBeenCalledWith(3, expect.objectContaining({
        dependant_kind: 'spouse_partner',
        quarter_pension_evidence: 'documented',
        quarter_pension_holder: 'spouse_partner',
        quarter_pension_kind: 'invalidity_third_degree',
        quarter_pension_documented_on: '2025-03-04',
      }))
      wrapper.unmount()
    })

    /*
     * „Nedoložen" je ÚPLNÝ stav evidence, ne mezera — povinný důkazní břemeno
     * neunesl. Držitel ani druh důchodu k němu nepatří a nesmí odejít.
     */
    it('u nedoloženého důchodu neposílá držitele ani druh', async () => {
      m.addDependant.mockResolvedValue({})
      const wrapper = await openDependants()
      await wrapper.get('[data-test="dependant-kind"]').setValue('spouse_partner')

      expect(wrapper.find('[data-test="spouse-pension-holder"]').exists()).toBe(false)
      await wrapper.get('[data-test="dependants-panel"] form').trigger('submit')
      await flushPromises()

      expect(m.addDependant).toHaveBeenCalledWith(3, expect.objectContaining({
        quarter_pension_evidence: 'not_documented',
        quarter_pension_holder: null,
        quarter_pension_kind: null,
        quarter_pension_documented_on: null,
      }))
      wrapper.unmount()
    })

    /* U dítěte se pole nesmí přimíchat ani omylem — server je tam ignoruje. */
    it('u dítěte pole důchodu vůbec neposílá', async () => {
      m.addDependant.mockResolvedValue({})
      const wrapper = await openDependants()

      await wrapper.get('[data-test="dependants-panel"] form').trigger('submit')
      await flushPromises()

      expect(m.addDependant.mock.calls[0][1]).not.toHaveProperty('quarter_pension_evidence')
      wrapper.unmount()
    })

    /*
     * Existující záznam s `unknown` musí být vidět i s důvodem — právě na něm
     * vzniká blokátor `spouse_quarter_pension_evidence_unknown` ve výpočtu.
     */
    it('u staršího záznamu bez doložení ukáže větu, co s tím', async () => {
      m.dependants.mockResolvedValue([dependantOf({
        id: 7,
        dependant_kind: 'spouse_partner',
        quarter_pension_evidence: 'unknown',
      })])
      const wrapper = await openDependants()

      expect(wrapper.get('[data-test="spouse-pension-unknown"]').text())
        .toBe('payroll.enforcement.blocker.spouse_quarter_pension_evidence_unknown')
      expect(wrapper.get('[data-test="dependant-pension-7"]').text())
        .toContain('payroll.enforcement.spouse_pension.evidence.unknown')
      wrapper.unmount()
    })

    it('u doloženého záznamu varování neukáže', async () => {
      m.dependants.mockResolvedValue([dependantOf({
        id: 7,
        dependant_kind: 'spouse_partner',
        quarter_pension_evidence: 'documented',
        quarter_pension_holder: 'debtor',
        quarter_pension_kind: 'old_age',
        quarter_pension_documented_on: '2025-01-15',
      })])
      const wrapper = await openDependants()

      expect(wrapper.find('[data-test="spouse-pension-unknown"]').exists()).toBe(false)
      expect(wrapper.get('[data-test="dependant-pension-7"]').text())
        .toContain('payroll.enforcement.spouse_pension.kind.old_age')
      wrapper.unmount()
    })

    /*
     * Chyba ze serveru zůstává u formuláře. Toast po pár vteřinách zmizí
     * a účetní by u pole neměla, čeho se chytit.
     */
    it('drží přesný důvod ze serveru u formuláře', async () => {
      m.addDependant.mockRejectedValue({
        response: { data: { error: { message: 'U doloženého důchodu chybí datum doložení.' } } },
      })
      const wrapper = await openDependants()

      await wrapper.get('[data-test="dependants-panel"] form').trigger('submit')
      await flushPromises()

      expect(wrapper.get('[data-test="dependant-error"]').text())
        .toBe('U doloženého důchodu chybí datum doložení.')
      wrapper.unmount()
    })
  })
})
