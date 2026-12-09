import { describe, it, expect, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, p?: Record<string, unknown>) => (p?.value ? `${key}:${p.value}` : key) }),
}))

import PartnerIdentityLine from '../PartnerIdentityLine.vue'

function line(client: Record<string, unknown> | null, documentHasVat = false, extraParts?: unknown[]) {
  return mount(PartnerIdentityLine, { props: { client: client as never, documentHasVat, extraParts: extraParts as never } })
}

describe('PartnerIdentityLine', () => {
  it('skládá IČO, DIČ a plátcovství z karty', () => {
    const w = line({ ic: '12345678', dic: 'CZ12345678', is_vat_payer: true })
    expect(w.text()).toBe('client.partner_info.ic:12345678 · client.partner_info.dic:CZ12345678 · client.partner_info.vat_payer')
  })

  it('chybějící údaje vynechá bez visících oddělovačů', () => {
    const w = line({ ic: '', dic: null })
    expect(w.text()).toBe('client.partner_info.vat_unverified')
    expect(w.text()).not.toContain('·')
  })

  it('neplátce na dokladu s DPH zvýrazní varováním s vysvětlením', () => {
    const plain = line({ ic: '12345678', is_vat_payer: false }, false)
    expect(plain.get('[data-test="partner-identity-vat"]').classes()).not.toContain('text-warning-700')

    const w = line({ ic: '12345678', is_vat_payer: false }, true)
    const vat = w.get('[data-test="partner-identity-vat"]')
    expect(vat.text()).toBe('client.partner_info.non_vat_payer')
    expect(vat.classes()).toContain('text-warning-700')
    expect(vat.attributes('title')).toBe('client.partner_info.non_vat_payer_with_vat')
  })

  it('bez kontaktu nevykreslí nic, doplňkové části připojí na konec', () => {
    expect(line(null).find('[data-test="partner-identity"]').exists()).toBe(false)
    const w = line({ dic: 'DE123456789', is_vat_payer: true }, false, [{ key: 'account', text: 'ucet', warn: true }])
    expect(w.text()).toBe('client.partner_info.dic:DE123456789 · client.partner_info.vat_payer · ucet')
    expect(w.get('[data-test="partner-identity-account"]').classes()).toContain('text-warning-700')
  })

  it('obsah slotu (stav VIES) připojí na stejný řádek za oddělovač', () => {
    const w = mount(PartnerIdentityLine, {
      props: { client: { dic: 'CZ12345678', is_vat_payer: true } as never },
      slots: { default: '<span data-test="vies">VIES ok</span>' },
    })
    expect(w.text()).toBe('client.partner_info.dic:CZ12345678 · client.partner_info.vat_payer · VIES ok')
  })
})
