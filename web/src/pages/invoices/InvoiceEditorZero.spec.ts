import { shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'

vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: () => new Promise(() => {}),
    currencies: vi.fn(),
    units: vi.fn(),
  },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn() } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn() } }))

import InvoiceEditor from './InvoiceEditor.vue'

type Vm = {
  form: { invoice_type: string; currency: string; payment_method: string; rounding_mode: string; items: Array<Record<string, unknown>> }
  computed_totals: { amount_to_pay: number }
  isZeroInvoice: boolean
  negativeItemHint: string
  hasNonPositiveAmountToPay: boolean
}

async function mountEditor(allowZero: boolean, prices: number[], type = 'invoice') {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSupplierStore().setAvailable([{ id: 1, is_vat_payer: false, allow_zero_invoices: allowZero } as SupplierBrief], 1, true)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices/new', component: InvoiceEditor }] })
  await router.push('/invoices/new')
  await router.isReady()
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
    },
  })
  const vm = wrapper.vm as unknown as Vm
  Object.assign(vm.form, {
    invoice_type: type,
    currency: 'CZK',
    payment_method: 'cash',
    rounding_mode: 'auto',
    items: prices.map(p => ({ quantity: 1, unit: 'ks', unit_price_without_vat: p, vat_rate_id: 0, vat_rate_snapshot: 0 })),
  })
  await wrapper.vm.$nextTick()
  return { wrapper, vm }
}

describe('InvoiceEditor zero invoice', () => {
  it.each([
    ['full price deducted by a negative line', [12000, -12000]],
    ['goods free of charge', [0]],
  ])('allows it when the supplier enabled it: %s', async (_name, prices) => {
    const { wrapper, vm } = await mountEditor(true, prices)
    expect(vm.computed_totals.amount_to_pay).toBe(0)
    expect(vm.isZeroInvoice).toBe(true)
    expect(vm.hasNonPositiveAmountToPay).toBe(false)
    wrapper.unmount()
  })

  it('does not claim the total must stay positive', async () => {
    const on = await mountEditor(true, [12000, -12000])
    expect(on.vm.negativeItemHint).toBe('zeroInvoice.negative_item_hint')
    on.wrapper.unmount()
    const off = await mountEditor(false, [12000, -12000])
    expect(off.vm.negativeItemHint).toBe('invoice.negative_item_hint')
    off.wrapper.unmount()
  })

  it.each([
    ['without the supplier switch', false, [12000, -12000], 'invoice'],
    ['with a negative result', true, [892, -1500], 'invoice'],
    ['with only negative lines rounded to zero', true, [-0.4], 'invoice'],
    ['on a proforma', true, [12000, -12000], 'proforma'],
  ])('keeps the error %s', async (_name, allowed, prices, type) => {
    const { wrapper, vm } = await mountEditor(allowed, prices, type)
    expect(vm.isZeroInvoice).toBe(false)
    expect(vm.hasNonPositiveAmountToPay).toBe(true)
    wrapper.unmount()
  })
})
