import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import { beforeEach, expect, it, vi } from 'vitest'
import type { NonprofitDppoStatus } from '../nonprofitDppoStatus'
import View from '@/views/NonprofitDppoView.vue'

const mocks = vi.hoisted(() => ({ query: {} as Record<string, string>, assessment: null as unknown, openStep: vi.fn(), can: vi.fn() }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: mocks.query }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: ref('cs'), t: (key: string) => key, te: () => false }) }))
vi.mock('@/api/closing', () => ({ closingApi: {} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 1 }, csrfToken: 'synthetic', can: mocks.can }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 22 }) }))
vi.mock('../NonprofitDppoWorkspace.vue', () => ({ default: defineComponent({ name: 'WorkspaceStub', props: ['stepTodo', 'currentStep'], emits: ['status', 'period', 'step'],
  setup: (_, { slots, expose }) => { expose({ openStep: mocks.openStep }); return () => h('div', slots.progress?.({ selected: null })) } }) }))

function status(period: number, extra: Partial<NonprofitDppoStatus> = {}): NonprofitDppoStatus {
  return { supplier: 22, period: { id: period, status: 'open', fiscal_year: 2025 } as never, locked: false, loading: false, profile: { id: 1 } as never, profileError: false,
    readiness: { reload: false, checked: false, calculationReady: false, steps: [] }, acceptance: { accepted: false, stale: false, can_change: true } as never, acceptanceError: false, acceptanceHelps: true,
    filingReady: false, assessment: mocks.assessment as never, outdated: false, finalized: false, reduction: 0, savings: false, savingsFailed: false, savingsUsed: null, unsaved: [], formPeriodUnsupported: false, returnBlock: null, ...extra }
}
const head = (value: 'confirmed' | 'withdrawn' | null) => ({ assessment_id: value && 4, revision_no: value ? 2 : 0, status: value, legal_status: { kind: null, unprovable: false, conflict: value === 'confirmed' ? false : null, manual: false } }) as NonprofitDppoStatus['assessment']
async function render(first: NonprofitDppoStatus) {
  const w = mount(View, { global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } } })
  const send = async (value: NonprofitDppoStatus) => { w.getComponent({ name: 'WorkspaceStub' }).vm.$emit('status', value); await flushPromises() }
  await send(first)
  return { w, send, state: (key: string) => w.get(`[data-step="${key}"]`).attributes('data-status') }
}
beforeEach(() => { vi.resetAllMocks(); mocks.query = {}; mocks.assessment = null; mocks.can.mockReturnValue(true) })

it('tells a prepared return from a finished one', async () => {
  mocks.assessment = head('confirmed')
  const prepared = { filingReady: true, acceptance: { accepted: true, stale: false, can_change: true } as never, readiness: { reload: false, checked: true, calculationReady: true, steps: [] } }
  const { send, state } = await render(status(7, prepared))
  expect([state('assessment'), state('return')]).toEqual(['done', 'ready'])
  await send(status(7, { ...prepared, finalized: true }))
  expect(state('return')).toBe('done')
})

it('lists the steps of this page and opens them without buttons of its own', async () => {
  mocks.assessment = head(null)
  const { w, state } = await render(status(7))
  expect(w.findAll('[data-step]').map(row => row.attributes('data-step'))).toEqual(['profile', 'assessment', 'readiness', 'reduction', 'acceptance', 'return'])
  expect(state('assessment')).toBe('todo')
  // Tlačítka má panel kroku, seznam jen přepíná.
  expect(w.findAll('[data-action]')).toHaveLength(0)
  for (const key of ['assessment', 'profile', 'return']) await w.get(`[data-step="${key}"] [data-row]`).trigger('click')
  expect(mocks.openStep.mock.calls).toEqual([['assessment'], ['profile'], ['return']])
})

it('tells the page which step is next, also while it waits for data', async () => {
  mocks.assessment = head(null)
  const { w, send } = await render(status(7))
  const current = () => w.getComponent({ name: 'WorkspaceStub' }).props('currentStep')
  expect(current()).toBe('assessment')
  await send(status(7, { loading: true }))
  expect(current()).toBe('loading')
  await send(status(7, { assessment: head('confirmed') }))
  expect(current()).toBe('readiness')
  // Zastaralá data krok nemění: rozepsaný formulář by zmizel z očí.
  await send(status(7, { outdated: true, profile: null }))
  expect(current()).toBe('readiness')
  await send(status(7, { returnBlock: { code: 'nonprofit_legal_profile_framework_required', message: 'x' } }))
  expect(current()).toBeNull()
})

