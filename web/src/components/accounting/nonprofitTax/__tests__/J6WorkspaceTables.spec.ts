import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import type { J6DecisionSchema } from '@/api/nonprofitTaxJ6Types'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import { journalEntryLink } from '@/utils/journalSourceLink'
import J6AssessmentWorkspace from '../J6AssessmentWorkspace.vue'
import J6PreviewTables from '../J6PreviewTables.vue'
import J6DecisionEditor from '../J6DecisionEditor.vue'
import J6DraftRestorePanel from '../J6DraftRestorePanel.vue'

const api = vi.hoisted(() => ({
  periodSummary: vi.fn(), history: vi.fn(), currentDraft: vi.fn(), draftSource: vi.fn(), preview: vi.fn(), previewPage: vi.fn(),
  assessment: vi.fn(), assessmentSource: vi.fn(), frozenSource: vi.fn(), frozenPage: vi.fn(), decisions: vi.fn(), activities: vi.fn(),
}))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { missing: () => Promise.resolve({ count: 0, hash: null, rows: [], entries: [], next: null, head: 0 }) } }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ enabled: true, group: null,
  types: [{ id: 5, system_key: 'activity_kind' }], values: [{ id: 77, type_id: 5, code: 'TAB', name: 'Tábor', is_active: true }, { id: 78, type_id: 5, code: 'OLD', name: 'Zrušený', is_active: false }] }) } }))
// Boční panel editoru rozhodnutí teleportuje obsah mimo komponentu; v testu stačí titulek a sloty.
vi.mock('@/components/ui/Drawer.vue', () => ({ default: defineComponent({
  props: ['title', 'subtitle', 'widthClass'], emits: ['close'],
  setup: (props, { slots }) => () => h('div', { 'data-test': 'drawer' }, [h('h2', { 'data-test': 'drawer-title' }, props.title), slots.default?.(), slots.footer?.()]),
}) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ replace: () => Promise.resolve() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({
  t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key,
  te: (key: string) => key.startsWith('nonprofitTax.regimes.') || key.startsWith('nonprofitTax.titles.') || key.startsWith('nonprofitTaxJ6.restore.methods.'),
  locale: { value: 'cs' },
}) }))

const RouterLink = { props: ['to'], template: '<a><slot /></a>' }
const ActionBar = { props: ['actions'], template: '<div><button v-for="a in actions.filter((x) => x.show !== false)" :key="a.key" type="button" :data-action="a.key" :data-tier="a.tier" :disabled="a.disabled" @click="a.run()">{{ a.label }}</button></div>' }
const period = { id: 7, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31' }
const draft = { id: 11, supplier_id: 1, period_id: 7, revision_no: 3, source_manifest_id: 5, source_input_hash: 'a'.repeat(64),
  header: { profile: { kind: 'narrow_vpp', evidence: 'Synthetic statutes' } }, created_by: 1, created_at: '2026-12-01', updated_at: '2026-12-01' }
const revenueTop = { evidence: { required: true, allowed: true, type: 'text' }, legal_basis: { required: false, allowed: false, type: 'text' },
  cohort: { required: false, allowed: true, type: 'text', control: 'cohort' }, deductible_cents: { required: false, allowed: false, type: 'cents' },
  final_regime: { required: false, allowed: false, type: 'enum' }, final_method: { required: false, allowed: false, type: 'enum' } }
const emptyKind = { titles: [], title_fields: {} }
/** Výřez schématu rozhodnutí ve tvaru NonprofitTaxDecisionSchema::forPosture (úzký VPP). */
const decisionSchema = { revenue: { titles: ['business', 'membership'], title_fields: { business: { top: revenueTop, facts: [] },
  membership: { top: revenueTop, facts: [{ key: 'qualifying_membership', type: 'boolean', required: true }] } } },
  fund_release: emptyKind, expense: emptyKind, receipt: emptyKind, fund_decrease: emptyKind, svj_owner: { ...emptyKind, by_legal_basis: {} } } as J6DecisionSchema
const capabilities = { can_edit: true, can_preview: true, can_confirm: true, source_complete: true, reason_code: null }
const legal = { state: 'manual', current: null, pinned: null, pinnable: false }
const summary = { accounting_result_cents: 1500000, excluded_revenue_cents: 400000, cost_addbacks_cents: 25000, assessed_result_cents: 1125000,
  source_row_count: 12, decision_record_count: 4, activity_group_count: 2, funding_usage_count: 0 }
const groups = [
  { group: '77:members', activity_kind_id: '77', cohort: 'members', revenue_cents: 200000, cost_cents: 300000, regime: 'out_of_scope', contribution_cents: 0 },
  { group: '77:public', activity_kind_id: '77', cohort: 'public', revenue_cents: 500000, cost_cents: 200000, regime: 'subject', contribution_cents: 300000 },
]
const confirmed = { id: 9, supplier_id: 1, period_id: 7, revision_no: 1, previous_id: null, status: 'confirmed', reason: 'Synthetic review', ruleset: 'r',
  storage_version: 'paged_v2', created_by: 1, created_at: '2026-12-01', summary, source_input_hash: 'a'.repeat(64), snapshot_input_hash: 'b'.repeat(64), receipt_hash: 'c'.repeat(64) }

function render() {
  return mount(J6AssessmentWorkspace, { props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 },
    global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } } })
}

