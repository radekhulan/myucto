import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { invalidatedByPlan, offersReplace, writesSomething, writtenCount } from '../j6PeriodRecords'
import { PERIOD_RECORD_ITEM_LIMIT, useJ6PeriodRecords, type PeriodRecordPlan } from '../useJ6PeriodRecords'

const mocks = vi.hoisted(() => ({ plan: vi.fn(), write: vi.fn() }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: mocks }))
vi.mock('@/api/nonprofitTaxPeriodFunding', () => ({ nonprofitTaxPeriodFundingApi: { plan: () => Promise.resolve({ counts: {}, items: [], entries: [], item_count: 0, changes: 0, replaceable: 0, revision: 4, head: 9, check: 'f' }) } }))

type Records = ReturnType<typeof useJ6PeriodRecords>
function host(period: { id: number } = { id: 7 }) {
  let records!: Records
  const wrapper = mount(defineComponent({ setup() {
    records = useJ6PeriodRecords({ supplierId: () => 22, periodId: () => period.id, draftId: () => 11 })
    return () => h('div')
  } }))
  return { wrapper, records }
}
const step = (over: Record<string, unknown> = {}) => ({ counts: {}, items: [], activities: [], changes: 0, next: null, revision: 4, head: 9, posture: 'rules:non_vpp', check: null, invalidated: null, ...over })
const activity = (kind: string, name: string) => ({ activity_kind_id: kind, class: name, saved: null })
const planOf = (over: Partial<PeriodRecordPlan>): PeriodRecordPlan => ({ mode: 'save', scope: {}, replace: false, counts: {}, items: [], itemTotals: {}, replaceable: 0, activities: [], changes: 0, revision: 4, head: 9, check: 'c', invalidated: [], funding: [], affected: { pool: 0, link: 0 }, ...over })

beforeEach(() => { vi.resetAllMocks() })

describe('useJ6PeriodRecords', () => {
  it('many informative lines do not push out the lines to resolve', async () => {
    const items = (count: number, name: string) => Array.from({ length: count }, (_, index) => ({ source_id: `${name}:${index}`, class: name }))
    mocks.plan
      .mockResolvedValueOnce(step({ counts: { new: PERIOD_RECORD_ITEM_LIMIT + 20 }, items: items(PERIOD_RECORD_ITEM_LIMIT + 20, 'new'), next: 500, check: 'token', invalidated: [] }))
      .mockResolvedValueOnce(step({ counts: { overwrite: 1 }, items: items(1, 'overwrite') }))
    const plan = await host().records.prepare('save', {}, 4)
    expect(plan!.items.filter(item => item.class === 'overwrite')).toHaveLength(1)
    expect([plan!.items.length, plan!.itemTotals]).toEqual([PERIOD_RECORD_ITEM_LIMIT + 1, { new: PERIOD_RECORD_ITEM_LIMIT + 20, overwrite: 1 }])
  })

  it('walks the plan on one period state and sums the steps', async () => {
    mocks.plan
      .mockResolvedValueOnce(step({ counts: { new: 2 }, activities: [activity('5', 'new')], next: 500, check: 'token', invalidated: [{ activity_kind_id: '5', decisions: 3, pending: true }] }))
      .mockResolvedValueOnce(step({ counts: { new: 1, same: 4 }, activities: [activity('5', 'new'), activity('6', 'overwrite')] }))
    const { records } = host()
    const plan = await records.prepare('save', { group: 'g' }, 4)
    expect(mocks.plan.mock.calls.map(call => call[4])).toEqual([
      { group: 'g', revision: 4, replace: false },
      { group: 'g', revision: 4, replace: false, after: 500, expected_head: 9 },
    ])
    expect(plan).toMatchObject({ counts: { new: 3, same: 4 }, head: 9, check: 'token', invalidated: [{ activity_kind_id: '5', decisions: 3, pending: true }] })
    expect(plan!.activities.map(item => item.activity_kind_id)).toEqual(['5', '6'])
    expect([records.phase.value, records.done.value]).toEqual(['planned', 7])
  })

  it('continues after row zero', async () => {
    mocks.plan.mockResolvedValueOnce(step({ next: 0, check: 'token' })).mockResolvedValueOnce(step())
    await host().records.prepare('apply', {}, 4)
    expect(mocks.plan.mock.calls[1]![4]).toMatchObject({ after: 0, expected_head: 9 })
  })

  it('chains the draft revision and the period state through the writes', async () => {
    mocks.plan.mockResolvedValueOnce(step({ counts: { write: 3 }, check: 'token' }))
    mocks.write
      .mockResolvedValueOnce(step({ counts: { write: 2 }, next: 500, revision: 5, head: 10 }))
      .mockResolvedValueOnce(step({ counts: { write: 1 }, revision: 6, head: 11 }))
    const { records } = host()
    await records.prepare('apply', {}, 4)
    const run = await records.run(true)
    expect(mocks.write.mock.calls.map(call => call[4])).toEqual([
      { revision: 4, replace: true, expected_head: 9, check: 'token' },
      { revision: 5, replace: true, expected_head: 10, check: 'token', after: 500 },
    ])
    expect(run).toMatchObject({ complete: true, revision: 6, steps: 2, counts: { write: 3 } })
    expect(records.phase.value).toBe('done')
  })

  it('keeps the written part when a write fails', async () => {
    mocks.plan.mockResolvedValueOnce(step({ counts: { write: 3 }, check: 'token' }))
    mocks.write.mockResolvedValueOnce(step({ counts: { write: 2 }, next: 500, revision: 5 })).mockRejectedValueOnce(new Error('conflict'))
    const { records } = host()
    await records.prepare('apply', {}, 4)
    expect(await records.run(false)).toMatchObject({ complete: false, revision: 5, steps: 1, counts: { write: 2 } })
    expect([records.phase.value, records.plan.value, (records.failure.value as Error).message]).toEqual(['stopped', null, 'conflict'])
    expect(await records.run(false)).toBeNull()
  })

  it('stops between steps when the period changes', async () => {
    const period = { id: 7 }
    mocks.plan.mockResolvedValueOnce(step({ check: 'token' }))
    mocks.write.mockImplementationOnce(() => { period.id = 8; return Promise.resolve(step({ next: 500 })) })
    const { records } = host(period)
    await records.prepare('apply', {}, 4)
    expect(await records.run(false)).toMatchObject({ left: true, complete: false, failure: null })
    expect(mocks.write).toHaveBeenCalledTimes(1)
  })

  it('returns the written part and the reason when a write fails after leaving', async () => {
    const period = { id: 7 }
    const failure = new Error('conflict')
    mocks.plan.mockResolvedValueOnce(step({ check: 'token' }))
    mocks.write.mockResolvedValueOnce(step({ counts: { write: 2 }, next: 500, revision: 5 }))
      .mockImplementationOnce(() => { period.id = 8; return Promise.reject(failure) })
    const { records } = host(period)
    await records.prepare('apply', {}, 4)
    expect(await records.run(false)).toMatchObject({ left: true, complete: false, counts: { write: 2 }, failure })
    expect(records.failure.value).toBeNull()
  })

  it('keeps the shown plan while the same scope is computed again, drops it for another', async () => {
    mocks.plan.mockResolvedValueOnce(step({ check: 'token' })).mockReturnValue(new Promise(() => {}))
    const { records } = host()
    const plan = await records.prepare('apply', { group: 'g' }, 4)
    void records.prepare('apply', { group: 'g' }, 4, true)
    expect([records.phase.value, records.plan.value]).toEqual(['planning', plan])
    expect(await records.run(true)).toBeNull()
    void records.prepare('apply', {}, 4)
    expect(records.plan.value).toBeNull()
  })

  it('bounds the listed rows but not their number', async () => {
    const items = Array.from({ length: PERIOD_RECORD_ITEM_LIMIT + 20 }, (_, id) => ({ source_id: `line:${id}`, class: 'overwrite' }))
    mocks.plan.mockResolvedValueOnce(step({ items, next: 500, check: 'token' })).mockResolvedValueOnce(step({ items: items.slice(0, 5) }))
    const plan = await host().records.prepare('save', {}, 4)
    expect([plan!.items.length, plan!.itemTotals]).toEqual([PERIOD_RECORD_ITEM_LIMIT, { overwrite: PERIOD_RECORD_ITEM_LIMIT + 25 }])
  })
})

