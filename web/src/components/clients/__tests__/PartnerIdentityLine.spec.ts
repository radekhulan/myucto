import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const getVatStatus = vi.fn()
vi.mock('@/api/clients', () => ({ clientsApi: { getVatStatus: (id: number) => getVatStatus(id) } }))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, p?: Record<string, unknown>) => (p?.value ? `${key}:${p.value}` : key) }),
}))

import PartnerIdentityLine from '../PartnerIdentityLine.vue'

function line(client: Record<string, unknown> | null, documentHasVat = false, extraParts?: unknown[]) {
  return mount(PartnerIdentityLine, { props: { client: client as never, documentHasVat, extraParts: extraParts as never } })
}

describe('PartnerIdentityLine', () => {
  beforeEach(() => getVatStatus.mockReset())

  it('skládá IČO, DIČ a plátcovství z karty', () => {
    const w = line({ ic: '12345678', dic: 'CZ12345678', is_vat_payer: true })
    expect(w.text()).toBe('client.partner_info.ic:12345678 · client.partner_info.dic:CZ12345678 · client.partner_info.vat_payer')
  })

  it('chybějící údaje vynechá bez visících oddělovačů a bez IČO ani DIČ nic neověřuje', () => {
    const w = line({ id: 5, ic: '', dic: null, is_vat_payer: null })
    expect(w.text()).toBe('')
    expect(getVatStatus).not.toHaveBeenCalled()
  })

  it('nezjištěné plátcovství ověří na pozadí a ukáže výsledek z registru', async () => {
    let resolve!: (v: unknown) => void
    getVatStatus.mockReturnValue(new Promise((r) => { resolve = r }))
    const w = line({ id: 7, ic: '27082440', dic: 'CZ27082440', is_vat_payer: null })
    expect(getVatStatus).toHaveBeenCalledWith(7)
    expect(w.get('[data-test="partner-identity-vat"]').text()).toBe('client.partner_info.vat_checking')
    resolve({ id: 7, is_vat_payer: true, source: 'ares', ic: '27082440', dic: 'CZ27082440' })
    await flushPromises()
    expect(w.get('[data-test="partner-identity-vat"]').text()).toBe('client.partner_info.vat_payer')
  })

  it('když registry nerozhodnou, řekne to srozumitelně s nápovědou', async () => {
    getVatStatus.mockResolvedValue({ id: 8, is_vat_payer: true, source: 'unknown', ic: '12345678', dic: null })
    const w = line({ id: 8, ic: '12345678', is_vat_payer: null })
    await flushPromises()
    const vat = w.get('[data-test="partner-identity-vat"]')
    expect(vat.text()).toBe('client.partner_info.vat_unknown')
    expect(vat.attributes('title')).toBe('client.partner_info.vat_unknown_hint')
  })

  it('zjištěné plátcovství z karty znovu neověřuje', () => {
    line({ id: 9, ic: '12345678', is_vat_payer: false })
    expect(getVatStatus).not.toHaveBeenCalled()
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

describe('PartnerIdentityLine: údaje na dokladu proti kartě', () => {
  const card = { id: 7, ic: '12345678', dic: 'CZ12345678', is_vat_payer: true }
  const check = (over: Record<string, unknown> = {}) => ({
    invoice_id: 1, source: 'purchase', partner_id: 7, partner_name: 'Firma', document_ic: '12345678', document_dic: 'CZ12345678',
    card_ic: '12345678', card_dic: 'CZ12345678', has_snapshot: true, country_iso2: 'CZ', issue: null,
    differs_from_card: false, identity_differs: false, can_take_card: false, blocked: null, ...over,
  })
  const mountWith = (documentCheck: unknown, canTakeFromCard = true, client: unknown = card) =>
    mount(PartnerIdentityLine, { props: { client: client as never, documentCheck: documentCheck as never, canTakeFromCard } })

  it('shoda dokladu s kartou: žádné upozornění', () => {
    const w = mountWith(check({ document_dic: '12345678', document_ic: '1234 5678' }))
    expect(w.find('[data-test="partner-identity-mismatch"]').exists()).toBe(false)
  })

  it('rozdíl DIČ: upozornění s DIČ z dokladu i z karty a akce převzetí', async () => {
    const w = mountWith(check({ document_dic: 'DE171884444' }))
    expect(w.get('[data-test="partner-identity-mismatch-dic"]').text()).toBe('client.partner_identity.mismatch_dic')
    expect(w.find('[data-test="partner-identity-mismatch-ic"]').exists()).toBe(false)
    await w.get('[data-test="partner-identity-take"]').trigger('click')
    expect(w.emitted('take-from-card')).toHaveLength(1)
  })

  it('rozdíl IČO: upozornění na IČO', () => {
    const w = mountWith(check({ document_ic: '87654321' }))
    expect(w.find('[data-test="partner-identity-mismatch-ic"]').exists()).toBe(true)
    expect(w.find('[data-test="partner-identity-mismatch-dic"]').exists()).toBe(false)
  })

  it('bez uloženého snapshotu (nový doklad, koncept) neporovnává', () => {
    expect(mountWith(null).find('[data-test="partner-identity-mismatch"]').exists()).toBe(false)
    expect(mountWith(check({ has_snapshot: false, document_dic: 'DE171884444' })).find('[data-test="partner-identity-mismatch"]').exists()).toBe(false)
  })

  it('v editoru vybraná jiná karta než na dokladu: neporovnává', () => {
    const w = mountWith(check({ document_dic: 'DE171884444' }), true, { ...card, id: 8 })
    expect(w.find('[data-test="partner-identity-mismatch"]').exists()).toBe(false)
  })

  it('podané období: akce zašedlá s vysvětlením, bez práva úprav akce chybí', () => {
    const blocked = mountWith(check({ document_dic: 'DE171884444', blocked: { reason: 'filed', filed: 'KH 2026-11' } }))
    expect(blocked.get('[data-test="partner-identity-take"]').attributes('disabled')).toBeDefined()
    expect(blocked.get('[data-test="partner-identity-blocked"]').text()).toBe('client.partner_identity.blocked_filed')
    const readOnly = mountWith(check({ document_dic: 'DE171884444' }), false)
    expect(readOnly.find('[data-test="partner-identity-mismatch"]').exists()).toBe(true)
    expect(readOnly.find('[data-test="partner-identity-take"]').exists()).toBe(false)
  })
})
