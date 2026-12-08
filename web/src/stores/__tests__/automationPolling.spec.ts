import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { setWindowVisible } from '@/workspace/windowActivity'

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
    setWindowVisible(true)
  })

  it('okno ve skryté záložce počítadla nenačítá, zmeškanou obnovu dožene jednou po zobrazení', async () => {
    const { useAutomationStore } = await import('../automation')
    useAutomationStore().startPolling()
    expect(counts).toHaveBeenCalledTimes(1)

    setWindowVisible(false)
    await vi.advanceTimersByTimeAsync(3 * 300_000)
    expect(counts).toHaveBeenCalledTimes(1)

    setWindowVisible(true)
    await nextTick()
    expect(counts).toHaveBeenCalledTimes(2)
    setWindowVisible(false)
    await nextTick()
    setWindowVisible(true)
    await nextTick()
    expect(counts).toHaveBeenCalledTimes(2)
  })
})