describe('plan rules', () => {
  it('reports invalidated decisions only for activities the run writes, or those already invalid', () => {
    const invalidated = [{ activity_kind_id: '5', decisions: 1, pending: true }, { activity_kind_id: '6', decisions: 2, pending: true }, { activity_kind_id: '7', decisions: 3, pending: false }]
    const plan = planOf({ invalidated, activities: [activity('5', 'overwrite'), activity('6', 'refused')] })
    expect([true, false].map(replace => invalidatedByPlan(plan, replace).map(item => item.activity_kind_id))).toEqual([['5', '7'], ['7']])
  })
  it('writes differing saved records only when explicitly asked to', () => {
    const plan = planOf({ counts: { overwrite: 2, same: 1 } })
    expect([offersReplace(plan), writesSomething(plan, false), writesSomething(plan, true)]).toEqual([true, false, true])
    expect(writesSomething(planOf({ counts: { same: 1, undecided: 3 } }), true)).toBe(false)
    expect([writtenCount('save', { new: 1, overwrite: 2 }, false), writtenCount('save', { new: 1, overwrite: 2 }, true), writtenCount('apply', { write: 1, update: 2, link: 4 }, false)]).toEqual([1, 3, 3])
  })
  it('linking an identical manual record is a write of its own', () => {
    const plans: Partial<PeriodRecordPlan>[] = [{ counts: { link: 1 } }, { counts: { link: 1, overwrite: 1 } }, { counts: { same: 1 }, activities: [activity('5', 'link')] }]
    for (const over of plans) expect(writesSomething(planOf(over), false)).toBe(true)
  })
  it('rows waiting for an overwritten activity are written only with the overwrite', () => {
    const plan = planOf({ counts: { new_with_activity: 2 }, activities: [activity('5', 'overwrite')] })
    expect([offersReplace(plan), writesSomething(plan, false), writesSomething(plan, true)]).toEqual([true, false, true])
    expect([writtenCount('save', { new_with_activity: 2 }, false), writtenCount('save', { new_with_activity: 2 }, true)]).toEqual([0, 2])
  })
  it('offers replacing manual decisions and removes adopted ones that no longer hold', () => {
    const manual = planOf({ mode: 'apply', counts: { manual: 1 }, replaceable: 1 })
    expect(offersReplace(planOf({ mode: 'apply', counts: { manual: 1 } }))).toBe(false)
    expect([offersReplace(manual), writesSomething(manual, false)]).toEqual([true, false])
    expect(writesSomething(planOf({ mode: 'apply', changes: 1, activities: [activity('5', 'removed')] }), false)).toBe(true)
    // Řádek k potvrzení, který v konceptu převzaté rozhodnutí nemá, nic nezapíše.
    expect(writesSomething(planOf({ mode: 'apply', counts: { confirm: 1, refused: 1 } }), false)).toBe(false)
  })
})
