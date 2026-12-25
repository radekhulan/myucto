import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { ref } from 'vue'
import ActionBar from '@/components/ui/ActionBar.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import ReductionEditor from '../NonprofitDppoReductionEditor.vue'
import Workspace from '../NonprofitDppoWorkspace.vue'
import type { NonprofitDppoStatus } from '../nonprofitDppoStatus'

const api = vi.hoisted(() => ({ periods: vi.fn(), profile: vi.fn(), savings: vi.fn(), native: vi.fn(), confirmProfile: vi.fn(), previewUse: vi.fn(), confirmUse: vi.fn(), readiness: vi.fn(), acceptance: vi.fn(), changeAcceptance: vi.fn(), saveReduction: vi.fn(), previewReverse: vi.fn(), saveInputs: vi.fn() }))
const j6 = vi.hoisted(() => ({ sourceFindings: vi.fn(), history: vi.fn() }))
const discard = vi.hoisted(() => vi.fn())
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: api }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: j6 }))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDiscardChanges: discard }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyWhole: String, formatDate: String }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ te: () => false, t: (key: string, named?: Record<string, unknown>) => named ? `${key}:${JSON.stringify(named)}` : key, locale: ref('cs') }) }))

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
const RouterLink = { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' }
const props = { supplier: 1, canManage: true, canEditReturn: true, canWriteAccounting: true, canReadReports: true, canCreatePeriod: true }
let w: VueWrapper
async function open(over: object = {}) { w = mount(Workspace, { props: { ...props, ...over }, global: { stubs: { RouterLink } }, attachTo: document.body }); await flushPromises(); return w }
const card = (step: string) => w.get(`article[data-step="${step}"]`)
const bar = () => w.findAllComponents(ActionBar)[0]!
/** Plné tlačítko pozná podle výplně; počítají se i odkazy a tlačítka mimo lištu akcí. */
const filled = () => w.findAll('a, button').filter(b => /(^|\s)bg-(primary|success|warning|danger)-(500|600|700)(\s|$)/.test(b.classes().join(' '))).map(b => b.text())
const button = (text: string, scope: { findAll: VueWrapper['findAll'] } = w) => scope.findAll('button, a').find(b => b.text() === text)
const click = async (text: string, scope?: { findAll: VueWrapper['findAll'] }) => { const b = button(text, scope); expect(b, text).toBeDefined(); await b!.trigger('click'); await flushPromises() }
const check = async (result: object) => { api.readiness.mockResolvedValueOnce({ period: period(2025), capabilities: result }); await click(button('nonprofitDppo.checkReadiness') ? 'nonprofitDppo.checkReadiness' : 'nonprofitDppo.checkAgain') }
const status = () => w.emitted<[NonprofitDppoStatus]>('status')!.at(-1)![0]
const fillProfile = async () => { await w.get('[data-field=main-activity]').setValue(true); await w.get('[data-field=entity]').setValue('association'); await w.get('[data-field=kind]').setValue('narrow_vpp'); await w.get('[data-field=legal-basis-choice]').setValue('other'); for (const f of ['legal-basis', 'profile-evidence', 'profile-reason']) await w.get(`[data-field=${f}]`).setValue('Synthetic') }
const fillAcceptance = async () => { await w.get('[data-field=acceptance-reference]').setValue('Synthetic'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true) }

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-03-01T12:00:00Z') })
  vi.resetAllMocks()
  discard.mockResolvedValue(true)
  api.periods.mockResolvedValue([period(2026), period(2025), period(2024, 'closed')])
  api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id))))
  api.savings.mockResolvedValue(savings())
  api.acceptance.mockResolvedValue(acceptance())
  api.native.mockResolvedValue(nativeState())
  j6.sourceFindings.mockResolvedValue({ line_count: 0, groups: [] })
  j6.history.mockResolvedValue(head('confirmed'))
})
afterEach(() => { w?.unmount(); vi.useRealTimers() })

describe('výchozí období', () => {
  it('otevře poslední ukončené období a profil čte jen jednou', async () => {
    await open()
    expect(api.profile.mock.calls).toEqual([[1, 2025]])
    expect(w.emitted('period')).toEqual([[2025]])
  })
  it('uzavřený rok bez profilu přeskočí na běžící', async () => {
    api.periods.mockResolvedValue([period(2026), period(2025, 'closed')])
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id, id === 2025 ? 'closed' : 'open'), null)))
    await open()
    expect(api.profile.mock.calls).toEqual([[1, 2025], [1, 2026]])
    expect(w.emitted('period')).toEqual([[2026]])
    expect(w.find('[data-test=period-running]').exists()).toBe(true)
  })
  it('po chybě čtení neotevře tiše jiný rok a nabídne obnovení', async () => {
    api.profile.mockRejectedValue({ response: { status: 500 } })
    await open()
    expect(w.emitted('period')).toEqual([[2025]])
    expect(w.get('[role=alert]').text()).toBe('nonprofitDppo.error')
    expect(filled()).toEqual(['nonprofitDppo.refresh'])
    expect(status()).toMatchObject({ profile: null, profileError: true, loading: false })
  })
  it('firmě bez období nabídne jeho založení podle práva', async () => {
    api.periods.mockResolvedValue([])
    await open()
    expect(filled()).toEqual(['nonprofitDppo.createPeriod'])
    w.unmount()
    await open({ canCreatePeriod: false })
    expect(filled()).toEqual([])
    expect(w.get('[data-test=no-periods]').text()).toBe('nonprofitDppo.noPeriodsNoRight')
  })
})

describe('karty a jediná hlavní akce', () => {
  it('drží pořadí karet a úsporu ukáže jen se zdrojem, mezi snížením a přiznáním', async () => {
    const order = () => w.findAll('article[data-step]').map(a => a.attributes('data-step'))
    await open()
    expect(order()).toEqual(['profile', 'assessment', 'readiness', 'reduction', 'acceptance', 'return'])
    w.unmount()
    api.savings.mockResolvedValue(savings(saving(2024)))
    await open()
    expect(order()).toEqual(['profile', 'assessment', 'readiness', 'reduction', 'savings', 'acceptance', 'return'])
  })
  it('chybějící profil: plná je jen kontrola v kartě, po ní jen potvrzení v téže kartě', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null))
    await open()
    expect(filled()).toEqual(['nonprofitDppo.reviewProfile'])
    await click('nonprofitDppo.reviewProfile')
    expect(w.find('[data-test=profile-incomplete]').exists()).toBe(true)
    await fillProfile(); await click('nonprofitDppo.reviewProfile')
    expect(card('profile').find('[data-test=confirmation]').exists()).toBe(true)
    expect(filled()).toEqual(['nonprofitDppo.confirm'])
  })
  it('potvrzený profil je sbalený, změnu jde otevřít i zrušit', async () => {
    await open()
    expect(w.find('[data-field=entity]').exists()).toBe(false)
    expect(filled()).toEqual(['nonprofitDppo.checkReadiness'])
    await click('nonprofitDppo.editProfile')
    expect((w.get('[data-field=legal-basis]').element as HTMLTextAreaElement).value).toBe('Synthetic basis')
    expect(document.activeElement).toBe(w.get('[data-field=entity]').element)
    expect(filled()).toEqual(['nonprofitDppo.reviewProfile'])
    await click('common.cancel')
    expect(w.find('[data-field=entity]').exists()).toBe(false)
  })
  it('uzavřené období bez profilu vysvětlí a nic nenabízí jako hlavní akci', async () => {
    api.periods.mockResolvedValue([period(2025, 'closed')])
    api.profile.mockResolvedValue(overview(period(2025, 'closed'), null))
    await open()
    expect(filled()).toEqual([])
    expect(w.find('[data-test=profile-closed]').exists()).toBe(true)
    expect(card('profile').get('fieldset').attributes('disabled')).toBeDefined()
  })
  it('čtenář smí ověřit připravenost i bez profilu, potvrzovat nemá co', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null))
    await open({ canManage: false, canWriteAccounting: false, canEditReturn: false })
    expect(filled()).toEqual([])
    expect(w.find('[data-test=profile-no-right]').exists()).toBe(true)
    expect(w.find('[data-field=entity]').exists()).toBe(false)
    await check(failure('legal_profile', 'nonprofit_dppo_legal_profile_required'))
    expect(api.readiness).toHaveBeenCalledWith(1, 2025)
    await w.get('[data-test=readiness-profile]').trigger('click')
    expect(document.activeElement).toBe(card('profile').get('h2').element)
  })
})

describe('připravenost', () => {
  it('ukáže počet řádků a doplnění členění jako jedinou plnou akci', async () => {
    j6.sourceFindings.mockResolvedValue({ line_count: 2, groups: [], source: { finding_count: 12 } })
    await open(); await check(failure('sources', 'nonprofit_dppo_sources_incomplete'))
    // Posouzení počítá zjištění, připravenost řádky; věta uvede obojí, aby si čísla neodporovala.
    expect(w.get('[data-test=finding-count]').text()).toBe('nonprofitDppo.readiness.findingCount:{"n":2} nonprofitDppo.readiness.findingTotal:{"count":12}')
    expect(filled()).toEqual(['nonprofitDppo.readiness.links.complete'])
    expect(JSON.parse(w.get('[data-test=readiness-link]').attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '2025' }, query: { findings: '1', bulk: '1' } })
    expect(w.text()).toContain('Synthetic server text')
  })
  it.each([['chyba', () => j6.sourceFindings.mockRejectedValue(new Error('x'))], ['nula', () => j6.sourceFindings.mockResolvedValue({ line_count: 0, groups: [] })]])('bez počtu zůstane text serveru (%s)', async (_name, arrange) => {
    arrange(); await open(); await check(failure('sources', 'nonprofit_dppo_sources_incomplete'))
    expect(w.find('[data-test=finding-count]').exists()).toBe(false)
    expect(w.text()).toContain('Synthetic server text')
    expect(w.find('[role=alert]').exists()).toBe(false)
  })
  it('chybějící posouzení: počet nečte, text serveru zůstane a druhý odkaz v liště zmizí', async () => {
    await open(); await check(failure('sources', 'nonprofit_dppo_assessment_required', 'Synthetic fund lines'))
    expect(j6.sourceFindings).not.toHaveBeenCalled()
    expect(w.text()).toContain('Synthetic fund lines')
    expect(filled()).toEqual(['nonprofitDppo.readiness.links.sources'])
    expect(button('nonprofitDppo.assessment', bar())).toBeUndefined()
  })
  it('důvod nepodporovaného období stojí v kartě jen jednou', async () => {
    const outside = { allowed: false, code: 'nonprofit_dppo_ruleset_not_supported', message: 'Synthetic year' }
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id), profile, { operations: { compute: outside, finalize: outside, export_xml: outside, submit: outside }, preparation_findings: [{ code: 'synthetic_other_code', message: 'Synthetic year' }, { code: 'x', message: 'Synthetic other' }] })))
    await open()
    expect(card('readiness').text().split('Synthetic year')).toHaveLength(2)
    expect(card('readiness').text()).toContain('Synthetic other')
  })
  it('bez práva uzavírat období řekne, kdo posouzení potvrdí', async () => {
    await open({ canManage: false }); await check(failure('sources', 'nonprofit_dppo_assessment_required'))
    expect(filled()).toEqual([])
    expect(w.find('[data-test=assessment-no-right]').exists()).toBe(true)
  })
  it.each([['closed', true], ['approved', false]] as const)('v období %s místo výzvy vysvětlí, že posouzení změnit nejde', async (state, link) => {
    api.periods.mockResolvedValue([period(2025, state)])
    api.profile.mockResolvedValue(overview(period(2025, state)))
    await open(); await check(failure('sources', 'nonprofit_dppo_sources_incomplete'))
    expect(filled()).toEqual([])
    expect(w.find('[data-test=readiness-link]').exists()).toBe(false)
    expect(w.get('[data-test=assessment-closed]').text()).toContain(link ? 'closedPeriod' : 'approvedPeriod')
    expect(w.get('[data-test=assessment-closed]').find('a').exists()).toBe(link)
  })
})

describe('výpočet a snížení', () => {
  it('bez práva na výkazy výpočet nenačítá a řekne proč', async () => {
    await open({ canReadReports: false }); await check(ready())
    expect(api.native).not.toHaveBeenCalled()
    expect(w.get('[data-test=reduction-block]').text()).toBe('nonprofitDppo.reductionState.noRight')
    expect(button('nonprofitDppo.openCalculation')).toBeUndefined()
    expect(filled()).toEqual(['nonprofitDppo.acceptance.accept'])
  })
  it('odmítnutý výpočet ukáže zprávu serveru a připravenost nezahodí', async () => {
    api.native.mockRejectedValue({ response: { status: 422, data: { error: { message: 'Synthetic refusal' } } } })
    await open(); await check(ready())
    expect(w.get('[data-test=reduction-block]').text()).toBe('Synthetic refusal')
    expect(filled()).toEqual([])
    expect(status().readiness.checked).toBe(true)
  })
  it.each([
    ['uzavřené období', 'closed', true, 'nonprofitDppo.reductionState.profileClosed'],
    ['otevřené období', 'open', true, 'nonprofitDppo.reductionState.profile'],
    ['otevřené období bez práva', 'open', false, 'nonprofitDppo.profileNoRight'],
  ] as const)('bez profilu řekne karta Snížení skutečný důvod: %s', async (_name, state, canManage, reason) => {
    api.periods.mockResolvedValue([period(2025, state)]); api.profile.mockResolvedValue(overview(period(2025, state), null))
    await open({ canManage })
    expect(w.get('[data-test=reduction-block]').text()).toBe(reason)
  })
  it.each([['zdp_38mb_a', 'nonprofitDppo.filingBasis.zdp_38mb_a'], ['zdp_38mb_b', 'nonprofitDppo.filingBasis.zdp_38mb_b'], ['zdp_38m', 'nonprofitDppo.filingBasis.zdp_38m'], ['synthetic_code', 'synthetic_code']])('ustanovení %s o povinnosti podat přiznání ukáže čitelně', async (code, text) => {
    api.native.mockResolvedValue(nativeState({ computed: { nonprofit: { filing_obligation: { required: false, legal_basis: code, unused_reduction_addback_kc: 0 }, saving: { saving_kc: 0 } } } }))
    await open(); await check(ready())
    expect(card('reduction').get('dl dd').text()).toBe(`nonprofitDppo.notRequired · ${text}`)
  })
  it('výpadek sítě nabídne ověřit znovu', async () => {
    api.native.mockRejectedValue(new Error('offline'))
    await open(); await check(ready())
    expect(filled()).toEqual(['nonprofitDppo.checkAgain'])
  })
  it('nejistý výsledek uložení snížení zamkne lištu i výběr období, plné je jen ověření', async () => {
    await open(); await check(ready())
    expect(filled()).toEqual(['nonprofitDppo.acceptance.accept'])
    await w.get('[data-field=reduction]').setValue('5000'); await w.get('[data-field=reduction-evidence]').setValue('Synthetic')
    api.saveReduction.mockRejectedValue(new Error('lost'))
    await click('nonprofitDppo.saveReduction')
    expect(filled()).toEqual(['nonprofitDppo.retryReduction'])
    expect(w.get('[data-field=period]').attributes('disabled')).toBeDefined()
    expect(button('nonprofitDppo.refresh', bar())!.attributes('disabled')).toBeDefined()
    // Odkaz na jiné období počká, čekající požadavek se nezahodí.
    await w.setProps({ initialPeriod: 2026 }); await flushPromises()
    expect(api.profile).toHaveBeenLastCalledWith(1, 2025)
  })
  it('dokončené přiznání řekne, proč snížení nejde změnit, a upozorní na přičtenou úsporu', async () => {
    api.native.mockResolvedValue(nativeState({ return: { type: 'po', year: 2025, inputs: {}, status: 'final', row_version: 4 } }, 700))
    api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await open(); await check(ready({ filing_ready: true, operations: operations(YES), preparation_findings: [] }))
    expect(w.find('[data-test=reduction-final]').exists()).toBe(true)
    expect(w.get('[data-test=unused-saving]').text()).toContain('filing.unusedSavingFinal')
    expect(filled()).toEqual(['nonprofitDppo.openFiling'])
  })
})

