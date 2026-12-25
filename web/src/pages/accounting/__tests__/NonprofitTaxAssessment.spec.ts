import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import Page from '@/pages/accounting/NonprofitTaxAssessment.vue'
import type { J6DecisionSchema } from '@/api/nonprofitTaxJ6Types'
import { useToast } from '@/composables/useToast'

const mocks = vi.hoisted(() => ({
  route: { query: {} as Record<string, string | undefined> }, replace: vi.fn(),
  currentSource: vi.fn(), openDraft: vi.fn(), getDraft: vi.fn(), resetDraft: vi.fn(), draftSource: vi.fn(),
  decisions: vi.fn(), activities: vi.fn(), fundingPools: vi.fn(), fundingLinks: vi.fn(), fundingMembers: vi.fn(),
  patchDecisions: vi.fn(), patchActivities: vi.fn(), patchFundingPools: vi.fn(), patchFundingLinks: vi.fn(),
  patchFundingMembers: vi.fn(), preview: vi.fn(), previewPage: vi.fn(), confirm: vi.fn(), history: vi.fn(),
  assessment: vi.fn(), frozenSource: vi.fn(), frozenPage: vi.fn(), export: vi.fn(), can: vi.fn(),
  periodSummary: vi.fn(), currentDraft: vi.fn(), withdraw: vi.fn(), convert: vi.fn(), document: vi.fn(),
  receiptCandidates: vi.fn(), sourceGroups: vi.fn(), sourceFindings: vi.fn(), checkFindings: vi.fn(), acceptance: vi.fn(), readerProfile: vi.fn(), translations: {} as Record<string, string>,
}))

vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('@/api/closing', async original => ({ ...(await original<object>()), closingApi: { checkFindings: mocks.checkFindings } }))
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: { acceptance: mocks.acceptance, profile: mocks.readerProfile } }))
vi.mock('vue-router', async () => {
  const { reactive } = await import('vue')
  mocks.route = reactive({ params: { id: '7' }, query: {} as Record<string, string | undefined> })
  return { useRoute: () => mocks.route, useRouter: () => ({ replace: mocks.replace }) }
})
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null, types: [], values: [] }) } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => mocks.translations[key] ?? key, te: (key: string) => key in mocks.translations, locale: ref('cs') }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ can: mocks.can }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 22, domainLocked: true }) }))
vi.mock('@/workspace/supplierContext', () => ({ requestSupplierId: () => '22' }))
// Boční panel aplikace teleportuje obsah mimo komponentu; v testu stačí jeho sloty.
vi.mock('@/components/ui/Drawer.vue', () => ({ default: defineComponent({
  props: ['title', 'subtitle', 'widthClass'], emits: ['close'],
  setup: (_, { slots }) => () => h('div', { 'data-test': 'drawer' }, [slots.default?.(), slots.footer?.()]),
}) }))

const header = {
  header: { schema: 'nonprofit-j6-source.v2', scope: 'current-period-source', supplier_id: 22, period_id: 7,
    period: { id: 7, fiscal_year: 2027, starts_on: '2027-01-01', ends_on: '2027-12-31' }, frameworks: [],
    ruleset: 'j6-2027', funding_history_mode: 'paged_assessment_graph_v1', source_fact_schemas: {} },
  input_hash: 'a'.repeat(64), root_hash: 'b'.repeat(64), row_count: 100000, finding_count: 0, chunk_count: 200,
}
const draft = { id: 11, supplier_id: 22, period_id: 7, revision_no: 1, source_manifest_id: 13,
  source_input_hash: 'a'.repeat(64), header: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' } },
  created_by: 3, created_at: '2027-01-02T00:00:00Z', updated_at: '2027-01-02T00:00:00Z' }
// Schéma rozhodnutí ve tvaru NonprofitTaxDecisionSchema::forPosture (úzký VPP, metoda pravidel), jen tituly, které testy plochy posuzují.
const field = (required: boolean, type: 'text' | 'cents' | 'enum', allowed = required) => ({ required, allowed, type })
const revenueTop = { evidence: field(true, 'text'), legal_basis: field(false, 'text'), cohort: { ...field(false, 'text', true), control: 'cohort' as const },
  deductible_cents: field(false, 'cents'), final_regime: field(false, 'enum'), final_method: field(false, 'enum') }
const fundTop = { ...revenueTop, cohort: { ...revenueTop.cohort, allowed: false } }
const receiptRef = (required: boolean, requires?: Record<string, string>) => ({ key: 'receipt', type: 'receipt' as const, required, control: 'receipt' as const, ...(requires ? { requires } : {}) })
const decisionSchema = {
  revenue: { titles: ['business', 'membership', 'bank_interest'], title_fields: {
    business: { top: revenueTop, facts: [] },
    membership: { top: revenueTop, facts: [{ key: 'qualifying_membership', type: 'boolean', required: true }] },
    bank_interest: { top: revenueTop, facts: [{ key: 'domestic_bank_account', type: 'boolean', required: true, values: [true] },
      { key: 'foundation_endowment', type: 'boolean', required: true },
      { key: 'foundation_purpose_only', type: 'boolean', required: true, requires: { foundation_endowment: true }, values: [true] },
      { key: 'gross_interest_cents', type: 'cents', required: true, requires: { foundation_endowment: false } },
      { key: 'withholding_cents', type: 'cents', required: true, requires: { foundation_endowment: false } }] },
  } },
  fund_release: { titles: ['other_taxable', 'gift'], title_fields: {
    other_taxable: { top: fundTop, facts: [receiptRef(true, { 'source.fund_release.mode': 'manual' })] },
    gift: { top: fundTop, facts: [receiptRef(true), { key: 'claim_exemption', type: 'boolean', required: true },
      { key: 'asset_purpose', type: 'boolean', required: true, requires: { claim_exemption: false } }] },
  } },
  expense: { titles: ['cost', 'excluded_cost'], title_fields: {
    cost: { facts: [], top: { ...revenueTop, legal_basis: field(true, 'text'), deductible_cents: field(true, 'cents') } },
    excluded_cost: { facts: [], top: { ...revenueTop, legal_basis: field(true, 'text'), deductible_cents: { ...field(true, 'cents'), values: [0] } } },
  } },
  receipt: { titles: ['not_income'], title_fields: { not_income: { top: fundTop, facts: [] } } },
  fund_decrease: { titles: ['gift_given', 'gift_returned', 'other_use'], title_fields: {
    gift_given: { top: fundTop, facts: [receiptRef(false)] }, gift_returned: { top: fundTop, facts: [receiptRef(true)] },
    other_use: { top: fundTop, facts: [receiptRef(false)] },
  } },
  svj_owner: { titles: [], by_legal_basis: {}, title_fields: {} },
} as J6DecisionSchema
const envelope = { draft, capabilities: { can_edit: true, can_preview: true, can_confirm: true, source_complete: true, reason_code: null },
  decision_schema: decisionSchema }
const sourcePage = { draft, rows: [{ id: 'line:1', line_id: 1, entry_id: 2, line_no: 1, account_id: 3,
  account_code: '644', date: '2027-01-01', kind: 'revenue', amount_cents: 10000, activity: null,
  activity_kind_id: null, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false, axes: [],
  provenance: {}, origin: { line_id: 1, type: 'journal', id: 2 }, source_type: 'journal', source_id: 2,
  allocation: null, module_facts: [] }], findings: [], after: 'opaque-next-source', decision_kinds: { 'line:1': { decision_kind: 'revenue' } } }
