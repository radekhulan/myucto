import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { reactive, ref } from 'vue'
import View from '@/views/NonprofitDppoView.vue'

/** Skutečná stránka i s plochou: seznam kroků a hlavní tlačítko počítá každý jiný kód a nesmí si odporovat. */
const api = vi.hoisted(() => ({ periods: vi.fn(), profile: vi.fn(), savings: vi.fn(), native: vi.fn(), readiness: vi.fn(), acceptance: vi.fn() }))
const j6 = vi.hoisted(() => ({ sourceFindings: vi.fn(), history: vi.fn() }))
const denied = vi.hoisted(() => ({ rights: [] as string[] }))
const route = vi.hoisted(() => ({ query: {} as Record<string, string> }))
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: api }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: j6 }))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDiscardChanges: () => Promise.resolve(true) }))
vi.mock('@/composables/useIsPhone', () => ({ useIsPhone: () => ref(false) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyWhole: String, formatDate: String }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 1 }, csrfToken: 'synthetic', can: (key: string, access: string) => !denied.rights.includes(`${key}:${access}`) }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('vue-router', () => { const live = reactive(route); return { RouterLink: { props: ['to'], template: '<a><slot /></a>' }, onBeforeRouteLeave: () => undefined, onBeforeRouteUpdate: () => undefined,
  useRoute: () => live, useRouter: () => ({ replace: ({ query }: { query: Record<string, string> }) => { live.query = query; return Promise.resolve() } }) } })
vi.mock('vue-i18n', () => ({ useI18n: () => ({ te: () => false, t: (key: string) => key, locale: ref('cs') }) }))

const period = (year: number, status = 'open') => ({ id: year, supplier_id: 1, fiscal_year: year, starts_on: `${year}-01-01`, ends_on: `${year}-12-31`, status, closed_at: null, created_at: '' })
const profile = { id: 3, period_id: 2025, revision_no: 1, previous_id: null, profile: { kind: 'narrow_vpp', entity_type: 'association', main_activity_nonbusiness: true, evidence: 'Synthetic evidence', legal_basis: 'Synthetic basis' }, record_hash: 'h', reason: 'r', created_by: 1 }
const NOT_ACCEPTED = { allowed: false, code: 'nonprofit_dppo_calculation_not_accepted', message: 'Synthetic acceptance needed' }
const YES = { allowed: true, code: null, message: null }
const operations = (finalize: object = NOT_ACCEPTED) => ({ compute: YES, finalize, export_xml: finalize, submit: finalize })
const caps = (over: object = {}) => ({ can_confirm: true, session_only: true, native_dppo: true, calculation_ready: null, readiness_checked: false, filing_ready: false, can_edit_reduction: true, preparation_findings: [], readiness_steps: [], operations: operations(), form_manifest: null, ...over })
const overview = (p = period(2025), latest: object | null = profile, over: object = {}) => ({ period: p, latest, kinds: ['narrow_vpp'], entity_types: ['association'], capabilities: caps(over) })
const STEPS = ['sources', 'legal_profile', 'profile_match', 'return_data']
const failure = (step: string, code: string, message = 'Synthetic server text') => caps({ readiness_checked: true, calculation_ready: false, readiness_steps: STEPS.map(s => s === step ? { step: s, status: 'failed', code, message } : { step: s, status: 'not_evaluated', code: null, message: null }), preparation_findings: [{ code, message }] })
const ready = (over: object = {}) => caps({ readiness_checked: true, calculation_ready: true, readiness_steps: STEPS.map(step => ({ step, status: 'ok', code: null, message: null })), preparation_findings: [{ code: NOT_ACCEPTED.code, message: NOT_ACCEPTED.message }], ...over })
const acceptance = (over: object = {}) => ({ accepted: false, stale: false, head: null, binding: { ruleset: 'r', form_code: 'dppdp9', form_version: '1', xsd_sha256: 'x' }, history: [], can_change: true, ...over })
const nativeState = (over: object = {}, addback = 0) => ({ return: { type: 'po', year: 2025, inputs: {}, status: 'draft', row_version: 4 }, podklady: { accounting_decree: '504', period: period(2025) }, nonprofit_filing_proof_hash: 'proof', computed: { nonprofit: { filing_obligation: { required: true, legal_basis: 'Synthetic law', unused_reduction_addback_kc: addback }, saving: { saving_kc: 21000 } } }, ...over })
const saving = (from: number, over: object = {}) => ({ source: { id: from * 10, period_id: from, snapshot_id: 1, reduction_kc: 1000, saving_cents: '21000', basis: { period: period(from), legal_profile: { profile: { kind: 'narrow_vpp', entity_type: 'association' } } }, record_hash: 's' }, events: [], remaining_cents: '21000', void: false, head_hash: 'head', next_period: period(from + 1), eligibility: { ready: true, code: null, message: null }, eligible_costs: [], ...over })
const savings = (...sources: object[]) => ({ capabilities: { can_confirm: true, session_only: true }, sources })
const head = (state: string | null, revision = 1) => ({ head: { assessment_id: state && 4, revision_no: revision, status: state }, rows: [], after: null })
let w: VueWrapper
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-03-01T12:00:00Z') })
  vi.resetAllMocks(); route.query = { period: '2025' }; denied.rights = []
  api.periods.mockResolvedValue([period(2026), period(2025)])
  api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id))))
  api.savings.mockResolvedValue(savings()); api.acceptance.mockResolvedValue(acceptance()); api.native.mockResolvedValue(nativeState())
  j6.sourceFindings.mockResolvedValue({ line_count: 0, source: { finding_count: 0 }, groups: [] }); j6.history.mockResolvedValue(head('confirmed'))
})
afterEach(() => { w.unmount(); vi.useRealTimers() })

