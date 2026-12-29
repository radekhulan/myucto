import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import J6PeriodRecordList from '../J6PeriodRecordList.vue'
import J6PeriodRecordsPanel from '../J6PeriodRecordsPanel.vue'
import { PERIOD_RECORD_CLASSES, differenceTexts, differingExcerpts, performedClasses } from '../j6PeriodRecords'

const mocks = vi.hoisted(() => ({ plan: vi.fn(), write: vi.fn(), list: vi.fn(), vanished: vi.fn(), history: vi.fn(), cancel: vi.fn(), getDraft: vi.fn(), success: vi.fn() }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: mocks }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { plan: () => Promise.resolve({ counts: {}, items: [], entries: [], item_count: 0, changes: 0, replaceable: 0, revision: 4, head: 9, check: 'f' }) } }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: { getDraft: mocks.getDraft } }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ types: [{ id: 1, system_key: 'activity_kind' }], values: [{ id: 5, type_id: 1, code: 'SPORT', name: 'Syntetický sport', is_active: true }] }) } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.success, error: vi.fn() }) }))

const draft = { id: 11, revision_no: 4 } as J6Draft
const row = { line_id: 1, account_code: '602', date: '2026-05-01', kind: 'revenue', amount_cents: 10000, activity: 'main', activity_kind_id: 5, tax_regime: 'subject', group: 'revenue|1|main|5|subject' }
const decision = (id: number) => ({ id, record_kind: 'decision', record_key: 'line:' + id, version_no: 1, state: 'active', note: null, author: 'Alena', created_at: '2026-12-24 10:00:00.000000',
  posture_key: 'rules:non_vpp', payload: { title: 'business', evidence: 'Syntetická faktura' }, row })
const step = (over: Record<string, unknown> = {}) => ({ counts: {}, items: [], activities: [], changes: 1, next: null, revision: 4, head: 9, posture: 'rules:non_vpp', check: 'token', invalidated: [], ...over })
const stubs = { ConfirmDialog: { props: ['title', 'message', 'busy'], emits: ['confirm', 'cancel'], template: '<div data-test="dialog"><p>{{ message }}</p><slot /><button data-test="dialog-ok" @click="$emit(\'confirm\')" /><button data-test="dialog-cancel" @click="$emit(\'cancel\')" /></div>' } }
const panel = (props: Record<string, unknown> = {}) => mount(J6PeriodRecordsPanel, { props: { supplierId: 22, periodId: 7, draft, canManage: true, disabled: false, ...props }, global: { plugins: [i18n], stubs } })
const list = (props: Record<string, unknown> = {}) => mount(J6PeriodRecordList, { props: { supplierId: 22, periodId: 7, draftId: 11, kinds: [], editable: true, reloadToken: 0, ...props }, global: { plugins: [i18n], stubs } })
const at = (name: string) => `[data-test="${name}"]`

beforeAll(() => { i18n.global.setLocaleMessage('cs', cs as never) })
beforeEach(() => { vi.resetAllMocks() })