const emptyHead = { assessment_id: null, revision_no: 0, status: null, legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }
const pagedRevision = {
  id: 9, supplier_id: 22, period_id: 7, revision_no: 1, previous_id: null, status: 'confirmed',
  reason: 'Prior review', ruleset: 'j6-2027', storage_version: 'paged_v2', created_by: 3,
  created_at: '2027-01-01T00:00:00Z', summary: { accounting_result_cents: 100, excluded_revenue_cents: 0,
    cost_addbacks_cents: 0, assessed_result_cents: 100, source_row_count: 1 },
  source_input_hash: 'a'.repeat(64), snapshot_input_hash: 'b'.repeat(64), receipt_hash: 'c'.repeat(64),
}

const ActionBar = defineComponent({ props: ['actions'], template: '<div><button v-for="action in actions" :key="action.key" :data-action="action.key" :disabled="action.disabled" @click="action.run">{{ action.label }}</button></div>' })
function render() { return mount(Page, { attachTo: document.body, global: { stubs: { ActionBar } } }) }

/** Texty úspěšných toastů (sdílený stav useToast). */
function toastTexts(): string[] {
  return useToast().toasts.value.filter(item => item.type === 'success').map(item => item.text)
}

beforeEach(() => {
  vi.clearAllMocks()
  mocks.route.query = {}
  mocks.replace.mockImplementation((to: { query: Record<string, string | undefined> }) => { mocks.route.query = to.query; return Promise.resolve() })
  useToast().toasts.value.splice(0)
  mocks.translations = {}
  mocks.can.mockReturnValue(true)
  mocks.readerProfile.mockResolvedValue({ period: { id: 7, status: 'open' }, latest: null, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
  mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
  mocks.periodSummary.mockResolvedValue({ source: header, latest: null })
  mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null })
  mocks.history.mockResolvedValue({ head: emptyHead, rows: [], after: null })
  mocks.openDraft.mockResolvedValue(envelope)
  mocks.draftSource.mockResolvedValue(sourcePage)
  mocks.activities.mockResolvedValue({ rows: [], after: null })
  mocks.decisions.mockResolvedValue({ draft, rows: [], after: null })
  mocks.preview.mockResolvedValue({
    header: {}, root_hashes: { decision: 'a', result: 'b', coverage: 'c', usage: 'd' },
    counts: { decision: 1, result: 1, coverage: 1, usage: 1 },
    evidence_root_hashes: { funding_reference: 'e', funding_history: 'f' },
    evidence_counts: { funding_reference: 1, funding_history: 1 },
    summary: { assessed_result_cents: 0 }, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900,
  })
  mocks.previewPage.mockResolvedValue({ kind: 'result', rows: [], next_page: null })
  mocks.confirm.mockResolvedValue({ assessment_id: 10, supplier_id: 22, period_id: 7, revision: 2,
    status: 'confirmed', request_hash: 'c'.repeat(64), receipt: {} })
  mocks.withdraw.mockResolvedValue({ assessment_id: 12, supplier_id: 22, period_id: 7, revision: 2,
    status: 'withdrawn', request_hash: 'd'.repeat(64), receipt: {} })
  mocks.convert.mockResolvedValue({ assessment_id: 9, supplier_id: 22, period_id: 7, revision: 1,
    status: 'confirmed', request_hash: 'd'.repeat(64), receipt: {} })
})

async function openNewDraft(wrapper: ReturnType<typeof render>) {
  await wrapper.get('[data-test="profile-kind"]').setValue('narrow_vpp')
  await wrapper.get('[data-test="profile-evidence"]').setValue('Synthetic statutes')
  await wrapper.get('[data-action="open"]').trigger('click')
  await flushPromises()
}

function button(wrapper: ReturnType<typeof render>, key: string) {
  return wrapper.findAll('button').find(element => element.text() === `nonprofitTaxJ6.${key}`)!
}

/** „Posoudit“ u řádku tabulky podkladů (podle pořadí řádku na stránce). */
async function assessRow(wrapper: ReturnType<typeof render>, index: number) {
  await wrapper.findAll('[data-test="source-row"]')[index]!.findAll('button').find(element => element.text() === 'nonprofitTaxJ6.assess')!.trigger('click')
  await flushPromises()
}

async function assessFirstSource(wrapper: ReturnType<typeof render>, title: string) {
  await assessRow(wrapper, 0)
  await wrapper.get('[data-test="decision-title"]').setValue(title)
  await wrapper.get('[data-test="decision-evidence"]').setValue('Synthetic evidence')
}

