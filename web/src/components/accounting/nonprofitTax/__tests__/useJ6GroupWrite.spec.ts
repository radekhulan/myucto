import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { useJ6GroupWrite } from '../useJ6GroupWrite'

const mocks = vi.hoisted(() => ({ sourceGroupRows: vi.fn(), sourceGroupCheck: vi.fn(), patchDecisions: vi.fn() }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))

type Writer = ReturnType<typeof useJ6GroupWrite>
function host(period: { id: number } = { id: 7 }) {
  let writer!: Writer
  const wrapper = mount(defineComponent({
    setup() {
      writer = useJ6GroupWrite({ supplierId: () => 22, periodId: () => period.id, draftId: () => 11 })
      return () => h('div')
    },
  }))
  return { wrapper, writer }
}
const row = (id: number, exception: string | null = null) => ({ source_id: `line:${id}`, decision_hash: null, exception })
const decision = (id: string) => ({ source_id: id, payload: { title: 'cost', evidence: 'Synthetic', deductible_cents: -100 } })
/** Každý třetí řádek je záporný (storno). */
const amount = (id: string) => { const no = Number(id.slice(5)); return no % 3 === 0 ? -no : no }
/** Ověření vrátí rozhodnutí pro všechna poslaná id kromě odmítnutých. */
function checkAccepting(refuse: string[] = []) {
  mocks.sourceGroupCheck.mockImplementation((_s: number, _p: number, _d: number, body: { source_ids: string[] }) => Promise.resolve({
    revision: 4, checked: body.source_ids.length, refused: body.source_ids.filter(id => refuse.includes(id)).length,
    errors: body.source_ids.filter(id => refuse.includes(id)).map(id => ({ source_id: id, code: 'nonprofit_tax_facts_incomplete', field: 'title', message: 'Synthetic refusal' })),
    decisions: body.source_ids.filter(id => !refuse.includes(id)).map(decision),
    totals: { amount_cents: body.source_ids.filter(id => !refuse.includes(id)).reduce((sum, id) => sum + amount(id), 0),
      deductible_cents: body.source_ids.filter(id => !refuse.includes(id)).length * -100 },
  }))
}
const template = { group: 'expense|41|main|77|subject', template: { title: 'cost', evidence: 'Synthetic' }, deductible: 'full' as const, selected: null }

beforeEach(() => {
  vi.resetAllMocks()
  checkAccepting()
})

