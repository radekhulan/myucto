import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import InvoicePublic from './InvoicePublic.vue'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const api = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/i18n', () => ({ ensureLocaleLoaded: vi.fn().mockResolvedValue(undefined) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ params: { token: 'synthetic' } }) }))
vi.mock('@/api/publicInvoice', () => ({ publicInvoiceApi: { get: api.get, pdfUrl: (token: string) => `/api/public/invoice/${token}/pdf?download=1`, isdocUrl: (token: string) => `/api/public/invoice/${token}/isdoc`, attachmentUrl: () => '' } }))

describe('public consumer sale', () => {
  it.each([
    { type: 'invoice', label: 'Doklad o zakoupení', date: 'Datum nákupu 2. 11. 2026' },
    { type: 'credit_note', label: 'Vratka k dokladu o zakoupení', date: 'Datum vystavení 3. 11. 2026' },
  ])('shows $label through the public invoice link', async ({ type, label, date }) => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: type, is_consumer_sale: true, status: 'paid', varsymbol: '20260042', language: 'cs', currency: 'CZK',
        issue_date: '2026-11-03', tax_date: '2026-11-02', due_date: '2026-11-03', payment_method: 'cash',
        amount_to_pay: 12100, paid_total: 12100, totals: { without_vat: 10000, vat: 2100, with_vat: 12100, amount_to_pay: 12100 },
        vat_breakdown: [{ rate: 21, base: 10000, vat: 2100, total: 12100 }], items: [],
      },
      supplier: { company_name: 'Zkušební prodejce', is_vat_payer: true }, client: null, bank: null, attachments: [],
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      expect(document.title).toContain(`${label} 20260042`)
      expect(wrapper.text()).toContain(date)
      expect(wrapper.text()).toContain('Zkušební prodejce')
      expect(wrapper.text()).toContain('DPH 21 %')
      expect(wrapper.text()).not.toContain('Datum splatnosti')
      expect(wrapper.text().toLowerCase()).not.toContain('daňový doklad')
      expect(wrapper.text()).not.toContain('Odběratel')
    } finally {
      wrapper.unmount()
    }
  })
})

describe('public invoice time presentation', () => {
  it.each([
    { minutes: 1, quantity: 0.017, rate: 1000, base: 16.67, gross: false, duration: '0:01', price: '1,000.00 CZK' },
    { minutes: 1, quantity: 0.017, rate: 1000, base: 13.78, gross: true, duration: '0:01', price: '826.80 CZK' },
    { minutes: null, quantity: 3, rate: 333.333333, base: 1000, gross: false, duration: '3', price: '333.333333 CZK' },
    { minutes: null, quantity: 3, rate: 333.333333, base: 826.45, gross: true, duration: '3', price: '275.483333 CZK' },
    { minutes: null, quantity: 0.33, rate: 1000, base: 330, gross: false, duration: '0.33', price: '1,000.00 CZK' },
  ])('renders $duration at $price (gross: $gross)', async ({ minutes, quantity, rate, base, gross, duration, price }) => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: 'invoice', status: 'issued', language: 'en', currency: 'CZK',
        amount_to_pay: base, paid_total: 0, due_date: '2099-01-01', prices_include_vat: gross,
        totals: { without_vat: base, vat: 0, with_vat: base, amount_to_pay: base },
        vat_breakdown: [], items: [{ description: 'Synthetic service', item_kind: 'standard',
          quantity, duration_minutes: minutes, unit: 'h', unit_price_without_vat: rate,
          total_without_vat: base, total_with_vat: base, vat_rate_snapshot: 0 }],
      },
      supplier: { is_vat_payer: false }, client: {}, bank: null, attachments: [], oss_clause: null,
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      const cells = wrapper.find('tbody tr').findAll('td')
      expect(cells[1]!.text()).toBe(duration)
      expect(cells[3]!.text()).toBe(price)
    } finally {
      wrapper.unmount()
    }
  })
})

describe('public invoice paid state', () => {
  it.each([
    { isPaid: true, qr: false },
    { isPaid: false, qr: true },
  ])('status paid with server is_paid=$isPaid shows QR: $qr', async ({ isPaid, qr }) => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: 'invoice', status: 'paid', is_paid: isPaid, language: 'cs', currency: 'CZK',
        amount_to_pay: 1100, paid_total: 1000, due_date: '2099-01-01', prices_include_vat: false,
        payment_method: 'bank_transfer',
        totals: { without_vat: 1100, vat: 0, with_vat: 1100, amount_to_pay: 1100 },
        vat_breakdown: [], items: [],
      },
      supplier: { is_vat_payer: false }, client: {}, bank: { account_number: '1000000005', bank_code: '0100' },
      attachments: [], oss_clause: null, qr_data_uri: 'data:image/png;base64,QR',
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      expect(wrapper.find('img[alt="QR"]').exists()).toBe(qr)
    } finally {
      wrapper.unmount()
    }
  })
})