const READER = ['accounting.periods.close:write', 'reports:write', 'accounting:write', 'accounting.periods.manage:write', 'reports.finalize:write']
const closed = () => { api.periods.mockResolvedValue([period(2026), period(2025, 'closed')]) }
const profileIs = (latest: object | null, status = 'open', over: object = {}) => { api.profile.mockResolvedValue(overview(period(2025, status), latest, over)) }
const unsupported = { compute: { allowed: false, code: 'nonprofit_dppo_ruleset_not_supported', message: 'Synthetic unsupported' }, finalize: { allowed: false, code: 'x', message: 'x' } }
/** Stav, výsledek ověření (null = neověřovat), krok na řadě (null = žádný) a zda v něm stojí plné tlačítko. */
const CASES: [string, () => void, object | null, string | null, boolean][] = [
  ['nic neověřeno', () => undefined, null, 'readiness', true],
  ['chybí profil', () => profileIs(null), null, 'profile', true],
  ['chybí posouzení', () => j6.history.mockResolvedValue(head(null)), null, 'assessment', true],
  ['čtenář bez posouzení', () => { j6.history.mockResolvedValue(head(null)); denied.rights = READER }, null, 'assessment', false],
  ['uzavřené období bez posouzení', () => { closed(); profileIs(profile, 'closed'); j6.history.mockResolvedValue(head(null)) }, null, null, false],
  ['nepodporované období bez profilu', () => profileIs(null, 'open', { operations: unsupported }), null, null, false],
  ['nepodporované období s profilem', () => profileIs(profile, 'open', { operations: unsupported }), null, null, false],
  ['neúplné členění', () => undefined, failure('sources', 'nonprofit_dppo_sources_incomplete'), 'assessment', true],
  ['posouzení neodpovídá profilu', () => undefined, failure('profile_match', 'x'), 'assessment', true],
  ['odmítnutý profil', () => undefined, failure('legal_profile', 'x'), 'profile', true],
  ['chyba údajů přiznání', () => undefined, failure('return_data', 'x'), 'readiness', true],
  ['výpočet se nenačetl', () => api.native.mockRejectedValue(new Error('offline')), ready(), 'readiness', true],
  ['čeká na akceptaci', () => undefined, ready(), 'acceptance', true],
  ['akceptuje někdo jiný', () => api.acceptance.mockResolvedValue(acceptance({ can_change: false })), ready(), 'acceptance', false],
  ['stav akceptace se nenačetl', () => api.acceptance.mockRejectedValue(new Error('offline')), ready(), 'acceptance', false],
  ['předběžný výpočet', () => api.native.mockResolvedValue(nativeState({ preliminary: true })), ready(), 'return', false],
  ['připravené přiznání', () => api.acceptance.mockResolvedValue(acceptance({ accepted: true })), ready({ filing_ready: true, preparation_findings: [], operations: operations(YES) }), 'return', true],
]
describe('seznam kroků a hlavní tlačítko', () => {
  it.each(CASES)('%s', async (_name, prepare, result, todo, main) => {
    prepare()
    w = mount(View, { attachTo: document.body }); await flushPromises()
    if (result) {
      api.readiness.mockResolvedValue({ period: period(2025), capabilities: result })
      await w.findAll('button').find(b => b.text() === 'nonprofitDppo.checkReadiness')!.trigger('click'); await flushPromises()
    }
    const current = w.findAll('[data-status=todo], [data-status=ready]').map(row => row.attributes('data-step'))
    expect(current).toEqual(todo ? [todo] : [])
    for (const key of ['profile', 'assessment', 'readiness', 'reduction', 'acceptance', 'return']) {
      await w.get(`li[data-step=${key}] [data-row]`).trigger('click'); await flushPromises()
      const panel = w.get(`article[data-step=${key}]`)
      expect((panel.element as HTMLElement).style.display, key).not.toBe('none')
      const filled = panel.findAll('a, button').filter(b => /(^|\s)bg-(primary|success|warning|danger)-(500|600|700)(\s|$)/.test(b.classes().join(' ')))
      // Připravenost smí mít plnou opravu u řádku, který ověření zastavil.
      if (key === todo) expect(filled.length, key).toBe(main ? 1 : 0)
      else if (!(key === 'readiness' && panel.find('[data-severity=error]').exists())) expect(filled.length, key).toBe(0)
    }
  })
})
