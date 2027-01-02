import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Workspace from '../FundingWorkspace.vue'
import MultiSelectFilter from '@/components/ui/MultiSelectFilter.vue'
import { fundingCents } from '../fundingMoney'
import type { FundingPolicy, FundingPreview } from '@/api/nonprofitFunding'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
const api = vi.hoisted(() => ({ read: vi.fn(), periods: vi.fn(), choices: vi.fn(), preview: vi.fn(), confirm: vi.fn(), documentList: vi.fn(), startPackage: vi.fn() }))
const work = vi.hoisted(() => ({ overview: vi.fn(), prefill: vi.fn() }))
vi.mock('@/api/nonprofitFunding', () => ({ fundingApi: api }))
vi.mock('@/api/nonprofitFundingWork', () => ({ fundingWorkApi: work }))
const ActionBar = defineComponent({ props: ['actions'], setup: p => () => h('div', (p.actions as Array<{ key: string; label: string; disabled?: boolean; show?: unknown; run: () => void }>).filter(a => a.show !== false).map(a => h('button', { 'data-action': a.key, disabled: a.disabled, onClick: a.run }, a.label))) })
const DateInput = defineComponent({ props: ['modelValue'], emits: ['update:modelValue'], setup: (p, { emit, attrs }) => () => h('input', { ...attrs, value: p.modelValue, onInput: (e: Event) => emit('update:modelValue', (e.target as HTMLInputElement).value) }) })
const Modal = defineComponent({ props: ['title'], setup: (p, { slots }) => () => h('div', { role: 'dialog', 'data-title': p.title }, slots.default?.()) })
const JournalDocumentPackage = defineComponent({ name: 'JournalDocumentPackage', props: ['launch', 'idPrefix'], setup: () => () => h('div', { 'data-section': 'package' }) })
const period = { id: 11, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open' }
const amounts = { recognized_cents: 100000, budget_cents: 70000, drawdown_cents: 60000, budget_remaining_cents: 10000, available_cents: 10000, uses: [] }
const policy: FundingPolicy = { kind: 'gift', title: 'Synthetic gift', purpose: 'Youth sports', evidence: 'Synthetic agreement', provider_id: 21, budget_cents: 70000, valid_from: '2026-01-01', valid_to: '2026-12-31', activity_kind_ids: [31], account_prefixes: ['518'], source_anchor: 'line:41', source_members: ['line:41'] }
const workSource = { id: 7, status: 'active', legacy_source_key: null, title: 'Synthetic work grant', contract_ref: 'SYN-1', provider_label: 'Synthetic city' }
const filled = { id: 7, kind: 'operating_grant', title: 'Synthetic work grant', contract_ref: 'SYN-1', provider_id: 99, provider_label: 'Synthetic city', budget_cents: 1234500, valid_from: '2026-02-01', valid_to: '2026-11-30', account_prefixes: [], income_line_ids: [41], account_codes: ['518'], activity_kind_ids: [31] }
const RouterLink = defineComponent({ props: ['to'], setup: (p, { slots }) => () => h('a', { 'data-to': JSON.stringify(p.to) }, slots.default?.()) })
function mounted(locale = 'cs', canManage = true) { return mount(Workspace, { props: { supplier: 5, canManage }, global: { plugins: [createI18n({ legacy: false, locale, messages: { cs, en } })], stubs: { ActionBar, DateInput, RouterLink, Modal, JournalDocumentPackage } } }) }
async function pick(w: ReturnType<typeof mounted>, field: string, values: string[]) { const select = w.findAllComponents(MultiSelectFilter).find(c => c.attributes('data-field') === field); expect(select).toBeDefined(); select!.vm.$emit('update:modelValue', values); await flushPromises() }
async function fill(w: ReturnType<typeof mounted>) {
 await flushPromises(); await w.get('[data-action="new"]').trigger('click'); await flushPromises()
 for (const [name, value] of Object.entries({ source: 'line:41', provider: '21', title: 'Synthetic gift', budget: '700,00', purpose: 'Youth sports', evidence: 'Synthetic agreement', reason: 'Synthetic reviewed terms' })) await w.get(`[data-field="${name}"]`).setValue(value)
 await pick(w, 'activities', ['31']); await pick(w, 'accounts', ['518'])
}
async function review(w: ReturnType<typeof mounted>) { await w.get('[data-action="preview"]').trigger('click'); await flushPromises(); expect(w.find('[data-section="preview"]').exists()).toBe(true) }
beforeEach(() => {
 vi.clearAllMocks(); work.overview.mockResolvedValue({ sources: [workSource] }); work.prefill.mockResolvedValue(filled); api.read.mockResolvedValue({ sources: [], findings: [], complete: true, financial_authorization: false }); api.periods.mockResolvedValue([period])
 api.choices.mockResolvedValue({ period, assessment_current: true, providers: [{ id: 21, label: 'Synthetic donor' }], providers_more: false, activities: [{ id: 31, label: 'SPORT - Sport' }], accounts: [{ code: '518', label: '518 - Services' }], sources: [{ anchor: 'line:41', members: ['line:41'], kind: 'gift', date: '2026-06-01', account_code: '682', amount_cents: 100000, evidence: 'Synthetic accepted gift' }] })
 api.preview.mockImplementation((_supplier, _period, source_key: string, source: FundingPolicy) => Promise.resolve({ source_key, policy: source, input_hash: 'a'.repeat(64), expected_revision: 0, report: amounts, financial_authorization: false })); api.confirm.mockResolvedValue({ id: 9, revision_no: 1 })
})
const value = (w: ReturnType<typeof mounted>, field: string) => (w.get(`[data-field="${field}"]`).element as HTMLInputElement).value
async function openNew() { const w = mounted(); await flushPromises(); await w.get('[data-action="new"]').trigger('click'); await flushPromises(); return w }
describe('Funding purpose workspace', () => {
 it('#403: prefills a new confirmed source from the drawdown and confirms it the usual way', async () => {
  work.overview.mockResolvedValue({ sources: [workSource, { ...workSource, id: 8, legacy_source_key: 'grant-a' }, { ...workSource, id: 9, status: 'cancelled' }] })
  const w = await openNew(); expect(w.findAll('[data-field="prefill"] option').map(o => (o.element as HTMLOptionElement).value)).toEqual(['0', '7'])
  await w.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(work.prefill).toHaveBeenCalledWith(5, 11, 7)
  expect(['source', 'provider', 'title', 'budget', 'from', 'to', 'evidence', 'purpose', 'reason'].map(f => value(w, f))).toEqual(['line:41', '99', 'Synthetic work grant', '12345.00', '2026-02-01', '2026-11-30', 'SYN-1', '', ''])
  expect(w.get('[data-action="preview"]').attributes('disabled')).toBeDefined(); expect(w.find('[data-section="prefill-note"]').exists()).toBe(false)
  await w.get('[data-field="purpose"]').setValue('Youth sports'); await w.get('[data-field="reason"]').setValue('Synthetic reviewed terms'); await review(w)
  expect(api.preview.mock.calls[0]![3]).toEqual({ kind: 'gift', title: 'Synthetic work grant', purpose: 'Youth sports', evidence: 'SYN-1', provider_id: 99, budget_cents: 1234500, valid_from: '2026-02-01', valid_to: '2026-11-30', activity_kind_ids: [31], account_prefixes: ['518'], source_anchor: 'line:41', source_members: ['line:41'] })
  expect(api.confirm).not.toHaveBeenCalled(); w.unmount()
 })
 it('#403: leaves the accounting source empty and says why when the assessment does not match', async () => {
  work.prefill.mockResolvedValue({ ...filled, income_line_ids: [77], account_codes: [], account_prefixes: ['51'] })
  const w = await openNew(); await w.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(value(w, 'source')).toBe(''); expect(w.get('[data-section="prefill-note"]').text()).toBe(cs.nonprofitFunding.prefillNoSource)
  expect(w.findAllComponents(MultiSelectFilter).find(c => c.attributes('data-field') === 'accounts')!.props('modelValue')).toEqual(['518']); w.unmount()
  const base = await api.choices(); api.choices.mockResolvedValue({ ...base, sources: [base.sources[0], { ...base.sources[0], anchor: 'line:42', members: ['line:42'] }] }); work.prefill.mockResolvedValue({ ...filled, income_line_ids: [41, 42] })
  const more = await openNew(); await more.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(value(more, 'source')).toBe(''); expect(more.get('[data-section="prefill-note"]').text()).toBe(cs.nonprofitFunding.prefillMoreSources); more.unmount()
 })
 it.each([
  { incomes: [41, 77], members: ['line:41'] },
  { incomes: [41], members: ['line:41', 'line:77'] },
 ])('requires manual selection for a partial income match $incomes / $members', async ({ incomes, members }) => {
  const base = await api.choices()
  api.choices.mockResolvedValue({ ...base, sources: [{ ...base.sources[0], members }] })
  work.prefill.mockResolvedValue({ ...filled, income_line_ids: incomes })
  const w = await openNew()
  await w.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(value(w, 'source')).toBe('')
  expect(w.get('[data-section="prefill-note"]').text()).toBe(cs.nonprofitFunding.prefillPartial)
  expect(w.get('[data-action="preview"]').attributes('disabled')).toBeDefined()
  w.unmount()
 })
 it('matches the complete set of incomes regardless of order', async () => {
  const base = await api.choices()
  api.choices.mockResolvedValue({ ...base, sources: [{ ...base.sources[0], members: ['line:41', 'line:77'] }] })
  work.prefill.mockResolvedValue({ ...filled, income_line_ids: [77, 41] })
  const w = await openNew()
  await w.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(value(w, 'source')).toBe('line:41')
  w.unmount()
 })
 it('#403: matches analytic accounts of the drawdown regardless of letter case', async () => {
  api.choices.mockResolvedValue({ ...(await api.choices()), accounts: [{ code: '518', label: '518 - Services' }, { code: '518.A1', label: '518.A1 - Analytic' }] })
  work.prefill.mockResolvedValue({ ...filled, account_codes: [], account_prefixes: ['518.a'] })
  const w = await openNew(); await w.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(w.findAllComponents(MultiSelectFilter).find(c => c.attributes('data-field') === 'accounts')!.props('modelValue')).toEqual(['518.A1']); w.unmount()
 })
 it('#403: says which type applies and that the list of accounting sources is cut off', async () => {
  const w = await openNew(); await w.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(w.get('[data-section="prefill-kind"]').text()).toBe('V Grantech je zdroj vedený jako Provozní dotace, v potvrzeném posouzení je Dar. Použije se druh z posouzení.'); w.unmount()
  work.prefill.mockResolvedValue({ ...filled, kind: 'gift' }); const same = await openNew(); await same.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(same.find('[data-section="prefill-kind"]').exists()).toBe(false); same.unmount()
  api.choices.mockResolvedValue({ ...(await api.choices()), sources_more: true }); work.prefill.mockResolvedValue({ ...filled, income_line_ids: [77] })
  const cut = await openNew(); await cut.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(cut.get('[data-section="prefill-note"]').text()).toBe(cs.nonprofitFunding.prefillLimit); cut.unmount()
 })
 it('#403: clears untouched prefilled values when the period changes and keeps the edited ones', async () => {
  api.periods.mockResolvedValue([period, { id: 12, starts_on: '2027-01-01', ends_on: '2027-12-31', status: 'open' }])
  const w = mounted(); await flushPromises(); await w.get('[data-field="period"]').setValue('11'); await w.get('[data-action="new"]').trigger('click'); await flushPromises()
  await w.get('[data-field="prefill"]').setValue('7'); await flushPromises(); await w.get('[data-field="title"]').setValue('Typed'); await w.get('[data-field="purpose"]').setValue('Youth sports')
  await w.get('[data-field="period"]').setValue('12'); await flushPromises()
  expect(['prefill', 'source', 'provider', 'title', 'budget', 'from', 'to', 'evidence', 'purpose'].map(f => value(w, f))).toEqual(['0', '', '0', 'Typed', '', '2027-01-01', '2027-12-31', '', 'Youth sports'])
  expect(w.findAllComponents(MultiSelectFilter).filter(c => ['activities', 'accounts'].includes(c.attributes('data-field')!)).map(c => c.props('modelValue'))).toEqual([[], []]); w.unmount()
 })
 it('#403: keeps the form usable without drawdown sources or after their loading fails', async () => {
  work.overview.mockResolvedValue({ sources: [] }); const empty = await openNew()
  expect(empty.get('[data-field="prefill"]').text()).toBe(cs.nonprofitFunding.prefillEmpty); expect(empty.get('[data-field="prefill"]').attributes('disabled')).toBeDefined(); empty.unmount()
  work.overview.mockRejectedValue(new Error('Synthetic')); const failed = await openNew()
  expect(failed.get('[data-section="prefill-note"]').text()).toBe(cs.nonprofitFunding.prefillError); expect(failed.find('[data-field="title"]').exists()).toBe(true); failed.unmount()
  work.overview.mockResolvedValue({ sources: [workSource] }); work.prefill.mockRejectedValue({ response: { status: 404, data: { error: { message: 'Synthetic missing' } } } })
  const gone = await openNew(); await gone.get('[data-field="title"]').setValue('Typed'); await gone.get('[data-field="prefill"]').setValue('7'); await flushPromises()
  expect(gone.get('[data-section="workspace-error"]').text()).toBe('Synthetic missing'); expect(value(gone, 'title')).toBe('Typed'); gone.unmount()
 })
 it('shows loading, empty overview, readonly notice and locale dates like the sibling membership page', async () => {
  let resolve!: (v: unknown) => void; api.read.mockImplementationOnce(() => new Promise(r => { resolve = r })); const w = mounted('cs', false); await flushPromises()
  expect(w.find('[data-section="loading"]').text()).toBe(cs.common.loading); expect(w.get('[data-section="readonly"]').text()).toBe(cs.nonprofitFunding.readOnly)
  resolve({ sources: [], findings: [], complete: true, financial_authorization: false }); await flushPromises(); expect(w.find('[data-section="loading"]').exists()).toBe(false); expect(w.find('[data-section="empty"]').text()).toBe(cs.nonprofitFunding.empty)
  expect(w.text()).toContain('01. 01. 2026'); expect(w.text()).not.toContain('2026-01-01'); w.unmount()
  api.read.mockRejectedValueOnce({ response: { status: 500, data: { error: { message: 'Synthetic failure' } } } }); const e = mounted(); await flushPromises(); expect(e.get('[data-section="workspace-error"]').attributes('role')).toBe('alert'); e.unmount()
 })
 it.each(['cs', 'en'])('renders translated %s terms with human source and provider selections', async locale => {
  const w = mounted(locale); await fill(w); expect(w.text()).toContain((locale === 'cs' ? cs : en).nonprofitFunding.title); expect(w.text()).toContain('Synthetic donor'); expect(w.text()).toContain('Synthetic accepted gift'); expect(w.text()).not.toContain('nonprofitFunding.'); w.unmount()
 })
 it.each([[true, {}], [false, { verify: '1' }]] as const)('asks to verify an assessment the server does not consider current (current %s)', async (current, query) => {
  api.choices.mockResolvedValue({ ...(await api.choices()), assessment_current: current })
  const w = mounted(); await flushPromises(); await w.get('[data-action="new"]').trigger('click'); await flushPromises()
  expect(JSON.parse(w.get('a[data-to*="accounting-nonprofit-tax"]').attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-tax', params: { id: 11 }, query }); w.unmount()
 })
 it('#356: downloads the document list of one source with read access only and shows its error at that source', async () => {
  const provider = { company_name: 'Synthetic donor', first_name: null, last_name: null, ic: null }
  const row = (source_key: string) => ({ ...amounts, source_key, source_current: true, revision: { policy, basis: { provider, source_rows: {} } } })
  api.read.mockResolvedValue({ sources: [row('grant-a'), row('grant-b')], findings: [], complete: true, financial_authorization: false })
  const w = mounted('cs', false); await flushPromises()
  const reports = w.findAll('[data-section="report"]'); expect(reports).toHaveLength(2)
  api.documentList.mockResolvedValueOnce({}); await reports[1]!.get('[data-action="document-list"]').trigger('click'); await flushPromises()
  expect(api.documentList).toHaveBeenCalledWith(5, 'grant-b'); expect(w.find('[data-section="document-list-error"]').exists()).toBe(false)
  api.documentList.mockRejectedValueOnce({ response: { status: 409, data: { error: { message: 'Synthetic limit' } } } })
  await reports[1]!.get('[data-action="document-list"]').trigger('click'); await flushPromises()
  expect(reports[0]!.find('[data-section="document-list-error"]').exists()).toBe(false); expect(reports[1]!.get('[data-section="document-list-error"]').text()).toBe('Synthetic limit')
  await w.get('[data-action="reload"]').trigger('click'); await flushPromises(); expect(w.find('[data-section="document-list-error"]').exists()).toBe(false)
 })
 it('#356: opens the document package of one confirmed source with read access only', async () => {
  const provider = { company_name: 'Synthetic donor', first_name: null, last_name: null, ic: null }
  const row = (source_key: string, title: string) => ({ ...amounts, source_key, source_current: true, revision: { policy: { ...policy, title }, basis: { provider, source_rows: {} } } })
  api.read.mockResolvedValue({ sources: [row('grant-a', 'Synthetic A'), row('grant-b', 'Synthetic B')], findings: [], complete: true, financial_authorization: false })
  const w = mounted('cs', false); await flushPromises()
  const button = w.findAll('[data-section="report"]')[1]!.get('[data-action="document-package"]'); expect(button.text()).toBe(cs.nonprofitFunding.package)
  await button.trigger('click'); await flushPromises()
  expect(w.get('[role="dialog"]').attributes('data-title')).toBe(cs.nonprofitFunding.package); expect(w.get('[data-section="package-source"]').text()).toBe('Synthetic B')
  const body = { include_accounting_document: false, include_payments: true, merged_pdf: true }
  await (w.getComponent({ name: 'JournalDocumentPackage' }).props('launch') as (o: typeof body) => Promise<unknown>)(body)
  expect(api.startPackage).toHaveBeenCalledWith(5, 'grant-b', body)
  await w.setProps({ supplier: 6 }); await flushPromises(); expect(w.find('[data-section="package"]').exists()).toBe(false); w.unmount()
 })
 it('requires preview and acknowledgement before one exact confirmation', async () => {
  const w = mounted(); await fill(w); expect(api.confirm).not.toHaveBeenCalled(); await review(w); expect(api.preview.mock.calls[0]?.slice(0, 2)).toEqual([5, 11]); expect(api.preview.mock.calls[0]?.[3]).toEqual(policy)
  expect(w.get('[data-action="confirm"]').attributes('disabled')).toBeDefined(); await w.get('[data-field="ack"]').setValue(true); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises()
  expect(api.confirm).toHaveBeenCalledTimes(1); expect(api.confirm.mock.calls[0]?.[2]).toMatchObject({ policy, expected_revision: 0, reason: 'Synthetic reviewed terms', input_hash: 'a'.repeat(64) }); expect(w.find('[data-section="preview"]').exists()).toBe(false); w.unmount()
 })
 it('rejects sub-cent amounts and an empty eligibility selection', async () => {
  const w = mounted(); await fill(w); await w.get('[data-field="budget"]').setValue('700.001'); expect(w.get('[data-action="preview"]').attributes('disabled')).toBeDefined(); await w.get('[data-field="budget"]').setValue('700'); await pick(w, 'activities', []); expect(w.get('[data-action="preview"]').attributes('disabled')).toBeDefined(); expect(api.preview).not.toHaveBeenCalled(); w.unmount()
 })
 it('invalidates changed evidence and never silently retries a stale confirmation', async () => {
  const w = mounted(); await fill(w); await review(w); await w.get('[data-action="cancel"]').trigger('click'); await w.get('[data-field="purpose"]').setValue('New purpose'); expect(w.find('[data-section="preview"]').exists()).toBe(false); await review(w); await w.get('[data-field="ack"]').setValue(true)
  api.confirm.mockRejectedValueOnce({ response: { status: 409 } }); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm).toHaveBeenCalledTimes(1); expect(w.find('[data-section="preview"]').exists()).toBe(false); expect(w.text()).toContain(cs.nonprofitFunding.stale); w.unmount()
 })
 it('retries an uncertain outcome only on user action with the same key and evidence', async () => {
  const w = mounted(); await fill(w); await review(w); await w.get('[data-field="ack"]').setValue(true); api.confirm.mockRejectedValueOnce(new Error('network')).mockResolvedValueOnce({ id: 9 }); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm).toHaveBeenCalledTimes(1); expect(w.text()).toContain(cs.nonprofitFunding.uncertain)
  await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm).toHaveBeenCalledTimes(2); expect(api.confirm.mock.calls[1]).toEqual(api.confirm.mock.calls[0]); w.unmount()
 })
 it('discards a previous tenant response and hides mutation actions from readonly users', async () => {
  const w = mounted(); await fill(w); let resolve!: (p: FundingPreview) => void; api.preview.mockImplementationOnce(() => new Promise<FundingPreview>(r => { resolve = r })); await w.get('[data-action="preview"]').trigger('click'); await w.setProps({ supplier: 6 }); await flushPromises(); resolve({ source_key: 'old', policy, input_hash: 'a'.repeat(64), expected_revision: 0, report: amounts, financial_authorization: false }); await flushPromises(); expect(w.find('[data-section="preview"]').exists()).toBe(false); expect(api.confirm).not.toHaveBeenCalled(); w.unmount()
  const readonly = mounted('cs', false); await flushPromises(); expect(readonly.find('[data-action="new"]').exists()).toBe(false); readonly.unmount()
 })
 it('shows incomplete use and preserves the historical provider during terms revision', async () => {
  api.read.mockResolvedValue({ sources: [{ source_key: 'old', revision: { id: 7, period_id: 11, policy, basis: { recognized_cents: 100000, provider: { company_name: 'Historical donor' }, source_rows: { 'line:41': { id: 'line:41', date: '2026-06-01', account_code: '682', amount_cents: 100000, decision: { evidence: 'Synthetic gift', facts: { claim_exemption: true } } } } } }, source_current: false, ...amounts }], complete: false, financial_authorization: false }); const w = mounted(); await flushPromises(); expect(w.text()).toContain('Historical donor'); expect(w.text()).toContain(cs.nonprofitFunding.incomplete); expect(w.text()).toContain(cs.nonprofitFunding.giftExempt)
  const current = await api.choices.mock.results[0]?.value
  api.choices.mockResolvedValue({ ...(current || { period, providers: [], activities: [{ id: 31, label: 'Sport' }], accounts: [{ code: '518', label: 'Services' }] }), assessment_current: true, sources: [{ anchor: 'line:41', members: ['line:41', 'line:42'], kind: 'gift', amount_cents: 80000 }] })
  await w.get('[data-action="edit"]').trigger('click'); await flushPromises(); expect(w.find('[data-field="provider"]').exists()).toBe(false); expect(w.text()).toContain('Historical donor'); expect(w.text()).toContain(cs.nonprofitFunding.correctedSource)
  await w.get('[data-field="reason"]').setValue('Synthetic corrected source'); await review(w); expect(api.preview.mock.calls[0]?.[3].source_members).toEqual(['line:41', 'line:42']); w.unmount()
 })
})
describe('Funding currency input', () => {
 it('parses cents exactly through the journal range', () => { expect(fundingCents('1,01')).toBe(101); expect(fundingCents('9999999999999.99')).toBe(999999999999999) })
 it.each(['0', '-1', '1.001', '1e3', 'NaN', 'Infinity', '10 000', '10000000000000'])('rejects unsupported amount %s', value => { expect(fundingCents(value)).toBeNull() })
})
