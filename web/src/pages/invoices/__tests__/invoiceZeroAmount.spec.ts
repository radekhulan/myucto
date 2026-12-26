import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { ActionItem } from '@/components/ui/ActionBar.vue'

// Nulovou fakturu (`supplier.allow_zero_invoices`) jde z detailu vystavit a po zrušení
// úhrady znovu označit jako uhrazenou. Server rozhoduje stejně (InvoiceAmountPolicy::isZeroInvoice).

const m = vi.hoisted(() => ({
  allowZero: true,
  invoice: {
    id: 9, supplier_id: 1, status: 'draft', invoice_type: 'invoice',
    varsymbol: '2610001', currency: 'CZK', total: 0, amount_to_pay: 0,
    issue_date: '2026-10-01', tax_date: '2026-10-01', due_date: '2026-10-15',
    items: [], public_token: null, public_viewed_at: null,
  } as Record<string, unknown>,
}))

// Načtení detailu volá desítky endpointů; pro viditelnost akce stačí, že všechny
// odpoví prázdně a jen `get` vrátí fakturu.
function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/invoices', () => ({ invoicesApi: emptyApi({ get: vi.fn(async () => m.invoice), listPayments: vi.fn().mockResolvedValue({ payments: [], bank_transactions: [] }) }) }))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/admin', () => ({ adminApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi() }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi(), postingErrorI18nKey: () => 'error' }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: () => true,
    isClientRole: false,
    isSuperadmin: false,
    isCompanyAdminRole: true,
    hasCommercialFeatures: true,
    invoicePublicLinksEnabled: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_records', stock_enabled: false, allow_zero_invoices: m.allowZero } }),
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import InvoiceDetail from '../InvoiceDetail.vue'

const LINES = (...prices: number[]) => prices.map(p => ({ description: 'Synthetic', quantity: 1, unit_price_without_vat: p }))

async function open<T>(read: (vm: { invoiceActions: ActionItem[]; settledWithoutPaymentText: string }) => T): Promise<T> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/:id', component: { render: () => null } }],
  })
  await router.push('/invoices/9')
  const wrapper = mount({ ...InvoiceDetail, render: () => null }, { global: { plugins: [router] } })
  await flushPromises()
  const result = read(wrapper.vm as unknown as Parameters<typeof read>[0])
  wrapper.unmount()
  return result
}

async function shown(key: string): Promise<boolean> {
  const item = await open(vm => vm.invoiceActions.find(a => a.key === key))
  expect(item).toBeDefined()
  return Boolean(item!.show)
}

describe('nulová faktura v detailu', () => {
  beforeEach(() => {
    m.allowZero = true
    Object.assign(m.invoice, { status: 'draft', amount_to_pay: 0, items: LINES(12000, -12000), parent_invoice_id: null })
  })

  it('koncept jde vystavit', async () => {
    expect(await shown('issue')).toBe(true)
  })

  it('vystavenou jde označit jako uhrazenou', async () => {
    m.invoice.status = 'issued'
    expect(await shown('mark-paid')).toBe(true)
  })

  it.each([true, false])('uhrazená netvrdí, že chybí podrobnosti platby (volba firmy: %s)', async allowed => {
    m.allowZero = allowed
    m.invoice.status = 'paid'
    expect(await open(vm => vm.settledWithoutPaymentText)).toBe('zeroInvoice.nothing_to_pay')
    m.invoice.amount_to_pay = 100
    expect(await open(vm => vm.settledWithoutPaymentText)).toBe('invoice.payments.imported_without_details')
  })

  it.each([
    ['bez volby firmy', false, 0, LINES(12000, -12000)],
    ['se zápornou částkou', true, -100, LINES(12000, -12100)],
    ['jen se zápornými řádky', true, 0, LINES(-0.4)],
  ])('%s se nenabízí', async (_name, allowed, amount, items) => {
    m.allowZero = allowed
    Object.assign(m.invoice, { amount_to_pay: amount, items })
    expect(await shown('issue')).toBe(false)
    m.invoice.status = 'issued'
    expect(await shown('mark-paid')).toBe(false)
  })
})
