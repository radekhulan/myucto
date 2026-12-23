import { describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'

// Popis faktury ve šabloně (#522): nepovinné pole s placeholdery období. Prázdné se
// posílá jako null, vyplněné beze změny tokenů (vyhodnotí je až generování faktury).

const m = vi.hoisted(() => ({
  tagsEnabled: false,
  create: vi.fn(),
  fromInvoice: undefined as string | undefined,
}))

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/recurring', () => ({ recurringApi: emptyApi({ create: m.create }) }))
vi.mock('@/api/invoices', () => ({
  invoicesApi: { get: vi.fn().mockResolvedValue({
    client_id: 4, client_company_name: 'Syntetická firma', invoice_type: 'invoice',
    currency_id: 1, language: 'cs', payment_method: 'card_online', items: [],
  }) },
}))
vi.mock('@/api/clients', () => ({ clientsApi: emptyApi({ list: vi.fn().mockResolvedValue({ data: [], meta: {} }) }) }))
vi.mock('@/api/projects', () => ({ projectsApi: emptyApi() }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: emptyApi() }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: emptyApi() }))
vi.mock('@/api/priceList', () => ({ priceListApi: emptyApi({ list: vi.fn().mockResolvedValue({ data: [] }) }) }))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi() }))
vi.mock('@/api/client', () => ({
  api: { get: vi.fn().mockResolvedValue({ data: [] }), post: vi.fn().mockResolvedValue({ data: {} }) },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: () => true,
    isClientRole: false,
    isSuperadmin: false,
    hasCommercialFeatures: true,
    user: { id: 1 },
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({
    currentSupplierId: 1,
    currentSupplier: { id: 1, is_vat_payer: true, accounting_mode: 'tax_evidence', tags_enabled: m.tagsEnabled },
  }),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: {}, query: { from_invoice: m.fromInvoice } }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', async importOriginal => {
  const { ref } = await import('vue')
  return {
    ...await importOriginal<typeof import('vue-i18n')>(),
    useI18n: () => ({ t: (key: string) => key, tm: () => [], rt: (v: unknown) => String(v), te: () => false, locale: ref('cs') }),
  }
})

import RecurringForm from '../RecurringForm.vue'

interface FormVm {
  form: {
    client_id: number | null
    name: string
    invoice_description: string
    payment_method: string
    items: Array<Record<string, unknown>>
  }
  submit: () => Promise<void>
}

async function submitWith(description: string) {
  m.create.mockReset().mockResolvedValue({ id: 3 })
  const wrapper = shallowMount(RecurringForm)
  await flushPromises()
  const vm = wrapper.vm as unknown as FormVm
  expect(wrapper.find('[data-test="recurring-invoice-description"]').exists()).toBe(true)
  vm.form.client_id = 4
  vm.form.name = 'Hosting'
  vm.form.items = [{ item_kind: 'standard', description: 'Hosting', quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_id: 1 }]
  await wrapper.get('[data-test="recurring-invoice-description"]').setValue(description)
  await vm.submit()
  await flushPromises()
  wrapper.unmount()
  return m.create.mock.calls[0]?.[0] as Record<string, unknown> | undefined
}

describe('RecurringForm.vue - popis faktury', () => {
  it('pošle popis s placeholdery beze změny', async () => {
    expect((await submitWith(' Hosting {MMMM} {YYYY} '))?.invoice_description).toBe('Hosting {MMMM} {YYYY}')
  })

  it('zachová platební bránu při vytvoření šablony z faktury', async () => {
    m.fromInvoice = '42'
    try {
      expect((await submitWith('Hosting'))?.payment_method).toBe('card_online')
    } finally {
      m.fromInvoice = undefined
    }
  })

  it('prázdný popis pošle jako null', async () => {
    expect((await submitWith(''))?.invoice_description).toBeNull()
  })
})
