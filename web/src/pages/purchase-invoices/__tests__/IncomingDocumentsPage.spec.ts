import { flushPromises, shallowMount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import IncomingDocumentsPage from '../IncomingDocumentsPage.vue'

vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

describe('Příchozí doklady a zdroje importu', () => {
  it('přepíná záložky v jedné agendě a zachová filtr při návratu', async () => {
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
})