describe('bounded nonprofit J6 assessment workspace', () => {
  it('loads only the period summary, own draft and one history page until the user opens a draft', async () => {
    const wrapper = render()
    await flushPromises()
    expect(mocks.periodSummary).toHaveBeenCalledWith(22, 7)
    expect(mocks.currentDraft).toHaveBeenCalledWith(22, 7, 'a'.repeat(64))
    expect(mocks.history).toHaveBeenCalledWith(22, 7, null, 100)
    expect(mocks.openDraft).not.toHaveBeenCalled()
    expect(mocks.draftSource).not.toHaveBeenCalled()
    expect(wrapper.find('[data-action="resume"]').exists()).toBe(false)
    await openNewDraft(wrapper)
    expect(mocks.openDraft).toHaveBeenCalledWith(22, 7, { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' } })
    expect(mocks.draftSource).toHaveBeenCalledWith(22, 7, 11, null, 100, {})
    wrapper.unmount()
  })

  it('resumes the users own draft without asking for its number', async () => {
    mocks.currentDraft.mockResolvedValueOnce(envelope)
    const prompt = vi.spyOn(window, 'prompt')
    const wrapper = render()
    await flushPromises()
    expect(prompt).not.toHaveBeenCalled()
    expect(mocks.draftSource).toHaveBeenCalledWith(22, 7, 11, null, 100, {})
    expect((wrapper.get('[data-test="profile-evidence"]').element as HTMLTextAreaElement).value).toBe('Synthetic statutes')
    wrapper.unmount()
  })

  it('offers period source findings only when there are some and translates draft finding codes', async () => {
    const findings = defineComponent({ props: ['supplierId', 'periodId'], template: '<div data-test="findings-stub">{{ supplierId }}/{{ periodId }}</div>' })
    const mountWith = () => mount(Page, { attachTo: document.body, global: { stubs: { ActionBar, J6SourceFindings: findings } } })
    let wrapper = mountWith()
    await flushPromises()
    expect(wrapper.find('[data-test="findings-stub"]').exists()).toBe(false)
    wrapper.unmount()

    mocks.periodSummary.mockResolvedValueOnce({ source: { ...header, finding_count: 3 }, latest: null })
    mocks.currentDraft.mockResolvedValueOnce(envelope)
    mocks.draftSource.mockResolvedValueOnce({ ...sourcePage, findings: [{ line_id: 1, code: 'missing_activity' }] })
    wrapper = mountWith()
    await flushPromises()
    expect(wrapper.get('[data-test="findings-stub"]').text()).toBe('22/7')
    expect(wrapper.text()).toContain('nonprofitTax.findings.missing_activity')
    expect(wrapper.text()).not.toContain(': missing_activity')
    wrapper.unmount()
  })

  it('follows one opaque source cursor per user action and never drains it automatically', async () => {
    mocks.draftSource.mockResolvedValueOnce({ ...sourcePage, rows: [], findings: [{ line_id: 1, code: 'missing_activity' }] })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    expect(mocks.draftSource).toHaveBeenCalledTimes(1)
    await wrapper.get('[data-test="source-next"]').trigger('click')
    await flushPromises()
    expect(mocks.draftSource).toHaveBeenNthCalledWith(2, 22, 7, 11, 'opaque-next-source', 100, {})
    expect(mocks.draftSource).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('opens the side editor for the assessed row without leaving the source and closes it again', async () => {
    const release = { ...sourcePage.rows[0], account_code: '648', fund_release: { mode: 'capital', capital_source_id: 5, event_id: 9,
      operation: 'release', receipt_line_id: 40, cost_line_id: 41 } }
    const manual = { ...sourcePage.rows[0], id: 'line:2', line_id: 2, account_code: '648', fund_release: { mode: 'manual', fund_line_id: 77, prior_period_reversal: true } }
    const receipt = { ...sourcePage.rows[0], id: 'line:40', line_id: 40, account_code: '911', kind: 'receipt', tax_regime: null }
    const decrease = { ...sourcePage.rows[0], id: 'line:45', line_id: 45, account_code: '911', kind: 'fund_decrease', tax_regime: null }
    mocks.draftSource.mockResolvedValueOnce({ ...sourcePage, rows: [release, manual, receipt, decrease], decision_kinds: {
      'line:1': { decision_kind: 'fund_release' }, 'line:2': { decision_kind: 'fund_release' }, 'line:40': { decision_kind: 'receipt' }, 'line:45': { decision_kind: 'fund_decrease' } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    for (const label of ['fundReleaseCapital', 'fundReleaseManual', 'fundPriorPeriodReversal', 'fundReceiptRow']) expect(wrapper.text()).toContain(`nonprofitTaxJ6.${label}`)
    expect(wrapper.get('[data-test="fund-decrease-row"]').text()).toBe('nonprofitTaxJ6.fundDecreaseRow')
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(false)
    await assessRow(wrapper, 3)
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(true)
    // Tituly větve úbytku fondu ze schématu serveru, ne tituly prvního řádku stránky.
    expect(wrapper.get('[data-test="decision-title"]').findAll('option').map(option => option.attributes('value'))).toEqual(['', 'gift_given', 'gift_returned', 'other_use'])
    expect(wrapper.find('[data-test="fund-decrease-hint"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="tab-source"]').attributes('aria-selected')).toBe('true')
    expect(mocks.decisions).not.toHaveBeenCalled()
    await button(wrapper, 'close').trigger('click')
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(false)
    await assessRow(wrapper, 0)
    expect(wrapper.get('[data-test="decision-title"]').findAll('option').map(option => option.attributes('value'))).toEqual(['', 'other_taxable', 'gift'])
    expect(wrapper.find('[data-test="receipt-hint"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('saves a decision from the side editor, confirms it with a toast, reloads the source and previews the new revision', async () => {
    const expense = { ...sourcePage.rows[0], kind: 'expense', amount_cents: -10000 }
    mocks.draftSource.mockResolvedValue({ ...sourcePage, rows: [expense], decision_kinds: { 'line:1': { decision_kind: 'expense' } } })
    mocks.patchDecisions.mockResolvedValueOnce({ ...envelope, draft: { ...draft, revision_no: 2 } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await assessFirstSource(wrapper, 'cost')
    await wrapper.get('[data-test="decision-legal-basis"]').setValue('§ 24')
    await wrapper.get('[data-test="decision-deductible"]').setValue('-37.25')
    const sourceLoads = mocks.draftSource.mock.calls.length
    await wrapper.get('[data-test="decision-save"]').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions).toHaveBeenCalledWith(22, 7, 11, {
      expected_revision: 1,
      upserts: [{ source_id: 'line:1', payload: expect.objectContaining({ title: 'cost', deductible_cents: -3725, legal_basis: '§ 24' }) }],
      deletes: [],
    })
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(false)
    expect(toastTexts()).toEqual(['nonprofitTaxJ6.decisionSaved'])
    expect(mocks.draftSource.mock.calls.length).toBeGreaterThan(sourceLoads)
    expect(wrapper.get('[data-test="tab-source"]').attributes('aria-selected')).toBe('true')
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    expect(mocks.preview).toHaveBeenCalledWith(22, 7, 11, 2)
    expect(mocks.previewPage).toHaveBeenCalledWith(22, 7, 11, 'f'.repeat(64), 'result', 0)
    wrapper.unmount()
  })

  it('keeps the source on the same page after saving a decision and shows the saved decision there', async () => {
    const first = { ...sourcePage.rows[0], kind: 'expense', amount_cents: -10000 }
    const second = { ...first, id: 'line:2', line_id: 2 }
    const saved = { title: 'cost', evidence: 'Synthetic evidence', legal_basis: '§ 24', deductible_cents: -2500 }
    let decided = false
    mocks.draftSource.mockImplementation((_s: number, _p: number, _d: number, after: string | null) => Promise.resolve(after === 'opaque-next-source'
      ? { ...sourcePage, rows: [second], after: null, decision_kinds: { 'line:2': { decision_kind: 'expense' } }, decisions: decided ? { 'line:2': saved } : {} }
      : { ...sourcePage, rows: [first], decision_kinds: { 'line:1': { decision_kind: 'expense' } }, decisions: {} }))
    mocks.patchDecisions.mockImplementationOnce(() => { decided = true; return Promise.resolve({ ...envelope, draft: { ...draft, revision_no: 2 } }) })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-test="source-next"]').trigger('click')
    await flushPromises()
    await assessFirstSource(wrapper, 'cost')
    await wrapper.get('[data-test="decision-legal-basis"]').setValue('§ 24')
    await wrapper.get('[data-test="decision-deductible"]').setValue('-25')
    const sourceLoads = mocks.draftSource.mock.calls.length
    await wrapper.get('[data-test="decision-save"]').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0].source_id).toBe('line:2')
    // Týž kurzor druhé stránky, žádné načtení od začátku.
    expect(mocks.draftSource.mock.calls.slice(sourceLoads).map(call => call[3])).toEqual(['opaque-next-source'])
    expect(wrapper.findAll('[data-test="source-row"]')).toHaveLength(1)
    expect(wrapper.get('[data-test="source-row"]').get('[data-test="source-decision"]').text()).not.toBe('nonprofitTaxJ6.source.notDecided')
    // Zpět na první stránku vede dál tlačítko Předchozí.
    expect(wrapper.get('[data-test="source-previous"]').attributes('disabled')).toBeUndefined()
    wrapper.unmount()
  })

  it('edits a stored decision from the decision list in the side editor, also for a row outside the loaded source page', async () => {
    const row = { source_id: 'line:81', payload: { title: 'cost', evidence: 'Stored evidence', legal_basis: '§ 24', deductible_cents: -150 }, record_hash: 'a'.repeat(64) }
    const expense = { ...sourcePage.rows[0], id: 'line:81', line_id: 81, kind: 'expense', amount_cents: -1000 }
    mocks.draftSource.mockImplementation((_s: number, _p: number, _d: number, _a: unknown, _l: number, filter: { source_id?: string } = {}) =>
      Promise.resolve(filter.source_id === 'line:81' ? { ...sourcePage, rows: [expense], after: null, decision_kinds: { 'line:81': { decision_kind: 'expense' } } } : sourcePage))
    mocks.decisions.mockResolvedValue({ draft, rows: [row], after: null })
    mocks.patchDecisions.mockResolvedValueOnce(envelope)
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await button(wrapper, 'tabs.decisions').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(false)
    await button(wrapper, 'edit').trigger('click')
    await flushPromises()
    expect(mocks.draftSource).toHaveBeenCalledWith(22, 7, 11, null, 1, { source_id: 'line:81' })
    expect((wrapper.get('[data-test="decision-title"]').element as HTMLSelectElement).value).toBe('cost')
    expect((wrapper.get('[data-test="decision-deductible"]').element as HTMLInputElement).value).toBe('-1.50')
    await wrapper.get('[data-test="decision-save"]').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0]).toEqual({ source_id: 'line:81',
      payload: { ...row.payload, facts: {} } })
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(false)
    expect(toastTexts()).toEqual(['nonprofitTaxJ6.decisionSaved'])
    // Seznam rozhodnutí, ze kterého se editor otevřel, se obnoví.
    expect(mocks.decisions).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="tab-decisions"]').attributes('aria-selected')).toBe('true')
    wrapper.unmount()
  })

  it('shows a refused save inside the open editor', async () => {
    mocks.patchDecisions.mockRejectedValueOnce({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic refusal' } } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await assessFirstSource(wrapper, 'business')
    await wrapper.get('[data-test="decision-save"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="decision-editor"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="decision-error"]').text()).toBe('Synthetic refusal')
    expect(toastTexts()).toEqual([])
    wrapper.unmount()
  })

  it('shows the translated text of a client-side error instead of its key', async () => {
    mocks.translations = { 'nonprofitTaxJ6.pageLimit': 'Stránka může obsahovat nejvýše 100 záznamů.' }
    mocks.decisions.mockRejectedValueOnce(new Error('nonprofitTaxJ6.pageLimit'))
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await button(wrapper, 'tabs.decisions').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('Stránka může obsahovat nejvýše 100 záznamů.')
    wrapper.unmount()
  })

  it('saves a revenue decision without an expense field and displays the specific preview error', async () => {
    mocks.patchDecisions.mockResolvedValueOnce(envelope)
    const message = 'Částka řádku musí být hrubý úrok minus sražená daň na tomto řádku. Je-li daň na samostatném řádku, zadejte u úroku sraženou daň 0 a u řádku daně hrubý úrok 0.'
    mocks.preview.mockRejectedValueOnce({ response: { data: { error: { code: 'nonprofit_tax_facts_incomplete', message } } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await assessFirstSource(wrapper, 'bank_interest')
    await wrapper.get('[data-test="fact-domestic_bank_account"]').setValue('true')
    await wrapper.get('[data-test="fact-foundation_endowment"]').setValue('true')
    await wrapper.get('[data-test="fact-foundation_purpose_only"]').setValue('true')
    expect(wrapper.find('[data-test="decision-deductible"]').exists()).toBe(false)
    expect(wrapper.find('input[inputmode="decimal"]').exists()).toBe(false)
    await wrapper.get('[data-test="decision-save"]').trigger('click')
    await flushPromises()
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0].payload).not.toHaveProperty('deductible_cents')
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe(message)
    wrapper.unmount()
  })

  it('confirms with the current draft and the confirmed history head as CAS without sending the preview token', async () => {
    mocks.history.mockResolvedValueOnce({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [pagedRevision], after: null })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    expect(mocks.preview).toHaveBeenCalledWith(22, 7, 11, 1)
    expect(mocks.previewPage).toHaveBeenCalledWith(22, 7, 11, 'f'.repeat(64), 'result', 0)
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.confirm).toHaveBeenCalledWith(22, 7, 11, expect.objectContaining({
      expected_revision: 1,
      expected_assessment_id: 9,
      expected_preview_hash: 'b'.repeat(64),
      reason: 'Reviewed evidence',
      idempotency_key: expect.any(String),
    }))
    expect(mocks.confirm.mock.calls[0]![3]).not.toHaveProperty('preview_token')
    expect(toastTexts()).toEqual(['nonprofitTaxJ6.toast.confirmed'])
    wrapper.unmount()
  })

  it('keeps the filled confirmation but locks it when the profile changes elsewhere', async () => {
    mocks.history.mockResolvedValueOnce({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [pagedRevision], after: null })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    expect(mocks.preview).toHaveBeenCalledWith(22, 7, 11, 1)
    expect(mocks.previewPage).toHaveBeenCalledWith(22, 7, 11, 'f'.repeat(64), 'result', 0)
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    expect(wrapper.get('[data-test="confirm"]').attributes('disabled')).toBeUndefined()
    mocks.readerProfile.mockResolvedValue({ period: { id: 7, status: 'open' }, latest: { id: 2 }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(wrapper.get('[data-test="confirm"]').attributes('disabled')).toBeDefined()
    expect((wrapper.get('[data-test="confirm-reason"]').element as HTMLTextAreaElement).value).toBe('Reviewed evidence')
    wrapper.unmount()
  })

  it('shows the periods to withdraw when the gift election lock refuses confirmation', async () => {
    const message = 'Rozhodnutí o daru přijatém na fond převzalo potvrzené zúčtování v obdobích 2026-01-01 – 2026-12-31. '
      + 'Nejdřív posouzení těchto období odvolejte, potom potvrďte toto období a zúčtování posuďte znovu.'
    mocks.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_gift_election_locked', message } } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe(message)
    wrapper.unmount()
  })

  it('keeps the translated gift election lock message when the server lists no periods', async () => {
    mocks.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_gift_election_locked',
      message: 'Potvrzenou volbu osvobození daru nelze zpětně změnit.' } } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toBe('nonprofitTaxJ6.errors.nonprofit_tax_gift_election_locked')
    wrapper.unmount()
  })

  it('disables confirmation once the server reports changed sources and keeps the preview disabled', async () => {
    mocks.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_source_stale', message: 'x' } } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="source-stale"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="confirm"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-action="preview"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('does not use a withdrawn head as confirmation CAS', async () => {
    mocks.history.mockResolvedValueOnce({ head: { assessment_id: 12, revision_no: 2, status: 'withdrawn', legal_status: { kind: null, unprovable: false, conflict: null, manual: false } },
      rows: [pagedRevision, { ...pagedRevision, id: 12, revision_no: 2, previous_id: 9, status: 'withdrawn' }], after: null })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.confirm.mock.calls[0]![3]).toMatchObject({ expected_assessment_id: null })
    wrapper.unmount()
  })

  it('withdraws only the confirmed head with reason and acknowledgement next to the button', async () => {
    mocks.history.mockResolvedValueOnce({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [pagedRevision], after: null })
    const wrapper = render()
    await flushPromises()
    await wrapper.get('[data-test="withdraw"]').trigger('click')
    const panel = wrapper.get('[data-test="history-action"]')
    const confirm = panel.get('[data-test="history-confirm"]')
    expect(confirm.attributes('disabled')).toBeDefined()
    await panel.get('[data-test="history-reason"]').setValue('Synthetic correction')
    expect(confirm.attributes('disabled')).toBeDefined()
    await panel.get('[data-test="history-ack"]').setValue(true)
    await confirm.trigger('click')
    await flushPromises()
    expect(mocks.withdraw).toHaveBeenCalledWith(22, 7, 9, { reason: 'Synthetic correction', idempotency_key: expect.any(String) })
    expect(mocks.periodSummary).toHaveBeenCalledTimes(2)
    expect(toastTexts()).toEqual(['nonprofitTaxJ6.toast.withdrawn'])
    wrapper.unmount()
  })

  it('offers explicit conversion of an older revision with its stored CAS and never on load', async () => {
    const legacy = { ...pagedRevision, storage_version: 'legacy_json_v1', summary: null, snapshot_input_hash: null,
      receipt_hash: null, source_input_hash: 'e'.repeat(64) }
    mocks.history.mockResolvedValueOnce({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [legacy], after: null })
    const wrapper = render()
    await flushPromises()
    expect(mocks.convert).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="withdraw"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="download-pdf"]').exists()).toBe(false)
    await wrapper.get('[data-test="convert"]').trigger('click')
    await wrapper.get('[data-test="history-reason"]').setValue('Owner conversion')
    await wrapper.get('[data-test="history-ack"]').setValue(true)
    await wrapper.get('[data-test="history-confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.convert).toHaveBeenCalledWith(22, 7, 9, { expected_storage_version: 'legacy_json_v1',
      expected_input_hash: 'e'.repeat(64), reason: 'Owner conversion' })
    wrapper.unmount()
  })

  it('reloads history from the start when its cursor belongs to an older head', async () => {
    mocks.history
      .mockResolvedValueOnce({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [pagedRevision], after: 'page-2' })
      .mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_cursor_stale' } } } })
      .mockResolvedValueOnce({ head: { assessment_id: 12, revision_no: 2, status: 'withdrawn', legal_status: { kind: null, unprovable: false, conflict: null, manual: false } }, rows: [pagedRevision], after: null })
    const wrapper = render()
    await flushPromises()
    const next = wrapper.findAll('button').find(button => button.text() === 'nonprofitTaxJ6.next')!
    await next.trigger('click')
    await flushPromises()
    expect(mocks.history).toHaveBeenNthCalledWith(2, 22, 7, 'page-2', 100)
    expect(mocks.history).toHaveBeenNthCalledWith(3, 22, 7, null, 100)
    expect(wrapper.text()).toContain('nonprofitTaxJ6.historyChanged')
    wrapper.unmount()
  })

  it('invalidates an expired preview receipt and requires a fresh preview', async () => {
    mocks.previewPage.mockReset().mockRejectedValueOnce({ response: { status: 404,
      data: { error: { code: 'nonprofit_tax_preview_not_found' } } } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('nonprofitTaxJ6.errors.nonprofit_tax_preview_not_found')
    expect(wrapper.text()).toContain('nonprofitTaxJ6.noPreview')
    wrapper.unmount()
  })
})

describe('Nonprofit tax assessment progress box', () => {
  const step = (wrapper: ReturnType<typeof render>, key: string) => wrapper.get(`[data-test="nonprofit-tax-progress"] [data-step="${key}"]`)

  it('asks to check a revision that another page doubts and forgets it after a clean check', async () => {
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: pagedRevision })
    mocks.history.mockResolvedValue({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [pagedRevision], after: null })
    mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { state: 'manual', current: { id: 1 }, pinned: null, pinnable: false } })
    mocks.checkFindings.mockResolvedValue({ value: { applicable: true, complete: true, findings: [], warnings: [] } })
    const plain = render()
    await flushPromises()
    expect(step(plain, 'assessment').attributes('data-status')).toBe('done')
    plain.unmount()
    mocks.route.query = { verify: '1', findings: '1' }
    const wrapper = render()
    await flushPromises()
    expect(step(wrapper, 'assessment').attributes('data-status')).toBe('todo')
    expect(mocks.replace).not.toHaveBeenCalled()
    await step(wrapper, 'assessment').get('[data-action="verify"]').trigger('click')
    await flushPromises()
    expect(step(wrapper, 'assessment').attributes('data-status')).toBe('done')
    expect(mocks.replace).toHaveBeenCalledWith({ query: { findings: '1', verify: undefined } })
    wrapper.unmount()
  })

  it.each([true, false])('keeps the doubt over a dropped preview until the revision changes (doubt %s)', async doubt => {
    const envelopeNow = { ...envelope, legal_profile: { state: 'pinned_current', current: { id: 1, revision_no: 1, kind: 'narrow_vpp', entity_type: null }, pinned: { id: 1, revision_no: 1 }, pinnable: false } }
    mocks.openDraft.mockResolvedValue(envelopeNow)
    mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { ...envelopeNow.legal_profile, state: null, pinned: null } })
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: pagedRevision })
    mocks.history.mockResolvedValue({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: 'narrow_vpp', unprovable: false, conflict: false, manual: false } }, rows: [pagedRevision], after: null })
    if (doubt) mocks.route.query = { verify: '1' }
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    expect(step(wrapper, 'assessment').find('[data-action="confirm"]').exists()).toBe(true)
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    mocks.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_preview_changed' } } } })
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    // Se zpochybněnou revizí je na řadě nový náhled a posouzení na něj čeká.
    expect(['preview', 'assessment'].map(key => step(wrapper, key).attributes('data-status'))).toEqual(doubt ? ['todo', 'waiting'] : [expect.any(String), 'done'])
    expect(mocks.replace).not.toHaveBeenCalled()
    await wrapper.get('[data-test="preview-again"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    const next = { ...pagedRevision, id: 10, revision_no: 2 }
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: next })
    // Výpadek přehledu po potvrzení poslední známou revizi nesmaže.
    mocks.periodSummary.mockRejectedValueOnce(new Error('offline'))
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    expect(mocks.replace).not.toHaveBeenCalled()
    await wrapper.get('[data-action="refresh"]').trigger('click')
    await flushPromises()
    expect(mocks.replace).toHaveBeenCalledTimes(doubt ? 1 : 0)
    wrapper.unmount()
  })

  it.each([
    ['withdrawn revision', { latest: { ...pagedRevision, status: 'withdrawn' } }, null, 1],
    ['check with a finding', { latest: pagedRevision }, () => mocks.checkFindings.mockResolvedValue({ value: { applicable: true, complete: false, findings: [{ code: 'assessment_stale' }], warnings: [] } }), 0],
    ['failed check', { latest: pagedRevision }, () => mocks.checkFindings.mockRejectedValue(new Error('offline')), 0],
  ] as const)('drops the doubt only once it is settled: %s', async (_name, summary, check, calls) => {
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, ...summary })
    mocks.history.mockResolvedValue({ head: { assessment_id: 9, revision_no: 1, status: summary.latest.status, legal_status: { kind: null, unprovable: false, conflict: summary.latest.status === 'confirmed' ? false : null, manual: false } }, rows: [summary.latest], after: null })
    mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { state: 'manual', current: { id: 1 }, pinned: null, pinnable: false } })
    mocks.route.query = { verify: '1' }
    const wrapper = render()
    await flushPromises()
    if (check) {
      check()
      await step(wrapper, 'assessment').get('[data-action="verify"]').trigger('click')
      await flushPromises()
      expect(mocks.checkFindings).toHaveBeenCalled()
    }
    expect(mocks.replace).toHaveBeenCalledTimes(calls)
    wrapper.unmount()
  })

  it('returns to the preview step when the server refuses the confirmation because the preview changed', async () => {
    mocks.openDraft.mockResolvedValue({ ...envelope, legal_profile: { state: 'pinned_current', current: { id: 1, revision_no: 1, kind: 'narrow_vpp', entity_type: null }, pinned: { id: 1, revision_no: 1 }, pinnable: false } })
    const wrapper = render()
    await flushPromises()
    await openNewDraft(wrapper)
    await wrapper.get('[data-action="preview"]').trigger('click')
    await flushPromises()
    const before = ['preview', 'assessment'].map(key => step(wrapper, key).attributes('data-status'))
    await wrapper.get('[data-test="confirm-reason"]').setValue('Reviewed evidence')
    await wrapper.get('[data-test="confirm-ack"]').setValue(true)
    mocks.confirm.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'nonprofit_tax_preview_changed' } } } })
    await wrapper.get('[data-test="confirm"]').trigger('click')
    await flushPromises()
    const refused = ['preview', 'assessment'].map(key => step(wrapper, key).attributes('data-status'))
    await wrapper.get('[data-test="preview-again"]').trigger('click')
    await flushPromises()
    const again = ['preview', 'assessment'].map(key => step(wrapper, key).attributes('data-status'))
    expect({ before, refused, again }).toEqual({ before: ['done', 'todo'], refused: ['todo', 'waiting'], again: ['done', 'todo'] })
    wrapper.unmount()
  })

  it('shows a reader the period without asking for a draft or offering an action they may not do', async () => {
    mocks.can.mockImplementation((_permission: string, level?: string) => level !== 'write')
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: false })
    mocks.readerProfile.mockResolvedValue({ period: { id: 7, status: 'closed' }, latest: { id: 1 }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    const wrapper = render()
    await flushPromises()
    expect(mocks.currentDraft).not.toHaveBeenCalled()
    expect(mocks.sourceGroups).not.toHaveBeenCalled()
    expect(step(wrapper, 'profile').attributes('data-status')).toBe('done')
    expect(step(wrapper, 'draft').attributes('data-status')).toBe('unavailable')
    expect(step(wrapper, 'acceptance').attributes('data-status')).toBe('unavailable')
    wrapper.unmount()
  })

  it('shows a role without the draft no steps until it knows whether the period is open', async () => {
    mocks.can.mockImplementation((permission: string, level?: string) => permission === 'accounting' || level !== 'write')
    let send!: (value: unknown) => void
    mocks.readerProfile.mockReturnValue(new Promise(resolve => { send = resolve }))
    const wrapper = render()
    await flushPromises()
    expect(wrapper.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
    send({ period: { id: 7, status: 'closed' }, latest: { id: 1 }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    await flushPromises()
    expect(wrapper.findAll('[data-test="nonprofit-tax-progress"] [data-status="todo"]')).toHaveLength(0)
    expect(step(wrapper, 'draft').attributes('data-status')).toBe('unavailable')
    wrapper.unmount()
    mocks.readerProfile.mockRejectedValue(new Error('offline'))
    const failed = render()
    await flushPromises()
    expect(failed.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
    expect(failed.get('[data-test="progress-unavailable"]').text()).toBe('nonprofitTaxProgress.loadFailed')
    failed.unmount()
  })

  it('reads the acceptance and a newly confirmed profile again on return to the browser tab', async () => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const profile = { period: { id: 7, status: 'open' }, latest: { id: 1 }, capabilities: { form_manifest: { form_code: 'dppdp9' } } }
    mocks.readerProfile.mockResolvedValue(profile)
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
    mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { state: 'manual', current: { id: 1 }, pinned: null, pinnable: false } })
    const wrapper = render()
    await flushPromises()
    expect(step(wrapper, 'profile').attributes('data-status')).toBe('done')
    expect(step(wrapper, 'acceptance').attributes('data-status')).not.toBe('done')
    mocks.acceptance.mockResolvedValue({ accepted: true, stale: false, can_change: true })
    mocks.periodSummary.mockClear()
    await back()
    expect(step(wrapper, 'acceptance').attributes('data-status')).toBe('done')
    // Přehled podkladů se kvůli tomu znovu nenačítá.
    expect(mocks.periodSummary).not.toHaveBeenCalled()
    wrapper.unmount()
    // Stránka čekala na profil: teprve jeho potvrzení načte přehled znovu.
    mocks.readerProfile.mockResolvedValue({ ...profile, latest: null })
    mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { state: 'manual', current: null, pinned: null, pinnable: false } })
    const waiting = render()
    await flushPromises()
    expect(step(waiting, 'profile').attributes('data-status')).toBe('todo')
    mocks.readerProfile.mockResolvedValue(profile)
    mocks.currentDraft.mockResolvedValue({ draft: null, capabilities: null, legal_profile: { state: 'manual', current: { id: 1 }, pinned: null, pinnable: false } })
    await back()
    expect(step(waiting, 'profile').attributes('data-status')).toBe('done')
    waiting.unmount()
    // Otevřený koncept se nepřepíše: profil je do obnovení přehledu neověřený a odkaz neprohlásí novou revizi za odmítnutou.
    mocks.currentDraft.mockResolvedValue({ ...envelope, legal_profile: { state: 'unavailable', current: null, pinned: null, pinnable: false } })
    const drafting = render()
    await flushPromises()
    expect(step(drafting, 'profile').attributes('data-status')).toBe('todo')
    mocks.readerProfile.mockResolvedValue({ ...profile, latest: { id: 2 } })
    mocks.periodSummary.mockClear()
    await back()
    expect(step(drafting, 'profile').attributes('data-status')).toBe('unknown')
    expect(drafting.get('[data-test="nonprofit-tax-progress"]').html()).not.toContain('rejected_profile')
    expect(mocks.periodSummary).not.toHaveBeenCalled()
    expect(drafting.text()).toContain('nonprofitTaxJ6.stale')
    drafting.unmount()
  })

  it.each([[true, true], [true, false], [false, false]] as const)('takes a conflict found on return over the loaded overview (manages %s, own draft %s)', async (manages, drafted) => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const head = (kind: string, conflict: boolean) => ({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind, unprovable: false, conflict, manual: false } }, rows: [pagedRevision], after: null })
    const profile = (id: number) => ({ period: { id: 7, status: 'open' }, latest: { id }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    mocks.can.mockImplementation((right: string) => manages || right !== 'accounting.periods.close')
    mocks.readerProfile.mockResolvedValue(profile(1))
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: pagedRevision })
    const legal = { state: 'pinned_current', current: { id: 1, revision_no: 1, kind: 'narrow_vpp', entity_type: null }, pinned: null, pinnable: false }
    mocks.currentDraft.mockResolvedValue(drafted ? { ...envelope, legal_profile: legal } : { draft: null, capabilities: null, legal_profile: { ...legal, state: null } })
    mocks.history.mockResolvedValue(head('narrow_vpp', false))
    const wrapper = render()
    await flushPromises()
    expect(step(wrapper, 'assessment').attributes('data-status')).toBe('done')
    if (!(manages && drafted)) {
      // Nová revize profilu stejného postavení posouzení nezpochybní.
      mocks.readerProfile.mockResolvedValue(profile(2))
      await back()
      expect(step(wrapper, 'assessment').attributes('data-status')).toBe('done')
    }
    mocks.readerProfile.mockResolvedValue(profile(3))
    mocks.history.mockResolvedValue(head('broad_vpp', true))
    mocks.periodSummary.mockClear()
    await back()
    // Rozepsaný koncept se nenačítá znovu, bez něj ano.
    expect(mocks.periodSummary).toHaveBeenCalledTimes(manages && drafted ? 0 : 1)
    expect(step(wrapper, 'assessment').attributes('data-status')).not.toBe('done')
    if (manages && drafted) {
      // Plocha řekne, že je potřeba obnovit. Do té doby nic nenabízí a nic není na řadě.
      expect(wrapper.text()).toContain('nonprofitTaxJ6.stale')
      expect(wrapper.findAll('[data-test="nonprofit-tax-progress"] [data-step]').map(item => item.attributes('data-status'))).toEqual(Array(9).fill('unknown'))
      expect(wrapper.find('[data-test="nonprofit-tax-progress"] [data-action]').exists()).toBe(false)
      for (const action of ['preview', 'restore', 'reset']) expect(wrapper.get(`button[data-action="${action}"]`).attributes('disabled'), action).toBeDefined()
      await wrapper.get('button[data-action="refresh"]').trigger('click')
      await flushPromises()
      expect(wrapper.text()).not.toContain('nonprofitTaxJ6.stale')
    }
    expect(step(wrapper, 'assessment').text()).toContain('nonprofitTaxProgress.notes.assessment.profileConflict')
    wrapper.unmount()
  })

  it.each([true, false])('doubts the assessment while its match with the profile could not be read, and ignores a late answer (manages %s)', async manages => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const head = (kind: string, conflict: boolean) => ({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind, unprovable: false, conflict, manual: false } }, rows: [pagedRevision], after: null })
    const profile = (id: number) => ({ period: { id: 7, status: 'open' }, latest: { id }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    mocks.can.mockImplementation((right: string) => manages || right !== 'accounting.periods.close')
    mocks.readerProfile.mockResolvedValue(profile(1))
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: pagedRevision })
    mocks.currentDraft.mockResolvedValue({ ...envelope, legal_profile: { state: 'pinned_current', current: { id: 1, revision_no: 1, kind: 'narrow_vpp', entity_type: null }, pinned: null, pinnable: false } })
    mocks.history.mockResolvedValue(head('narrow_vpp', false))
    const wrapper = render()
    await flushPromises()
    const status = () => step(wrapper, 'assessment').attributes('data-status')
    expect(status()).toBe('done')
    mocks.history.mockRejectedValueOnce(new Error('offline'))
    await back()
    expect(status()).not.toBe('done')
    // Úspěšné čtení se shodným postavením pochybnost zruší; starší odpověď, která přijde po něm, ji nevrátí.
    let late: (value: unknown) => void = () => {}
    mocks.history.mockReturnValueOnce(new Promise(resolve => { late = resolve }))
    await back()
    await back()
    expect(status()).toBe('done')
    late(head('broad_vpp', true))
    await flushPromises()
    expect(status()).toBe('done')
    wrapper.unmount()
  })

  it.each([
    ['the history answers', false],
    ['the history fails', true],
  ])('keeps a changed profile when the next return overtakes the first and %s', async (_, fails) => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const head = (legal: object = {}) => ({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: 'narrow_vpp', unprovable: false, conflict: false, manual: false, ...legal } }, rows: [pagedRevision], after: null })
    const profile = (id: number) => ({ period: { id: 7, status: 'open' }, latest: { id }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    mocks.can.mockReturnValue(true)
    mocks.readerProfile.mockResolvedValue(profile(1))
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: pagedRevision })
    mocks.currentDraft.mockResolvedValue({ ...envelope, legal_profile: { state: 'pinned_current', current: { id: 1, revision_no: 1, kind: 'narrow_vpp', entity_type: null }, pinned: null, pinnable: false } })
    mocks.history.mockResolvedValue(head())
    const wrapper = render()
    await flushPromises()
    const status = (key: string) => step(wrapper, key).attributes('data-status')
    expect([status('profile'), status('assessment')]).toEqual(['done', 'done'])
    mocks.readerProfile.mockResolvedValue(profile(2))
    mocks.history.mockReturnValueOnce(new Promise(() => {}))
    await back()
    if (fails) mocks.history.mockRejectedValueOnce(new Error('offline'))
    await back()
    expect([status('profile'), status('assessment')]).toEqual(['unknown', 'unknown'])
    expect(wrapper.text()).toContain('nonprofitTaxJ6.stale')
    wrapper.unmount()
    // Zapnutý modul SVJ nebo převedené posouzení revizi profilu nemění, pozná je hlava historie.
    // Nová revize posouzení od kolegy má jiné id, i když se shoda nezměnila.
    for (const legal of [{ conflict: null, unprovable: true }, { manual: true }, { assessment_id: 10, revision_no: 2 }]) {
      mocks.history.mockResolvedValue(head())
      const other = render()
      await flushPromises()
      expect(other.text()).not.toContain('nonprofitTaxJ6.stale')
      mocks.history.mockResolvedValue('assessment_id' in legal ? { ...head(), head: { ...head().head, ...legal } } : head(legal))
      await back()
      expect(other.text()).toContain('nonprofitTaxJ6.stale')
      other.unmount()
    }
    wrapper.unmount()
  })

  it.each([true, false])('keeps a check only until a return finds a change, and follows a period reopened elsewhere (own draft %s)', async drafted => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const head = (conflict: boolean) => ({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: conflict ? 'broad_vpp' : 'narrow_vpp', unprovable: false, conflict, manual: false } }, rows: [pagedRevision], after: null })
    const profile = (id: number, status: string) => ({ period: { id: 7, status }, latest: { id }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    mocks.can.mockReturnValue(true)
    mocks.checkFindings.mockResolvedValue({ value: { applicable: true, complete: true, findings: [], warnings: [] } })
    mocks.readerProfile.mockImplementation(async () => profile(1, 'open'))
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
    mocks.periodSummary.mockResolvedValue({ source: { ...header, input_hash: pagedRevision.snapshot_input_hash }, latest: pagedRevision })
    const draft = { ...envelope, ...(drafted ? {} : { draft: null }), legal_profile: { state: 'pinned_current', current: { id: 1, revision_no: 1, kind: 'narrow_vpp', entity_type: null }, pinned: null, pinnable: false } }
    mocks.currentDraft.mockResolvedValue(draft)
    mocks.history.mockImplementation(async () => head(false))
    const wrapper = render()
    await flushPromises()
    const status = (key: string) => step(wrapper, key).attributes('data-status')
    const note = () => step(wrapper, 'assessment').text()
    const verify = async () => { await step(wrapper, 'assessment').get('button[data-action="verify"]').trigger('click'); await flushPromises() }
    await verify()
    const verified = note()
    // Návrat beze změny výsledek ověření nezahodí.
    await back()
    expect(note()).toBe(verified)
    // Dva výpadky po sobě: ověření mezi nimi platí jen do dalšího návratu.
    for (let i = 0; i < 2; i++) {
      mocks.history.mockRejectedValueOnce(new Error('offline'))
      await back()
      expect(status('assessment')).toBe('unknown')
      await verify()
      expect(status('assessment')).toBe('done')
    }
    await back()
    await verify()
    mocks.history.mockImplementation(async () => head(true))
    await back()
    expect(status('assessment')).not.toBe('done')
    wrapper.unmount()

    // Období se jinde otevřelo nebo uzavřelo, i když se profil napoprvé nepřečetl.
    const closed = { allowed: false, code: 'nonprofit_tax_period_locked', message: null }
    for (const [before, after] of [['closed', 'open'], ['open', 'closed']] as const) for (const unread of [false, true]) {
      const envelopeOf = (status: string) => status === 'closed' ? { ...draft, actions: { open: closed }, capabilities: { ...envelope.capabilities, actions: { open: closed } } } : draft
      mocks.readerProfile.mockImplementation(async () => profile(1, before))
      if (unread) mocks.readerProfile.mockRejectedValueOnce(new Error('offline'))
      mocks.currentDraft.mockResolvedValue(envelopeOf(before))
      const other = render()
      await flushPromises()
      const state = () => step(other, 'assessment').attributes('data-status')
      if (before === 'closed') expect(state()).toBe('unavailable')
      mocks.readerProfile.mockImplementation(async () => profile(1, after))
      mocks.currentDraft.mockResolvedValue(envelopeOf(after))
      mocks.periodSummary.mockClear()
      await back()
      expect(mocks.periodSummary, before + unread).toHaveBeenCalledTimes(drafted ? 0 : 1)
      expect(other.text().includes('nonprofitTaxJ6.stale'), before + unread).toBe(drafted)
      // Další návrat beze změny už přehled znovu nenačítá.
      await back()
      expect(mocks.periodSummary, before + unread).toHaveBeenCalledTimes(drafted ? 0 : 1)
      if (drafted) expect(state()).toBe('unknown')
      other.unmount()
    }
  })

  it('compares the profile again after a failed return and shows it to a reader at once', async () => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const profile = (id: number | null) => ({ period: { id: 7, status: 'open' }, latest: id && { id }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    mocks.acceptance.mockResolvedValue({ accepted: false, stale: false, can_change: true })
    mocks.readerProfile.mockResolvedValue(profile(1))
    mocks.currentDraft.mockResolvedValue({ ...envelope, legal_profile: { state: 'unavailable', current: null, pinned: null, pinnable: false } })
    const manager = render()
    await flushPromises()
    mocks.readerProfile.mockRejectedValueOnce(new Error('offline'))
    await back()
    expect(step(manager, 'profile').attributes('data-status')).toBe('todo')
    mocks.readerProfile.mockResolvedValue(profile(2))
    await back()
    expect(step(manager, 'profile').attributes('data-status')).toBe('unknown')
    manager.unmount()
    // Napoprvé nepřečtená revize není změna: důvod odmítnutí profilu zůstane vidět.
    mocks.readerProfile.mockRejectedValueOnce(new Error('offline'))
    const unread = render()
    await flushPromises()
    await back()
    expect(step(unread, 'profile').attributes('data-status')).toBe('todo')
    unread.unmount()
    mocks.can.mockImplementation((_permission: string, level?: string) => level !== 'write')
    mocks.readerProfile.mockResolvedValue(profile(null))
    const reader = render()
    await flushPromises()
    expect(step(reader, 'profile').attributes('data-status')).toBe('todo')
    mocks.readerProfile.mockResolvedValue(profile(1))
    await back()
    expect(step(reader, 'profile').attributes('data-status')).toBe('done')
    // Výpadek po návratu nesmí Postup schovat.
    mocks.readerProfile.mockRejectedValueOnce(new Error('offline'))
    await back()
    expect(step(reader, 'profile').attributes('data-status')).toBe('done')
    reader.unmount()
    // Výpadek při návratu, který předběhl první čtení, se ohlásí.
    mocks.readerProfile.mockReturnValueOnce(new Promise(() => undefined)).mockRejectedValue(new Error('offline'))
    const early = render()
    await flushPromises()
    await back()
    expect(early.find('[data-test="progress-unavailable"]').exists()).toBe(true)
    early.unmount()
  })

  it('asks for the acceptance of the form of this period, not of another year', async () => {
    mocks.acceptance.mockImplementation((_supplier: number, form?: string) => Promise.resolve({ accepted: form !== 'dppd10', stale: false, can_change: true }))
    const profile = { period: { id: 7, status: 'open' }, latest: { id: 1 }, capabilities: { form_manifest: { form_code: 'dppd10' } } }
    mocks.readerProfile.mockResolvedValue(profile)
    const wrapper = render()
    await flushPromises()
    expect(mocks.acceptance).toHaveBeenCalledWith(22, 'dppd10')
    expect(step(wrapper, 'acceptance').attributes('data-status')).toBe('waiting')
    wrapper.unmount()
    // Skutečná odpověď pro rok bez pravidel: žádný formulář a všechny operace se stejným kódem.
    const blocked = { allowed: false, code: 'nonprofit_dppo_ruleset_not_supported', message: 'Rok zatím není podporovaný.' }
    mocks.readerProfile.mockResolvedValue({ ...profile, capabilities: { form_manifest: null, operations: { compute: blocked, finalize: blocked, export_xml: blocked, submit: blocked } } })
    mocks.acceptance.mockClear()
    const unsupported = render()
    await flushPromises()
    expect([step(unsupported, 'acceptance'), step(unsupported, 'return')].map(item => item.attributes('data-status'))).toEqual(['unavailable', 'unavailable'])
    expect(step(unsupported, 'acceptance').text()).toContain('Rok zatím není podporovaný.')
    expect(mocks.acceptance).not.toHaveBeenCalled()
    unsupported.unmount()
  })

  it('leaves a step unverified when its data cannot be read', async () => {
    mocks.can.mockImplementation((_permission: string, level?: string) => level !== 'write')
    mocks.readerProfile.mockResolvedValue({ period: { id: 7, status: 'open' }, latest: { id: 1 }, capabilities: { form_manifest: { form_code: 'dppdp9' } } })
    mocks.acceptance.mockRejectedValue(new Error('offline'))
    const wrapper = render()
    await flushPromises()
    expect(mocks.acceptance).toHaveBeenCalled()
    expect(step(wrapper, 'acceptance').attributes('data-status')).toBe('unknown')
    // Výpadek akceptace nesmí zahodit načtený profil.
    expect(step(wrapper, 'profile').attributes('data-status')).toBe('done')
    expect(step(wrapper, 'return').attributes('data-status')).toBe('unknown')
    // Samo načtení stránky nic nekontroluje ani nepočítá.
    for (const call of [mocks.sourceFindings, mocks.checkFindings, mocks.preview]) expect(call).not.toHaveBeenCalled()
    expect(mocks.periodSummary).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })
})