describe('akceptace', () => {
  it('bez připravenosti je zašedlá s důvodem, odvolat jde vždy', async () => {
    await open()
    expect(button('nonprofitDppo.acceptance.accept')!.attributes('disabled')).toBeDefined()
    expect(card('acceptance').get('[data-test=action-disabled-reason]').text()).toBe('nonprofitDppo.acceptance.notReady')
    w.unmount()
    api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await open(); await click('nonprofitDppo.acceptance.revoke')
    expect(w.get('[data-test=acceptance-form]').find('[data-field=acceptance-reference]').exists()).toBe(false)
    expect(filled()).toEqual(['nonprofitDppo.acceptance.revoke'])
  })
  it('výběr kroku rozepsanou akceptaci nesmaže ani se na ni neptá', async () => {
    await open(); await check(ready())
    const step = async (key: string) => { (w.vm as unknown as { openStep: (key: string) => void }).openStep(key); await flushPromises() }
    await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    await step('profile'); await step('acceptance')
    expect(discard).not.toHaveBeenCalled()
    expect((w.get('[data-field=acceptance-reference]').element as HTMLInputElement).value).toBe('Synthetic')
    expect(document.activeElement).toBe(card('acceptance').get('h2').element)
  })

  it('u odmítnutého výpočtu krok akceptace formulář nenabídne a řekne důvod', async () => {
    api.native.mockRejectedValue({ response: { status: 409, data: { error: { message: 'Synthetic rejection' } } } })
    await open(); await check(ready())
    expect(card('acceptance').find('[data-field=acceptance-reference]').exists()).toBe(false)
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeUndefined()
    expect(card('acceptance').text()).toContain('Synthetic rejection')
  })

  it('box Postup dostane, zda akceptace pomůže: jen když přiznání nedrží jiný důvod', async () => {
    await open(); await check(ready({ operations: operations(NOT_ACCEPTED), preparation_findings: [] }))
    expect(status().acceptanceHelps).toBe(true)
    await check(ready({ operations: operations({ allowed: false, code: 'nonprofit_dppo_form_schema_unverified', message: 'x' }), preparation_findings: [] }))
    expect(status().acceptanceHelps).toBe(false)
    api.native.mockRejectedValue({ response: { status: 409, data: { error: { message: 'Synthetic rejection' } } } })
    await check(ready({ operations: operations(NOT_ACCEPTED), preparation_findings: [] }))
    expect(status().acceptanceHelps).toBe(false)
  })

  it('stav hlásí zamčení, dokud ověření běží', async () => {
    await open()
    expect(status().locked).toBe(false)
    api.readiness.mockReturnValueOnce(new Promise(() => undefined))
    await click('nonprofitDppo.checkReadiness')
    expect(status().locked).toBe(true)
  })

  it('po akceptaci i odvolání zůstane připravenost a výpočet, nález zmizí a vrátí se', async () => {
    await open(); await check(ready())
    expect(w.text()).toContain('nonprofitDppo.operations.notAccepted')
    await click('nonprofitDppo.acceptance.accept', card('acceptance'))
    expect(filled()).toEqual(['nonprofitDppo.acceptance.accept'])
    await fillAcceptance()
    api.changeAcceptance.mockResolvedValueOnce(acceptance({ accepted: true }))
    api.profile.mockResolvedValue(overview(period(2025), profile, { operations: operations(YES), calculation_accepted: true }))
    await click('nonprofitDppo.acceptance.accept')
    expect(filled()).toEqual(['nonprofitDppo.openFiling'])
    expect(w.text()).not.toContain('nonprofitDppo.operations.notAccepted')
    expect(status()).toMatchObject({ filingReady: true, readiness: { checked: true, calculationReady: true } })
    await click('nonprofitDppo.acceptance.revoke')
    await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
    api.changeAcceptance.mockResolvedValueOnce(acceptance())
    api.profile.mockResolvedValue(overview())
    await click('nonprofitDppo.acceptance.revoke')
    expect(card('return').text()).toContain('nonprofitDppo.operations.notAccepted')
    expect(status()).toMatchObject({ filingReady: false, readiness: { checked: true } })
    expect(api.readiness).toHaveBeenCalledTimes(1)
    expect(api.native).toHaveBeenCalledTimes(1)
  })
  it('po ztracené odpovědi převezme skutečný stav akceptace', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue(new Error('lost')); api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await click('nonprofitDppo.acceptance.accept')
    expect(w.get('[data-test=acceptance-state]').text()).toContain('acceptance.accepted')
    expect(w.find('[data-test=acceptance-form]').exists()).toBe(false)
  })
  it('jiné roli řekne, kdo výpočet akceptuje; období bez formuláře k akceptaci nevyzývá', async () => {
    api.acceptance.mockResolvedValue(acceptance({ can_change: false }))
    await open(); await check(ready())
    expect(w.get('[data-test=acceptance-block]').text()).toBe('nonprofitDppo.acceptance.adminOnly')
    expect(filled()).toEqual([])
    w.unmount()
    api.acceptance.mockResolvedValue(acceptance())
    const blocked = { allowed: false, code: 'nonprofit_dppo_form_period_not_supported', message: 'x' }
    api.profile.mockResolvedValue(overview(period(2025), profile, { operations: operations(blocked) }))
    await open()
    expect(w.get('[data-test=acceptance-block]').text()).toBe('nonprofitDppo.acceptance.uselessNow')
    // Ani před ověřením karta neslibuje, že ho ověření zpřístupní.
    expect(w.find('[data-test=not-ready]').exists()).toBe(false)
    expect(button('nonprofitDppo.acceptance.accept')).toBeUndefined()
    await check(ready({ operations: operations(blocked) }))
    expect(filled()).toEqual([])
    expect(button('nonprofitDppo.openCalculation')).toBeDefined()
    // Akceptace tu nic neodemkne a podklady ověřené jsou: karta nesmí čekat ani na jedno, důvod nesou operace.
    expect(card('return').get('[data-test=operation-message]').text()).toContain('x')
    expect(w.find('[data-test=not-ready]').exists()).toBe(false)
  })
  it('na ověření podkladů čeká přiznání jen do kontroly, potom už jen na akceptaci', async () => {
    await open()
    expect(w.get('[data-test=not-ready]').text()).toBe('nonprofitDppo.notReady')
    await check(ready())
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeDefined()
    expect(w.find('[data-test=not-ready]').exists()).toBe(false)
  })
  it.each([
    ['odmítnutý výpočet', true, () => api.native.mockRejectedValue({ response: { status: 409, data: { error: { message: 'Synthetic rejection' } } } }), 'Synthetic rejection'],
    ['odmítnutý výpočet bez akceptace', false, () => api.native.mockRejectedValue({ response: { status: 409, data: { error: { message: 'Synthetic rejection' } } } }), 'Synthetic rejection'],
    ['výpadek spojení', true, () => api.native.mockRejectedValue(new Error('x')), 'nonprofitDppo.error'],
    ['nesouhlasící důkaz', true, () => api.native.mockResolvedValue(nativeState({ nonprofit_filing_proof_hash: '' })), 'nonprofitDppo.reductionState.mismatch'],
  ] as const)('%s vysvětlí krok Přiznání sám a k akceptaci nevyzývá', async (_name, accepted, fail, reason) => {
    fail(); api.acceptance.mockResolvedValue(acceptance({ accepted })); await open()
    await check(ready({ operations: operations(accepted ? YES : NOT_ACCEPTED), preparation_findings: [] }))
    expect(card('return').get('[data-test=not-ready]').text()).toBe(reason)
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeUndefined()
  })
  it('jiný důvod serveru než chybějící akceptace popisek nezamění za čekání na akceptaci', async () => {
    await open(); await check(ready({ operations: operations({ allowed: false, code: 'nonprofit_dppo_form_schema_unverified', message: 'Synthetic schema' }), preparation_findings: [] }))
    expect(card('return').get('[data-test=operation-message]').text()).toContain('Synthetic schema')
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeUndefined()
  })
  it('akceptaci odvolanou během kontroly hlásí jako čekání na akceptaci', async () => {
    await open(); await check(ready({ operations: operations(YES), preparation_findings: [] }))
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeDefined()
  })
  it('období mimo podporovaná pravidla neslibuje přiznání po ověření ani po akceptaci', async () => {
    const outside = { allowed: false, code: 'nonprofit_dppo_ruleset_not_supported', message: 'Synthetic year' }
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id), profile, { operations: { compute: outside, finalize: outside, export_xml: outside, submit: outside } })))
    await open()
    expect(card('return').find('[data-test=not-ready]').exists()).toBe(false)
    expect(card('acceptance').find('[data-test=acceptance-block]').exists()).toBe(false)
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeUndefined()
    expect(card('return').get('[data-test=operation-message]').text()).toContain('Synthetic year')
  })
  it('bez práva číst výkazy po akceptaci netvrdí, že přiznání není dostupné', async () => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true })); await open({ canReadReports: false })
    await check(ready({ operations: operations(YES), preparation_findings: [] }))
    expect(card('return').find('[data-test=filing-no-right]').exists()).toBe(true)
  })
})

describe('úspory', () => {
  it('formulář ukáže jen v období, kde se úspora používá, jinde nabídne přepnutí', async () => {
    api.savings.mockResolvedValue(savings(saving(2025)))
    await open()
    expect(w.find('[data-field=source]').exists()).toBe(false)
    await w.get('[data-test=saving-switch]').trigger('click'); await flushPromises()
    expect(w.emitted('period')!.at(-1)).toEqual([2026])
    expect((w.get('[data-field=source]').element as HTMLSelectElement).value).toBe('20250')
    expect(w.find('[data-test=savings-elsewhere]').exists()).toBe(false)
  })
  it('chyba čtení neshodí stránku a jde zopakovat', async () => {
    api.savings.mockRejectedValueOnce(new Error('x'))
    await open()
    expect(w.find('article[data-step=profile]').exists()).toBe(true)
    expect(w.find('[data-test=savings-failed]').exists()).toBe(true)
    await click('nonprofitDppo.savingsRetry')
    expect(w.find('article[data-step=savings]').exists()).toBe(false)
  })
  it('pomalé čtení nezdrží zbytek stránky', async () => {
    api.savings.mockImplementation(() => new Promise(() => {}))
    await open()
    expect(filled()).toEqual(['nonprofitDppo.checkReadiness'])
    expect(w.get('[data-field=period]').attributes('disabled')).toBeUndefined()
  })
  it('zneplatněný zdroj ponechá kartu; nedostupná úspora ukáže důvod bez formuláře', async () => {
    api.savings.mockResolvedValue(savings(saving(2024, { void: true, eligibility: { ready: false, code: 'v', message: null } })))
    await open()
    expect(w.text()).toContain('nonprofitDppo.void')
    expect(w.find('[data-test=saving-use-form]').exists()).toBe(false)
    w.unmount()
    api.savings.mockResolvedValue(savings(saving(2024, { eligibility: { ready: false, code: 'l', message: 'Synthetic locked period' } })))
    await open()
    expect(w.get('[data-test=saving-reason]').text()).toBe('Synthetic locked period')
    expect(w.find('[data-test=saving-use-form]').exists()).toBe(false)
  })
  it('potvrzení použití stojí v kartě úspory, zahodí připravenost a rozepsaný profil nechá', async () => {
    const cost = { cost_line_id: 31, period_id: 2025, date: '2025-04-01', account_code: '501', amount_cents: '5000', available_cents: '5000', allowed_purposes: ['nonbusiness'], assessment_id: 1 }
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost] })))
    api.previewUse.mockResolvedValue({ operation: 'use', source_id: 20240, source_hash: 's', head_hash: 'head', period_id: 2025, cost_line_id: 31, amount_cents: '100', preview_hash: 'p', proof: {} })
    api.confirmUse.mockResolvedValue({ id: 1 })
    await open(); await check(ready())
    await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Rozepsaný důvod')
    w.getComponent(SearchableSelect).vm.$emit('update:modelValue', 31); await flushPromises()
    await w.get('[data-field=purpose]').setValue('nonbusiness'); await w.get('[data-field=amount]').setValue('1'); await w.get('[data-field=use-evidence]').setValue('Synthetic')
    await click('nonprofitDppo.previewUse')
    expect(card('savings').find('[data-test=confirmation]').exists()).toBe(true)
    expect(card('profile').find('[data-test=confirmation]').exists()).toBe(false)
    expect(filled()).toEqual(['nonprofitDppo.confirm'])
    await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    expect(api.confirmUse).toHaveBeenCalledTimes(1)
    expect(status().readiness.checked).toBe(false)
    expect(w.find('[data-test=readiness-recheck]').exists()).toBe(true)
    expect((w.get('[data-field=profile-reason]').element as HTMLTextAreaElement).value).toBe('Rozepsaný důvod')
  })
})

