import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { reactive, ref } from 'vue'
import View from '@/views/NonprofitDppoView.vue'

/** Skutečná stránka i s plochou: seznam kroků a hlavní tlačítko počítá každý jiný kód a nesmí si odporovat. */
const api = vi.hoisted(() => ({ periods: vi.fn(), profile: vi.fn(), savings: vi.fn(), native: vi.fn(), readiness: vi.fn(), acceptance: vi.fn(), confirmProfile: vi.fn(), changeAcceptance: vi.fn(), saveReduction: vi.fn(), saveInputs: vi.fn(), previewReverse: vi.fn(), confirmReverse: vi.fn() }))
const ask = vi.hoisted(() => vi.fn())
const j6 = vi.hoisted(() => ({ sourceFindings: vi.fn(), history: vi.fn() }))
const denied = vi.hoisted(() => ({ rights: [] as string[] }))
const route = vi.hoisted(() => ({ query: {} as Record<string, string> }))
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: api }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: j6 }))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDiscardChanges: ask }))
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
const head = (state: string | null, revision = 1) => ({ head: { assessment_id: state && 4, revision_no: revision, status: state, legal_status: { kind: null, unprovable: false, conflict: state === 'confirmed' ? false : null, manual: false } }, rows: [], after: null })
let w: VueWrapper
const live = reactive(route)
const go = (query: Record<string, string>) => { live.query = query }
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-03-01T12:00:00Z') })
  vi.resetAllMocks(); go({ period: '2025' }); denied.rights = []; ask.mockResolvedValue(true)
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
  ['server výpočet odmítl', () => api.native.mockRejectedValue({ response: { status: 422, data: { error: { message: 'Synthetic refusal' } } } }), ready(), 'return', false],
  ['výpočet neodpovídá ověření', () => api.native.mockResolvedValue(nativeState({ nonprofit_filing_proof_hash: null })), ready(), 'readiness', true],
  ['bez práva číst výkazy čeká na akceptaci', () => { denied.rights = ['reports:read'] }, ready(), 'acceptance', true],
  ['zastaralá akceptace', () => api.acceptance.mockResolvedValue(acceptance({ stale: true })), ready(), 'acceptance', true],
  ['uzavřené období bez ověření', () => { closed(); profileIs(profile, 'closed') }, null, 'readiness', true],
  ['uzavřené období s chybou podkladů', () => { closed(); profileIs(profile, 'closed') }, failure('sources', 'nonprofit_dppo_sources_incomplete'), null, false],
  ['čtenář bez profilu', () => { profileIs(null); denied.rights = READER }, null, 'profile', false],
  ['čtenář s neúplným členěním', () => { denied.rights = READER }, failure('sources', 'nonprofit_dppo_sources_incomplete'), 'assessment', false],
  ['stav posouzení se nenačetl', () => j6.history.mockRejectedValue(new Error('offline')), null, 'readiness', true],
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
      // Krok na řadě, který teď nejde udělat, musí sám říct proč.
      if (key === todo && !main) expect(panel.find('.text-warning-700, .text-danger-700, [data-test=not-ready], [data-test=acceptance-block], [data-test=profile-no-right], [data-test=assessment-no-right]').exists() || /NoRight/.test(panel.text()), key).toBe(true)
      if (key !== todo && !(key === 'readiness' && panel.find('[data-severity=error]').exists())) expect(filled.length, key).toBe(0)
    }
  })
})

