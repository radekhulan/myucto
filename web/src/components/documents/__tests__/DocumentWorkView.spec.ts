import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import { RouterLink, RouterView, createMemoryHistory, createRouter, useRoute } from 'vue-router'
import type { TablePrefs } from '@/api/preferences'
import { useDocumentWorkEditor } from '@/composables/useDocumentWorkEditor'
import DocumentWorkView from '../DocumentWorkView.vue'
import DocumentWorkMenu from '../DocumentWorkMenu.vue'
import type { DocumentWorkMode } from '@/composables/documentAppearancePreferences'
import type { DocumentWorkRow } from '../documentWorkRows'
import { useTablePrefs, type TablePrefsCtrl } from '@/composables/useTablePrefs'
import { useDocumentWorkColumns } from '@/composables/useDocumentWorkColumns'

const m = vi.hoisted(() => ({ saved: vi.fn() }))
const preferences = ref<Record<string, TablePrefs>>({})
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: async () => undefined,
    getPagePrefs: (page: string) => computed(() => preferences.value[page] ?? {}),
    patchPagePrefs: (page: string, patch: TablePrefs) => {
      preferences.value = { ...preferences.value, [page]: { ...preferences.value[page], ...patch } }
    },
  }
})
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/router', () => ({ applyAuthorizationMeta: () => undefined, authorizationGuard: async () => true }))
vi.mock('@/router/createPaneRouter', () => ({
  createPaneRouter: ({ guard }: { guard: Parameters<ReturnType<typeof createRouter>['beforeEach']>[0] }) => {
    const router = createRouter({ history: createMemoryHistory(), routes: [
      { path: '/records/new', name: 'work-new', component: Editor },
      { path: '/records/:id/edit', name: 'work-edit', component: Editor },
      { path: '/records', name: 'work-list', component: defineComponent(() => () => null) },
    ] })
    router.beforeEach(guard)
    return router
  },
}))

const Editor = defineComponent(() => {
  const route = useRoute()
  const initialId = Number(route.params.id) || 0
  const value = ref(initialId > 0 ? `Doklad ${initialId}` : '')
  const busy = ref(false)
  const editor = useDocumentWorkEditor({
    ready: () => true,
    busy: () => busy.value,
    state: () => value.value,
    saveAndNew: async () => {
      busy.value = true
      await Promise.resolve()
      m.saved(value.value)
      editor.saved(initialId || 9)
      busy.value = false
    },
  })
  return () => h('form', [
    h(RouterLink, { to: '/records', 'data-test': 'editor-back' }, () => 'Zpět na seznam'),
    h('input', { 'data-test': 'editor-value', value: value.value,
      onInput: (event: Event) => { value.value = (event.target as HTMLInputElement).value } }),
  ])
})

const rows: DocumentWorkRow[] = [1, 2].map(id => ({
  id, cell: key => ({ number: `R${id}`, partner: `Firma ${id}`, note: `Poznámka ${id}` })[key], to: { name: 'work-edit', params: { id } },
}))
let wrapper: VueWrapper
let table: TablePrefsCtrl
let split: TablePrefsCtrl
async function setup({ first = rows, next = [], preferred = ref<number | null>(null), location = '/records?status=open' }:
  { first?: DocumentWorkRow[]; next?: DocumentWorkRow[]; preferred?: ReturnType<typeof ref<number | null>>; location?: string } = {}) {
  const records = ref(first)
  const List = defineComponent(() => {
    const workView = ref<InstanceType<typeof DocumentWorkView>>()
    table = useTablePrefs('records', [
      { key: 'number', labelKey: 'number', required: true },
      { key: 'partner', labelKey: 'partner' },
      { key: 'amount', labelKey: 'amount' },
      { key: 'note', labelKey: 'note', defaultHidden: true },
    ])
    split = useDocumentWorkColumns('test', table)
    return () => [
      h(DocumentWorkMenu, { page: 'test', columns: table, workColumns: split, tableMode: workView.value?.mode === 'table', currentMode: workView.value?.mode, onChange: mode => workView.value?.changeMode(mode) }),
      h(DocumentWorkView, {
        ref: workView,
        page: 'test',
        columns: split,
        getRows: () => records.value,
        preferredRowId: preferred.value,
        routeNames: ['work-edit', 'work-new'],
        newTo: { name: 'work-new' },
        onSaved: () => undefined,
        nextPage: next.length && records.value.length === first.length
          ? async () => { records.value = [...records.value, ...next] }
          : undefined,
      }),
    ]
  })
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/records', component: List },
    { path: '/records/new', name: 'work-new', component: Editor },
    { path: '/records/:id/edit', name: 'work-edit', component: Editor },
    { path: '/other', component: defineComponent(() => () => null) },
  ] })
  await router.push(location)
  wrapper = mount(RouterView, { global: { plugins: [router], directives: { 'column-labels': {} }, stubs: { ColumnPicker: true, WorkspaceTeleport: { template: '<slot />' } } } })
  await flushPromises()
  return router
}