describe('rozepsaná práce', () => {
  const edit = async () => { await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Rozepsaný důvod') }
  const reason = () => (w.get('[data-field=profile-reason]').element as HTMLTextAreaElement).value
  it('bez změn se neptá', async () => {
    await open(); await click('nonprofitDppo.editProfile')
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
    expect(status().period?.id).toBe(2026)
  })
  it('odmítnutí nechá období, obsah i adresu; souhlas přepne', async () => {
    discard.mockResolvedValue(false)
    await open({ initialPeriod: 2025 }); await edit()
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect((w.get('[data-field=period]').element as HTMLSelectElement).value).toBe('2025')
    await click('nonprofitDppo.refresh', bar())
    expect(api.periods).toHaveBeenCalledTimes(1)
    await w.setProps({ initialPeriod: 2026 }); await flushPromises()
    expect(w.emitted('period')!.at(-1)).toEqual([2025])
    expect(discard).toHaveBeenCalledTimes(3)
    expect(reason()).toBe('Rozepsaný důvod')
    discard.mockResolvedValue(true)
    await w.setProps({ initialPeriod: 2025 }); await w.setProps({ initialPeriod: 2026 }); await flushPromises()
    expect(status().period?.id).toBe(2026)
    expect(w.find('[data-field=profile-reason]').exists()).toBe(false)
  })
  it('nové ověření se zeptá na rozepsané snížení, protože ho s výpočtem zahodí', async () => {
    await open(); await check(ready()); await w.get('[data-field=reduction]').setValue('5000')
    discard.mockResolvedValue(false)
    await click('nonprofitDppo.checkAgain')
    expect(api.readiness).toHaveBeenCalledTimes(1)
    expect((w.get('[data-field=reduction]').element as HTMLInputElement).value).toBe('5000')
  })
})

describe('stav pro stránku nad plochou', () => {
  it('hlavní akce vede k posouzení, dokud je na řadě, a ověření zůstane v kartě', async () => {
    await open({ stepTodo: 'assessment' })
    expect(filled()).toEqual(['nonprofitDppo.readiness.links.sources'])
    expect(JSON.parse(button('nonprofitDppo.readiness.links.sources')!.attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '2025' } })
    expect(button('nonprofitDppo.checkReadiness', card('readiness'))).toBeDefined()
    // Jeden odkaz na posouzení stačí.
    expect(button('nonprofitDppo.assessment')).toBeUndefined()
    await w.setProps({ stepTodo: null })
    expect(filled()).toEqual(['nonprofitDppo.checkReadiness'])
  })
  it('předběžný výpočet akceptovat nenabízí ani seznam, ani karta', async () => {
    api.native.mockResolvedValue(nativeState({ preliminary: true }))
    await open(); await check(ready())
    expect(status()).toMatchObject({ acceptanceHelps: false, filingReady: false })
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))).toBeUndefined()
    expect(card('acceptance').get('[data-test=acceptance-useless]').text()).toBe('nonprofitDppo.acceptance.blockedElsewhere')
  })
  describe('po změně na jiné stránce', () => {
    const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
    const outside = async () => { j6.history.mockResolvedValue(head('withdrawn')); await back() }
    const later = <T,>() => { let done!: (value: T) => void; return { promise: new Promise<T>(resolve => { done = resolve }), done: async (value: T) => { done(value); await flushPromises() } } }
    const reduction = () => (w.get('[data-field=reduction]').element as HTMLInputElement).value

    it('beze změny po návratu jen porovná a drahé čtení nespustí', async () => {
      api.savings.mockResolvedValue(savings(saving(2024)))
      await open(); await check(ready())
      for (const call of [...Object.values(api), ...Object.values(j6)]) call.mockClear()
      await back()
      const sent = Object.entries({ ...api, ...j6 }).flatMap(([name, call]) => call.mock.calls.map(() => name))
      // Ověření zdroje úspory a připravenosti prochází celý deník.
      expect(sent.sort()).toEqual(['acceptance', 'history', 'native', 'profile'])
      expect(status().readiness.checked).toBe(true)
      expect(j6.history).toHaveBeenLastCalledWith(1, 2025, null, 1)
    })
    it('výsledek ověření po změně posouzení odjinud nezahodí', async () => {
      j6.history.mockResolvedValue(head(null))
      await open()
      j6.history.mockResolvedValue(head('confirmed'))
      await check(ready()); await back()
      expect(status()).toMatchObject({ assessment: { status: 'confirmed' }, readiness: { checked: true } })
    })
    it('bez načteného posouzení ho nechá neověřené a nic nehlásí', async () => {
      j6.history.mockRejectedValue(new Error('offline'))
      await open(); await back()
      expect(status()).toMatchObject({ assessment: null, outdated: false, loading: false })
      // Další návrat ho doplní, i když se mezitím potvrdilo jinde.
      j6.history.mockResolvedValue(head('confirmed'))
      await back()
      expect(status()).toMatchObject({ assessment: { status: 'confirmed' }, outdated: false })
    })
    it('vlastní akceptaci odeslanou před návratem nepovažuje za cizí změnu', async () => {
      await open(); await check(ready())
      await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
      const sent = later<object>()
      api.changeAcceptance.mockReturnValueOnce(sent.promise)
      await click('nonprofitDppo.acceptance.accept')
      expect(api.changeAcceptance).toHaveBeenCalledTimes(1)
      api.periods.mockClear(); api.profile.mockClear()
      await back()
      expect(api.profile).not.toHaveBeenCalled()
      api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
      await sent.done(acceptance({ accepted: true }))
      expect(status().acceptance?.accepted).toBe(true)
      expect(api.periods).not.toHaveBeenCalled()
    })
    it('porovnání přerušené ověřením po něm zopakuje', async () => {
      await open()
      const slow = later<object>()
      api.profile.mockReturnValueOnce(slow.promise)
      await back()
      const newer = overview(period(2025), { ...profile, id: 9 })
      api.profile.mockResolvedValue(newer)
      await check(ready())
      await slow.done(newer)
      expect(status()).toMatchObject({ profile: { id: 9 }, readiness: { checked: false } })
    })
    it.each<[string, () => void]>([
      ['novou revizi profilu', () => { api.profile.mockResolvedValue(overview(period(2025), { ...profile, id: 9 })) }],
      ['akceptaci', () => { api.acceptance.mockResolvedValue(acceptance({ accepted: true })) }],
      ['uzavření období', () => { api.periods.mockResolvedValue([period(2025, 'closed')]); api.profile.mockResolvedValue(overview(period(2025, 'closed'))) }],
    ])('po návratu pozná %s a načte se celá', async (_name, change) => {
      await open(); await check(ready())
      change()
      await back()
      expect(status()).toMatchObject({ loading: false, outdated: false, readiness: { checked: false } })
      expect(status().profile?.id === 9 || status().acceptance?.accepted === true || status().period?.status === 'closed').toBe(true)
    })
    it('po návratu pozná dokončené přiznání', async () => {
      const accepted = ready({ filing_ready: true, preparation_findings: [], operations: operations(YES) })
      api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
      await open(); await check(accepted)
      expect(status()).toMatchObject({ filingReady: true, finalized: false })
      api.native.mockResolvedValue(nativeState({ return: { type: 'po', year: 2025, inputs: {}, status: 'final', row_version: 5 } }))
      await back()
      expect(status()).toMatchObject({ filingReady: false, readiness: { checked: false } })
    })
    it('po návratu pozná snížení změněné v přiznání i před akceptací', async () => {
      await open(); await check(ready())
      api.native.mockResolvedValue(nativeState({ return: { type: 'po', year: 2025, inputs: { nonprofit: { reduction_kc: 100000 } }, status: 'draft', row_version: 5 } }))
      await back()
      expect(status()).toMatchObject({ outdated: false, reduction: null, readiness: { checked: false } })
    })
    it('po návratu pozná úsporu použitou jinde, i když se přiznání samo nezměnilo', async () => {
      await open(); await check(ready())
      api.savings.mockClear(); api.native.mockResolvedValue(nativeState({ nonprofit_filing_proof_hash: 'other' }))
      await back()
      expect(status().readiness.checked).toBe(false)
      expect(api.savings).toHaveBeenCalledTimes(1)
    })
    it('rozepsané snížení nezahodí, jen nabídne obnovení', async () => {
      await open(); await check(ready())
      await w.get('[data-field=reduction]').setValue('5000')
      await outside()
      expect(reduction()).toBe('5000')
      expect(status().outdated).toBe(true)
      expect(w.find('[data-test=outdated]').exists()).toBe(true)
      expect(filled()).toEqual(['nonprofitDppo.refresh'])
      await click('nonprofitDppo.refresh')
      expect(discard).toHaveBeenCalledTimes(1)
      expect(status()).toMatchObject({ outdated: false, readiness: { checked: false } })
      expect(w.find('[data-test=outdated]').exists()).toBe(false)
    })
    it('změnu během ověření dožene, až ověření doběhne', async () => {
      await open()
      let finish!: (value: unknown) => void
      api.readiness.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
      await click('nonprofitDppo.checkReadiness')
      await outside()
      finish({ period: period(2025), capabilities: ready() }); await flushPromises()
      expect(status()).toMatchObject({ outdated: false, loading: false, readiness: { checked: false } })
    })
    it('nepovedené obnovení neopakuje dokola', async () => {
      await open()
      api.periods.mockClear(); api.periods.mockRejectedValue(new Error('offline'))
      await outside()
      expect(api.periods).toHaveBeenCalledTimes(1)
      expect(filled()).toEqual(['nonprofitDppo.refresh'])
    })
  })
  it('dokončené přiznání odliší od připraveného', async () => {
    api.native.mockResolvedValueOnce(nativeState())
    await open(); await check(ready())
    expect(status().finalized).toBe(false)
    api.native.mockResolvedValueOnce(nativeState({ return: { type: 'po', year: 2025, inputs: {}, status: 'final', row_version: 4 } }))
    await check(ready())
    expect(status().finalized).toBe(true)
  })
  it('kroky stojí vedle karet, výběr období a lišta nad nimi', async () => {
    w = mount(Workspace, { props, slots: { progress: '<p data-test="kroky">kroky</p>' }, global: { stubs: { RouterLink } }, attachTo: document.body }); await flushPromises()
    const [steps, content] = [w.get('[data-steps]').element, w.get('[data-steps] + div').element]
    expect(steps.querySelector('[data-test=kroky]')).not.toBeNull()
    expect(content.querySelectorAll('article[data-step]').length).toBe(w.findAll('article[data-step]').length)
    expect(content.contains(w.get('[data-field=period]').element)).toBe(false)
    // Výběr období stojí přímo pod nadpisem se stavem období a pro čtečky má popisek.
    const row = w.get('header [data-test=period-row]')
    expect(row.get('[data-field=period]').attributes('aria-label')).toBe('nonprofitDppo.period')
    expect(row.get('[data-test=period-status]').text()).toBe('accounting.closing.status.open')
  })
  it('po přepnutí období nikdy nepošle starý profil s novým obdobím', async () => {
    await open(); await check(ready())
    let release!: (value: unknown) => void
    api.profile.mockImplementationOnce(() => new Promise(r => { release = r }))
    const before = w.emitted('status')!.length
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    for (const [value] of w.emitted<[NonprofitDppoStatus]>('status')!.slice(before)) if (value.period?.id === 2026) expect(value).toMatchObject({ loading: true, profile: null, acceptance: null, readiness: { checked: false, steps: [] }, filingReady: false })
    release(overview(period(2026))); await flushPromises()
    expect(status()).toMatchObject({ loading: false, period: { id: 2026 }, profile: { id: 3 } })
  })
  it('chybu akceptace odliší od nenačtené a posune na kartu jen existující', async () => {
    api.acceptance.mockRejectedValue(new Error('x'))
    await open()
    expect(status()).toMatchObject({ acceptance: null, acceptanceError: true, profileError: false, loading: false })
    const vm = w.vm as unknown as { openStep: (card: string) => void }
    vm.openStep('acceptance'); await flushPromises()
    expect(document.activeElement).toBe(card('acceptance').get('h2').element)
    vm.openStep('savings'); await flushPromises()
    expect(document.activeElement).toBe(card('acceptance').get('h2').element)
  })
})

