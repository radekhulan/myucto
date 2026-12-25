import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import { beforeEach, expect, it, vi } from 'vitest'
import type { NonprofitDppoStatus } from '../nonprofitDppoStatus'
import View from '@/views/NonprofitDppoView.vue'

const mocks = vi.hoisted(() => ({ query: {} as Record<string, string>, assessment: null as unknown, focusCard: vi.fn(), checkReadiness: vi.fn(), openAcceptance: vi.fn(), can: vi.fn() }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: mocks.query }), useRouter: () => ({ replace: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: ref('cs'), t: (key: string) => key, te: () => false }) }))
vi.mock('@/api/closing', () => ({ closingApi: {} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 1 }, csrfToken: 'synthetic', can: mocks.can }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 22 }) }))
vi.mock('../NonprofitDppoWorkspace.vue', () => ({ default: defineComponent({ name: 'WorkspaceStub', props: ['stepTodo'], emits: ['status', 'period'],
  setup: (_, { slots, expose }) => { expose({ focusCard: mocks.focusCard, checkReadiness: mocks.checkReadiness, openAcceptance: mocks.openAcceptance }); return () => h('div', slots.progress?.()) } }) }))

function status(period: number, extra: Partial<NonprofitDppoStatus> = {}): NonprofitDppoStatus {
  return { supplier: 22, period: { id: period, status: 'open', fiscal_year: 2025 } as never, locked: false, loading: false, profile: { id: 1 } as never, profileError: false,
    readiness: { checked: false, calculationReady: false, steps: [] }, acceptance: { accepted: false, stale: false, can_change: true } as never, acceptanceError: false, acceptanceHelps: true,
    filingReady: false, assessment: mocks.assessment as never, outdated: false, finalized: false, formPeriodUnsupported: false, returnBlock: null, ...extra }
}
const head = (value: 'confirmed' | 'withdrawn' | null) => ({ assessment_id: value && 4, revision_no: value ? 2 : 0, status: value }) as NonprofitDppoStatus['assessment']
async function render(first: NonprofitDppoStatus) {
  const w = mount(View, { global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } } })
  const send = async (value: NonprofitDppoStatus) => { w.getComponent({ name: 'WorkspaceStub' }).vm.$emit('status', value); await flushPromises() }
  await send(first)
  return { w, send, state: (key: string) => w.get(`[data-step="${key}"]`).attributes('data-status') }
}
beforeEach(() => { vi.resetAllMocks(); mocks.query = {}; mocks.assessment = null; mocks.can.mockReturnValue(true) })

it('tells a prepared return from a finished one', async () => {
  mocks.assessment = head('confirmed')
  const prepared = { filingReady: true, acceptance: { accepted: true, stale: false, can_change: true } as never, readiness: { checked: true, calculationReady: true, steps: [] } }
  const { send, state } = await render(status(7, prepared))
  expect([state('assessment'), state('return')]).toEqual(['done', 'ready'])
  await send(status(7, { ...prepared, finalized: true }))
  expect(state('return')).toBe('done')
})

it('leads to the assessment of the same period and to the cards of this page', async () => {
  mocks.assessment = head(null)
  const { w, state } = await render(status(7))
  expect(state('assessment')).toBe('todo')
  expect(w.find('[data-step="draft"]').exists()).toBe(false)
  expect(JSON.parse(w.get('[data-step="assessment"] a[data-action]').attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '7' } })
  await w.get('[data-step="return"] [data-action]').trigger('click')
  expect(mocks.focusCard).toHaveBeenCalledWith('readiness')
  // Klik na řádek kroku jen ukáže kartu a nic neověřuje.
  mocks.checkReadiness.mockClear()
  for (const key of ['profile', 'return']) await w.get(`[data-step="${key}"] [data-row]`).trigger('click')
  expect(mocks.focusCard.mock.calls.slice(1)).toEqual([['profile'], ['filing']])
  expect(mocks.checkReadiness).not.toHaveBeenCalled()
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
  expect(await load(head('withdrawn'))).toEqual(['assessment', 'todo'])
  // V uzavřeném období potvrdit nejde a bez profilu je dřív na řadě profil.
  expect(await load(head(null), { period: { id: 7, status: 'closed', fiscal_year: 2025 } as never })).toEqual([null, 'unavailable'])
  expect(await load(head(null), { profile: null })).toEqual(['profile', 'waiting'])
})

