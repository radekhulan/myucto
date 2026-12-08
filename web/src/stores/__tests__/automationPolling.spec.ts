import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { setWindowActive } from '@/workspace/windowActivity'

const counts = vi.hoisted(() => vi.fn())
vi.mock('@/api/automation', () => ({ automationApi: { counts } }))

describe('počítadla automatizace', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    counts.mockReset().mockResolvedValue({ pending: 1, needs_input: 0 })
  })
  afterEach(() => {
    vi.useRealTimers()
    setWindowActive(true)
  })

  it('neaktivní okno počítadla nenačítá, zmeškanou obnovu dožene jednou po aktivaci', async () => {
    const { useAutomationStore } = await import('../automation')
    useAutomationStore().startPolling()
    expect(counts).toHaveBeenCalledTimes(1)

    setWindowActive(false)
    await vi.advanceTimersByTimeAsync(3 * 300_000)
    expect(counts).toHaveBeenCalledTimes(1)

    setWindowActive(true)
    await nextTick()
    expect(counts).toHaveBeenCalledTimes(2)
    setWindowActive(false)
    await nextTick()
    setWindowActive(true)
    await nextTick()
    expect(counts).toHaveBeenCalledTimes(2)
  })
})