beforeEach(() => {
  vi.resetAllMocks()
  api.periodSummary.mockResolvedValue({ source: { header: { period, ruleset: 'r' }, input_hash: 'h', row_count: 12, finding_count: 0 }, latest: null })
  api.history.mockResolvedValue({ head: { assessment_id: 9, revision_no: 1, status: 'confirmed', legal_status: { kind: null, unprovable: false, conflict: false, manual: false } }, rows: [confirmed], after: null })
  api.currentDraft.mockResolvedValue({ draft, capabilities, legal_profile: legal, decision_schema: decisionSchema })
  api.activities.mockResolvedValue({ rows: [], after: null })
  api.draftSource.mockResolvedValue({ draft, rows: [], findings: [], after: null, entries: [], activity_kinds: [], decisions: [] })
  api.preview.mockResolvedValue({ header: {}, root_hashes: {}, counts: {}, evidence_root_hashes: {}, evidence_counts: {}, summary, preview_token: 'f'.repeat(64), preview_hash: 'b'.repeat(64), expires_in: 900 })
  api.previewPage.mockImplementation((_s: number, _p: number, _d: number, _t: string, kind: string) => Promise.resolve({ kind, rows: kind === 'activity' ? groups : [], next_page: null }))
  api.assessment.mockResolvedValue(confirmed)
  api.assessmentSource.mockResolvedValue({ rows: [], findings: [], after: null, entries: [], activity_kinds: [] })
  api.frozenPage.mockResolvedValue({ kind: 'decision', rows: [], after: null })
  api.decisions.mockResolvedValue({ draft, rows: [], after: null })
})

