import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { defineComponent, h, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import Drawer from '@/components/ui/Drawer.vue'
import ConfirmDialogHost from '@/components/ui/ConfirmDialogHost.vue'
import { hasUnsavedChanges } from '@/workspace/unsavedChanges'

vi.mock('@/i18n', () => ({ i18n: { global: { t: (key: string) => key } } }))

afterEach(() => { document.body.innerHTML = '' })

function host(component: typeof Modal | typeof Drawer, dirty = false) {
  const open = ref(true)
  const closed = vi.fn()
  const Host = defineComponent({
    setup() {
      return () => h('div', [
        open.value ? h(component, { title: 'Formulář', dirty, onClose: () => { closed(); open.value = false } }, () => h('input', { 'data-test': 'field' })) : null,
        h(ConfirmDialogHost),
      ])
    },
  })
  const wrapper = mount(Host, { attachTo: document.body, global: { plugins: [createPinia(), createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })] } })
  return { wrapper, open, closed }
}

function backdrop(): HTMLElement {
  const dialog = [...document.querySelectorAll<HTMLElement>('[aria-modal="true"]')][0]!
  return (dialog.matches('.fixed') ? dialog : dialog.closest<HTMLElement>('.fixed'))!
}

function press(down: EventTarget, up: EventTarget): void {
  down.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
  // Prohlížeč posílá click společnému předkovi prvků, kde tlačítko šlo dolů a nahoru.
  const target = down === up ? up : backdrop()
  up.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
  target.dispatchEvent(new MouseEvent('click', { bubbles: true }))
}

describe.each([['Modal', Modal], ['Drawer', Drawer]] as const)('%s: zavření podkladem a neuložené změny', (_name, component) => {
  it('tažení výběru z pole puštěné nad podkladem okno nezavře', async () => {
    const { closed, wrapper } = host(component)
    await flushPromises()
    press(document.querySelector('[data-test="field"]')!, backdrop())
    await flushPromises()
    expect(closed).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('klik, který začal i skončil na podkladu, okno zavře', async () => {
    const { closed, wrapper } = host(component)
    await flushPromises()
    press(backdrop(), backdrop())
    await flushPromises()
    expect(closed).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('s rozepsaným formulářem se Escape i podklad zeptají a po odmítnutí okno zůstane', async () => {
    const { closed, wrapper } = host(component, true)
    await flushPromises()
    expect(hasUnsavedChanges()).toBe(true)
    press(backdrop(), backdrop())
    await flushPromises()
    expect(document.querySelector('[data-test="confirm-message"]')?.textContent).toBe('common.unsaved.message')
    ;(document.querySelector('[data-test="confirm-cancel"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(closed).not.toHaveBeenCalled()

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
    await flushPromises()
    ;(document.querySelector('[data-test="confirm-ok"]') as HTMLButtonElement).click()
    await flushPromises()
    expect(closed).toHaveBeenCalledTimes(1)
    expect(hasUnsavedChanges()).toBe(false)
    wrapper.unmount()
  })
})
