import { describe, expect, it, vi, afterEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, ref } from 'vue'
import DashboardLayoutEditor from '@/components/dashboard/layout/DashboardLayoutEditor.vue'
import type { DashboardLayoutState } from '@/dashboard/useDashboardLayout'
import type { DashboardLayout, WidgetDefinition } from '@/dashboard/types'

vi.mock('vue-i18n', async importOriginal => ({ ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key, te: () => false, locale: { value: 'cs' } }) }))

const widget: WidgetDefinition = { type: 'sales.summary', titleKey: 'dashboardWidgets.widgets.sales_summary.title', descriptionKey: 'synthetic.description', options: {} }

function state() {
  const draft = ref<DashboardLayout>({ version: 1, board: 'home', items: [{ id: 'sec-actions', kind: 'section', type: 'actions', span: 12, height: 'auto', options: {} }] } as unknown as DashboardLayout)
  let n = 0
  const add = vi.fn((definition: WidgetDefinition) => { draft.value.items.push({ id: `widget-${++n}`, kind: 'widget', type: definition.type, span: 6, height: 'auto', options: {} }) })
  return {
    board: 'home', draft, catalog: ref({ board: 'home', widgets: [widget] }), saving: ref(false), writable: ref(true), error: ref(''),
    hiddenCount: ref(0), hasTaskFeed: computed(() => false), add, addSection: vi.fn(), addDivider: vi.fn(), move: vi.fn(), remove: vi.fn(),
    persist: vi.fn(), cancel: vi.fn(), query: vi.fn(),
  } as unknown as DashboardLayoutState & { add: typeof add }
}

function scrollOwner(element: Element): Element {
  let prototype: object | null = Object.getPrototypeOf(element)
  while (prototype && !Object.prototype.hasOwnProperty.call(prototype, 'scrollIntoView')) prototype = Object.getPrototypeOf(prototype)
  return (prototype ?? Element.prototype) as Element
}

const ModalStub = { template: '<div><slot /><slot name="footer" /></div>' }

describe('editor přehledu: zpětná vazba po přidání widgetu', () => {
  afterEach(() => { vi.restoreAllMocks() })

  it('posune nově přidanou položku do zobrazení, zvýrazní ji, oznámí přidání a ukáže počet v přehledu', { timeout: 10000 }, async () => {
    const scrolled: Element[] = []
    const model = state()
    const wrapper = mount(DashboardLayoutEditor, { props: { state: model }, attachTo: document.body, global: { stubs: { Modal: ModalStub } } })
    // Vue může tvořit prvky přes dokument jiného prostředí ve stejném workeru, proto špeh patří na prototyp vyrenderovaného prvku.
    vi.spyOn(scrollOwner(wrapper.element), 'scrollIntoView').mockImplementation(function (this: Element) { scrolled.push(this) })

    expect(wrapper.find('[data-test=widget-in-layout]').exists()).toBe(false)
    await wrapper.get('[data-test="add-widget-sales.summary"]').trigger('click')
    await flushPromises()

    // Skutečné časovače a čekání na výsledek: deterministické i pod zátěží celého běhu.
    const added = wrapper.get('[data-editor-item="widget-1"]')
    await vi.waitFor(() => expect(scrolled).toEqual([added.element]), { timeout: 4000, interval: 50 })
    expect(added.classes()).toContain('ring-4')
    expect(wrapper.get('[data-test="add-widget-sales.summary"]').text()).toBe('dashboardLayout.added')
    expect(wrapper.get('[data-test=editor-announcement]').text()).toContain('dashboardLayout.addedAnnounce')
    expect(wrapper.get('[data-test=widget-in-layout]').text()).toBe('dashboardLayout.inLayout:{"count":1}')

    await vi.waitFor(() => expect(wrapper.get('[data-editor-item="widget-1"]').classes()).not.toContain('ring-4'), { timeout: 4000, interval: 100 })
    expect(wrapper.get('[data-test="add-widget-sales.summary"]').text()).toBe('dashboardLayout.add')
    expect(wrapper.get('[data-test=widget-in-layout]').text()).toBe('dashboardLayout.inLayout:{"count":1}')
    wrapper.unmount()
  })
})
