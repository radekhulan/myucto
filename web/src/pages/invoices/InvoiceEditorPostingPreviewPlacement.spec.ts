import { shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { computed, nextTick, ref } from 'vue'

vi.mock('@/composables/useIsPhone', () => ({ useIsPhone: () => ref(true), installPhoneViewport: () => {} }))
vi.mock('@/composables/useEditorPosting', async importOriginal => {
  const original = await importOriginal<typeof import('@/composables/useEditorPosting')>()
  return {
    ...original,
    useEditorPosting: () => ({ ...original.useEditorPosting(), enabled: computed(() => true), load: () => Promise.resolve() }),
  }
})
vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: () => new Promise(() => {}),
    currencies: vi.fn(),
    units: vi.fn(),
  },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn() } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn() } }))
vi.mock('@/composables/useResultAccounts', () => ({
  useResultAccounts: () => ({
    available: computed(() => true),
    issuedItemAccounts: ref([]),
    load: () => Promise.resolve(),
  }),
}))

import { useSupplierStore } from '@/stores/supplier'
import InvoiceEditor from './InvoiceEditor.vue'

describe('InvoiceEditor náhled zápisu', () => {
  it('stojí hned pod položkami, i na telefonu před sbalenou druhou částí formuláře', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const store = useSupplierStore()
    store.availableSuppliers = [{ id: 1, accounting_mode: 'double_entry' } as never]
    store.currentSupplierId = 1
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices/new', component: InvoiceEditor }] })
    await router.push('/invoices/new')
    await router.isReady()
    const wrapper = shallowMount(InvoiceEditor, {
      global: {
        plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
        directives: { math: {} },
      },
    })
    const vm = wrapper.vm as unknown as { loaded: boolean, form: { items: Array<Record<string, unknown>> } }
    vm.loaded = true
    vm.form.items = [{ description: 'Licence', quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_id: 0 }]
    await nextTick()

    const panel = wrapper.findComponent({ name: 'DraftPostingPreviewPanel' })
    expect(panel.exists()).toBe(true)
    const items = wrapper.get('[data-test="invoice-add-item"]').element.closest('.rounded-lg')!
    expect(panel.element.previousElementSibling).toBe(items)
    expect(panel.element.nextElementSibling).toBe(wrapper.get('[data-test="secondary-toggle"]').element)
    wrapper.unmount()
  })
})