describe('souběhy a ztracené odpovědi', () => {
  const later = () => { let resolve!: (v: unknown) => void, reject!: (e: unknown) => void; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }
  const cost = { cost_line_id: 31, period_id: 2025, date: '2025-04-01', account_code: '501', amount_cents: '5000', available_cents: '5000', allowed_purposes: ['nonbusiness'], assessment_id: 1 }
  const plan = { operation: 'use', source_id: 20240, source_hash: 's', head_hash: 'head', period_id: 2025, cost_line_id: 31, amount_cents: '100', preview_hash: 'p', proof: {} }
  const fillSaving = async () => { w.getComponent(SearchableSelect).vm.$emit('update:modelValue', 31); await flushPromises(); await w.get('[data-field=purpose]').setValue('nonbusiness'); await w.get('[data-field=amount]').setValue('1'); await w.get('[data-field=use-evidence]').setValue('Synthetic') }
  const reviewSaving = async () => { api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost] }))); api.previewUse.mockResolvedValue(plan) }
  const reviewProfile = async () => { await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic change'); await click('nonprofitDppo.reviewProfile') }

  it('použití i zrušení úspory před potvrzením vypíše po položkách a použitý náklad ukáže', async () => {
    const recap = () => Object.fromEntries(card('savings').findAll('[data-recap]').map(row => [row.attributes('data-recap'), row.get('dd').text()]))
    await reviewSaving(); await open(); await fillSaving(); await click('nonprofitDppo.previewUse')
    expect(Object.keys(recap())).toEqual(['operation', 'source', 'cost', 'amount', 'purpose', 'evidence'])
    expect(recap()).toMatchObject({ operation: 'nonprofitDppo.recap.use', cost: '2025-04-01 · 501', purpose: 'nonprofitDppo.purposes.nonbusiness', evidence: 'Synthetic' })
    expect(recap().amount).toContain('1')
    expect(card('savings').find('[data-test=savings-used]').exists()).toBe(false)
    expect(status().savingsUsed).toBeNull()
    w.unmount()
    const use = { id: 5, operation: 'use', period_id: 2025, cost_line_id: 31, amount_cents: '21000', original_id: null, record_hash: 'u' }
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost], events: [use], remaining_cents: '0' })))
    api.previewReverse.mockResolvedValue({ ...plan, operation: 'reverse_use', amount_cents: '21000' })
    await open()
    expect(status().savingsUsed).toEqual({ used: 21000, remaining: 0 })
    expect(card('savings').get('[data-test=savings-used]').text()).toContain('501')
    // Z vyčerpané úspory už další použití zadat nejde, zrušit ano.
    expect(card('savings').find('[data-test=saving-use-form]').exists()).toBe(false)
    expect(button('nonprofitDppo.previewUse')).toBeFalsy()
    await w.get('[data-field=event]').setValue('5'); await w.get('[data-field=reverse-reason]').setValue('Synthetic reversal'); await click('nonprofitDppo.previewReverse')
    expect(recap()).toMatchObject({ operation: 'nonprofitDppo.recap.reverse', reason: 'Synthetic reversal' })
    expect(Object.keys(recap())).toEqual(['operation', 'source', 'event', 'amount', 'reason'])
  })

  const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }
  it('potvrzení úspory se zeptá, než po změně profilu jinde nahradí rozepsaný profil', async () => {
    await reviewSaving(); await open()
    await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Rozepsaný důvod')
    await fillSaving(); await click('nonprofitDppo.previewUse')
    api.profile.mockResolvedValue(overview(period(2025), { ...profile, id: 9 }))
    await back()
    expect(status().outdated).toBe(true)
    api.confirmUse.mockResolvedValue({ id: 1 }); discard.mockResolvedValue(false)
    await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    expect(discard).toHaveBeenCalledTimes(1)
    expect(api.confirmUse).not.toHaveBeenCalled()
    expect((w.get('[data-field=profile-reason]').element as HTMLTextAreaElement).value).toBe('Rozepsaný důvod')
  })
  it('vlastní uložení snížení během porovnání není cizí změna', async () => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await open(); await check(ready({ filing_ready: true, preparation_findings: [], operations: operations(YES) }))
    expect(status().filingReady).toBe(true)
    await w.get('[data-field=reduction]').setValue('5000'); await w.get('[data-field=reduction-evidence]').setValue('Synthetic')
    const slow = later(), saved = nativeState({ return: { type: 'po', year: 2025, inputs: {}, status: 'draft', row_version: 5 } })
    api.native.mockReturnValueOnce(slow.promise).mockResolvedValue(saved)
    await back()
    api.saveReduction.mockResolvedValue(saved)
    api.periods.mockClear()
    await click('nonprofitDppo.saveReduction')
    slow.resolve(saved); await flushPromises()
    expect(api.saveReduction).toHaveBeenCalledTimes(1)
    expect(status()).toMatchObject({ outdated: false, readiness: { checked: true } })
    expect(api.periods).not.toHaveBeenCalled()
  })
  it('pozdní posouzení jiného období se zahodí a nové načtení ho zapomene', async () => {
    const slow = later(); j6.history.mockReturnValueOnce(slow.promise).mockResolvedValue(head(null))
    await open()
    expect(status().assessment).toBeNull()
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    slow.resolve(head('confirmed')); await flushPromises()
    expect(status()).toMatchObject({ period: { id: 2026 }, assessment: { status: null } })
    j6.history.mockReturnValue(new Promise(() => undefined))
    await click('nonprofitDppo.refresh')
    // Krok na řadě bez posouzení nejde určit, plocha na něj počká.
    expect(status()).toMatchObject({ loading: true, assessment: null })
  })
  it('rekapitulace profilu přežije pozdní příchod úspor', async () => {
    const late = later(); api.savings.mockReturnValue(late.promise)
    await open(); await reviewProfile(); await w.get('[data-field=acknowledged]').setValue(true)
    late.resolve(savings(saving(2024))); await flushPromises()
    expect((w.get('[data-field=source]').element as HTMLSelectElement).value).toBe('20240')
    expect((w.get('[data-field=acknowledged]').element as HTMLInputElement).checked).toBe(true)
    expect(filled()).toEqual(['nonprofitDppo.confirm'])
  })
  it('úspory během odeslaného potvrzení neztratí požadavek; po ztracené odpovědi se zopakuje totožný', async () => {
    const late = later(), sent = later(); api.savings.mockReturnValue(late.promise); api.confirmProfile.mockReturnValueOnce(sent.promise)
    await open(); await reviewProfile(); await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    late.resolve(savings(saving(2024))); await flushPromises()
    sent.reject(new Error('lost')); await flushPromises()
    expect(filled()).toEqual(['nonprofitDppo.retry'])
    api.confirmProfile.mockResolvedValueOnce({}); await click('nonprofitDppo.retry')
    expect(api.confirmProfile).toHaveBeenCalledTimes(2)
    expect(api.confirmProfile.mock.calls[1]).toEqual(api.confirmProfile.mock.calls[0])
  })
  it('potvrzení profilu nechá rozepsanou úsporu, do načtení nových podkladů ji zamkne', async () => {
    await reviewSaving(); await open(); await fillSaving(); await reviewProfile(); await w.get('[data-field=acknowledged]').setValue(true)
    const late = later(); api.savings.mockReturnValue(late.promise); api.confirmProfile.mockResolvedValue({})
    await click('nonprofitDppo.confirm')
    expect(card('savings').get('fieldset').attributes('disabled')).toBeDefined()
    late.resolve(savings(saving(2024, { eligible_costs: [cost] }))); await flushPromises()
    expect(card('savings').get('fieldset').attributes('disabled')).toBeUndefined()
    expect(w.getComponent(SearchableSelect).props()).toMatchObject({ modelValue: 31 })
    expect(['purpose', 'amount'].map(f => (w.get(`[data-field=${f}]`).element as HTMLInputElement).value)).toEqual(['nonbusiness', '1'])
    expect(discard).not.toHaveBeenCalled()
  })
  it('náklad, který nové podklady nenabízejí, se z rozepsané úspory odebere', async () => {
    await reviewSaving(); await open(); await fillSaving(); await reviewProfile(); await w.get('[data-field=acknowledged]').setValue(true)
    api.savings.mockResolvedValue(savings(saving(2024))); api.confirmProfile.mockResolvedValue({})
    await click('nonprofitDppo.confirm')
    expect(w.getComponent(SearchableSelect).props()).toMatchObject({ modelValue: null })
  })
  it('selže-li nové načtení úspor, staré zůstanou zamčené a jdou načíst znovu', async () => {
    await reviewSaving(); await open(); api.savings.mockRejectedValueOnce(new Error('x')); await click('nonprofitDppo.refresh', bar())
    expect(card('savings').get('fieldset').attributes('disabled')).toBeDefined()
    await click('nonprofitDppo.savingsRetry')
    expect(card('savings').get('fieldset').attributes('disabled')).toBeUndefined()
  })
  it('starší odpověď úspor nepřepíše novější', async () => {
    const old = later(); api.savings.mockReturnValueOnce(old.promise)
    await open(); await click('nonprofitDppo.refresh', bar())
    old.resolve(savings(saving(2024))); await flushPromises()
    expect(w.find('article[data-step=savings]').exists()).toBe(false)
  })
  it('po použití úspory neplatí stará připravenost ani když spadne nové načtení', async () => {
    await reviewSaving(); await open(); await check(ready()); await fillSaving(); await click('nonprofitDppo.previewUse')
    api.confirmUse.mockResolvedValue({ id: 1 }); api.periods.mockRejectedValue(new Error('x'))
    await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    expect(status()).toMatchObject({ filingReady: false, readiness: { checked: false, steps: [] } })
    expect(w.find('[data-test=readiness-recheck]').exists()).toBe(true)
    expect(status()).toMatchObject({ profile: { id: 3 }, profileError: false })
  })
  it('po potvrzení úspory zaměří nadpis její karty, i když se úspory teprve načítají', async () => {
    await reviewSaving(); await open(); await fillSaving(); await click('nonprofitDppo.previewUse')
    api.confirmUse.mockResolvedValue({ id: 1 }); api.savings.mockReturnValue(later().promise)
    await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    expect(document.activeElement).toBe(card('savings').get('h2').element)
  })
  it('souběh otevřených formulářů nechá plné jen jedno tlačítko', async () => {
    await reviewSaving(); await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance'))
    await fillSaving(); await click('nonprofitDppo.previewUse')
    expect(filled()).toEqual(['nonprofitDppo.confirm'])
    w.unmount()
    await reviewSaving(); api.acceptance.mockResolvedValue(acceptance({ accepted: true })); await open(); await click('nonprofitDppo.acceptance.revoke'); await fillSaving(); await click('nonprofitDppo.previewUse')
    expect(filled()).toEqual(['nonprofitDppo.confirm'])
  })
  it('nejistý výsledek snížení zamkne otevřenou rekapitulaci', async () => {
    await open(); await check(ready()); await reviewProfile(); await w.get('[data-field=acknowledged]').setValue(true)
    await w.get('[data-field=reduction]').setValue('5000'); await w.get('[data-field=reduction-evidence]').setValue('Synthetic')
    api.saveReduction.mockRejectedValue(new Error('lost')); await click('nonprofitDppo.saveReduction')
    expect(filled()).toEqual(['nonprofitDppo.retryReduction'])
    expect(button('nonprofitDppo.confirm')!.attributes('disabled')).toBeDefined()
  })
  it('akceptace uložená navzdory ztracené odpovědi nenechá skrytou rozepsanou práci', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue(new Error('lost')); api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await click('nonprofitDppo.acceptance.accept')
    expect(w.find('[role=alert]').exists()).toBe(false)
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it('neuložená akceptace po ztracené odpovědi zůstane rozepsaná a změna období se zeptá', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue(new Error('lost')); await click('nonprofitDppo.acceptance.accept')
    expect(w.get('[role=alert]').text()).toBe('nonprofitDppo.error')
    expect((w.get('[data-field=acceptance-reason]').element as HTMLTextAreaElement).value).toBe('Synthetic')
    discard.mockResolvedValue(false); await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).toHaveBeenCalledTimes(1)
  })
  it('odvolání s výpadkem čtení profilu nenechá přiznání jako připravené', async () => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await open(); await check(ready({ filing_ready: true, operations: operations(YES), preparation_findings: [] }))
    expect(filled()).toEqual(['nonprofitDppo.openFiling'])
    await click('nonprofitDppo.acceptance.revoke'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
    api.changeAcceptance.mockResolvedValue(acceptance()); api.profile.mockRejectedValue(new Error('x'))
    await click('nonprofitDppo.acceptance.revoke')
    expect(status().filingReady).toBe(false)
    expect(filled()).not.toContain('nonprofitDppo.openFiling')
  })
  it('výpočet s nesouhlasícím důkazem řekne proč', async () => {
    api.native.mockResolvedValue(nativeState({ nonprofit_filing_proof_hash: '' }))
    await open(); await check(ready())
    expect(w.get('[data-test=reduction-block]').text()).toBe('nonprofitDppo.reductionState.mismatch')
  })
  it('tlačítka otevírající formulář to oznámí čtečce', async () => {
    await open()
    expect(button('nonprofitDppo.editProfile')!.attributes('aria-expanded')).toBe('false')
    await check(ready())
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))!.attributes('aria-expanded')).toBe('false')
  })
})

