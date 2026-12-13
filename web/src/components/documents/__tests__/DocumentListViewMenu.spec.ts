import { describe, expect, it, vi, afterEach } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { computed, defineComponent, ref } from 'vue'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'
import type { TableColorsCtrl } from '@/composables/useTableColors'

vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))
const media = vi.hoisted(() => ({ desktop: { value: true } }))
vi.mock('@vueuse/core', async (importOriginal) => {
  const { ref } = await import('vue')
  const desktop = ref(true)
  media.desktop = desktop
  return { ...(await importOriginal<typeof import('@vueuse/core')>()), useMediaQuery: () => desktop }
})
vi.mock('@/composables/useUserPrefs', () => ({ getPagePrefs: () => computed(() => ({ options: { mode: 'table' } })) }))

const setDensity = vi.fn()
const tableCtrl = (ready = true, density = 'comfortable') =>
  ({ ready: ref(ready), density: ref(density), setDensity }) as unknown as TablePrefsCtrl
const columnsOpen = vi.fn()
const colorsOpen = vi.fn()
vi.mock('@/components/ui/ColumnPicker.vue', () => ({
  default: defineComponent({ props: ['hideTrigger'], setup(_, { expose }) { expose({ openPopup: columnsOpen }); return () => null } }),
}))
vi.mock('@/components/ui/TableColorsMenu.vue', () => ({
  default: defineComponent({ props: ['hideTrigger'], setup(_, { expose }) { expose({ openPopup: colorsOpen }); return () => null } }),
}))

import DocumentListViewMenu from '@/components/documents/DocumentListViewMenu.vue'

let wrapper: VueWrapper | undefined
afterEach(() => {
  wrapper?.unmount()
  wrapper = undefined
  document.body.innerHTML = ''
  vi.clearAllMocks()
  media.desktop.value = true
})

async function openMenu(props: Record<string, unknown> = {}) {
  wrapper = mount(DocumentListViewMenu, {
    attachTo: document.body,
    props: {
      page: 'invoices', currentMode: 'split', tableMode: true, groupByMonth: true,
      ctrl: tableCtrl(),
      colors: {} as TableColorsCtrl,
      ...props,
    },
  })
  const trigger = wrapper.get('button[aria-haspopup="menu"]')
  expect(trigger.attributes('aria-expanded')).toBe('false')
  expect(trigger.text()).toContain('common.document_work.mode')
  await trigger.trigger('click')
  await flushPromises()
  expect(trigger.attributes('aria-expanded')).toBe('true')
  return wrapper
}

const item = (key: string) => document.body.querySelector<HTMLElement>(`[data-action="${key}"]`)

describe('DocumentListViewMenu', () => {
  it('slučuje režim zobrazení, seskupení, Sloupce, Barvy a předvolby do jedné nabídky', async () => {
    const w = await openMenu()
    const keys = Array.from(document.body.querySelectorAll('[data-menu-item]')).map(el => el.getAttribute('data-action'))
    expect(keys).toEqual([
      'document-view-table', 'document-view-split', 'document-view-form',
      'list-view-monthly', 'list-view-continuous',
      'list-density-comfortable', 'list-density-compact',
      'list-view-columns', 'list-view-colors', 'document-view-settings',
    ])
    expect(item('document-view-split')?.getAttribute('role')).toBe('menuitemradio')
    expect(item('document-view-split')?.getAttribute('aria-checked')).toBe('true')
    expect(item('document-view-table')?.getAttribute('aria-checked')).toBe('false')
    expect(item('list-view-monthly')?.getAttribute('aria-checked')).toBe('true')
    expect(item('list-view-columns')?.getAttribute('role')).toBe('menuitem')

    item('document-view-form')!.click()
    expect(w.emitted('change')).toEqual([['form']])
  })

  it('přepne na souvislý seznam jen při změně a otevře původní panely Sloupce a Barvy', async () => {
    const w = await openMenu()
    item('list-view-monthly')!.click()
    expect(w.emitted('toggle-grouping')).toBeUndefined()

    await w.get('button[aria-haspopup="menu"]').trigger('click')
    await flushPromises()
    item('list-view-continuous')!.click()
    expect(w.emitted('toggle-grouping')).toHaveLength(1)

    await w.get('button[aria-haspopup="menu"]').trigger('click')
    await flushPromises()
    item('list-view-columns')!.click()
    expect(columnsOpen).toHaveBeenCalledOnce()

    await w.get('button[aria-haspopup="menu"]').trigger('click')
    await flushPromises()
    item('list-view-colors')!.click()
    expect(colorsOpen).toHaveBeenCalledOnce()
  })

  it('mimo tabulku nabízí jen režimy a předvolby, Barvy čekají na načtené předvolby', async () => {
    await openMenu({ tableMode: false })
    expect(item('list-view-columns')).toBeNull()
    expect(item('list-view-continuous')).toBeNull()
    expect(item('document-view-settings')).not.toBeNull()
    wrapper!.unmount()
    wrapper = undefined

    await openMenu({ ctrl: tableCtrl(false) })
    expect(item('list-view-colors')?.getAttribute('aria-disabled')).toBe('true')
    item('list-view-colors')!.click()
    expect(colorsOpen).not.toHaveBeenCalled()
  })

  it('na desktopu přepíná hustotu tabulky, na telefonu ji nenabízí', async () => {
    await openMenu({ ctrl: tableCtrl(true, 'compact') })
    expect(item('list-density-compact')?.getAttribute('aria-checked')).toBe('true')
    item('list-density-comfortable')!.click()
    expect(setDensity).toHaveBeenCalledWith('comfortable')
    wrapper!.unmount()
    wrapper = undefined

    media.desktop.value = false
    await openMenu()
    expect(item('list-density-compact')).toBeNull()
    expect(item('list-view-columns')).not.toBeNull()
  })

  it('seznam bez seskupení (deník) nemá skupinu Seznam', async () => {
    await openMenu({ groupByMonth: undefined })
    expect(item('list-view-monthly')).toBeNull()
    expect(item('list-view-continuous')).toBeNull()
    expect(item('list-density-compact')).not.toBeNull()
    expect(item('list-view-columns')).not.toBeNull()
  })
})
