import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createPinia, setActivePinia } from 'pinia'
import { i18nMessages } from '../../../../tests/locales'
import type { DphCrossCheckFinding } from '@/api/reports'
import CounterpartyDicVatNotice from '../CounterpartyDicVatNotice.vue'

function finding(over: Partial<DphCrossCheckFinding> = {}): DphCrossCheckFinding {
  return {
    check: 'counterparty_dic_checksum', label: '', severity: 'info', blocking: false,
    declared: null, counter: null, difference: 0, note: null,
    documents: [{
      invoice_id: 7, source: 'sale', doc_number: '2026007', declared: 0, counter: 0, difference: 0,
      section: 'A.4', partner_id: 3, document_dic: 'CZ11111118', card_dic: 'CZ11111118', issue: 'checksum',
    }],
    ...over,
  } as DphCrossCheckFinding
}

function mountIt(findings: DphCrossCheckFinding[]) {
  setActivePinia(createPinia())
  const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs: i18nMessages.cs } })
  return mount(CounterpartyDicVatNotice, {
    props: { findings },
    global: { plugins: [i18n], stubs: { RouterLink: true, DphCrossCheckDocumentLink: true, PaginationBar: true } },
  })
}

describe('CounterpartyDicVatNotice', () => {
  it('ukáže upozornění na chybnou kontrolní číslici DIČ bez blokace stažení', () => {
    const w = mountIt([finding()])
    const box = w.get('[data-test="counterparty-dic-counterparty_dic_checksum"]')
    expect(box.text()).toContain('DIČ protistrany s chybnou kontrolní číslicí')
    expect(box.text()).toContain('Chybný formát DIČ')
    expect(box.text()).toContain('chybná kontrolní číslice DIČ')
    expect(box.text()).not.toContain('XML jde stáhnout jen s potvrzením')
  })

  it('vybranou opravu bez DIČ ukáže jako blokující s návodem, kde DIČ doplnit', () => {
    const w = mountIt([finding({
      check: 'counterparty_dic_correction_missing', severity: 'mismatch', blocking: true,
      documents: [{
        invoice_id: 8, source: 'purchase', doc_number: 'PF-8', declared: 0, counter: 0, difference: 0,
        section: 'B.2', partner_id: 4, document_dic: null, card_dic: null, issue: 'missing',
      }],
    })])
    const box = w.get('[data-test="counterparty-dic-counterparty_dic_correction_missing"]')
    expect(box.text()).toContain('Vybrané opravy bez platného českého DIČ protistrany')
    expect(box.text()).toContain('Doplňte DIČ na kartě partnera')
    expect(box.text()).toContain('chybí české DIČ')
    expect(box.text()).toContain('XML jde stáhnout jen s potvrzením')
    expect(box.text()).not.toContain('A.5/B.3')
  })
})