afterEach(() => {
  wrapper?.unmount()
  preferences.value = {}
  vi.restoreAllMocks()
  m.saved.mockClear()
})

async function openModes() {
  await wrapper.get('[data-test="document-view-menu"] button').trigger('click')
  await flushPromises()
}

function menuMode(mode: DocumentWorkMode) {
  return wrapper.get(`[data-action="document-view-${mode}"]`)
}

async function changeMode(mode: DocumentWorkMode) {
  await openModes()
  await menuMode(mode).trigger('click')
  await flushPromises()
}

describe('seznam a formulář dokladů', () => {
  it('ponechá tabulku jako výchozí a uchová filtr i první vybraný doklad po přepnutí pohledu', async () => {
    const router = await setup()
    expect(wrapper.find('[data-test="editor-value"]').exists()).toBe(false)
    await openModes()
    expect(menuMode('table').attributes('aria-checked')).toBe('true')
    expect(menuMode('split').attributes('aria-checked')).toBe('false')
    await menuMode('split').trigger('click')
    await flushPromises()
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 1')
    await changeMode('form')
    expect(wrapper.find('[data-work-row]').exists()).toBe(false)
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 1')
    expect(preferences.value['document-work.test']?.options?.mode).toBe('form')
    expect(router.currentRoute.value.query).toEqual({ status: 'open', work_view: 'form', work_document: '/records/1/edit' })
    await wrapper.get('[data-test="editor-back"]').trigger('click')
    await flushPromises()
    await openModes()
    expect(menuMode('table').attributes('aria-checked')).toBe('true')
    expect(router.currentRoute.value.query).toEqual({ status: 'open', work_view: 'table' })
  })

  it('z přímého odkazu obnoví doklad mimo načtené řádky a prochází historií', async () => {
    const router = await setup({ location: '/records?status=open&work_view=split&work_document=/records/42/edit' })
    const value = () => wrapper.get<HTMLInputElement>('[data-test="editor-value"]').element.value
    expect(value()).toBe('Doklad 42')
    await wrapper.get('[data-work-row="2"]').trigger('click')
    await flushPromises()
    expect(value()).toBe('Doklad 2')
    await changeMode('form')
    expect(router.currentRoute.value.query).toEqual({ status: 'open', work_view: 'form', work_document: '/records/2/edit' })
    router.back()
    await flushPromises()
    expect(wrapper.get('[data-work-row="2"]').attributes('aria-current')).toBe('true')
    router.back()
    await flushPromises()
    expect(value()).toBe('Doklad 42')
    router.forward()
    await flushPromises()
    expect(value()).toBe('Doklad 2')
  })

  it('otevření odkazu nepřepíše předvolbu a odmítne cizí trasu ve formuláři', async () => {
    const router = await setup({ location: '/records?work_view=form&work_document=/other' })
    expect(wrapper.find('[data-test="editor-value"]').exists()).toBe(false)
    expect(router.currentRoute.value.path).toBe('/records')
    expect(preferences.value['document-work.test']?.options?.mode).toBeUndefined()
  })

  it('odmítnuté zahození rozpracovaného dokladu zachová formulář i trasu', async () => {
    const router = await setup()
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    await changeMode('split')
    await flushPromises()
    await wrapper.get('[data-test="editor-value"]').setValue('Rozepsaný text')
    await wrapper.get('[data-work-row="2"]').trigger('click')
    await flushPromises()
    await router.push('/other')
    expect(router.currentRoute.value.path).toBe('/records')
    expect(confirm).toHaveBeenCalledTimes(2)
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Rozepsaný text')
    confirm.mockReturnValue(true)
    await wrapper.get('[data-work-row="1"]').trigger('keydown', { key: 'ArrowDown' })
    await flushPromises()
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 2')
  })

  it('otevře požadovaný řádek a po ručním výběru ho znovu nevynucuje', async () => {
    const preferred = ref<number | null>(2)
    await setup({ preferred })
    await changeMode('split')
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 2')
    await wrapper.get('[data-work-row="1"]').trigger('click')
    await flushPromises()
    await changeMode('form')
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 1')
    preferred.value = 1
    await flushPromises()
    preferred.value = 2
    await flushPromises()
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 2')
  })

  const headers = () => wrapper.findAll('[data-test="document-work-scroll"] th').map(th => th.text())

  it('seznam vedle formuláře převezme sloupce tabulky, vlastní změna tabulku nemění', async () => {
    preferences.value = { records: { hidden: ['amount'], shown: ['note'], column_order: ['note', 'number', 'partner', 'amount'] } }
    await setup()
    await changeMode('split')
    expect(headers()).toEqual(['note', 'number', 'partner'])
    expect(wrapper.get('[data-work-row="1"]').text()).toBe('Poznámka 1')

    // Bez vlastní změny se propíše i pozdější úprava tabulky.
    table.toggleColumn('amount')
    await flushPromises()
    expect(headers()).toEqual(['note', 'number', 'partner', 'amount'])

    split.toggleColumn('partner')
    split.moveColumn('number', 'note')
    await flushPromises()
    expect(headers()).toEqual(['number', 'note', 'amount'])
    expect(table.isVisible('partner')).toBe(true)
    table.toggleColumn('note')
    await flushPromises()
    expect(headers()).toEqual(['number', 'note', 'amount'])

    split.resetColumns()
    await flushPromises()
    expect(headers()).toEqual(['number', 'partner', 'amount'])
    expect(preferences.value['document-work.test']?.options?.mode).toBe('split')
  })

  it('volbu sloupců nabídne nabídka Zobrazení v tabulce i v děleném pohledu, u samotného formuláře ne', async () => {
    await setup()
    for (const [mode, offered] of [['split', true], ['form', false], ['table', true]] as const) {
      await changeMode(mode)
      await openModes()
      expect(wrapper.find('[data-action="list-view-columns"]').exists()).toBe(offered)
      await openModes()
    }
  })

  it('šířku seznamu mění klávesnice i tažení a dvojklik ji vrátí na výchozí', async () => {
    await setup()
    await changeMode('split')
    const layout = wrapper.get('.document-work-layout').element
    vi.spyOn(layout, 'getBoundingClientRect').mockReturnValue({ width: 1000, left: 0, top: 0 } as DOMRect)
    const splitter = wrapper.get('[data-test="document-work-splitter"]')
    const width = () => preferences.value['document-work.test']?.options?.list_width
    await splitter.trigger('keydown', { key: 'ArrowRight' })
    expect(width()).toBe(36)
    await splitter.trigger('pointerdown', { button: 0, clientX: 360 })
    await splitter.trigger('pointermove', { clientX: 900 })
    await splitter.trigger('pointerup')
    expect(width()).toBe(50.4)
    await splitter.trigger('dblclick')
    expect(width()).toBeNull()
  })

  it('při výběru klávesnicí posune vnitřní seznam a ponechá stránkování mimo něj', async () => {
    await setup({ next: [{ id: 3, cell: () => 'R3' }] })
    await changeMode('split')
    const scroller = wrapper.get<HTMLElement>('[data-test="document-work-scroll"]').element
    const first = wrapper.get<HTMLButtonElement>('[data-work-row="1"]').element
    const second = wrapper.get<HTMLButtonElement>('[data-work-row="2"]').element
    vi.spyOn(scroller, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 250, 100))
    vi.spyOn(second.closest('tr')!, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 80, 250, 70))
    const focus = vi.spyOn(second, 'focus')

    await wrapper.get('[data-work-row="1"]').trigger('keydown', { key: 'ArrowDown' })
    await flushPromises()

    expect(first.getAttribute('aria-current')).toBeNull()
    expect(second.getAttribute('aria-current')).toBe('true')
    expect(scroller.scrollTop).toBe(50)
    expect(focus).toHaveBeenCalledWith({ preventScroll: true })
    expect(scroller.contains(wrapper.get('[data-test="document-work-pagination"]').element)).toBe(false)
  })

  it('po Zpět přesune fokus ze seznamu na zvýrazněný záznam', async () => {
    const router = await setup()
    await changeMode('split')
    await wrapper.get('[data-work-row="2"]').trigger('click')
    await flushPromises()
    const first = wrapper.get<HTMLButtonElement>('[data-work-row="1"]').element
    const second = wrapper.get<HTMLButtonElement>('[data-work-row="2"]').element
    vi.spyOn(document, 'activeElement', 'get').mockReturnValue(second)
    const focus = vi.spyOn(first, 'focus')

    router.back()
    await flushPromises()

    expect(first.getAttribute('aria-current')).toBe('true')
    expect(focus).toHaveBeenCalledWith({ preventScroll: true })
  })

  it('po Zpět nebere fokus mimo seznam', async () => {
    const router = await setup()
    await changeMode('split')
    await wrapper.get('[data-work-row="2"]').trigger('click')
    await flushPromises()
    const first = wrapper.get<HTMLButtonElement>('[data-work-row="1"]').element
    const focus = vi.spyOn(first, 'focus')

    router.back()
    await flushPromises()

    expect(first.getAttribute('aria-current')).toBe('true')
    expect(focus).not.toHaveBeenCalled()
  })

  it('na hranici stránky načte další doklad a po uložení otevře nový ve stejném pohledu', async () => {
    const router = await setup({ first: rows.slice(0, 1), next: rows.slice(1) })
    await changeMode('split')
    await flushPromises()
    await wrapper.get('[data-work-row="1"]').trigger('keydown', { key: 'ArrowDown' })
    await flushPromises()
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('Doklad 2')
    await wrapper.get('[data-test="editor-value"]').setValue('Uložená poznámka')
    await wrapper.get('[data-test="document-work-save-and-new"]').trigger('click')
    await flushPromises()
    expect(m.saved).toHaveBeenCalledOnce()
    expect(m.saved).toHaveBeenCalledWith('Uložená poznámka')
    expect((wrapper.get('[data-test="editor-value"]').element as HTMLInputElement).value).toBe('')
    expect(router.currentRoute.value.query).toEqual({ status: 'open', work_view: 'split', work_document: '/records/new' })
  })
})
