import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

/** Potvrzení „Převzít údaje z karty": srovnání dokladu s kartou, shoda, podané období. */
const m = vi.hoisted(() => ({ preview: vi.fn(), apply: vi.fn(), success: vi.fn(), info: vi.fn() }))

vi.mock('@/api/partnerIdentity', () => ({ partnerIdentityApi: { preview: m.preview, apply: m.apply } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, info: m.info, error: vi.fn() }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/ui/Modal.vue', () => ({ default: { template: '<div data-test="modal"><slot /><slot name="footer" /></div>' } }))
vi.mock('@/components/ui/DialogActions.vue', () => ({
  default: {
    props: ['actions'],
    template: '<div><button v-for="a in actions.filter(x => x.show === undefined || x.show)" :key="a.key" :data-action="a.key" :disabled="a.disabled" @click="a.run && a.run()">{{ a.label }}</button></div>',
  },
}))

import PartnerFromCardDialog from '../PartnerFromCardDialog.vue'

const fields = (docDic: string) => [
  { field: 'company_name', document: 'Musterfirma GmbH', card: 'Musterfirma GmbH', differs: false },
  { field: 'ic', document: null, card: null, differs: false },
  { field: 'dic', document: docDic, card: 'CZ68400001', differs: docDic !== 'CZ68400001' },
  { field: 'street', document: 'Teststraße 1', card: 'Teststraße 1', differs: false },
  { field: 'city', document: 'Berlin', card: 'Berlin', differs: false },
]

describe('PartnerFromCardDialog', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('rozdíl DIČ: ukáže srovnání a po potvrzení převezme údaje', async () => {
    m.preview.mockResolvedValue({ fields: fields('DE999999999'), same: false, blocked: null, blocked_message: null })
    m.apply.mockResolvedValue({ changed: true })
    const w = mount(PartnerFromCardDialog, { props: { kind: 'purchase', invoiceId: 5 } })
    await flushPromises()
    const dic = w.get('[data-test="partner-from-card-dic"]')
    expect(dic.text()).toContain('DE999999999')
    expect(dic.text()).toContain('CZ68400001')
    await w.get('[data-action="apply"]').trigger('click')
    await flushPromises()
    expect(m.apply).toHaveBeenCalledWith('purchase', 5)
    expect(w.emitted('applied')).toHaveLength(1)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('shoda: jen hlášení, že údaje odpovídají kartě', async () => {
    m.preview.mockResolvedValue({ fields: fields('CZ68400001'), same: true, blocked: null, blocked_message: null })
    const w = mount(PartnerFromCardDialog, { props: { kind: 'sale', invoiceId: 9 } })
    await flushPromises()
    expect(w.get('[data-test="partner-from-card-same"]').text()).toBe('client.partner_identity.same_client')
    expect(w.find('[data-action="apply"]').exists()).toBe(false)
  })

  it('podané období: převzetí zašedlé', async () => {
    m.preview.mockResolvedValue({ fields: fields('DE999999999'), same: false, blocked: { reason: 'filed', filed: 'kontrolní hlášení za 7/2047' }, blocked_message: 'podáno' })
    const w = mount(PartnerFromCardDialog, { props: { kind: 'purchase', invoiceId: 5 } })
    await flushPromises()
    expect(w.get('[data-action="apply"]').attributes('disabled')).toBeDefined()
  })
})