describe('J6 workspace headings, preview tables and frozen evidence', () => {
  it('titles the workspace as the J6 assessment of the period, not as the CIT screen', async () => {
    const w = render()
    await flushPromises()
    const title = w.get('[data-test=workspace-title]').text()
    expect(title).toContain('nonprofitTaxJ6.workspaceTitlePeriod')
    expect(title).not.toContain('nonprofitTaxJ6.title')
  })

  it('shows the preview summary as tiles and the annual activity test as a table without raw JSON', async () => {
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.find('pre').exists()).toBe(false)
    expect(w.get('[data-test=j6-summary-assessed_result_cents]').text()).toMatch(/11\s?250,00\s?Kč/)
    await w.get('[data-test=preview-kind-activity]').trigger('click')
    await flushPromises()
    expect(api.previewPage).toHaveBeenLastCalledWith(1, 7, 11, 'f'.repeat(64), 'activity', 0)
    const rows = w.findAll('[data-test=preview-row-activity]').map(row => row.text())
    expect(rows[0]).toContain('TAB – Tábor')
    expect(rows[0]).toContain('members')
    expect(rows[0]).toContain('nonprofitTax.regimes.out_of_scope')
    expect(rows[1]).toMatch(/3\s?000,00\s?Kč/)
  })

  it('warns about interest and its tax assessed differently, names the rows and still offers the confirmation', async () => {
    const receipt = await api.preview()
    api.preview.mockResolvedValue({ ...receipt, warnings: [{ code: 'interest_tax_in_base', account_code: '644', count: 21, amount_cents: -39900, rows: [{ source_id: 'line:5', amount_cents: -1900 }] }],
      lines: { 'line:5': { entry_id: 3, date: '2026-05-31', document_no: 'SYN-5', description: 'Srážka', partner: null } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const text = w.get('[data-test=preview-warning]').text()
    expect(text).toContain('nonprofitTaxJ6.previewWarnings.interest_tax_in_base')
    expect(text).toContain('SYN-5')
    expect(text.replace(/\s/g, '')).toContain('-19,00Kč')
    expect(text).toContain('nonprofitTaxJ6.previewWarnings.more {"count":20,"account":"644"}')
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
  })

  it('warns about a correction of a funded cost posted in a later period and still offers the confirmation', async () => {
    const receipt = await api.preview()
    api.preview.mockResolvedValue({ ...receipt, warnings: [{ code: 'funding_later_correction', account_code: '518', count: 1, amount_cents: -3000, rows: [{ source_id: 'line:8', amount_cents: -3000 }] }],
      lines: { 'line:8': { entry_id: 4, date: '2027-02-01', document_no: 'SYN-8', description: 'Dobropis', partner: null } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const text = w.get('[data-test=preview-warning]').text()
    expect(text).toContain('nonprofitTaxJ6.previewWarnings.funding_later_correction')
    expect(text).toContain('SYN-8')
    for (const messages of [cs, en]) expect(messages.nonprofitTaxJ6.previewWarnings.funding_later_correction).toContain('{account}')
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
  })

  it('lists negative costs in funds without drawing and still offers the confirmation', async () => {
    const receipt = await api.preview()
    api.preview.mockResolvedValue({ ...receipt, warnings: [{ code: 'funding_unfunded_correction', account_code: '518', count: 1, amount_cents: -3000, rows: [{ source_id: 'line:8', amount_cents: -3000 }] }],
      lines: { 'line:8': { entry_id: 4, date: '2026-02-01', document_no: 'SYN-8', description: 'Dobropis', partner: null } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const text = w.get('[data-test=preview-warning]').text()
    expect(text).toContain('nonprofitTaxJ6.previewWarnings.funding_unfunded_correction')
    expect(text).toContain('SYN-8')
    for (const messages of [cs, en]) for (const part of ['{account}', '{count}', '{amount}']) for (const code of ['funding_unfunded_correction', 'funding_correction_beside_capital', 'funding_corrected_overdrawn', 'funding_corrected_rows'] as const) expect(messages.nonprofitTaxJ6.previewWarnings[code]).toContain(part)
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
  })

  it('warns about a zero deductible part with its allowed range and still offers the confirmation', async () => {
    const receipt = await api.preview()
    const row = (source: string) => ({ source_id: 'line:8', funding_source_id: source, amount_cents: 300000, max_cents: 250000 })
    api.preview.mockResolvedValue({ ...receipt, warnings: [{ code: 'funding_zero_overlap', account_code: '518', count: 22, amount_cents: 6600000, rows: [row('line:5'), row('line:6')] }],
      lines: { 'line:8': { entry_id: 4, date: '2026-02-01', document_no: 'SYN-8', description: 'Nákup', partner: null },
        'line:5': { entry_id: 3, date: '2026-01-01', document_no: 'SYN-5', description: 'Dotace', partner: null } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const warning = w.get('[data-test=preview-warning]')
    const text = warning.text().replace(/\s/g, ' ')
    expect(warning.findAll('li')).toHaveLength(2)
    expect(text).toContain('nonprofitTaxJ6.previewWarnings.funding_zero_overlap')
    expect(text).toMatch(/SYN-5.* → .*SYN-8/)
    expect(text).toMatch(/zeroOverlapRange \{"max":"2 500,00 Kč"\}/)
    expect(text).toContain('nonprofitTaxJ6.previewWarnings.moreLinks {"count":20')
    for (const messages of [cs, en]) expect(messages.nonprofitTaxJ6.previewWarnings.zeroOverlapRange).toContain('{max}')
    expect(w.find('[data-test=confirm]').exists()).toBe(true)
  })

  it('names the funded cost and the missing rows of its credit note instead of internal ids', async () => {
    const context = (document_no: string) => ({ entry_id: 3, date: '2026-05-31', document_no, description: 'Synthetic', partner: null, account_code: '518', side: 'debit', amount_cents: 8000 })
    api.preview.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_funding_native_credit_note', message: 'Synthetic remedy.',
      source_id: 'line:5', missing_source_ids: ['line:6'], missing_count: 3, lines: { 'line:5': context('SYN-5'), 'line:6': context('SYN-6') } } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.text()).toContain('Synthetic remedy. nonprofitTaxJ6.fundedCostRow {"row":"SYN-5 · Synthetic · 518 nonprofitTaxJ6.jointChange.sides.debit · 80,00')
    expect(w.text()).toContain('nonprofitTaxJ6.missingCorrectionRows {"rows":"SYN-6')
    expect(w.text()).toContain('nonprofitTaxJ6.missingCorrectionMore {"count":2}')
  })

  it('tells by how much a corrected funded cost exceeds its unpaid part', async () => {
    api.preview.mockRejectedValue({ response: { data: { error: { code: 'nonprofit_tax_review_required', message: 'Synthetic corrected.', source_id: 'line:1',
      correction_excess_cents: 20000, lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null } } } } } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text().replace(/\s/g, ' ')).toMatch(/^Synthetic corrected\. .*SYN-1.*errorCorrectionExcess \{"excess":"200,00 Kč"\}/)
  })

  it('names the row of an error by its document with a link to the entry, never by an internal id', async () => {
    const refuse = (lines: unknown) => api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_review_required',
      message: 'Synthetic remedy.', source_id: 'line:26159', lines } } } })
    refuse({ 'line:26159': { entry_id: 3, date: '2026-05-31', document_no: 'SYN-5', description: 'Synthetic refund', partner: null } })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    const text = w.get('[role=alert]').text()
    expect(text).toContain('Synthetic remedy. nonprofitTaxJ6.errorRow {"row":"SYN-5 · Synthetic refund · ')
    expect(w.findAllComponents(RouterLink).find(link => link.attributes('data-test') === 'error-entry')?.props()).toEqual({ to: journalEntryLink(3) })
    // Text řádku rozliší řádky jednoho zápisu; shodný s popisem se neopakuje.
    for (const [text, label] of [['Synthetic part', 'SYN-5 · Synthetic refund · Synthetic part · 518 nonprofitTaxJ6.jointChange.sides.debit · 80,00'], ['Synthetic refund', 'SYN-5 · Synthetic refund · 518 nonprofitTaxJ6.jointChange.sides.debit · 80,00'],
      ['Synthetic refund of part B', 'SYN-5 · Synthetic refund of part B · 518 '], [null, 'SYN-5 · Synthetic refund · 518 nonprofitTaxJ6.jointChange.sides.debit · 80,00']] as const) {
      refuse({ 'line:26159': { entry_id: 3, date: '2026-05-31', document_no: 'SYN-5', description: 'Synthetic refund', partner: null, line_text: text, account_code: '518', side: 'debit', amount_cents: 8000 } })
      await w.get('[data-action=preview]').trigger('click')
      await flushPromises()
      expect(w.get('[role=alert]').text()).toContain('{"row":"' + label)
    }
    for (const [description, text, label] of [['SYN-5 Refund', null, 'SYN-5 Refund · 31.'], ['Refund SYN-5', null, 'Refund SYN-5 · 31.'], ['SYN-5: refund', null, 'SYN-5: refund · 31.'],
      ['Refund part B', 'Refund', 'SYN-5 · Refund part B · Refund · 31.'], ['Refund SYN-55', null, 'SYN-5 · Refund SYN-55 · 31.'], ['Refund, part B', 'Refund part B', 'SYN-5 · Refund part B · 31.']] as const) {
      refuse({ 'line:26159': { entry_id: 3, date: '2026-05-31', document_no: 'SYN-5', description, partner: null, line_text: text } })
      await w.get('[data-action=preview]').trigger('click')
      await flushPromises()
      expect(w.get('[role=alert]').text()).toContain('{"row":"' + label)
    }
    for (const [description, label] of [['12 Refund', '12 Refund · 31.'], ['Refund 12', '12 · Refund 12 · 31.']] as const) {
      refuse({ 'line:26159': { entry_id: 3, date: '2026-05-31', document_no: '12', description, partner: null } })
      await w.get('[data-action=preview]').trigger('click')
      await flushPromises()
      expect(w.get('[role=alert]').text()).toContain('{"row":"' + label)
    }
    // Řádek ve dvou fondech: hláška pojmenuje i druhý fond.
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic conflict.', source_id: 'line:1', pool_anchors: ['line:2', 'line:3'],
      lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null }, 'line:2': { entry_id: 4, date: null, document_no: 'SYN-2', description: null, partner: null, account_code: '648', side: 'debit', amount_cents: 4000 }, 'line:3': { entry_id: 4, date: null, document_no: 'SYN-2', description: null, partner: null, account_code: '648', side: 'credit', amount_cents: 7000 } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toMatch(/errorRow \{"row":"SYN-1.*errorPools \{"rows":"SYN-2 · 648 \S+debit · 40,00.*; SYN-2 · 648 \S+credit · 70,00/)
    // Chybějící uznatelná část čerpání: hláška pojmenuje zdroj vazby a řekne, kde údaj doplnit.
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic overlap.', source_id: 'line:1', field: 'deductible_funded_cents', funding_source_id: 'line:2', deductible_min_cents: 100000, deductible_max_cents: 500000,
      lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null }, 'line:2': { entry_id: 4, date: null, document_no: 'SYN-GRANT', description: null, partner: null } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text().replace(/\s/g, ' ')).toMatch(/errorRow \{"row":"SYN-1"\} nonprofitTaxJ6\.errorLinkDeductible \{"source":"SYN-GRANT","min":"1 000,00 Kč","max":"5 000,00 Kč"\}/)
    // Čerpání nad náklad: chyba je v částce, rozsah uznatelné části se neukáže.
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic overlap.', source_id: 'line:1', field: 'amount_cents', funding_source_id: 'line:2',
      lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null }, 'line:2': { entry_id: 4, date: null, document_no: 'SYN-GRANT', description: null, partner: null } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('nonprofitTaxJ6.errorLinkAmount {"source":"SYN-GRANT"}')
    expect(w.get('[role=alert]').text()).not.toContain('errorLinkDeductible')
    // Součet uznatelných částí čerpání nad mezí: hláška řekne součet i nejvyšší povolenou částku.
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic bound.', source_id: 'line:1', field: 'deductible_funded_cents',
      overlap_sum_cents: 400000, overlap_max_cents: 0, lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text().replace(/\s/g, ' ')).toMatch(/^Synthetic bound\. .*SYN-1.*errorOverlap \{"sum":"4 000,00 Kč","max":"0,00 Kč"\}/)
    for (const messages of [cs, en]) expect(messages.nonprofitTaxJ6.errorOverlap).toMatch(/\{sum\}.*\{max\}/)
    // Je-li v součtu i čerpání z modulu fondů, hláška řekne kolik.
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic bound.', source_id: 'line:1', field: 'deductible_funded_cents',
      overlap_sum_cents: 60000, overlap_max_cents: 50000, overlap_capital_cents: 30000, lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text().replace(/\s/g, ' ')).toContain('errorOverlapCapital {"sum":"600,00 Kč","max":"500,00 Kč","capital":"300,00 Kč"}')
    for (const messages of [cs, en]) expect(messages.nonprofitTaxJ6.errorOverlapCapital).toMatch(/\{sum\}.*\{max\}.*\{capital\}/)
    // Součet pod nejnižší možnou částkou: hláška řekne součet, minimum a čerpání modulu fondů.
    api.preview.mockRejectedValue({ response: { status: 422, data: { error: { code: 'nonprofit_tax_facts_incomplete', message: 'Synthetic bound.', source_id: 'line:1', field: 'deductible_funded_cents',
      overlap_sum_cents: 0, overlap_min_cents: 200000, overlap_capital_cents: 700000, lines: { 'line:1': { entry_id: 3, date: null, document_no: 'SYN-1', description: null, partner: null } } } } } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text().replace(/\s/g, ' ')).toContain('errorOverlapShort {"sum":"0,00 Kč","min":"2 000,00 Kč","capital":"7 000,00 Kč"}')
    for (const messages of [cs, en]) expect(messages.nonprofitTaxJ6.errorOverlapShort).toMatch(/\{sum\}.*\{min\}.*\{capital\}/)
    for (const messages of [cs, en]) expect(messages.nonprofitTaxJ6.errorCorrectionExcess).toContain('{excess}')
    // Zápis bez čísla dokladu ani řádek, který už v deníku není, číslo řádku neukáže.
    refuse({ 'line:26159': { entry_id: 3, date: '2026-05-31', document_no: null, description: 'Synthetic refund', partner: null } })
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toContain('{"row":"Synthetic refund · ')
    // Zaniklý řádek zůstává na načtené stránce podkladů; odkaz na smazaný zápis se nenabídne.
    api.draftSource.mockResolvedValue({ draft, rows: [{ id: 'line:26159', line_id: 26159, entry_id: 3, line_no: 1, account_id: 41, account_code: '602', date: '2026-03-04', kind: 'revenue', amount_cents: 1000, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: {}, source_type: 'manual', source_id: null, allocation: null, module_facts: [] }], findings: [], after: null, activity_kinds: [], decisions: [],
      entries: { 3: { document_no: 'SYN-5', description: 'Synthetic refund', partner: null } } })
    await w.get('[data-action=refresh]').trigger('click')
    await flushPromises()
    refuse([])
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[role=alert]').text()).toBe('Synthetic remedy. nonprofitTaxJ6.errorRowGone')
    expect(w.find('[data-test=error-entry]').exists()).toBe(false)
    for (const messages of [cs, en]) {
      expect(messages.nonprofitTaxJ6.errorRow).toContain('{row}')
      expect(messages.nonprofitTaxJ6.errorPools).toContain('{rows}')
      for (const name of ['{source}', '{min}', '{max}']) expect(messages.nonprofitTaxJ6.errorLinkDeductible).toContain(name)
      expect(messages.nonprofitTaxJ6.errorLinkAmount).toContain('{source}')
    }
  })

  it('takes the confirm step to the confirmation form and gives it the keyboard', async () => {
    const scroll = vi.fn()
    const original = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'scrollIntoView')
    Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { value: scroll, configurable: true, writable: true })
    const w = mount(J6AssessmentWorkspace, { props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 }, attachTo: document.body,
      global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } } })
    try {
      const go = (action: string) => (w.vm as unknown as { goToStep: (action: string) => Promise<void> }).goToStep(action)
      await flushPromises()
      // Bez náhledu formulář není: krok ukáže záložku, kde se náhled připraví.
      await go('confirm')
      expect((document.activeElement as HTMLElement).dataset.test).toBe('tab-preview')
      await w.get('[data-action=preview]').trigger('click')
      await flushPromises()
      await w.get('[data-test=tab-source]').trigger('click')
      scroll.mockClear()
      await go('confirm')
      const reason = w.get('[data-test=confirm-reason]').element
      expect(document.activeElement).toBe(reason)
      expect((scroll.mock.contexts[0] as HTMLElement).contains(reason)).toBe(true)
    } finally {
      w.unmount()
      if (original) Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', original)
      else delete (HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView
    }
  })

  it('opens the frozen evidence with the source through the workspace route and calculation pages as tables', async () => {
    const w = render()
    await flushPromises()
    // Záložky plochy jsou tablist jako na sousedních obrazovkách: vybraná nese aria-selected.
    expect(w.get('[data-test=tab-history]').element.parentElement!.getAttribute('role')).toBe('tablist')
    expect(w.get('[data-test=tab-history]').attributes('role')).toBe('tab')
    expect(w.get('[data-test=tab-source]').attributes('aria-selected')).toBe('true')
    await w.get('[data-test=tab-history]').trigger('click')
    expect(w.get('[data-test=tab-history]').attributes('aria-selected')).toBe('true')
    expect(w.get('[data-test=tab-source]').attributes('aria-selected')).toBe('false')
    await w.findAll('button').find(button => button.text() === 'nonprofitTaxJ6.openEvidence')!.trigger('click')
    await flushPromises()
    expect(api.assessmentSource).toHaveBeenCalledWith(1, 7, 9, null, 100, {})
    expect(api.frozenSource).not.toHaveBeenCalled()
    expect(w.get('[data-test=j6-evidence]').text()).toContain('nonprofitTaxJ6.summary.assessed_result_cents')
    expect(w.get('[data-test=j6-evidence-title]').text()).toMatch(/^nonprofitTaxJ6\.frozenAssessment \{"revision":\d+\}$/)
    await w.get('[data-test=evidence-tab-decision]').trigger('click')
    await flushPromises()
    expect(api.frozenPage).toHaveBeenCalledWith(1, 9, 'decision', null, 100)
    expect(w.find('pre').exists()).toBe(false)
  })
})