it('hides the box while a period loads and while the page holds outdated data', async () => {
  mocks.assessment = head(null)
  const { w, send, state } = await render(status(7))
  expect(state('assessment')).toBe('todo')
  for (const hidden of [{ loading: true, profile: null }, { outdated: true }]) {
    await send(status(8, hidden))
    expect(w.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
  }
  await send(status(8))
  expect(state('assessment')).toBe('todo')
})

it('returns to the assessment when the readiness check finds changed sources, never by the year of the form', async () => {
  mocks.assessment = head('confirmed')
  const checked = (extra: Partial<NonprofitDppoStatus>) => status(7, { readiness: { checked: true, calculationReady: false,
    steps: [{ step: 'sources', status: 'failed', code: 'x', message: 'Podklady se změnily.' } as never] }, ...extra })
  const { w, send, state } = await render(checked({}))
  expect(state('assessment')).toBe('todo')
  expect(w.get('[data-step="assessment"]').text()).toContain('Podklady se změnily.')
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
  expect([state('profile'), state('assessment')]).toEqual(['todo', 'waiting'])
  // Stejný krok nabídne i hlavní akce plochy.
  expect(w.getComponent({ name: 'WorkspaceStub' }).props('stepTodo')).toBe('profile')
  await w.get('[data-step="profile"] [data-action]').trigger('click')
  expect(mocks.focusCard).toHaveBeenCalledWith('profile')
  // Nově potvrzený profil má jinou revizi, starý odkaz ho už nezpochybní.
  await send(status(7, { profile: { id: 2 } as never }))
  expect([state('profile'), state('assessment')]).toEqual(['done', 'todo'])
  await send(status(7, { profile: { id: 2 } as never, readiness: { checked: true, calculationReady: false, steps: [{ step: 'legal_profile', status: 'failed', code: 'x', message: 'Profil neplatí.' } as never] } }))
  expect(w.get('[data-step="profile"]').text()).toContain('Profil neplatí.')
})

it('looks at the profile step of the readiness, whatever else has failed', async () => {
  mocks.assessment = head(null)
  mocks.query = { rejected_profile: '1' }
  const step = (key: string, value: string) => ({ step: key, status: value, code: 'x', message: key + ' ' + value } as never)
  const checked = (...steps: never[]) => status(7, { readiness: { checked: true, calculationReady: false, steps } })
  const { w, send, state } = await render(checked(step('sources', 'failed'), step('legal_profile', 'failed')))
  expect(w.get('[data-step="profile"]').text()).toContain('legal_profile failed')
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
  const { w, state } = await render(status(7, { filingReady: true, acceptance: { accepted: true, stale: false, can_change: true } as never, readiness: { checked: true, calculationReady: true, steps: [] } }))
  expect(state('return')).toBe('ready')
  expect(w.find('[data-step="return"] [data-action]').exists()).toBe(false)
  expect(w.get('[data-step="return"]').text()).toContain('nonprofitTaxProgress.who.finalize')
})

it('shows no steps for a period in another accounting framework', async () => {
  mocks.assessment = head(null)
  const { w } = await render(status(7, { returnBlock: { code: 'nonprofit_legal_profile_framework_required', message: 'x' } }))
  expect(w.find('[data-test="nonprofit-tax-progress"]').exists()).toBe(false)
})

it('waits with the actions while the page is locked', async () => {
  mocks.assessment = head('confirmed')
  const { w, send } = await render(status(7, { locked: true }))
  const button = () => w.get('[data-action="readiness"]')
  expect(button().attributes('disabled')).toBeDefined()
  await send(status(7, { acceptance: null, acceptanceError: true }))
  expect(button().attributes('disabled')).toBeUndefined()
})

it('opens the acceptance form and the return itself, not a card without a button', async () => {
  mocks.assessment = head('confirmed')
  const readiness = { checked: true, calculationReady: true, steps: [] }
  const { w, send } = await render(status(7, { readiness }))
  await w.get('[data-action="acceptance"]').trigger('click')
  expect(mocks.openAcceptance).toHaveBeenCalledTimes(1)
  expect(mocks.focusCard).not.toHaveBeenCalled()
  // Nenačtenou akceptaci jde zopakovat jen v kartě.
  await send(status(7, { readiness, acceptance: null, acceptanceError: true }))
  expect(w.find('[data-action="acceptance"]').exists()).toBe(false)
  await w.get('[data-step="acceptance"] [data-row]').trigger('click')
  expect(mocks.focusCard).toHaveBeenCalledWith('filing')
  // Odmítnutý výpočet: akceptace nepomůže, důvod je na kartě Přiznání.
  await send(status(7, { readiness, acceptanceHelps: false }))
  expect(w.find('[data-action="acceptance"]').exists()).toBe(false)
  expect(w.get('[data-step="return"] [data-action]').text()).toBe('nonprofitTaxProgress.actions.filingState')
  const accepted = { accepted: true, stale: false, can_change: true } as never
  await send(status(7, { readiness, acceptance: accepted }))
  expect(w.get('[data-action="filing"]').text()).toBe('nonprofitTaxProgress.actions.filingState')
  await send(status(7, { readiness, acceptance: accepted, filingReady: true }))
  const link = w.get('a[data-action="filing"]')
  expect(link.text()).toBe('nonprofitDppo.openFiling')
  expect(JSON.parse(link.attributes('data-to')!)).toEqual({ name: 'reports-income-tax', query: { type: 'po', year: '2025', tab: 'nahled' } })
})

it('leads incomplete sources to the rows and the acceptance to the readiness check first', async () => {
  mocks.assessment = head('confirmed')
  const { w, send, state } = await render(status(7))
  expect(state('acceptance')).toBe('todo')
  await w.get('[data-step="acceptance"] [data-action]').trigger('click')
  expect(mocks.focusCard).toHaveBeenCalledWith('readiness')
  // Karta před prvním ověřením nemá vlastní tlačítko: samotný přesun na ni by nikam nevedl.
  expect(mocks.checkReadiness).toHaveBeenCalledTimes(1)
  await send(status(7, { readiness: { checked: true, calculationReady: false, steps: [{ step: 'return_data', status: 'failed', code: 'x', message: 'x' } as never] } }))
  await w.get('[data-step="acceptance"] [data-action]').trigger('click')
  expect(mocks.focusCard).toHaveBeenCalledTimes(2)
  expect(mocks.checkReadiness).toHaveBeenCalledTimes(1)
  await send(status(7, { readiness: { checked: true, calculationReady: false, steps: [{ step: 'sources', status: 'failed', code: 'nonprofit_dppo_sources_incomplete', message: 'Chybí členění.' } as never] } }))
  expect(state('dimensions')).toBe('todo')
  expect(state('decisions')).toBe('unknown')
})
