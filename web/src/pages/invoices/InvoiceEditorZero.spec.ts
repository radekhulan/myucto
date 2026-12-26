import { shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'

const api = vi.hoisted(() => ({ issue: vi.fn(), update: vi.fn(), create: vi.fn() }))
vi.mock('@/api/invoices', () => ({ invoicesApi: new Proxy(api, { get: (target, key) =>
  key in target ? Reflect.get(target, key) : () => new Promise(() => {}),
}) }))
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
  form: { advance_paid_amount?: number; parent_invoice_id?: number; invoice_type: string; currency: string; payment_method: string; rounding_mode: string; items: Array<Record<string, unknown>> }
  computed_totals: { amount_to_pay: number }
  isZeroInvoice: boolean
  editedStatus: string
  editedZero: boolean
  submit(): Promise<void>
  postSavedInvoice(invoice: Record<string, unknown>): Promise<void>
  negativeItemHint: string
  hasNonPositiveAmountToPay: boolean
}

async function mountEditor(prices: number[], type = 'invoice', edit = false) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSupplierStore().setAvailable([{ id: 1, is_vat_payer: false } as SupplierBrief], 1, true)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices/:id', component: InvoiceEditor }] })
  await router.push(edit ? '/invoices/42?force=1' : '/invoices/new')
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
    items: prices.map(p => ({ description: 'Služba', quantity: 1, unit: 'ks', unit_price_without_vat: p, vat_rate_id: 0, vat_rate_snapshot: 0 })),
  })
  await wrapper.vm.$nextTick()
  return { wrapper, vm }
}

describe('InvoiceEditor zero invoice', () => {
  it.each([
    ['full price deducted by a negative line', [12000, -12000]],
    ['goods free of charge', [0]],
  ])('allows it by default: %s', async (_name, prices) => {
    const { wrapper, vm } = await mountEditor(prices)
    expect(vm.computed_totals.amount_to_pay).toBe(0)
    expect(vm.isZeroInvoice).toBe(true)
    expect(vm.hasNonPositiveAmountToPay).toBe(false)
    wrapper.unmount()
  })

  it('does not claim the total must stay positive', async () => {
    const on = await mountEditor([12000, -12000])
    expect(on.vm.negativeItemHint).toBe('zeroInvoice.negative_item_hint')
    on.wrapper.unmount()
    const off = await mountEditor([12000, -12000], 'proforma')
    expect(off.vm.negativeItemHint).toBe('invoice.negative_item_hint')
    off.wrapper.unmount()
  })

  it.each([
    ['with a negative result', [892, -1500], 'invoice'],
    ['with only negative lines rounded to zero', [-0.4], 'invoice'],
    ['on a proforma', [12000, -12000], 'proforma'],
  ])('keeps the error %s', async (_name, prices, type) => {
    const { wrapper, vm } = await mountEditor(prices, type)
    expect(vm.isZeroInvoice).toBe(false)
    expect(vm.hasNonPositiveAmountToPay).toBe(true)
    wrapper.unmount()
  })

  it.each([true, false])('confirms only the change from an issued non-zero invoice (previous zero %s)', async zero => {
    const { wrapper, vm } = await mountEditor([12000, -12000], 'invoice', true)
    const prompt = vi.spyOn(window, 'confirm').mockReturnValue(false)
    api.update.mockReset().mockImplementation(() => new Promise(() => {}))
    try {
      vm.editedStatus = 'issued'
      vm.editedZero = zero
      if (!zero) {
        await vm.submit()
        expect(prompt).toHaveBeenCalledWith(expect.stringContaining('zeroInvoice.confirm_edit'))
        expect(api.update).not.toHaveBeenCalled()
        prompt.mockReturnValue(true)
      }
      void vm.submit()
      expect(api.update).toHaveBeenCalledTimes(1)
      expect(api.update.mock.calls[0][0]).toBe(42)
      if (zero) {
        expect(prompt).not.toHaveBeenCalled()
        expect(api.update.mock.calls[0][1]).not.toHaveProperty('confirm_zero_invoice')
      } else {
        expect(api.update.mock.calls[0][1]).toHaveProperty('confirm_zero_invoice', true)
      }
    } finally {
      prompt.mockRestore()
      wrapper.unmount()
    }
  })

  it('requires confirmation to issue a zero invoice when saving and posting', async () => {
    const { wrapper, vm } = await mountEditor([100, -100])
    const prompt = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    const draft = { id: 41, status: 'draft', is_zero_invoice: true, amount_to_pay: 0, currency: 'CZK' }
    api.issue.mockResolvedValue({ ...draft, status: 'paid', nothing_to_post: true })
    try {
      await vm.postSavedInvoice(draft)
      expect(prompt).toHaveBeenCalledWith(expect.stringContaining('zeroInvoice.confirm_issue'))
      expect(api.issue).not.toHaveBeenCalled()
      await vm.postSavedInvoice(draft)
      expect(api.issue).toHaveBeenCalledExactlyOnceWith(41, { confirm_zero_invoice: true })
    } finally {
      prompt.mockRestore()
      wrapper.unmount()
    }
  })

  it('distinguishes advance settlements from a zero invoice', async () => {
    const { wrapper, vm } = await mountEditor([12000, -12000])
    vm.form.items[1].advance_invoice_id = 123
    expect(vm.isZeroInvoice).toBe(false)
    expect(vm.hasNonPositiveAmountToPay).toBe(false)
    vm.form.items[1].advance_invoice_id = null
    vm.form.parent_invoice_id = 123
    expect(vm.isZeroInvoice).toBe(false)
    wrapper.unmount()
  })

  it('does not allow an unlinked advance to masquerade as a zero invoice', async () => {
    const { wrapper, vm } = await mountEditor([12000])
    vm.form.advance_paid_amount = 12000
    expect(vm.isZeroInvoice).toBe(false)
    expect(vm.hasNonPositiveAmountToPay).toBe(true)
    wrapper.unmount()
  })

  it.each([{ manual_price: true }, { description: '' }, { item_kind: 'text' }])('ignores unfinished or text lines: %o', async row => {
    const { wrapper, vm } = await mountEditor([0])
    Object.assign(vm.form.items[0], row)
    expect(vm.isZeroInvoice).toBe(false)
    wrapper.unmount()
  })
})