describe('rozepsané formuláře vedle sebe a výpadky', () => {
  const later = () => { let resolve!: (v: unknown) => void, reject!: (e: unknown) => void; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }
  const back = async () => { document.dispatchEvent(new Event('visibilitychange')); window.dispatchEvent(new Event('focus')); await flushPromises() }
  const blocked = () => savings(saving(2024, { eligibility: { ready: false, code: 'x', message: 'Synthetic blocked' } }))
  const frozen = () => card('savings').get('fieldset').attributes('disabled') !== undefined
  const value = (field: string) => (w.get(`[data-field=${field}]`).element as HTMLTextAreaElement).value
  const openAccept = async () => { await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance() }

  it('návrat na stránku během načítání úspor kartu nezamkne', async () => {
    api.savings.mockResolvedValue(blocked()); await open()
    const late = later(); api.savings.mockReturnValueOnce(late.promise)
    await click('nonprofitDppo.refresh', bar()); await back()
    late.resolve(blocked()); await flushPromises()
    expect(frozen()).toBe(false)
  })
  it('návrat na stránku po chybě úspor je načte znovu a chybu zruší', async () => {
    api.savings.mockResolvedValue(blocked()); await open()
    api.savings.mockRejectedValueOnce(new Error('x')); await click('nonprofitDppo.refresh', bar())
    expect(frozen()).toBe(true)
    await back()
    expect(w.find('[data-test=savings-failed]').exists()).toBe(false)
    expect(frozen()).toBe(false)
  })
  it('přechod z rozepsané akceptace na profil i její zrušení se zeptá', async () => {
    await openAccept(); discard.mockResolvedValue(false)
    await click('nonprofitDppo.editProfile'); expect(value('acceptance-reason')).toBe('Synthetic')
    await click('common.cancel', card('acceptance')); expect(value('acceptance-reason')).toBe('Synthetic')
    expect(discard).toHaveBeenCalledTimes(2)
    discard.mockResolvedValue(true); await click('nonprofitDppo.editProfile')
    expect(w.find('[data-test=acceptance-form]').exists()).toBe(false)
    discard.mockClear(); await click('common.cancel', card('profile'))
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it('přechod z rozepsaného profilu na akceptaci se zeptá hned a po souhlasu nic nezbude', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Rozepsaný důvod')
    discard.mockResolvedValue(false); await click('nonprofitDppo.acceptance.accept')
    expect(value('profile-reason')).toBe('Rozepsaný důvod')
    discard.mockResolvedValue(true); await click('nonprofitDppo.acceptance.accept')
    expect(w.find('[data-field=profile-reason]').exists()).toBe(false)
    discard.mockClear(); await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it.each([
    ['odmítnutém výpočtu', { response: { status: 409, data: { error: { message: 'Synthetic rejection' } } } }, 'Synthetic rejection', []],
    ['výpadku výpočtu', new Error('x'), 'nonprofitDppo.error', ['nonprofitDppo.checkAgain']],
  ] as const)('rozepsaná akceptace po %s zůstane vidět, ale uložit nejde', async (_name, failure, reason, main) => {
    await openAccept()
    api.native.mockRejectedValueOnce(failure); await check(ready())
    expect(value('acceptance-reason')).toBe('Synthetic')
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))!.attributes('disabled')).toBeDefined()
    expect(card('acceptance').get('[data-test=action-disabled-reason]').text()).toBe(reason)
    expect(filled()).toEqual(main)
  })
  it('rozepsaná akceptace zůstane vidět i bez platné kontroly, uložit nejde a hlavní je ověření', async () => {
    await openAccept()
    api.readiness.mockRejectedValueOnce(new Error('x')); await click('nonprofitDppo.checkAgain')
    expect(value('acceptance-reason')).toBe('Synthetic')
    expect(filled()).toEqual(['nonprofitDppo.checkReadiness'])
    expect(button('nonprofitDppo.acceptance.accept', card('acceptance'))!.attributes('disabled')).toBeDefined()
    expect(card('acceptance').get('[data-test=action-disabled-reason]').text()).toBe('nonprofitDppo.acceptance.notReady')
  })
  it('odvolání bez odpovědi i bez nového stavu: přiznání se nenabízí a stav jde načíst znovu', async () => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await open(); await check(ready({ filing_ready: true, operations: operations(YES), preparation_findings: [] }))
    await click('nonprofitDppo.acceptance.revoke'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
    api.changeAcceptance.mockRejectedValue(new Error('lost')); api.acceptance.mockRejectedValueOnce(new Error('offline'))
    await click('nonprofitDppo.acceptance.revoke')
    expect(status()).toMatchObject({ filingReady: false, acceptance: null, acceptanceError: true })
    expect(button('nonprofitDppo.openFiling')).toBeUndefined()
    expect(w.find('[data-test=acceptance-failed]').exists()).toBe(true)
    // Odvolání se na serveru uložilo: po načtení nezbude formulář ani skrytá rozepsaná práce.
    api.acceptance.mockResolvedValue(acceptance()); await click('nonprofitDppo.savingsRetry', card('acceptance'))
    expect(status()).toMatchObject({ filingReady: false, acceptanceError: false, acceptance: { accepted: false } })
    expect(w.find('[data-test=acceptance-form]').exists()).toBe(false)
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it('souběžnou změnu akceptace načte a rozepsaný text nechá', async () => {
    await openAccept()
    api.changeAcceptance.mockRejectedValueOnce({ response: { status: 409, data: { error: { message: 'Synthetic conflict' } } } })
    api.acceptance.mockResolvedValue(acceptance({ head: { id: 9, created_at: '2026-01-01', reason: 'Synthetic', verification_reference: '' } }))
    await click('nonprofitDppo.acceptance.accept')
    expect(w.get('[role=alert]').text()).toBe('Synthetic conflict'); expect(value('acceptance-reason')).toBe('Synthetic')
    api.changeAcceptance.mockResolvedValueOnce(acceptance({ accepted: true })); await click('nonprofitDppo.acceptance.accept')
    expect(api.changeAcceptance.mock.calls[1]![2]).toMatchObject({ expected_head_id: 9 })
  })
  it('výpadek po odvolání neponechá operace jako dostupné', async () => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    await open(); await check(ready({ filing_ready: true, operations: operations(YES), preparation_findings: [] }))
    await click('nonprofitDppo.acceptance.revoke'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
    api.changeAcceptance.mockResolvedValue(acceptance()); api.profile.mockRejectedValue(new Error('x')); await click('nonprofitDppo.acceptance.revoke')
    expect(w.find('[data-check=finalize][data-severity=ok]').exists()).toBe(false)
  })
  it('zmizelý zdroj úspory nenechá skrytou rozepsanou práci', async () => {
    api.savings.mockResolvedValue(savings(saving(2024))); await open(); await w.get('[data-field=use-evidence]').setValue('Synthetic')
    await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic'); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true)
    api.confirmProfile.mockResolvedValue({}); api.savings.mockResolvedValue(savings()); await click('nonprofitDppo.confirm')
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it('zneplatněnou úsporu jiného období nevydává za použitelnou', async () => {
    api.savings.mockResolvedValue(savings(saving(2025, { void: true }))); await open()
    expect(w.get('[data-test=savings-elsewhere]').text()).toContain('nonprofitDppo.void')
    expect(w.get('[data-test=savings-elsewhere]').text()).not.toContain('savingElsewhere')
  })
  it('stará hláška o uložení nezůstane vedle pozdější chyby', async () => {
    await openAccept(); api.changeAcceptance.mockResolvedValueOnce(acceptance({ accepted: true })); await click('nonprofitDppo.acceptance.accept')
    expect(w.text()).toContain('nonprofitDppo.done.accept')
    await click('nonprofitDppo.acceptance.revoke'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
    api.changeAcceptance.mockRejectedValueOnce({ response: { status: 422 } }); await click('nonprofitDppo.acceptance.revoke')
    expect(w.text()).not.toContain('nonprofitDppo.done.accept')
  })
  it.each([['uzavřené s profilem', 'closed', {}, 2025], ['mimo pravidla', 'open', { operations: { ...operations(), compute: { allowed: false, code: 'x', message: 'x' } } }, 2026]] as const)('výchozí období: poslední ukončené %s', async (_name, state, over, expected) => {
    api.periods.mockResolvedValue([period(2026), period(2025, state)])
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(id === 2025 ? overview(period(2025, state), profile, over) : overview(period(id))))
    await open()
    expect(w.emitted('period')).toEqual([[expected]])
  })
})

describe('stav akceptace a úspor po každé cestě', () => {
  const pendingForever = () => new Promise(() => {})
  const readyToFile = async () => { api.acceptance.mockResolvedValue(acceptance({ accepted: true })); await open(); await check(ready({ filing_ready: true, operations: operations(YES), preparation_findings: [] })) }
  const fillRevoke = async () => { await click('nonprofitDppo.acceptance.revoke'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true) }
  const cost = { cost_line_id: 31, period_id: 2025, date: '2025-04-01', account_code: '501', amount_cents: '5000', available_cents: '5000', allowed_purposes: ['nonbusiness'], assessment_id: 1 }
  const saveProfile = async () => { await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic'); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true); api.confirmProfile.mockResolvedValue({}); await click('nonprofitDppo.confirm') }

  it('po odvolání nenabídne přiznání ani na chvíli, než se načtou operace', async () => {
    await readyToFile(); expect(status().filingReady).toBe(true)
    await fillRevoke(); api.changeAcceptance.mockResolvedValue(acceptance()); api.profile.mockReturnValue(pendingForever())
    await click('nonprofitDppo.acceptance.revoke')
    expect(status().acceptance?.accepted).toBe(false)
    for (const [value] of w.emitted<[NonprofitDppoStatus]>('status')!) expect(value.acceptance?.accepted === false && value.filingReady).toBe(false)
    expect(button('nonprofitDppo.openFiling')).toBeUndefined()
  })
  it('uložené odvolání po ztracené odpovědi uklidí i nové ověření připravenosti', async () => {
    await readyToFile(); await fillRevoke()
    api.changeAcceptance.mockRejectedValue(new Error('lost')); api.acceptance.mockRejectedValueOnce(new Error('offline')); await click('nonprofitDppo.acceptance.revoke')
    expect(w.find('[data-check=finalize][data-severity=ok]').exists()).toBe(false)
    api.acceptance.mockResolvedValue(acceptance()); await check(ready())
    await click('nonprofitDppo.acceptance.accept', card('acceptance'))
    expect(discard).not.toHaveBeenCalled()
    expect(w.find('[data-field=acceptance-reference]').exists()).toBe(true)
  })
  it('zablokovaná úspora nenechá skrytou rozepsanou částku', async () => {
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost] }))); await open(); await w.get('[data-field=amount]').setValue('1'); await w.get('[data-field=use-evidence]').setValue('Synthetic')
    api.savings.mockResolvedValue(savings(saving(2024, { eligibility: { ready: false, code: 'x', message: 'x' } }))); await saveProfile()
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it('nová úspora bez dalšího období se do použité ve vybraném období nepočítá', async () => {
    api.periods.mockResolvedValue([period(2025), period(2024, 'closed')])
    api.savings.mockResolvedValue(savings(saving(2024, { remaining_cents: '0' }), saving(2025, { next_period: null }))); await open()
    expect(status().savingsUsed).toEqual({ used: 21000, remaining: 0 })
  })
  it('jinde vyčerpaná úspora nenechá skrytou rozepsanou částku', async () => {
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost] }))); await open(); await w.get('[data-field=amount]').setValue('1'); await w.get('[data-field=use-evidence]').setValue('Synthetic')
    expect(status().unsaved).toEqual(['savings'])
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost], remaining_cents: '0' }))); await saveProfile()
    expect(status().unsaved).toEqual([])
  })
  it('použití zrušené jinde zmizí z výběru a náhled zrušení je zašedlý', async () => {
    const use = { id: 5, operation: 'use', cost_line_id: 31, amount_cents: '100', original_id: null }
    api.savings.mockResolvedValue(savings(saving(2024, { events: [use] }))); await open(); await w.get('[data-field=event]').setValue('5')
    expect(button('nonprofitDppo.previewReverse')!.attributes('disabled')).toBeUndefined()
    api.savings.mockResolvedValue(savings(saving(2024, { events: [use, { ...use, id: 6, operation: 'reverse_use', original_id: 5 }] }))); await saveProfile()
    expect((w.get('[data-field=event]').element as HTMLSelectElement).value).toBe('0')
    expect(button('nonprofitDppo.previewReverse')!.attributes('disabled')).toBeDefined()
    expect(card('savings').get('[data-test=action-disabled-reason]').text()).toBe('nonprofitDppo.reverseNone')
  })
  it('konflikt akceptace zůstane vypsaný, i když se mezitím změnil profil', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue({ response: { status: 409, data: { error: { message: 'Synthetic conflict' } } } })
    api.profile.mockResolvedValue(overview(period(2025), { ...profile, id: 4, revision_no: 2 })); await click('nonprofitDppo.acceptance.accept')
    expect(w.get('[role=alert]').text()).toBe('Synthetic conflict')
    expect(status().readiness.checked).toBe(false)
  })
  it('období bez pravidel pošle stavu stránky důvod serveru', async () => {
    const blocked = { allowed: false, code: 'nonprofit_dppo_ruleset_not_supported', message: 'Synthetic year' }
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id), profile, { operations: { compute: blocked, finalize: blocked, export_xml: blocked, submit: blocked } }))); await open()
    expect(status().returnBlock).toEqual({ code: 'nonprofit_dppo_ruleset_not_supported', message: 'Synthetic year' })
  })
  it('období bez formuláře po odvolání s výpadkem dál nevyzývá k akceptaci', async () => {
    const blocked = { allowed: false, code: 'nonprofit_dppo_form_period_not_supported', message: 'Synthetic period' }
    api.acceptance.mockResolvedValue(acceptance({ accepted: true })); await open(); await check(ready({ operations: operations(blocked), preparation_findings: [] }))
    await fillRevoke(); api.changeAcceptance.mockResolvedValue(acceptance()); api.profile.mockRejectedValue(new Error('x')); await click('nonprofitDppo.acceptance.revoke')
    expect(filled()).toEqual([])
    expect(status().formPeriodUnsupported).toBe(true)
  })
  it('stará hláška o uložení zmizí i při dalším náhledu úspory', async () => {
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost] }))); await open(); await saveProfile()
    expect(w.text()).toContain('nonprofitDppo.done.profile')
    w.getComponent(SearchableSelect).vm.$emit('update:modelValue', 31); await flushPromises(); await w.get('[data-field=purpose]').setValue('nonbusiness'); await w.get('[data-field=amount]').setValue('1'); await w.get('[data-field=use-evidence]').setValue('Synthetic')
    api.previewUse.mockRejectedValue({ response: { status: 409 } }); await click('nonprofitDppo.previewUse')
    expect(w.text()).not.toContain('nonprofitDppo.done.profile')
  })
  it('změna zdroje úspory nenechá skrytý rozepsaný doklad', async () => {
    api.savings.mockResolvedValue(savings(saving(2024))); await open(); await w.get('[data-field=use-evidence]').setValue('Synthetic')
    await w.get('[data-field=source]').setValue('0'); await flushPromises()
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(discard).not.toHaveBeenCalled()
  })
  it('konflikt s neúspěšným načtením akceptace nenechá operace jako dostupné', async () => {
    await readyToFile(); await fillRevoke()
    api.changeAcceptance.mockRejectedValue({ response: { status: 409, data: { error: { message: 'Synthetic conflict' } } } }); api.acceptance.mockRejectedValue(new Error('offline'))
    await click('nonprofitDppo.acceptance.revoke')
    expect(w.find('[data-check=finalize][data-severity=ok]').exists()).toBe(false)
    expect(w.get('[role=alert]').text()).toBe('Synthetic conflict')
  })
  it('po akceptaci řekne, že profil mezitím změnil někdo jiný', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockResolvedValue(acceptance({ accepted: true })); api.profile.mockResolvedValue(overview(period(2025), { ...profile, id: 4, revision_no: 2 }))
    await click('nonprofitDppo.acceptance.accept')
    expect(w.get('[role=alert]').text()).toBe('nonprofitDppo.profileChanged')
    expect(status().readiness.checked).toBe(false)
  })
})

