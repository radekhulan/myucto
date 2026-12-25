import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import Workspace from '../NonprofitDppoWorkspace.vue'
const api = vi.hoisted(() => ({ periods: vi.fn(), profile: vi.fn(), savings: vi.fn(), native: vi.fn(), saveReduction: vi.fn(), saveInputs: vi.fn(), readiness: vi.fn(), acceptance: vi.fn(), changeAcceptance: vi.fn() }))
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: api }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyWhole: String, formatDate: String }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ te: () => false, t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key, locale: ref('cs') }) }))
const period = { id: 7, supplier_id: 1, fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31', status: 'open', closed_at: null, created_at: '' }
const blocked = (message: string) => ({ allowed: false, code: 'synthetic_blocked', message })
const manifest = { form_code: 'DPPDP9', form_version: '2026.1', form_date: '2026-10-01', xsd_sha256: 'synthetic', xsd_verified: true, official_source: 'synthetic' }
const operations = (over: Record<string, unknown> = {}) => ({ compute: { allowed: true, code: null, message: null }, finalize: blocked('Synthetic finalize blocked'), export_xml: blocked('Synthetic export blocked'), submit: blocked('Synthetic submit blocked'), ...over })
function legal(caps: Record<string, unknown> = {}) { return { period, latest: null, kinds: ['narrow_vpp'], entity_types: ['association'], capabilities: { can_confirm: true, session_only: true, native_dppo: true, calculation_ready: true, filing_ready: false, can_edit_reduction: true, preparation_findings: [], operations: operations(), form_manifest: null, ...caps } } }
function nativeState(over: Record<string, unknown> = {}) { return { return: { type: 'po', year: 2026, inputs: {}, status: 'draft', row_version: 4 }, podklady: { accounting_decree: '504', period }, nonprofit_filing_proof_hash: 'native-proof', computed: { nonprofit: { filing_obligation: { required: true, legal_basis: 'Synthetic law' }, saving: { saving_kc: 21000 } } }, ...over } }
const ActionBar = { props: ['actions'], template: '<div><template v-for="a in actions" :key="a.key"><a v-if="a.show !== false && a.to" :data-action="a.key" :data-to="JSON.stringify(a.to)">{{a.label}}</a><button v-else-if="a.show !== false" :data-action="a.key" :disabled="a.disabled" @click="a.run">{{a.label}}</button></template></div>' }
function render(canEditReturn = true) { return mount(Workspace, { props: { supplier: 1, canManage: true, canEditReturn }, global: { stubs: { ActionBar, DateInput: true } } }) }
beforeEach(() => { vi.resetAllMocks(); api.periods.mockResolvedValue([period]); api.savings.mockResolvedValue({ capabilities: { can_confirm: true, session_only: true }, sources: [] }); api.acceptance.mockResolvedValue(null) })
describe('Nonprofit DPPO operation-specific capabilities', () => {
 it('po konfliktu revize načte přiznání znovu a rozepsané snížení nechá', async () => {
  const invalid = { preliminary: true, invalid_inputs: [{ kind: 'loss_carryforward', id: '', code: 'loss_allocation_insufficient', message: 'Synthetic', amount: 5, limit: null, value: 5, removal: { loss_carryforward: 0 } }] }
  api.profile.mockResolvedValue(legal()); api.native.mockResolvedValue(nativeState(invalid))
  api.saveInputs.mockRejectedValue({ response: { status: 409, data: { error: { code: 'version_conflict', message: 'Synthetic conflict' } } } })
  const w = render(); await flushPromises()
  await w.get('[data-field=reduction]').setValue('777')
  api.native.mockResolvedValue(nativeState({ return: { type: 'po', year: 2026, inputs: {}, status: 'draft', row_version: 9 } }))
  await w.get('[data-test=invalid-input-remove-loss_carryforward]').trigger('click')
  await w.get('[data-test=invalid-input-confirm-loss_carryforward]').trigger('click'); await flushPromises()
  expect(api.native).toHaveBeenCalledTimes(2)
  expect(w.find('[data-test=invalid-inputs]').exists()).toBe(false)
  expect((w.get('[data-field=reduction]').element as HTMLInputElement).value).toBe('777')
 })
 it('předběžný výpočet nenabídne podání a úsporu označí jako předběžnou', async () => {
  const ready = operations({ finalize: { allowed: true, code: null, message: null }, export_xml: { allowed: true, code: null, message: null }, submit: { allowed: true, code: null, message: null } })
  api.profile.mockResolvedValue(legal({ filing_ready: true, operations: ready }))
  api.native.mockResolvedValue(nativeState({ preliminary: false, invalid_inputs: [] }))
  let w = render(); await flushPromises()
  expect(w.find('[data-action=open-filing]').exists()).toBe(true)
  expect(w.text()).not.toContain('nonprofitDppo.taxSavingPreliminary')
  api.native.mockResolvedValue(nativeState({ preliminary: true, invalid_inputs: [{ kind: 'loss_register', id: '', code: 'loss_appendix_period_proof_required', message: 'Synthetic', amount: null, limit: null, value: null, removal: null }] }))
  w = render(); await flushPromises()
  expect(w.find('[data-action=open-filing]').exists()).toBe(false)
  expect(w.text()).toContain('nonprofitDppo.taxSavingPreliminary')
  // Oprava je v přiznání: odkaz tam vede a přehled netvrdí, že podání je podporované.
  expect(w.get('[data-action=open-preliminary]').attributes('data-to')).toContain('reports-income-tax')
  expect(w.get('[data-test=not-ready]').text()).toBe('nonprofitDppo.notReadyPreliminary')
  expect(w.findAll('[data-test=operations] [data-check]').map(row => row.attributes('data-severity'))).toEqual(['ok', 'warning', 'warning', 'warning'])
  // Snížení jde uložit i v předběžném stavu.
  api.saveReduction.mockResolvedValue(nativeState({ preliminary: false, invalid_inputs: [] }))
  await w.get('[data-field=reduction]').setValue('80000'); await w.get('[data-field=reduction-evidence]').setValue('Synthetic plan')
  await w.get('[data-action=save-reduction]').trigger('click'); await flushPromises()
  expect(api.saveReduction).toHaveBeenCalledWith(1, 2026, 4, expect.objectContaining({ reduction_kc: 80000 }))
 })
 it('odstraní neplatný uložený vstup jen po potvrzení a převezme přepočtený stav', async () => {
  const removal = { nonprofit: { reduction_kc: 0 } }
  api.profile.mockResolvedValue(legal())
  api.native.mockResolvedValue(nativeState({ preliminary: true, invalid_inputs: [{ kind: 'reduction', id: '', code: 'nonprofit_dppo_reduction_exceeded', message: 'Synthetic', amount: 100000, limit: 80000, value: 100000, removal }] }))
  api.saveInputs.mockResolvedValue(nativeState({ preliminary: false, invalid_inputs: [] }))
  const w = render(); await flushPromises()
  await w.get('[data-test=invalid-input-remove-reduction]').trigger('click')
  expect(api.saveInputs).not.toHaveBeenCalled()
  await w.get('[data-test=invalid-input-confirm-reduction]').trigger('click'); await flushPromises()
  expect(api.saveInputs).toHaveBeenCalledWith(1, 2026, 4, removal)
  expect(w.find('[data-test=invalid-inputs]').exists()).toBe(false)
 })
 it('loads the native result for compute-only state, edits the reduction with a matching proof and offers no filing action', async () => {
  api.profile.mockResolvedValue(legal()); api.native.mockResolvedValue(nativeState())
  const w = render(); await flushPromises()
  expect(api.native).toHaveBeenCalledWith(1, 2026)
  expect(w.find('[data-field=reduction]').exists()).toBe(true)
  expect(w.get('[data-action=save-reduction]').attributes('disabled')).toBeUndefined()
  expect(w.find('[data-action=open-filing]').exists()).toBe(false)
  expect(w.get('[data-check=compute]').attributes('data-severity')).toBe('ok')
  for (const key of ['finalize', 'export_xml', 'submit']) expect(w.get(`[data-check=${key}]`).attributes('data-severity')).not.toBe('ok')
  expect(w.get('[data-check=finalize]').text()).toContain('Synthetic finalize blocked')
  expect(w.get('[data-check=export_xml]').text()).toContain('Synthetic export blocked')
  expect(w.get('[data-check=submit]').text()).toContain('Synthetic submit blocked')
  expect(w.get('[data-check=compute]').text()).toContain('nonprofitDppo.operations.labels.compute')
  expect(w.find('[data-test=operation-message]').exists()).toBe(true)
  w.unmount()
 })
 it('keeps reduction editing disabled without the report write permission', async () => {
  api.profile.mockResolvedValue(legal()); api.native.mockResolvedValue(nativeState())
  const w = render(false); await flushPromises()
  expect(api.native).toHaveBeenCalled()
  expect(w.get('[data-action=save-reduction]').attributes('disabled')).toBeDefined()
  w.unmount()
 })
 it('shows the version and date of the current form when the server provides it', async () => {
  api.profile.mockResolvedValue(legal({ form_manifest: manifest })); api.native.mockResolvedValue(nativeState())
  const w = render(); await flushPromises()
  expect(w.get('[data-test=form-manifest]').text()).toBe('nonprofitDppo.operations.form:{"code":"DPPDP9","version":"2026.1","date":"2026-10-01"}')
  w.unmount()
 })
 it('explains an unpublished form structure for the period and links its official source', async () => {
  const period = { allowed: false, code: 'nonprofit_dppo_form_period_not_supported', message: 'Synthetic period not accepted' }
  api.profile.mockResolvedValue(legal({ form_manifest: { ...manifest, official_source: 'https://example.invalid/structure' }, operations: operations({ finalize: period, export_xml: period, submit: period }) })); api.native.mockResolvedValue(nativeState())
  const w = render(); await flushPromises()
  expect(w.get('[data-test=form-period-unsupported]').text()).toContain('nonprofitDppo.operations.form_period_hint')
  expect(w.get('[data-test=form-period-source]').attributes('href')).toBe('https://example.invalid/structure')
  w.unmount()
  api.profile.mockResolvedValue(legal({ form_manifest: manifest })); api.native.mockResolvedValue(nativeState())
  const other = render(); await flushPromises()
  expect(other.find('[data-test=form-period-unsupported]').exists()).toBe(false)
  other.unmount()
 })
 it.each([
  ['compute operation blocked', { operations: operations({ compute: blocked('Synthetic compute blocked') }) }],
  ['calculation not ready while legacy filing flag is set', { calculation_ready: false, filing_ready: true }],
  ['native timeframe unsupported', { native_dppo: false }]
 ])('does not call the native endpoint when %s', async (_name, caps) => {
  api.profile.mockResolvedValue(legal(caps))
  const w = render(); await flushPromises()
  expect(api.native).not.toHaveBeenCalled()
  expect(w.find('[data-field=reduction]').exists()).toBe(false)
  expect(w.find('[data-action=open-filing]').exists()).toBe(false)
  w.unmount()
 })
 it('shows the server message of a blocked compute operation', async () => {
  api.profile.mockResolvedValue(legal({ operations: operations({ compute: blocked('Synthetic compute blocked') }) }))
  const w = render(); await flushPromises()
  expect(w.get('[data-check=compute]').attributes('data-severity')).not.toBe('ok')
  expect(w.get('[data-check=compute]').text()).toContain('Synthetic compute blocked')
  w.unmount()
 })
 it.each([
  ['period', { podklady: { accounting_decree: '504', period: { ...period, id: 99 } } }],
  ['year', { return: { type: 'po', year: 2025, inputs: {}, status: 'draft', row_version: 4 } }],
  ['proof', { nonprofit_filing_proof_hash: undefined }]
])('offers neither reduction editing nor filing for a native result with mismatching %s', async (_name, over) => {
  api.profile.mockResolvedValue(legal({ filing_ready: true, operations: operations({ finalize: { allowed: true, code: null, message: null } }) })); api.native.mockResolvedValue(nativeState(over))
  const w = render(); await flushPromises()
  expect(api.native).toHaveBeenCalled()
  expect(w.find('[data-action=open-filing]').exists()).toBe(false)
  const save = w.find('[data-action=save-reduction]')
  expect(!save.exists() || save.attributes('disabled') !== undefined).toBe(true)
  w.unmount()
 })
 it('opens filing only when filing is ready and finalization is allowed', async () => {
  api.profile.mockResolvedValue(legal({ filing_ready: true, operations: operations({ finalize: { allowed: true, code: null, message: null } }) })); api.native.mockResolvedValue(nativeState())
  const ready = render(); await flushPromises()
  expect(JSON.parse(ready.get('[data-action=open-filing]').attributes('data-to')!)).toEqual({ name: 'reports-income-tax', query: { type: 'po', year: '2026', tab: 'nahled' } })
  ready.unmount()
  api.profile.mockResolvedValue(legal({ filing_ready: true })); api.native.mockResolvedValue(nativeState())
  const finalizeBlocked = render(); await flushPromises()
  expect(finalizeBlocked.find('[data-action=open-filing]').exists()).toBe(false)
  expect(finalizeBlocked.get('[data-action=save-reduction]').attributes('disabled')).toBeUndefined()
  finalizeBlocked.unmount()
 })
})
