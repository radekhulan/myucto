import { flushPromises } from '@vue/test-utils'
import { reactive } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useJ6SourceGroups } from '../useJ6SourceGroups'

const api = vi.hoisted(() => ({ sourceGroups: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: api }))

const group = (extra: Record<string, unknown> = {}) => ({ key: 'expense|41|main|77|subject', branch: 'expense', account_id: 41, activity: 'main', activity_kind_id: 77, tax_regime: 'subject',
  account_code: '501000', rows: 4, amount_cents: 0, decided: 1, writable: 3, exceptions: [], titles: [], cohorts: [], ...extra })
const page = (groups: unknown[], after: string | null = null, declared: unknown = []) => ({ revision: 1, groups, declared_cohorts: declared, after })
function store() {
  const context = reactive({ supplierId: 1, periodId: 7, draft: { id: 11, revision_no: 4 } as { id: number; revision_no: number } | null })
  return { context, groups: useJ6SourceGroups(() => context) }
}
beforeEach(() => { api.sourceGroups.mockReset() })

describe('useJ6SourceGroups', () => {
  it('reads the summary once per draft revision', async () => {
    api.sourceGroups.mockResolvedValue(page([group()], null, { 77: [] }))
    const { context, groups } = store()
    groups.ensureFirst(); groups.ensureFirst()
    await flushPromises()
    groups.ensureFirst(); groups.ensureAll()
    await flushPromises()
    expect(api.sourceGroups).toHaveBeenCalledTimes(1)
    expect(groups.totals.value).toEqual({ rows: 4, decided: 1, missingKinds: 0 })
    context.draft = { id: 11, revision_no: 5 }
    // Počty starší revize se nesmí ukázat, ani když se nová ještě nečetla.
    expect(groups.totals.value).toBeNull()
    groups.ensureFirst()
    await flushPromises()
    expect(api.sourceGroups).toHaveBeenCalledTimes(2)
  })

  it('reads the summary again when the card opens after the saved records of the period changed', async () => {
    api.sourceGroups.mockResolvedValueOnce(page([group({ title_suggested: 'gift' })])).mockResolvedValueOnce(page([group({ title_suggested: null })]))
    const { groups } = store()
    groups.ensureAll()
    await flushPromises()
    groups.expire()
    // Počty řádků se uložením k období nemění, box Postup je nečte znovu.
    groups.ensureFirst()
    expect(groups.totals.value).toMatchObject({ rows: 4, decided: 1 })
    expect(api.sourceGroups).toHaveBeenCalledTimes(1)
    groups.ensureAll()
    await flushPromises()
    expect([...groups.merged.value.groups.values()].map(item => item.title_suggested)).toEqual([null])
  })

  it('never shows totals of a partial summary and reads the rest from the cursor on request', async () => {
    api.sourceGroups.mockResolvedValueOnce(page([group()], 'next')).mockResolvedValueOnce(page([group({ rows: 6, decided: 6 })]))
    const { groups } = store()
    groups.ensureFirst()
    await flushPromises()
    expect(groups.totals.value).toBeNull()
    expect(groups.after.value).toBe('next')
    groups.ensureAll()
    await flushPromises()
    expect(api.sourceGroups.mock.calls.map(call => call[3])).toEqual([null, 'next'])
    expect(groups.totals.value).toMatchObject({ rows: 10, decided: 7 })
  })

  it('continues a running first part when the whole summary is requested meanwhile', async () => {
    api.sourceGroups.mockResolvedValueOnce(page([group()], 'next')).mockResolvedValueOnce(page([group()]))
    const { groups } = store()
    groups.ensureFirst(); groups.ensureAll()
    await flushPromises()
    expect(api.sourceGroups).toHaveBeenCalledTimes(2)
    expect(groups.totals.value).toMatchObject({ rows: 8 })
  })

  it('counts undocumented kinds only on revenues and expenses', async () => {
    api.sourceGroups.mockResolvedValue(page([group(), group({ key: 'revenue|60||78|', branch: 'revenue', activity_kind_id: 78 }), group({ key: 'expense:zero|50||79|', branch: 'expense:zero', activity_kind_id: 79 }),
      group({ key: 'receipt|91||80|', branch: 'receipt', activity_kind_id: 80 }), group({ key: 'expense|55|||', activity_kind_id: null })], null, { 77: ['members'] }))
    const { groups } = store()
    groups.ensureFirst()
    await flushPromises()
    expect(groups.totals.value?.missingKinds).toBe(2)
  })

  it('adjusts the count after a single decision without another read, the card then reads fresh groups', async () => {
    api.sourceGroups.mockResolvedValue(page([group()]))
    const { context, groups } = store()
    groups.ensureFirst()
    await flushPromises()
    for (const [change, revision, decided] of [[1, 5, 2], [0, 6, 2], [-1, 7, 1]] as [1 | 0 | -1, number, number][]) {
      const next = { id: 11, revision_no: revision }
      groups.decided(change, next)
      context.draft = next
      groups.ensureFirst()
      expect(groups.totals.value?.decided).toBe(decided)
    }
    expect(api.sourceGroups).toHaveBeenCalledTimes(1)
    // Revize s cizí změnou uprostřed: místní počet by lhal.
    groups.decided(1, { id: 11, revision_no: 9 })
    context.draft = { id: 11, revision_no: 9 }
    groups.ensureFirst()
    expect(api.sourceGroups).toHaveBeenCalledTimes(2)
    await flushPromises()
    groups.decided(1, { id: 11, revision_no: 10 })
    context.draft = { id: 11, revision_no: 10 }
    groups.ensureAll()
    expect(api.sourceGroups).toHaveBeenCalledTimes(3)
  })

  it('drops an answer of a revision that is no longer current and does not repeat a failure by itself', async () => {
    let release: (value: unknown) => void = () => undefined
    api.sourceGroups.mockReturnValueOnce(new Promise(resolve => { release = resolve })).mockRejectedValueOnce(new Error('conflict'))
    const { context, groups } = store()
    groups.ensureFirst()
    context.draft = { id: 11, revision_no: 5 }
    groups.ensureFirst()
    await flushPromises()
    release(page([group()]))
    await flushPromises()
    expect(groups.merged.value.groups.size).toBe(0)
    expect(groups.error.value).toBeInstanceOf(Error)
    expect(groups.totals.value).toBeNull()
    groups.ensureFirst()
    expect(api.sourceGroups).toHaveBeenCalledTimes(2)
  })

  it('postpones the read until a group write ends', async () => {
    api.sourceGroups.mockResolvedValue(page([group()]))
    const { groups } = store()
    groups.hold(true)
    void groups.reload(); void groups.reload()
    expect(api.sourceGroups).not.toHaveBeenCalled()
    groups.hold(false)
    expect(api.sourceGroups).toHaveBeenCalledTimes(1)
  })
})