describe('J6 preview tables', () => {
  it('shows coverage proof as a state with the full fingerprint as a hint and earlier assessments by year and revision', () => {
    const hash = 'c'.repeat(64)
    const coverage = mount(J6PreviewTables, { props: { kind: 'coverage', rows: [{ source_id: 'line:31', source_line_id: 31, source_row_hash: hash, decision_record_hash: hash, result_row_hash: hash, coverage_record_hash: '' }] as never,
      lines: { 'line:31': { entry_id: 5, date: '2026-04-02', document_no: 'DOT-2026-7', description: 'Synthetic grant', partner: null } } } })
    const cells = coverage.get('[data-test=preview-row-coverage]').findAll('td')
    expect(cells[0]!.text()).toContain('DOT-2026-7 · Synthetic grant')
    expect(cells[1]!.text()).toBe('nonprofitTaxJ6.previewColumns.proven')
    expect(cells[1]!.attributes('title')).toBe(hash)
    expect(cells[3]!.text()).toBe('nonprofitTaxJ6.previewColumns.notProven')
    expect(coverage.text()).not.toContain('c'.repeat(12))
    const history = mount(J6PreviewTables, { props: { kind: 'funding_history', rows: [{ anchor: 'line:31', member_id: 'line:31', assessment_id: 41, period_id: 6, current: true }] as never,
      assessments: { 41: { period_id: 6, fiscal_year: 2025, revision_no: 2, status: 'confirmed' } } } })
    const text = history.get('[data-test=preview-row-funding_history]').text()
    expect(text).toContain('nonprofitTaxJ6.previewColumns.assessmentRef {"year":"2025","revision":2}')
    expect(text).not.toContain('#41')
  })

  it('translates the result row and shows its tax effect in CZK', () => {
    const w = mount(J6PreviewTables, { props: { kind: 'result', rows: [{ id: 'line:1', date: '2026-02-03', account_code: '604', kind: 'revenue',
      activity_kind_id: 77, amount_cents: 10000, decision: { title: 'business' }, classification: { regime: 'subject', method: 'return', legal_basis: 'zdp_18' },
      deductible_cents: 0, adjustment_cents: -10000, funded_excluded_cents: 0 }], activityKinds: [{ id: 77, type_id: 5, code: 'TAB', name: 'Tábor', is_active: true }] } as never })
    const text = w.get('[data-test=preview-row-result]').text()
    for (const part of ['TAB – Tábor', 'nonprofitTax.titles.business', 'nonprofitTax.regimes.subject', 'nonprofitTaxJ6.restore.methods.return', 'nonprofitTaxJ6.source.kinds.revenue']) {
      expect(text).toContain(part)
    }
    expect(text).toMatch(/-100,00\s?Kč/)
  })

  it('describes decision records by their subject instead of raw keys', () => {
    const w = mount(J6PreviewTables, { props: { kind: 'decision', rows: [
      { record_kind: 'funding_link', source_id: 'line:4', cost_id: 'line:8', payload: { evidence: 'Synthetic' }, decision_record_hash: 'h' },
    ] } as never })
    const text = w.get('[data-test=preview-row-decision]').text()
    expect(text).toContain('nonprofitTaxJ6.previewColumns.records.funding_link')
    expect(text).toContain('nonprofitTaxJ6.source.lineLabel {"line":"4"} → nonprofitTaxJ6.source.lineLabel {"line":"8"}')
  })
})

