import { shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import { accessLevelValue } from '@/security/permissions'
import { describe, expect, it, vi } from 'vitest'
import { computed, nextTick, ref } from 'vue'
import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'

const phone = ref(false)
vi.mock('@/composables/useIsPhone', () => ({ useIsPhone: () => phone, installPhoneViewport: () => {} }))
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

async function mountEditor() {
    const pinia = createPinia()
    setActivePinia(pinia)
    useAuthStore().$patch({ permissions: { accounting: accessLevelValue.write } })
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
    return { wrapper, vm }
}

const item = (description: string) => ({ description, quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_id: 0 })

describe('InvoiceEditor náhled zápisu', () => {
  it('bez účetního pohledu se náhled zápisu nezobrazí', async () => {
    phone.value = false
    setLoadedDisplayPrefs({})
    const { wrapper, vm } = await mountEditor()
    vm.form.items = [item('Licence')]
    await nextTick()
    expect(wrapper.findComponent({ name: 'DraftPostingPreviewPanel' }).exists()).toBe(false)
    wrapper.unmount()
  })

  it('stojí hned pod položkami, i na telefonu před sbalenou druhou částí formuláře', async () => {
    phone.value = true
    setLoadedDisplayPrefs({ posting_open: true })
    const { wrapper, vm } = await mountEditor()
    vm.form.items = [item('Licence')]
    await nextTick()

    const panel = wrapper.findComponent({ name: 'DraftPostingPreviewPanel' })
    expect(panel.exists()).toBe(true)
    const items = wrapper.get('[data-test="invoice-add-item"]').element.closest('.rounded-lg')!
    expect(panel.element.previousElementSibling).toBe(items)
    expect(panel.element.nextElementSibling).toBe(wrapper.get('[data-test="secondary-toggle"]').element)
    wrapper.unmount()
  })

  it('výchozí účet z náhledu patří položce podle pořadí v náhledu, i za textovým řádkem', async () => {
    phone.value = false
    setLoadedDisplayPrefs({})
    const { wrapper, vm } = await mountEditor()
    Object.assign(vm.form, { currency_id: 1, client_id: 7 })
    vm.form.items = [
      { description: 'Úvodní text', item_kind: 'text' },
      item('Licence'),
      { description: '', quantity: 1, unit: 'ks', unit_price_without_vat: 0, vat_rate_id: 0 },
      item('Servis'),
    ]
    await nextTick()
    await wrapper.get('[data-test="accounting-view-toggle"]').trigger('click')
    const sent = wrapper.findComponent({ name: 'DraftPostingPreviewPanel' }).props('payload') as { items: Array<{ order_index: number, description: string }> }
    expect(sent.items.map(i => [i.order_index, i.description])).toEqual([[0, 'Úvodní text'], [1, 'Licence'], [2, 'Servis']])

    wrapper.findComponent({ name: 'DraftPostingPreviewPanel' }).vm.$emit('loaded', {
      lines: [], balanced: true, already_posted: null,
      item_defaults: [{ order_index: 1, account_code: '602' }, { order_index: 2, account_code: '604' }],
    })
    await nextTick()
    const placeholders = wrapper.findAll('[data-test="item-account-column"]')
      .map(c => c.findComponent({ name: 'ChartAccountSelect' }).props('placeholder'))
    expect(placeholders).toEqual([
      'invoice.item_account.placeholder_resolved',
      'invoice.item_account.placeholder',
      'invoice.item_account.placeholder_resolved',
    ])
    wrapper.unmount()
  })
})