it('offers the savings step only with a source and marks unsaved work and the entered reduction', async () => {
  mocks.assessment = head('confirmed')
  const { w, state } = await render(status(7, { savings: true, reduction: 200000, unsaved: ['acceptance'] }))
  expect(state('savings')).toBe('optional')
  expect(w.get('[data-step="reduction"]').text()).toContain('200')
  expect(w.get('[data-step="acceptance"]').text()).toContain('nonprofitTaxProgress.notes.unsaved')
  expect(w.get('[data-step="profile"]').text()).not.toContain('nonprofitTaxProgress.notes.unsaved')
})

it('tells how much of the saving is used and leaves an unread reduction unverified', async () => {
  mocks.assessment = head('confirmed')
  const { w, send, state } = await render(status(7, { savings: true, savingsUsed: { used: 1500000, remaining: 600000 }, reduction: null }))
  expect([state('savings'), state('reduction')]).toEqual(['optional', 'unknown'])
  expect(w.get('[data-step="savings"]').text()).toContain('nonprofitTaxProgress.notes.savings.partly')
  await send(status(7, { savings: true, savingsUsed: { used: 2100000, remaining: 0 } }))
  expect([state('savings'), state('reduction')]).toEqual(['done', 'optional'])
  expect(w.get('[data-step="savings"]').text()).toContain('nonprofitTaxProgress.notes.savings.used')
})

it('gives the page the assessment to do exactly when the box shows it', async () => {
  const { w, send, state } = await render(status(7))
  const load = async (assessment: NonprofitDppoStatus['assessment'], extra: Partial<NonprofitDppoStatus> = {}) => {
    await send(status(7, { assessment, ...extra }))
    return [w.getComponent({ name: 'WorkspaceStub' }).props('stepTodo'), state('assessment')]
  }
  // Dokud se hlava načítá, nebo se nenačetla, zůstává dosavadní chování.
  expect(await load(null)).toEqual([null, 'unknown'])
  expect(await load(head(null))).toEqual(['assessment', 'todo'])
  expect(await load(head('confirmed'))).toEqual([null, 'done'])
  const legal = (extra: object) => { const value = head('confirmed') as unknown as { legal_status: object }; return { ...value, legal_status: { ...value.legal_status, ...extra } } as unknown as ReturnType<typeof head> }
  expect(await load(legal({ conflict: true }))).toEqual(['assessment', 'todo'])
  expect(await load(legal({ conflict: null }))).toEqual([null, 'unknown'])
  expect(await load(legal({ conflict: null, unprovable: true }))).toEqual(['profile', 'unknown'])
  expect(await load(head('withdrawn'))).toEqual(['assessment', 'todo'])
  // V uzavřeném období potvrdit nejde a bez profilu je dřív na řadě profil.
  expect(await load(head(null), { period: { id: 7, status: 'closed', fiscal_year: 2025 } as never })).toEqual([null, 'unavailable'])
  expect(await load(head(null), { profile: null })).toEqual(['profile', 'waiting'])
})