describe('J6PeriodRecordsPanel', () => {
  it('tells that a plan is ready, not a failed one', async () => {
    mocks.plan.mockResolvedValueOnce(step({ counts: { confirm: 1 }, changes: 0 })).mockRejectedValueOnce(new Error('Synthetic'))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.emitted('planned')).toHaveLength(1)
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    expect(wrapper.emitted('planned')).toHaveLength(1)
    expect(wrapper.emitted('failed')).toHaveLength(1)
  })

  it('does not store by a plan older than the last decision of the draft', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { new: 2 }, changes: 2 }))
    const wrapper = panel()
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-run')).exists()).toBe(true)
    // Rozhodnutí řádku uložené mezitím: nová revize vrací na ploše návrhy titulu, starý náhled se zapsat nedá.
    await wrapper.setProps({ draft: { ...draft, revision_no: 5 } })
    expect(wrapper.find(at('period-records-run')).exists()).toBe(false)
    expect(wrapper.find(at('period-records-refresh')).exists()).toBe(true)
    expect(mocks.write).not.toHaveBeenCalled()
  })

  it('writes only after the plan is confirmed and hands over the reloaded draft', async () => {
    const envelope = { draft: { ...draft, revision_no: 5 } }
    mocks.plan.mockResolvedValue(step({ counts: { write: 2 } }))
    mocks.write.mockResolvedValue(step({ counts: { write: 2 }, revision: 5 }))
    mocks.getDraft.mockResolvedValue(envelope)
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(mocks.write).not.toHaveBeenCalled()
    expect(wrapper.find(at('period-records-count-write')).text()).toBe('Doplnit: 2 řádky')
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.emitted('changed')).toEqual([[envelope]])
    expect(wrapper.emitted('busy')!.at(-1)).toEqual([false])
    expect(wrapper.emitted('writing')).toEqual([[true], [false]])
    expect(mocks.success).toHaveBeenCalledWith('Do konceptu jsou doplněna 2 uložená rozhodnutí.')
  })

  it.each(['save', 'apply'] as const)('the plan says what differs from the saved version and which document it is (%s)', async mode => {
    const name = mode === 'save' ? 'overwrite' : 'manual'
    const saved = { id: 1, version_no: 1, state: 'active', payload: { title: 'business', evidence: 'Faktura 1' }, row, author: 'Bořek', created_at: '2026-12-24 10:00:00', note: null }
    const item = (id: number, over: Record<string, unknown>) => ({ source_id: 'line:' + id, class: name, row, title: 'business', saved, error: null, entry: { document_no: 'T-' + id, description: 'Syntetická operace' }, ...over })
    mocks.plan.mockResolvedValue(step({ counts: { [name]: 3 }, items: [
      item(1, { differences: [{ field: 'evidence', draft: 'Faktura 2', saved: 'Faktura 1' }, { field: 'cohort', draft: 'member' }] }),
      item(2, { differences: [], row_changed: true }),
      item(3, { saved: { ...saved, state: 'cancelled' }, differences: [{ field: 'evidence', draft: 'Faktura 2', saved: 'Faktura 1' }] }),
      item(4, { saved: { ...saved, state: 'cancelled' }, differences: [] }),
    ], activities: [{ activity_kind_id: '5', class: name, saved, differences: [{ field: 'cohorts.member', saved: 'Ceník' }] }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-' + mode)).trigger('click')
    await flushPromises()
    const rows = wrapper.findAll(at('period-records-item'))
    expect(rows.map(one => one.find(at('period-record-entry')).text())).toEqual(['T-1 · Syntetická operace', 'T-2 · Syntetická operace', 'T-3 · Syntetická operace', 'T-4 · Syntetická operace'])
    expect(rows[0]!.findAll(at('period-records-differences') + ' li').map(one => one.text())).toEqual(['Důkaz: v konceptu „Faktura 2“, uloženo „Faktura 1“', 'Skupina činnosti: v konceptu „member“, uloženo neuvedeno'])
    expect([rows[1]!.find(at('period-records-no-differences')).exists(), rows[1]!.find(at('period-records-saved-for')).exists()]).toEqual([true, true])
    expect(rows[2]!.find(at('period-records-differences')).text()).toBe('Důkaz: v konceptu „Faktura 2“, ve zrušené verzi „Faktura 1“')
    expect(rows[3]!.find(at('period-records-no-differences')).text()).toBe('Obsah je stejný jako ve zrušené verzi.')
    expect(wrapper.find(at('period-records-activity')).text()).toContain('Skupina činnosti member: v konceptu neuvedeno, uloženo „Ceník“')
  })

  it('two different values never read the same', () => {
    const t = i18n.global.t as never
    const te = ((key: string) => i18n.global.te(key, 'cs')) as (key: string) => boolean
    const prefix = 'Stejný začátek. '.repeat(20)
    const { texts: [draftText, savedText], more } = differingExcerpts(prefix + 'A' + 'x'.repeat(300), prefix + 'B' + 'x'.repeat(300))
    expect([draftText.includes('A'), savedText.includes('B'), draftText.length <= 162, draftText.startsWith('…'), draftText.endsWith('…')]).toEqual([true, true, true, true, true])
    expect(more).toBe(false)
    expect(differingExcerpts(prefix, prefix + 'navíc')).toMatchObject({ texts: [expect.anything(), expect.stringContaining('navíc')], more: false })
    // Druhý rozdíl za zobrazenou částí se přizná; posun textu vložením slova rozdílem není.
    expect([differingExcerpts('A' + prefix + 'A', 'B' + prefix + 'B').more, differingExcerpts(prefix, 'navíc ' + prefix).more]).toEqual([true, false])
    const [line] = differenceTexts(t, te, 'cs', [{ field: 'facts.receipt.line_id', draft: 12, saved: 13, draft_entry: { document_no: 'T-1', description: 'Dar' }, saved_entry: null }])
    expect(line).toMatchObject({ draft: '„Řádek deníku 12 · T-1 · Dar“', saved: '„Řádek deníku 13“' })
    expect(differenceTexts(t, te, 'cs', [{ field: 'facts.saving_qualified_purpose', draft: 'education' }, { field: 'facts.unknown', saved: true }]).map(one => one.field)).toEqual(['Jiný údaj', 'Jiný údaj'])
    expect(differenceTexts(t, te, 'cs', [{ field: 'facts', draft: [] }])[0]).toEqual({ field: 'Rozhodné skutečnosti', draft: 'prázdné', saved: 'neuvedeno', more: false })
    const pairs = [[0, '0'], [true, 'Ano'], ['', undefined], ['', ' '], [100, 200], ['business', 'cost'], [[], undefined], [prefix + 'A', prefix + 'B']]
    for (const field of ['title', 'evidence', 'deductible_cents', 'final_regime', 'final_method', 'cohorts.member', 'facts.claim_exemption', 'facts.receipt.line_id', 'facts.receipt.regime', 'facts.income_treatment']) {
      for (const [draftValue, savedValue] of pairs) {
        const [text] = differenceTexts(t, te, 'cs', [{ field, draft: draftValue, saved: savedValue }])
        expect(text!.draft, `${field}: ${JSON.stringify([draftValue, savedValue])}`).not.toBe(text!.saved)
        expect(text!.field).not.toContain('nonprofitTax')
      }
    }
  })

  it('saving leaves the draft alone and overwrites only on request', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { overwrite: 1 }, activities: [{ activity_kind_id: '5', class: 'overwrite', saved: null, removed_cohorts: ['member'] }],
      invalidated: [{ activity_kind_id: '5', decisions: 3, pending: true }] }))
    mocks.write.mockResolvedValue(step({ counts: { overwrite: 1 }, head: 10 }))
    const wrapper = panel()
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    // Bez volby se doložení nepřepíše, dopad se proto neohlašuje.
    expect(wrapper.find(at('period-records-invalidated')).exists()).toBe(false)
    expect(wrapper.find(at('period-records-run')).attributes('disabled')).toBeDefined()
    await wrapper.find(at('period-records-replace')).setValue(true)
    expect(wrapper.find(at('period-records-invalidated')).text()).toContain('SPORT – Syntetický sport: kvůli novému doložení činnosti přestanou platit 3')
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(mocks.write.mock.calls[0]![4]).toMatchObject({ replace: true })
    expect([mocks.getDraft.mock.calls.length, wrapper.emitted('changed')]).toEqual([0, undefined])
  })

  it.each([[true, ['new', 'overwrite'], 2], [false, ['new'], 1]])('the result tells only what was done, what is left comes from a new plan (replace %s)', async (replace, done, activities) => {
    const answer = { counts: { new: 1, overwrite: 1, undecided: 4, activity_conflict: 2 }, items: [{ source_id: 'line:1', class: 'overwrite', row, title: 'business', saved: decision(1), error: null }],
      activities: [{ activity_kind_id: '5', class: 'link', saved: null }, { activity_kind_id: '6', class: 'overwrite', saved: null, removed_cohorts: ['member'] }] }
    mocks.plan.mockResolvedValue(step(answer))
    mocks.write.mockResolvedValue(step({ ...answer, head: 10 }))
    const wrapper = panel()
    await (wrapper.vm as unknown as { open: (mode: string, scope: object) => Promise<void> }).open('save', { group: 'g' })
    await flushPromises()
    expect(wrapper.findAll(at('period-records-item'))).toHaveLength(1)
    if (replace) await wrapper.find(at('period-records-replace')).setValue(true)
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-result')).findAll('[data-test^="period-records-count-"]').map(item => item.attributes('data-test')!.replace('period-records-count-', ''))).toEqual(done)
    expect(wrapper.find(at('period-records-count-new')).text()).toBe('Uloženo: 1 řádek')
    expect(wrapper.findAll(at('period-records-activity'))).toHaveLength(activities)
    expect(wrapper.find(at('period-records-result')).text()).not.toContain('member')
    expect(wrapper.findAll(at('period-records-item'))).toHaveLength(0)
    await wrapper.find(at('period-records-rest')).trigger('click')
    await flushPromises()
    expect(mocks.plan).toHaveBeenCalledTimes(2)
    expect(mocks.plan.mock.calls[1]!.slice(3)).toEqual(['save', { group: 'g', revision: 4, replace: false }])
    expect(wrapper.findAll(at('period-records-item'))).toHaveLength(1)
  })

  it('after applying nothing claims the state of the draft, the rest is planned from its current revision', async () => {
    const names = ['update', 'replace', 'removed', 'confirm_removed', 'refused_removed', 'confirm', 'kept']
    const answer = { counts: Object.fromEntries(names.map(name => [name, 1])), changes: 5,
      items: names.map((name, index) => ({ source_id: 'line:' + index, class: name, row, title: 'business', saved: decision(1), error: null })),
      activities: [{ activity_kind_id: '5', class: 'update', saved: null }, { activity_kind_id: '6', class: 'removed', saved: null }, { activity_kind_id: '7', class: 'kept', saved: null }] }
    mocks.plan.mockResolvedValueOnce(step(answer)).mockResolvedValueOnce(step({ counts: { cancelled: 1 }, changes: 0, invalidated: [{ activity_kind_id: '5', decisions: 3, pending: false }],
      items: [{ source_id: 'line:2', class: 'cancelled', row, title: null, saved: { ...decision(1), state: 'cancelled' }, error: null }] }))
    mocks.write.mockResolvedValue(step({ ...answer, revision: 5, head: 10 }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    const result = wrapper.find(at('period-records-result'))
    expect(result.findAll('[data-test^="period-records-count-"]').map(item => item.attributes('data-test')!.replace('period-records-count-', ''))).toEqual(names.slice(0, 5))
    expect(result.text()).not.toContain('V konceptu')
    expect(result.findAll(at('period-records-activity')).map(item => item.text().split(': ')[1])).toEqual(['doložení je aktualizované.', 'doložení bylo u období zrušené, z konceptu je odebrané.'])
    // Koncept se mezitím změnil (třeba reset): náhled zbytku vychází z jeho nové revize.
    await wrapper.setProps({ draft: { ...draft, revision_no: 9 } as never })
    await wrapper.find(at('period-records-rest')).trigger('click')
    await flushPromises()
    expect(mocks.plan.mock.calls[1]![4]).toMatchObject({ revision: 9 })
    expect(wrapper.find(at('period-records-invalidated')).text()).toContain('3')
    expect(wrapper.find(at('period-records-item-assess')).exists()).toBe(true)
  })

  it('points to the replacing option, and tells decisions that are invalid already from those the run invalidates', async () => {
    mocks.plan.mockResolvedValueOnce(step({ counts: { manual: 1 }, changes: 0, items: [{ source_id: 'line:1', class: 'manual', row, title: 'business', saved: decision(1), error: null }] }))
      .mockResolvedValueOnce(step({ counts: { same: 1 }, invalidated: [{ activity_kind_id: '5', decisions: 1, pending: false }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-nothing')).text()).toContain('jen když zaškrtnete volbu výše')
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-invalidated')).text()).toContain('už teď kvůli doložení činnosti neplatí 1 uložené rozhodnutí')
  })

  it('new rows waiting for the activity evidence point to the option, after overwriting the evidence it is said', async () => {
    const answer = { counts: { new_with_activity: 2 }, activities: [{ activity_kind_id: '5', class: 'overwrite', saved: null, removed_cohorts: ['member'] }] }
    mocks.plan.mockResolvedValue(step(answer))
    mocks.write.mockResolvedValue(step({ ...answer, head: 10 }))
    const wrapper = panel()
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-nothing')).text()).toContain('čekají na přepsání doložení.')
    expect(wrapper.find(at('period-records-activity')).text()).toContain('chybí cenové kohorty: member')
    await wrapper.find(at('period-records-replace')).setValue(true)
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-activity')).text()).toContain('doložení je přepsané.')
    expect(wrapper.find(at('period-records-activity')).text()).not.toContain('member')
  })

  it.each([['cs', cs], ['en', en]])('every written class has its own text of the result (%s)', (_, messages) => {
    const texts = messages.nonprofitTaxPeriodRecords as unknown as Record<string, Record<string, Record<string, string>>> & { result: Record<string, Record<string, Record<string, string>>> }
    const written = { save: { classes: ['new', 'new_with_activity', 'overwrite', 'link'], activities: ['new', 'overwrite', 'link'] },
      apply: { classes: ['write', 'update', 'replace', 'link', 'removed', 'confirm_removed', 'refused_removed'], activities: ['write', 'update', 'link', 'removed'] } }
    // Zápisy podle zásahů služby (J6PeriodRecordService::ROW_EFFECTS); přepsání jen s volbou.
    expect([performedClasses('save', true), performedClasses('save', false), performedClasses('apply', true), performedClasses('apply', false)])
      .toEqual([written.save.classes, ['new', 'link'], written.apply.classes, written.apply.classes])
    for (const [mode, kinds] of Object.entries(written)) for (const [kind, names] of Object.entries(kinds)) for (const name of names) {
      const text = texts.result[mode]?.[kind]?.[name]
      expect(text, `${mode}.${kind}.${name}`).toBeTruthy()
      expect(text, `${mode}.${kind}.${name}`).not.toBe(texts[mode]![kind]![name])
    }
  })

  it('an unchanged decision of a changed row is explained without a shortcut that might not work', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { resave: 1 }, items: [{ source_id: 'line:1', class: 'resave', row, title: 'business', saved: decision(1), error: null }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-item')).text()).toContain('k období ho znovu uložíte přes Uložit k období')
    expect(wrapper.find(at('period-records-item')).find('button').exists()).toBe(false)
  })

  it('replacing manual decisions computes the plan again', async () => {
    mocks.plan.mockResolvedValueOnce(step({ counts: { manual: 1 }, items: [{ source_id: 'line:1', class: 'manual', row, title: 'business', saved: decision(1), error: null }] })).mockResolvedValueOnce(step({ counts: { replace: 1 } }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-replace')).setValue(true)
    await flushPromises()
    expect(mocks.plan.mock.calls.map(call => call[4].replace)).toEqual([false, true])
    expect(wrapper.find(at('period-records-count-replace')).exists()).toBe(true)
    expect((wrapper.find(at('period-records-replace')).element as HTMLInputElement).checked).toBe(true)
  })

  it('a plan of an older draft offers only a new one or closing, another draft drops it', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { write: 1, confirm: 1 }, items: [{ source_id: 'line:1', class: 'confirm', row, title: null, saved: decision(1), error: null }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-item-assess')).trigger('click')
    // Řádek je rozhodnutý: druhé kliknutí by editor předvyplnilo dřívějším uloženým obsahem.
    await wrapper.setProps({ draft: { ...draft, revision_no: 5 }, disabled: true })
    expect(['item', 'item-assess', 'count-write', 'run'].map(name => wrapper.find(at('period-records-' + name)).exists())).toEqual([false, false, false, false])
    expect(wrapper.find(at('period-records-close')).attributes('disabled')).toBeUndefined()
    await wrapper.setProps({ disabled: false })
    let refreshed!: (value: unknown) => void
    mocks.plan.mockReturnValueOnce(new Promise(resolve => { refreshed = resolve }))
    await wrapper.find(at('period-records-refresh')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-item')).exists()).toBe(false)
    refreshed(step({ counts: { write: 1 } }))
    await flushPromises()
    expect(mocks.plan.mock.calls.at(-1)![4]).toMatchObject({ revision: 5 })
    expect(wrapper.find(at('period-records-run')).exists()).toBe(true)
    await wrapper.setProps({ draft: { ...draft, id: 12 } })
    expect([wrapper.find(at('period-records-summary')).exists(), wrapper.find(at('period-records-outdated')).exists()]).toEqual([false, false])
  })

  it('a stopped run keeps the written part and reports the error', async () => {
    const failure = new Error('conflict')
    mocks.plan.mockResolvedValue(step({ counts: { write: 2 } }))
    mocks.write.mockResolvedValueOnce(step({ counts: { write: 1 }, next: 500, revision: 5 })).mockRejectedValueOnce(failure)
    mocks.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 5 } })
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-stopped')).exists()).toBe(true)
    expect(wrapper.find(at('period-records-error')).text()).toBe('conflict')
    expect(wrapper.emitted('failed')).toEqual([[failure]])
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(mocks.success).not.toHaveBeenCalled()
  })

  it('loads the draft again even when the first batch fails: its answer may have got lost', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { write: 2 } }))
    mocks.write.mockRejectedValue(new Error('timeout'))
    const envelope = { draft: { ...draft, revision_no: 5 } }
    mocks.getDraft.mockResolvedValue(envelope)
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.emitted('changed')).toEqual([[envelope]])
    expect(wrapper.emitted('started')).toHaveLength(2)
    expect(wrapper.find(at('period-records-empty')).text()).toBe('Nepotvrdilo se zapsání žádného záznamu.')
  })

  it.each([[true, 'po použití přestanou'], [false, 'kvůli doložení činnosti neplatí']])('applying tells decisions it invalidates from those invalid already (%s)', async (pending, text) => {
    mocks.plan.mockResolvedValue(step({ activities: [{ activity_kind_id: '5', class: 'update', saved: null }], invalidated: [{ activity_kind_id: '5', decisions: 3, pending }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-invalidated')).text()).toContain(text)
  })

  it('a finished run whose draft could not be reloaded keeps the result and reports why', async () => {
    const failure = new Error('Syntetický výpadek')
    mocks.plan.mockResolvedValue(step({ counts: { write: 1 } }))
    mocks.write.mockResolvedValue(step({ counts: { write: 1 }, revision: 5 }))
    mocks.getDraft.mockRejectedValue(failure)
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.emitted('failed')).toEqual([[failure]])
    expect(wrapper.emitted('outdated')).toHaveLength(1)
    expect(wrapper.find(at('period-records-count-write')).text()).toContain('Doplněno: 1')
  })

  const refused = { response: { status: 409, data: { error: { code: 'nonprofit_tax_period_records_changed', message: 'Syntetická změna' } } } }
  it.each([
    ['a finished run', null, 5, false], ['a finished run and another revision', null, 6, true],
    ['a refused batch', refused, 5, false], ['a refused batch and another revision', refused, 7, true],
    // Dávka se může zapsat až po načtení konceptu, shodná revize tedy nic nedokládá.
    ['a lost answer', new Error('timeout'), 5, true],
  ])('the workspace is outdated unless it surely holds the current draft: %s', async (_, failure, revision, outdated) => {
    mocks.plan.mockResolvedValue(step({ counts: { write: 2 } }))
    mocks.write.mockResolvedValueOnce(step({ counts: { write: 1 }, revision: 5, next: failure ? 500 : null }))
    if (failure) mocks.write.mockRejectedValueOnce(failure)
    mocks.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: revision } })
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(!!wrapper.emitted('outdated')).toBe(outdated)
  })

  it.each([true, false])('a stopped run keeps its reason until the draft is reloaded, also when the user leaves meanwhile (%s)', async (leaves) => {
    const left = vi.fn()
    const failure = new Error('Syntetická chyba')
    let loaded!: (value: unknown) => void
    mocks.plan.mockResolvedValue(step({ counts: { write: 3 } }))
    mocks.write.mockResolvedValueOnce(step({ counts: { write: 2 }, changes: 2, next: 500, revision: 5 })).mockRejectedValueOnce(failure)
    mocks.getDraft.mockReturnValue(new Promise(resolve => { loaded = resolve }))
    const wrapper = panel({ leaveReport: () => left })
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    if (leaves) wrapper.unmount()
    else {
      expect(wrapper.find(at('period-records-close')).attributes('disabled')).toBeDefined()
      await wrapper.find(at('period-records-close')).trigger('click')
    }
    loaded({ draft: { ...draft, revision_no: 5 } })
    await flushPromises()
    expect(left.mock.calls).toEqual(leaves ? [[expect.stringMatching(/^Zápis rozhodnutí období se zastavil.*Potvrzených změn: 2.*Syntetická chyba/)]] : [])
    if (!leaves) expect(wrapper.emitted('failed')).toEqual([[failure]])
  })

  it('a write that fails after leaving reports what was written and why it stopped', async () => {
    const left = vi.fn()
    let fail!: (value: unknown) => void
    mocks.plan.mockResolvedValue(step({ counts: { write: 3 } }))
    mocks.write.mockResolvedValueOnce(step({ counts: { removed: 2 }, changes: 2, next: 500, revision: 5 })).mockReturnValueOnce(new Promise((_, reject) => { fail = reject }))
    const wrapper = panel({ leaveReport: () => left })
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    wrapper.unmount()
    fail(new Error('Syntetická chyba'))
    await flushPromises()
    expect(left).toHaveBeenCalledTimes(1)
    expect(left.mock.calls[0]![0]).toContain('Potvrzených změn: 2')
    expect(left.mock.calls[0]![0]).toContain('Syntetická chyba')
  })

  it('a run that saved nothing does not claim a saved decision', async () => {
    mocks.plan.mockResolvedValue(step({ activities: [{ activity_kind_id: '5', class: 'new', saved: null }] }))
    mocks.write.mockResolvedValue(step())
    const wrapper = panel()
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(mocks.success).toHaveBeenCalledWith('Hotovo, k období nepřibylo žádné rozhodnutí.')
  })

  it('hands over the written part before the error, taking over the draft clears the message', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { write: 2 } }))
    mocks.write.mockResolvedValueOnce(step({ counts: { write: 1 }, next: 500, revision: 5 })).mockRejectedValueOnce(new Error('conflict'))
    mocks.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 5 } })
    const order: string[] = []
    const wrapper = panel({ onChanged: () => order.push('changed'), onFailed: () => order.push('failed') })
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(order).toEqual(['changed', 'failed'])
  })

  it('reports a write interrupted by leaving, not a finished one', async () => {
    for (const [next, reports] of [[500, 1], [null, 0]] as const) {
      const left = vi.fn()
      const onWriting = vi.fn()
      let finish!: (value: unknown) => void
      mocks.plan.mockResolvedValue(step({ counts: { write: 1 } }))
      mocks.write.mockReset().mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
      const wrapper = panel({ leaveReport: () => left, onWriting })
      await wrapper.find(at('period-records-apply')).trigger('click')
      await flushPromises()
      await wrapper.find(at('period-records-run')).trigger('click')
      expect(wrapper.find(at('period-records-close')).attributes('disabled')).toBeDefined()
      wrapper.unmount()
      expect(onWriting).toHaveBeenLastCalledWith(false)
      finish(step({ counts: { write: 1 }, next, revision: 5 }))
      await flushPromises()
      expect([mocks.write.mock.calls.length, left.mock.calls.length, mocks.getDraft.mock.calls.length]).toEqual([1, reports, 0])
    }
  })

  it('a changed line opens the editor with the saved decision, a manual one returns to the saved', async () => {
    const payload = { title: 'business', evidence: 'Syntetická faktura' }
    const saved = { id: 3, version_no: 1, state: 'active', payload, row, author: 'Alena', created_at: '2026-12-24 10:00:00', note: null }
    mocks.plan.mockResolvedValue(step({ counts: { confirm: 1, manual: 1 }, items: [
      { source_id: 'line:1', class: 'confirm', row, title: null, saved, error: null }, { source_id: 'line:2', class: 'manual', row, title: 'business', saved, error: null }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-item-assess')).trigger('click')
    expect(wrapper.emitted('assess')).toEqual([[{ source_id: 'line:1', payload, decided: false }]])
    await wrapper.find(at('period-records-item-revert')).trigger('click')
    await flushPromises()
    expect(mocks.plan.mock.calls.at(-1)!.slice(3)).toEqual(['apply', { source_ids: ['line:2'], revision: 4, replace: true }])
  })

  it('a cancelled decision can be made again with its content', async () => {
    const payload = { title: 'business', evidence: 'Syntetická faktura' }
    mocks.plan.mockResolvedValue(step({ counts: { removed: 1 }, items: [{ source_id: 'line:1', class: 'removed', row, title: 'business', error: null,
      saved: { id: 3, version_no: 2, state: 'cancelled', payload, row, author: 'Alena', created_at: '2026-12-24 10:00:00', note: 'Syntetický důvod' } }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-records-item-assess')).trigger('click')
    expect(wrapper.emitted('assess')).toEqual([[{ source_id: 'line:1', payload, decided: true }]])
  })

  it('a saved decision that cannot replace the manual one offers no revert and says when the manual fails too', async () => {
    const item = (id: number, over = {}) => ({ source_id: 'line:' + id, class: 'saved_refused', row, title: 'business', saved: null, error: { code: 'x', field: 'cohort', message: 'Syntetický důvod' }, ...over })
    mocks.plan.mockResolvedValue(step({ counts: { saved_refused: 2 }, items: [item(1), item(2, { own_refused: true })] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.findAll(at('period-records-item')).map(node => node.find(at('period-records-own-refused')).exists())).toEqual([false, true])
    expect(wrapper.find(at('period-records-item-revert')).exists()).toBe(false)
  })

  it('warns that changed activity evidence reaches beyond the chosen group', async () => {
    mocks.plan.mockResolvedValue(step({ activities: [{ activity_kind_id: '5', class: 'update', saved: null }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-other-rows')).exists()).toBe(false)
    await (wrapper.vm as unknown as { open: (mode: string, scope: object) => Promise<void> }).open('apply', { group: 'g' })
    await flushPromises()
    expect(wrapper.find(at('period-records-other-rows')).exists()).toBe(true)
    // Pokyn je potřeba hlavně po zápisu.
    mocks.write.mockResolvedValue(step({ activities: [{ activity_kind_id: '5', class: 'update', saved: null }], revision: 5 }))
    await wrapper.find(at('period-records-run')).trigger('click')
    await flushPromises()
    expect([wrapper.find(at('period-records-run')).exists(), wrapper.find(at('period-records-other-rows')).exists()]).toEqual([false, true])
  })

  it('cancelling from the list makes the open plan outdated', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { new: 1 } }))
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1)], next: null })
    mocks.cancel.mockResolvedValue({ head: 10 })
    const wrapper = panel()
    await wrapper.find(at('period-records-save')).trigger('click')
    await wrapper.find(at('period-records-list-toggle')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-run')).exists()).toBe(true)
    await wrapper.find(at('period-record-cancel')).trigger('click')
    await wrapper.find(at('period-record-note')).setValue('Syntetický důvod')
    await wrapper.find(at('dialog-ok')).trigger('click')
    await flushPromises()
    expect([wrapper.find(at('period-records-run')).exists(), wrapper.find(at('period-records-refresh')).exists()]).toEqual([false, true])
    expect(wrapper.emitted('cancelled')).toHaveLength(1)
  })

  it('without a draft and in a closed period only the list stays', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1)], next: null })
    for (const props of [{ draft: null }, { locked: true }]) {
      const wrapper = panel(props)
      expect([wrapper.find(at('period-records-save')).exists(), wrapper.find(at('period-records-apply')).exists()]).toEqual([false, false])
      await wrapper.find(at('period-records-list-toggle')).trigger('click')
      await flushPromises()
      expect(wrapper.find(at('period-record-view-vanished')).exists()).toBe(props.draft !== null)
      expect(wrapper.find(at('period-record-cancel')).exists()).toBe(!props.locked)
    }
  })

  it('a reader sees only the saved list, a locked draft says why', () => {
    const reader = panel({ canManage: false })
    expect([reader.find(at('period-records-save')).exists(), reader.find(at('period-records-list-toggle')).exists()]).toEqual([false, true])
    const locked = panel({ disabled: true, disabledReason: 'Syntetický důvod' })
    expect(locked.find(at('period-records-apply')).attributes('disabled')).toBeDefined()
    expect(locked.find(at('period-records-reason')).text()).toBe('Syntetický důvod')
  })

  it('saving over a cancelled record says who cancelled it and why, never saved ones stay quiet', async () => {
    const saved = { id: 3, version_no: 2, state: 'cancelled', payload: { title: 'business', evidence: 'Syntetická faktura' }, row, author: 'Alena', created_at: '2026-12-24 10:00:00.000000', note: 'Syntetický důvod' }
    mocks.plan.mockResolvedValue(step({ counts: { new: 2 }, items: [{ source_id: 'line:1', class: 'new', row, title: 'business', saved, error: null }],
      activities: [{ activity_kind_id: '5', class: 'new', saved }, { activity_kind_id: '6', class: 'new', saved: null }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-save')).trigger('click')
    await flushPromises()
    const item = wrapper.find(at('period-records-item')).text()
    expect(item).toContain('uložení z konceptu ho znovu zavádí')
    expect(item).toContain('Uložené rozhodnutí bylo zrušeno')
    expect(item).toContain('Důvod zrušení: Syntetický důvod')
    expect([wrapper.find(at('period-records-items')).exists(), wrapper.find(at('period-records-renewed')).find('h4').text()]).toEqual([false, 'Dříve zrušená rozhodnutí: 1'])
    const notes = wrapper.findAll(at('period-records-activity')).map(node => node.find(at('period-records-activity-cancelled')))
    expect([notes[0]!.text(), notes[1]!.exists()]).toEqual([expect.stringContaining('Alena'), false])
    expect(wrapper.find(at('period-records-run')).attributes('disabled')).toBeUndefined()
  })

  it('a cancelled decision missing in the draft can be decided from its content', async () => {
    const payload = { title: 'business', evidence: 'Syntetická faktura' }
    const saved = { id: 3, version_no: 2, state: 'cancelled', payload, row, author: 'Alena', created_at: '2026-12-24 10:00:00.000000', note: 'Syntetický důvod' }
    mocks.plan.mockResolvedValue(step({ counts: { cancelled: 1 }, changes: 0, items: [{ source_id: 'line:1', class: 'cancelled', row, title: null, saved, error: null }],
      activities: [{ activity_kind_id: '5', class: 'cancelled', saved }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-records-count-cancelled')).text()).toBe('Uložené rozhodnutí někdo zrušil: 1 řádek')
    expect(wrapper.find(at('period-records-activity')).text()).toContain('Důvod zrušení: Syntetický důvod')
    expect(wrapper.find(at('period-records-saved-for')).exists()).toBe(false)
    await wrapper.find(at('period-records-item-assess')).trigger('click')
    expect(wrapper.emitted('assess')).toEqual([[{ source_id: 'line:1', payload, decided: false }]])
  })

  it('says that a cancelled decision was made for another state of the row and that own ones are kept', async () => {
    const saved = { id: 3, version_no: 2, state: 'cancelled', payload: { title: 'business', evidence: 'Syntetická faktura' }, row, author: 'Alena', created_at: '2026-12-24 10:00:00.000000', note: 'Syntetický důvod' }
    mocks.plan.mockResolvedValue(step({ counts: { cancelled: 1, kept: 1 }, changes: 0, activities: [{ activity_kind_id: '5', class: 'kept', saved }],
      items: [{ source_id: 'line:1', class: 'cancelled', row: { ...row, amount_cents: 15000 }, title: null, saved, error: null, row_changed: true },
        { source_id: 'line:2', class: 'kept', row, title: 'business', saved, error: null }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    const [changed, own] = wrapper.findAll(at('period-records-item'))
    expect(changed!.find(at('period-records-saved-for')).text()).toContain('100,00')
    expect(own!.text()).toContain('Uložené rozhodnutí někdo zrušil, vaše ruční zůstává.')
    expect(own!.find('button').exists()).toBe(false)
    // Zrušeným nahradit nejde: volba se nenabízí a text odkáže na vypsané řádky.
    expect(wrapper.find(at('period-records-replace')).exists()).toBe(false)
    expect(wrapper.find(at('period-records-nothing')).text()).toBe('Automaticky není co doplnit. Co zbývá vyřešit nebo ověřit, je vypsané výše.')
    expect(wrapper.find(at('period-records-activity')).text()).toContain('uložené doložení někdo zrušil, vaše zůstává.')
  })

  it('a changed row names what differs, offers no useless revert and says when its decision leaves the draft', async () => {
    const saved = { ...decision(1), state: 'active', row }
    mocks.plan.mockResolvedValue(step({ counts: { confirm: 1, confirm_removed: 1, manual: 1 }, items: [
      { source_id: 'line:1', class: 'confirm_removed', row: { ...row, activity_kind_id: '9' }, title: 'business', saved, error: null },
      { source_id: 'line:2', class: 'confirm', row, title: null, saved, error: null },
      { source_id: 'line:3', class: 'manual', row: { ...row, amount_cents: 15000 }, title: 'business', saved, error: null, row_changed: true }] }))
    const wrapper = panel()
    await wrapper.find(at('period-records-apply')).trigger('click')
    await flushPromises()
    const [owned, open, manual] = wrapper.findAll(at('period-records-item'))
    expect(owned!.text()).toContain('se z konceptu odebere')
    expect(owned!.find(at('period-records-saved-for')).text()).toContain('Tehdejší druh činnosti:')
    expect(open!.text()).not.toContain('se z konceptu odebere')
    expect(open!.find(at('period-records-saved-for')).text()).toContain('Liší se jiný údaj řádku')
    expect(manual!.find(at('period-records-saved-for')).exists()).toBe(true)
    expect(manual!.find('button').exists()).toBe(false)
    expect(wrapper.find(at('period-records-replace')).exists()).toBe(false)
  })

  it('keeps the keyboard focus in the panel after closing the plan and after writing', async () => {
    mocks.plan.mockResolvedValue(step({ counts: { new: 1 } }))
    mocks.write.mockResolvedValue(step({ counts: { new: 1 }, head: 10 }))
    const wrapper = mount(J6PeriodRecordsPanel, { props: { supplierId: 22, periodId: 7, draft, canManage: true, disabled: false }, global: { plugins: [i18n], stubs }, attachTo: document.body })
    for (const button of ['period-records-close', 'period-records-run']) {
      await wrapper.find(at('period-records-save')).trigger('click')
      await flushPromises()
      ;(wrapper.find(at(button)).element as HTMLElement).focus()
      await wrapper.find(at(button)).trigger('click')
      await flushPromises()
      expect((document.activeElement as HTMLElement).dataset.test, button).toBe('period-records')
    }
    wrapper.unmount()
  })

  it('a plan with nothing to write points to the listed rows and announces itself', async () => {
    const wrapper = panel()
    const status = wrapper.find(at('period-records-status'))
    expect(status.attributes('role')).toBe('status')
    expect(status.text()).toBe('')
    const open = async (over: Record<string, unknown>) => {
      mocks.plan.mockResolvedValue(step({ changes: 0, ...over }))
      await wrapper.find(at('period-records-apply')).trigger('click')
      await flushPromises()
      return [wrapper.find(at('period-records-nothing')).text(), wrapper.find(at('period-records-close')).text()]
    }
    expect(await open({ counts: { refused: 1 }, items: [{ source_id: 'line:1', class: 'refused', row, title: null, saved: null, error: null }] }))
      .toEqual(['Automaticky není co doplnit. Co zbývá vyřešit nebo ověřit, je vypsané výše.', 'Zavřít'])
    expect(wrapper.find(at('period-records-status')).element).toBe(status.element)
    expect(status.text()).toBe('Náhled je připravený.')
    expect(await open({ counts: { same: 1 } })).toEqual(['Koncept už uložená rozhodnutí obsahuje, nebo k období žádná použitelná nejsou.', 'Zavřít'])
  })

  it('texts about an activity are finished sentences in both languages', () => {
    for (const messages of [cs, en] as unknown as { nonprofitTaxPeriodRecords: Record<'save' | 'apply', { activities: Record<string, string> }> }[]) {
      for (const mode of ['save', 'apply'] as const) for (const text of Object.values(messages.nonprofitTaxPeriodRecords[mode].activities)) expect(text).toMatch(/\.$/)
    }
  })

  it('every class of the server has a text in both languages', () => {
    for (const messages of [cs, en] as unknown as { nonprofitTaxPeriodRecords: Record<'save' | 'apply', { classes: Record<string, string>; reasons: Record<string, string> }> }[]) {
      for (const mode of ['save', 'apply'] as const) {
        const texts = messages.nonprofitTaxPeriodRecords[mode]
        expect(Object.keys(texts.classes).sort()).toEqual([...PERIOD_RECORD_CLASSES[mode]].sort())
        // Nové uložení server jmenuje, jen když rozhodnutí u období předtím někdo zrušil.
        const silent = ['undecided', 'same', 'write', 'link']
        expect(Object.keys(texts.reasons).sort()).toEqual(PERIOD_RECORD_CLASSES[mode].filter(name => !silent.includes(name)).sort())
      }
    }
  })
})

describe('J6PeriodRecordList', () => {
  it('cancelling needs a reason and the period state of the shown rows', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1)], next: null })
    mocks.cancel.mockResolvedValue({ head: 10 })
    const wrapper = mount(J6PeriodRecordList, { props: { supplierId: 22, periodId: 7, draftId: 11, kinds: [], editable: true, reloadToken: 0 }, global: { plugins: [i18n], stubs }, attachTo: document.body })
    await flushPromises()
    await wrapper.find(at('period-record-cancel')).trigger('click')
    // Dialog zakrývá seznam, proto sám říká, který záznam se zruší.
    expect(wrapper.find(at('period-record-cancel-what')).text()).toMatch(/602.*Syntetická faktura/)
    await wrapper.find(at('dialog-ok')).trigger('click')
    expect(mocks.cancel).not.toHaveBeenCalled()
    expect(wrapper.find(at('field-note-error')).text()).toBe('Uveďte důvod zrušení.')
    const field = wrapper.find(at('period-record-note'))
    expect(document.activeElement).toBe(field.element)
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(document.getElementById(field.attributes('aria-describedby')!)?.textContent).toBe('Uveďte důvod zrušení.')
    await wrapper.find(at('period-record-note')).setValue(' Syntetický důvod ')
    await wrapper.find(at('dialog-ok')).trigger('click')
    await flushPromises()
    expect(mocks.cancel).toHaveBeenCalledWith(22, 7, { ids: [1], note: 'Syntetický důvod', expected_head: 9 })
    expect(mocks.list).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('narrows to the group of a row and offers cancelling it as a whole', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1), decision(2)], next: null })
    const wrapper = list()
    await flushPromises()
    expect(wrapper.find(at('period-record-cancel-shown')).exists()).toBe(false)
    await wrapper.find(at('period-record-narrow')).trigger('click')
    await flushPromises()
    expect(mocks.list.mock.calls[1]![2]).toEqual({ kind: 'decision', group: row.group, posture: 'rules:non_vpp' })
    expect(wrapper.find(at('period-record-cancel-shown')).text()).toBe('Zrušit zobrazené (2)')
  })

  it('looks past empty pages of missing lines', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [], next: null })
    mocks.vanished.mockResolvedValueOnce({ head: 9, rows: [], next: 500 }).mockResolvedValueOnce({ head: 9, rows: [decision(3)], next: null })
    const wrapper = list()
    await flushPromises()
    await wrapper.find(at('period-record-view-vanished')).trigger('click')
    await flushPromises()
    expect(mocks.vanished.mock.calls.map(call => call[3])).toEqual([null, 500])
    expect(wrapper.findAll(at('period-record'))).toHaveLength(1)
  })

  it('an activity says how many decisions its cancelling invalidates', async () => {
    mocks.list.mockResolvedValueOnce({ head: 9, rows: [], next: null }).mockResolvedValueOnce({ head: 9, next: null,
      rows: [{ ...decision(4), record_kind: 'activity', record_key: '5', payload: { evidence: 'Syntetický popis' }, row: null, dependents: 2 }] })
    const wrapper = list()
    await flushPromises()
    await wrapper.find(at('period-record-view-activity')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-record-cancel')).trigger('click')
    expect(wrapper.find(at('period-record-dependents')).text()).toContain('2 uložená rozhodnutí')
  })

  it('cancelled records stay readable with their reason and offer no cancelling', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [], next: null })
    const wrapper = list({ draftId: null, editable: true })
    await flushPromises()
    mocks.list.mockResolvedValue({ head: 9, rows: [{ ...decision(1), state: 'cancelled', author: 'Bořek', note: 'Syntetický důvod' }], next: null })
    await wrapper.find(at('period-record-view-cancelled')).trigger('click')
    await flushPromises()
    expect(mocks.list).toHaveBeenLastCalledWith(22, 7, { kind: 'all', state: 'cancelled' }, null)
    const text = wrapper.find(at('period-record')).text()
    for (const part of ['Syntetická faktura', 'Zrušeno: Bořek', 'Důvod zrušení: Syntetický důvod']) expect(text).toContain(part)
    expect(wrapper.find(at('period-record-cancel')).exists()).toBe(false)
    expect(wrapper.find(at('period-record-history')).exists()).toBe(true)
  })

  it('the views are tabs switched by arrows', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [], next: null })
    const wrapper = list()
    await flushPromises()
    const tab = wrapper.find(at('period-record-view-decision'))
    expect([tab.attributes('role'), tab.attributes('aria-selected')]).toEqual(['tab', 'true'])
    await tab.trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    const next = wrapper.find(at('period-record-view-activity'))
    expect([next.attributes('aria-selected'), mocks.list.mock.calls.at(-1)![2]]).toEqual(['true', { kind: 'activity' }])
    expect(wrapper.find('[role="tabpanel"]').attributes('aria-labelledby')).toBe(next.attributes('id'))
  })

  it('later pages of missing lines carry the check of the first, a new listing starts without it', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [], next: null })
    mocks.vanished.mockResolvedValueOnce({ head: 9, rows: [decision(3)], next: 500, check: 'overeno' }).mockResolvedValue({ head: 9, rows: [decision(4)], next: null, check: 'overeno' })
    const wrapper = list()
    await flushPromises()
    await wrapper.find(at('period-record-view-vanished')).trigger('click')
    await flushPromises()
    await wrapper.find(at('period-record-more')).trigger('click')
    await flushPromises()
    await wrapper.setProps({ reloadToken: 1 })
    await flushPromises()
    expect(mocks.vanished.mock.calls.map(call => call.slice(3))).toEqual([[null, null], [500, 'overeno'], [null, null]])
  })

  it('ignores the older of two history answers', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1), decision(2)], next: null })
    let first!: (value: unknown) => void
    mocks.history.mockReturnValueOnce(new Promise(resolve => { first = resolve })).mockResolvedValueOnce([decision(2)])
    const wrapper = list()
    await flushPromises()
    const buttons = wrapper.findAll(at('period-record-history'))
    await buttons[0]!.trigger('click')
    await buttons[1]!.trigger('click')
    await flushPromises()
    first([decision(1)])
    await flushPromises()
    expect(wrapper.findAll(at('period-record-history')).map(button => button.attributes('aria-expanded'))).toEqual(['false', 'true'])
  })

  it('a running cancel holds the dialog and a failed one is reported after the reload', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1)], next: null })
    for (const leaves of [false, true]) {
      const left = vi.fn()
      const onWriting = vi.fn()
      let fail!: (value: unknown) => void
      mocks.cancel.mockReturnValueOnce(new Promise((_, reject) => { fail = reject }))
      const wrapper = list({ leaveReport: () => left, onWriting })
      await flushPromises()
      await wrapper.find(at('period-record-cancel')).trigger('click')
      await wrapper.find(at('period-record-note')).setValue('Syntetický důvod')
      await wrapper.find(at('dialog-ok')).trigger('click')
      await wrapper.find(at('dialog-cancel')).trigger('click')
      expect([wrapper.find(at('period-record-cancel-dialog')).exists(), wrapper.emitted('writing')]).toEqual([true, [[true]]])
      if (leaves) wrapper.unmount()
      const failure = new Error('Syntetická chyba')
      fail(failure)
      await flushPromises()
      expect(onWriting).toHaveBeenLastCalledWith(false)
      expect(wrapper.emitted('failed')).toEqual(leaves ? undefined : [[failure]])
      expect(left.mock.calls).toEqual(leaves ? [['Zrušení uložených záznamů se nepodařilo. Syntetická chyba']] : [])
    }
  })

  it('rows of the same date, account and amount are told apart by the document, also when cancelled', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [{ ...decision(1), entry: { document_no: 'T-1', description: 'Syntetická operace' } }, { ...decision(2), entry: null }], next: null })
    const wrapper = list()
    await flushPromises()
    const rows = wrapper.findAll(at('period-record'))
    expect(rows[0]!.find(at('period-record-entry')).text()).toBe('T-1 · Syntetická operace')
    expect(rows[1]!.find(at('period-record-entry')).exists()).toBe(false)
    await wrapper.find(at('period-record-cancel')).trigger('click')
    expect(wrapper.find(at('period-record-cancel-what')).text()).toContain('T-1 · Syntetická operace')
    await wrapper.find(at('period-record-view-cancelled')).trigger('click')
    await flushPromises()
    expect(wrapper.find(at('period-record-entry')).text()).toBe('T-1 · Syntetická operace')
  })

  it('a reader cannot cancel', async () => {
    mocks.list.mockResolvedValue({ head: 9, rows: [decision(1)], next: null })
    const wrapper = list({ editable: false })
    await flushPromises()
    expect([wrapper.find(at('period-record-cancel')).exists(), wrapper.find(at('period-record-history')).exists()]).toEqual([false, true])
  })
})
