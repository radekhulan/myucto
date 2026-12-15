import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { invoicesApi, type Invoice } from '@/api/invoices'
import { useSupplierStore } from '@/stores/supplier'

vi.mock('@/api/clients', () => ({ clientsApi: { get: vi.fn().mockResolvedValue({ id: 8, company_name: 'Test' }) } }))
vi.mock('@/api/projects', () => ({ projectsApi: { listForClient: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/preferences', () => ({
  preferencesApi: { getPreferences: vi.fn().mockResolvedValue({}), listFilters: vi.fn().mockResolvedValue([]) },
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: vi.fn().mockResolvedValue([]),
    currencies: vi.fn().mockResolvedValue([{ id: 1, code: 'CZK', is_default: true }]),
    units: vi.fn().mockResolvedValue([]),
  },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/priceList', () => ({ priceListApi: { list: vi.fn().mockResolvedValue({ data: [] }) } }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/invoices', async importOriginal => {
  const actual = await importOriginal<typeof import('@/api/invoices')>()
  return {
    ...actual,
    invoicesApi: {
      ...actual.invoicesApi,
      get: vi.fn(),
      getWorkReport: vi.fn().mockResolvedValue(null),
      listAttachments: vi.fn().mockResolvedValue([]),
      previewVarsymbol: vi.fn().mockResolvedValue({ varsymbol: '123', has_template: true }),
    },
  }
})

import InvoiceEditor from './InvoiceEditor.vue'

async function mountReceipt(isVatPayer: boolean, isIdentified = false, invoice?: Invoice) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/invoices/new', component: InvoiceEditor },
      { path: '/invoices/:id/edit', component: InvoiceEditor },
    ],
  })
  if (invoice) vi.mocked(invoicesApi.get).mockResolvedValue(invoice)
  await router.push(invoice ? `/invoices/${invoice.id}/edit?force=1` : '/invoices/new?simplified=1')
  const pinia = createPinia()
  useSupplierStore(pinia).setAvailable([{
    id: 1,
    is_vat_payer: isVatPayer,
    is_identified: isIdentified,
  } as SupplierBrief], 1)

  const i18n = createI18n({
    legacy: false,
    locale: 'cs',
    missingWarn: false,
    fallbackWarn: false,
    messages: {
      cs: {
        invoice: {
          receipt_banner_non_payer: 'Doklad o prodeji bez údajů odběratele.',
          receipt_banner_text: 'Limit {limit}',
          simplified_blocked_limit: 'Limit {limit}, celkem {total}',
        },
      },
    },
  })
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, i18n],
      directives: { math: {} },
    },
  })
  await flushPromises()
  const vm = wrapper.vm as unknown as {
    form: {
      is_simplified: boolean
      client_id: number | null
      payment_method: string
      prices_include_vat: boolean
      reverse_charge: boolean
      tax_date: string
      currency: string
      exchange_rate: number | null
      items: Array<Record<string, unknown>>
    }
    simplifiedBlockedReason: string | null
  }
  return { wrapper, vm }
}

function setAmount(form: Awaited<ReturnType<typeof mountReceipt>>['vm']['form'], amount: number) {
  form.items = [{ description: 'Kolo', quantity: 1, unit_price_without_vat: amount, vat_rate_id: null }]
}

describe('Účtenka v editoru faktury', () => {
  it('neplátci předvolí hotovost bez odběratele a bez limitu DPH', async () => {
    const { wrapper, vm } = await mountReceipt(false)
    expect(vm.form).toMatchObject({
      is_simplified: true,
      client_id: null,
      payment_method: 'cash',
      prices_include_vat: false,
    })

    setAmount(vm.form, 12000)
    expect(vm.simplifiedBlockedReason).toBeNull()
    const banner = wrapper.get('[data-test="receipt-banner"]')
    expect(banner.text()).toContain('Doklad o prodeji bez údajů odběratele.')
    expect(banner.text()).not.toContain('Limit')

    await banner.get('button').trigger('click')
    expect(vm.form.is_simplified).toBe(false)
    wrapper.unmount()
  })

  it('plátci zobrazí zákonný limit v Kč a přepočítá známou cizoměnovou částku', async () => {
    const { wrapper, vm } = await mountReceipt(true)
    expect(vm.form.prices_include_vat).toBe(true)
    vm.form.currency = 'EUR'
    vm.form.exchange_rate = 25

    setAmount(vm.form, 400)
    expect(vm.simplifiedBlockedReason).toBeNull()
    setAmount(vm.form, 500)
    expect(vm.simplifiedBlockedReason).toMatch(/10\s000.*Kč.*12\s500.*Kč/)
    await wrapper.vm.$nextTick()
    expect(wrapper.get('[data-test="receipt-banner"]').text()).toMatch(/10\s000.*Kč/)

    vm.form.exchange_rate = null
    setAmount(vm.form, 11000)
    expect(vm.simplifiedBlockedReason).toBeNull()
    wrapper.unmount()
  })

  it('přenos daňové povinnosti zůstane identifikované osobě k dispozici s upozorněním na neslučitelný příznak', async () => {
    const { wrapper, vm } = await mountReceipt(false, true)
    vm.form.reverse_charge = true
    setAmount(vm.form, 500)
    expect(vm.simplifiedBlockedReason).toBe('invoice.simplified_blocked_reverse_charge')
    expect(vm.form.reverse_charge).toBe(true)
    wrapper.unmount()
  })

  it('při přepnutí vystavené faktury upozorní na možnou změnu číselné řady', async () => {
    const { wrapper, vm } = await mountReceipt(true, false, {
      id: 33, status: 'issued', invoice_type: 'invoice', varsymbol: 'TEST-31',
      issue_date: '2026-07-01', tax_date: '2026-07-01', due_date: '2026-07-01',
      currency: 'CZK', currency_id: 1, client_id: 8, is_simplified: false,
      items: [], supplier_snapshot: '{"is_vat_payer":true}',
    } as unknown as Invoice)
    const hint = () => wrapper.text().includes('invoice.simplified_series_change')
    expect(hint()).toBe(false)
    vm.form.is_simplified = true
    await flushPromises()
    expect(hint()).toBe(true)
    vm.form.is_simplified = false
    await flushPromises()
    expect(hint()).toBe(false)
    wrapper.unmount()
  })

  it('u vystaveného dokladu použije historický údaj k rozhodnému dni', async () => {
    const { wrapper, vm } = await mountReceipt(false, false, {
      id: 23,
      status: 'issued',
      invoice_type: 'invoice',
      issue_date: '2026-07-01',
      tax_date: '2026-06-30',
      due_date: '2026-07-01',
      currency: 'EUR',
      currency_id: 2,
      exchange_rate: 25,
      client_id: 8,
      client_is_walk_in: true,
      advance_paid_amount: 0,
      reverse_charge: false,
      is_simplified: true,
      items: [],
      supplier_snapshot: '{"is_vat_payer":true,"is_identified":false}',
    } as unknown as Invoice)
    setAmount(vm.form, 480)
    expect(vm.simplifiedBlockedReason).toMatch(/12\s000.*Kč/)

    vm.form.tax_date = '2026-07-01'
    expect(vm.simplifiedBlockedReason).toBeNull()
    vm.form.currency = 'USD'
    expect(vm.form.exchange_rate).toBeNull()
    wrapper.unmount()
  })
})
