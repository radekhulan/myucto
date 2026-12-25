import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'
import { describe, expect, it, vi } from 'vitest'
import { shallowMount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// Hlavička detailu vydané faktury: typ dokladu stejně jako v seznamu (zjednodušený doklad
// není „Faktura") a lišta akcí s nejvýš třemi tlačítky.

const m = vi.hoisted(() => ({
  issue: vi.fn(),
  invoice: {
    id: 9, supplier_id: 1, status: 'sent', invoice_type: 'invoice', payment_status: null, is_simplified: false,
    varsymbol: '2610001', currency: 'CZK', language: 'cs', amount_to_pay: 1210, paid_total: 0, advance_paid_amount: 0,
    issue_date: '2026-10-01', tax_date: '2026-10-01', due_date: '2026-10-15',
    totals: { without_vat: 1000, vat: 210, with_vat: 1210, rounding: 0 }, vat_breakdown: [],
    items: [{ id: 1, description: 'Syntetická položka', quantity: 1, unit: 'ks', unit_price_without_vat: 1000, vat_rate: 21 }],
    client_id: 3, client_company_name: 'Syntetický odběratel', public_token: null, public_viewed_at: null,
  } as Record<string, unknown>,
}))

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/invoices', () => ({ invoicesApi: emptyApi({ issue: m.issue, get: vi.fn(async () => m.invoice), getWorkReport: vi.fn(async () => null), pdfUrl: (id: number) => `/api/invoices/${id}/pdf` }) }))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/admin', () => ({ adminApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi() }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi(), postingErrorI18nKey: () => 'error' }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true, canWrite: () => true, isClientRole: false, isSuperadmin: false,
    isCompanyAdminRole: true, hasCommercialFeatures: true, invoicePublicLinksEnabled: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_records', stock_enabled: false } }),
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

import StockItemLink from '@/components/stock/StockItemLink.vue'
import ActionBar from '@/components/ui/ActionBar.vue'
import { invoiceTypeLabel, typeLabel } from '@/composables/useFormat'
import InvoiceDetail from '../InvoiceDetail.vue'

async function mountDetail(invoice: Record<string, unknown>) {
  m.invoice = invoice
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/:id', component: { render: () => null } }],
  })
  await router.push('/invoices/9')
  const wrapper = shallowMount(InvoiceDetail, {
    global: { plugins: [router], stubs: { DocumentPreviewSplit: { template: '<div><slot /></div>' } } },
  })
  await flushPromises()
  return wrapper
}

describe('položky detailu vydané faktury', () => {
  it('řádek s kartou vede na skladovou kartu v tabulce i na telefonu', async () => {
    const wrapper = await mountDetail({ ...m.invoice, items: [{ id: 1, description: 'Hrnek', quantity: 1, unit: 'ks', unit_price_without_vat: 1000, vat_rate: 21, stock_item_id: 7 }] })
    expect(wrapper.findAllComponents(StockItemLink).map(link => link.props('itemId'))).toEqual([7, 7])
    wrapper.unmount()
  })
})

describe('hlavička detailu vydané faktury', () => {
  it('u zjednodušeného dokladu ukáže stejný typ jako seznam, ne „Faktura"', async () => {
    const base = m.invoice
    const wrapper = await mountDetail({ ...base, is_simplified: true })
    const badge = wrapper.get('[data-test="invoice-type-badge"]').text()
    expect(badge).toBe(invoiceTypeLabel('invoice', true))
    expect(badge).not.toBe(typeLabel('invoice'))
    wrapper.unmount()

    const plain = await mountDetail({ ...base, is_simplified: false })
    expect(plain.get('[data-test="invoice-type-badge"]').text()).toBe(typeLabel('invoice'))
    plain.unmount()
    m.invoice = base
  })

  it('lišta akcí v hlavičce má limit tří tlačítek', async () => {
    const wrapper = await mountDetail(m.invoice)
    expect(wrapper.get('[data-test="detail-header"]').findComponent(ActionBar).props('desktopInline')).toBe(3)
    wrapper.unmount()
  })
})

describe('potvrzení vystavení jednotlivého dokladu', () => {
  it.each(['invoice', 'proforma', 'credit_note'])('respektuje jen vlastní předvolbu pro %s', async type => {
    const base = m.invoice
    const draft = { ...base, status: 'draft', invoice_type: type }
    const wrapper = await mountDetail(draft)
    const issue = wrapper.get('[data-test="detail-header"]').findComponent(ActionBar).props('actions').find(a => a.key === 'issue')!
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    m.issue.mockReset().mockResolvedValue({ ...draft, status: 'issued' })
    try {
      await issue.run!()
      expect(confirm).toHaveBeenCalledTimes(1)
      setLoadedDisplayPrefs({ [type === 'invoice' ? 'skip_issue_credit_note' : 'skip_issue_invoice']: true })
      await issue.run!()
      expect(confirm).toHaveBeenCalledTimes(2)
      expect(m.issue).not.toHaveBeenCalled()
      setLoadedDisplayPrefs({ ['skip_issue_' + type]: true })
      await Promise.all([issue.run!(), issue.run!()])
      expect(confirm).toHaveBeenCalledTimes(2)
      expect(m.issue).toHaveBeenCalledExactlyOnceWith(9)
    } finally {
      confirm.mockRestore()
      setLoadedDisplayPrefs(null)
      wrapper.unmount()
      m.invoice = base
    }
  })
})
