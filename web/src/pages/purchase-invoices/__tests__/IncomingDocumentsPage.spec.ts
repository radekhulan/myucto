import { flushPromises, shallowMount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import CloudInboxSettings from '../CloudInboxSettings.vue'
import IncomingDocumentsPage from '../IncomingDocumentsPage.vue'

vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

const auth = vi.hoisted(() => ({ license: null as { commercial_features: boolean; state: string } | null }))
const supplier = vi.hoisted(() => ({ currentSupplierId: 1, currentSupplier: { accounting_enabled: true, accounting_mode: 'double_entry' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))

describe('Příchozí doklady a zdroje importu', () => {
  it.each([
    [null, 'double_entry', true],
    ['trial', 'double_entry', true],
    ['free', 'double_entry', true],
    ['active', 'tax_evidence', true],
    ['active', 'double_entry', false],
  ])('skryje cloud při stavu %s a režimu %s (%s)', async (state, mode, accountingEnabled) => {
    auth.license = state === null ? null : { state, commercial_features: state !== 'free' }
    supplier.currentSupplier = { accounting_enabled: accountingEnabled, accounting_mode: mode }
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/purchase-invoices/incoming', component: IncomingDocumentsPage }],
    })
    await router.push('/purchase-invoices/incoming?tab=cloud')
    const wrapper = shallowMount(IncomingDocumentsPage, { global: { plugins: [router] } })
    expect(wrapper.find('[data-inbox-tab="cloud"]').exists()).toBe(false)
    expect(wrapper.find('cloud-inbox-settings-stub').exists()).toBe(false)
    expect(wrapper.get('[data-inbox-tab="queue"]').attributes('aria-selected')).toBe('true')

    await wrapper.get('[data-inbox-tab="queue"]').trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(router.currentRoute.value.query.tab).toBe('email')
    expect(wrapper.find('email-documents-stub').exists()).toBe(true)
  })

  it('přepíná záložky v jedné agendě a zachová filtr při návratu', async () => {
    auth.license = { state: 'active', commercial_features: true }
    supplier.currentSupplier = { accounting_enabled: true, accounting_mode: 'double_entry' }
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/purchase-invoices/incoming', component: IncomingDocumentsPage }],
    })
    await router.push('/purchase-invoices/incoming?source=email')
    const wrapper = shallowMount(IncomingDocumentsPage, { global: { plugins: [router] } })
    expect(wrapper.get('[data-inbox-tab="queue"]').attributes('aria-selected')).toBe('true')
    expect(wrapper.find('incoming-documents-stub').exists()).toBe(true)

    await wrapper.get('[data-inbox-tab="cloud"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ source: 'email', tab: 'cloud' })
    expect(wrapper.get('[data-inbox-tab="cloud"]').attributes('aria-selected')).toBe('true')
    expect(wrapper.find('cloud-inbox-settings-stub').exists()).toBe(true)
    expect(wrapper.find('incoming-documents-stub').exists()).toBe(false)

    await wrapper.get('[data-inbox-tab="cloud"]').trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    expect(router.currentRoute.value.query.tab).toBe('email')
    expect(wrapper.find('email-documents-stub').exists()).toBe(true)
    await wrapper.get('[data-inbox-tab="queue"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ source: 'email' })
    expect(wrapper.find('incoming-documents-stub').exists()).toBe(true)
  })

  it('po souhlasu předá výběr firemního účtu a vyčistí adresu', async () => {
    auth.license = { state: 'active', commercial_features: true }
    supplier.currentSupplier = { accounting_enabled: true, accounting_mode: 'double_entry' }
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/purchase-invoices/incoming', component: IncomingDocumentsPage }],
    })
    await router.push('/purchase-invoices/incoming?tab=cloud&microsoft=business')
    const wrapper = shallowMount(IncomingDocumentsPage, { global: { plugins: [router] } })
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe('/purchase-invoices/incoming?tab=cloud')
    expect(wrapper.getComponent(CloudInboxSettings).props('initialMicrosoftBusiness')).toBe(true)
    expect(wrapper.getComponent(CloudInboxSettings).props('businessConsentReturned')).toBe(true)
    wrapper.unmount()

    await router.push('/purchase-invoices/incoming?tab=cloud')
    const restored = shallowMount(IncomingDocumentsPage, { global: { plugins: [router] } })
    expect(restored.getComponent(CloudInboxSettings).props('initialMicrosoftBusiness')).toBe(true)

    await restored.get('[data-inbox-tab="queue"]').trigger('click')
    await flushPromises()
    await restored.get('[data-inbox-tab="cloud"]').trigger('click')
    await flushPromises()
    expect(restored.getComponent(CloudInboxSettings).props('initialMicrosoftBusiness')).toBe(false)
    expect(restored.getComponent(CloudInboxSettings).props('businessConsentReturned')).toBe(true)
  })
})