describe('obrazovka na akci vždy odpoví', () => {
  const cost = { cost_line_id: 31, period_id: 2025, date: '2025-02-01', account_code: '501', description: 'Synthetic', document_ref: 'S-1', amount_cents: '5000', available_cents: '5000', activity_kind: 'main', allowed_purposes: ['nonbusiness'] }
  const plan = { operation: 'use', source_id: 20240, source_hash: 's', head_hash: 'head', period_id: 2025, cost_line_id: 31, amount_cents: '100', preview_hash: 'p', proof: {} }
  const conflict = { response: { status: 409, data: { error: { message: 'Synthetic conflict' } } } }
  const withSaving = async (over: object = {}) => { api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost], ...over }))); await open() }
  const fillSaving = async () => { w.getComponent(SearchableSelect).vm.$emit('update:modelValue', 31); await flushPromises(); await w.get('[data-field=purpose]').setValue('nonbusiness'); await w.get('[data-field=amount]').setValue('1'); await w.get('[data-field=use-evidence]').setValue('Synthetic') }
  const incomplete = () => w.find('[data-test=saving-incomplete]')
  const later = () => { let resolve!: (v: unknown) => void, reject!: (e: unknown) => void; const promise = new Promise((a, b) => { resolve = a; reject = b }); return { promise, resolve, reject } }
  const scrolled = vi.fn()
  let here = true
  const original = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'scrollIntoView')
  beforeEach(() => { here = true; scrolled.mockReset(); vi.spyOn(document, 'hasFocus').mockImplementation(() => here); Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { configurable: true, value(this: HTMLElement) { scrolled(this) } }) })
  afterEach(() => { vi.restoreAllMocks(); if (original) Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', original); else delete (HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView })
  /** Jediná chyba akce na stránce, v kartě `step` (null = pod hlavičkou), stránka na ni najela a má fokus. */
  const expectError = (step: string | null, text: string) => {
    const errors = w.findAll('[data-action-error]')
    expect(errors.map(e => e.text())).toEqual([text])
    expect(errors[0]!.element.closest('article')?.getAttribute('data-step') ?? null).toBe(step)
    expect(scrolled).toHaveBeenLastCalledWith(errors[0]!.element)
    expect(document.activeElement).toBe(errors[0]!.element)
  }

  it('nevyplněné použití úspory řekne, co doplnit, a s úpravou výzva zmizí', async () => {
    await withSaving(); await click('nonprofitDppo.previewUse')
    expect(api.previewUse).not.toHaveBeenCalled()
    expect(incomplete().text()).toBe('nonprofitDppo.savingIncomplete')
    await w.get('[data-field=amount]').setValue('1')
    expect(incomplete().exists()).toBe(false)
  })
  it('u hospodářské činnosti výzva jmenuje i potvrzení a zdůvodnění', async () => {
    await withSaving({ eligible_costs: [{ ...cost, requires_nonbusiness_confirmation: true }] }); await fillSaving(); await click('nonprofitDppo.previewUse')
    expect(api.previewUse).not.toHaveBeenCalled()
    expect(incomplete().text()).toBe('nonprofitDppo.savingIncompleteActivity')
  })
  it('zrušení použití bez důvodu řekne, co chybí', async () => {
    await withSaving({ events: [{ id: 5, operation: 'use', original_id: null, cost_line_id: 31, amount_cents: '100' }] })
    await click('nonprofitDppo.previewReverse')
    expect(incomplete().text()).toBe('nonprofitDppo.reverseIncomplete')
    await w.get('[data-field=event]').setValue('5')
    expect(incomplete().exists()).toBe(false)
    await click('nonprofitDppo.previewReverse')
    expect(api.previewReverse).not.toHaveBeenCalled()
    expect(incomplete().text()).toBe('nonprofitDppo.reverseIncomplete')
  })
  it('výzva k doplnění nepřejde do jiného období ani přes obnovení', async () => {
    api.periods.mockResolvedValue([period(2027), period(2025)])
    await withSaving({ source: { ...saving(2023).source } }); await click('nonprofitDppo.previewUse')
    await click('nonprofitDppo.refresh', bar())
    expect(incomplete().exists()).toBe(false)
    await click('nonprofitDppo.previewUse'); expect(incomplete().exists()).toBe(true)
    await w.get('[data-field=period]').setValue('2027'); await flushPromises()
    expect(w.find('[data-field=cost]').exists()).toBe(true)
    expect(incomplete().exists()).toBe(false)
    api.periods.mockResolvedValue([period(2026), period(2025)])
    w.unmount()
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id), null)))
    await open(); await click('nonprofitDppo.reviewProfile')
    expect(w.find('[data-test=profile-incomplete]').exists()).toBe(true)
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(w.find('[data-test=profile-incomplete]').exists()).toBe(false)
  })
  it('neúplné snížení řekne, co chybí', async () => {
    await open(); await check(ready()); await w.get('[data-field=reduction]').setValue('5'); await click('nonprofitDppo.saveReduction')
    expect(w.find('[data-test=reduction-incomplete]').exists()).toBe(true)
    await w.get('[data-field=reduction-evidence]').setValue('Synthetic'); await w.get('[data-field=reduction]').setValue('5,5'); await click('nonprofitDppo.saveReduction')
    expect(api.saveReduction).not.toHaveBeenCalled()
    expect(card('reduction').get('[data-test=reduction-incomplete]').text()).toBe('nonprofitDppo.reductionIncomplete')
    await w.get('[data-field=reduction]').setValue('5')
    expect(w.find('[data-test=reduction-incomplete]').exists()).toBe(false)
  })

  it('rekapitulace profilu i úspory převezme fokus', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null))
    await withSaving(); await fillProfile(); await click('nonprofitDppo.reviewProfile')
    expect(document.activeElement).toBe(card('profile').get('[data-test=confirmation] h3').element)
    // Potvrzení je až pod položkami, stránka se na rekapitulaci posune.
    expect(scrolled).toHaveBeenCalledWith(card('profile').get('[data-test=confirmation]').element)
    w.unmount()
    api.previewUse.mockResolvedValue(plan)
    await withSaving(); await fillSaving(); await click('nonprofitDppo.previewUse')
    expect(document.activeElement).toBe(card('savings').get('[data-test=confirmation] h3').element)
  })
  it('zrušený formulář vrátí fokus na svou kartu', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.editProfile'); await click('common.cancel', card('profile'))
    expect(document.activeElement).toBe(card('profile').get('h2').element)
    await click('nonprofitDppo.acceptance.accept', card('acceptance')); await click('common.cancel', card('acceptance'))
    expect(document.activeElement).toBe(card('acceptance').get('h2').element)
  })

  it('odmítnutá kontrola úspory je vidět v její kartě a další pokus ji zruší', async () => {
    await withSaving(); await fillSaving(); api.previewUse.mockRejectedValueOnce(conflict); await click('nonprofitDppo.previewUse')
    expectError('savings', 'Synthetic conflict')
    api.previewUse.mockResolvedValue(plan); await click('nonprofitDppo.previewUse')
    expect(w.find('[data-action-error]').exists()).toBe(false)
  })
  it('odmítnuté potvrzení profilu je vidět v kartě profilu', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null)); await open(); await fillProfile(); await click('nonprofitDppo.reviewProfile')
    await w.get('[data-field=acknowledged]').setValue(true); api.confirmProfile.mockRejectedValue(conflict); await click('nonprofitDppo.confirm')
    expectError('profile', 'Synthetic conflict')
  })
  it('nejisté potvrzení úspory řekne výsledek u tlačítka, kterým jde zopakovat', async () => {
    api.previewUse.mockResolvedValue(plan); await withSaving(); await fillSaving(); await click('nonprofitDppo.previewUse')
    await w.get('[data-field=acknowledged]').setValue(true); api.confirmUse.mockRejectedValue(new Error('lost')); await click('nonprofitDppo.confirm')
    expectError('savings', 'nonprofitDppo.uncertain')
    expect(button('nonprofitDppo.retry', card('savings'))).toBeDefined()
  })
  it('odmítnutá akceptace je vidět v kroku Akceptace', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue(conflict); await click('nonprofitDppo.acceptance.accept')
    expectError('acceptance', 'Synthetic conflict')
  })
  it('akceptace, která se po výpadku neuložila, to řekne v kroku Akceptace', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue({ response: { status: 503 } }); await click('nonprofitDppo.acceptance.accept')
    expectError('acceptance', 'nonprofitDppo.error')
    expect(w.find('[data-test=acceptance-form]').exists()).toBe(true)
  })
  it('odmítnuté odvolání akceptace je vidět v kroku Akceptace', async () => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true })); await open(); await click('nonprofitDppo.acceptance.revoke')
    await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
    api.changeAcceptance.mockRejectedValue({ response: { status: 422, data: { error: { message: 'Synthetic refusal' } } } }); await click('nonprofitDppo.acceptance.revoke')
    expectError('acceptance', 'Synthetic refusal')
  })
  it('uložená akceptace nevezme klávesnici, když uživatel píše v jiném panelu', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockResolvedValue(acceptance({ accepted: true })); here = false; (document.activeElement as HTMLElement).blur()
    await click('nonprofitDppo.acceptance.accept')
    expect(scrolled).toHaveBeenLastCalledWith(card('acceptance').element)
    expect(document.activeElement).toBe(document.body)
  })
  it('neodstraněný neplatný vstup je vidět v kartě Snížení', async () => {
    api.native.mockResolvedValue(nativeState({ preliminary: true, invalid_inputs: [{ kind: 'loss_carryforward', id: '', code: 'loss_allocation_insufficient', message: 'Synthetic', amount: 5, limit: null, value: 5, removal: { loss_carryforward: 0 } }] }))
    await open(); await check(ready()); api.saveInputs.mockRejectedValue(conflict)
    w.findComponent({ name: 'InvalidReturnInputs' }).vm.$emit('remove', { loss_carryforward: 0 }); await flushPromises()
    expectError('reduction', 'Synthetic conflict')
  })
  it('odmítnutá kontrola připravenosti je vidět v její kartě', async () => {
    await open(); api.readiness.mockRejectedValueOnce(conflict); await click('nonprofitDppo.checkReadiness')
    expectError('readiness', 'Synthetic conflict')
  })
  it('akceptace, která se znovu nenačte, to řekne v kroku Akceptace po kontrole i po dalším pokusu', async () => {
    api.acceptance.mockRejectedValue(conflict); await open(); await check(ready())
    expectError('acceptance', 'Synthetic conflict')
    ;(document.activeElement as HTMLElement).blur()
    await click('nonprofitDppo.savingsRetry', card('acceptance'))
    expectError('acceptance', 'Synthetic conflict')
  })
  it('hláška se neobjeví nejdřív pod hlavičkou, když po chybě následuje další čtení', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    const slow = later(); api.changeAcceptance.mockRejectedValue(conflict); api.profile.mockReturnValue(slow.promise)
    await click('nonprofitDppo.acceptance.accept')
    expectError('acceptance', 'Synthetic conflict')
    const moves = scrolled.mock.calls.length
    slow.resolve(overview()); await flushPromises()
    expectError('acceptance', 'Synthetic conflict')
    expect(scrolled).toHaveBeenCalledTimes(moves)
  })
  it('neúplný další pokus nenechá vedle výzvy starou chybu', async () => {
    await withSaving(); await fillSaving(); api.previewUse.mockRejectedValueOnce(conflict); await click('nonprofitDppo.previewUse')
    await w.get('[data-field=use-evidence]').setValue(''); await click('nonprofitDppo.previewUse')
    expect(w.find('[data-action-error]').exists()).toBe(false)
    expect(incomplete().exists()).toBe(true)
  })
  it('konflikt u neplatného vstupu je v kartě Snížení hned, ještě před novým načtením přiznání', async () => {
    api.native.mockResolvedValue(nativeState({ preliminary: true, invalid_inputs: [{ kind: 'loss_carryforward', id: '', code: 'loss_allocation_insufficient', message: 'Synthetic', amount: 5, limit: null, value: 5, removal: { loss_carryforward: 0 } }] }))
    await open(); await check(ready())
    api.saveInputs.mockRejectedValue({ response: { status: 409, data: { error: { code: 'version_conflict', message: 'Synthetic conflict' } } } }); api.native.mockReturnValue(later().promise)
    const reads = api.native.mock.calls.length
    w.findComponent({ name: 'InvalidReturnInputs' }).vm.$emit('remove', { loss_carryforward: 0 }); await flushPromises()
    expect(api.native).toHaveBeenCalledTimes(reads + 1)
    expectError('reduction', 'Synthetic conflict')
  })
  it('úspěch stránku posune, ale klávesnici uživateli v jiném panelu nevezme', async () => {
    api.previewUse.mockResolvedValue(plan); await withSaving(); await fillSaving(); await click('nonprofitDppo.previewUse')
    await w.get('[data-field=acknowledged]').setValue(true); api.confirmUse.mockResolvedValue({}); here = false; (document.activeElement as HTMLElement).blur()
    await click('nonprofitDppo.confirm')
    expect(scrolled).toHaveBeenLastCalledWith(card('savings').element)
    expect(document.activeElement).toBe(document.body)
  })
  it('po uložení úspory neposouvá období, na které mezitím vedl odkaz', async () => {
    api.previewUse.mockResolvedValue(plan); await withSaving(); await fillSaving(); await click('nonprofitDppo.previewUse')
    await w.get('[data-field=acknowledged]').setValue(true); const slow = later(); api.confirmUse.mockReturnValue(slow.promise)
    await button('nonprofitDppo.confirm')!.trigger('click'); await flushPromises(); await w.setProps({ initialPeriod: 2026 }); scrolled.mockClear()
    slow.resolve({}); await flushPromises()
    expect(status().period?.id).toBe(2026)
    expect(scrolled).not.toHaveBeenCalled()
  })
  it('hláška o změně profilu zůstane u svého období, i když mezitím přišel odkaz na jiné', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    const slow = later(); api.changeAcceptance.mockReturnValue(slow.promise)
    await button('nonprofitDppo.acceptance.accept')!.trigger('click'); await w.setProps({ initialPeriod: 2026 })
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id), { ...profile, id: 4, revision_no: 2 })))
    slow.resolve(acceptance({ accepted: true })); await flushPromises()
    expect(status().period?.id).toBe(2025)
    expect(w.find('[data-action-error]').exists()).toBe(true)
    expect(w.emitted('period')!.at(-1)).toEqual([2025])
  })
  it('chyba ani rekapitulace nevezmou klávesnici, když uživatel píše v jiném panelu', async () => {
    api.previewUse.mockRejectedValueOnce(conflict).mockResolvedValue(plan); await withSaving(); await fillSaving(); here = false
    const before = document.activeElement
    await click('nonprofitDppo.previewUse'); expect(scrolled).toHaveBeenLastCalledWith(w.get('[data-action-error]').element)
    await click('nonprofitDppo.previewUse'); expect(w.find('[data-test=confirmation]').exists()).toBe(true)
    expect(document.activeElement).toBe(before)
  })
  it('chyba, po které se karty načetly znovu, je pod hlavičkou', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockResolvedValue(acceptance({ accepted: true })); api.profile.mockResolvedValue(overview(period(2025), { ...profile, id: 4, revision_no: 2 }))
    await click('nonprofitDppo.acceptance.accept')
    expectError(null, 'nonprofitDppo.profileChanged')
  })
  it('chyba načtení období fokus nebere', async () => {
    api.profile.mockRejectedValue({ response: { status: 500 } }); await open()
    expect(w.find('[data-action-error]').exists()).toBe(true)
    expect(document.activeElement).toBe(document.body)
  })

  it('při načítání období to řekne a po načtení nebo chybě hláška zmizí', async () => {
    let resolve!: (v: unknown) => void, reject!: (e: unknown) => void
    const shown = () => w.find('[data-test=loading]').exists()
    api.periods.mockReturnValueOnce(new Promise(r => { resolve = r })); await open()
    expect(shown()).toBe(true)
    resolve([period(2026), period(2025)]); await flushPromises()
    expect(shown()).toBe(false)
    api.profile.mockReturnValueOnce(new Promise((_r, e) => { reject = e })); await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect(shown()).toBe(true)
    reject(new Error('x')); await flushPromises()
    expect(shown()).toBe(false)
    // Obnovení po chybě profilu: než dorazí období, stránka nesmí být prázdná bez vysvětlení.
    api.periods.mockReturnValueOnce(new Promise(r => { resolve = r })); await click('nonprofitDppo.refresh', bar())
    expect(shown()).toBe(true)
    expect(status()).toMatchObject({ loading: true, profileError: false })
    resolve([period(2026), period(2025)]); await flushPromises()
    expect(shown()).toBe(false)
  })
})

