import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createI18n } from 'vue-i18n'
import { posApi, type PosCapabilities, type PosReceipt } from '@/api/pos'
import { posPricingApi } from '@/api/posPricing'
import { posTerminalApi } from '@/api/posTerminal'
import type { CashRegister } from '@/api/cash'
import PosCheckout from './PosCheckout.vue'
import PosBuyerPicker from './PosBuyerPicker.vue'
import { emptyDesk, priceCartKey, type PosLine, type PosPricingState } from './posModel'

const state = vi.hoisted(() => ({ is_vat_payer: true }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: 1 }, canRead: (permission: string) => permission === 'clients', canWrite: () => true }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { id: 2, company_name: 'Testovací prodejna', is_vat_payer: state.is_vat_payer } }),
}))
vi.mock('@/stores/sessionSecurity', () => ({ useSessionSecurityStore: () => ({}) }))
vi.mock('@/components/layout/AppBrand.vue', () => ({ default: { template: '<span />' } }))
vi.mock('vue-router', () => ({ RouterLink: { template: '<a><slot /></a>' }, useRoute: () => ({ query: {} }), useRouter: () => ({}) }))
vi.mock('@/composables/useSupplierSwitch', () => ({ useSupplierSwitch: () => ({}) }))
vi.mock('@/api/pos', () => ({ posApi: { capabilities: vi.fn(), vatRates: vi.fn(), registers: vi.fn(), receipt: vi.fn() } }))
vi.mock('@/api/posPricing', () => ({ posPricingApi: { authorize: vi.fn(), complete: vi.fn() } }))
vi.mock('@/api/posTerminal', () => ({ posTerminalApi: { available: vi.fn(), start: vi.fn(), sync: vi.fn() } }))

const i18n = createI18n({ legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false })
const storageKey = 'myucto.pos.v1.1.2'
const product: PosLine = {
  key: 'cart-row', sourceKey: 'bicycle', description: 'Jízdní kolo', code: 'TEST', unit: 'ks',
  unitCents: 1_500_000, vatRate: 21, quantity: 1,
}
const consumerReceipt: PosReceipt = {
  receipt_id: 3,
  invoice: { id: 4, number: 'U001', pdf_url: '/api/invoices/4/pdf', is_consumer_sale: true, is_simplified: false },
  payment: { amount: '15000.00', change_amount: '0.00', intent: null },
  states: { money: 'settled', document: 'paid', eet: 'inactive' },
  public_receipt_url: null,
}
const cash = 'button[data-method="cash"]'
const card = 'button[data-method="card_terminal"]'
const confirmation = '#pos-consumer-sale'
const confirmPayment = '.pos-total button.pos-confirm'

function button(wrapper: VueWrapper, label: string) {
  return wrapper.findAll('button').find(button => button.text() === label)!
}

async function mountCheckout() {
  const wrapper = shallowMount(PosCheckout, { global: { plugins: [i18n] } })
  await flushPromises()
  return wrapper
}

function openCart(line = product, pricing?: PosPricingState) {
  localStorage.setItem(storageKey, JSON.stringify({ ...emptyDesk(), lines: [line], pricing }))
  return mountCheckout()
}

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
  state.is_vat_payer = true
  vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(true)
  vi.spyOn(navigator, 'locks', 'get').mockReturnValue({
    request: async (_key: string, ...args: unknown[]) => {
      const callback = args.at(-1) as (lock: object) => unknown
      return callback({})
    },
  } as LockManager)
  vi.mocked(posApi.vatRates).mockResolvedValue([])
  vi.mocked(posApi.registers).mockResolvedValue([{ id: 5, name: 'Pokladna', currency_code: 'CZK', is_active: true } as CashRegister])
  vi.mocked(posApi.capabilities).mockResolvedValue({
    enabled: false, default_device_id: 6, devices: [{ id: 6, unit_number: 1, code: 'TEST' }],
    mobile_receipt_channels: ['cash', 'card_terminal', 'qr_in_person', 'stored_value'],
  } as PosCapabilities)
  vi.mocked(posTerminalApi.available).mockResolvedValue(false)
})

afterEach(() => {
  vi.restoreAllMocks()
})