describe('public invoice with nothing to pay', () => {
  it.each([
    { language: 'cs', text: 'Na faktuře není co platit.', wrong: 'Uhrazeno', badge: 'Bez úhrady', paid: true },
    { language: 'en', text: 'There is nothing to pay on this invoice.', wrong: 'Paid', badge: 'No payment due', paid: false },
  ])('says so instead of a cash payment ($language)', async ({ language, text, wrong, badge, paid }) => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: 'invoice', status: 'paid', is_paid: paid, nothing_to_pay: true, language, currency: 'CZK',
        amount_to_pay: 0, paid_total: 0, paid_at: '2099-01-01', due_date: '2099-01-01', prices_include_vat: false,
        payment_method: 'cash',
        totals: { without_vat: 0, vat: 0, with_vat: 0, amount_to_pay: 0 },
        vat_breakdown: [], items: [],
      },
      supplier: { is_vat_payer: false }, client: {}, bank: null, attachments: [], oss_clause: null, qr_data_uri: 'data:image/png;base64,QR',
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      expect(wrapper.text()).toContain(text)
      expect(wrapper.text()).toContain(badge)
      expect(wrapper.find('img[alt="QR"]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain(wrong)
      expect(wrapper.text()).not.toContain('Platba proběhla')
    } finally {
      wrapper.unmount()
    }
  })
})

describe('public invoice payment method without bank transfer', () => {
  it.each([
    { method: 'direct_debit', language: 'cs', label: 'Úhrada inkasem.' },
    { method: 'card', language: 'cs', label: 'Úhrada platební kartou' },
    { method: 'cash_on_delivery', language: 'cs', label: 'Úhrada na dobírku.' },
    { method: 'offset', language: 'cs', label: 'Úhrada zápočtem.' },
    { method: 'offset', language: 'en', label: 'Payment by offset.' },
  ])('$method ($language) shows the method instead of the bank account', async ({ method, language, label }) => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: 'invoice', status: 'issued', language, currency: 'CZK',
        amount_to_pay: 100, paid_total: 0, due_date: '2099-01-01', prices_include_vat: false,
        payment_method: method,
        totals: { without_vat: 100, vat: 0, with_vat: 100, amount_to_pay: 100 },
        vat_breakdown: [], items: [],
      },
      supplier: { is_vat_payer: false }, client: {}, bank: { account_number: '1000000005', bank_code: '0100' },
      attachments: [], oss_clause: null, qr_data_uri: null,
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      expect(wrapper.text()).toContain(label)
      expect(wrapper.text()).not.toContain('1000000005')
    } finally {
      wrapper.unmount()
    }
  })
})


describe('public invoice payment gateway', () => {
  it.each([
    { type: 'invoice', language: 'cs', paid: false, name: null, label: 'Platební brána' },
    { type: 'invoice', language: 'en', paid: false, name: 'GoPay', label: 'Payment gateway (GoPay)' },
    { type: 'invoice', language: 'cs', paid: true, name: 'Stripe', label: 'Platební brána (Stripe)' },
    { type: 'credit_note', language: 'cs', paid: false, name: 'Comgate', label: 'Platební brána (Comgate)' },
  ])('shows $label on a $type, paid=$paid', async ({ type, language, paid, name, label }) => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: type, status: paid ? 'paid' : 'issued', language, currency: 'CZK',
        amount_to_pay: 100, paid_total: paid ? 100 : 0, due_date: '2099-01-01', prices_include_vat: false,
        payment_method: 'card_online', payment_gateway_name: name,
        totals: { without_vat: 100, vat: 0, with_vat: 100, amount_to_pay: 100 },
        vat_breakdown: [], items: [],
      },
      supplier: { is_vat_payer: false, payment_gateway_name: 'Current supplier gateway' }, client: null,
      bank: { account_number: '1000000005', bank_code: '0100' }, qr_data_uri: 'data:image/png;base64,QR',
      attachments: [], oss_clause: null,
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      expect(wrapper.text()).toContain(label)
      expect(wrapper.text()).not.toContain('Current supplier gateway')
      expect(wrapper.text()).not.toContain('1000000005')
      expect(wrapper.text()).not.toContain('Platba proběhla kartou')
      expect(wrapper.find('img[alt="QR"]').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })
})

