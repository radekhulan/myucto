import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive, nextTick } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { flushPromises, mount } from '@vue/test-utils'
import DataExchange from '../DataExchange.vue'

const state = reactive({ client: false, supplierId: 7, accounting: 'double_entry', denied: [] as string[] })
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({
  get isClientRole() { return state.client },
  canWrite: (key: string) => !state.denied.includes(key),
}) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({
  get currentSupplierId() { return state.supplierId },
  get currentSupplier() { return { accounting_mode: state.accounting } },
}) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/exchange/ImportIssued.vue', () => ({ default: { template: '<label>issued<input></label>' } }))
vi.mock('@/components/exchange/ImportPurchase.vue', () => ({ default: { template: '<label>purchase<input></label>' } }))
vi.mock('@/components/exchange/ExportIssued.vue', () => ({ default: { template: '<div>issued-export</div>' } }))
vi.mock('@/components/exchange/ExportPurchase.vue', () => ({ default: { template: '<div>purchase-export</div>' } }))
vi.mock('@/components/exchange/OpeningItemsXlsxImport.vue', () => ({ default: { props: ['scope'], template: '<div>{{ scope }}-opening</div>' } }))

async function open(scope: 'issued' | 'purchase', suffix: string) {
  const base = scope === 'issued' ? '/invoices' : '/purchase-invoices'
  const router = createRouter({
    history: createMemoryHistory(),
    routes: ['import', 'export'].map(mode => ({ path: base + '/' + mode, component: DataExchange, props: { scope, mode } })),
  })
  await router.push(base + suffix)
  const wrapper = mount(RouterView, { attachTo: document.body, global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router, base }
}

beforeEach(() => {
  state.client = false
  state.supplierId = 7
  state.accounting = 'double_entry'
  state.denied = []
})
afterEach(() => { document.body.replaceChildren() })

describe.each(['issued', 'purchase'] as const)('invoice exchange %s', scope => {
  it('switches tabs by keyboard and click, retaining the selected company’s draft only', async () => {
    const { wrapper, router, base } = await open(scope, '/import')
    const tabs = wrapper.findAll('[role=tab]')
    expect(tabs.map(tab => tab.text())).toEqual(['openingXlsx.invoice_import', 'openingXlsx.items_tab', 'nav.invoice_export'])
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope)
    await wrapper.get('input').setValue('draft')
    await tabs[0].trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe(base + '/import?tab=opening')
    expect(document.activeElement).toBe(tabs[1].element)
    expect(tabs[1].attributes('aria-selected')).toBe('true')
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope + '-opening')
    await tabs[2].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe(base + '/export')
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope + '-export')
    await tabs[0].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe(base + '/import')
    expect(wrapper.get('input').element.value).toBe('draft')
    state.supplierId++
    await nextTick()
    expect(wrapper.get('input').element.value).toBe('')
    wrapper.unmount()
  })

  it('retains the direct export URL and never opens an unauthorized opening preview', async () => {
    state.denied = [scope === 'issued' ? 'invoices.mark_paid' : 'purchase_invoices.transition']
    const { wrapper, router, base } = await open(scope, '/export')
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope + '-export')
    expect(wrapper.findAll('[role=tab]')).toHaveLength(2)
    await router.push(base + '/import?tab=opening')
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope)
    state.denied = []
    await nextTick()
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope + '-opening')
    state.accounting = 'tax_evidence'
    await nextTick()
    expect(wrapper.get('[role=tabpanel]').text()).toBe(scope)
    wrapper.unmount()
  })

  it('shows only export without import rights or in client mode', async () => {
    state.denied = ['utilities.import']
    const { wrapper } = await open(scope, '/export')
    expect(wrapper.find('[role=tablist]').exists()).toBe(false)
    expect(wrapper.text()).toContain(scope + '-export')
    state.client = true
    state.denied = []
    await nextTick()
    expect(wrapper.find('[role=tablist]').exists()).toBe(false)
    expect(wrapper.text()).toContain(scope + '-export')
    wrapper.unmount()
  })
})
