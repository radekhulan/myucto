import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { computed, ref } from 'vue'
import DocumentWorkMenu from '../DocumentWorkMenu.vue'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useUserPrefs', () => ({ getPagePrefs: () => computed(() => ({})) }))

function appearance(density: 'comfortable' | 'compact') {
  const value = ref(density)
  return { density: value, setDensity: vi.fn((next: 'comfortable' | 'compact') => { value.value = next }) } as unknown as TablePrefsCtrl
}

function actions(wrapper: ReturnType<typeof mount>): RowAction[] {
  return wrapper.getComponent(RowActionsMenu).props('actions') as RowAction[]
}

describe('DocumentWorkMenu', () => {
  it('bez vzhledu nabízí jen režim práce a nastavení', () => {
    const wrapper = mount(DocumentWorkMenu, { props: { page: 'bank-statement' }, global: { stubs: { RowActionsMenu: true } } })
    expect(actions(wrapper).map(a => a.key)).toEqual(['document-view-table', 'document-view-split', 'document-view-form', 'document-view-settings'])
  })

  it('se vzhledem přidá skupinu Klasický / Kompaktní a přepíná ji', () => {
    const ctrl = appearance('comfortable')
    const wrapper = mount(DocumentWorkMenu, { props: { page: 'bank-statement', appearance: ctrl }, global: { stubs: { RowActionsMenu: true } } })
    const items = actions(wrapper)
    const classic = items.find(a => a.key === 'document-appearance-classic')!
    const compact = items.find(a => a.key === 'document-appearance-compact')!
    expect(classic).toMatchObject({ group: 'common.document_appearance_short', checked: true })
    expect(compact.checked).toBe(false)
    expect(items[0].group).toBe('common.document_work.mode')
    compact.run?.()
    expect(ctrl.setDensity).toHaveBeenCalledWith('compact')
  })
})