describe('public invoice ISDOC download', () => {
  it.each([
    { available: true, language: 'cs', label: 'Stáhnout ISDOC' },
    { available: true, language: 'en', label: 'Download ISDOC' },
    { available: false, language: 'cs', label: '' },
    { available: undefined, language: 'cs', label: '' },
  ])('availability=$available in $language', async ({ available, language, label }) => {
    api.get.mockResolvedValue({
      isdoc_available: available,
      invoice: {
        invoice_type: 'invoice', status: 'issued', language, currency: 'CZK',
        amount_to_pay: 100, paid_total: 0, due_date: '2099-01-01',
        totals: { without_vat: 100, vat: 0, with_vat: 100, amount_to_pay: 100 },
        vat_breakdown: [], items: [],
      },
      supplier: {}, client: null, bank: null, attachments: [], oss_clause: null,
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      const download = wrapper.find('a[href="/api/public/invoice/synthetic/isdoc"]')
      expect(download.exists()).toBe(available === true)
      if (available) {
        expect(download.text()).toBe(label)
        expect(download.find('svg').exists()).toBe(true)
        expect(download.classes()).toContain('border-neutral-300')
      }
      expect(wrapper.find('a[href="/api/public/invoice/synthetic/pdf?download=1"]').exists()).toBe(true)
    } finally {
      wrapper.unmount()
    }
  })
})

describe('public invoice text row', () => {
  it('prints the text row across the whole table without amounts', async () => {
    api.get.mockResolvedValue({
      invoice: {
        invoice_type: 'invoice', status: 'issued', language: 'cs', currency: 'CZK',
        amount_to_pay: 1210, paid_total: 0, due_date: '2099-01-01', prices_include_vat: false,
        totals: { without_vat: 1000, vat: 210, with_vat: 1210, amount_to_pay: 1210 },
        vat_breakdown: [{ rate: 21, base: 1000, vat: 210 }],
        items: [
          { description: 'Oddíl B: montáž', item_kind: 'text', quantity: 0, duration_minutes: null, unit: '',
            unit_price_without_vat: 0, total_without_vat: 0, total_with_vat: 0, vat_rate_snapshot: 21 },
          { description: 'Synthetic service', item_kind: 'standard', quantity: 1, duration_minutes: null, unit: 'ks',
            unit_price_without_vat: 1000, total_without_vat: 1000, total_with_vat: 1210, vat_rate_snapshot: 21 },
        ],
      },
      supplier: { is_vat_payer: true }, client: {}, bank: null, attachments: [], oss_clause: null,
    })
    const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
    await flushPromises()
    try {
      const rows = wrapper.findAll('tbody tr')
      const cells = rows[0]!.findAll('td')
      expect(cells).toHaveLength(1)
      expect(cells[0]!.attributes('colspan')).toBe('7')
      expect(cells[0]!.text()).toBe('Oddíl B: montáž')
      expect(rows[1]!.findAll('td').length).toBeGreaterThan(1)
    } finally {
      wrapper.unmount()
    }
  })
})

it('shows negative VAT and omits zero VAT in the public credit note summary', async () => {
  api.get.mockResolvedValue({
    invoice: {
      invoice_type: 'credit_note', status: 'issued', language: 'en', currency: 'CZK',
      amount_to_pay: -1310, paid_total: 0, due_date: '2099-01-01',
      totals: { without_vat: -1100, vat: -210, with_vat: -1310, amount_to_pay: -1310 },
      vat_breakdown: [{ rate: 21, base: -1000, vat: -210 }, { rate: 0, base: -100, vat: 0 }],
      items: [],
    },
    supplier: { is_vat_payer: true }, client: {}, bank: null, attachments: [], oss_clause: null,
  })
  const wrapper = mount(InvoicePublic, { global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })] } })
  await flushPromises()
  try {
    const vatLabel = wrapper.findAll('span').find(span => span.text() === 'VAT 21 %')
    expect(vatLabel?.element.nextElementSibling?.textContent).toBe('-210.00 CZK')
    expect(wrapper.findAll('span').some(span => span.text() === 'VAT 0 %')).toBe(false)
  } finally {
    wrapper.unmount()
  }
})
