import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { i18nMessages } from '../../../../tests/locales'
import MyeetSubscriptionNotice from '../MyeetSubscriptionNotice.vue'

const m = vi.hoisted(() => ({
  auth: { myeetCompanyBlocked: false, myeetRenewalAvailable: false, refresh: vi.fn() },
  supplier: { hasSupplier: true, currentSupplier: null as null | { myeet_readonly_until?: number | null } },
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => m.auth }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/api/auth', () => ({ authApi: { renewMyeetSubscription: vi.fn() } }))

function mountNotice() {
  const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs: i18nMessages.cs } })
  return mount(MyeetSubscriptionNotice, { props: { compact: true }, global: { plugins: [i18n], stubs: { RouterLink: true } } })
}

beforeEach(() => {
  m.auth.myeetCompanyBlocked = false
  m.auth.myeetRenewalAvailable = false
  m.supplier.currentSupplier = null
})

describe('MyeetSubscriptionNotice v ochranné lhůtě', () => {
  it('plátci ukáže lhůtu jen pro čtení s tlačítkem obnovy', () => {
    m.auth.myeetRenewalAvailable = true
    m.supplier.currentSupplier = { myeet_readonly_until: Date.UTC(2027, 0, 15, 12) / 1000 }
    const wrapper = mountNotice()

    const text = wrapper.get('[data-myeet-subscription="readonly"]').text()
    expect(text).toContain('jen pro čtení')
    expect(text).toContain('2027')
    expect(text).toContain(i18nMessages.cs.myeet_subscription.readonly_owner_message)
    expect(wrapper.text()).toContain(i18nMessages.cs.myeet_subscription.renew)
  })

  it('ostatním členům vysvětlí, koho požádat, a obnovu nenabídne', () => {
    m.supplier.currentSupplier = { myeet_readonly_until: Date.UTC(2027, 0, 15, 12) / 1000 }
    const wrapper = mountNotice()

    expect(wrapper.get('[data-myeet-subscription="readonly"]').text()).toContain(i18nMessages.cs.myeet_subscription.readonly_member_message)
    expect(wrapper.text()).not.toContain(i18nMessages.cs.myeet_subscription.renew)
  })

  it('zablokovaná firma má přednost před lhůtou', () => {
    m.auth.myeetCompanyBlocked = true
    m.supplier.currentSupplier = { myeet_readonly_until: Date.UTC(2027, 0, 15, 12) / 1000 }
    const wrapper = mountNotice()

    expect(wrapper.find('[data-myeet-subscription="readonly"]').exists()).toBe(false)
    expect(wrapper.text()).toContain(i18nMessages.cs.myeet_subscription.title)
  })
})