describe('J6 workspace after review', () => {
  it('opens the existing decision of a decided line instead of an empty form', async () => {
    api.draftSource.mockResolvedValue({ draft, rows: [{ id: 'line:1', line_id: 1, entry_id: 2, line_no: 1, account_id: 41, account_code: '602', date: '2026-03-04', kind: 'revenue', amount_cents: 1000, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: {}, source_type: 'manual', source_id: null, allocation: null, module_facts: [] }], findings: [], after: null, activity_kinds: [],
      entries: { 2: { document_no: 'ID-1', description: 'Synthetic fee', partner: null } },
      decisions: { 'line:1': { title: 'business', evidence: 'Synthetic invoice', final_regime: 'subject' } }, decision_kinds: { 'line:1': { decision_kind: 'revenue' } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-row]').findAll('button')[0]!.trigger('click')
    await flushPromises()
    expect(w.find('[data-test=decision-editor]').exists()).toBe(true)
    expect((w.get('[data-test=decision-title]').element as HTMLSelectElement).value).toBe('business')
    expect((w.get('[data-test=decision-evidence]').element as HTMLTextAreaElement).value).toBe('Synthetic invoice')
    expect(w.get('[data-test=drawer-title]').text()).toContain('ID-1')
    // Editor se otevře nad podklady, záložka se nepřepne.
    expect(w.get('[data-test=tab-source]').attributes('aria-selected')).toBe('true')
    expect(api.decisions).not.toHaveBeenCalled()
  })

  it('passes the field of a server rule error to the decision editor instead of the general error box', async () => {
    api.draftSource.mockResolvedValue({ draft, rows: [{ id: 'line:1', line_id: 1, entry_id: 2, line_no: 1, account_id: 41, account_code: '602', date: '2026-03-04', kind: 'revenue', amount_cents: 1000, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: {}, source_type: 'manual', source_id: null, allocation: null, module_facts: [] }], findings: [], after: null, activity_kinds: [],
      entries: { 2: { document_no: 'ID-1', description: 'Synthetic fee', partner: null } },
      decisions: { 'line:1': { title: 'business', evidence: 'Synthetic invoice', final_regime: 'subject' } }, decision_kinds: { 'line:1': { decision_kind: 'revenue' } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-row]').findAll('button')[0]!.trigger('click')
    await flushPromises()
    const failure = (field?: string) => ({ response: { status: 409, data: { error: { code: 'invalid_input', message: 'Synthetic evidence rule',
      ...(field ? { field, source_id: 'line:1' } : {}) } } } })
    w.findComponent(J6DecisionEditor).vm.$emit('failed', failure('evidence'))
    await flushPromises()
    expect(w.get('[data-test=decision-evidence]').attributes('aria-invalid')).toBe('true')
    expect(w.get('[data-test=decision-evidence]').element.closest('label')!.textContent).toContain('Synthetic evidence rule')
    expect(w.find('[data-test=decision-error]').exists()).toBe(false)
    // Chyba bez pole zůstává v obecném boxu editoru.
    w.findComponent(J6DecisionEditor).vm.$emit('failed', failure())
    await flushPromises()
    expect(w.get('[data-test=decision-error]').text()).toBe('Synthetic evidence rule')
    expect(w.get('[data-test=decision-evidence]').attributes('aria-invalid')).toBeUndefined()
  })

  it('closes the decision editor and opens the draft restore when the receipt offer asks for it', async () => {
    api.draftSource.mockResolvedValue({ draft, rows: [{ id: 'line:1', line_id: 1, entry_id: 2, line_no: 1, account_id: 41, account_code: '602', date: '2026-03-04', kind: 'revenue', amount_cents: 1000, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: {}, source_type: 'manual', source_id: null, allocation: null, module_facts: [] }], findings: [], after: null, activity_kinds: [],
      entries: { 2: { document_no: 'ID-1', description: 'Synthetic fee', partner: null } },
      decisions: { 'line:1': { title: 'business', evidence: 'Synthetic invoice', final_regime: 'subject' } }, decision_kinds: { 'line:1': { decision_kind: 'revenue' } } })
    const scrolled: Element[] = []
    const scroll = vi.fn(function (this: Element) { scrolled.push(this) })
    // Na HTMLElement: jiné specy téhož workeru (vmThreads) tam mají vlastní scrollIntoView, který by mock na Element zastínil.
    const original = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'scrollIntoView')
    Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { value: scroll, configurable: true, writable: true })
    const w = mount(J6AssessmentWorkspace, { attachTo: document.body, props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 },
      global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } } })
    try {
      await flushPromises()
      await w.get('[data-test=source-row]').findAll('button')[0]!.trigger('click')
      await flushPromises()
      const editor = w.findComponent(J6DecisionEditor)
      expect(editor.props('canRestore')).toBe(true)
      expect(w.findComponent(J6DraftRestorePanel).exists()).toBe(false)
      editor.vm.$emit('restore')
      await flushPromises()
      expect(w.findComponent(J6DecisionEditor).exists()).toBe(false)
      const panel = w.get('[data-test=restore-panel]').element
      // Panel je nad tabulkou, ze které se editor otevřel: bez posunu a fokusu by obnova po zavření editoru nebyla vidět.
      expect(scrolled).toEqual([panel])
      expect(document.activeElement).toBe(panel)
    } finally {
      w.unmount()
      if (original) Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', original)
      else delete (HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView
    }
  })

  it('passes the code of a stale receipt offer to the decision editor and keeps the restore bar of the workspace', async () => {
    api.draftSource.mockResolvedValue({ draft, rows: [{ id: 'line:1', line_id: 1, entry_id: 2, line_no: 1, account_id: 41, account_code: '602', date: '2026-03-04', kind: 'revenue', amount_cents: 1000, activity: 'main', activity_kind_id: 77, tax_regime: 'subject', mandatory_non_deductible: false, neutral: false, axes: [], provenance: {}, origin: {}, source_type: 'manual', source_id: null, allocation: null, module_facts: [] }], findings: [], after: null, activity_kinds: [],
      entries: { 2: { document_no: 'ID-1', description: 'Synthetic fee', partner: null } },
      decisions: { 'line:1': { title: 'business', evidence: 'Synthetic invoice', final_regime: 'subject' } }, decision_kinds: { 'line:1': { decision_kind: 'revenue' } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=source-row]').findAll('button')[0]!.trigger('click')
    await flushPromises()
    w.findComponent(J6DecisionEditor).vm.$emit('failed', { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_source_stale', message: 'Synthetic stale' } } } })
    await flushPromises()
    expect(w.findComponent(J6DecisionEditor).props('errorCode')).toBe('nonprofit_tax_draft_source_stale')
    expect(w.find('[data-test=source-stale]').exists()).toBe(true)
  })

  it('moves between tabs with the arrow, Home and End keys and links every tab to its panel', async () => {
    const w = mount(J6AssessmentWorkspace, { attachTo: document.body, props: { supplierId: 1, periodId: 7, canManage: true, reloadKey: 0 },
      global: { stubs: { RouterLink, ActionBar, J6SourceFindings: true } } })
    await flushPromises()
    const tab = (name: string) => w.get(`[data-test=${name}]`)
    /** Vybraná záložka: jediná v pořadí Tab, zaměřená a její `aria-controls` míří na existující panel, který ji pojmenovává. */
    const expectSelected = (name: string) => {
      const selected = tab(name)
      expect(selected.attributes('aria-selected'), name).toBe('true')
      expect(selected.attributes('tabindex'), name).toBe('0')
      expect(document.activeElement, name).toBe(selected.element)
      const panel = document.getElementById(selected.attributes('aria-controls')!)
      expect(panel?.getAttribute('role'), name).toBe('tabpanel')
      expect(panel?.getAttribute('aria-labelledby'), name).toBe(selected.attributes('id'))
      expect(w.findAll('[role=tablist]').at(0)!.findAll('[tabindex="0"]')).toHaveLength(1)
    }
    expect(tab('tab-decisions').attributes('tabindex')).toBe('-1')
    await tab('tab-source').trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expectSelected('tab-decisions')
    expect(api.decisions).toHaveBeenCalledTimes(1)
    await tab('tab-decisions').trigger('keydown', { key: 'End' })
    await flushPromises()
    expectSelected('tab-history')
    await tab('tab-history').trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expectSelected('tab-source')
    await tab('tab-source').trigger('keydown', { key: 'ArrowLeft' })
    await flushPromises()
    expectSelected('tab-history')
    await tab('tab-history').trigger('keydown', { key: 'Home' })
    await flushPromises()
    expectSelected('tab-source')

    // Záložky náhledu: šipka načte sousední část náhledu.
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await tab('preview-kind-result').trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(api.previewPage).toHaveBeenLastCalledWith(1, 7, 11, 'f'.repeat(64), 'activity', 0)
    expect(document.activeElement).toBe(tab('preview-kind-activity').element)
    expect(document.getElementById(tab('preview-kind-activity').attributes('aria-controls')!)?.getAttribute('role')).toBe('tabpanel')

    // Záložky důkazů potvrzeného posouzení.
    await tab('tab-history').trigger('click')
    await w.findAll('button').find(button => button.text() === 'nonprofitTaxJ6.openEvidence')!.trigger('click')
    await flushPromises()
    await tab('evidence-tab-source').trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(api.frozenPage).toHaveBeenCalledWith(1, 9, 'decision', null, 100)
    const evidence = tab('evidence-tab-decision')
    expect([evidence.attributes('aria-selected'), evidence.attributes('tabindex')]).toEqual(['true', '0'])
    expect(document.activeElement).toBe(evidence.element)
    expect(document.getElementById(evidence.attributes('aria-controls')!)?.getAttribute('aria-labelledby')).toBe(evidence.attributes('id'))
    w.unmount()
  })

  it('describes decisions in the list by the journal context of their lines', async () => {
    api.decisions.mockResolvedValue({ draft, after: null, rows: [{ source_id: 'line:1', payload: { title: 'business', evidence: 'x' }, record_hash: 'h' }],
      lines: { 'line:1': { entry_id: 2, date: '2026-03-04', document_no: 'ID-1', description: 'Synthetic fee', partner: null } } })
    const w = render()
    await flushPromises()
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=decision-row]').text()).toContain('ID-1 · Synthetic fee')
  })

  it('stays on the same decisions page with its paging history after saving a decision', async () => {
    const row = (id: string) => ({ source_id: id, payload: { title: 'business', evidence: 'Evidence ' + id }, record_hash: 'h' })
    api.decisions.mockImplementation((_s: number, _p: number, _d: number, after: string | null) => Promise.resolve(after === null
      ? { draft, rows: [row('line:1')], after: 'cursor-2' }
      : { draft: { ...draft, revision_no: 4 }, rows: [row('line:2')], after: null }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=tab-decisions]').trigger('click')
    await flushPromises()
    await w.get('[data-test=decisions-next]').trigger('click')
    await flushPromises()
    await w.findAll('[data-test=decision-row]')[0].find('button').trigger('click')
    await flushPromises()
    w.findComponent(J6DecisionEditor).vm.$emit('saved', { draft: { ...draft, revision_no: 4 }, capabilities, legal_profile: legal, decision_schema: decisionSchema })
    await flushPromises()
    expect(api.decisions.mock.calls.at(-1)?.[3]).toBe('cursor-2')
    expect(w.get('[data-test=decision-row]').text()).toContain('Evidence line:2')
    expect(w.get('[data-test=decisions-previous]').attributes('disabled')).toBeUndefined()
    await w.get('[data-test=decisions-previous]').trigger('click')
    await flushPromises()
    expect(api.decisions.mock.calls.at(-1)?.[3]).toBeNull()
    expect(w.get('[data-test=decision-row]').text()).toContain('Evidence line:1')
  })

  it('names an activity type retired since the assessed period in the annual activity test', async () => {
    api.previewPage.mockImplementation((_s: number, _p: number, _d: number, _t: string, kind: string) => Promise.resolve({ kind, next_page: null,
      rows: kind === 'activity' ? [{ ...groups[0], activity_kind_id: '78' }] : [] }))
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=preview-kind-activity]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=preview-row-activity]').text()).toContain('OLD – Zrušený')
  })

  it('keeps the rows of the newly chosen evidence section when the previous one arrives late', async () => {
    let release: (value: unknown) => void = () => undefined
    api.frozenPage.mockImplementation((_s: number, _a: number, kind: string) => kind === 'decision'
      ? new Promise(resolve => { release = resolve })
      : Promise.resolve({ kind, after: null, rows: [{ id: 'line:9', account_code: '501', kind: 'expense', amount_cents: 500 }, { id: 'line:10', account_code: '501', kind: 'expense', amount_cents: 700 }] }))
    const w = render()
    await flushPromises()
    await w.get('[data-test=tab-history]').trigger('click')
    await w.findAll('button').find(button => button.text() === 'nonprofitTaxJ6.openEvidence')!.trigger('click')
    await flushPromises()
    await w.get('[data-test=evidence-tab-decision]').trigger('click')
    await w.get('[data-test=evidence-tab-result]').trigger('click')
    await flushPromises()
    release({ kind: 'decision', after: null, rows: [{ record_kind: 'source', source_id: 'line:1', payload: {} }] })
    await flushPromises()
    expect(w.findAll('[data-test=preview-row-result]')).toHaveLength(2)
    expect(w.find('[data-test=preview-row-decision]').exists()).toBe(false)
  })

  it('makes Confirm the main step once a preview is ready and the preview action secondary', async () => {
    const w = render()
    await flushPromises()
    expect(w.get('[data-action=preview]').attributes('data-tier')).toBe('primary')
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    expect(w.get('[data-action=preview]').attributes('data-tier')).toBe('secondary')
    expect(w.get('[data-test=confirm]').classes()).toContain('whitespace-nowrap')
    expect(w.get('[data-test=confirm]').classes()).toContain('bg-success-600')
  })

  it('describes fund lines in the preview and in a confirmed assessment by the journal context the page sends', async () => {
    const lines = { 'line:31': { entry_id: 5, date: '2026-04-02', document_no: 'DOT-2026-7', description: 'Synthetic grant', partner: null } }
    api.previewPage.mockImplementation((_s: number, _p: number, _d: number, _t: string, kind: string) => Promise.resolve(kind === 'usage'
      ? { kind, next_page: null, lines, rows: [{ pool_kind: 'revenue', anchor: 'line:31', source_id: 'line:31', cost_id: 'line:32' }] }
      : { kind, rows: [], next_page: null }))
    api.frozenPage.mockResolvedValue({ kind: 'decision', after: null, lines, rows: [{ record_kind: 'source', source_id: 'line:31', payload: {} }] })
    const w = render()
    await flushPromises()
    await w.get('[data-action=preview]').trigger('click')
    await flushPromises()
    await w.get('[data-test=preview-kind-usage]').trigger('click')
    await flushPromises()
    const usage = w.get('[data-test=preview-row-usage]').text()
    expect(usage).toContain('DOT-2026-7 · Synthetic grant')
    await w.get('[data-test=tab-history]').trigger('click')
    await w.findAll('button').find(button => button.text() === 'nonprofitTaxJ6.openEvidence')!.trigger('click')
    await flushPromises()
    await w.get('[data-test=evidence-tab-decision]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test=preview-row-decision]').text()).toContain('DOT-2026-7 · Synthetic grant')
  })
})
