import { mount, flushPromises, RouterLinkStub } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import FundingConditionsForm from '../FundingConditionsForm.vue'
import { conditionsForm, conditionsInput, type ConditionsForm } from '../fundingConditions'
import Panel from '../FundingWorkPanel.vue'
import MultiSelectFilter from '@/components/ui/MultiSelectFilter.vue'
import type { FundingPreviewException, FundingWorkCandidate, FundingWorkDetail, FundingWorkGroup, FundingWorkPreview, FundingWorkTotals } from '@/api/nonprofitFundingWork'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const funding = vi.hoisted(() => ({ periods: vi.fn() }))
const api = vi.hoisted(() => ({
 overview: vi.fn(), totals: vi.fn(), choices: vi.fn(), costCandidates: vi.fn(), incomeCandidates: vi.fn(), detail: vi.fn(), create: vi.fn(), update: vi.fn(), cancel: vi.fn(), preview: vi.fn(), saveManual: vi.fn(), removeManual: vi.fn(), removeIncome: vi.fn(),
}))
const confirmDiscard = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDiscardChanges: confirmDiscard }))
vi.mock('@/api/nonprofitFunding', () => ({ fundingApi: funding }))
vi.mock('@/api/nonprofitFundingWork', () => ({ fundingWorkApi: api }))
const dimensionState = vi.hoisted(() => ({ enabled: true }))
vi.mock('@/composables/useDimensions', async () => {
 const { dimensionsMock } = await import('./dimensionsMock')
 return { useDimensions: () => {
  const dims = dimensionsMock()
  dims.enabled.value = dimensionState.enabled
  return dims
 } }
})

type Action = { key: string; label: string; disabled?: boolean; show?: unknown; run?: () => void }
const buttons = (actions: Action[]) => actions.filter(a => a.show !== false).map(a => h('button', { 'data-action': a.key, disabled: a.disabled, onClick: a.run }, a.label))
const ActionBar = defineComponent({ props: ['actions'], setup: p => () => h('div', buttons(p.actions as Action[])) })
const Modal = defineComponent({ props: ['title', 'dirty'], emits: ['close'], setup: (p, { slots }) => () => h('div', { role: 'dialog', 'data-title': p.title, 'data-dirty': String(p.dirty) }, slots.default?.()) })
const DimensionReportFilters = defineComponent({ name: 'DimensionReportFilters', props: ['valueIds', 'descendants', 'hideDescendants'], emits: ['update:valueIds'], setup: () => () => h('div') })

