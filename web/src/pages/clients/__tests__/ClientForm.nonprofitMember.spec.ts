import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  create: vi.fn(),
  update: vi.fn(),
  get: vi.fn(),
}))

vi.mock('@/api/clients', () => ({
  clientsApi: {
    create: m.create,
    update: m.update,
    get: m.get,
    findDuplicates: vi.fn(async () => []),
    lookupVies: vi.fn(async () => ({ source: 'error' })),
    lookupBank: vi.fn(async () => ({ source: 'error' })),
    lookupAres: vi.fn(async () => ({})),
  },
  TAX_NUMBER_LABELS: {},
}))

vi.mock('@/api/invoices', () => ({ PAYMENT_METHODS: [] }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (d: string | null | undefined) => d ?? '' }))

vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    countries: vi.fn(async () => [{ iso2: 'CZ', name_cs: 'Česko', name_en: 'Czechia' }]),
    currencies: vi.fn(async () => [{ id: 1, code: 'CZK' }]),
  },
}))

vi.mock('@/api/expenseCategories', () => ({ expenseCategoriesApi: { list: vi.fn(async () => []) } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn(async () => []) } }))
vi.mock('@/api/settings', () => ({ settingsApi: { listAvailableBrandingProfiles: vi.fn(async () => []) } }))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ error: vi.fn(), warning: vi.fn(), success: vi.fn() }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: () => false, canWrite: () => false }),
}))
vi.mock('@/composables/useDemoMode', () => ({
  useDemoMode: () => ({ blockDemoMutation: () => false }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'double_entry', country_iso2: 'CZ' } }),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '7' }, query: {}, name: 'client-edit' }),
  useRouter: () => ({ push: vi.fn() }),
  RouterLink: { template: '<a><slot /></a>' },
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

import ClientForm from '../ClientForm.vue'

const client = (extra: Record<string, unknown>) => ({
  id: 7, supplier_id: 5, company_name: 'Synthetic Member', first_name: null, last_name: null, ic: null, dic: null,
  street: '', city: '', zip: '', country_iso2: 'CZ', main_email: null, phone: null, is_customer: true, is_vendor: false,
  simplified_only: false, auto_send_reminders: false, ...extra,
})

describe('ClientForm — člen spolku bez adresy', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('u člena spolku adresa není povinná a formulář to vysvětlí', async () => {
    m.get.mockResolvedValue(client({ is_nonprofit_member: true }))
    const wrapper = mount(ClientForm, { global: { stubs: { EntityDimensionDefaults: true, RouterLink: true } } })
    await flushPromises()
    expect(wrapper.find('[data-test="client-nonprofit-member-hint"]').exists()).toBe(true)
    // Povinné zůstává jen jméno (vyplněné); prázdná ulice, PSČ ani město uložení nezablokují.
    expect(wrapper.findAll('input[required]').filter(i => (i.element as HTMLInputElement).value === '')).toHaveLength(0)
  })

  it('běžný kontakt adresu dál vyžaduje', async () => {
    m.get.mockResolvedValue(client({ is_nonprofit_member: false }))
    const wrapper = mount(ClientForm, { global: { stubs: { EntityDimensionDefaults: true, RouterLink: true } } })
    await flushPromises()
    expect(wrapper.find('[data-test="client-nonprofit-member-hint"]').exists()).toBe(false)
    expect(wrapper.findAll('input[required]').length).toBeGreaterThanOrEqual(3)
  })
})
