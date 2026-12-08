import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useSessionAwarePolling } from '../useSessionAwarePolling'
import { windowContextKey, type WindowContext } from '@/workspace/windowContext'
import { setWindowActive } from '@/workspace/windowActivity'

vi.mock('@/stores/sessionSecurity', () => ({ useSessionSecurityStore: () => ({ privacyCurtain: false }) }))

function mountPolling(task: () => Promise<void>, active: { value: boolean }) {
  const Poller = defineComponent({
    setup() {
      useSessionAwarePolling(async () => { await task() }, 10_000)
      return () => h('div')
    },
  })
  const context = {
    paneId: computed(() => null), active: computed(() => active.value), root: document.body, portal: document.body,
  } as WindowContext
  return mount(Poller, { global: { provide: { [windowContextKey as symbol]: context } } })
}

describe('polling v okně pracovní plochy', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
  })
  afterEach(() => {
    vi.useRealTimers()
    setWindowActive(true)
  })

  it('neaktivní okno nepolluje a po aktivaci se jednou obnoví', async () => {
    const task = vi.fn().mockResolvedValue(undefined)
    const active = ref(false)
    const wrapper = mountPolling(task, active)
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(task).not.toHaveBeenCalled()

    active.value = true
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(10_000)
    expect(task).toHaveBeenCalledTimes(2)

    active.value = false
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(task).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('okno v iframe řídí aktivitu zpráva shellu', async () => {
    const task = vi.fn().mockResolvedValue(undefined)
    const wrapper = mountPolling(task, ref(true))
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(1)

    setWindowActive(false)
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(task).toHaveBeenCalledTimes(1)

    setWindowActive(true)
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })
})
