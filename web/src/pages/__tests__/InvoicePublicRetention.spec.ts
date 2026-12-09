import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { PublicInvoiceData } from '@/api/publicInvoice'

// Veřejná web faktura s pozastávkou: pod součtem stejné rozdělení jako v PDF.

const m = vi.hoisted(() => ({ data: null as unknown }))

vi.mock('@/api/publicInvoice', () => ({
  publicInvoiceApi: {
    get: vi.fn(async () => m.data),
    pdfUrl: () => '/pdf',
    isdocUrl: () => '/isdoc',
    attachmentUrl: () => '/att',
  },
}))
vi.mock('@/i18n', () => ({ ensureLocaleLoaded: vi.fn().mockResolvedValue(undefined) }))

import InvoicePublic from '../InvoicePublic.vue'

const party = { name: 'Syntetický dodavatel s.r.o.', street: 'Ulice 1', city: 'Praha', zip: '11000', country_iso2: 'CZ', ic: '12345678', dic: null, is_vat_payer: false }

function publicData(retention: unknown, paidTotal = 0): PublicInvoiceData {
  return {
    isdoc_available: false,
    invoice: {
      varsymbol: 'F-2026-001', invoice_type: 'invoice', status: 'issued', payment_status: paidTotal > 0 ? 'partially_paid' : 'unpaid',
      language: 'cs', currency: 'CZK', issue_date: '2026-12-01', tax_date: '2026-12-01', due_date: '2026-12-15', paid_at: null,
      payment_method: 'bank_transfer', reverse_charge: false, prices_include_vat: false, note_above_items: null, note_below_items: null,
      amount_to_pay: 10000, paid_total: paidTotal,
      totals: { without_vat: 10000, vat: 0, with_vat: 10000, rounding: 0, advance_paid_amount: 0, amount_to_pay: 10000 },
      items: [], vat_breakdown: [], czk_recap: null,
      retention,
    },
    supplier: party,
    client: { ...party, name: 'Syntetický odběratel a.s.' },
    bank: { account_number: '1000000005', bank_code: '0100', iban: null, bic: null, bank_name: null },
    qr_data_uri: null,
    attachments: [],
    oss_clause: null,
  } as unknown as PublicInvoiceData
}

async function mountPublic() {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoice/:token', component: InvoicePublic }] })
  await router.push('/invoice/abc')
  const i18n = createI18n({
    legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false,
    messages: {
      cs: {
        invoice: {
          retention: {
            amount_now: 'K úhradě nyní',
            payable_now: 'Zbývá uhradit nyní',
            due_on: 'splatná {date}',
            until_completion_short: 'do dokončení díla',
            public_label: 'Pozastávka ({due})',
            public_label_percent: 'Pozastávka {percent} ({due})',
          },
        },
      },
    },
  })
  const wrapper = mount(InvoicePublic, { global: { plugins: [router, i18n] } })
  await flushPromises()
  return wrapper
}

describe('pozastávka na veřejné web faktuře', () => {
  it('bez pozastávky rozdělení nezobrazí', async () => {
    m.data = publicData(null)
    const wrapper = await mountPublic()
    expect(wrapper.find('[data-test="public-retention"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="public-retention-now"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('pod Celkem ukáže pozastávku s procentem a splatností a částku k úhradě nyní', async () => {
    m.data = publicData({ amount: 500, percent: 5, due_date: '2027-06-30', note: null, amount_now: 9500, outstanding_retention: 500, payable_now: 9500 })
    const wrapper = await mountPublic()
    const row = wrapper.get('[data-test="public-retention"]').text()
    expect(row).toContain('Pozastávka 5 % (splatná 30. 6. 2027)')
    expect(row).toMatch(/−500,00\sCZK/)
    expect(wrapper.get('[data-test="public-retention-now"]').text()).toMatch(/K úhradě nyní\s*9\s500,00\sCZK/)
    expect(wrapper.find('[data-test="public-retention-payable"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('bez splatnosti napíše do dokončení díla a po částečné úhradě zbývající část nyní', async () => {
    m.data = publicData({ amount: 1000, percent: null, due_date: null, note: 'Dle smlouvy o dílo', amount_now: 9000, outstanding_retention: 1000, payable_now: 4000 }, 5000)
    const wrapper = await mountPublic()
    expect(wrapper.get('[data-test="public-retention"]').text()).toContain('Pozastávka (do dokončení díla)')
    expect(wrapper.get('[data-test="public-retention-payable"]').text()).toMatch(/Zbývá uhradit nyní\s*4\s000,00\sCZK/)
    expect(wrapper.text()).toContain('Dle smlouvy o dílo')
    wrapper.unmount()
  })
})