describe('jeden krok na obrazovce', () => {
  const keys = () => w.findAll('article[data-step]').filter(a => (a.element as HTMLElement).style.display !== 'none').map(a => a.attributes('data-step'))
  const step = async (key: string) => { (w.vm as unknown as { openStep: (key: string) => void }).openStep(key); await flushPromises() }
  const notice = (key: string) => card(key).find('[data-test=step-notice]')
  it('ukáže krok na řadě a po výběru v seznamu jen vybraný, i nedostupný s důvodem', async () => {
    await open({ currentStep: 'readiness', step: null })
    expect(keys()).toEqual(['readiness'])
    await step('reduction')
    expect(keys()).toEqual(['reduction'])
    expect(w.emitted('step')).toEqual([['reduction']])
    expect(card('reduction').get('[data-test=reduction-block]').text()).toBe('nonprofitDppo.reductionState.check')
    expect(document.activeElement).toBe(card('reduction').get('h2').element)
    await step('return')
    expect(card('return').get('[data-test=not-ready]').text()).toBe('nonprofitDppo.notReady')
  })
  it('krok z odkazu otevře rovnou a další odkaz ho přepne', async () => {
    await open({ currentStep: 'readiness', step: 'acceptance' })
    expect(keys()).toEqual(['acceptance'])
    await w.setProps({ step: 'profile' }); await flushPromises()
    expect(keys()).toEqual(['profile'])
    await w.setProps({ step: null }); await flushPromises()
    expect(keys()).toEqual(['readiness'])
    // Úspora bez zdroje krok nemá: odkaz na ni skončí na kroku na řadě.
    await w.setProps({ step: 'savings' }); await flushPromises()
    expect(keys()).toEqual(['readiness'])
  })
  it('dokud se neví, který krok je na řadě, žádný nevydává za aktuální', async () => {
    await open({ currentStep: 'loading' })
    expect(keys()).toEqual([])
    await w.setProps({ currentStep: 'profile' }); await flushPromises()
    expect(keys()).toEqual(['profile'])
  })
  it('potvrzený profil to řekne a pustí na další krok', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null)); api.confirmProfile.mockResolvedValue({})
    await open({ currentStep: 'profile', step: null })
    await fillProfile(); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true)
    api.profile.mockResolvedValue(overview(period(2025)))
    await click('nonprofitDppo.confirm')
    await w.setProps({ currentStep: 'readiness' }); await flushPromises()
    expect(keys()).toEqual(['readiness'])
    expect(notice('readiness').text()).toBe('nonprofitDppo.done.profile')
    // Hláška platí jen do dalšího přepnutí.
    await step('profile'); await step('readiness')
    expect(notice('readiness').exists()).toBe(false)
  })
  it('úspěšné ověření pustí dál, neúspěšné zůstane s nálezem na očích', async () => {
    await open({ currentStep: 'readiness', step: null })
    await check(failure('sources', 'nonprofit_dppo_assessment_required'))
    await w.setProps({ currentStep: 'assessment' }); await flushPromises()
    expect(keys()).toEqual(['readiness'])
    expect(notice('readiness').exists()).toBe(false)
    await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await flushPromises()
    expect(keys()).toEqual(['acceptance'])
    expect(notice('acceptance').text()).toBe('nonprofitDppo.done.readiness')
  })
  it('u chybějícího profilu nabídne ověření jako hlavní opravu přechod na profil', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null))
    await open({ currentStep: 'profile', step: 'readiness' })
    await check(failure('legal_profile', 'nonprofit_dppo_legal_profile_required'))
    const fix = card('readiness').get('[data-test=readiness-profile]')
    expect(fix.classes()).toContain('bg-primary-600')
    await fix.trigger('click'); await flushPromises()
    expect(keys()).toEqual(['profile'])
  })
  it('rozepsaný profil ve skrytém kroku nevezme hlavní tlačítko akceptaci', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await step('profile')
    await click('nonprofitDppo.editProfile')
    expect(filled()).toEqual(['nonprofitDppo.reviewProfile'])
    await step('acceptance')
    expect(filled()).toEqual(['nonprofitDppo.acceptance.accept'])
    await step('profile')
    expect(filled()).toEqual(['nonprofitDppo.reviewProfile'])
  })
  it('chybí-li profil i členění, má hlavní tlačítko profil, stejně jako seznam kroků', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null))
    await open({ currentStep: 'profile', step: 'readiness' })
    const both = failure('sources', 'nonprofit_dppo_sources_incomplete')
    await check({ ...both, readiness_steps: STEPS.map(step => ({ step, status: ['sources', 'legal_profile'].includes(step) ? 'failed' : 'not_evaluated', code: step === 'sources' ? 'nonprofit_dppo_sources_incomplete' : 'nonprofit_dppo_legal_profile_required', message: step })) })
    expect(card('readiness').get('[data-test=readiness-profile]').classes()).toContain('bg-primary-600')
    expect(card('readiness').get('[data-test=readiness-link]').classes()).not.toContain('bg-primary-600')
  })
  it('snížení je neznámé, dokud se přiznání nenačte', async () => {
    await open({ currentStep: 'readiness', step: null })
    expect(status().reduction).toBeNull()
    await check(ready())
    expect(status().reduction).toBe(0)
  })
  it('formulář akceptace radí, jak ověření popsat', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready()); await w.setProps({ currentStep: 'acceptance' }); await flushPromises()
    await click('nonprofitDppo.acceptance.accept')
    expect(card('acceptance').text()).toContain('nonprofitDppo.acceptance.referenceExample')
  })
  it('snížení, které se neuložilo kvůli cizí změně, uložení nepotvrdí a krok zůstane s chybou', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await step('reduction')
    await w.get('[data-field=reduction]').setValue('5000'); await w.get('[data-field=reduction-evidence]').setValue('Synthetic')
    api.saveReduction.mockRejectedValueOnce(new Error('lost')); await click('nonprofitDppo.saveReduction')
    expect(document.activeElement).toBe(card('reduction').get('[role=alert]').element)
    api.native.mockResolvedValue(nativeState({ return: { type: 'po', year: 2025, inputs: { nonprofit: { reduction_kc: 700 } }, status: 'draft', row_version: 5 } }))
    await click('nonprofitDppo.retryReduction')
    expect(api.saveReduction).toHaveBeenCalledTimes(1)
    expect(keys()).toEqual(['reduction'])
    expect(w.find('[data-test=step-notice]').exists()).toBe(false)
    expect(card('reduction').get('[role=alert]').text()).toBe('nonprofitDppo.stale')
    expect(document.activeElement).toBe(card('reduction').get('[role=alert]').element)
  })
  it('odkaz bez kroku neschová nejistý výsledek, otevře se až po jeho vyřešení', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null)); api.confirmProfile.mockRejectedValueOnce(new Error('lost'))
    await open({ currentStep: 'readiness', step: 'profile' })
    await fillProfile(); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    await w.setProps({ step: 'return' }); await flushPromises()
    expect(keys()).toEqual(['profile'])
    expect(filled()).toEqual(['nonprofitDppo.retry'])
    await w.setProps({ step: null }); await flushPromises()
    expect(keys()).toEqual(['profile'])
    api.confirmProfile.mockResolvedValue({}); api.profile.mockResolvedValue(overview(period(2025)))
    await click('nonprofitDppo.retry')
    expect(keys()).toEqual(['readiness'])
  })
  it('krok z odkazu, který přišel během zápisu, platí i po úspěšném opakování', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null)); api.confirmProfile.mockRejectedValueOnce(new Error('lost'))
    await open({ currentStep: 'readiness', step: 'profile' })
    await fillProfile(); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    await w.setProps({ step: 'return' }); await flushPromises()
    api.confirmProfile.mockResolvedValue({}); api.profile.mockResolvedValue(overview(period(2025)))
    await click('nonprofitDppo.retry')
    expect(keys()).toEqual(['return'])
  })
  it('odmítnuté přepnutí období z odkazu nechá i původní krok, přijaté otevře nový', async () => {
    await open({ currentStep: 'readiness', step: 'profile', initialPeriod: 2025 })
    await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic')
    discard.mockResolvedValueOnce(false)
    await w.setProps({ initialPeriod: 2026, step: 'acceptance' }); await flushPromises()
    expect(keys()).toEqual(['profile'])
    expect(w.emitted('step')!.at(-1)).toEqual(['profile'])
    expect(w.emitted('period')!.at(-1)).toEqual([2025])
    await w.setProps({ initialPeriod: 2025, step: 'profile' }); await flushPromises()
    await w.setProps({ initialPeriod: 2026, step: 'acceptance' }); await flushPromises()
    expect(status().period?.id).toBe(2026)
    expect(keys()).toEqual(['acceptance'])
  })
  it('odmítnuté podklady řekne i krok posouzení, se stejnou opravou jako připravenost', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(failure('sources', 'nonprofit_dppo_sources_incomplete'))
    const fix = card('readiness').get('[data-test=readiness-link]').attributes('data-to')
    await step('assessment')
    expect(card('assessment').get('[data-test=assessment-problem]').text()).toBe('Synthetic server text')
    const link = card('assessment').findAll('a').find(a => a.text() === 'nonprofitDppo.readiness.links.complete')!
    expect(link.attributes('data-to')).toBe(fix)
    expect(link.classes()).toContain('bg-primary-600')
  })
  it('uložené potvrzení řekne i tehdy, když se po něm nepodaří nové načtení', async () => {
    for (const failing of ['acceptance', 'profile', 'periods'] as const) {
      api.confirmProfile.mockResolvedValue({})
      await open({ currentStep: 'profile', step: 'profile' })
      await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic'); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true)
      api[failing].mockRejectedValueOnce(new Error('offline'))
      await click('nonprofitDppo.confirm')
      // Bez načteného profilu stránka panely nemá a kroky nevede.
      if (failing !== 'acceptance') await w.setProps({ currentStep: null })
      expect(w.text(), failing).toContain('nonprofitDppo.done.profile')
      expect(w.get('[data-action-error]').text(), failing).toBe('nonprofitDppo.error')
      w.unmount()
    }
  })
  it('nejasný výsledek akceptace řekne, když ho nejde ani ověřit', async () => {
    await open(); await check(ready()); await click('nonprofitDppo.acceptance.accept', card('acceptance')); await fillAcceptance()
    api.changeAcceptance.mockRejectedValue(new Error('lost')); api.acceptance.mockRejectedValue(new Error('offline'))
    await click('nonprofitDppo.acceptance.accept', card('acceptance'))
    expect(w.text()).toContain('nonprofitDppo.acceptance.unknownResult')
  })
  it('rekapitulace ve skrytém kroku nevezme hlavní tlačítko akceptaci', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await step('profile')
    await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic'); await click('nonprofitDppo.reviewProfile')
    expect(filled()).toEqual(['nonprofitDppo.confirm'])
    await step('acceptance')
    expect(filled()).toEqual(['nonprofitDppo.acceptance.accept'])
    expect(card('acceptance').find('[data-test=reduction-before-acceptance]').exists()).toBe(true)
  })
  it('bez přečteného přiznání akceptace o snížení nic netvrdí', async () => {
    await open({ currentStep: 'acceptance', step: null, canReadReports: false }); await check(ready()); await step('acceptance')
    expect(card('acceptance').find('[data-test=reduction-before-acceptance]').exists()).toBe(false)
  })
  it('snížení posílá na stejný krok jako seznam, když chybí profil i členění', async () => {
    await open()
    await check({ ...failure('sources', 'x'), readiness_steps: STEPS.map(step => ({ step, status: ['sources', 'legal_profile'].includes(step) ? 'failed' : 'not_evaluated', code: 'x', message: step })) })
    expect(card('reduction').get('[data-test=reduction-block]').text()).toContain('readiness.steps.legal_profile')
  })
  it('nenačtený výpočet po ověření ohlásí k novému ověření', async () => {
    api.native.mockRejectedValue(new Error('offline')); await open(); await check(ready())
    expect(status().readiness).toMatchObject({ checked: true, reload: true })
    api.native.mockResolvedValue(nativeState()); await check(ready())
    expect(status().readiness.reload).toBe(false)
  })
  it('chybějící akceptace není chyba připravenosti, stojí jen u přiznání', async () => {
    await open(); await check(ready({ preparation_findings: [{ code: NOT_ACCEPTED.code, message: NOT_ACCEPTED.message }, { code: 'other', message: 'Synthetic other' }] }))
    expect(card('readiness').findAll('[data-severity=error]').map(row => row.attributes('data-check'))).toEqual(['other'])
    expect(card('return').get('[data-check=finalize]').text()).toContain('nonprofitDppo.operations.notAccepted')
  })
  it('bez ověřeného výpočtu není žádná operace přiznání OK', async () => {
    await open(); await check(failure('sources', 'x'))
    expect(card('return').findAll('[data-check]').map(row => row.attributes('data-severity'))).toEqual(['pending', 'pending', 'pending', 'pending'])
    expect(card('return').get('[data-test=not-ready]').text()).toBe('nonprofitDppo.notReady')
  })
  it('ověření s nálezem vrátí fokus na nadpis kroku', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(failure('sources', 'x'))
    expect(document.activeElement).toBe(card('readiness').get('h2').element)
  })
  it('neúplný formulář označí chybějící pole a první zaměří', async () => {
    const cost = { cost_line_id: 31, period_id: 2025, date: '2025-04-01', account_code: '501', amount_cents: '5000', available_cents: '5000', allowed_purposes: ['nonbusiness'], assessment_id: 1 }
    const invalid = (key: string) => card(key).findAll('[aria-invalid=true]').map(field => field.element.closest('[data-field]')!.getAttribute('data-field'))
    const focused = () => document.activeElement!.closest('[data-field]')!.getAttribute('data-field')
    api.savings.mockResolvedValue(savings(saving(2024, { eligible_costs: [cost], events: [{ id: 5, operation: 'use', cost_line_id: 31, amount_cents: '100', original_id: null }] })))
    await open(); await check(ready())
    await click('nonprofitDppo.editProfile'); await w.get('[data-field=profile-evidence]').setValue(' '); await click('nonprofitDppo.reviewProfile')
    expect([invalid('profile'), focused()]).toEqual([['profile-evidence', 'profile-reason'], 'profile-evidence'])
    await click('common.cancel', card('profile'))
    await w.get('[data-field=reduction]').setValue('x'); await click('nonprofitDppo.saveReduction')
    expect([invalid('reduction'), focused()]).toEqual([['reduction', 'reduction-evidence'], 'reduction'])
    await click('nonprofitDppo.previewUse')
    expect([invalid('savings'), focused()]).toEqual([['cost', 'amount', 'purpose', 'use-evidence'], 'cost'])
    await click('nonprofitDppo.previewReverse')
    expect([invalid('savings'), focused()]).toEqual([['event', 'reverse-reason'], 'event'])
    await click('nonprofitDppo.acceptance.accept', card('acceptance')); await click('nonprofitDppo.acceptance.accept', card('acceptance'))
    expect([invalid('acceptance'), focused()]).toEqual([['acceptance-reference', 'acceptance-reason', 'acceptance-confirmed'], 'acceptance-reference'])
    expect(card('acceptance').find('[data-test=acceptance-incomplete]').exists()).toBe(true)
    await fillAcceptance()
    expect(card('acceptance').find('[data-test=acceptance-incomplete]').exists()).toBe(false)
  })
  it('snížení přijme částku s mezerami, jak ji aplikace píše', async () => {
    await open(); await check(ready())
    await w.get('[data-field=reduction]').setValue('10\u00a0000'); await w.get('[data-field=reduction-evidence]').setValue('Synthetic')
    api.saveReduction.mockResolvedValue(nativeState()); await click('nonprofitDppo.saveReduction')
    expect(api.saveReduction.mock.calls[0]![3]).toMatchObject({ reduction_kc: 10000 })
  })
  it('uložené snížení se potvrdí', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await step('reduction')
    w.getComponent(ReductionEditor).vm.$emit('updated', nativeState(), true); await flushPromises()
    expect(keys()).toEqual(['acceptance'])
    expect(notice('acceptance').text()).toBe('nonprofitDppo.done.reduction')
    expect(card('acceptance').get('[data-test=reduction-before-acceptance]').text()).toContain('nonprofitDppo.reductionState.beforeAcceptance')
  })
  it('uloženou částku snížení akceptace uvede a k zadání už nevyzývá', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await step('reduction')
    const saved = nativeState(); Object.assign(saved.return, { inputs: { nonprofit: { reduction_kc: 100000 } } })
    w.getComponent(ReductionEditor).vm.$emit('updated', saved, true); await flushPromises()
    const text = card('acceptance').get('[data-test=reduction-before-acceptance]').text()
    expect(text).toContain('nonprofitDppo.reductionState.inAcceptance')
    expect(text).toContain('nonprofitDppo.changeReduction')
    expect(text).not.toContain('beforeAcceptance')
  })
  it('po akceptaci přejde na přiznání s hlavním tlačítkem', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready())
    await w.setProps({ currentStep: 'acceptance' }); await flushPromises()
    await click('nonprofitDppo.acceptance.accept'); await fillAcceptance()
    api.changeAcceptance.mockResolvedValueOnce(acceptance({ accepted: true })); api.acceptance.mockResolvedValue(acceptance({ accepted: true }))
    api.profile.mockResolvedValue(overview(period(2025), profile, ready({ filing_ready: true, operations: operations(YES), preparation_findings: [] })))
    await click('nonprofitDppo.acceptance.accept')
    await w.setProps({ currentStep: 'return' }); await flushPromises()
    expect(keys()).toEqual(['return'])
    expect(notice('return').text()).toBe('nonprofitDppo.done.accept')
    expect(filled()).toEqual(['nonprofitDppo.openFiling'])
  })
  it('chyba zůstane u svého kroku a po přepnutí tam počká i s rozepsaným formulářem', async () => {
    await open({ currentStep: 'readiness', step: null }); await check(ready()); await w.setProps({ currentStep: 'acceptance' }); await flushPromises()
    await click('nonprofitDppo.acceptance.accept'); await fillAcceptance()
    api.changeAcceptance.mockRejectedValueOnce({ response: { status: 422, data: { error: { message: 'Synthetic refusal' } } } })
    await click('nonprofitDppo.acceptance.accept')
    expect(keys()).toEqual(['acceptance'])
    expect(document.activeElement).toBe(card('acceptance').get('[data-action-error]').element)
    expect(status().unsaved).toEqual(['acceptance'])
    await step('profile')
    expect(card('profile').find('[data-action-error]').exists()).toBe(false)
    await step('acceptance')
    expect(card('acceptance').get('[data-action-error]').text()).toBe('Synthetic refusal')
    expect((w.get('[data-field=acceptance-reference]').element as HTMLInputElement).value).toBe('Synthetic')
    expect(discard).not.toHaveBeenCalled()
  })
  it('nejistý výsledek krok nepustí, dokud se nevyřeší', async () => {
    api.profile.mockResolvedValue(overview(period(2025), null)); api.confirmProfile.mockRejectedValueOnce(new Error('lost'))
    await open({ currentStep: 'profile', step: null })
    await fillProfile(); await click('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true); await click('nonprofitDppo.confirm')
    await step('return')
    expect(keys()).toEqual(['profile'])
    expect(filled()).toEqual(['nonprofitDppo.retry'])
  })
  it('daňové posouzení ukáže svůj stav a hlavní tlačítko, dokud není potvrzené', async () => {
    j6.history.mockResolvedValue(head(null))
    await open({ currentStep: 'assessment', step: null, stepTodo: 'assessment' })
    expect(card('assessment').get('[data-test=assessment-state]').text()).toBe('nonprofitDppo.assessmentState.missing:{"revision":1}')
    expect(filled()).toEqual(['nonprofitDppo.readiness.links.sources'])
    w.unmount(); j6.history.mockResolvedValue(head('confirmed', 3))
    await open({ currentStep: 'readiness', step: 'assessment' })
    expect(card('assessment').get('[data-test=assessment-state]').text()).toBe('nonprofitDppo.assessmentState.confirmed:{"revision":3}')
  })
  it('tiché dočtení posouzení po návratu nesebere rozepsané snížení', async () => {
    j6.history.mockRejectedValueOnce(new Error('x'))
    await open({ currentStep: 'readiness', step: null })
    j6.history.mockReturnValue(new Promise(() => undefined))
    document.dispatchEvent(new Event('visibilitychange')); window.dispatchEvent(new Event('focus')); await flushPromises()
    expect(j6.history).toHaveBeenCalledTimes(2)
    expect(status().loading).toBe(false)
  })
})

