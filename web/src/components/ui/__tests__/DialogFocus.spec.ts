import { afterEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { computed, defineComponent, h, provide, ref, type VNodeChild } from 'vue'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import Drawer from '@/components/ui/Drawer.vue'
import Modal from '@/components/ui/Modal.vue'
import { windowContextKey } from '@/workspace/windowContext'

afterEach(() => { document.body.innerHTML = '' })

const q = (name: string) => document.querySelector<HTMLElement>(`[data-test="${name}"]`)!
const button = (name: string, props: Record<string, unknown> = {}) => h('button', { type: 'button', 'data-test': name, ...props }, name)
function tab(shiftKey = false): KeyboardEvent {
  const event = new KeyboardEvent('keydown', { key: 'Tab', shiftKey, bubbles: true, cancelable: true })
  ;(document.activeElement ?? document.body).dispatchEvent(event)
  return event
}
function open(render: () => VNodeChild, locale = 'cs') {
  return mount(defineComponent({ setup: () => render }), {
    attachTo: document.body,
    global: { plugins: [createPinia(), createI18n({ legacy: false, locale, messages: { cs, en } })] },
  })
}
/** Stránka s tlačítkem, které okno otevře, a tlačítkem pod oknem. */
function page(component: typeof Modal | typeof Drawer, body: () => VNodeChild) {
  const shown = ref(false)
  open(() => h('div', [
    button('opener', { onClick: () => { shown.value = true } }),
    button('behind'),
    shown.value ? h(component as typeof Modal, { title: 'Okno', onClose: () => { shown.value = false } }, { default: body }) : null,
  ]))
  return { shown, async click() { q('opener').focus(); q('opener').click(); await flushPromises() } }
}

describe.each([['Modal', Modal], ['Drawer', Drawer]] as const)('%s a fokus', (_name, component) => {
  it('po otevření přesune fokus do okna a Tab drží uvnitř', async () => {
    const { click } = page(component as typeof Modal, () => [button('first'), button('last')])
    await click()
    const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
    const cross = dialog.querySelector<HTMLElement>('button[aria-label="Zavřít"]')!
    expect(document.activeElement).toBe(dialog)

    expect(tab().defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(cross)
    // Mezi prvky uvnitř posouvá fokus prohlížeč sám.
    expect(tab().defaultPrevented).toBe(false)
    q('last').focus()
    tab()
    expect(document.activeElement).toBe(cross)
    tab(true)
    expect(document.activeElement).toBe(q('last'))
  })

  it('po zavření vrátí fokus na prvek, který okno otevřel', async () => {
    const { shown, click } = page(component as typeof Modal, () => button('first'))
    await click()
    q('first').focus()
    shown.value = false
    await flushPromises()
    expect(document.activeElement).toBe(q('opener'))
  })

  it('křížek má popisek v jazyce aplikace', () => {
    const w = open(() => h(component as typeof Modal, { title: 'Window' }, () => 'text'), 'en')
    expect(document.querySelector('[role="dialog"] button')!.getAttribute('aria-label')).toBe('Close')
    w.unmount()
    open(() => h(component as typeof Modal, { title: 'Okno' }, () => 'text'))
    expect(document.querySelector('[role="dialog"] button')!.getAttribute('aria-label')).toBe('Zavřít')
  })
})

describe('Fokus okna nepřebíjí obsah ani okolí', () => {
  it('respektuje autofocus i fokus, který si obsah vzal sám', async () => {
    const auto = page(Modal, () => [button('first'), h('input', { 'data-test': 'wanted', autofocus: true })])
    await auto.click()
    expect(document.activeElement).toBe(q('wanted'))
    auto.shown.value = false
    await flushPromises()
    document.body.innerHTML = ''

    const Own = defineComponent({ mounted() { (this.$el as HTMLElement).focus() }, render: () => h('input', { 'data-test': 'own' }) })
    const own = page(Modal, () => [button('first'), h(Own)])
    await own.click()
    expect(document.activeElement).toBe(q('own'))
  })

  it('vnořené okno drží Tab samo a po zavření vrátí fokus do rodiče', async () => {
    const inner = ref(false)
    const { click } = page(Modal, () => [
      button('open-inner', { onClick: () => { inner.value = true } }),
      inner.value ? h(Modal, { title: 'Vnitřní', onClose: () => { inner.value = false } }, () => button('inner-last')) : null,
    ])
    await click()
    q('open-inner').focus()
    q('open-inner').click()
    await flushPromises()
    q('inner-last').focus()
    tab()
    const innerDialog = q('inner-last').closest('[role="dialog"]')!
    expect(innerDialog.contains(document.activeElement)).toBe(true)

    inner.value = false
    await flushPromises()
    expect(document.activeElement).toBe(q('open-inner'))
  })

  it('fokus mimo okno (vedlejší náhled dokladu) Tab nepřetáhne', async () => {
    const { click } = page(Modal, () => button('first'))
    await click()
    q('behind').focus()
    expect(tab().defaultPrevented).toBe(false)
    expect(document.activeElement).toBe(q('behind'))
  })

  it('do výběru, který okno otevřel, se fokus nevrací, aby se znovu nerozbalil', async () => {
    const shown = ref(false)
    open(() => h('div', [
      h('input', { 'data-test': 'combo', role: 'combobox' }),
      shown.value ? h(Modal, { title: 'Nový záznam' }, () => button('first')) : null,
    ]))
    q('combo').focus()
    shown.value = true
    await flushPromises()
    shown.value = false
    await flushPromises()
    expect(document.activeElement).not.toBe(q('combo'))
  })

  it('okno v neaktivním panelu si fokus nevezme', async () => {
    const outside = document.createElement('input')
    document.body.appendChild(outside)
    outside.focus()
    const Pane = defineComponent({
      setup() {
        provide(windowContextKey, { paneId: computed(() => 'pane-1'), active: computed(() => false), root: document.body, portal: document.body } as never)
        return () => h(Modal, { title: 'Odložené' }, () => button('first'))
      },
    })
    open(() => h(Pane))
    await flushPromises()
    expect(document.activeElement).toBe(outside)
  })
})
