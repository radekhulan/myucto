import { flushPromises, mount } from '@vue/test-utils'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { i18n } from '@/i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import type { J6Draft } from '@/api/nonprofitTaxJ6Types'
import type { PeriodFundingItem, PeriodFundingUnused } from '@/api/nonprofitTaxPeriodFunding'
import J6FundingPanel from '../J6FundingPanel.vue'
import J6PeriodFundingMissing from '../J6PeriodFundingMissing.vue'
import J6PeriodRecordList from '../J6PeriodRecordList.vue'
import J6PeriodRecordsPanel from '../J6PeriodRecordsPanel.vue'
import { fundingContent, PERIOD_FUNDING_CLASSES, planActions, unusedActions } from '../j6PeriodFunding'

const records = vi.hoisted(() => ({ plan: vi.fn(), write: vi.fn(), list: vi.fn(), cancel: vi.fn() }))
const funding = vi.hoisted(() => ({ plan: vi.fn(), write: vi.fn(), takePlan: vi.fn(), take: vi.fn(), missing: vi.fn() }))
const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))
const j6 = vi.hoisted(() => ({ getDraft: vi.fn(), fundingPools: vi.fn(), fundingLinks: vi.fn() }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: records }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: funding }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: j6 }))
vi.mock('@/api/dimensions', () => ({ dimensionsApi: { overview: () => Promise.resolve({ types: [], values: [] }) } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const draft = { id: 11, revision_no: 4 } as J6Draft
const POOL = 'revenue|line:1'
const LINK = 'line:1|line:7'
const entries = { 'line:1': { document_no: 'DOT-1', description: 'Syntetická dotace' }, 'line:2': { document_no: 'VR-1', description: 'Syntetická vratka' }, 'line:7': { document_no: 'PF-7', description: 'Syntetický nákup' } }
const base = { version_no: 1, note: null, author: 'Alena', created_at: '2026-12-24 10:00:00.000000', posture_key: 'rules:non_vpp' }
const savedPool = { ...base, id: 31, record_kind: 'pool' as const, record_key: POOL, state: 'active' as const, payload: { evidence: 'Syntetický fond' }, row: { member_count: 2, source_cents: 10000000, refund_cents: -2000000, net_cents: 8000000 } }
const savedLink = { ...base, id: 32, record_kind: 'link' as const, record_key: LINK, state: 'active' as const, payload: { amount_cents: 6000000, evidence: 'Syntetické použití' }, row: { pools: [POOL], deductible_cents: 7000000, released_cents: 0 } }
const step = (over: Record<string, unknown> = {}) => ({ counts: {}, items: [], entries, item_count: 0, changes: 0, replaceable: 0, revision: 4, head: 9, check: 'f', ...over })
const decisions = (over: Record<string, unknown> = {}) => ({ counts: {}, items: [], activities: [], changes: 0, next: null, revision: 4, head: 9, posture: 'rules:non_vpp', check: 'd', invalidated: [], ...over })
const unused = (over: Partial<PeriodFundingUnused> = {}): PeriodFundingUnused => ({ record_kind: 'link', record_key: LINK, reason: 'missing', reasons: [], reason_count: 0, settles: false, saved: savedLink, ...over })
const missing = (rows: PeriodFundingUnused[]) => ({ count: rows.length, hash: rows.length ? 'h' : null, rows, entries, next: null, head: 9 })
const stubs = { ConfirmDialog: { props: ['title', 'message', 'busy'], emits: ['confirm', 'cancel'], template: '<div data-test="dialog"><p>{{ message }}</p><slot /><button data-test="dialog-ok" @click="$emit(\'confirm\')" /></div>' }, RouterLink: true }
const at = (name: string) => `[data-test="${name}"]`
const text = (value: string) => value.replace(/\s/g, ' ')
const panel = () => mount(J6PeriodRecordsPanel, { props: { supplierId: 22, periodId: 7, draft, canManage: true, disabled: false }, global: { plugins: [i18n], stubs } })
const list = () => mount(J6PeriodFundingMissing, { props: { supplierId: 22, periodId: 7, draft, editable: true, busy: false }, global: { plugins: [i18n], stubs } })
const pools = (section: 'pools' | 'links' = 'pools') => mount(J6FundingPanel, { props: { supplierId: 22, periodId: 7, draft, editable: true, busy: false, section }, global: { plugins: [i18n], stubs } })

beforeAll(() => { i18n.global.setLocaleMessage('cs', cs as never) })
beforeEach(() => {
  vi.resetAllMocks()
  records.plan.mockResolvedValue(decisions())
  records.write.mockResolvedValue(decisions())
  funding.plan.mockResolvedValue(step())
  funding.missing.mockResolvedValue(missing([]))
  j6.getDraft.mockResolvedValue({ draft: { ...draft, revision_no: 8 } })
})

describe('whole draft and the funding of the period', () => {
  it('tells a missing deductible part of a saved link from zero', () => {
    const translate = (key: string, values?: Record<string, unknown>) => key + (values ? JSON.stringify(values) : '')
    const content = (payload: object) => text(fundingContent(translate as never, 'cs-CZ', { ...savedLink, payload: { ...savedLink.payload, ...payload } } as never))
    expect(content({})).toContain('60 000,00 Kč · nonprofitTaxJ6.funding.deductibleMissing')
    expect(content({ deductible_funded_cents: 0 })).toContain('nonprofitTaxJ6.funding.deductibleStated{"amount":"0,00 Kč"}')
  })

  it('writes decisions, then pools, then links with one chained revision and period state', async () => {
    records.write.mockResolvedValue(decisions({ counts: { write: 2 }, changes: 2, revision: 5, head: 9 }))
    funding.plan.mockImplementation((_s, _p, _d, kind: string) => Promise.resolve(step({ counts: { write: 1 }, changes: 1, check: kind })))
    funding.write
      .mockResolvedValueOnce(step({ revision: 6, head: 9, done: 0, remaining: 1 }))
      .mockResolvedValueOnce(step({ revision: 7, head: 9, done: 1, remaining: 0 }))
      .mockResolvedValueOnce(step({ revision: 8, head: 9, done: 1, remaining: 0 }))
    const w = panel()
    await w.get(at('period-records-apply')).trigger('click')
    await flushPromises()
    expect(w.get(at('period-funding-count-pool-write')).text()).toBe('Doplnit: 1')
    await w.get(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(funding.write.mock.calls.map(call => [call[3], call[5].revision, call[5].expected_head, call[5].check])).toEqual([['pool', 5, 9, 'pool'], ['pool', 6, 9, 'pool'], ['link', 7, 9, 'link']])
    expect(w.emitted('changed')).toEqual([[{ draft: { ...draft, revision_no: 8 } }]])
    expect(w.get(at('period-records-funding-done-link')).text()).toBe('Změny vazeb v konceptu: 1')
  })

  it('stops at a failed pool, says so and does not touch the links', async () => {
    funding.plan.mockResolvedValue(step({ counts: { new: 1 }, changes: 1 }))
    funding.write.mockRejectedValue({ response: { status: 409, data: { error: { code: 'nonprofit_tax_period_records_changed' } } } })
    const w = panel()
    await w.get(at('period-records-save')).trigger('click')
    await flushPromises()
    await w.get(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(funding.write).toHaveBeenCalledTimes(1)
    expect(w.find(at('period-records-stopped')).exists()).toBe(true)
    expect(w.emitted('failed')).toHaveLength(1)
  })

  it('a write that did less than the plan promised is reported', async () => {
    funding.plan.mockImplementation((_s, _p, _d, kind: string) => Promise.resolve(kind === 'pool' ? step({ counts: { new: 2 }, changes: 2 }) : step()))
    funding.write.mockResolvedValue(step({ counts: { new: 1, refused: 1 }, done: 1, remaining: 0 }))
    const w = panel()
    await w.get(at('period-records-save')).trigger('click')
    await flushPromises()
    await w.get(at('period-records-run')).trigger('click')
    await flushPromises()
    expect(w.get(at('period-records-funding-refused')).text()).toContain('změnil: 1.')
    expect(toast.success).toHaveBeenCalledWith('Uložené fondy: 1')
    expect(w.emitted('stored')).toHaveLength(1)
  })

  it('a group saves decisions only and says which saved funding stops applying', async () => {
    records.plan.mockResolvedValue(decisions({ counts: { overwrite: 1 }, affected_funding: { pool: [POOL], link: [LINK] } }))
    const w = panel()
    await (w.vm as unknown as { open: (mode: string, scope: object) => Promise<void> }).open('save', { group: 'g' })
    await flushPromises()
    expect(funding.plan).not.toHaveBeenCalled()
    expect(w.find(at('period-records-affected-funding')).exists()).toBe(false)
    await w.get(at('period-records-replace')).setValue(true)
    expect(w.get(at('period-records-affected-funding')).text()).toContain('fondy (počet: 1) a vazby (počet: 1)')
  })

  it('overwriting recalculates the plan, because pools stand on the decisions it overwrites', async () => {
    funding.plan.mockImplementation((_s, _p, _d, kind: string, _m, body: { replace: boolean }) => Promise.resolve(step(kind === 'pool' ? { counts: { overwrite: 1 }, changes: body.replace ? 1 : 0 } : {})))
    const w = panel()
    await w.get(at('period-records-save')).trigger('click')
    await flushPromises()
    expect(w.get(at('period-records-run')).attributes('disabled')).toBeDefined()
    await w.get(at('period-records-replace')).setValue(true)
    await flushPromises()
    expect(funding.plan.mock.calls.at(-1)![5]).toEqual({ revision: 4, replace: true })
    expect(w.get(at('period-records-run')).attributes('disabled')).toBeUndefined()
  })

  it('a plan put together from two states of the period is not shown', async () => {
    funding.plan.mockResolvedValue(step({ head: 10 }))
    const w = panel()
    await w.get(at('period-records-save')).trigger('click')
    await flushPromises()
    expect(w.find(at('period-records-summary')).exists()).toBe(false)
    expect(w.get(at('period-records-error')).text()).toBe(cs.nonprofitTaxJ6.errors.nonprofit_tax_period_records_changed)
  })
})

describe('saved funding the draft does not use', () => {
  it('offers the remedy that fits the reason', () => {
    const actions = (over: Partial<PeriodFundingUnused>) => unusedActions(unused(over))
    expect(actions({})).toEqual(['apply', 'take', 'cancel'])
    expect(actions({ reason: 'outdated', saved: { ...savedLink, state: 'cancelled' } })).toEqual(['apply', 'take'])
    expect(actions({ reason: 'support', reasons: [{ source_id: 'line:7', reason: 'changed' }] })).toEqual(['save', 'cancel'])
    expect(actions({ reason: 'support', settles: true, reasons: [{ source_id: 'line:7', reason: 'not_applied' }] })).toEqual(['cancel'])
    expect(actions({ reasons: [{ source_id: 'line:7', reason: 'undecided' }] })).toEqual(['take', 'cancel'])
    expect(actions({ reason: 'support', reasons: [{ pool: POOL, reason: 'pool_missing' }] })).toEqual(['save', 'cancel'])
    expect(actions({ reason: 'other_posture' })).toEqual(['take', 'cancel'])
    const item = (name: string): PeriodFundingItem => ({ record_kind: 'link', record_key: LINK, class: name, conflicts: [], reasons: [], reason_count: 0, error: null, saved: savedLink })
    expect(planActions('save', item('absent'))).toEqual(['take', 'cancel'])
    expect(planActions('apply', item('confirm'))).toEqual(['take', 'cancel'])
    expect(planActions('apply', item('update'))).toEqual([])
  })

  it('taking over shows what changed since saving and only then writes', async () => {
    funding.missing.mockResolvedValue(missing([unused({ reasons: [{ source_id: 'line:7', reason: 'changed' }], reason_count: 1 })]))
    funding.takePlan.mockResolvedValue({ record: savedLink, changes: [{ source_id: 'line:7', reason: 'changed', saved_cents: 7000000, current_cents: 5000000 }], change_count: 1, entries, conflicts: [], replaces: true,
      cost: { saved: { deductible_cents: 7000000, released_cents: 0 }, current: { deductible_cents: 5000000, released_cents: 1000000 } }, revision: 4, head: 12 })
    funding.take.mockResolvedValue({ revision: 5, head: 12 })
    const w = list()
    await flushPromises()
    expect(w.get(at('period-funding-reasons')).text()).toBe('PF-7 · Syntetický nákup: řádek nebo rozhodnutí se od uložení změnilo')
    await w.get(at('period-funding-take')).trigger('click')
    await flushPromises()
    expect(text(w.get(at('period-funding-changes')).text())).toContain('70 000,00 Kč → 50 000,00 Kč')
    expect(text(w.get(at('period-funding-cost')).text())).toContain('dnes 10 000,00 Kč')
    expect(w.find(at('period-funding-take-replaces')).exists()).toBe(true)
    expect(funding.take).not.toHaveBeenCalled()
    await w.get(at('period-funding-run')).trigger('click')
    await flushPromises()
    expect(funding.take).toHaveBeenCalledWith(22, 7, 11, { revision: 4, record_id: 32, replace: true, expected_head: 12 })
    expect(w.emitted('changed')).toEqual([[{ draft: { ...draft, revision_no: 8 } }]])
    expect(w.emitted('busy')).toEqual([[true], [false]])
  })

  it('a single write that did nothing shows the reason instead of success', async () => {
    funding.missing.mockResolvedValue(missing([unused()]))
    funding.plan.mockResolvedValue(step({ counts: { write: 1 }, changes: 1 }))
    funding.write.mockResolvedValue(step({ counts: { confirm: 1 }, changes: 0, done: 0, remaining: 0, items: [{ record_key: LINK, class: 'confirm', reasons: [{ source_id: 'line:7', reason: 'vanished' }], reason_count: 1, conflicts: [], error: null, saved: savedLink }] }))
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-apply')).trigger('click')
    await flushPromises()
    await w.get(at('period-funding-run')).trigger('click')
    await flushPromises()
    expect(toast.success).not.toHaveBeenCalled()
    expect(w.get(at('period-funding-step')).text()).toContain('Nic se nezapsalo')
    expect(w.get(at('period-funding-step')).text()).toContain('řádek už v podkladech není')
    expect(w.find(at('period-funding-run')).exists()).toBe(false)
  })

  it('removing a cancelled record says so instead of claiming it is used', async () => {
    funding.missing.mockResolvedValue(missing([unused({ reason: 'outdated', saved: { ...savedLink, state: 'cancelled' } })]))
    funding.plan.mockResolvedValue(step({ counts: { removed: 1 }, changes: 1 }))
    funding.write.mockResolvedValue(step({ counts: { removed: 1 }, revision: 5, done: 1, remaining: 0 }))
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-apply')).trigger('click')
    await flushPromises()
    expect(w.get(at('period-funding-run')).text()).toBe('Odebrat z konceptu')
    await w.get(at('period-funding-run')).trigger('click')
    await flushPromises()
    expect(toast.success).toHaveBeenCalledWith('Zrušený záznam je z konceptu odebraný.')
  })

  it('cancelling says how many pools and links stop applying', async () => {
    funding.missing.mockResolvedValue(missing([unused({ record_kind: 'pool', record_key: POOL, saved: { ...savedPool, dependents: 3 } })]))
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-cancel')).trigger('click')
    expect(w.get(at('period-funding-cancel-links')).text()).toContain('stojí: 3')

    const decision = (id: number, link: string[]) => ({ ...base, id, record_kind: 'decision', record_key: 'line:' + id, state: 'active', payload: { title: 'cost', evidence: 'x' }, row: null, entry: null, funding: { pool: [POOL], link } })
    records.list.mockResolvedValue({ head: 9, next: null, rows: [decision(1, [LINK]), decision(2, [LINK, 'line:1|line:8'])] })
    const l = mount(J6PeriodRecordList, { props: { supplierId: 22, periodId: 7, draftId: 11, kinds: [], editable: true, reloadToken: 0 }, global: { plugins: [i18n], stubs } })
    await flushPromises()
    await l.findAll(at('period-record-cancel'))[1]!.trigger('click')
    expect(text(l.get(at('period-record-dependent-funding')).text())).toContain('fondy (počet: 1) a vazby (počet: 2)')
  })

  it('a write that failed halfway still hands over the new revision', async () => {
    funding.missing.mockResolvedValue(missing([unused()]))
    funding.plan.mockResolvedValue(step({ counts: { replace: 1 }, changes: 1 }))
    funding.write.mockResolvedValueOnce(step({ revision: 5, done: 0, remaining: 1 })).mockRejectedValueOnce(new Error('network'))
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-apply')).trigger('click')
    await flushPromises()
    await w.get(at('period-funding-run')).trigger('click')
    await flushPromises()
    expect(w.emitted('failed')).toHaveLength(1)
    expect(w.emitted('changed')).toEqual([[{ draft: { ...draft, revision_no: 8 } }]])
  })

  it('the keyboard follows the opened step and returns to its button', async () => {
    funding.missing.mockResolvedValue(missing([unused()]))
    const w = mount(J6PeriodFundingMissing, { attachTo: document.body, props: { supplierId: 22, periodId: 7, draft, editable: true, busy: false }, global: { plugins: [i18n], stubs } })
    await flushPromises()
    await w.get(at('period-funding-apply')).trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(w.get(at('period-funding-step')).element)
    await w.get(at('period-funding-close')).trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(w.get(at('period-funding-apply')).element)
    w.unmount()
  })

  it('the consent is true for records the draft still uses in an old form', () => {
    for (const messages of [cs, en]) {
      const { help, accept } = messages.nonprofitTaxPeriodRecords.funding.unused
      expect(help + accept).not.toMatch(/nepočítá|ignores/)
    }
  })

  it('a member held by another pool blocks taking over', async () => {
    funding.missing.mockResolvedValue(missing([unused({ record_kind: 'pool', record_key: POOL, saved: savedPool })]))
    funding.takePlan.mockResolvedValue({ record: savedPool, changes: [], change_count: 0, entries, conflicts: ['revenue|line:2'], replaces: false, revision: 4, head: 9 })
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-take')).trigger('click')
    await flushPromises()
    expect(w.get(at('period-funding-take-conflict')).text()).toContain('VR-1')
    expect(w.find(at('period-funding-run')).exists()).toBe(false)
  })

  it('cancelling needs a reason and the state the list came from', async () => {
    funding.missing.mockResolvedValue(missing([unused()]))
    records.cancel.mockResolvedValue({ head: 10 })
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-cancel')).trigger('click')
    await w.get(at('dialog-ok')).trigger('click')
    expect(records.cancel).not.toHaveBeenCalled()
    await w.get(at('period-record-note')).setValue('Syntetický důvod')
    await w.get(at('dialog-ok')).trigger('click')
    await flushPromises()
    expect(records.cancel).toHaveBeenCalledWith(22, 7, { ids: [32], note: 'Syntetický důvod', expected_head: 9 })
    expect(funding.missing).toHaveBeenCalledTimes(2)
  })
})

describe('funding panel and the list of the period', () => {
  it('shows how each pool relates to the period and saves one of them', async () => {
    j6.fundingPools.mockResolvedValue({ draft, after: null, rows: [
      { pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'a' }, record_hash: 'h' }, { pool_kind: 'expense', anchor: 'line:7', payload: { evidence: 'b' }, record_hash: 'h' }],
    period_states: { [POOL]: 'differs', 'expense|line:7': 'same' } })
    funding.plan.mockResolvedValue(step({ counts: { overwrite: 1 }, changes: 1, items: [{ record_kind: 'pool', record_key: POOL, class: 'overwrite', conflicts: [], reasons: [], reason_count: 0, error: null, saved: savedPool }] }))
    funding.write.mockResolvedValue(step({ done: 1, remaining: 0, head: 10 }))
    const w = pools()
    await flushPromises()
    expect(w.findAll(at('period-state')).map(state => state.text())).toEqual(['Liší se od uloženého', 'Uloženo k období'])
    expect(w.findAll(at('period-save'))).toHaveLength(1)
    await w.get(at('period-save')).trigger('click')
    await flushPromises()
    expect(text(w.get(at('period-funding-step')).text())).toContain('členů 2, zdroj 100 000,00 Kč, vratky a snížení -20 000,00 Kč, čistě 80 000,00 Kč')
    expect(w.get(at('period-funding-run')).text()).toBe('Přepsat uložené')
    await w.get(at('period-funding-run')).trigger('click')
    await flushPromises()
    expect(funding.write).toHaveBeenCalledWith(22, 7, 11, 'pool', 'save', { revision: 4, replace: true, key: POOL, expected_head: 9, check: 'f' })
    // Obsah konceptu se nezměnil, znovu se načte jen stav proti období.
    expect(w.emitted('changed')).toBeUndefined()
    expect([j6.fundingPools.mock.calls.length, funding.missing.mock.calls.length]).toEqual([2, 2])
  })

  it('a change of the period made elsewhere reloads the states without a new draft revision', async () => {
    j6.fundingPools.mockResolvedValue({ draft, after: null, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'a' }, record_hash: 'h' }], period_states: { [POOL]: 'none' } })
    const w = pools()
    await flushPromises()
    expect(w.get(at('period-state')).text()).toBe('Neuloženo k období')
    j6.fundingPools.mockResolvedValue({ draft, after: null, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'a' }, record_hash: 'h' }], period_states: { [POOL]: 'same' } })
    await w.setProps({ periodToken: 1 })
    await flushPromises()
    expect(w.get(at('period-state')).text()).toBe('Uloženo k období')
    expect(funding.missing).toHaveBeenCalledTimes(2)
  })

  it('a new revision with a changed period loads the first page once and closes the open step', async () => {
    const page = (after: string | null) => ({ draft, after, rows: [{ pool_kind: 'revenue', anchor: 'line:1', payload: { evidence: 'a' }, record_hash: 'h' }], period_states: { [POOL]: 'none' } })
    j6.fundingPools.mockResolvedValueOnce(page('dál')).mockResolvedValue(page(null))
    const w = pools()
    await flushPromises()
    await w.findAll('button').find(button => button.text() === cs.nonprofitTaxJ6.next)!.trigger('click')
    await flushPromises()
    await w.get(at('period-save')).trigger('click')
    await flushPromises()
    await w.setProps({ draft: { ...draft, revision_no: 5 }, periodToken: 1 })
    await flushPromises()
    expect(j6.fundingPools.mock.calls.map(call => call[3])).toEqual([null, 'dál', null])
    expect(w.find(at('period-funding-step')).exists()).toBe(false)
  })

  it('drops the old plan when the draft revision changes without changing the saved period', async () => {
    funding.missing.mockResolvedValue(missing([unused()]))
    funding.plan.mockResolvedValue(step({ counts: { write: 1 }, changes: 1 }))
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-apply')).trigger('click')
    await flushPromises()
    expect(w.find(at('period-funding-run')).exists()).toBe(true)
    await w.setProps({ draft: { ...draft, revision_no: 5 } })
    await flushPromises()
    expect(w.find(at('period-funding-step')).exists()).toBe(false)
    expect(w.find(at('period-funding-apply')).exists()).toBe(true)
  })

  it('closes an open step of the list when the period changes', async () => {
    funding.missing.mockResolvedValue(missing([unused()]))
    const w = list()
    await flushPromises()
    await w.get(at('period-funding-apply')).trigger('click')
    await flushPromises()
    expect(w.find(at('period-funding-step')).exists()).toBe(true)
    funding.missing.mockResolvedValue({ ...missing([unused()]), head: 10 })
    await w.setProps({ reloadToken: 1 })
    await flushPromises()
    expect(w.find(at('period-funding-step')).exists()).toBe(false)
  })

  it('says to use the decisions first when a record only waits for them', async () => {
    funding.missing.mockResolvedValue(missing([unused({ settles: true, reasons: [{ source_id: 'line:7', reason: 'undecided' }], reason_count: 1 }),
      unused({ reason: 'support', reasons: [{ pool: POOL, reason: 'pool_missing' }], reason_count: 1 })]))
    const w = list()
    await flushPromises()
    // Ručně změněnému fondu by použití vazbu odebralo: rada u ní být nesmí.
    expect(w.findAll(at('period-funding-hint'))).toHaveLength(1)
    expect(w.get(at('period-funding-hint')).text()).toContain('Nejdřív použijte uložená rozhodnutí')
    expect(w.find(at('period-funding-apply')).exists()).toBe(false)
  })

  it('lists saved pools with source, refunds and net amount and warns about links on cancelling', async () => {
    records.list.mockResolvedValue({ head: 9, next: null, rows: [{ ...savedPool, entries, dependents: 2 }] })
    const w = mount(J6PeriodRecordList, { props: { supplierId: 22, periodId: 7, draftId: 11, kinds: [], editable: true, reloadToken: 0 }, global: { plugins: [i18n], stubs } })
    await flushPromises()
    await w.get(at('period-record-view-pool')).trigger('click')
    await flushPromises()
    expect(records.list).toHaveBeenLastCalledWith(22, 7, { kind: 'pool' }, null)
    expect(text(w.get(at('period-record')).text())).toContain('Fond výnosů · DOT-1 · Syntetická dotace')
    expect(text(w.get(at('period-record')).text())).toContain('čistě 80 000,00 Kč')
    await w.get(at('period-record-cancel')).trigger('click')
    expect(w.get(at('period-record-dependent-links')).text()).toContain('2')
  })

  it('every class and reason the server can return has a text', () => {
    const own = cs.nonprofitTaxPeriodRecords.funding
    for (const mode of ['save', 'apply'] as const) {
      expect(Object.keys(own[mode].many).sort()).toEqual([...PERIOD_FUNDING_CLASSES[mode]].sort())
      expect(Object.keys(own[mode].one).sort()).toEqual([...PERIOD_FUNDING_CLASSES[mode]].sort())
    }
    expect(Object.keys(own.why).sort()).toEqual(['added', 'changed', 'differs', 'drawdowns_changed', 'not_anchor', 'not_applied', 'pool_cancelled', 'pool_missing', 'pool_unsaved', 'prior_missing', 'prior_unconfirmed', 'prior_unproven', 'prior_without_pool', 'supports_changed', 'undecided', 'unsaved', 'vanished'])
  })
})