describe('výběry právního profilu', () => {
  const kinds = ['narrow_vpp', 'broad_vpp', 'non_vpp', 'svj']
  const allowed_kinds = { association: ['narrow_vpp', 'non_vpp'], ustav: ['broad_vpp', 'non_vpp'], svj: ['svj'], professional_chamber: ['narrow_vpp', 'non_vpp'], other_non_vpp: ['non_vpp'], foundation: [] }
  const start = async (latest: object | null = null) => {
    api.profile.mockResolvedValue({ ...overview(period(2025), latest), kinds, entity_types: Object.keys(allowed_kinds), allowed_kinds })
    await open()
  }
  const options = (field: string) => w.findAll(`[data-field=${field}] option`).map(o => (o.element as HTMLOptionElement).value).filter(Boolean)
  const value = (field: string) => (w.get(`[data-field=${field}]`).element as HTMLSelectElement).value
  const choose = (field: string, next: string) => w.get(`[data-field=${field}]`).setValue(next)
  it('nabízí jen postavení, která server pro formu přijme, a jediné vyplní', async () => {
    await start()
    expect(options('entity')).not.toContain('foundation')
    await choose('entity', 'association')
    expect(options('kind')).toEqual(['narrow_vpp', 'non_vpp'])
    expect(value('kind')).toBe('')
    await choose('entity', 'svj')
    expect(value('kind')).toBe('svj')
    expect(w.find('[data-test=profile-choice-reset]').exists()).toBe(false)
  })
  it('změna formy zruší nepřípustnou volbu a řekne to, přípustnou nechá', async () => {
    await start()
    await choose('entity', 'association'); await choose('kind', 'narrow_vpp'); await choose('legal-basis-choice', '§ 17a odst. 1 ZDP')
    await choose('entity', 'professional_chamber')
    expect([value('kind'), value('legal-basis-choice')]).toEqual(['narrow_vpp', '§ 17a odst. 1 ZDP'])
    expect(w.find('[data-test=profile-choice-reset]').exists()).toBe(false)
    // Zařazení profesní komory závisí na osvobození příspěvků, výběr ho netvrdí jako jistotu.
    expect(w.find('[data-test=legal-basis-contributions]').exists()).toBe(true)
    await choose('entity', 'ustav')
    expect(value('kind')).toBe('')
    expect(w.get('[data-test=profile-choice-reset]').text()).toBe('nonprofitDppo.profileChoiceReset')
    await click('nonprofitDppo.reviewProfile')
    expect(w.find('[data-test=profile-incomplete]').exists()).toBe(true)
  })
  it('co server nepřijme, nepustí do rekapitulace', async () => {
    const error = () => w.find('[data-test=profile-incomplete]')
    await start(); await fillProfile(); await choose('kind', 'non_vpp'); await choose('legal-basis', 'Synthetic'); await w.get('[data-field=main-activity]').setValue(false)
    await click('nonprofitDppo.reviewProfile')
    expect(error().text()).toBe('nonprofitDppo.profileActivity')
    expect(w.find('[data-test=confirmation]').exists()).toBe(false)
    w.unmount()
    // Profil uložený dřív, než modul SVJ jeho postavení vyloučil.
    api.profile.mockResolvedValue({ ...overview(period(2025), profile), kinds, entity_types: ['association', 'svj'], allowed_kinds: { association: [], svj: ['svj'] } })
    await open(); await click('nonprofitDppo.editProfile'); await choose('profile-reason', 'Synthetic'); await click('nonprofitDppo.reviewProfile')
    expect(error().text()).toBe('nonprofitDppo.profileIncomplete')
    expect(w.find('[data-test=confirmation]').exists()).toBe(false)
  })
  it('ustanovení odpovídá formě a postavení, vlastní text jde zapsat', async () => {
    await start()
    await choose('entity', 'ustav'); await choose('kind', 'broad_vpp')
    expect(options('legal-basis-choice')).toEqual(['§ 17a odst. 1 a § 18a odst. 5 písm. e) ZDP', 'other'])
    await choose('legal-basis-choice', '§ 17a odst. 1 a § 18a odst. 5 písm. e) ZDP')
    expect(w.find('[data-field=legal-basis]').exists()).toBe(false)
    await choose('legal-basis-choice', 'other')
    expect(value('legal-basis')).toBe('')
    await choose('legal-basis', 'Synthetic own basis'); await choose('profile-evidence', 'Synthetic'); await choose('profile-reason', 'Synthetic'); await w.get('[data-field=main-activity]').setValue(true)
    await click('nonprofitDppo.reviewProfile')
    expect(w.get('[data-recap=legalBasis] dd').text()).toBe('Synthetic own basis')
    // Rekapitulace pojmenuje i hlavní činnost, která je jen zaškrtnutá.
    expect(w.findAll('[data-recap]').map(row => row.attributes('data-recap'))).toEqual(['entity', 'kind', 'mainActivity', 'legalBasis', 'evidence', 'reason'])
    // Bez ustanovení k výběru zůstává jen text.
    await choose('entity', 'other_non_vpp')
    expect(w.find('[data-field=legal-basis-choice]').exists()).toBe(false)
    expect(value('legal-basis')).toBe('Synthetic own basis')
  })
  it('dřív uložený vlastní text ukáže celý a nezmění ho', async () => {
    await start(profile); await click('nonprofitDppo.editProfile')
    expect([value('legal-basis-choice'), value('legal-basis')]).toEqual(['other', 'Synthetic basis'])
    expect(status().unsaved).toEqual([])
  })
})
