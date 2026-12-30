/**
 * Změna rozsahu u zrušeného, ale zaplaceného předplatného (typicky ročně
 * fakturou, bez uložené karty).
 *
 * ⚠️ Obrazovka dřív změny nabízela jen běžícímu předplatnému s kartou.
 * Zákazník placený fakturou tak nemohl přidat uživatele ani změnit tarif,
 * i když licenční server změnu umí prodat jednorázovou platbou kartou.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive, ref } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const auth = reactive({
  isSuperadmin: true,
  isManagedInstallation: false,
  license: null as { payroll_enabled: boolean, payroll_tier: string | null, payroll_users_licensed: number } | null,
  refresh: vi.fn(async () => undefined),
})

const supplier = reactive({ currentSupplier: { id: 1, payroll_enabled: false } })

const api = {
  status: vi.fn(),
  completePurchase: vi.fn(),
  startPurchase: vi.fn(),
  resumePendingChanges: vi.fn(async () => []),
  supportLink: vi.fn(),
  cancelRenewal: vi.fn(),
  resumeRenewal: vi.fn(),
  upgradeQuote: vi.fn(),
  upgrade: vi.fn(),
  tierQuote: vi.fn(),
  changeTier: vi.fn(),
  payrollQuote: vi.fn(),
  changePayroll: vi.fn(),
  payrollPaymentRetry: vi.fn(),
  waitForChange: vi.fn(),
  waitForCheckout: vi.fn(),
}

vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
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

const FUTURE = Math.floor(Date.now() / 1000) + 200 * 86400
const PAST = Math.floor(Date.now() / 1000) - 86400
const PAY_URL = 'https://myucto.cz/platba-navrat?t=zmena'
const MESSAGE = 'Předplatné nemá uloženou platební kartu, změnu proto zaplatíte jednorázově kartou. Otevřete odkaz k platbě.'

function status(subscription: Record<string, unknown> | null) {
  return {
    state: 'active',
    instance_id: '123e4567-e89b-42d3-a456-426614174000',
    tier: 'single',
    max_companies: 1,
    users_licensed: 1,
    users_active: 1,
    companies_active: 1,
    valid_until: FUTURE,
    trial_ends_at: null,
    overage_deadline: null,
    perpetual: false,
    commercial_features: true,
    tier_commercial: true,
    license_key_masked: 'MYU-…-AAAA',
    last_check_at: null,
    last_check_ok: true,
    buy_url: 'https://shop.example.test/objednavka',
    payroll_enabled: false,
    payroll_max_employees: null,
    payroll_employees_active: 0,
    payroll_users_active: 0,
    payroll_users_licensed: 1,
    subscription,
    company: { name: '', ic: '', dic: '', street: '', city: '', zip: '', email: '' },
  }
}

const checkoutTab = { opener: {} as unknown, closed: false, location: { replace: vi.fn() }, close: vi.fn() }

const invoicePaid = (over: Record<string, unknown> = {}) => ({
  state: 'cancelled',
  period: 'year',
  auto_renew: false,
  next_charge_at: null,
  cancelled_at: null,
  valid_until: FUTURE,
  resumable: false,
  comped: false,
  ...over,
})

function cardPaymentRequired(): unknown {
  return {
    response: {
      data: { error: { code: 'card_payment_required', message: MESSAGE, pay_url: PAY_URL, order_id: '77' } },
    },
  }
}

async function mountPage() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/activation/purchase', component: { template: '<div />' } },
      { path: '/activation/license', component: { template: '<div />' } },
      { path: '/activation/terms', component: { template: '<div />' } },
      { path: '/admin/settings', component: { template: '<div />' } },
      { path: '/hosting', component: { template: '<div />' } },
    ],
  })
  await router.push('/activation/purchase')
  await router.isReady()
  const wrapper = mount(Zakoupeni, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  window.history.replaceState({}, '', '/activation/purchase')
  vi.stubGlobal('confirm', () => true)
  checkoutTab.location.replace.mockClear()
  vi.stubGlobal('open', vi.fn(() => checkoutTab))
  auth.isSuperadmin = true
  auth.license = null
  supplier.currentSupplier.payroll_enabled = false
  auth.refresh.mockClear()
  for (const fn of Object.values(api)) fn.mockReset()
  api.resumePendingChanges.mockResolvedValue([])
  api.payrollPaymentRetry.mockResolvedValue(null)
  api.waitForCheckout.mockReturnValue(new Promise(() => {}))
  api.upgradeQuote.mockResolvedValue({
    current_users: 1,
    new_users: 3,
    amount: 430,
    currency: 'CZK',
    period_end: null,
    quote_token: 'q-users',
    expires_at: null,
    scheduled: false,
    effective_at: null,
  })
  api.tierQuote.mockResolvedValue({
    new_tier: 'multi10',
    amount: 900,
    currency: 'CZK',
    quote_token: 'q-tier',
    scheduled: false,
    effective_at: null,
  })
})

it.each([
  { scenario: 'bez nového výpočtu', requote: false },
  { scenario: 'po přepočtu nabídky', requote: true },
])('denní limit GoPay nabídne jednorázovou platbu a po úhradě obnoví licenci ($scenario)', async ({ requote }) => {
  const subscription = invoicePaid({ state: 'active', auto_renew: true })
  const message = 'GoPay dosáhl denního limitu automatických plateb.'
  api.status.mockResolvedValue(status(subscription))
  api.upgrade.mockRejectedValue({
    response: { data: { error: { code: 'recurrence_daily_limit', message, pay_url: PAY_URL, order_id: '42' } } },
  })
  const renewed = { ...status(subscription), users_licensed: 3 }
  let apply = () => {}
  api.waitForCheckout.mockReturnValue(new Promise(resolve => {
    apply = () => resolve({ applied: true, license: renewed })
  }))

  const wrapper = await mountPage()
  await wrapper.get('#upgrade input').setValue('3')
  await wrapper.get('#upgrade button').trigger('click')
  await flushPromises()
  await wrapper.get('#upgrade .mt-4 button').trigger('click')
  await flushPromises()

  const notice = wrapper.get('#upgrade [data-change-card-payment="required"]')
  const noticeText = notice.text()
  expect(notice.text()).not.toContain('license.card_payment_hint')
  const cta = notice.get('[data-change-card-payment-cta]')
  expect(cta.attributes('href')).toBe(PAY_URL)
  expect(cta.text()).toContain('license.card_payment_cta')
  expect(api.waitForCheckout).toHaveBeenCalledWith('42')

  if (requote) {
    await wrapper.get('#upgrade input').setValue('4')
    await wrapper.get('#upgrade button').trigger('click')
    await flushPromises()
    expect(api.upgradeQuote).toHaveBeenLastCalledWith(4)
  }

  apply()
  await flushPromises()
  expect(wrapper.find('[data-change-card-payment-cta]').exists()).toBe(false)
  const users = wrapper.findAll('dt').find(label => label.text() === 'license.users')
  expect(users?.element.nextElementSibling?.textContent?.trim()).toBe('1 / 3')
  expect(auth.refresh).toHaveBeenCalledTimes(1)
  expect(noticeText).toContain('license.recurrence_daily_limit')
  if (requote) {
    expect((wrapper.get('#upgrade input').element as HTMLInputElement).value).toBe('4')
    expect(wrapper.find('#upgrade .mt-4 button').exists()).toBe(true)
  } else {
    expect(wrapper.get('#upgrade').text()).toContain('license.upgrade_success')
  }
})

describe('zrušené, ale zaplacené předplatné', () => {
  it('nabídne změnu uživatelů, tarifu i Mezd', async () => {
    api.status.mockResolvedValue(status(invoicePaid()))

    const wrapper = await mountPage()

    expect(wrapper.find('#upgrade').exists()).toBe(true)
    expect(wrapper.find('#tier-change').exists()).toBe(true)
    expect(wrapper.get('#payroll-addon').text()).not.toContain('license.payroll_needs_purchase')
  })

  it('přechod na roční ani obnovu nenabízí', async () => {
    api.status.mockResolvedValue(status(invoicePaid({ period: 'month' })))

    const wrapper = await mountPage()

    expect(wrapper.find('[data-annual-switch]').exists()).toBe(false)
    expect(wrapper.find('[data-renewal-resume-cta]').exists()).toBe(false)
  })

  it('po konci zaplaceného období změny nenabízí', async () => {
    api.status.mockResolvedValue(status(invoicePaid({ valid_until: PAST })))

    const wrapper = await mountPage()

    expect(wrapper.find('#upgrade').exists()).toBe(false)
    expect(wrapper.find('#tier-change').exists()).toBe(false)
  })

  it('přidělenému předplatnému změny nenabízí', async () => {
    api.status.mockResolvedValue(status(invoicePaid({ comped: true })))

    const wrapper = await mountPage()

    expect(wrapper.find('#upgrade').exists()).toBe(false)
  })

  it('navýšení bez karty nabídne zaplatit kartou přes odkaz serveru', async () => {
    api.status.mockResolvedValue(status(invoicePaid()))
    api.upgrade.mockRejectedValue(cardPaymentRequired())

    const wrapper = await mountPage()
    await wrapper.get('#upgrade input').setValue('3')
    await wrapper.get('#upgrade button').trigger('click')
    await flushPromises()
    await wrapper.get('#upgrade .mt-4 button').trigger('click')
    await flushPromises()

    const notice = wrapper.get('#upgrade [data-change-card-payment="required"]')
    expect(notice.text()).toContain(MESSAGE)
    const cta = notice.get('[data-change-card-payment-cta]')
    expect(cta.attributes('href')).toBe(PAY_URL)
    expect(cta.text()).toContain('license.card_payment_cta')
    expect(notice.text()).toContain('license.card_payment_hint')
  })

  it('změna tarifu bez karty nabídne zaplatit kartou', async () => {
    api.status.mockResolvedValue(status(invoicePaid()))
    api.changeTier.mockRejectedValue(cardPaymentRequired())

    const wrapper = await mountPage()
    await wrapper.get('#tier-change select').setValue('multi10')
    await wrapper.get('#tier-change button').trigger('click')
    await flushPromises()
    await wrapper.get('#tier-change .mt-4 button').trigger('click')
    await flushPromises()

    expect(wrapper.get('#tier-change [data-change-card-payment-cta]').attributes('href')).toBe(PAY_URL)
  })

  it('změna tarifu po zaplacení na bráně zobrazí potvrzení', async () => {
    api.status.mockResolvedValue(status(invoicePaid()))
    api.changeTier.mockRejectedValue(cardPaymentRequired())
    let paid!: (value: unknown) => void
    api.waitForCheckout.mockReturnValue(new Promise(done => { paid = done }))

    const wrapper = await mountPage()
    await wrapper.get('#tier-change select').setValue('multi10')
    await wrapper.get('#tier-change button').trigger('click')
    await flushPromises()
    await wrapper.get('#tier-change .mt-4 button').trigger('click')
    await flushPromises()
    expect(checkoutTab.location.replace).toHaveBeenCalledWith(PAY_URL)
    expect(api.waitForCheckout).toHaveBeenCalledWith('77')

    paid({ applied: true, license: { ...status(invoicePaid()), tier: 'multi10' } })
    await flushPromises()
    expect(wrapper.find('#tier-change [data-change-card-payment-cta]').exists()).toBe(false)
    expect(wrapper.get('#tier-change').text()).toContain('license.tier_change_success')
  })

  it('odmítnutá uložená karta nabídne jinou kartu, ne platbu bez karty', async () => {
    api.status.mockResolvedValue(status({ ...invoicePaid(), state: 'active', auto_renew: true }))
    api.upgrade.mockRejectedValue({
      response: { data: { error: { code: 'charge_failed', message: 'Karta neprošla.', pay_url: PAY_URL } } },
    })

    const wrapper = await mountPage()
    await wrapper.get('#upgrade button').trigger('click')
    await flushPromises()
    await wrapper.get('#upgrade .mt-4 button').trigger('click')
    await flushPromises()

    const notice = wrapper.get('#upgrade [data-change-card-payment="declined"]')
    expect(notice.get('[data-change-card-payment-cta]').text()).toContain('license.pay_other_card_cta')
  })

  it.each(['při potvrzení', 'po ověření stavu'])('nabídne doplacení mezd při zamítnutí %s a po úhradě zobrazí druhé místo', async (when) => {
    const subscription = when === 'po ověření stavu' ? invoicePaid({ state: 'active', auto_renew: true }) : invoicePaid()
    const initial = { ...status(subscription), payroll_enabled: true, payroll_users_active: 1 }
    api.status.mockResolvedValue(initial)
    api.payrollQuote.mockResolvedValue({ new_enabled: true, amount: 278.1, currency: 'CZK', quote_token: 'q-payroll' })
    if (when === 'po ověření stavu') {
      api.changePayroll.mockResolvedValue({ pending: true, order_id: '232', pay_url: PAY_URL, state: initial })
      api.waitForChange.mockResolvedValue({ order_id: '232', state: 'failed', applied: false })
    } else {
      api.changePayroll.mockRejectedValue({
        response: { data: { error: { code: 'charge_failed', message: 'Karta neprošla.', pay_url: PAY_URL, order_id: '232' } } },
      })
    }
    let resolve!: (value: unknown) => void
    const promise = new Promise<unknown>((done) => { resolve = done })
    api.waitForCheckout.mockReturnValue(promise)

    const wrapper = await mountPage()
    const payroll = wrapper.get('#payroll-addon')
    await payroll.findAll('input[type="number"]')[1]!.setValue('2')
    await payroll.get('button').trigger('click')
    await flushPromises()
    await payroll.findAll('button').find(button => /license\.(pay_once|upgrade_pay)_cta/.test(button.text()))!.trigger('click')
    await flushPromises()

    expect(payroll.get('[data-change-card-payment-cta]').attributes('href')).toBe(PAY_URL)
    expect(payroll.text()).not.toContain('license.change_pending')
    if (when === 'po ověření stavu') expect(payroll.text()).toContain('license.payroll_payment_failed')
    expect(api.waitForCheckout).toHaveBeenCalledWith('232')
    resolve({ applied: true, license: { ...initial, payroll_users_licensed: 2 } })
    await flushPromises()
    expect(payroll.find('[data-change-card-payment-cta]').exists()).toBe(false)
    expect(payroll.text()).toContain('1 / 2')
    expect(payroll.text()).toContain('license.payroll_change_success')
    expect(api.changePayroll).toHaveBeenCalledTimes(1)
  })

  it.each([
    { max: 50, active: 10, value: '50', sent: 50 },
    { max: 25, active: 30, value: '30', sent: 30 },
    { max: null, active: 10, value: '', sent: null },
  ])('změna uživatelů mezd zachová zaplacené pásmo $max', async ({ max, active, value, sent }) => {
    api.status.mockResolvedValue({
      ...status(invoicePaid({ state: 'active', auto_renew: true })),
      payroll_enabled: true, payroll_max_employees: max, payroll_employees_active: active, payroll_users_active: 1,
    })
    api.payrollQuote.mockResolvedValue({ new_enabled: true, new_max_employees: max, amount: 100, currency: 'CZK', quote_token: 'q', scheduled: false })
    api.changePayroll.mockRejectedValue(new Error('x'))
    const wrapper = await mountPage()
    const payroll = wrapper.get('#payroll-addon')
    const [employees, users] = payroll.findAll('input[type="number"]')
    expect((employees!.element as HTMLInputElement).value).toBe(value)
    await users!.setValue('2')
    await payroll.get('button').trigger('click')
    await flushPromises()
    expect(api.payrollQuote).toHaveBeenCalledWith(true, sent, 2)
    expect(payroll.find('[data-test="payroll-new-scope"]').exists()).toBe(true)
    await payroll.findAll('button').find(button => /license\.(pay_once|upgrade_pay)_cta/.test(button.text()))!.trigger('click')
    await flushPromises()
    expect(api.changePayroll).toHaveBeenCalledWith(true, 'q', sent, 2)
  })

  it('prázdný počet zaměstnanců u omezeného pásma cenu nespočítá', async () => {
    api.status.mockResolvedValue({
      ...status(invoicePaid({ state: 'active', auto_renew: true })),
      payroll_enabled: true, payroll_max_employees: 50, payroll_employees_active: 10,
    })
    const wrapper = await mountPage()
    const payroll = wrapper.get('#payroll-addon')
    await payroll.findAll('input[type="number"]')[0]!.setValue('')
    expect(payroll.text()).toContain('license.payroll_target_invalid')
    expect(payroll.get('button').attributes('disabled')).toBeDefined()
  })

  it.each([
    { enabled: true, text: 'license.payroll_reduce_scheduled', not: 'license.payroll_disable_scheduled' },
    { enabled: false, text: 'license.payroll_disable_scheduled', not: 'license.payroll_reduce_scheduled' },
  ])('odliší snížení rozsahu od vypnutí mezd ($enabled)', async ({ enabled, text, not }) => {
    api.status.mockResolvedValue({
      ...status(invoicePaid({ state: 'active', auto_renew: true })),
      payroll_enabled: true, payroll_max_employees: 25, payroll_users_licensed: 3,
    })
    api.payrollQuote.mockResolvedValue({ new_enabled: enabled, new_max_employees: enabled ? 25 : null, amount: 0, recurring_delta: -100, currency: 'CZK', quote_token: 'q', scheduled: true })
    const wrapper = await mountPage()
    const payroll = wrapper.get('#payroll-addon')
    await payroll.findAll('button')[enabled ? 0 : 1]!.trigger('click')
    await flushPromises()
    expect(payroll.text()).toContain(text)
    expect(payroll.text()).not.toContain(not)
  })

  it.each(['uživatelé', 'tarif', 'mzdy'])('běžící předplatné bez karty: %s zaplatí novou kartou a ta se uloží', async (kind) => {
    api.status.mockResolvedValue({
      ...status(invoicePaid({ state: 'active', auto_renew: true, card_on_file: false })),
      payroll_enabled: true, payroll_max_employees: 25, payroll_users_active: 1,
    })
    api.payrollQuote.mockResolvedValue({ new_enabled: true, new_max_employees: 25, amount: 100, currency: 'CZK', quote_token: 'q', scheduled: false })
    api.upgrade.mockRejectedValue(cardPaymentRequired())
    api.changeTier.mockRejectedValue(cardPaymentRequired())
    api.changePayroll.mockRejectedValue(cardPaymentRequired())
    const wrapper = await mountPage()
    expect(wrapper.text()).toContain('license.renewal_no_card_desc')
    expect(wrapper.text()).not.toContain('license.renewal_on_desc')
    const section = wrapper.get({ uživatelé: '#upgrade', tarif: '#tier-change', mzdy: '#payroll-addon' }[kind]!)
    if (kind === 'tarif') await section.get('select').setValue('multi10')
    await section.get('button').trigger('click')
    await flushPromises()
    const pay = section.findAll('button').find(button => button.text().includes('license.pay_once_cta'))!
    expect(section.text()).not.toContain('license.upgrade_pay_cta')
    await pay.trigger('click')
    await flushPromises()
    expect(checkoutTab.location.replace).toHaveBeenCalledWith(PAY_URL)
    expect(section.text()).toContain('license.card_payment_saved_hint')
    expect(section.text()).not.toContain('license.card_payment_hint')
  })

  it.each([undefined, true])('s uloženou kartou (%s) se dál strhává z ní', async (card) => {
    api.status.mockResolvedValue(status(invoicePaid({ state: 'active', auto_renew: true, card_on_file: card })))
    const wrapper = await mountPage()
    await wrapper.get('#upgrade button').trigger('click')
    await flushPromises()
    expect(wrapper.get('#upgrade').text()).toContain('license.upgrade_pay_cta')
  })

  it('po návratu na Zakoupení nabídne existující doplatek bez nové objednávky', async () => {
    api.status.mockResolvedValue({ ...status(invoicePaid({ state: 'active', auto_renew: true })), payroll_enabled: true })
    api.payrollPaymentRetry.mockResolvedValue({ order_id: '232', pay_url: PAY_URL })
    api.waitForCheckout.mockResolvedValue({ order_id: '232', state: 'failed', applied: false })

    const wrapper = await mountPage()
    const payroll = wrapper.get('#payroll-addon')

    expect(payroll.text()).toContain('license.payroll_payment_failed')
    const button = payroll.get('[data-change-card-payment-cta]')
    expect(button.text()).toContain('license.pay_other_card_cta')
    expect(button.attributes('href')).toBe(PAY_URL)
    expect(api.changePayroll).not.toHaveBeenCalled()
  })

  it('po úhradě mimo aplikaci obnoví mzdová oprávnění a odkáže na zapnutí mezd ve firmě', async () => {
    auth.license = { payroll_enabled: false, payroll_tier: null, payroll_users_licensed: 0 }
    api.status.mockResolvedValue({
      ...status(invoicePaid({ state: 'active', auto_renew: true })),
      payroll_features: true,
      payroll_enabled: true,
      payroll_tier: 'up_to_25',
      payroll_max_employees: 25,
    })

    const wrapper = await mountPage()
    const payroll = wrapper.get('#payroll-addon')
    expect(api.status).toHaveBeenCalledWith(undefined, true)
    expect(auth.refresh).toHaveBeenCalledOnce()
    expect(api.changePayroll).not.toHaveBeenCalled()
    expect(payroll.get('a[href="/admin/settings?tab=accounting"]').text()).toBe('license.payroll_company_setup_cta')

    supplier.currentSupplier.payroll_enabled = true
    await flushPromises()
    expect(payroll.find('a[href="/admin/settings?tab=accounting"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
