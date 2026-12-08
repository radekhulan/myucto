import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, ref, type Ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useSessionAwarePolling } from '../useSessionAwarePolling'
import { windowContextKey, type WindowContext } from '@/workspace/windowContext'
import { setWindowVisible } from '@/workspace/windowActivity'

vi.mock('@/stores/sessionSecurity', () => ({ useSessionSecurityStore: () => ({ privacyCurtain: false }) }))

function mountPolling(task: () => Promise<void>, state: { active: Ref<boolean>, visible: Ref<boolean> }) {
  const Poller = defineComponent({
    setup() {
      useSessionAwarePolling(async () => { await task() }, 10_000)
      return () => h('div')
    },
  })
  const context = {
    paneId: computed(() => null), active: computed(() => state.active.value), visible: computed(() => state.visible.value),
    root: document.body, portal: document.body,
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
    setWindowVisible(true)
  })

  it('viditelné neaktivní okno v sousedním panelu dál polluje', async () => {
    const task = vi.fn().mockResolvedValue(undefined)
    const wrapper = mountPolling(task, { active: ref(false), visible: ref(true) })
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(10_000)
    expect(task).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('skryté okno nepolluje a po zobrazení se jednou obnoví', async () => {
    const task = vi.fn().mockResolvedValue(undefined)
    const visible = ref(false)
    const wrapper = mountPolling(task, { active: ref(false), visible })
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(task).not.toHaveBeenCalled()

    visible.value = true
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(10_000)
    expect(task).toHaveBeenCalledTimes(2)

    visible.value = false
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(task).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('okno v iframe řídí viditelnost zpráva shellu', async () => {
    const task = vi.fn().mockResolvedValue(undefined)
    const wrapper = mountPolling(task, { active: ref(true), visible: ref(true) })
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(1)

    setWindowVisible(false)
    await flushPromises()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(task).toHaveBeenCalledTimes(1)

    setWindowVisible(true)
    await flushPromises()
    expect(task).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })
})