describe('odkaz a návrat na skutečné stránce', () => {
  const shown = () => w.findAll('article[data-step]').filter(a => (a.element as HTMLElement).style.display !== 'none').map(a => a.attributes('data-step')).join()
  const button = (text: string, root: VueWrapper | ReturnType<VueWrapper['get']> = w) => root.findAll('button').find(b => b.text() === text)!
  const press = async (text: string, root?: ReturnType<VueWrapper['get']>) => { await button(text, root).trigger('click'); await flushPromises() }
  const later = () => { let resolve!: (value: unknown) => void; const promise = new Promise(done => { resolve = done }); return { promise, resolve } }
  const start = async (query: Record<string, string> = { period: '2025' }) => { go(query); w = mount(View, { attachTo: document.body }); await flushPromises() }
  const status = (key: string) => w.get(`li[data-step=${key}]`).attributes('data-status')
  const verify = async () => { api.readiness.mockResolvedValue({ period: period(2025), capabilities: ready() }); await press('nonprofitDppo.checkReadiness') }
  const editProfile = async () => { await press('nonprofitDppo.editProfile'); await w.get('[data-field=profile-reason]').setValue('Synthetic') }
  const back = async () => { document.dispatchEvent(new Event('visibilitychange')); await flushPromises() }

  it.each([['ověření', 'readiness'], ['potvrzení profilu', 'profile'], ['akceptace', 'accept'], ['uložení snížení', 'reduction']])('krok z odkazu, který přišel během akce %s, se otevře po ní a řekne, co se uložilo', async (action, done) => {
    const target = done === 'reduction' ? 'profile' : 'reduction'
    await start(action === 'potvrzení profilu' ? { period: '2025', step: 'profile' } : undefined)
    const slow = later()
    if (action === 'ověření') { api.readiness.mockReturnValue(slow.promise); await press('nonprofitDppo.checkReadiness') }
    else if (action === 'uložení snížení') {
      await verify(); await w.get('li[data-step=reduction] [data-row]').trigger('click'); await flushPromises()
      await w.get('[data-field=reduction-evidence]').setValue('Synthetic'); await w.get('[data-field=reduction]').setValue('5')
      api.saveReduction.mockReturnValue(slow.promise); await press('nonprofitDppo.saveReduction')
      expect(api.saveReduction).toHaveBeenCalled()
    } else if (action === 'akceptace') {
      await verify(); await press('nonprofitDppo.acceptance.accept')
      await w.get('[data-field=acceptance-reference]').setValue('Synthetic'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true)
      api.changeAcceptance.mockReturnValue(slow.promise); await press('nonprofitDppo.acceptance.accept', w.get('[data-test=acceptance-form]'))
    } else {
      await editProfile(); await press('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true)
      api.confirmProfile.mockReturnValue(slow.promise); await press('nonprofitDppo.confirm')
    }
    go({ period: '2025', step: target }); await flushPromises()
    expect(shown()).not.toBe(target)
    slow.resolve(action === 'ověření' ? { period: period(2025), capabilities: ready() } : action === 'uložení snížení' ? nativeState() : acceptance({ accepted: true })); await flushPromises()
    expect([shown(), live.query]).toEqual([target, { period: '2025', step: target }])
    expect(w.text()).toContain(`nonprofitDppo.done.${done}`)
  })
  const seen = (needle: string) => w.findAll('p').filter(p => p.text().includes(needle) && p.element.closest<HTMLElement>('article')?.style.display !== 'none').length
  const chosen = () => (w.get('[data-field=period]').element as HTMLSelectElement).value
  const refusal = { response: { status: 422, data: { error: { message: 'Synthetic refusal' } } } }
  const savedState = () => nativeState({ return: { type: 'po', year: 2025, inputs: { nonprofit: { reduction_kc: 5, reduction_evidence: 'Synthetic' } }, status: 'draft', row_version: 4 } })
  /** Odešle zápis a vrátí jeho konec; odpověď je na cestě. */
  const SAVES = {
    async profile() { await start({ period: '2025', step: 'profile' }); await editProfile(); await press('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true); return [api.confirmProfile, () => press('nonprofitDppo.confirm'), 'nonprofitDppo.uncertain'] as const },
    async reduction() { await start(); await verify(); await w.get('li[data-step=reduction] [data-row]').trigger('click'); await flushPromises(); await w.get('[data-field=reduction-evidence]').setValue('Synthetic'); await w.get('[data-field=reduction]').setValue('5'); return [api.saveReduction, () => press('nonprofitDppo.saveReduction'), 'nonprofitDppo.reductionUncertain'] as const },
    async accept() { await start(); await verify(); await press('nonprofitDppo.acceptance.accept'); await w.get('[data-field=acceptance-reference]').setValue('Synthetic'); await w.get('[data-field=acceptance-reason]').setValue('Synthetic'); await w.get('[data-field=acceptance-confirmed]').setValue(true); return [api.changeAcceptance, () => press('nonprofitDppo.acceptance.accept', w.get('[data-test=acceptance-form]')), 'nonprofitDppo.acceptance.unknownResult'] as const },
    async reverse() {
      api.savings.mockResolvedValue(savings(saving(2024, { events: [{ id: 7, operation: 'use', original_id: null, amount_cents: '1000', cost_line_id: 1, reason: 'Synthetic', input: {}, period_id: 2025 }], remaining_cents: '20000' })))
      api.previewReverse.mockResolvedValue({ source_id: 20240, head_hash: 'head', operation: 'reverse_use', preview_hash: 'p', amount_cents: '1000', cost_line_id: 1, period_id: 2025 })
      await start({ period: '2025', step: 'savings' }); await w.get('[data-field=event]').setValue('7'); await w.get('[data-field=reverse-reason]').setValue('Synthetic'); await press('nonprofitDppo.previewReverse'); await w.get('[data-field=acknowledged]').setValue(true)
      return [api.confirmReverse, () => press('nonprofitDppo.confirm'), 'nonprofitDppo.uncertain'] as const },
  }
  const STEP_OF = { profile: 'profile', reduction: 'reduction', accept: 'acceptance', reverse: 'savings' }
  const send = async (kind: keyof typeof SAVES, link: Record<string, string>) => {
    const [mock, go_, uncertainText] = await SAVES[kind]()
    let resolve!: (value: unknown) => void, reject!: (error: unknown) => void
    mock.mockReturnValueOnce(new Promise((yes, no) => { resolve = yes; reject = no })); await go_()
    expect(mock).toHaveBeenCalledTimes(1)
    go(link); await flushPromises()
    return { mock, resolve, reject, uncertainText }
  }
  const KINDS = Object.keys(SAVES) as (keyof typeof SAVES)[]
  it.each(KINDS)('odmítnutý zápis (%s) zůstane u svého kroku i s chybou a odkaz zanikne', async kind => {
    const { reject } = await send(kind, { period: '2026', step: 'readiness' })
    reject(refusal); await flushPromises()
    expect([seen('Synthetic refusal'), shown(), chosen(), live.query]).toEqual([1, STEP_OF[kind], '2025', { period: '2025', step: STEP_OF[kind] }])
    expect(ask).not.toHaveBeenCalled()
  })
  it.each(['profile', 'accept', 'reverse'] as const)('uložený zápis (%s) se ohlásí, i když se po něm nepodaří nové načtení a čeká odkaz', async kind => {
    const { resolve } = await send(kind, { period: '2025', step: 'readiness' })
    api.profile.mockRejectedValue(refusal); resolve(acceptance({ accepted: true })); await flushPromises()
    expect([seen(`nonprofitDppo.done.${kind}`), seen('Synthetic refusal')]).toEqual([1, 1])
    expect(live.query.step).not.toBe('readiness')
  })
  it.each(['profile', 'reduction', 'reverse'] as const)('nejistý zápis (%s) drží krok s opakováním; odkaz se otevře až po úspěchu', async kind => {
    const { mock, reject, uncertainText } = await send(kind, { period: '2025', step: 'readiness' })
    reject(new Error('lost')); await flushPromises()
    expect([seen(uncertainText), shown(), live.query.step]).toEqual([1, STEP_OF[kind], 'readiness'])
    mock.mockResolvedValue({}); api.native.mockResolvedValue(savedState())
    await press(kind === 'reduction' ? 'nonprofitDppo.retryReduction' : 'nonprofitDppo.retry')
    expect([seen(`nonprofitDppo.done.${kind}`), shown(), live.query.step]).toEqual([1, 'readiness', 'readiness'])
  })
  it('nejisté snížení, které mezitím změnil někdo jiný, to řekne u svého kroku', async () => {
    const { reject } = await send('reduction', { period: '2025', step: 'profile' })
    reject(new Error('lost')); await flushPromises()
    api.native.mockResolvedValue(nativeState({ return: { type: 'po', year: 2025, inputs: { nonprofit: { reduction_kc: 9, reduction_evidence: 'Other' } }, status: 'draft', row_version: 7 } })); await press('nonprofitDppo.retryReduction')
    expect([seen('nonprofitDppo.stale'), shown(), live.query.step]).toEqual([1, 'reduction', 'reduction'])
  })
  it.each(['2025', '2026'])('první potvrzení profilu s nejistým výsledkem odkaz (%s) nepřepíše', async target => {
    api.profile.mockImplementation((_s: number, id: number) => Promise.resolve(overview(period(id), id === 2025 ? null : profile)))
    await start(); expect([shown(), live.query]).toEqual(['profile', { period: '2025' }])
    for (const field of w.get('article[data-step=profile]').findAll('select, textarea, input')) {
      const node = field.element as HTMLInputElement
      if (node.tagName === 'SELECT') { if (!node.value) await field.setValue([...(field.element as HTMLSelectElement).options].map(o => o.value).filter(v => v && v !== 'null').at(-1)) }
      else await field.setValue(node.type === 'checkbox' ? true : 'Synthetic')
    }
    for (const field of w.get('article[data-step=profile]').findAll('textarea, input:not([type=checkbox])')) if (!(field.element as HTMLInputElement).value) await field.setValue('Synthetic')
    await press('nonprofitDppo.reviewProfile'); await w.get('[data-field=acknowledged]').setValue(true)
    const slow = later(); api.confirmProfile.mockReturnValueOnce(slow.promise.then(() => { throw new Error('lost') })); await press('nonprofitDppo.confirm')
    go({ period: target, step: 'reduction' }); await flushPromises(); slow.resolve(null); await flushPromises()
    expect([shown(), live.query]).toEqual(['profile', { period: target, step: 'reduction' }])
    api.confirmProfile.mockResolvedValue({}); await press('nonprofitDppo.retry')
    expect([shown(), live.query]).toEqual(['reduction', { period: target, step: 'reduction' }])
  })
  it('uložené snížení se na zahození neptá a odkaz na jiné období řekne, co se kde uložilo', async () => {
    const { resolve } = await send('reduction', { period: '2026', step: 'profile' })
    ask.mockResolvedValue(false); resolve(savedState()); await flushPromises()
    expect(ask).not.toHaveBeenCalled()
    expect([shown(), chosen(), seen('nonprofitDppo.doneInPeriod')]).toEqual(['profile', '2026', 1])
  })
  it('odmítne-li uživatel po uložení opustit jiný rozepsaný formulář, potvrzení zůstane', async () => {
    await start({ period: '2025', step: 'profile' }); await editProfile()
    api.readiness.mockResolvedValue({ period: period(2025), capabilities: ready() })
    const slow = later(); api.readiness.mockReturnValue(slow.promise); await w.get('li[data-step=readiness] [data-row]').trigger('click'); await flushPromises(); await press('nonprofitDppo.checkReadiness')
    go({ period: '2026', step: 'reduction' }); await flushPromises(); ask.mockResolvedValue(false)
    slow.resolve({ period: period(2025), capabilities: ready() }); await flushPromises()
    expect([shown(), live.query, seen('nonprofitDppo.done.readiness')]).toEqual(['readiness', { period: '2025', step: 'readiness' }, 1])
  })
  it('odkaz na období založené v jiné záložce ho najde, neexistující řekne', async () => {
    await start(); api.periods.mockResolvedValue([period(2027), period(2026), period(2025)])
    go({ period: '2027', step: 'reduction' }); await flushPromises()
    expect([shown(), chosen(), w.find('[data-test=unknown-period]').exists()]).toEqual(['reduction', '2027', false])
    const reads = api.periods.mock.calls.length
    go({ period: '2031', step: 'profile' }); await flushPromises()
    expect([shown(), live.query, w.find('[data-test=unknown-period]').exists()]).toEqual(['reduction', { period: '2027', step: 'reduction' }, true])
    expect(api.periods).toHaveBeenCalledTimes(reads + 1)
    go({ period: '2025', step: 'profile' }); await flushPromises()
    expect([shown(), chosen(), w.find('[data-test=unknown-period]').exists()]).toEqual(['profile', '2025', false])
  })
  it('období v adrese po přepnutí firmy neexistuje: stránka otevře výchozí bez kroku a bez hlášky', async () => {
    await start({ period: '2031', step: 'reduction' })
    expect([shown(), live.query, w.find('[data-test=unknown-period]').exists()]).toEqual(['readiness', { period: '2025' }, false])
  })
  it.each([[{ period: '2024', step: 'reduction' }, '2024', false], [{ year: '2024', step: 'reduction' }, '2024', false], [{ period: '2031', step: 'reduction' }, '2025', true]] as [Record<string, string>, string, boolean][])('odkaz během volby výchozího období má přednost (%o)', async (link, expected, unknown) => {
    api.periods.mockResolvedValue([period(2026), period(2025), period(2024)])
    const slow = later(); api.profile.mockReturnValueOnce(slow.promise); await start({})
    go(link); await flushPromises(); slow.resolve(overview(period(2025))); await flushPromises()
    expect([chosen(), shown(), w.find('[data-test=unknown-period]').exists()]).toEqual([expected, unknown ? 'readiness' : 'reduction', unknown])
    expect(live.query).toEqual(unknown ? { period: '2025' } : { period: expected, step: 'reduction' })
  })
  it('odkaz po výpadku seznamu období stránku zotaví a hlavní tlačítko odpovídá', async () => {
    api.periods.mockRejectedValueOnce(new Error('offline')); await start({ period: '2026' })
    go({ period: '2025', step: 'readiness' }); await flushPromises()
    expect([chosen(), shown(), live.query]).toEqual(['2025', 'readiness', { period: '2025', step: 'readiness' }])
    expect(button('nonprofitDppo.checkReadiness').classes().join(' ')).toMatch(/bg-primary-(500|600)/)
  })
  it('výpadek při hledání období z odkazu není neexistující období', async () => {
    await start(); api.periods.mockRejectedValue(refusal)
    go({ period: '2027', step: 'reduction' }); await flushPromises()
    expect([w.find('[data-test=unknown-period]').exists(), seen('Synthetic refusal'), live.query]).toEqual([false, 1, { period: '2025' }])
    w.unmount()
    // Selže-li už první čtení, odkaz zůstane v adrese a otevře se po obnovení.
    await start({ period: '2026' }); go({ period: '2025', step: 'reduction' }); await flushPromises()
    expect(live.query).toEqual({ period: '2025', step: 'reduction' })
    api.periods.mockResolvedValue([period(2026), period(2025)]); await press('nonprofitDppo.refresh')
    expect([chosen(), shown(), live.query]).toEqual(['2025', 'reduction', { period: '2025', step: 'reduction' }])
  })
  it('neexistující období z odkazu po výpadku prvního čtení otevře výchozí a řekne to', async () => {
    api.periods.mockRejectedValueOnce(new Error('offline')); await start({ period: '2026' })
    go({ period: '2031', step: 'reduction' }); await flushPromises()
    expect([chosen(), shown(), live.query, w.find('[data-test=unknown-period]').exists()]).toEqual(['2025', 'readiness', { period: '2025' }, true])
  })
  it('odkaz na neexistující období během prvního čtení seznamu to řekne', async () => {
    const slow = later(); api.periods.mockReturnValueOnce(slow.promise); await start()
    go({ period: '2031', step: 'reduction' }); await flushPromises(); slow.resolve([period(2026), period(2025)]); await flushPromises()
    expect([chosen(), shown(), live.query, w.find('[data-test=unknown-period]').exists()]).toEqual(['2025', 'readiness', { period: '2025' }, true])
  })
  it('výpadek hledání období během jiné akce není neexistující období', async () => {
    await start(); const checking = later(); let fail!: (error: unknown) => void
    api.periods.mockReturnValueOnce(new Promise((_, no) => { fail = no }))
    go({ period: '2027', step: 'reduction' }); await flushPromises()
    api.readiness.mockReturnValue(checking.promise); await press('nonprofitDppo.checkReadiness')
    fail(new Error('offline')); await flushPromises(); api.periods.mockResolvedValue([period(2027), period(2026), period(2025)])
    checking.resolve({ period: period(2025), capabilities: ready() }); await flushPromises()
    expect([w.find('[data-test=unknown-period]').exists(), chosen(), shown()]).toEqual([false, '2027', 'reduction'])
  })
  it('souhlas se zahozením platí i pro rozepsané snížení a odkaz, který mezitím přišel', async () => {
    api.periods.mockResolvedValue([period(2026), period(2025), period(2024)])
    await start(); await verify(); await w.get('li[data-step=reduction] [data-row]').trigger('click'); await flushPromises(); await w.get('[data-field=reduction]').setValue('5')
    const answer = later(); ask.mockReturnValueOnce(answer.promise)
    await w.get('[data-field=period]').setValue('2026'); go({ period: '2024', step: 'profile' }); await flushPromises(); answer.resolve(true); await flushPromises()
    expect([ask.mock.calls.length, chosen(), shown()]).toEqual([1, '2024', 'profile'])
  })
  it('odkaz, který přijde během dotazu při obnovení, se podruhé neptá', async () => {
    await start({ period: '2025', step: 'profile' }); await editProfile()
    const answer = later(); ask.mockReturnValueOnce(answer.promise); await press('nonprofitDppo.refresh')
    go({ period: '2026', step: 'reduction' }); await flushPromises(); answer.resolve(true); await flushPromises()
    expect([ask.mock.calls.length, chosen(), shown()]).toEqual([1, '2026', 'reduction'])
  })
  it('krok úspor z adresy firma bez úspor zruší i v adrese', async () => {
    await start({ period: '2025', step: 'savings' })
    expect([shown(), live.query]).toEqual(['readiness', { period: '2025' }])
  })
  describe('odstranění neplatného vstupu', () => {
    const invalid = (version = 3) => nativeState({ return: { type: 'po', year: 2025, inputs: {}, status: 'draft', row_version: version }, invalid_inputs: [{ kind: 'reduction', id: '1', code: 'x', source: null, amount: null, limit: null, message: 'Synthetic invalid', removal: { x: null } }] })
    const clean = () => nativeState({ return: { type: 'po', year: 2025, inputs: {}, status: 'draft', row_version: 5 } })
    const remove = async () => {
      api.native.mockResolvedValue(invalid()); await start(); await verify(); await w.get('li[data-step=reduction] [data-row]').trigger('click'); await flushPromises()
      let resolve!: (value: unknown) => void, reject!: (error: unknown) => void
      api.saveInputs.mockReturnValueOnce(new Promise((yes, no) => { resolve = yes; reject = no }))
      w.findComponent({ name: 'InvalidReturnInputs' }).vm.$emit('remove', { x: null }); await flushPromises()
      return { resolve, reject }
    }
    it.each([false, true])('potvrdí se i s čekajícím odkazem (%s)', async linked => {
      const { resolve } = await remove(); if (linked) { go({ period: '2025', step: 'profile' }); await flushPromises() }
      resolve(clean()); await flushPromises()
      expect([shown(), seen('nonprofitDppo.inputRemoved')]).toEqual([linked ? 'profile' : 'reduction', 1])
    })
    it('cizí změna jiné položky se nevydává za odstranění', async () => {
      const { reject } = await remove(), other = invalid(4) as unknown as { invalid_inputs: { removal: object }[] }
      other.invalid_inputs[0]!.removal = { x: ['other'] }; api.native.mockResolvedValue(other)
      reject(new Error('lost')); await flushPromises()
      expect([seen('nonprofitDppo.inputRemoved'), seen('nonprofitDppo.error')]).toEqual([0, 1])
    })
    it('odstranění snížení se zeptá na jeho rozepsanou opravu, jiný vstup ne', async () => {
      await remove().then(({ resolve }) => { resolve(invalid()) }); await flushPromises()
      await w.get('[data-field=reduction]').setValue('5'); api.saveInputs.mockClear(); api.saveInputs.mockResolvedValue(invalid()); ask.mockResolvedValue(false)
      const emit = async (removal: object) => { w.findComponent({ name: 'InvalidReturnInputs' }).vm.$emit('remove', removal); await flushPromises() }
      await emit({ nonprofit: { reduction_kc: 0 } }); expect([ask.mock.calls.length, api.saveInputs.mock.calls.length]).toEqual([1, 0])
      expect((w.get('[data-field=reduction]').element as HTMLInputElement).value).toBe('5')
      await emit({ nonprofit: { adjustments: [] } }); expect([ask.mock.calls.length, api.saveInputs.mock.calls.length]).toEqual([1, 1])
    })
    it('po ztracené odpovědi rozhodne přiznání na serveru', async () => {
      for (const [state, texts] of [[clean(), [1, 0, 0]], [invalid(), [0, 1, 0]], [null, [0, 0, 1]]] as const) {
        const { reject } = await remove()
        if (state) api.native.mockResolvedValue(state); else api.native.mockRejectedValue(new Error('offline'))
        reject(new Error('lost')); await flushPromises()
        expect(['nonprofitDppo.inputRemoved', 'nonprofitDppo.error', 'nonprofitDppo.inputUnknown'].map(seen)).toEqual(texts)
        w.unmount()
      }
      await start()
    })
  })
  it('odkaz z nabídky bez období doplní zobrazené a otevře krok na řadě', async () => {
    await start({ period: '2025', step: 'reduction' })
    for (let click = 0; click < 2; click++) {
      go({}); await flushPromises()
      expect([shown(), live.query]).toEqual(['readiness', { period: '2025' }])
    }
  })
  it('odkaz, který přijde během dotazu vlastního výběru období, se řídí stejnou odpovědí', async () => {
    api.periods.mockResolvedValue([period(2026), period(2025), period(2024)])
    for (const leave of [true, false]) {
      ask.mockReset(); await start({ period: '2025', step: 'profile' }); await editProfile()
      const answer = later(); ask.mockReturnValueOnce(answer.promise)
      await w.get('[data-field=period]').setValue('2026'); go({ period: '2024', step: 'reduction' }); await flushPromises()
      answer.resolve(leave); await flushPromises()
      expect(ask).toHaveBeenCalledTimes(1)
      expect([shown(), chosen(), live.query]).toEqual(leave ? ['reduction', '2024', { period: '2024', step: 'reduction' }] : ['profile', '2025', { period: '2025', step: 'profile' }])
      w.unmount()
    }
    await start()
  })
  it('krok úspor stojí na místě i během čtení úspor', async () => {
    const slow = later(); api.savings.mockReturnValue(slow.promise); await start({ period: '2025', step: 'savings' })
    expect([shown(), status('savings')]).toEqual(['savings', 'unknown'])
    slow.resolve(savings(saving(2024))); await flushPromises(); expect(shown()).toBe('savings')
    api.savings.mockRejectedValueOnce(new Error('offline')); await press('nonprofitDppo.refresh'); expect(shown()).toBe('savings')
    api.savings.mockReturnValue(later().promise); await back(); expect([shown(), status('savings')]).toEqual(['savings', 'unknown'])
  })
  it('cizí změnu, která výpočet odmítne, ohlásí jednou a rozepsané snížení nechá; vlastní uložení změna není', async () => {
    const { resolve } = await send('reduction', { period: '2025', step: 'reduction' })
    resolve(savedState()); await flushPromises(); api.native.mockResolvedValue(savedState())
    const reads = api.periods.mock.calls.length; await back()
    expect([api.periods.mock.calls.length, status('readiness')]).toEqual([reads, 'done'])
    await w.get('[data-field=reduction]').setValue('6'); api.native.mockRejectedValue({ response: { status: 409 } }); api.native.mockClear()
    await back(); await back()
    expect([(w.get('[data-field=reduction]').element as HTMLInputElement).value, w.find('[data-test=outdated]').exists(), api.native.mock.calls.length]).toEqual(['6', true, 1])
  })
  it('odkaz na jiné období během ověření otevře období i krok', async () => {
    await start(); const slow = later(); api.readiness.mockReturnValue(slow.promise); await press('nonprofitDppo.checkReadiness')
    go({ period: '2026', step: 'reduction' }); await flushPromises()
    slow.resolve({ period: period(2025), capabilities: ready() }); await flushPromises()
    expect([shown(), live.query, (w.get('[data-field=period]').element as HTMLSelectElement).value]).toEqual(['reduction', { period: '2026', step: 'reduction' }, '2026'])
  })
  it.each([true, false])('při dvou odkazech za sebou platí poslední, i když se dotaz týkal prvního (odpověď %s)', async answer => {
    await start({ period: '2025', step: 'profile' }); await editProfile()
    const first = later(); ask.mockReturnValueOnce(first.promise)
    go({ period: '2026', step: 'readiness' }); await flushPromises()
    go({ period: '2025', step: 'acceptance' }); await flushPromises()
    first.resolve(answer); await flushPromises()
    expect([shown(), live.query, (w.get('[data-field=period]').element as HTMLSelectElement).value]).toEqual(['acceptance', { period: '2025', step: 'acceptance' }, '2025'])
    expect((w.get('[data-field=profile-reason]').element as HTMLTextAreaElement).value).toBe('Synthetic')
  })
  it('druhý odkaz na jiné období se zeptá znovu a otevře svůj krok', async () => {
    api.periods.mockResolvedValue([period(2026), period(2025), period(2024)])
    await start({ period: '2025', step: 'profile' }); await editProfile()
    const first = later(); ask.mockReturnValueOnce(first.promise)
    go({ period: '2026', step: 'readiness' }); await flushPromises()
    go({ period: '2024', step: 'acceptance' }); await flushPromises()
    first.resolve(false); await flushPromises()
    expect(ask).toHaveBeenCalledTimes(2)
    expect([shown(), live.query]).toEqual(['acceptance', { period: '2024', step: 'acceptance' }])
  })
  it('odmítnutý odkaz vrátí adresu a další odkaz funguje', async () => {
    await start({ period: '2025', step: 'profile' }); await editProfile(); ask.mockResolvedValueOnce(false)
    go({ period: '2026', step: 'readiness' }); await flushPromises()
    expect([shown(), live.query]).toEqual(['profile', { period: '2025', step: 'profile' }])
    go({ period: '2025', step: 'readiness' }); await flushPromises()
    expect([shown(), live.query]).toEqual(['readiness', { period: '2025', step: 'readiness' }])
  })
  it('vlastní výběr období krok zavře a adresa odpovídá obrazovce', async () => {
    await start({ period: '2025', step: 'reduction' })
    await w.get('[data-field=period]').setValue('2026'); await flushPromises()
    expect([shown(), live.query]).toEqual(['readiness', { period: '2026' }])
  })
  it.each([[422, false], [500, true], [0, true]])('po návratu pozná výpočet, který server po cizí změně odmítl; výpadek není změna (%s)', async (code, kept) => {
    api.acceptance.mockResolvedValue(acceptance({ accepted: true })); await start()
    api.readiness.mockResolvedValue({ period: period(2025), capabilities: ready({ filing_ready: true, preparation_findings: [], operations: operations(YES) }) }); await press('nonprofitDppo.checkReadiness')
    expect(status('return')).toBe('ready')
    api.native.mockRejectedValue(code ? { response: { status: code } } : new Error('offline')); await back()
    expect(status('return') === 'ready').toBe(kept)
  })
  it('opakované návraty během čtení přiznání se spojí do jednoho dalšího porovnání', async () => {
    await start(); await verify(); api.native.mockClear()
    const slow = later(); api.native.mockReturnValueOnce(slow.promise)
    await back(); await back(); await back()
    expect(api.native).toHaveBeenCalledTimes(1)
    slow.resolve(nativeState()); await flushPromises()
    expect(api.native).toHaveBeenCalledTimes(2)
    expect(status('readiness')).toBe('done')
  })
  it('nenačtené úspory vede seznam jako neověřené', async () => {
    api.savings.mockResolvedValue(savings(saving(2024))); await start()
    expect(status('savings')).toBe('optional')
    api.savings.mockRejectedValue(new Error('offline')); await press('nonprofitDppo.refresh')
    expect(status('savings')).toBe('unknown')
  })
})
