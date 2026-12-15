import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { i18nMessages } from '../../../../tests/locales'
import MyeetSubscriptionNotice from '../MyeetSubscriptionNotice.vue'
import { authApi, type MyeetRenewalCompany } from '@/api/auth'

const m = vi.hoisted(() => ({
  auth: { myeetCompanyBlocked: false, myeetRenewalCompanies: [] as MyeetRenewalCompany[], refresh: vi.fn() },
  supplier: { hasSupplier: true, currentSupplier: null as null | { id: number; myeet_readonly_until?: number | null } },
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => m.auth }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/api/auth', () => ({ authApi: { renewMyeetSubscription: vi.fn() } }))

const texts = (i18nMessages.cs as unknown as { myeet_subscription: Record<string, string> }).myeet_subscription

function mountNotice() {
  const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs: i18nMessages.cs } })
  return mount(MyeetSubscriptionNotice, { props: { compact: true }, global: { plugins: [i18n], stubs: { RouterLink: true } } })
}

beforeEach(() => {
  m.auth.myeetCompanyBlocked = false
  m.auth.myeetRenewalCompanies = []
  m.supplier.currentSupplier = null
})

describe('MyeetSubscriptionNotice v ochranné lhůtě', () => {
  it('plátci ukáže lhůtu jen pro čtení s tlačítkem obnovy', () => {
    m.auth.myeetRenewalCompanies = [{ id: 1, name: 'Firma A', ic: '12345678', expired: false }]
    m.supplier.currentSupplier = { id: 1, myeet_readonly_until: Date.UTC(2027, 0, 15, 12) / 1000 }
    const wrapper = mountNotice()

    const text = wrapper.get('[data-myeet-subscription="readonly"]').text()
    expect(text).toContain('jen pro čtení')
    expect(text).toContain('2027')
    expect(text).toContain(texts.readonly_owner_message)
    expect(wrapper.text()).toContain(texts.renew)
  })

  it('ostatním členům vysvětlí, koho požádat, a obnovu nenabídne', () => {
    m.supplier.currentSupplier = { id: 1, myeet_readonly_until: Date.UTC(2027, 0, 15, 12) / 1000 }
    const wrapper = mountNotice()

    expect(wrapper.get('[data-myeet-subscription="readonly"]').text()).toContain(texts.readonly_member_message)
    expect(wrapper.text()).not.toContain(texts.renew)
  })

  it('posílá ID firmy vybrané k obnovení předplatného', async () => {
    m.auth.myeetCompanyBlocked = true
    m.auth.myeetRenewalCompanies = [
      { id: 1, name: 'Firma A', ic: '12345678', expired: true },
      { id: 2, name: 'Firma B', ic: '87654321', expired: true },
    ]
    vi.mocked(authApi.renewMyeetSubscription).mockRejectedValueOnce(new Error('test'))
    const wrapper = mountNotice()

    const buttons = wrapper.findAll('button')
    expect(buttons[0].text()).toContain('Firma A')
    expect(buttons[1].text()).toContain('Firma B')
    await buttons[1].trigger('click')
    expect(authApi.renewMyeetSubscription).toHaveBeenCalledWith(2)
  })
})