describe('useJ6GroupWrite', () => {
  it('checks every page of undecided rows, leaves exceptions out and keeps the server decisions per page', async () => {
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, rows: [row(1), row(2, 'finding'), row(3)], after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [row(4, 'finding')], after: 'c2' })
      .mockResolvedValueOnce({ revision: 4, rows: [row(5)], after: null })
    const { writer } = host()
    const result = await writer.check(template, 4)

    expect(mocks.sourceGroupRows.mock.calls.map(call => [call[3], call[4], call[5]])).toEqual([
      [template.group, true, null], [template.group, true, 'c1'], [template.group, true, 'c2']])
    // Stránka bez řádku k zápisu ověření nevolá; každá dávka = jedna stránka seznamu skupiny.
    expect(mocks.sourceGroupCheck.mock.calls.map(call => call[3])).toEqual([
      { revision: 4, group: template.group, template: template.template, deductible: 'full', source_ids: ['line:1', 'line:3'] },
      { revision: 4, group: template.group, template: template.template, deductible: 'full', source_ids: ['line:5'] },
    ])
    expect(result).toMatchObject({ revision: 4, writable: 3, refused: 0, exceptions: 2, unselected: 0 })
    expect(result!.batches.map(batch => batch.map(item => item.source_id))).toEqual([['line:1', 'line:3'], ['line:5']])
    expect(writer.phase.value).toBe('checked')
    expect(writer.done.value).toBe(3)
  })

  it('sums the rows to be written over all batches of a group with more than 500 rows, negative rows included', async () => {
    const ids = Array.from({ length: 620 }, (_, index) => index + 1)
    for (let page = 0; page < 7; page++) mocks.sourceGroupRows.mockResolvedValueOnce({ revision: 4, after: page < 6 ? 'c' + page : null,
      rows: ids.slice(page * 100, page * 100 + 100).map(id => row(id, id === 7 ? 'finding' : null)) })
    checkAccepting(['line:8'])
    const { writer } = host()
    const result = await writer.check({ ...template, excluded: new Set(['line:9']) } as never, 4)
    const written = ids.filter(id => ![7, 8, 9].includes(id))
    expect(mocks.sourceGroupCheck).toHaveBeenCalledTimes(7)
    expect(result!.totals).toEqual({ amount: written.reduce((sum, id) => sum + amount('line:' + id), 0), deductible: written.length * -100 })
  })

  it('checks only the selected rows and counts the unselected ones', async () => {
    mocks.sourceGroupRows.mockResolvedValueOnce({ revision: 4, rows: [row(1), row(2), row(3)], after: null })
    const { writer } = host()
    const result = await writer.check({ ...template, selected: new Set(['line:2']) }, 4)
    expect(mocks.sourceGroupCheck.mock.calls[0]![3].source_ids).toEqual(['line:2'])
    expect(result).toMatchObject({ writable: 1, unselected: 2 })
  })

  it('sums refusals over all pages, keeps at most 20 errors and refuses to write while any row is refused', async () => {
    const ids = Array.from({ length: 15 }, (_, index) => index + 1)
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, rows: ids.map(id => row(id)), after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [...ids.map(id => row(id + 100)), row(200)], after: null })
    checkAccepting([...ids, ...ids.map(id => id + 100)].map(id => `line:${id}`))
    const { writer } = host()
    const result = await writer.check(template, 4)
    expect(result).toMatchObject({ refused: 30, writable: 1 })
    expect(result!.errors).toHaveLength(20)
    expect(await writer.write()).toBeNull()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
  })

  it('stops the check when a page of the group comes from another draft revision', async () => {
    mocks.sourceGroupRows.mockResolvedValueOnce({ revision: 5, rows: [row(1)], after: null })
    const { writer } = host()
    expect(await writer.check(template, 4)).toBeNull()
    expect(mocks.sourceGroupCheck).not.toHaveBeenCalled()
    expect(writer.phase.value).toBe('stopped')
    expect((writer.failure.value as Error).message).toBe('nonprofitTaxJ6.groupRevisionChanged')
  })

  it('writes the checked decisions unchanged in batches with the revision chained from each response', async () => {
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, rows: [row(1), row(2)], after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [row(3)], after: null })
    mocks.patchDecisions
      .mockResolvedValueOnce({ draft: { id: 11, revision_no: 5 } })
      .mockResolvedValueOnce({ draft: { id: 11, revision_no: 6 } })
    const { writer } = host()
    const result = await writer.check(template, 4)
    const envelope = await writer.write()

    expect(mocks.patchDecisions.mock.calls.map(call => call[3])).toEqual([
      { expected_revision: 4, upserts: result!.batches[0], deletes: [] },
      { expected_revision: 5, upserts: result!.batches[1], deletes: [] },
    ])
    // Zapisuje se přesně to, co vrátilo ověření (tytéž objekty), nic se nepřepočítává.
    const checked = await mocks.sourceGroupCheck.mock.results[0]!.value
    expect(mocks.patchDecisions.mock.calls[0]![3].upserts[0]).toBe(checked.decisions[0])
    expect(envelope).toEqual({ draft: { id: 11, revision_no: 6 } })
    expect(writer.written.value).toBe(3)
    expect(writer.phase.value).toBe('done')
  })

  it('stops at a failed batch, reports what was written and returns the envelope of the last written batch', async () => {
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, rows: [row(1), row(2)], after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [row(3)], after: 'c2' })
      .mockResolvedValueOnce({ revision: 4, rows: [row(4)], after: null })
    const conflict = { response: { status: 409, data: { error: { code: 'nonprofit_tax_draft_changed' } } } }
    mocks.patchDecisions
      .mockResolvedValueOnce({ draft: { id: 11, revision_no: 5 } })
      .mockRejectedValueOnce(conflict)
    const { writer } = host()
    await writer.check(template, 4)
    const envelope = await writer.write()

    expect(mocks.patchDecisions).toHaveBeenCalledTimes(2)
    expect(envelope).toEqual({ draft: { id: 11, revision_no: 5 } })
    expect(writer.written.value).toBe(2)
    expect(writer.phase.value).toBe('stopped')
    expect(writer.failure.value).toBe(conflict)
  })

  it('stops between batches when cancelled', async () => {
    mocks.sourceGroupRows
      .mockResolvedValueOnce({ revision: 4, rows: [row(1)], after: 'c1' })
      .mockResolvedValueOnce({ revision: 4, rows: [row(2)], after: null })
    let release!: (value: unknown) => void
    mocks.patchDecisions.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const { writer } = host()
    await writer.check(template, 4)
    const running = writer.write()
    expect(writer.phase.value).toBe('writing')
    writer.cancel()
    release({ draft: { id: 11, revision_no: 5 } })
    const envelope = await running

    expect(mocks.patchDecisions).toHaveBeenCalledTimes(1)
    expect(envelope).toEqual({ draft: { id: 11, revision_no: 5 } })
    expect(writer.written.value).toBe(1)
    expect(writer.phase.value).toBe('stopped')
  })

  it('ends as done when cancelled during the last batch that was then written', async () => {
    mocks.sourceGroupRows.mockResolvedValueOnce({ revision: 4, rows: [row(1)], after: null })
    let release!: (value: unknown) => void
    mocks.patchDecisions.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const { writer } = host()
    await writer.check(template, 4)
    const running = writer.write()
    writer.cancel()
    release({ draft: { id: 11, revision_no: 5 } })
    await running
    expect([writer.written.value, writer.phase.value]).toEqual([1, 'done'])
  })

  it('ends the loop when the component unmounts during the check', async () => {
    let release!: (value: unknown) => void
    mocks.sourceGroupRows.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const { wrapper, writer } = host()
    const running = writer.check(template, 4)
    wrapper.unmount()
    release({ revision: 4, rows: [row(1)], after: 'c1' })
    expect(await running).toBeNull()
    await flushPromises()
    expect(mocks.sourceGroupCheck).not.toHaveBeenCalled()
    expect(mocks.sourceGroupRows).toHaveBeenCalledTimes(1)
  })

  it('stops at the next batch when the page moves to another period', async () => {
    const period = { id: 7 }
    mocks.sourceGroupRows.mockResolvedValueOnce({ revision: 4, rows: [row(1)], after: 'c1' }).mockResolvedValueOnce({ revision: 4, rows: [row(2)], after: null })
    const { writer } = host(period)
    await writer.check(template, 4)
    mocks.patchDecisions.mockImplementation(() => { period.id = 8; return Promise.resolve({ draft: { id: 11, revision_no: 5 } }) })
    await writer.write()
    expect(mocks.patchDecisions.mock.calls.map(call => call[1])).toEqual([7])
    expect(writer.phase.value).toBe('stopped')
    expect(writer.written.value).toBe(1)
  })

  it('gives up the check of the period the page has left', async () => {
    const period = { id: 7 }
    mocks.sourceGroupRows.mockImplementation(() => { period.id = 8; return Promise.resolve({ revision: 4, rows: [row(1)], after: null }) })
    const { writer } = host(period)
    expect(await writer.check(template, 4)).toBeNull()
    expect(mocks.sourceGroupCheck).not.toHaveBeenCalled()
    expect(writer.phase.value).toBe('idle')
  })
})