const period = { id: 11, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open' }
const dimension = { claimed_cents: 50000, action_cents: 80000, eligible_cents: 48000, share_cents: 48000, decided_by: ['share' as const], exceeded_cents: 0, return_cents: 12000, pay_cents: 0, final: true, blocked: false, reasons: [] }
const pending: FundingWorkTotals = { budget_cents: 60000, received_cents: 60000, allocated_cents: null, documented_cents: null, remaining_cents: null, review_count: 0, review_cents: 0, income_count: 0, allocation_count: null, dimension: null }
const totals: FundingWorkTotals = { ...pending, allocated_cents: 50000, documented_cents: 50000, remaining_cents: 10000, allocation_count: 1, dimension }
const source = { id: 7, period_id: 11, provider_id: 21, provider_label: 'Synthetic provider', kind: 'operating_grant' as const, title: 'Synthetic camp grant', contract_ref: null, budget_cents: 60000, valid_from: '2026-01-01', valid_to: '2026-12-31',
 activity_kind_ids: [], account_prefixes: [], legacy_source_key: null, status: 'active' as const, row_version: 4, created_at: '2026-11-01 10:00:00', updated_at: null,
 conditions: { action: [{ type_id: 3, value_id: 31 }], funded: [{ type_id: 4, value_id: 41 }] }, action_account_prefixes: [], action_budget_cents: null, max_share_percent: '60.0000' }
const group = (over: Partial<FundingWorkGroup> = {}): FundingWorkGroup => ({ key: 'purchase_invoice:5:3', document_key: 'purchase_invoice:5', document_type: 'purchase_invoice', document_id: 5, entry_id: 50, date: '2026-06-01', account_id: 3, account_code: '518',
 entry: { document_no: 'SYN-5', description: 'Synthetic service', source_type: 'purchase_invoice', source_id: 5 }, net_cents: 50000, dimension_cents: 50000, claimed_cents: 50000, action_cents: 80000, origin: 'dimension', later_cents: 0, unresolved_cents: 0,
 exception: null, reasons: [], overlap_sources: [], lines: [{ line_id: 99, entry_id: 50 }], ...over })
const detail = (groups: FundingWorkGroup[] = [group()], over: Partial<FundingWorkDetail> = {}): FundingWorkDetail => ({ period, editable: true, source, totals, incomes: [], allocations: [], allocations_page: 1, allocations_more: false, costs_pending: false, groups, groups_more: false, history: [], ...over })
const quick = () => detail([], { totals: pending, costs_pending: true })
const failure = (code: string, extra = {}) => ({ response: { status: 409, data: { error: { code, message: `Synthetic ${code}`, ...extra } } } })
const preview = (over: Partial<FundingWorkPreview> = {}): FundingWorkPreview => ({ before: totals, after: { ...totals, allocated_cents: 40000 }, links: [], exceptions: [], preview_hash: 'h1', ...over })
const lost = (id: number, over: Partial<FundingPreviewException> = {}): FundingPreviewException => ({ exception_id: id, reason: 'Synthetic', decision: null, before_cents: 900, after_cents: 600, action_before_cents: 900, action_after_cents: 600, account_code: '518', document_key: `purchase_invoice:${id}`, amount_cents: 900, ...over })
const line = (id: number): FundingWorkCandidate => ({ id, entry_id: id, period_id: 11, account_id: 3, account_code: '518', account_name: 'Services', side: 'debit', amount_cents: 32000, capacity_cents: 20000, date: '2026-05-01', document_no: `SYN-${id}`, description: null, source_type: 'manual', source_id: null, posted: true, reversed: false, is_reversal: false, activity_kind_id: null })
function deferred<T>() { let resolve!: (v: T) => void, reject!: (e: unknown) => void; const promise = new Promise<T>((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }

function mounted(locale = 'cs', canManage = true) {
 return mount(Panel, { props: { supplier: 5, canManage }, global: { plugins: [createI18n({ legacy: false, locale, messages: { cs, en } })], stubs: { ActionBar, DialogActions: ActionBar, Modal, DimensionReportFilters, RouterLink: RouterLinkStub, DateInput: true, MultiSelectFilter: true } } })
}
type Wrapper = ReturnType<typeof mounted>
async function opened(groups: FundingWorkGroup[] = [group()], over: Partial<FundingWorkDetail> = {}, locale = 'cs', canManage = true): Promise<Wrapper> {
 api.detail.mockImplementation((_s, _p, _id, _page, costs = true) => Promise.resolve(costs ? detail(groups, over) : quick()))
 const w = mounted(locale, canManage); await flushPromises()
 await w.get('[data-source="7"]').trigger('click'); await flushPromises()
 return w
}
async function editing(w: Wrapper) { await w.get('[data-action="edit"]').trigger('click'); await flushPromises() }
const reloaded = async (w: Wrapper) => { await (w.vm as unknown as { reload: () => Promise<void> }).reload(); await flushPromises() }
const click = async (w: Wrapper, action: string) => { await w.get(`[data-action="${action}"]`).trigger('click'); await flushPromises() }

beforeEach(() => {
 vi.resetAllMocks()
 funding.periods.mockResolvedValue([period])
 api.overview.mockResolvedValue({ period, editable: true, totals_batch: 10, sources: [{ ...source, totals: pending, costs_pending: true }] })
 api.totals.mockResolvedValue({ period_id: 11, sources: [{ id: 7, row_version: 4, totals }] })
 api.choices.mockResolvedValue({ providers: [{ id: 21, label: 'Synthetic provider' }], providers_more: false, activities: [], accounts: [], confirmed_sources: [] })
})

describe('Funding source with costs from dimensions (#403)', () => {
 it('preserves hidden conditions until an explicit switch to manual allocation', async () => {
  dimensionState.enabled = false
  try {
   const w = mount(FundingConditionsForm, { props: { accounts: [], modelValue: conditionsForm(source) },
    global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })] } })
   expect(w.emitted('update:modelValue')).toBeUndefined()
   await w.get('[data-action=clear-conditions]').trigger('click')
   const changed = w.emitted('update:modelValue')![0]![0] as ConditionsForm
   expect(conditionsInput(changed)).toEqual(conditionsInput(conditionsForm()))
  } finally { dimensionState.enabled = true }
 })

 it('shows sources at once, fills totals by batches and retries only the failed ones', async () => {
  const sources = Array.from({ length: 24 }, (_, i) => ({ ...source, id: i + 1, totals: pending, costs_pending: true }))
  api.overview.mockResolvedValue({ period, editable: true, totals_batch: 10, sources })
  const first = deferred<unknown>()
  const answer = (ids: number[]) => ({ period_id: 11, sources: ids.map(id => ({ id, row_version: 4, totals })) })
  api.totals.mockImplementationOnce(() => first.promise).mockRejectedValueOnce(new Error('x')).mockImplementation((_s, _p, ids: number[]) => Promise.resolve(answer(ids)))
  const w = mounted(); await flushPromises()
  expect(w.findAll('[data-section="work-sources"] [data-source]')).toHaveLength(24)
  expect(w.get('[data-section="work-progress"]').text()).toContain('Spočítáno 0 z 24')
  expect(w.get('[data-source="1"]').text()).toContain(cs.nonprofitFunding.dim.counting)
  first.resolve(answer([1, 2, 3, 4, 5, 6, 7, 8, 9, 10])); await flushPromises()
  expect(api.totals.mock.calls.map(c => (c[2] as number[]).length)).toEqual([10, 10, 4])
  expect(w.get('[data-section="work-progress"]').text()).toContain('Spočítáno 14 z 24')
  expect(w.get('[data-source="11"]').text()).toContain(cs.nonprofitFunding.dim.totalsFailed)
  expect(w.get('[data-section="work-progress"]').text()).toContain('Nepodařilo se spočítat: 10')
  await click(w, 'retry-totals')
  expect(api.totals.mock.calls[3]![2]).toEqual([11, 12, 13, 14, 15, 16, 17, 18, 19, 20])
  expect(w.find('[data-section="work-progress"]').exists()).toBe(false)
  expect(w.get('[data-source="11"]').text()).toContain('500,00')
 })

 it('reloads the overview once when a source changed during the calculation', async () => {
  api.totals.mockResolvedValue({ period_id: 11, sources: [{ id: 7, row_version: 5, totals }] })
  const w = mounted(); await flushPromises()
  expect([api.overview.mock.calls.length, api.totals.mock.calls.length]).toEqual([2, 1])
  expect(w.get('[data-source="7"]').text()).toContain('500,00')
 })

 it('opens the detail at once, loads costs separately and retries them in place', async () => {
  api.detail.mockResolvedValueOnce(quick()).mockRejectedValueOnce(new Error('x')).mockResolvedValueOnce(detail())
  const w = mounted(); await flushPromises()
  await w.get('[data-source="7"]').trigger('click'); await flushPromises()
  expect(api.detail.mock.calls.map(c => c[4])).toEqual([false, undefined])
  expect(w.get('[data-field="source-conditions"]').text()).toBe('Náklady akce: Synthetic camp · Hrazeno ze zdroje: Synthetic centre')
  expect(w.find('[data-section="costs-error"]').exists()).toBe(true)
  expect(w.find('[data-section="work-error"]').exists()).toBe(false)
  await click(w, 'retry-costs')
  expect(w.find('[data-section="costs-error"]').exists()).toBe(false)
  expect(w.get('[data-section="work-groups"]').text()).toContain('SYN-5')
 })

 it.each(['cs', 'en'])('explains the eligible grant and names the deciding limit (%s)', async locale => {
  const w = await opened([group()], {}, locale)
  expect(w.findAll('[data-limit]').map(l => [l.attributes('data-limit'), l.find('[data-decided]').exists()])).toEqual([['granted', false], ['share', true], ['funded', false]])
  expect(w.get('[data-limit="share"]').text()).toContain('60')
  expect(w.get('[data-total="difference"]').text()).toContain('120')
  expect(w.text()).not.toContain('nonprofitFunding.')
  expect(w.findComponent(RouterLinkStub).props('to')).toEqual({ name: 'purchase-invoice-detail', params: { id: 5 } })
 })

 it('keeps an unfinished result open: no amount to return, the document first, then the manual amount', async () => {
  const reasons = [{ code: 'unresolved_correction' as const, class: 'blokuje', open: true, count: 1, cents: 30000 }, { code: 'later_correction' as const, class: 'upozorneni', open: false, count: 1, cents: -2000 }]
  const w = await opened([group({ unresolved_cents: 30000, reasons: { unresolved_correction: 30000, later_correction: -2000 } })], { totals: { ...totals, dimension: { ...dimension, final: false, return_cents: null, pay_cents: null, reasons } } })
  expect(w.get('[data-section="eligible"]').text()).toContain(cs.nonprofitFunding.dim.eligibleSoFar)
  expect(w.get('[data-total="difference"]').text()).toBe(cs.nonprofitFunding.dim.notFinal)
  expect(w.get('[data-total="review"]').text()).toBe('1')
  const row = w.get('[data-section="work-groups"] tbody tr')
  expect(row.findAll('td:last-child [data-action]').map(b => b.attributes('data-action'))).toEqual(['fix-document', 'manual'])
  expect(row.get('[data-state]').attributes('data-state')).toBe('unresolved')
  expect(row.get('[data-reason="later_correction"]').classes()).toContain('text-neutral-500')
 })

 it('names the overlapping source and opens it', async () => {
  const w = await opened([group({ reasons: { overclaimed: 30000 }, overlap_sources: [{ id: 8, title: 'Synthetic other grant' }] })])
  expect(w.get('[data-reason="overclaimed"]').text()).toContain('300,00')
  await click(w, 'open-overlap')
  expect(api.detail.mock.calls.at(-1)![2]).toBe(8)
 })

 it('goes from a reason to its document on a later page', async () => {
  const reasons = [{ code: 'overclaimed' as const, class: 'blokuje', open: true, count: 1, cents: 1 }], all = { ...totals, dimension: { ...dimension, final: false, return_cents: null, reasons } }
  const scroll = vi.fn(); Element.prototype.scrollIntoView = scroll
  api.detail.mockImplementation((_s, _p, _id, page, costs = true) => Promise.resolve(!costs ? quick() : page === 1 ? detail([group()], { totals: all, groups_more: true }) : detail([group({ key: 'entry:9:3', reasons: { overclaimed: 1 } })], { totals: all, allocations_page: 2 })))
  const w = mounted(); await flushPromises(); await w.get('[data-source="7"]').trigger('click'); await flushPromises()
  await click(w, 'show-reason'); await flushPromises()
  expect(api.detail.mock.calls.at(-1)![3]).toBe(2)
  expect((scroll.mock.contexts[0] as HTMLElement).dataset.group).toBe('entry:9:3')
 })

 it('saves through a preview; decisions are recalculated before the confirmation', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2)] })).mockResolvedValueOnce(preview({ exceptions: [lost(1, { decision: 'remove' }), lost(2, { decision: 'keep' })], preview_hash: 'h2' }))
  await click(w, 'save')
  expect(api.update).not.toHaveBeenCalled()
  expect(api.preview.mock.calls[0]![2]).toMatchObject({ source_id: 7, expected_version: 4, max_share_percent: '60', conditions: source.conditions, activity_kind_ids: [], review_exceptions: [] })
  expect(w.get('[data-section="undecided"]').text()).toContain('2')
  await w.get('[data-exception="1"] [data-decision="remove"]').trigger('change')
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  await w.get('[data-exception="2"] [data-decision="keep"]').trigger('change'); await flushPromises()
  expect(api.preview).toHaveBeenCalledTimes(2)
  api.update.mockResolvedValue(quick())
  await click(w, 'save')
  expect(api.update.mock.calls[0]![3]).toMatchObject({ expected_version: 4, preview_hash: 'h2', review_exceptions: [{ exception_id: 1, decision: 'remove' }, { exception_id: 2, decision: 'keep' }] })
  expect(w.find('[role="dialog"]').exists()).toBe(false)
 })

 it('recalculates a changed preview and keeps the decisions of unchanged rows', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2)] })).mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2)] })).mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2, { before_cents: 800 })] }))
  await click(w, 'save'); await click(w, 'remove-all')
  api.update.mockRejectedValue(failure('funding_work_version_conflict'))
  await click(w, 'save')
  expect(w.get('[data-section="preview-notice"]').text()).toBe(cs.nonprofitFunding.dim.previewChanged)
  expect(w.get('[data-section="undecided"]').text()).toContain('1')
  expect((w.get('[data-exception="1"] [data-decision="remove"]').element as HTMLInputElement).checked).toBe(true)
  expect((w.get('[data-exception="2"] [data-decision="remove"]').element as HTMLInputElement).checked).toBe(false)
 })

 it('closes the form when somebody else saved the source', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockRejectedValue(failure('funding_work_version_conflict'))
  await click(w, 'save')
  expect(w.find('[role="dialog"]').exists()).toBe(false)
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
 })

 it('a preview left by going back does not reopen and the blocked amount cannot be kept', async () => {
  const w = await opened(); await editing(w)
  const late = deferred<FundingWorkPreview>(); api.preview.mockReturnValueOnce(late.promise)
  await click(w, 'save')
  expect(w.find('[data-section="preview-loading"]').exists()).toBe(true)
  await click(w, 'back-to-form'); late.resolve(preview()); await flushPromises()
  expect(w.find('[data-section="change-preview"]').exists()).toBe(false)
  api.preview.mockResolvedValue(preview({ after: { ...totals, dimension: undefined }, exceptions: [lost(1, { keep_blocked: 'no_line' }), lost(2, { keep_blocked: null })] }))
  await click(w, 'save')
  expect(w.get('[data-exception="1"] [data-decision="keep"]').attributes('disabled')).toBeDefined()
  expect(w.get('[data-exception="1"] [data-field="blocked"]').text()).toBe(cs.nonprofitFunding.dim.blocked_no_line)
  await click(w, 'keep-all')
  expect(w.get('[data-section="undecided"]').text()).toContain('1')
 })

 it('turning the conditions off goes through the preview too; a new source without them saves directly', async () => {
  const w = await opened(); await editing(w)
  w.findAllComponents({ name: 'DimensionReportFilters' })[0]!.vm.$emit('update:valueIds', []); await flushPromises()
  api.preview.mockResolvedValue(preview())
  await click(w, 'save')
  expect(api.preview.mock.calls[0]![2]).toMatchObject({ conditions: { action: [], funded: [] }, max_share_percent: null, action_account_prefixes: [] })
 })

 it('manual amount: zero needs a reason, an unresolved correction needs project costs, the limit comes from the server', async () => {
  const w = await opened([group({ unresolved_cents: 30000, reasons: { unresolved_correction: 30000 } })])
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  const save = () => w.get('[data-action="save"]').attributes('disabled')
  expect(w.get('[data-section="manual-unresolved"]').text()).toContain('300,00')
  expect(save()).toBeDefined()
  await w.get('[data-field="amount"]').setValue('0'); await w.get('[data-field="action-amount"]').setValue('0')
  expect(w.find('[data-section="manual-zero"]').exists()).toBe(true)
  expect(save()).toBeDefined()
  await w.get('[data-field="manual-reason"]').setValue('Synthetic reason')
  expect(save()).toBeUndefined()
  api.saveManual.mockRejectedValueOnce(failure('funding_work_capacity_exceeded', { capacity_cents: 70000 })).mockResolvedValueOnce(quick())
  await click(w, 'save')
  expect(api.saveManual.mock.calls[0]![3]).toEqual({ document_key: 'purchase_invoice:5', account_id: 3, amount_cents: 0, action_cents: 0, unresolved_cents: 30000, seen_net_cents: 50000, seen_claimed_cents: 50000, seen_action_cents: 80000, reason: 'Synthetic reason', expected_version: null })
  expect(w.get('[data-field="manual-max"]').text()).toContain('700,00')
  await click(w, 'save')
  expect(w.find('[role="dialog"]').exists()).toBe(false)
 })

 it('leaves the amount to the user when even the whole cost would lower what the source pays', async () => {
  const w = await opened([group({ claimed_cents: 90000, net_cents: 60000, unresolved_cents: 30000, reasons: { unresolved_correction: 30000 } })])
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  expect((w.get('[data-field="amount"]').element as HTMLInputElement).value).toBe('')
  expect(w.get('[data-field="manual-max"]').text()).toContain('600,00')
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
 })

 it('leaves the amount of an offered line to the user and takes the current state from a conflict', async () => {
  const w = await opened([])
  const manual = { net_cents: 150000, dimension_cents: 100000, claimed_cents: 100000, action_cents: 100000, available_cents: 150000, unresolved_cents: 200, exception: null }
  api.costCandidates.mockResolvedValue({ rows: [{ ...line(99), amount_cents: 50000, capacity_cents: 50000, manual }], more: false, next: null, searched_to: null })
  await click(w, 'add-costs'); await click(w, 'pick-line')
  expect((w.get('[data-field="amount"]').element as HTMLInputElement).value).toBe('')
  await w.get('[data-field="amount"]').setValue('1500')
  expect(w.get('[data-fact="claimedSoFar"] dd').text()).toContain('1\u00a0000,00')
  await w.get('[data-field="action-amount"]').setValue('1500')
  api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0, current: { ...manual, unresolved_cents: 0, exception: { id: 3, amount_cents: 100000, action_cents: null, unresolved_cents: 0, reason: null, row_version: 5 } } })).mockResolvedValueOnce(quick())
  await click(w, 'save')
  expect(api.saveManual.mock.calls[0]![3]).toMatchObject({ line_id: 99, unresolved_cents: 200, expected_version: null })
  await w.get('[data-field="amount"]').setValue('1500'); await click(w, 'save')
  expect(api.saveManual.mock.calls[1]![3]).toMatchObject({ amount_cents: 150000, unresolved_cents: 0, expected_version: 5 })
 })

 it('a conflict shows its message at once and a later answer does not bring it back after a successful save', async () => {
  const w = await opened()
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  const late = deferred<FundingWorkDetail>()
  api.detail.mockReturnValueOnce(late.promise).mockResolvedValue(detail())
  api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0, current: { net_cents: 45000, dimension_cents: 40000, claimed_cents: 40000, action_cents: 40000, available_cents: 45000, unresolved_cents: 0, exception: null } })).mockResolvedValueOnce(detail())
  await w.get('[data-field="amount"]').setValue('400'); await click(w, 'save')
  expect(w.get('[data-section="dialog-error"]').text()).toBe(cs.nonprofitFunding.dim.documentChanged)
  await click(w, 'save')
  late.resolve(detail()); await flushPromises()
  expect(w.find('[role="dialog"]').exists()).toBe(false)
  expect(w.find('[data-section="work-error"]').exists()).toBe(false)
 })

 it('says why project costs below the paid amount cannot be saved', async () => {
  const w = await opened()
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  await w.get('[data-field="amount"]').setValue('400'); await w.get('[data-field="action-amount"]').setValue('300')
  expect(w.get('[data-field="action-error"]').text()).toBe(cs.nonprofitFunding.dim.actionTooLow)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
 })

 it('refreshes the preview when decisions no longer apply, but not when one of them cannot be carried out', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2)] }))
   .mockRejectedValueOnce(failure('funding_work_review_exceptions')).mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2, { before_cents: 800 })] }))
  await click(w, 'save'); await click(w, 'remove-all')
  expect(api.preview).toHaveBeenCalledTimes(3)
  expect(api.preview.mock.calls[2]![2].review_exceptions).toEqual([])
  expect(w.get('[data-section="preview-notice"]').text()).toBe(cs.nonprofitFunding.dim.previewChanged)
  expect((w.get('[data-exception="1"] [data-decision="remove"]').element as HTMLInputElement).checked).toBe(true)
  expect(w.get('[data-section="undecided"]').text()).toContain('1')
  api.preview.mockRejectedValueOnce(failure('funding_work_review_links', { document_key: 'purchase_invoice:5' }))
  await w.get('[data-exception="2"] [data-decision="remove"]').trigger('change'); await flushPromises()
  expect(api.preview).toHaveBeenCalledTimes(4)
  expect(w.find('[data-section="preview-notice"]').exists()).toBe(false)
  expect(w.get('[data-section="dialog-error"]').text()).toBe('Synthetic funding_work_review_links')
 })

 it('locks the choices while the preview is refreshed and returns them when the refresh fails', async () => {
  const w = await opened(); await editing(w)
  const late = deferred<FundingWorkPreview>()
  api.preview.mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2)] })).mockRejectedValueOnce(failure('funding_work_review_exceptions')).mockReturnValueOnce(late.promise)
  await click(w, 'save'); await click(w, 'remove-all')
  const locked = () => w.get('[data-section="source-preview"] > fieldset').attributes('disabled')
  expect(locked()).toBeDefined()
  late.reject(failure('funding_work_busy')); await flushPromises()
  expect(locked()).toBeUndefined()
  expect(w.find('[data-section="undecided"]').exists()).toBe(false)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  api.preview.mockResolvedValueOnce(preview({ exceptions: [lost(1), lost(2)], preview_hash: 'h2' }))
  await click(w, 'retry-preview')
  expect(api.preview.mock.calls.at(-1)![2].review_exceptions).toHaveLength(2)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeUndefined()
 })

 it('keeps the choices locked for the second calculation and a refresh left open does not lock the next preview', async () => {
  const w = await opened(); await editing(w)
  const second = deferred<FundingWorkPreview>(), rows = { exceptions: [lost(1)] }
  api.preview.mockResolvedValueOnce(preview(rows)).mockRejectedValueOnce(failure('funding_work_review_exceptions')).mockResolvedValueOnce(preview(rows)).mockReturnValueOnce(second.promise)
  await click(w, 'save'); await w.get('[data-exception="1"] [data-decision="remove"]').trigger('change'); await flushPromises()
  const locked = () => w.get('[data-section="source-preview"] > fieldset').attributes('disabled')
  expect(api.preview).toHaveBeenCalledTimes(4)
  expect(locked()).toBeDefined()
  await click(w, 'back-to-form')
  api.preview.mockResolvedValueOnce(preview(rows))
  await click(w, 'save')
  expect(locked()).toBeUndefined()
  second.reject(failure('funding_work_version_conflict')); await flushPromises()
  expect(w.find('[data-section="change-preview"]').exists()).toBe(true)
  expect(w.find('[data-section="dialog-error"]').exists()).toBe(false)
 })

 it.each([2, 4])('closes the form when a later calculation finds another saved version (calculation %i)', async at => {
  const w = await opened(); await editing(w)
  api.preview.mockResolvedValue(preview({ exceptions: [lost(1)] })).mockResolvedValueOnce(preview({ exceptions: [lost(1)] }))
  if (at === 4) api.preview.mockRejectedValueOnce(failure('funding_work_review_exceptions')).mockResolvedValueOnce(preview({ exceptions: [lost(1)] }))
  api.preview.mockRejectedValueOnce(failure('funding_work_version_conflict'))
  await click(w, 'save'); await w.get('[data-exception="1"] [data-decision="remove"]').trigger('change'); await flushPromises()
  expect(api.preview).toHaveBeenCalledTimes(at)
  expect(w.find('[role="dialog"]').exists()).toBe(false)
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
 })

 it('names the link whose amount cannot be kept', async () => {
  const w = await opened(); await editing(w)
  const link = (id: number) => ({ allocation_id: id, document_key: `purchase_invoice:${id}`, account_id: 3, account_code: '518', document_no: `SYN-${id}`, date: '2026-05-01', amount_cents: 100, review_reason: 'account', decision: null, linked_cents: 100, dimension_cents: 0, outcome: 'undecided' as const })
  api.preview.mockResolvedValueOnce(preview({ links: [link(5), link(6)] })).mockRejectedValueOnce(failure('funding_work_review_links', { document_key: 'purchase_invoice:6', account_id: 3 }))
  await click(w, 'save')
  for (const id of [5, 6]) await w.get(`[data-link="${id}"] [data-decision="keep"]`).trigger('change')
  await flushPromises()
  expect(w.find('[data-link="5"] [data-field="link-blocked"]').exists()).toBe(false)
  expect(w.get('[data-link="6"] [data-field="link-blocked"]').text()).toBe('Synthetic funding_work_review_links')
 })

 it('the limit of the manual amount never replaces the cost of the document', async () => {
  const w = await opened([group({ net_cents: 100000 })])
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  api.saveManual.mockRejectedValueOnce(failure('funding_work_capacity_exceeded', { capacity_cents: 30000 }))
  await w.get('[data-field="amount"]').setValue('500'); await w.get('[data-field="action-amount"]').setValue('500'); await click(w, 'save')
  expect(w.get('[data-field="manual-max"]').text()).toContain('300,00')
  expect(w.get('[data-fact="net"]').text()).toContain('1\u00a0000,00')
  const other = await opened([group({ net_cents: -30000, claimed_cents: 50000 })])
  await other.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  expect(other.get('[data-fact="net"]').text()).toMatch(/[-−]300,00/)
 })

 it('after a conflict shows what changed next to the previous amount', async () => {
  const w = await opened([group({ net_cents: 200000, dimension_cents: 100000, claimed_cents: 100000, action_cents: 100000 })])
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0, current: { net_cents: 200000, dimension_cents: 100000, claimed_cents: 100000, action_cents: 180000, available_cents: 200000, unresolved_cents: 0, exception: null } })).mockResolvedValueOnce(quick())
  await w.get('[data-field="amount"]').setValue('1500'); await w.get('[data-field="action-amount"]').setValue('1500'); await click(w, 'save')
  expect(w.findAll('[data-field="fact-before"]')).toHaveLength(1)
  expect(w.get('[data-fact="actionSoFar"]').text()).toMatch(/1\u00a0800,00[\s\S]*Dřív 1\u00a0000,00/)
  expect((w.get('[data-field="amount"]').element as HTMLInputElement).value).toBe('1500')
  await click(w, 'save')
  expect(api.saveManual.mock.calls[1]![3]).toMatchObject({ seen_claimed_cents: 100000, seen_action_cents: 180000 })
 })

 it('a message about a stale manual amount does not follow the user to another place', async () => {
  const w = await opened([group({ exception: { id: 3, amount_cents: 50000, action_cents: null, unresolved_cents: 0, reason: null, row_version: 2 } })])
  await w.get('[data-section="work-groups"] [data-action="remove-manual"]').trigger('click')
  await w.get('[data-field="reason"]').setValue('Synthetic')
  const late = deferred<FundingWorkDetail>()
  api.removeManual.mockRejectedValueOnce(failure('funding_work_version_conflict')); api.detail.mockReturnValueOnce(late.promise)
  await click(w, 'save'); await w.setProps({ supplier: 6 }); await flushPromises()
  late.resolve(quick()); await flushPromises()
  expect(w.find('[data-section="work-error"]').exists()).toBe(false)
 })

 it('the form and the cancellation keep the version they were opened with', async () => {
  const newer = detail([group()], { source: { ...source, row_version: 5, budget_cents: 8000000 } })
  for (const action of ['edit', 'cancel-source']) {
   vi.clearAllMocks()
   const late = deferred<FundingWorkDetail>()
   api.detail.mockResolvedValueOnce(quick()).mockReturnValueOnce(late.promise)
   const w = mounted(); await flushPromises()
   await w.get('[data-source="7"]').trigger('click'); await flushPromises()
   await click(w, action)
   late.resolve(newer); await flushPromises()
   api.preview.mockResolvedValue(preview()); api.update.mockResolvedValue(quick()); api.cancel.mockResolvedValue(quick())
   if (action === 'edit') {
    await click(w, 'save'); await click(w, 'save')
    expect([api.preview.mock.calls[0]![2].expected_version, api.update.mock.calls[0]![3].expected_version]).toEqual([4, 4])
   } else {
    await w.get('[data-field="reason"]').setValue('Synthetic'); await click(w, 'save')
    expect(api.cancel.mock.calls[0]!.slice(2, 4)).toEqual([7, 4])
   }
   w.unmount()
  }
 })

 it('shows a changed unresolved amount and a changed saved reason, also after another conflict', async () => {
  const saved = { id: 3, amount_cents: 50000, action_cents: null, unresolved_cents: 20000, reason: 'Synthetic first', row_version: 2 }
  const g = group({ unresolved_cents: 20000, exception: saved }), w = await opened([g])
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  const now = (unresolved: number, reason: string, row_version: number) => failure('funding_work_version_conflict', { unresolved_cents: unresolved, current: { net_cents: g.net_cents, dimension_cents: g.dimension_cents, claimed_cents: g.claimed_cents, action_cents: g.action_cents, available_cents: 100000, unresolved_cents: unresolved, exception: { ...saved, reason, row_version } } })
  api.saveManual.mockRejectedValueOnce(now(30000, 'Synthetic first', 3)).mockRejectedValueOnce(now(0, 'Synthetic second', 4))
  await w.get('[data-field="action-amount"]').setValue('900')
  await click(w, 'save')
  expect(w.findAll('[data-field="fact-before"]')).toHaveLength(1)
  expect(w.get('[data-fact="unresolvedSoFar"]').text()).toMatch(/300,00[\s\S]*Dřív 200,00/)
  expect(w.find('[data-field="other-reason"]').exists()).toBe(false)
  await click(w, 'save')
  expect(w.get('[data-fact="unresolvedSoFar"]').text()).toMatch(/0,00[\s\S]*Dřív 200,00/)
  expect(w.get('[data-field="other-reason"]').text()).toContain('Synthetic second')
 })

 it('an abandoned preview does not close another window', async () => {
  const w = await opened(); await editing(w)
  const late = deferred<FundingWorkPreview>(); api.preview.mockReturnValueOnce(late.promise)
  await click(w, 'save'); w.getComponent(Modal).vm.$emit('close'); await flushPromises()
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  await w.get('[data-field="amount"]').setValue('400')
  api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0 }))
  await click(w, 'save')
  late.resolve(preview()); await flushPromises()
  expect((w.get('[data-field="amount"]').element as HTMLInputElement).value).toBe('400')
 })

 it('a refused preview cannot be confirmed when its refresh fails', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockResolvedValueOnce(preview()).mockRejectedValueOnce(failure('funding_work_busy'))
  api.update.mockRejectedValueOnce(failure('funding_work_version_conflict'))
  await click(w, 'save'); await click(w, 'save')
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  expect(w.find('[data-action="retry-preview"]').exists()).toBe(true)
 })

 const other = { before_cents: 800 }, otherAction = { action_before_cents: 800 }
 it.each([
  ['saving failed, then repeated', ['ok', 'changed'], 'funding_work_busy', other],
  ['saving was refused and the refresh failed', ['ok', 'busy', 'changed'], 'funding_work_version_conflict', other],
  ['the second calculation of the refresh failed', ['ok', 'ok', 'busy', 'changed'], 'funding_work_version_conflict', other],
  ['only project costs changed', ['ok', 'changed'], 'funding_work_busy', otherAction],
  ['the first decision met other amounts', ['changed'], null, other],
  ['the amount after the change differs', ['changed'], null, { after_cents: 500 }],
  ['project costs after the change differ', ['changed'], null, { action_after_cents: 500 }],
  ['somebody changed the reason', ['changed'], null, { reason: 'Synthetic other' }],
 ] as const)('a decision made for other amounts is not kept: %s', async (_name, answers, refused, change) => {
  const w = await opened(); await editing(w)
  const rows = { exceptions: [lost(1), lost(2)] }, changed = { exceptions: [lost(1), lost(2, change)] }
  api.preview.mockResolvedValueOnce(preview(rows))
  for (const a of answers) if (a === 'busy') api.preview.mockRejectedValueOnce(failure('funding_work_busy')); else api.preview.mockResolvedValueOnce(preview(a === 'ok' ? rows : changed))
  api.preview.mockResolvedValue(preview(changed))
  await click(w, 'save'); await click(w, 'remove-all')
  if (refused) { api.update.mockRejectedValueOnce(failure(refused)); await click(w, 'save'); await click(w, 'retry-preview') }
  const checked = (id: number) => (w.get(`[data-exception="${id}"] [data-decision="remove"]`).element as HTMLInputElement).checked
  expect([checked(1), checked(2)]).toEqual([true, false])
  expect(w.get('[data-section="preview-notice"]').text()).toBe(cs.nonprofitFunding.dim.previewChanged)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  await w.get('[data-exception="2"] [data-decision="remove"]').trigger('change'); await flushPromises()
  expect(w.find('[data-section="preview-notice"]').exists()).toBe(false)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeUndefined()
 })

 it('with conditions switched off the amount after the change follows the decision', async () => {
  const w = await opened(); await editing(w)
  const off = { after: { ...totals, dimension: undefined } }
  api.preview.mockResolvedValueOnce(preview({ ...off, exceptions: [lost(1)] })).mockResolvedValue(preview({ ...off, exceptions: [lost(1, { after_cents: 0, action_after_cents: 0 })] }))
  await click(w, 'save'); await w.get('[data-exception="1"] [data-decision="remove"]').trigger('change'); await flushPromises()
  expect(w.find('[data-section="preview-notice"]').exists()).toBe(false)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeUndefined()
 })

 it.each([[100, 'funding_work_version_conflict'], [60, 'funding_work_busy']])('a repeated calculation after a refused confirmation says the data changed (%i, %s)', async (dimension_cents, code) => {
  const w = await opened(); await editing(w)
  const link = (cents: number) => ({ allocation_id: 5, document_key: 'purchase_invoice:5', account_id: 3, account_code: '518', document_no: 'SYN-5', date: '2026-05-01', amount_cents: 100, review_reason: null, decision: null, linked_cents: 100, dimension_cents: cents, outcome: 'matches' as const })
  api.preview.mockResolvedValueOnce(preview({ links: [link(100)] })); api.update.mockRejectedValueOnce(failure(code))
  await click(w, 'save')
  if (code === 'funding_work_version_conflict') api.preview.mockRejectedValueOnce(failure('funding_work_busy'))
  api.preview.mockResolvedValue(preview({ links: [link(dimension_cents)] }))
  await click(w, 'save'); await click(w, 'retry-preview')
  expect(w.get('[data-section="preview-notice"]').text()).toBe(cs.nonprofitFunding.dim.previewChanged)
 })

 it('costs interrupted by a failed load can be counted again', async () => {
  const w = await opened([group()]), never = new Promise<FundingWorkDetail>(() => {})
  api.detail.mockResolvedValueOnce(quick()).mockReturnValueOnce(never); await reloaded(w)
  await editing(w)
  api.preview.mockRejectedValue(failure('funding_work_version_conflict')); api.detail.mockReset(); api.detail.mockRejectedValueOnce(failure('synthetic_network')).mockResolvedValue(detail())
  await click(w, 'save')
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.staleNotLoaded)
  await click(w, 'retry-costs')
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
  expect(w.find('[data-section="costs-error"]').exists()).toBe(false)
 })

 it('a comparison loaded again after a failed load also confirms the current state', async () => {
  const w = await opened([group()]), never = new Promise<FundingWorkDetail>(() => {})
  api.detail.mockResolvedValueOnce(detail([group()], { assessed_pending: true })).mockReturnValueOnce(never); await reloaded(w)
  await editing(w)
  api.preview.mockRejectedValue(failure('funding_work_version_conflict')); api.detail.mockReset(); api.detail.mockRejectedValueOnce(failure('synthetic_network')).mockResolvedValue(detail())
  await click(w, 'save')
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.staleNotLoaded)
  await click(w, 'retry-assessed')
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
 })

 it('an overtaken load does not report running costs as failed', async () => {
  const w = mounted(); await flushPromises()
  const late = deferred<FundingWorkDetail>()
  api.detail.mockReturnValueOnce(late.promise).mockResolvedValueOnce(quick()).mockReturnValueOnce(new Promise<FundingWorkDetail>(() => {}))
  await w.get('[data-source="7"]').trigger('click')
  await reloaded(w)
  expect(api.detail).toHaveBeenCalledTimes(3)
  late.resolve(quick()); await flushPromises()
  expect(w.find('[data-section="costs-error"]').exists()).toBe(false)
 })

 it('the notice survives a failed second calculation and ends with a new preview', async () => {
  const w = await opened(); await editing(w)
  const rows = preview({ exceptions: [lost(1)] }), busy = failure('funding_work_busy')
  api.preview.mockResolvedValue(rows); await click(w, 'save')
  await w.get('[data-exception="1"] [data-decision="remove"]').trigger('change'); await flushPromises()
  api.update.mockRejectedValue(failure('funding_work_version_conflict'))
  api.preview.mockResolvedValueOnce(rows).mockRejectedValueOnce(busy)
  await click(w, 'save'); await click(w, 'retry-preview')
  expect(w.get('[data-section="preview-notice"]').text()).toBe(cs.nonprofitFunding.dim.previewChanged)
  api.preview.mockRejectedValueOnce(busy)
  await click(w, 'save'); await click(w, 'back-to-form'); await click(w, 'save')
  expect(w.find('[data-section="change-preview"]').exists()).toBe(true)
  expect(w.find('[data-section="preview-notice"]').exists()).toBe(false)
 })

 it('a decision about a link does not survive a change of its document', async () => {
  const w = await opened(); await editing(w)
  const link = (id: number, date = '2026-05-01') => ({ allocation_id: id, document_key: `purchase_invoice:${id}`, account_id: 3, account_code: '518', document_no: `SYN-${id}`, date, amount_cents: 100, review_reason: 'account', decision: null, linked_cents: 100, dimension_cents: 0, outcome: 'undecided' as const })
  api.preview.mockResolvedValueOnce(preview({ links: [link(5), link(6)] })).mockResolvedValue(preview({ links: [link(5, '2026-06-01'), link(6)] }))
  await click(w, 'save')
  for (const id of [5, 6]) await w.get(`[data-link="${id}"] [data-decision="keep"]`).trigger('change')
  await flushPromises()
  expect([5, 6].map(id => (w.get(`[data-link="${id}"] [data-decision="keep"]`).element as HTMLInputElement).checked)).toEqual([false, true])
  expect(w.find('[data-section="preview-notice"]').exists()).toBe(true)
 })

 it('loading another page of documents corrects the message about a failed load', async () => {
  const w = await opened([group()], { groups_more: true }); await editing(w)
  api.preview.mockRejectedValue(failure('funding_work_version_conflict')); api.detail.mockRejectedValueOnce(failure('synthetic_network'))
  await click(w, 'save'); await click(w, 'allocations-next')
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
 })

 it.each(['back', 'source', 'company', 'period', 'window'])('the message about a change by somebody else ends with the next step (%s)', async step => {
  const w = await opened([group({ reasons: { overclaimed: 1 }, overlap_sources: [{ id: 8, title: 'Synthetic other grant' }] })])
  if (step === 'window') {
   await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
   await w.get('[data-field="amount"]').setValue('400')
   api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0 })); confirmDiscard.mockResolvedValueOnce(true)
   await click(w, 'save')
   expect(w.find('[data-section="dialog-error"]').exists()).toBe(true)
   await click(w, 'close')
  } else {
   await editing(w)
   api.preview.mockRejectedValueOnce(failure('funding_work_version_conflict')); await click(w, 'save')
   expect(w.find('[data-section="work-error"]').exists()).toBe(true)
   if (step === 'back') await click(w, 'back')
   if (step === 'source') await click(w, 'open-overlap')
   if (step === 'company') await w.setProps({ supplier: 6 })
   if (step === 'period') { funding.periods.mockResolvedValue([{ ...period, id: 12 }]); await reloaded(w) }
  }
  await flushPromises()
  expect(w.find('[data-section="work-error"]').exists()).toBe(false)
 })

 it('a failed load after a change by somebody else is corrected by the next one and never hides the message', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockRejectedValue(failure('funding_work_version_conflict')); api.detail.mockRejectedValueOnce(failure('synthetic_network'))
  await click(w, 'save')
  const text = () => w.get('[data-section="work-error"]').text()
  expect(text()).toBe(cs.nonprofitFunding.work.staleNotLoaded)
  await reloaded(w)
  expect(text()).toBe(cs.nonprofitFunding.work.stale)
  api.detail.mockRejectedValueOnce(failure('synthetic_network')); await reloaded(w)
  expect(text()).toBe(`${cs.nonprofitFunding.work.stale} Synthetic synthetic_network`)
 })

 it('a refused load is made up after a conflict closed the window, never after a successful save', async () => {
  const w = await opened(), periods = () => funding.periods.mock.calls.length
  api.preview.mockResolvedValue(preview())
  for (const conflict of [true, false]) {
   await editing(w); await click(w, 'save')
   const late = deferred<FundingWorkDetail>(), before = periods(); api.cancel.mockReset()
   api.update.mockReturnValueOnce(late.promise)
   if (conflict) { await click(w, 'back-to-form'); await click(w, 'close'); await click(w, 'cancel-source'); await w.get('[data-field="reason"]').setValue('Synthetic'); api.cancel.mockReturnValueOnce(late.promise) }
   await click(w, 'save'); await reloaded(w)
   expect(periods()).toBe(before)
   if (conflict) late.reject(failure('funding_work_version_conflict'))
   else late.resolve(quick())
   await flushPromises()
   expect(periods()).toBe(before + (conflict ? 1 : 0))
   if (conflict) { api.update.mockReset(); continue }
   await editing(w); await click(w, 'close')
   expect(periods()).toBe(before)
  }
 })

 it('a source changed during the calculation is loaded again after an unsuccessful save', async () => {
  const batch = deferred<unknown>(), late = deferred<FundingWorkDetail>()
  api.totals.mockReturnValueOnce(batch.promise); api.create.mockReturnValueOnce(late.promise)
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  await click(w, 'save')
  batch.resolve({ period_id: 11, sources: [{ id: 7, row_version: 5, totals }] }); await flushPromises()
  late.reject(failure('synthetic_refused')); await flushPromises()
  expect(api.overview).toHaveBeenCalledTimes(1)
  confirmDiscard.mockResolvedValueOnce(true); await click(w, 'close')
  expect(api.overview).toHaveBeenCalledTimes(2)
 })

 it('a new save removes the earlier success and locks the actions of rows', async () => {
  const income = { id: 70, line_id: 71, entry_id: 72, entry_date: '2026-03-01', document_no: 'SYN-70', account_id: 4, account_code: '691', account_name: 'Grants', amount_cents: 100, state: 'ok', row_version: 1, review_reason: null, relink_candidates: [] } as unknown as FundingWorkDetail['incomes'][number]
  const own = { source: { ...source, conditions: { action: [], funded: [] } }, totals: { ...totals, dimension: undefined }, incomes: [income], allocations: [{ ...income, id: 80, line_amount_cents: 100, note: null } as FundingWorkDetail['allocations'][number]] }
  const w = await opened([], own)
  const remove = () => w.get('[data-action="remove-income"]')
  const states = () => w.findAll('button').filter(b => b.text() === cs.nonprofitFunding.work.remove).map(b => b.attributes('disabled') !== undefined)
  await remove().trigger('click'); await w.get('[data-field="reason"]').setValue('Synthetic')
  api.removeIncome.mockResolvedValueOnce(detail([], own)); await click(w, 'save')
  expect(w.find('[data-section="work-notice"]').exists()).toBe(true)
  await remove().trigger('click'); await w.get('[data-field="reason"]').setValue('Synthetic')
  expect(w.find('[data-section="work-notice"]').exists()).toBe(false)
  const late = deferred<FundingWorkDetail>()
  api.removeIncome.mockRejectedValueOnce(failure('funding_work_version_conflict')); api.detail.mockReturnValueOnce(late.promise)
  await click(w, 'save')
  expect(w.find('[data-section="work-notice"]').exists()).toBe(false)
  expect(states()).toEqual([true, true, true, true])
  late.resolve(detail([], own)); await flushPromises()
  expect(states()).toEqual([false, false, false, false])
 })

 it('does not claim the current state was loaded when loading it failed', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockRejectedValue(failure('funding_work_version_conflict')); api.detail.mockRejectedValueOnce(failure('synthetic_network'))
  await click(w, 'save')
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.staleNotLoaded)
 })

 it('a preview can be confirmed only after the last calculation succeeded', async () => {
  const w = await opened(); await editing(w)
  const blocked = () => [w.get('[data-action="save"]').attributes('disabled') !== undefined, w.find('[data-action="retry-preview"]').exists()]
  api.preview.mockResolvedValue(preview({ exceptions: [lost(1)] }))
  await click(w, 'save')
  const choose = async (d: string) => { await w.get(`[data-exception="1"] [data-decision="${d}"]`).trigger('change'); await flushPromises() }
  await choose('remove')
  expect(blocked()).toEqual([false, false])
  api.preview.mockRejectedValueOnce(failure('funding_work_review_links', { document_key: 'purchase_invoice:1' })).mockRejectedValueOnce(failure('funding_work_busy'))
  await choose('keep'); await choose('remove')
  expect(blocked()).toEqual([true, true])
  await click(w, 'retry-preview')
  expect(blocked()).toEqual([false, false])
  api.update.mockRejectedValueOnce(failure('funding_work_capacity_exceeded'))
  await click(w, 'save')
  expect(blocked()).toEqual([true, true])
 })

 it('a new source whose saving failed is calculated again; choices are locked while saving', async () => {
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  w.findAllComponents({ name: 'DimensionReportFilters' })[0]!.vm.$emit('update:valueIds', [31]); await flushPromises()
  api.preview.mockResolvedValue(preview({ before: null })); await click(w, 'save')
  const late = deferred<FundingWorkDetail>(); api.create.mockReturnValueOnce(late.promise)
  await click(w, 'save')
  expect(w.get('[data-section="source-preview"] > fieldset').attributes('disabled')).toBeDefined()
  late.reject(failure('funding_work_busy')); await flushPromises()
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  await click(w, 'retry-preview')
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeUndefined()
 })

 it('returning to the page does not take away the message about a change by somebody else', async () => {
  const w = await opened(); await editing(w)
  const late = deferred<FundingWorkDetail>()
  api.preview.mockRejectedValue(failure('funding_work_version_conflict')); api.detail.mockReturnValueOnce(late.promise)
  await click(w, 'save')
  await reloaded(w); await flushPromises()
  late.resolve(quick()); await flushPromises()
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
  // Ani návrat až po načtení; zprávu zavře teprve další krok uživatele.
  await reloaded(w); await flushPromises()
  expect(w.get('[data-section="work-error"]').text()).toBe(cs.nonprofitFunding.work.stale)
  await editing(w)
  expect(w.find('[data-section="dialog-error"]').exists()).toBe(false)
 })

 it('a changed manual amount keeps its message when the user returns to the page', async () => {
  const w = await opened()
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  await w.get('[data-field="amount"]').setValue('400')
  api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0 }))
  await click(w, 'save')
  await reloaded(w); await flushPromises()
  expect(w.get('[data-section="dialog-error"]').text()).toBe(cs.nonprofitFunding.dim.documentChanged)
 })

 it('data refused while saving are loaded after the unsuccessful window is closed', async () => {
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  const late = deferred<FundingWorkDetail>(); api.create.mockReturnValueOnce(late.promise)
  await click(w, 'save')
  await reloaded(w)
  late.reject(failure('synthetic_refused')); await flushPromises()
  expect(w.get('[data-section="dialog-error"]').text()).toBe('Synthetic synthetic_refused')
  expect(api.overview).toHaveBeenCalledTimes(1)
  confirmDiscard.mockResolvedValueOnce(true); await click(w, 'close')
  expect(api.overview).toHaveBeenCalledTimes(2)
 })

 it('repeats a lost save of a new source under the same identifier and a new form gets another one', async () => {
  const w = mounted(); await flushPromises()
  const fill = async () => { await click(w, 'new'); await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600') }
  const key = (call: number) => (api.create.mock.calls[call]![2] as { idempotency_key: string }).idempotency_key
  await fill()
  api.detail.mockResolvedValue(detail())
  api.create.mockRejectedValueOnce(new Error('Network Error')).mockResolvedValue(quick())
  await click(w, 'save'); await click(w, 'save')
  expect(key(0)).toMatch(/^[0-9a-f-]{36}$/)
  expect(key(1)).toBe(key(0))
  expect(w.find('[role="dialog"]').exists()).toBe(false)
  await click(w, 'back'); await fill()
  await click(w, 'save')
  expect(key(2)).not.toBe(key(0))
 })

 it('creates a source on plain HTTP, where crypto.randomUUID does not exist', async () => {
  const uuid = Object.getOwnPropertyDescriptor(crypto, 'randomUUID')
  Object.defineProperty(crypto, 'randomUUID', { value: undefined, configurable: true })
  try {
   const w = mounted(); await flushPromises(); await click(w, 'new')
   await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
   await click(w, 'save')
   expect(api.create.mock.calls[0]![2]).toMatchObject({ idempotency_key: expect.stringMatching(/^[0-9a-f]{32}$/) })
  } finally {
   if (uuid) Object.defineProperty(crypto, 'randomUUID', uuid)
   else Reflect.deleteProperty(crypto, 'randomUUID')
  }
 })

 it('a new source from dimensions whose answer was lost is confirmed again without another calculation', async () => {
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  w.findAllComponents({ name: 'DimensionReportFilters' })[0]!.vm.$emit('update:valueIds', [31]); await flushPromises()
  api.preview.mockResolvedValue(preview({ before: null })); await click(w, 'save')
  api.detail.mockResolvedValue(detail()); api.create.mockRejectedValueOnce(new Error('Network Error')).mockResolvedValueOnce(quick())
  const calculated = api.preview.mock.calls.length
  await click(w, 'save')
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeUndefined()
  await click(w, 'save')
  expect(api.preview).toHaveBeenCalledTimes(calculated)
  expect(api.create.mock.calls[1]![2]).toEqual(api.create.mock.calls[0]![2])
  expect(w.find('[role="dialog"]').exists()).toBe(false)
 })

 it('a new source that may be saved is not calculated as somebody else: the preview names the form and the refusal closes into current sources', async () => {
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  w.findAllComponents({ name: 'DimensionReportFilters' })[0]!.vm.$emit('update:valueIds', [31]); await flushPromises()
  api.preview.mockResolvedValueOnce(preview({ before: null })); await click(w, 'save')
  api.create.mockRejectedValueOnce({ response: { status: 504, data: '' } }); await click(w, 'save')
  expect(w.get('[data-section="dialog-error"]').text()).toBe(cs.nonprofitFunding.work.createUnclear)
  await click(w, 'back-to-form')
  api.preview.mockRejectedValueOnce(failure('funding_work_idempotency_conflict', { source_id: 9 })); await click(w, 'save')
  const sent = api.create.mock.calls[0]![2] as { idempotency_key: string }
  expect(api.preview.mock.calls.map(call => call[2].idempotency_key)).toEqual([sent.idempotency_key, sent.idempotency_key])
  confirmDiscard.mockResolvedValueOnce(true); await click(w, 'close'); await flushPromises()
  expect(api.overview).toHaveBeenCalledTimes(2)
 })

 it('keeps the identifier for the next form until the overview shows the new source', async () => {
  const w = mounted(); await flushPromises()
  const fill = async () => { await click(w, 'new'); await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600') }
  const close = async () => { confirmDiscard.mockResolvedValueOnce(true); await click(w, 'close'); await flushPromises() }
  api.create.mockRejectedValue(new Error('Network Error'))
  await fill(); await click(w, 'save')
  api.overview.mockRejectedValueOnce(new Error('Network Error'))
  await close(); await fill(); await click(w, 'save')
  // Přehled se načetl, zdroj v něm ale ještě není: zápis může na serveru teprve dobíhat.
  await close(); await fill(); await click(w, 'save')
  const loaded = await api.overview(5, 11)
  api.overview.mockResolvedValue({ ...loaded, sources: [...loaded.sources, { ...source, id: 99, totals }] }); api.overview.mockClear()
  await close(); await fill(); await click(w, 'save')
  const keys = api.create.mock.calls.map(call => (call[2] as { idempotency_key: string }).idempotency_key)
  expect(keys[1]).toBe(keys[0])
  expect(keys[2]).toBe(keys[0])
  expect(keys[3]).not.toBe(keys[0])
 })

 it.each([['a lost answer', new Error('Network Error')], ['a proxy timeout', { response: { status: 504, data: '' } }], ['a source already saved with other details', failure('funding_work_idempotency_conflict', { source_id: 9 })]])('closing the form of a new source after %s loads the current sources', async (_, error) => {
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  api.create.mockRejectedValueOnce(error)
  await click(w, 'save')
  expect(api.overview).toHaveBeenCalledTimes(1)
  confirmDiscard.mockResolvedValueOnce(true); await click(w, 'close'); await flushPromises()
  expect(api.overview).toHaveBeenCalledTimes(2)
 })

 it('no other request overtakes a running save', async () => {
  const w = mounted(); await flushPromises(); await click(w, 'new')
  await w.get('[data-field="provider"]').setValue('21'); await w.get('[data-field="title"]').setValue('Synthetic new'); await w.get('[data-field="budget"]').setValue('600')
  api.detail.mockResolvedValue(detail())
  const late = deferred<FundingWorkDetail>(); api.create.mockReturnValueOnce(late.promise)
  await click(w, 'save')
  await w.get('[data-field="provider-search"]').trigger('keydown', { key: 'Enter' }); await reloaded(w); await flushPromises()
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  late.resolve(quick()); await flushPromises()
  expect(api.create).toHaveBeenCalledTimes(1)
  expect(w.find('[role="dialog"]').exists()).toBe(false)
  expect(w.find('[data-section="work-detail"]').exists()).toBe(true)
 })

 it('a save left by changing the company does not block the next one', async () => {
  const w = await opened([group()]); await editing(w)
  api.preview.mockResolvedValue(preview()); api.update.mockReturnValueOnce(new Promise(() => {}))
  await click(w, 'save'); await click(w, 'save')
  await w.setProps({ supplier: 6 }); await flushPromises()
  expect(api.overview.mock.calls.at(-1)![0]).toBe(6)
  expect(w.find('[data-source="7"]').exists()).toBe(true)
 })

 it('a source without conditions is saved directly against the version it was opened with', async () => {
  const own = { ...source, conditions: { action: [], funded: [] } }
  const w = await opened([group()], { source: own })
  await editing(w)
  api.detail.mockResolvedValue(detail([group()], { source: { ...own, row_version: 5 } }))
  await reloaded(w); await flushPromises()
  api.update.mockResolvedValue(quick())
  await w.get('[data-field="reason"]').setValue('Synthetic'); await click(w, 'save')
  expect(api.preview).not.toHaveBeenCalled()
  expect(api.update.mock.calls[0]![3].expected_version).toBe(4)
 })

 it('the chosen provider keeps its name when the search leaves it out', async () => {
  const all = { providers: [{ id: 21, label: 'Synthetic provider' }, { id: 22, label: 'Synthetic chosen' }], providers_more: false, activities: [], accounts: [], confirmed_sources: [] }
  api.choices.mockResolvedValueOnce(all).mockResolvedValue({ ...all, providers: [{ id: 23, label: 'Synthetic found' }] })
  const w = await opened(); await editing(w)
  await w.get('[data-field="provider"]').setValue('22')
  await w.get('[data-field="provider-search"]').trigger('keydown', { key: 'Enter' }); await flushPromises()
  const select = w.get('[data-field="provider"]').element as HTMLSelectElement
  expect([select.value, select.selectedOptions[0]!.text]).toEqual(['22', 'Synthetic chosen'])
 })

 it('names changed saved project costs and invents no previous amounts for a line without document data', async () => {
  const g = group({ net_cents: 100000, claimed_cents: 80000, action_cents: 80000 }), w = await opened([g])
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  const current = { net_cents: g.net_cents, dimension_cents: g.dimension_cents, claimed_cents: 80000, action_cents: 80000, available_cents: 100000, unresolved_cents: 0, exception: { id: 3, amount_cents: 80000, action_cents: 80000, unresolved_cents: 0, reason: 'Synthetic', row_version: 1 } }
  api.saveManual.mockRejectedValue(failure('funding_work_version_conflict', { unresolved_cents: 0, current }))
  await click(w, 'save')
  expect(w.get('[data-field="other-action"]').text()).toContain('800,00')
  await click(w, 'save')
  expect(w.get('[data-field="other-reason"]').text()).toContain('Synthetic')
  const other = await opened([])
  api.costCandidates.mockResolvedValue({ rows: [line(99)], more: false, next: null, searched_to: null })
  await click(other, 'add-costs'); await click(other, 'pick-line')
  const again = async () => { await other.get('[data-field="amount"]').setValue('1000'); await click(other, 'save') }
  await again()
  expect(other.get('[data-section="dialog-error"]').text()).toBe(cs.nonprofitFunding.dim.documentChanged)
  expect(other.find('[data-field="fact-before"]').exists()).toBe(false)
  expect(other.get('[data-fact="net"]').text()).toContain('1\u00a0000,00')
  expect(other.get('[data-field="other-action"]').text()).toContain('800,00')
  expect(other.get('[data-field="other-reason"]').text()).toContain('Synthetic')
  // Druhý konflikt už porovnává se skutečnými částkami, doklad otevřený potom s vlastními.
  api.saveManual.mockRejectedValue(failure('funding_work_version_conflict', { unresolved_cents: 0, current: { ...current, claimed_cents: 90000 } }))
  await again()
  expect(other.get('[data-fact="claimedSoFar"]').text()).toMatch(/900,00[\s\S]*Dřív 800,00/)
  expect(other.get('[data-field="other-reason"]').text()).toContain('Synthetic')
  const both = await opened([g])
  await click(both, 'add-costs'); await click(both, 'pick-line'); await click(both, 'close')
  await both.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  expect(both.find('[data-fact="net"]').exists()).toBe(true)
 })

 it('asks before an edited window is thrown away, an untouched one closes at once', async () => {
  const w = await opened(); await editing(w)
  expect(w.get('[role="dialog"]').attributes('data-dirty')).toBe('false')
  await click(w, 'close')
  expect(confirmDiscard).not.toHaveBeenCalled()
  expect(w.find('[role="dialog"]').exists()).toBe(false)
  await editing(w); await w.get('[data-field="percent"]').setValue('50')
  expect(w.get('[role="dialog"]').attributes('data-dirty')).toBe('true')
  confirmDiscard.mockResolvedValueOnce(false).mockResolvedValueOnce(true)
  await click(w, 'close')
  expect((w.get('[data-field="percent"]').element as HTMLInputElement).value).toBe('50')
  await click(w, 'close')
  expect(w.find('[role="dialog"]').exists()).toBe(false)
 })

 it('remembers the other conditions while the value of the project costs is being replaced', async () => {
  const w = await opened(); await editing(w)
  const pick = async (ids: number[]) => { w.findAllComponents({ name: 'DimensionReportFilters' })[0]!.vm.$emit('update:valueIds', ids); await flushPromises() }
  await pick([])
  expect(w.find('[data-field="funded-values"]').exists()).toBe(false)
  await pick([31])
  api.preview.mockResolvedValue(preview())
  await click(w, 'save')
  expect(api.preview.mock.calls[0]![2]).toMatchObject({ conditions: source.conditions, max_share_percent: '60' })
 })

 it('names a wrong share at its field', async () => {
  const w = await opened(); await editing(w)
  expect(w.find('[data-field="share-error"]').exists()).toBe(false)
  await w.get('[data-field="percent"]').setValue('120')
  expect(w.get('[data-field="share-error"]').text()).toBe(cs.nonprofitFunding.dim.percentWrong)
  expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
 })

 it('shows the unresolved amount at the document and offers no amount where there is no cost', async () => {
  const w = await opened([group({ unresolved_cents: 30000, reasons: { unresolved_correction: 30000 } }), group({ key: 'purchase_invoice:6:4', document_id: 6, net_cents: -500, claimed_cents: 0, action_cents: -500 })])
  const rows = w.findAll('[data-section="work-groups"] tbody tr')
  expect(rows[0]!.text()).toContain('K dořešení: 300,00')
  expect(rows[0]!.find('[data-action="manual"]').attributes('aria-label')).toContain('SYN-5')
  expect(rows[1]!.find('[data-action="manual"]').exists()).toBe(false)
 })

 it('switching the conditions off says that costs leave the source; an undecided amount shows only today', async () => {
  const w = await opened(); await editing(w)
  api.preview.mockResolvedValue(preview({ after: { ...totals, dimension: undefined }, exceptions: [lost(1, { keep_blocked: null, after_cents: 0 })] }))
  await click(w, 'save')
  expect(w.get('[data-section="switched-off"]').text()).toBe(cs.nonprofitFunding.dim.switchedOff)
  expect(w.get('[data-exception="1"]').text()).toContain('dnes započteno')
  expect(w.get('[data-exception="1"]').text()).not.toContain('→')
 })

 it('a reader gets no button to conditions they cannot change', async () => {
  const broken = { ...totals, dimension: { ...dimension, final: false, reasons: [{ code: 'value_unavailable' as const, class: 'blokuje' as const, count: 1, cents: 0, open: true }] } }
  const w = await opened([group()], { editable: false, totals: broken }, 'cs', false)
  expect(w.find('[data-reason="value_unavailable"]').exists()).toBe(true)
  expect(w.find('[data-action="show-reason"]').exists()).toBe(false)
 })

 it('a changed document refreshes the window and keeps the entered amount', async () => {
  const w = await opened()
  await w.get('[data-section="work-groups"] [data-action="manual"]').trigger('click')
  await w.get('[data-field="amount"]').setValue('123')
  api.detail.mockResolvedValue(detail([group({ net_cents: 45000, unresolved_cents: 500, exception: { id: 3, amount_cents: 100, action_cents: null, unresolved_cents: 0, reason: null, row_version: 2 } })]))
  api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 500, current: { net_cents: 45000, dimension_cents: 45000, claimed_cents: 45000, action_cents: 45000, available_cents: 45000, unresolved_cents: 500, exception: { id: 3, amount_cents: 100, action_cents: null, unresolved_cents: 0, reason: null, row_version: 2 } } })).mockResolvedValueOnce(quick())
  await click(w, 'save')
  expect((w.get('[data-field="amount"]').element as HTMLInputElement).value).toBe('123')
  expect(w.get('[data-section="dialog-error"]').text()).toBe(cs.nonprofitFunding.dim.documentChanged)
  expect(w.get('[data-field="manual-max"]').text()).toContain('450,00')
  await w.get('[data-field="action-amount"]').setValue('200'); await click(w, 'save')
  expect(api.saveManual.mock.calls[1]![3]).toMatchObject({ amount_cents: 12300, action_cents: 20000, unresolved_cents: 500, expected_version: 2 })
 })

 it('restarts from the beginning when continuing a changed search', async () => {
  const w = await opened()
  api.costCandidates.mockResolvedValueOnce({ rows: [line(1)], more: true, next: 'a', searched_to: '2026-05-14' })
   .mockRejectedValueOnce(new Error('x')).mockResolvedValueOnce({ rows: [line(2)], more: false, next: null, searched_to: null })
  await click(w, 'add-costs')
  await w.get('[data-field=candidate-search]').setValue('new')
  await click(w, 'continue-offer')
  expect(api.costCandidates.mock.calls.at(-1)!.slice(3)).toEqual(['new', 1])
  expect(w.find('[data-line="1"]').exists()).toBe(false)
  expect(w.find('[data-line="2"]').exists()).toBe(true)
 })

 it('searches costs by parts, lets the user stop, continue and pick a line for a manual amount', async () => {
  const w = await opened()
  const second = deferred<unknown>()
  api.costCandidates.mockResolvedValueOnce({ rows: [line(1)], more: true, next: 'a', searched_to: '2026-05-14' }).mockReturnValueOnce(second.promise).mockRejectedValueOnce(new Error('x')).mockResolvedValueOnce({ rows: [line(1), line(2)], more: false, next: null, searched_to: null })
  await click(w, 'add-costs')
  expect(w.findAll('[data-line]')).toHaveLength(1)
  await click(w, 'stop-offer'); second.resolve({ rows: [line(5)], more: false, next: null, searched_to: null }); await flushPromises()
  expect(w.findAll('[data-line]')).toHaveLength(1)
  expect(w.get('[data-section="offer"]').text()).toContain('zbytek ne')
  await click(w, 'continue-offer')
  expect(w.get('[data-section="offer"]').text()).toContain('zbytek ne')
  await click(w, 'continue-offer')
  expect(api.costCandidates.mock.calls.at(-1)![5]).toBe('a')
  expect(w.findAll('[data-line]')).toHaveLength(2)
  await w.get('[data-line="2"] [data-action="pick-line"]').trigger('click')
  api.saveManual.mockResolvedValue(quick())
  await w.get('[data-field="amount"]').setValue('200')
  await click(w, 'save')
  expect(api.saveManual.mock.calls[0]![3]).toMatchObject({ line_id: 2, amount_cents: 20000, expected_version: null })
 })

 it('says there is no free cost only after the whole period was searched; a reader has no actions', async () => {
  const w = await opened([])
  expect(w.get('[data-section="work-no-groups"]').text()).toContain(cs.nonprofitFunding.dim.noCosts)
  expect(w.find('[data-action="edit-conditions"]').exists()).toBe(true)
  const second = deferred<unknown>()
  api.costCandidates.mockResolvedValueOnce({ rows: [], more: true, next: 'a', searched_to: '2026-05-14' }).mockReturnValueOnce(second.promise)
  await click(w, 'add-costs')
  expect(w.find('[data-section="no-candidates"]').exists()).toBe(false)
  second.resolve({ rows: [], more: false, next: null, searched_to: null }); await flushPromises()
  expect(w.get('[data-section="no-candidates"]').text()).toBe(cs.nonprofitFunding.dim.noFreeCost)
  w.unmount()
  const reader = await opened([group()], { editable: false }, 'cs', false)
  expect(reader.find('[data-action="manual"]').exists()).toBe(false)
  expect(reader.get('[data-section="work-groups"]').text()).toContain('SYN-5')
 })

 it('never fills in the amount of an offered line, clears it after every conflict and says why', async () => {
  // Řádek 600 z dokladu 1 000; kolega mezitím uloží ruční částku 600, potom 300. Ze které části dokladu je, nejde poznat.
  const manual = { net_cents: 100000, dimension_cents: 0, claimed_cents: 0, action_cents: 0, available_cents: 100000, unresolved_cents: 0, exception: null }
  const exception = (cents: number, row_version: number) => ({ id: 7, amount_cents: cents, action_cents: null, unresolved_cents: 0, reason: 'Synthetic', row_version })
  const offered = async (state: object) => {
   const w = await opened([])
   api.costCandidates.mockResolvedValue({ rows: [{ ...line(99), amount_cents: 60000, capacity_cents: 40000, manual: state }], more: false, next: null, searched_to: null })
   await click(w, 'add-costs'); await click(w, 'pick-line')
   return w
  }
  const empty = async (w: Awaited<ReturnType<typeof offered>>, help: string) => {
   expect((w.get('[data-field="amount"]').element as HTMLInputElement).value).toBe('')
   expect(w.get('[data-field="manual-total"]').text()).toBe(help)
   // Prázdná částka není nula, ani když je vyplněný důvod.
   await w.get('[data-field="manual-reason"]').setValue('Synthetic')
   expect(w.get('[data-action="save"]').attributes('disabled')).toBeDefined()
  }
  // Ruční částka, kterou doklad měl už před otevřením okna.
  await empty(await offered({ ...manual, claimed_cents: 60000, exception: exception(60000, 1) }), cs.nonprofitFunding.dim.totalHelp)
  const w = await offered(manual)
  await empty(w, cs.nonprofitFunding.dim.totalHelp)
  for (const [cents, version] of [[60000, 1], [30000, 2]] as const) {
   api.saveManual.mockRejectedValueOnce(failure('funding_work_version_conflict', { unresolved_cents: 0, current: { ...manual, claimed_cents: cents, exception: exception(cents, version) } }))
   await w.get('[data-field="amount"]').setValue('600'); await click(w, 'save')
   expect(w.get('[data-section="dialog-error"]').text()).toBe(cs.nonprofitFunding.dim.documentChanged)
   await empty(w, cs.nonprofitFunding.dim.totalAgain)
   // U znovu vyplněné částky už hláška o vymazání neplatí, po vymazání ano.
   await w.get('[data-field="amount"]').setValue('300')
   expect(w.get('[data-field="manual-total"]').text()).toBe(cs.nonprofitFunding.dim.totalHelp)
   await w.get('[data-field="amount"]').setValue(' ')
   expect(w.get('[data-field="manual-total"]').text()).toBe(cs.nonprofitFunding.dim.totalAgain)
  }
  api.saveManual.mockResolvedValueOnce(quick())
  await w.get('[data-field="amount"]').setValue('600'); await click(w, 'save')
  expect(api.saveManual.mock.lastCall![3]).toMatchObject({ amount_cents: 60000, seen_claimed_cents: 30000, expected_version: 2 })
 })
})

