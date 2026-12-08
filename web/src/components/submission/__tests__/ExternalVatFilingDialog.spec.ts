import { ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { VatClearingAssessmentPeriod, VatClearingPreview } from '@/api/vatClearing'

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: ref('cs-CZ'), t: (key: string) => `T:${key}` }),
}))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/api/epoSubmissions', () => ({ epoSubmissionsApi: { previewExternal: vi.fn(), recordExternal: vi.fn() } }))

import ExternalVatFilingDialog from '@/components/submission/ExternalVatFilingDialog.vue'
import { epoSubmissionsApi } from '@/api/epoSubmissions'

function period(overrides: Partial<VatClearingAssessmentPeriod>): VatClearingAssessmentPeriod {
  return {
    period_key: '2091-03', period_label: '03/2091', period_type: 'monthly', period_start: '2091-03-01', period_end: '2091-03-31',
    year: 2091, month: 3, quarter: null, input_vat: 0, output_vat: 10000, settlement: 10000,
    accounts_detail: [{ account_code: '343.200', direction: 'output', amount: 10000 }], settlement_account: '343.900',
    account_ids: { '343.200': 11, '343.900': 12 }, entry_id: null, taken_over: false, writable: true, writable_reason: null,
    writable_lock_exception: false, foreign: [], unsettled_balance: 10000, tax_due: 10000,
    content_recommendation: 'post', recommendation: 'post', already_filed: false, preselected: true,
    ...overrides,
  }
}

const preview: VatClearingPreview = {
  preview_hash: 'h1',
  can_post: true,
  periods: [
    period({}),
    period({ period_key: '2091-04', period_label: '04/2091', month: 4, taken_over: true, preselected: false }),
    period({
      period_key: '2091-05', period_label: '05/2091', month: 5, taken_over: true, preselected: false,
      recommendation: 'foreign_found', content_recommendation: 'foreign_found',
      foreign: [{ entry_id: 77, entry_date: '2091-06-20', document_no: 'ID-6', description: 'Převod DPH', kind: 'settlement',
        amount: 10000, inside_period: false, taken_over: true, origin: 'pohoda' }],
    }),
    period({ period_key: '2091-06', period_label: '06/2091', month: 6, recommendation: 'mismatch_review', content_recommendation: 'mismatch_review', preselected: false }),
  ],
}

function mountDialog() {
  return mount(ExternalVatFilingDialog, {
    props: { periodicity: 'monthly', from: '2091-03', to: '2091-06' },
    global: { stubs: {
      RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
      Modal: { template: '<div><slot /></div>' },
      DialogActions: { props: ['actions'], template: '<div><button v-for="a in actions" :key="a.key" :data-action="a.key" :disabled="a.disabled" @click="a.run()">{{ a.key }}</button></div>' },
    } },
  })
}

describe('ExternalVatFilingDialog — vyrovnání DPH', () => {
  beforeEach(() => {
    vi.mocked(epoSubmissionsApi.previewExternal).mockReset().mockResolvedValue(preview)
    vi.mocked(epoSubmissionsApi.recordExternal).mockReset().mockResolvedValue({
      created: [], skipped: [], locked_until: null, clearing: [], declared: [],
    })
  })

  it('předvybere jen post, převzaté období bez nálezu nechá povolené a cizí vyrovnání zakáže', async () => {
    const wrapper = mountDialog()
    await flushPromises()

    expect(epoSubmissionsApi.previewExternal).toHaveBeenCalledWith({ forms: ['dphdp3', 'dphkh1'], periodicity: 'monthly', from: '2091-03', to: '2091-06' })
    const box = (key: string) => wrapper.find(`[data-testid="clear-${key}"]`).element as HTMLInputElement
    expect(box('2091-03').checked).toBe(true)
    expect(box('2091-04').checked).toBe(false)
    expect(box('2091-04').disabled).toBe(false)
    expect(wrapper.find('[data-period="2091-04"]').text()).toContain('T:accounting.vat_clearing_review.hint.taken_over')
    expect(box('2091-05').disabled).toBe(true)
    expect(wrapper.find('[data-period="2091-05"] a').attributes('data-to')).toBe('{"name":"accounting-journal","query":{"entry_id":77}}')
    expect(box('2091-06').disabled).toBe(true)
    expect(wrapper.find('[data-period="2091-06"]').text()).toContain('T:accounting.vat_clearing_review.prefill_manual')
    expect(wrapper.find('[data-period="2091-06"] a').attributes('data-to')).toContain('accounting-account-statement')
  })

  it('pošle výběr, částku z EPO a otisk náhledu; rozdíl nad 1 Kč ukáže s odkazem na přiznání', async () => {
    const wrapper = mountDialog()
    await flushPromises()
    await wrapper.find('[data-testid="clear-2091-04"]').setValue(true)
    await wrapper.find('[data-testid="declared-2091-03"]').setValue('9 500,00')
    expect(wrapper.find('[data-period="2091-03"] [data-testid="declared-warning"]').exists()).toBe(true)
    expect(wrapper.find('[data-period="2091-03"] [data-testid="declared-warning"] a').attributes('data-to')).toContain('reports-dph')
    await wrapper.find('textarea').setValue('Podáno z předchozího programu')
    await wrapper.find('[data-action="record"]').trigger('click')
    await flushPromises()

    expect(epoSubmissionsApi.recordExternal).toHaveBeenCalledWith(expect.objectContaining({
      clearing: { '2091-03': true, '2091-04': true },
      declared: { '2091-03': 9500 },
      preview_hash: 'h1',
    }))
  })

  it('změněný náhled (409) načte znovu', async () => {
    vi.mocked(epoSubmissionsApi.recordExternal).mockRejectedValueOnce({ response: { status: 409, data: { error: { code: 'preview_changed', message: 'x' } } } })
    const wrapper = mountDialog()
    await flushPromises()
    await wrapper.find('textarea').setValue('Podáno z předchozího programu')
    await wrapper.find('[data-action="record"]').trigger('click')
    await flushPromises()

    expect(epoSubmissionsApi.previewExternal).toHaveBeenCalledTimes(2)
    expect(wrapper.text()).toContain('T:accounting.vat_clearing_review.preview_changed')
  })

  it('bez práva účtovat nejde nic zaškrtnout a vysvětlí, že nález převezme kontrola uzávěrky', async () => {
    vi.mocked(epoSubmissionsApi.previewExternal).mockResolvedValue({ ...preview, can_post: false })
    const wrapper = mountDialog()
    await flushPromises()
    expect((wrapper.find('[data-testid="clear-2091-03"]').element as HTMLInputElement).disabled).toBe(true)
    expect(wrapper.find('[data-period="2091-03"]').text()).toContain('T:accounting.vat_clearing_review.hint.no_permission')
  })
})
