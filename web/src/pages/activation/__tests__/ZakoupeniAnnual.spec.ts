import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

const auth = reactive({
  isSuperadmin: true,
  isManagedInstallation: false,
  refresh: vi.fn(async () => undefined),
})

const api = {
  status: vi.fn(),
  completePurchase: vi.fn(),
  startPurchase: vi.fn(),
  resumePendingChanges: vi.fn(async () => []),
  payrollPaymentRetry: vi.fn(async () => null),
  supportLink: vi.fn(),
  refresh: vi.fn(async () => ({ refreshed: true })),
  annualSwitchQuote: vi.fn(),
  switchToAnnual: vi.fn(),
  waitForChange: vi.fn(),
  waitForCheckout: vi.fn(),
}

vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/api/license', () => ({ licenseApi: api }))
vi.mock('@/api/instanceStatus', () => ({
  ensureInstanceDunning: vi.fn(async () => undefined),
  instanceStatus: { dunning: ref(null) },
}))
vi.mock('@/api/instanceHealth', () => ({ resolveBillingNarrative: () => null }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' },
    t: (key: string) => key,
    te: () => false,
    tm: () => [],
    rt: (value: string) => value,
  }),
}))

const Zakoupeni = (await import('../Zakoupeni.vue')).default

function status(period: 'month' | 'year' = 'month', over: Record<string, unknown> = {}) {
  return {
    state: 'active',
    instance_id: '123e4567-e89b-42d3-a456-426614174000',
    tier: 'multi10',
    max_companies: 10,
    users_licensed: 1,
    users_active: 1,
    companies_active: 1,
    valid_until: 1_900_000_000,
    trial_ends_at: null,
    overage_deadline: null,
    perpetual: false,
    commercial_features: true,
    tier_commercial: true,
    license_key_masked: 'MYU-…-AAAA',
    last_check_at: null,
    last_check_ok: true,
    buy_url: 'https://shop.example.test/objednavka',
    subscription: {
      state: 'active', period, auto_renew: true,
      next_charge_at: 1_900_000_000, cancelled_at: null, valid_until: 1_900_000_000,
    },
    company: { name: '', ic: '', dic: '', street: '', city: '', zip: '', email: '' },
    ...over,
  }
}

async function mountPage() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activation/purchase', component: { template: '<div />' } },
      { path: '/admin/instance-export', component: { template: '<div />' } },
      { path: '/hosting', component: { template: '<div />' } },
    ],
  })
  await router.push('/activation/purchase')
  await router.isReady()
  const wrapper = mount(Zakoupeni, { global: { plugins: [router, createPinia()] } })
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  window.history.replaceState({}, '', '/activation/purchase')
  auth.isSuperadmin = true
  auth.isManagedInstallation = false
  auth.refresh.mockClear()
  api.status.mockReset().mockResolvedValue(status('month'))
  api.completePurchase.mockReset()
  api.startPurchase.mockReset()
  api.resumePendingChanges.mockClear()
  api.annualSwitchQuote.mockReset()
  api.switchToAnnual.mockReset()
  api.waitForChange.mockReset()
  api.waitForCheckout.mockReset()
  vi.spyOn(window, 'confirm').mockReturnValue(true)
  vi.spyOn(window, 'open').mockReturnValue(null)
})

describe('Zakoupeni.vue — přechod na roční předplatné', () => {
  it('otevře GoPay a zobrazí roční období až po potvrzení úhrady', async () => {
    const replace = vi.fn()
    vi.mocked(window.open).mockReturnValue({ location: { replace } } as unknown as Window)
    const payUrl = 'https://gate.gopay.cz/gw/v3/test-payment'
    api.annualSwitchQuote.mockResolvedValue({
      current_period: 'month', new_period: 'year',
      amount: 6900, monthly_amount: 690, months_charged: 10, saving: 1380,
      currency: 'CZK', period_end: 1_900_000_000, new_period_end: 1_931_536_000,
      quote_token: 'period-quote', expires_at: null,
    })
    api.switchToAnnual.mockResolvedValue({
      new_period: 'year', amount_charged: null, valid_until: 1_931_536_000,
      pending: true, order_id: '42', pay_url: payUrl, state: status('month'),
    })
    let applyPayment!: (value: unknown) => void
    api.waitForCheckout.mockReturnValue(new Promise(resolve => { applyPayment = resolve }))

    const wrapper = await mountPage()
    expect(wrapper.find('[data-annual-switch]').exists()).toBe(true)

    await wrapper.find('[data-annual-quote-cta]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-annual-quote]').exists()).toBe(true)

    await wrapper.find('[data-annual-pay-cta]').trigger('click')
    await flushPromises()

    expect(api.switchToAnnual).toHaveBeenCalledWith('period-quote')
    expect(replace).toHaveBeenCalledWith(payUrl)
    expect(wrapper.find('[data-annual-checkout-link]').attributes('href')).toBe(payUrl)
    expect(api.waitForCheckout).toHaveBeenCalledWith('42')
    expect(auth.refresh).not.toHaveBeenCalled()

    applyPayment({ applied: true, license: status('year') })
    await flushPromises()
    expect(wrapper.find('[data-annual-switch]').exists()).toBe(false)
    expect(wrapper.text()).toContain('license.annual_success')
    expect(auth.refresh).toHaveBeenCalled()
  })

  it('rozdělanou platbu za jinou změnu nabídne odkazem a nevydává ji za roční přechod', async () => {
    const replace = vi.fn()
    const close = vi.fn()
    vi.stubGlobal('open', vi.fn(() => ({ opener: {}, closed: false, location: { replace }, close })))
    const payUrl = 'https://example.test/platba-navrat?t=x'
    api.annualSwitchQuote.mockResolvedValue({
      current_period: 'month', new_period: 'year',
      amount: 6900, monthly_amount: 690, months_charged: 10, saving: 1380,
      currency: 'CZK', period_end: 1_900_000_000, new_period_end: 1_931_536_000,
      quote_token: 'period-quote', expires_at: null,
    })
    api.switchToAnnual.mockRejectedValue({
      response: { data: { error: { code: 'previous_payment_open', message: 'Máte otevřenou platbu.', pay_url: payUrl } } },
    })

    const wrapper = await mountPage()
    await wrapper.find('[data-annual-quote-cta]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-annual-pay-cta]').trigger('click')
    await flushPromises()

    expect(replace).not.toHaveBeenCalled()
    expect(close).toHaveBeenCalled()
    expect(api.waitForCheckout).not.toHaveBeenCalled()
    const link = wrapper.get('[data-annual-checkout-link]')
    expect(link.attributes('href')).toBe(payUrl)
    expect(link.text()).toContain('license.previous_payment_cta')
    expect(wrapper.text()).toContain('Máte otevřenou platbu.')
  })

  it('u zaplaceného ročního předplatného nenabízí prodloužení dopředu', async () => {
    api.status.mockResolvedValue(status('year'))

    const wrapper = await mountPage()

    expect(wrapper.find('[data-annual-switch]').exists()).toBe(false)
    expect(api.annualSwitchQuote).not.toHaveBeenCalled()
  })

  it('bez spočítané ceny se nic nestrhává', async () => {
    const wrapper = await mountPage()

    expect(wrapper.find('[data-annual-pay-cta]').exists()).toBe(false)
    expect(api.switchToAnnual).not.toHaveBeenCalled()
  })
})