describe('Pokladní doklad o zakoupení', () => {
  it('vyžádá potvrzení pro anonymní prodej a zapíše pouze hotovost nebo kartu', async () => {
    const wrapper = await openCart()
    expect(wrapper.get(cash).attributes('disabled')).toBeDefined()
    expect(wrapper.get<HTMLInputElement>(confirmation).element.checked).toBe(false)
    await wrapper.get(confirmation).setValue(true)
    await wrapper.get(cash).trigger('click')
    expect(wrapper.find('button[data-method="qr_in_person"]').exists()).toBe(false)
    expect(wrapper.find('button[data-method="stored_value"]').exists()).toBe(false)
    expect(wrapper.find('[aria-label="pos.split.toggle"]').exists()).toBe(false)
    vi.mocked(posApi.receipt).mockResolvedValueOnce(consumerReceipt)
    await wrapper.get(confirmPayment).trigger('click')
    await flushPromises()
    const [company, body, key] = vi.mocked(posApi.receipt).mock.calls[0]!
    expect(company).toBe(2)
    expect(key).toBeTruthy()
    expect(body).toMatchObject({ channel: 'cash', consumer_sale: true, payment_received: true })
    expect(body).not.toHaveProperty('client_id')
    expect(body).not.toHaveProperty('payment_parts')
    expect(body).not.toHaveProperty('deferred_cash')
    expect(wrapper.get('h2').text()).toBe('pos.consumer_sale.saved')
  })

  it('zruší potvrzení po změně množství, odchodu z platby nebo výpadku připojení', async () => {
    const wrapper = await openCart()
    await wrapper.get(confirmation).setValue(true)
    await wrapper.get('button[aria-label="pos.increase"]').trigger('click')
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>(confirmation).element.checked).toBe(false)
    expect(wrapper.get(card).attributes('disabled')).toBeDefined()
    await wrapper.get(confirmation).setValue(true)
    await wrapper.get(card).trigger('click')
    await button(wrapper, 'pos.back_to_cart').trigger('click')
    expect(wrapper.get<HTMLInputElement>(confirmation).element.checked).toBe(false)
    await wrapper.get(confirmation).setValue(true)
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)
    window.dispatchEvent(new Event('offline'))
    await flushPromises()
    expect(wrapper.find(confirmation).exists()).toBe(false)
    expect(wrapper.get(cash).attributes('disabled')).toBeDefined()
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(true)
    window.dispatchEvent(new Event('online'))
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>(confirmation).element.checked).toBe(false)
  })

  it.each([
    { description: '  VOLNÁ POLOŽKA ' },
    { description: 'Open-price item' },
    { vatRate: 0 },
  ])('vyžádá odběratele u nezpůsobilé položky %o', async (line) => {
    const wrapper = await openCart({ ...product, ...line })
    expect(wrapper.find(confirmation).exists()).toBe(false)
    expect(wrapper.get(cash).attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('pos.consumer_sale.items_required')
    await button(wrapper, 'pos.buyer.choose').trigger('click')
    wrapper.getComponent(PosBuyerPicker).vm.$emit('select', { value: 7, label: 'Testovací odběratel' })
    await flushPromises()
    await wrapper.get(cash).trigger('click')
    vi.mocked(posApi.receipt).mockResolvedValueOnce(consumerReceipt)
    await wrapper.get(confirmPayment).trigger('click')
    await flushPromises()
    expect(posApi.receipt).toHaveBeenCalledWith(2, expect.objectContaining({ client_id: 7, channel: 'cash' }), expect.any(String))
    expect(vi.mocked(posApi.receipt).mock.calls[0]![1]).not.toHaveProperty('consumer_sale')
  })

  it.each([[true, 1_000_000], [false, 1_500_000]] as const)('zachová běžný prodej (plátce %s, částka %i haléřů)', async (vatPayer, amount) => {
    state.is_vat_payer = vatPayer
    const wrapper = await openCart({ ...product, unitCents: amount, vatRate: vatPayer ? 21 : 0 })
    expect(wrapper.find(confirmation).exists()).toBe(false)
    await wrapper.get(cash).trigger('click')
    vi.mocked(posApi.receipt).mockResolvedValueOnce(consumerReceipt)
    await wrapper.get(confirmPayment).trigger('click')
    await flushPromises()
    expect(posApi.receipt).toHaveBeenCalledOnce()
    expect(vi.mocked(posApi.receipt).mock.calls[0]![1]).not.toHaveProperty('consumer_sale')
  })

  it('po ztrátě odpovědi terminálu zachová stejný prodej i klíč pokusu', async () => {
    vi.mocked(posTerminalApi.available).mockResolvedValue(true)
    vi.mocked(posTerminalApi.start)
      .mockRejectedValueOnce(new Error('Spojení přerušeno'))
      .mockResolvedValueOnce({ status: 'pending', key: 'test', amount_cents: 1_500_000, transaction_id: 'TEST-1' })
    vi.mocked(posTerminalApi.sync)
      .mockResolvedValueOnce({ status: 'completed', key: 'test', amount_cents: 1_500_000, transaction_id: 'TEST-1', receipt: consumerReceipt })
    const wrapper = await openCart()
    await wrapper.get(confirmation).setValue(true)
    await wrapper.get(card).trigger('click')
    expect(wrapper.get(confirmPayment).text()).toBe('pos.terminal.start')
    await wrapper.get(confirmPayment).trigger('click')
    await flushPromises()
    const [company, body, key] = vi.mocked(posTerminalApi.start).mock.calls[0]!
    expect(body).toMatchObject({ channel: 'card_terminal', consumer_sale: true })
    expect(body).not.toHaveProperty('client_id')
    expect(JSON.parse(localStorage.getItem(storageKey)!).pending).toMatchObject({ key, body })
    expect(posApi.receipt).not.toHaveBeenCalled()
    await button(wrapper, 'pos.terminal.check').trigger('click')
    await flushPromises()
    expect(posTerminalApi.start).toHaveBeenNthCalledWith(2, company, body, key)
    await button(wrapper, 'pos.terminal.check').trigger('click')
    await flushPromises()
    expect(posTerminalApi.sync).toHaveBeenCalledWith(company, key, undefined, undefined)
    expect(posApi.receipt).not.toHaveBeenCalled()
    expect(wrapper.get('h2').text()).toBe('pos.consumer_sale.saved')
  })

  it('schválí cenovou hladinu jako spotřebitelský prodej a po obnovení dokončí původní nabídku', async () => {
    const now = new Date().toISOString()
    const expiry = new Date(Date.now() + 60_000).toISOString()
    const line = { ...product, stockId: 8, description: 'Jídelní stůl' }
    const quote = {
      token: 'test-quote', expires_at: expiry, price_level_id: 1, price_level_name: 'Maloobchod',
      client_id: null, items: [{ key: line.key, stock_item_id: 8, quantity: '1', description: line.description,
        unit: 'ks', unit_price: '14500.00', list_unit_price: '15000.00', vat_rate: '21', price_source: 'price_level' }],
    }
    vi.mocked(posPricingApi.authorize).mockResolvedValueOnce({
      channel: 'cash', amount: '14500.00', approved_at: now, server_at: now, expires_at: expiry, consumer_sale: true,
    })
    const wrapper = await openCart(line, { quote, cart: priceCartKey([line]) })
    await wrapper.get(confirmation).setValue(true)
    await wrapper.get(cash).trigger('click')
    expect(wrapper.get(confirmPayment).text()).toBe('pos.pricing.authorize')
    await wrapper.get(confirmPayment).trigger('click')
    await flushPromises()
    expect(posPricingApi.authorize).toHaveBeenCalledWith(2, quote.token, 'cash', 6, 5, true)
    expect(posPricingApi.complete).not.toHaveBeenCalled()
    wrapper.unmount()

    vi.mocked(posPricingApi.complete).mockResolvedValueOnce(consumerReceipt)
    const recovered = await mountCheckout()
    expect(recovered.find(confirmation).exists()).toBe(false)
    await recovered.get(cash).trigger('click')
    await recovered.get(confirmPayment).trigger('click')
    await flushPromises()
    expect(posPricingApi.complete).toHaveBeenCalledWith(2, quote.token, expect.objectContaining({ confirmed_amount: '14500.00' }))
    expect(vi.mocked(posPricingApi.complete).mock.calls[0]![2]).not.toHaveProperty('consumer_sale')
    expect(posApi.receipt).not.toHaveBeenCalled()
    expect(recovered.get('h2').text()).toBe('pos.consumer_sale.saved')
  })
})
