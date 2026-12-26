import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { useJ6GroupRedo } from '../useJ6GroupRedo'

const mocks = vi.hoisted(() => ({ sourceGroupRows: vi.fn(), patchDecisions: vi.fn(), plan: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: mocks }))

function host(period: { id: number } = { id: 7 }) {
  let redo!: ReturnType<typeof useJ6GroupRedo>
  mount(defineComponent({ setup() {
    redo = useJ6GroupRedo({ supplierId: () => 22, periodId: () => period.id, draftId: () => 11 })
    return () => h('div')
  } }))
  return redo
}
const ids = Array.from({ length: 501 }, (_, id) => `line:${id}`)
beforeEach(() => { vi.resetAllMocks() })

describe('useJ6GroupRedo', () => {
  it('collects every page and counts decisions not saved for the period, a saved but refused one is not among them', async () => {
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, after: 'x', rows: [{ source_id: 'line:1', decision_hash: 'a', exception: null }, { source_id: 'line:2', decision_hash: null, exception: null }] })
      .mockResolvedValueOnce({ revision: 4, after: null, rows: [{ source_id: 'line:3', decision_hash: 'c', exception: null }] })
    mocks.plan.mockResolvedValueOnce({ counts: { new: 1, undecided: 1, refused: 2 }, items: [{ same: true }, {}], next: 500, head: 9 }).mockResolvedValueOnce({ counts: { overwrite: 1, same: 1 }, items: [{}], next: null, head: 9 })
    expect(await host().prepare('g', 4)).toEqual({ group: 'g', revision: 4, ids: ['line:1', 'line:3'], unsaved: 3 })
    expect(mocks.sourceGroupRows.mock.calls.map(call => call.slice(3))).toEqual([['g', false, null], ['g', false, 'x']])
  })

  it('decided exceptions stay in the draft and do not count as lost', async () => {
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, after: null, rows: [{ source_id: 'line:1', decision_hash: 'a', exception: null }, { source_id: 'line:2', decision_hash: 'b', exception: 'issue' }] })
    mocks.plan.mockResolvedValueOnce({ counts: { new: 2, link: 3 }, items: [], next: null, head: 9 }).mockResolvedValueOnce({ counts: { new: 1 }, items: [], next: null, head: 9 })
    expect(await host().prepare('g', 4)).toEqual({ group: 'g', revision: 4, ids: ['line:1'], unsaved: 1 })
    expect(mocks.plan.mock.calls.map(call => call[4])).toEqual([{ group: 'g', revision: 4, replace: false }, { source_ids: ['line:2'], revision: 4, replace: false, expected_head: 9 }])
  })

  it('a manual draft without a documented identity has nothing saved, other errors stop', async () => {
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, after: null, rows: [{ source_id: 'line:1', decision_hash: 'a', exception: null }] })
    const refused = (code: string) => ({ response: { data: { error: { code, message: 'Syntetická chyba' } } } })
    mocks.plan.mockRejectedValueOnce(refused('nonprofit_tax_period_records_posture')).mockRejectedValueOnce(refused('nonprofit_tax_period_locked'))
    expect(await host().prepare('g', 4)).toEqual({ group: 'g', revision: 4, ids: ['line:1'], unsaved: 1 })
    await expect(host().prepare('g', 4)).rejects.toEqual(refused('nonprofit_tax_period_locked'))
  })

  it('refuses a draft changed meanwhile', async () => {
    mocks.sourceGroupRows.mockResolvedValue({ revision: 5, after: null, rows: [] })
    await expect(host().prepare('g', 4)).rejects.toThrow('groupRevisionChanged')
  })

  it('deletes in batches with a chained revision and keeps what a failure left', async () => {
    mocks.patchDecisions.mockResolvedValueOnce({ draft: { revision_no: 5 } }).mockRejectedValueOnce(new Error('conflict'))
    const out = await host().run({ group: 'g', revision: 4, ids, unsaved: 0 })
    expect(mocks.patchDecisions.mock.calls.map(call => [call[3].expected_revision, call[3].deletes.length])).toEqual([[4, 500], [5, 1]])
    expect(out).toMatchObject({ envelope: { draft: { revision_no: 5 } }, deleted: 500, left: false })
    expect((out.failure as Error).message).toBe('conflict')
  })

  it('stops between batches when the period changes', async () => {
    const period = { id: 7 }
    mocks.patchDecisions.mockImplementationOnce(() => { period.id = 8; return Promise.resolve({ draft: { revision_no: 5 } }) })
    expect(await host(period).run({ group: 'g', revision: 4, ids, unsaved: 0 })).toMatchObject({ deleted: 500, left: true, failure: null })
    expect(mocks.patchDecisions).toHaveBeenCalledTimes(1)
  })
})