describe('Budget items of a funding source (#403)', () => {
 const item = { title: 'Synthetic material', account_prefixes: ['501'], limit_cents: null, limit_percent: '30.0000' }
 const plainSource = { ...source, conditions: { action: [], funded: [] }, max_share_percent: null }
 const { dimension: _, ...plainTotals } = { ...totals, allocation_count: 1 }
 const result = { ...dimension, limited_cents: 47000, outside_cents: 29000, eligible_cents: 47000, return_cents: 13000, decided_by: ['funded' as const],
  items: [{ title: 'Synthetic material', account_prefixes: ['501', '502'], limit_cents: 18000, claimed_cents: 21000, counted_cents: 18000, remaining_cents: 0, over_cents: 3000 }, { title: 'Synthetic travel', account_prefixes: ['512'], limit_cents: 5000, claimed_cents: 0, counted_cents: 0, remaining_cents: 5000, over_cents: 0 }] }

 it('shows paid, limit and the rest of every item and the costs outside items', async () => {
  const w = await opened([group()], { totals: { ...totals, dimension: result } })
  const section = w.get('[data-section="eligible"]')
  expect(section.get('[data-limit="funded"]').text()).toContain(cs.nonprofitFunding.items.limited)
  expect(section.get('[data-limit="funded"]').text()).toContain('470,00')
  const [over, rest, outside] = ['0', '1', 'outside'].map(key => section.get(`[data-item="${key}"]`).text())
  expect(over).toContain('501, 502'); expect(over).toContain('210,00'); expect(over).toContain('180,00'); expect(over).toMatch(/přes limit 30,00/)
  expect(rest).toContain('50,00'); expect(rest).not.toContain('přes limit')
  expect(outside).toContain('290,00')
  w.unmount()
  const without = await opened()
  expect(without.find('[data-section="items"]').exists()).toBe(false)
  expect(without.get('[data-limit="funded"]').text()).toContain(cs.nonprofitFunding.dim.funded)
 })

 it('a source with assigned costs shows the eligible grant too and leads to the costs to review', async () => {
  const eligible = { ...result, action_cents: null, share_cents: null, final: false, return_cents: null, pay_cents: null, reasons: [{ code: 'cost_review' as const, class: 'blokuje', open: true, count: 2, cents: 9000 }] }
  api.detail.mockResolvedValue(detail([], { source: { ...plainSource, budget_items: [item] }, totals: { ...plainTotals, eligible } }))
  api.overview.mockResolvedValue({ period, editable: true, sources: [{ ...plainSource, totals: { ...plainTotals, eligible }, costs_pending: false }] })
  const w = mounted(); await flushPromises()
  expect(w.find('[data-badge="dimensions"]').exists()).toBe(false)
  await w.get('[data-source="7"]').trigger('click'); await flushPromises()
  expect(w.get('[data-total="eligible"]').text()).toContain('470,00')
  expect(w.find('[data-limit="share"]').exists()).toBe(false)
  const reason = w.get('[data-reason="cost_review"]')
  expect(reason.text()).toContain(cs.nonprofitFunding.dim.reason_cost_review)
  const scroll = vi.fn(); w.get('[data-section="work-costs-card"]').element.scrollIntoView = scroll
  await reason.get('[data-action="show-reason"]').trigger('click'); await flushPromises()
  expect(scroll).toHaveBeenCalledOnce()
  expect(api.detail).toHaveBeenCalledTimes(1)
 })

 it('sends items through the preview, also for a source with assigned costs, and an incomplete item cannot be saved', async () => {
  api.detail.mockResolvedValue(detail([], { source: plainSource, totals: plainTotals }))
  api.preview.mockResolvedValue(preview({ before: plainTotals, after: { ...plainTotals, eligible: result } }))
  const w = mounted(); await flushPromises()
  await w.get('[data-source="7"]').trigger('click'); await flushPromises()
  await editing(w)
  await w.get('[data-section="source-items"] button').trigger('click')
  await click(w, 'add-item')
  const save = () => w.findAll('[role="dialog"] button').find(b => ['save', 'preview'].includes(b.attributes('data-action') || ''))!
  const problem = () => w.get('[data-field="item-problem"]').text()
  expect(save().attributes('disabled')).toBeDefined()
  expect(problem()).toBe(cs.nonprofitFunding.items.problem_incomplete)
  expect(w.get('[data-field="items-incomplete"]').element.closest('[data-section="source-items"]')).toBeNull()
  await w.get('[data-field="item-title"]').setValue(' Synthetic material ')
  w.findAllComponents(MultiSelectFilter).find(c => c.attributes('data-field') === 'item-accounts')!.vm.$emit('update:modelValue', ['501']); await flushPromises()
  expect(save().attributes('disabled')).toBeDefined()
  await w.get('[data-field="item-cents"]').setValue('0'); expect(problem()).toBe(cs.nonprofitFunding.items.problem_cents)
  await w.get('[data-field="item-cents"]').setValue(''); await w.get('[data-field="item-percent"]').setValue('101'); expect(problem()).toBe(cs.nonprofitFunding.items.problem_percent)
  expect(['item-cents', 'item-percent'].map(f => w.get(`[data-field="${f}"]`).attributes('aria-invalid'))).toEqual([undefined, 'true'])
  expect(save().attributes('disabled')).toBeDefined()
  await w.get('[data-field="item-percent"]').setValue('33,5'); await w.get('[data-field="item-cents"]').setValue('180,50')
  expect(problem()).toBe('')
  expect(w.find('[data-field="items-incomplete"]').exists()).toBe(false)
  await save().trigger('click'); await flushPromises()
  expect(api.update).not.toHaveBeenCalled()
  expect(api.preview.mock.calls[0]![2]).toMatchObject({ conditions: { action: [], funded: [] }, budget_items: [{ title: 'Synthetic material', account_prefixes: ['501'], limit_cents: 18050, limit_percent: '33.5' }] })
  expect(w.get('[data-row="limited"]').text()).toContain('470,00')
  expect(w.get('[data-row="eligible"]').text()).toContain('470,00')
  expect(w.find('[data-section="switched-off"]').exists()).toBe(false)
 })

 it('removing the last item goes through the preview and a source that never had any keeps the direct save', async () => {
  for (const items of [[item], []]) {
   api.preview.mockClear(); api.update.mockClear(); api.preview.mockResolvedValue(preview({ before: plainTotals, after: plainTotals })); api.update.mockResolvedValue(detail([], { source: plainSource, totals: plainTotals }))
   api.detail.mockResolvedValue(detail([], { source: { ...plainSource, budget_items: items }, totals: plainTotals }))
   const w = mounted(); await flushPromises()
   await w.get('[data-source="7"]').trigger('click'); await flushPromises()
   await editing(w)
   if (items.length) { expect((w.get('[data-field="item-percent"]').element as HTMLInputElement).value).toBe('30'); await click(w, 'remove-item') }
   await w.findAll('[role="dialog"] button').find(b => ['save', 'preview'].includes(b.attributes('data-action') || ''))!.trigger('click'); await flushPromises()
   if (items.length) expect(api.preview.mock.calls[0]![2]).toMatchObject({ budget_items: [] })
   else { expect(api.preview).not.toHaveBeenCalled(); expect(api.update.mock.calls[0]![3]).not.toHaveProperty('budget_items') }
   w.unmount()
  }
 })
})
