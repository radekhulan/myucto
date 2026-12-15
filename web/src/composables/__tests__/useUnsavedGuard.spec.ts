import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, reactive, ref } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { useUnsavedGuard, type UnsavedGuard } from '@/composables/useUnsavedGuard'
import { hasUnsavedChanges } from '@/workspace/unsavedChanges'

vi.mock('@/i18n', () => ({ i18n: { global: { t: (key: string) => key } } }))

afterEach(() => {
  document.body.innerHTML = ''
  vi.restoreAllMocks()
})

const dirtyFlag = ref(false)
const form = reactive({ name: '' })
const ready = ref(false)
let guard: UnsavedGuard | null = null

const FlagEditor = defineComponent({
  setup() {
    guard = useUnsavedGuard(dirtyFlag)
    return () => h('div', 'flag')
  },
})
const StateEditor = defineComponent({
  setup() {
    guard = useUnsavedGuard({ state: () => ({ ...form }), ready: () => ready.value })
    return () => h('input', { 'data-test': 'name' })
  },
})

async function setup(component: ReturnType<typeof defineComponent>) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/edit/:id', component },
      { path: '/list', component: { render: () => h('p', 'list') } },
    ],
  })
  await router.push('/edit/1')
  const wrapper = mount(defineComponent({ render: () => h(RouterView) }), { attachTo: document.body, global: { plugins: [router] } })
  await flushPromises()
  return { router, wrapper }
}

describe('useUnsavedGuard', () => {
  it('odchod z rozepsané stránky se zeptá; po odmítnutí zůstane, po souhlasu odejde', async () => {
    dirtyFlag.value = false
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { router, wrapper } = await setup(FlagEditor)

    await router.push('/list')
    expect(confirm).not.toHaveBeenCalled()
    await router.push('/edit/1')
    dirtyFlag.value = true
    expect(hasUnsavedChanges()).toBe(true)

    await router.push('/list')
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(router.currentRoute.value.path).toBe('/edit/1')

    confirm.mockReturnValue(true)
    await router.push('/list')
    expect(router.currentRoute.value.path).toBe('/list')
    expect(hasUnsavedChanges()).toBe(false)
    wrapper.unmount()
  })

  it('změna dotazu téže stránky se neptá, jiný záznam ano', async () => {
    dirtyFlag.value = true
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const { router, wrapper } = await setup(FlagEditor)
    await router.push('/edit/1?tab=items')
    expect(confirm).not.toHaveBeenCalled()
    expect(router.currentRoute.value.fullPath).toBe('/edit/1?tab=items')
    await router.push('/edit/2')
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(router.currentRoute.value.path).toBe('/edit/1')
    wrapper.unmount()
    dirtyFlag.value = false
  })

  it('beforeunload zastaví zavření karty jen s neuloženými změnami', async () => {
    dirtyFlag.value = false
    const { wrapper } = await setup(FlagEditor)
    const clean = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(clean)
    expect(clean.defaultPrevented).toBe(false)
    dirtyFlag.value = true
    const dirty = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(dirty)
    expect(dirty.defaultPrevented).toBe(true)
    wrapper.unmount()
    dirtyFlag.value = false
  })

  it('stav formuláře: výchozí podoba až při první interakci hotového formuláře, markSaved ji obnoví', async () => {
    form.name = ''
    ready.value = false
    const { wrapper } = await setup(StateEditor)
    form.name = 'výchozí z načtení'
    ready.value = true
    expect(guard!.isDirty()).toBe(false)

    const input = document.querySelector('[data-test="name"]')!
    input.dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
    expect(guard!.isDirty()).toBe(false)
    form.name = 'upraveno uživatelem'
    expect(guard!.isDirty()).toBe(true)
    expect(hasUnsavedChanges()).toBe(true)

    guard!.markSaved()
    expect(guard!.isDirty()).toBe(false)
    form.name = 'odpověď serveru'
    expect(guard!.isDirty()).toBe(false)

    guard!.allowLeave()
    expect(hasUnsavedChanges()).toBe(false)
    wrapper.unmount()
  })
})