it('hides the box while a period loads and leaves the steps unverified while the page holds outdated data', async () => {
  mocks.assessment = head(null)
  const { w, send, state } = await render(status(7))
  expect(state('assessment')).toBe('todo')
  await send(status(8, { loading: true, profile: null }))
  expect(w.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
  await send(status(8, { outdated: true }))
  expect(new Set(w.findAll('[data-step]').map(row => row.attributes('data-status')))).toEqual(new Set(['unknown']))
  await send(status(8))
  expect(state('assessment')).toBe('todo')
})

it('returns to the assessment when the readiness check finds changed sources, never by the year of the form', async () => {
  mocks.assessment = head('confirmed')
  const checked = (extra: Partial<NonprofitDppoStatus>) => status(7, { readiness: { reload: false, checked: true, calculationReady: false,
    steps: [{ step: 'sources', status: 'failed', code: 'x', message: 'Podklady se změnily.' } as never] }, ...extra })
  const { w, send, state } = await render(checked({}))
  expect(state('assessment')).toBe('todo')
  expect(w.get('[data-step="assessment"]').text()).toContain('nonprofitTaxProgress.notes.problem')
  await send(status(7, { formPeriodUnsupported: true, returnBlock: { code: 'x', message: null } }))
  expect(state('return')).toBe('unavailable')
})

it('leaves the steps unverified when their data cannot be read and offers no cards without the profile', async () => {
  const { w, send, state } = await render(status(7, { acceptance: null, acceptanceError: true }))
  expect([state('assessment'), state('acceptance'), state('return')]).toEqual(['unknown', 'unknown', 'unknown'])
  await send(status(7, { profile: null, profileError: true }))
  expect(w.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
})

it('does not send a profile refused by the server back to the assessment', async () => {
  mocks.assessment = head(null)
  mocks.query = { rejected_profile: '1' }
  const { w, send, state } = await render(status(7))
  expect(w.text()).not.toContain('legal_profile failed')
  expect([state('profile'), state('assessment')]).toEqual(['todo', 'waiting'])
  // Stejný krok nabídne i hlavní akce plochy.
  expect(w.getComponent({ name: 'WorkspaceStub' }).props('stepTodo')).toBe('profile')
  // Nově potvrzený profil má jinou revizi, starý odkaz ho už nezpochybní.
  await send(status(7, { profile: { id: 2 } as never }))
  expect([state('profile'), state('assessment')]).toEqual(['done', 'todo'])
  await send(status(7, { profile: { id: 2 } as never, readiness: { reload: false, checked: true, calculationReady: false, steps: [{ step: 'legal_profile', status: 'failed', code: 'x', message: 'Profil neplatí.' } as never] } }))
  expect(w.get('[data-step="profile"]').text()).toContain('nonprofitTaxProgress.notes.problem')
})

it('looks at the profile step of the readiness, whatever else has failed', async () => {
  mocks.assessment = head(null)
  mocks.query = { rejected_profile: '1' }
  const step = (key: string, value: string) => ({ step: key, status: value, code: 'x', message: key + ' ' + value } as never)
  const checked = (...steps: never[]) => status(7, { readiness: { reload: false, checked: true, calculationReady: false, steps } })
  const { w, send, state } = await render(checked(step('sources', 'failed'), step('legal_profile', 'failed')))
  expect(w.get('[data-step="profile"]').text()).toContain('nonprofitTaxProgress.notes.profile.unavailable')
  expect([state('profile'), state('assessment')]).toEqual(['todo', 'waiting'])
  // Profil prošel, odkaz z adresy ho už nezpochybní.
  await send(checked(step('sources', 'failed'), step('legal_profile', 'ok')))
  expect([state('profile'), state('assessment')]).toEqual(['done', 'todo'])
  // Platí to i po novém načtení, které výsledek ověření zahodí.
  await send(status(7, { loading: true }))
  await send(status(7))
  expect([state('profile'), state('assessment')]).toEqual(['done', 'todo'])
})

it('knows that finalizing the return is a right of its own', async () => {
  mocks.assessment = head('confirmed')
  mocks.can.mockImplementation((permission: string) => permission !== 'reports.finalize')
  const { w, state } = await render(status(7, { filingReady: true, acceptance: { accepted: true, stale: false, can_change: true } as never, readiness: { reload: false, checked: true, calculationReady: true, steps: [] } }))
  expect(state('return')).toBe('ready')
  expect(w.find('[data-step="return"] [data-action]').exists()).toBe(false)
  expect(w.get('[data-step="return"]').text()).toContain('nonprofitTaxProgress.who.finalize')
})

it('shows no steps for a period in another accounting framework', async () => {
  mocks.assessment = head(null)
  const { w } = await render(status(7, { returnBlock: { code: 'nonprofit_legal_profile_framework_required', message: 'x' } }))
  expect(w.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
})

it('waits with the steps while the page is locked', async () => {
  mocks.assessment = head('confirmed')
  const { w, send } = await render(status(7, { locked: true }))
  const row = () => w.get('[data-step="readiness"] [data-row]')
  expect(row().attributes('disabled')).toBeDefined()
  await send(status(7))
  expect(row().attributes('disabled')).toBeUndefined()
})

it('returns incomplete sources to the assessment and return data to the readiness', async () => {
  mocks.assessment = head('confirmed')
  const failed = (step: string, code: string) => status(7, { readiness: { reload: false, checked: true, calculationReady: false, steps: [{ step, status: 'failed', code, message: 'Synthetic ' + step } as never] } })
  const { w, send, state } = await render(failed('sources', 'nonprofit_dppo_sources_incomplete'))
  expect(state('assessment')).toBe('todo')
  expect(w.get('[data-step="assessment"]').text()).toContain('nonprofitTaxProgress.notes.problem')
  await send(failed('return_data', 'x'))
  expect([state('assessment'), state('readiness')]).toEqual(['done', 'todo'])
  expect(w.get('[data-step="readiness"]').text()).toContain('nonprofitTaxProgress.notes.readinessFailed')
})
