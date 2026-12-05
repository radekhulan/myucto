import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Workspace from '../CapitalWorkspace.vue'
import MultiSelectFilter from '@/components/ui/MultiSelectFilter.vue'
import type { CapitalPolicy, CapitalPreview } from '@/api/nonprofitCapital'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
const api = vi.hoisted(() => ({ read: vi.fn(), periods: vi.fn(), choices: vi.fn(), preview: vi.fn(), confirm: vi.fn() }))
vi.mock('@/api/nonprofitCapital', () => ({ capitalApi: api }))
const ActionBar = defineComponent({ props: ['actions'], setup: p => () => h('div', (p.actions as Array<{ key: string; label: string; disabled?: boolean; show?: unknown; run: () => void }>).filter(a => a.show !== false).map(a => h('button', { 'data-action': a.key, disabled: a.disabled, onClick: a.run }, a.label))) })
const DateInput = defineComponent({ props: ['modelValue'], emits: ['update:modelValue'], setup: (p, { emit, attrs }) => () => h('input', { ...attrs, value: p.modelValue, onInput: (e: Event) => emit('update:modelValue', (e.target as HTMLInputElement).value) }) })
const period = { id: 11, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open' }
const policy: CapitalPolicy = { kind: 'investment', source_line_id: 41, asset_id: 61, provider_id: 21, revenue_tax_regime_id: 71, title: 'Synthetic investment', purpose: 'Sporting equipment', evidence: 'Synthetic donor agreement', decision_authority: 'Synthetic authorized board', valid_from: '2026-01-01', valid_to: '2026-12-31', activity_kind_ids: [31], account_prefixes: ['551'] }
const fund = { id: 81, kind: 'fund', amount_cents: 100000, asset_id: null, policy: { ...policy, kind: 'fund', asset_id: null, title: 'Synthetic actual fund' }, basis: { source: { account_code: '911', date: '2026-01-01' }, provider: { company_name: 'Historical provider' }, asset: null } }
const original = { id: 91, operation: 'release', active: true, entry_id: 101, amount_cents: 40000, receipt: { entry: { period_id: 11, entry_date: '2026-12-31' }, lines: [{ account_code: '911', side: 'debit', amount: '400.00' }, { account_code: '648', side: 'credit', amount: '400.00' }] } }
function mounted(locale = 'cs', canManage = true) { return mount(Workspace, { props: { supplier: 5, canManage }, global: { plugins: [createI18n({ legacy: false, locale, messages: { cs, en } })], stubs: { ActionBar, DateInput } } }) }
async function pick(w: ReturnType<typeof mounted>, field: string, values: string[]) { const select = w.findAllComponents(MultiSelectFilter).find(c => c.attributes('data-field') === field); expect(select).toBeDefined(); select!.vm.$emit('update:modelValue', values); await flushPromises() }
async function fill(w: ReturnType<typeof mounted>) {
 await flushPromises(); await w.get('[data-action="new"]').trigger('click'); await flushPromises()
 for (const [field, value] of Object.entries({ source_line_id: '41', asset_id: '61', provider_id: '21', revenue_tax_regime_id: '71', title: policy.title, purpose: policy.purpose, evidence: policy.evidence, decision_authority: policy.decision_authority, reason: 'Synthetic reviewed terms' })) await w.get(`[data-field="${field}"]`).setValue(value)
 await pick(w, 'activity_kind_ids', ['31']); await pick(w, 'account_prefixes', ['551'])
}
async function review(w: ReturnType<typeof mounted>) { await w.get('[data-action="preview"]').trigger('click'); await flushPromises(); expect(w.find('[data-testid="capital-preview"]').exists()).toBe(true) }
beforeEach(() => {
 vi.resetAllMocks(); api.read.mockResolvedValue({ sources: [] }); api.periods.mockResolvedValue([period]); api.confirm.mockResolvedValue({ id: 81 })
 api.choices.mockResolvedValue({ period, sources: [{ id: 41, account_code: '901', date: '2026-01-01', amount_cents: 30000000, description: 'Synthetic investment receipt' }, { id: 42, account_code: '911', date: '2026-01-01', amount_cents: 100000, description: 'Synthetic actual fund receipt' }], costs: [{ id: 51, account_code: '518', date: '2026-06-01', amount_cents: 80000, description: 'Synthetic eligible cost' }], providers: [{ id: 21, label: 'Synthetic provider' }], assets: [{ id: 61, label: 'Synthetic owned machine' }], activities: [{ id: 31, label: 'Sport' }], tax_regimes: [{ id: 71, label: 'Subject to tax' }], accounts: [{ code: '551', label: 'Depreciation' }], sources_more: false, costs_more: false, providers_more: false, assets_more: false })
 api.preview.mockResolvedValue({ input_hash: 'a'.repeat(64), financial_authorization: true, basis: { source: { amount_cents: 30000000 }, asset: { valuation_cents: 50000000 } } })
})
describe('Capital workspace', () => {
 it('shows loading, empty overview and locale dates like the sibling membership page', async () => {
  let resolve!: (v: unknown) => void; api.read.mockImplementationOnce(() => new Promise(r => { resolve = r })); const w = mounted(); await flushPromises()
  expect(w.find('[data-section="loading"]').text()).toBe(cs.common.loading); expect(w.find('[data-section="empty"]').exists()).toBe(false)
  resolve({ sources: [] }); await flushPromises(); expect(w.find('[data-section="loading"]').exists()).toBe(false); expect(w.find('[data-section="empty"]').text()).toBe(cs.nonprofitCapital.empty); w.unmount()
  api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: 40000, available_cents: 60000, events: [original] }] }); const r = mounted(); await flushPromises()
  expect(r.text()).toContain('31. 12. 2026'); expect(r.text()).not.toContain('2026-12-31'); expect(r.text()).not.toContain('2026-01-01'); r.unmount()
  api.read.mockRejectedValueOnce({ response: { status: 500, data: { error: { message: 'Synthetic failure' } } } }); const e = mounted(); await flushPromises(); expect(e.get('[data-section="workspace-error"]').attributes('role')).toBe('alert'); expect(e.find('h1').text()).toBe(cs.nonprofitCapital.title); e.unmount()
 })
 it('shows fund decreases returned from the source next to its use', async () => {
  api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: 40000, returned_cents: 15000, available_cents: 45000, events: [] }] }); const w = mounted(); await flushPromises()
  const dt = w.findAll('dt').find(d => d.text() === cs.nonprofitCapital.returned); expect(dt?.attributes('title')).toBe(cs.nonprofitCapital.returnedHint)
  expect(dt?.element.nextElementSibling?.textContent).toMatch(/150/); expect(w.text()).toMatch(/450/); w.unmount()
 })
 it('warns when use together with confirmed fund returns exceeds the source', async () => {
  api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: fund.amount_cents - 30000, returned_cents: 30000, available_cents: 0, events: [] }] }); const w = mounted(); await flushPromises()
  expect(w.find('[data-testid="capital-overdrawn"]').exists()).toBe(false); w.unmount()
  api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: fund.amount_cents - 20000, returned_cents: 30000, available_cents: 0, events: [] }] }); const o = mounted(); await flushPromises()
  const note = o.get('[data-testid="capital-overdrawn"]'); expect(note.text()).toMatch(/100/); expect(note.text()).toContain(cs.nonprofitCapital.overdrawn.split('{amount}')[0]); o.unmount()
  api.read.mockResolvedValue({ sources: [{ source: { ...fund, kind: 'investment' }, used_cents: fund.amount_cents + 10000, returned_cents: 0, available_cents: 0, events: [] }] }); const i = mounted(); await flushPromises()
  expect(i.find('[data-testid="capital-overdrawn"]').exists()).toBe(false); i.unmount()
 })
 it('warns about fund debits no confirmed J6 has processed yet, only when there are some', async () => {
  api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: 0, returned_cents: 0, pending_decrease_cents: 0, available_cents: 100000, events: [] }] }); const w = mounted(); await flushPromises()
  expect(w.find('[data-testid="capital-pending-decrease"]').exists()).toBe(false); w.unmount()
  api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: 0, returned_cents: 0, pending_decrease_cents: 30000, available_cents: 100000, events: [] }] }); const p = mounted(); await flushPromises()
  const note = p.get('[data-testid="capital-pending-decrease"]'); expect(note.text()).toMatch(/300/); expect(note.text()).toContain(cs.nonprofitCapital.pendingDecrease.split('{amount}')[0]); p.unmount()
 })
 it.each(['cs', 'en'])('renders complete translated evidence in %s', async locale => { const w = mounted(locale); await fill(w); expect(w.text()).toContain((locale === 'cs' ? cs : en).nonprofitCapital.title); expect(w.text()).toContain('Synthetic owned machine'); expect(w.text()).not.toContain('nonprofitCapital.'); w.unmount() })
 it('requires an exact preview and explicit acknowledgement before registration', async () => { const w = mounted(); await fill(w); await review(w); expect(api.preview).toHaveBeenCalledWith(5, { operation: 'register', policy }); expect(api.confirm).not.toHaveBeenCalled(); expect(w.get('[data-action="confirm"]').attributes('disabled')).toBeDefined(); await w.get('[data-field="acknowledged"]').setValue(true); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm).toHaveBeenCalledWith(5, expect.objectContaining({ operation: 'register', policy, reason: 'Synthetic reviewed terms', input_hash: 'a'.repeat(64) })); expect(w.find('[data-testid="capital-preview"]').exists()).toBe(false); w.unmount() })
 it('sends capital endowment only for a checked fund and shows it on the source', async () => {
  const w = mounted(); await flushPromises(); await w.get('[data-action="new"]').trigger('click'); await flushPromises()
  expect(w.find('[data-field="capital_endowment"]').exists()).toBe(false)
  await w.get('[data-field="kind"]').setValue('fund')
  for (const [field, value] of Object.entries({ source_line_id: '42', provider_id: '21', revenue_tax_regime_id: '71', title: 'Synthetic endowment', purpose: policy.purpose, evidence: policy.evidence, decision_authority: policy.decision_authority, reason: 'Synthetic reviewed terms' })) await w.get(`[data-field="${field}"]`).setValue(value)
  await pick(w, 'activity_kind_ids', ['31']); await pick(w, 'account_prefixes', ['551'])
  await review(w); expect(api.preview.mock.calls[0][1].policy).not.toHaveProperty('capital_endowment')
  await w.get('[data-field="capital_endowment"]').setValue(true); await review(w)
  expect(api.preview.mock.calls[1][1].policy).toMatchObject({ kind: 'fund', asset_id: null, capital_endowment: true }); w.unmount()
  api.read.mockResolvedValue({ sources: [{ source: { ...fund, policy: { ...fund.policy, capital_endowment: true } }, used_cents: 0, available_cents: 100000, events: [] }] })
  const r = mounted(); await flushPromises(); expect(r.get('[data-testid="capital-endowment"]').text()).toBe(cs.nonprofitCapital.capitalEndowment); r.unmount()
 })
 it('invalidates a preview after evidence or permission changes', async () => { const w = mounted(); await fill(w); await review(w); await w.get('[data-field="purpose"]').setValue('Changed approved purpose'); expect(w.find('[data-testid="capital-preview"]').exists()).toBe(false); await review(w); await w.setProps({ canManage: false }); expect(w.find('[data-action="confirm"]').exists()).toBe(false); expect(api.confirm).not.toHaveBeenCalled(); w.unmount() })
 it('requires actual fund cost and exact positive cents', async () => { api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: 0, available_cents: 100000, events: [] }] }); const w = mounted(); await flushPromises(); await w.get('[data-action="draw"]').trigger('click'); await flushPromises(); await w.get('[data-field="cost"]').setValue('51'); await w.get('[data-field="reason"]').setValue('Synthetic actual use'); await w.get('[data-field="amount"]').setValue('400.001'); expect(w.get('[data-action="preview"]').attributes('disabled')).toBeDefined(); await w.get('[data-field="amount"]').setValue('400,01'); await review(w); expect(api.preview).toHaveBeenCalledWith(5, { operation: 'fund', source_id: 81, cost_line_id: 51, amount_cents: 40001, date: '2026-12-31' }); w.unmount() })
 it('previews an explicit controlled reversal of the selected native event', async () => { api.read.mockResolvedValue({ sources: [{ source: fund, used_cents: 40000, available_cents: 60000, events: [original] }] }); const w = mounted(); await flushPromises(); await w.get('[data-action="reverse"]').trigger('click'); await flushPromises(); await w.get('[data-field="reason"]').setValue('Synthetic reviewed reversal'); await review(w); expect(api.preview).toHaveBeenCalledWith(5, { operation: 'reverse', event_id: 91, date: '2026-12-31' }); expect(api.confirm).not.toHaveBeenCalled(); w.unmount() })
 it('does not automatically retry stale confirmation', async () => { const w = mounted(); await fill(w); await review(w); await w.get('[data-field="acknowledged"]').setValue(true); api.confirm.mockRejectedValueOnce({ response: { status: 409 } }); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm).toHaveBeenCalledTimes(1); expect(w.find('[data-testid="capital-preview"]').exists()).toBe(false); expect(w.text()).toContain(cs.nonprofitCapital.stale); w.unmount() })
 it('retries uncertain outcomes only with the identical request on user action', async () => { const w = mounted(); await fill(w); await review(w); await w.get('[data-field="acknowledged"]').setValue(true); api.confirm.mockRejectedValueOnce(new Error('network')); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm).toHaveBeenCalledTimes(1); expect(w.get('fieldset').attributes('disabled')).toBeDefined(); await w.get('[data-action="confirm"]').trigger('click'); await flushPromises(); expect(api.confirm.mock.calls[1]).toEqual(api.confirm.mock.calls[0]); w.unmount() })
 it('discards a previous tenant preview and hides mutation controls for readers', async () => { const w = mounted(); await fill(w); let resolve!: (p: CapitalPreview) => void; api.preview.mockImplementationOnce(() => new Promise<CapitalPreview>(r => { resolve = r })); await w.get('[data-action="preview"]').trigger('click'); await w.setProps({ supplier: 6 }); await flushPromises(); resolve({ input_hash: 'b'.repeat(64), financial_authorization: true }); await flushPromises(); expect(w.find('[data-testid="capital-preview"]').exists()).toBe(false); expect(api.confirm).not.toHaveBeenCalled(); w.unmount(); const read = mounted('cs', false); await flushPromises(); expect(read.find('[data-action="new"]').exists()).toBe(false); read.unmount() })
})
