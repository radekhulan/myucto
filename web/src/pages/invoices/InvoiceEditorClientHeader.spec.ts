import { shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { computed, nextTick, ref } from 'vue'

const m = vi.hoisted(() => ({ release: null as null | (() => void), loading: null as Promise<void> | null }))

vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => m.release && m.loading ? m.loading
    : (m.loading = new Promise<void>(resolve => { m.release = resolve })),
  getPagePrefs: () => ref({}),
  patchDisplayPrefs: vi.fn(),
}))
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
import PartnerIdentityLine from '@/components/clients/PartnerIdentityLine.vue'
import ClientRegistryCheck from '@/components/clients/ClientRegistryCheck.vue'

async function mountEditor() {
  const pinia = createPinia()
  setActivePinia(pinia)
  const store = useSupplierStore()
  store.availableSuppliers = [{ id: 1, accounting_mode: 'double_entry' } as never]
  store.currentSupplierId = 1
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/new', component: InvoiceEditor }],
  })
  await router.push('/invoices/new')
  await router.isReady()
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
    },
  })
  const vm = wrapper.vm as unknown as {
    loaded: boolean
    clients: Array<Record<string, unknown>>
    form: { client_id: number | null, items: Array<Record<string, unknown>> }
  }
  vm.loaded = true
  return { wrapper, vm }
}

describe('InvoiceEditor hlavička odběratele', () => {
  it('ověření v registru je ikona, nový odběratel má krátký text a pod výběrem jsou údaje z karty', async () => {
    const { wrapper, vm } = await mountEditor()
    m.release?.()
    vm.clients = [{ id: 9, company_name: 'Odběratel s.r.o.', ic: '12345678', dic: 'CZ12345678', country_iso2: 'CZ', is_vat_payer: false }]
    vm.form.client_id = 9
    vm.form.items = [{ description: 'Licence', quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_id: 0 }]
    await nextTick()

    expect(wrapper.findComponent(ClientRegistryCheck).props('iconOnly')).toBe(true)
    const create = wrapper.get('[data-test="new-client"]')
    expect(create.text()).toBe('client.partner_info.new_short')
    expect(create.attributes('title')).toBe('client.new_title')
    expect(create.attributes('aria-label')).toBe('client.new_title')

    const line = wrapper.findComponent(PartnerIdentityLine)
    expect(line.props('client')).toMatchObject({ id: 9, ic: '12345678', is_vat_payer: false })
    expect(typeof line.props('documentHasVat')).toBe('boolean')
    wrapper.unmount()
  })
})
