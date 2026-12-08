import { beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('../client', () => ({ api: { get: m.get } }))
vi.mock('@/workspace/supplierContext', () => ({ requestSupplierId: () => '1' }))
import { bankApi, MATCH_SUGGESTIONS_BATCH_LIMIT } from '../bank'

describe('bankApi.matchSuggestionsBatch', () => {
  beforeEach(() => { m.get.mockReset() })

  it('sends one request for all statements and shares a concurrent identical request', async () => {
    let resolve!: (value: unknown) => void
    m.get.mockReturnValueOnce(new Promise(done => { resolve = done }))
    const first = bankApi.matchSuggestionsBatch([3, 1, 2, 3])
    const second = bankApi.matchSuggestionsBatch([2, 3, 1])
    expect(m.get).toHaveBeenCalledTimes(1)
    expect(m.get).toHaveBeenCalledWith('/bank-match-suggestions', { params: { statement_ids: '1,2,3' } })
    resolve({ data: { suggestions: [{ id: 5 }] } })
    expect(await first).toEqual({ suggestions: [{ id: 5 }] })
    expect(await second).toEqual({ suggestions: [{ id: 5 }] })

    m.get.mockResolvedValueOnce({ data: { suggestions: [] } })
    await bankApi.matchSuggestionsBatch([1, 2, 3])
    expect(m.get).toHaveBeenCalledTimes(2)
  })

  it('splits large selections by the server limit and skips empty input', async () => {
    m.get.mockResolvedValue({ data: { suggestions: [] } })
    expect(await bankApi.matchSuggestionsBatch([])).toEqual({ suggestions: [] })
    expect(m.get).not.toHaveBeenCalled()
    await bankApi.matchSuggestionsBatch(Array.from({ length: MATCH_SUGGESTIONS_BATCH_LIMIT + 1 }, (_, i) => i + 1))
    expect(m.get).toHaveBeenCalledTimes(2)
  })
})
