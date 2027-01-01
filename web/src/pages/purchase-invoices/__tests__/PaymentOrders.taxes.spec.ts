import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, shallowMount } from '@vue/test-utils'
import PaymentOrders from '../PaymentOrders.vue'
import type { PayerAccount, TaxPaymentCandidate } from '@/api/paymentOrders'

const m = vi.hoisted(() => ({
  list: vi.fn(), candidates: vi.fn(), create: vi.fn(), markOrdered: vi.fn(), download: vi.fn(),
  success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn(),
}))
vi.mock('@/api/paymentOrders', () => ({
  paymentOrdersApi: {
    list: m.list, candidates: m.candidates, create: m.create, markOrdered: m.markOrdered,
    downloadPaymentOrder: m.download,
  },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true, canRead: () => true }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: m.error, warning: m.warning, info: m.info }) }))
vi.mock('vue-i18n', async importOriginal => ({ ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: {} }), useRouter: () => ({ push: vi.fn() }) }))

const payer = { id: 7, code: 'CZK', label: 'Synthetic account', account_number: '1000000005', bank_code: '0100', iban: null, bic: null } as unknown as PayerAccount
const tax = (over: Partial<TaxPaymentCandidate>): TaxPaymentCandidate => ({
  key: 'vat:11', kind: 'vat', id: 11, label: 'DPH 2026 Q3', amount: 1000, due_date: '2026-10-26',
  office_name: 'Finanční úřad pro Plzeňský kraj', account_number: '705-77627311', bank_code: '0710',
  iban: null, account: '705-77627311/0710', variable_symbol: '24681357', ordered_at: null, ...over,
})
const empty = { data: [], meta: { total: 0, page: 1, pages: 1, per_page: 50 } }

type State = {
  toggleTax: (c: TaxPaymentCandidate) => void
  createAndDownload: (format: 'abo' | 'pdf_qr') => Promise<void>
  markOnly: () => Promise<void>
  markPaid: boolean
  selectedTotal: number
  taxCandidates: TaxPaymentCandidate[]
}

beforeEach(() => {
  vi.clearAllMocks()
  m.list.mockResolvedValue(empty)
  m.candidates.mockResolvedValue({
    ...empty,
    payer_accounts: [payer],
    tax_candidates: [tax({}), tax({ key: 'advance:21', kind: 'advance', id: 21, label: 'Záloha DPPO 4/2026', amount: 173000 }),
      tax({ key: 'advance:22', kind: 'advance', id: 22, account_number: null, account: null })],
  })
  m.create.mockResolvedValue({ order_id: 5, view: { item_count: 2 }, skipped: [], clamped_date: false })
})

describe('Platební příkazy — daně finančnímu úřadu', () => {
  it('posílá vybrané daně jako ID závazků, ne jako účet a částku', async () => {
    const wrapper = shallowMount(PaymentOrders)
    await flushPromises()
    const vm = wrapper.vm as unknown as State
    const [vat, advance, noOffice] = vm.taxCandidates
    vm.toggleTax(vat)
    vm.toggleTax(advance)
    vm.toggleTax(noOffice)
    expect(vm.selectedTotal).toBe(174000)

    await vm.createAndDownload('abo')
    expect(m.create).toHaveBeenCalledWith(expect.objectContaining({
      invoice_ids: [],
      tax_submission_ids: [11],
      tax_advance_ids: [21],
      payer_currency_id: 7,
    }))
    wrapper.unmount()
  })

  it('stáhne PDF s QR platbami pro vybrané přiznání i zálohu', async () => {
    const wrapper = shallowMount(PaymentOrders, {
      global: { stubs: { BulkActionBar: { template: '<div><slot /></div>' } } },
    })
    await flushPromises()
    const vm = wrapper.vm as unknown as State
    vm.toggleTax(vm.taxCandidates[0])
    vm.toggleTax(vm.taxCandidates[1])
    await wrapper.vm.$nextTick()
    const button = wrapper.findAll('button').find(b => b.text() === 'payment_order.export_pdf_qr')
    expect(button).toBeDefined()
    await button!.trigger('click')
    await flushPromises()
    expect(m.create).toHaveBeenCalledWith(expect.objectContaining({ tax_submission_ids: [11], tax_advance_ids: [21] }))
    expect(m.download).toHaveBeenCalledWith(5, 'pdf_qr')
    wrapper.unmount()
  })

  it('po chybě stažení nabídne běžné PDF uloženého příkazu bez dalšího označení dokladů', async () => {
    const wrapper = shallowMount(PaymentOrders)
    await flushPromises()
    const vm = wrapper.vm as unknown as State
    vm.toggleTax(vm.taxCandidates[0])
    vm.markPaid = true
    m.download.mockRejectedValueOnce(new Error('HTTP 503'))
    await vm.createAndDownload('pdf_qr')
    expect(m.create).toHaveBeenCalledWith(expect.objectContaining({ mark_paid: true }))
    expect(vm.selectedTotal).toBe(0)
    const failure = wrapper.get('[role="alert"]')
    expect(failure.text()).toContain('payment_order.saved_download_failed')
    await failure.get('button').trigger('click')
    await flushPromises()
    expect(m.download.mock.calls).toEqual([[5, 'pdf_qr'], [5, 'pdf']])
    expect(m.create).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('„Jen označit" daně neoznačuje', async () => {
    const wrapper = shallowMount(PaymentOrders)
    await flushPromises()
    const vm = wrapper.vm as unknown as State
    vm.toggleTax(vm.taxCandidates[0])
    await vm.markOnly()
    expect(m.markOrdered).not.toHaveBeenCalled()
    expect(m.error).toHaveBeenCalledWith('payment_order.tax_mark_only_unsupported')
    wrapper.unmount()
  })

  describe('datum platby', () => {
    beforeEach(() => { vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-01T12:00:00') }) })
    afterEach(() => { vi.useRealTimers() })

    const mountWith = async (taxes: TaxPaymentCandidate[]) => {
      m.candidates.mockResolvedValue({ ...empty, payer_accounts: [payer], tax_candidates: taxes })
      const wrapper = shallowMount(PaymentOrders)
      await flushPromises()
      return wrapper
    }
    const advance = tax({ key: 'advance:21', kind: 'advance', id: 21, amount: 173000, due_date: '2027-03-15' })

    it('předvyplní splatnost daně a po splatnosti dnešek', async () => {
      const wrapper = await mountWith([tax({}), advance])
      const vm = wrapper.vm as unknown as State
      vm.toggleTax(vm.taxCandidates[0])
      vm.toggleTax(vm.taxCandidates[1])
      await wrapper.vm.$nextTick()
      expect(wrapper.findAllComponents({ name: 'DateInput' }).map(d => d.props('modelValue'))).toContain('2027-03-15')
      expect(wrapper.find('[data-test="planned-orders"]').text()).toContain('173')

      await vm.createAndDownload('abo')
      expect(m.create).toHaveBeenCalledWith(expect.objectContaining({
        payment_date: '2027-01-01',
        tax_payment_dates: { 'vat:11': '2027-01-01', 'advance:21': '2027-03-15' },
      }))
      wrapper.unmount()
    })

    it('odešle ručně změněné datum a stáhne soubor za každý příkaz', async () => {
      m.create.mockResolvedValue({
        order_id: 5, view: { item_count: 1 }, skipped: [], clamped_date: false,
        orders: [{ id: 5, payment_date: '2027-01-01' }, { id: 6, payment_date: '2027-03-10' }],
      })
      const wrapper = await mountWith([tax({}), advance])
      const vm = wrapper.vm as unknown as State
      vm.toggleTax(vm.taxCandidates[0])
      vm.toggleTax(vm.taxCandidates[1])
      const field = wrapper.findAllComponents({ name: 'DateInput' }).find(d => d.props('modelValue') === '2027-03-15')
      field!.vm.$emit('change', '2027-03-10')
      await vm.createAndDownload('abo')
      expect(m.create).toHaveBeenCalledWith(expect.objectContaining({
        tax_payment_dates: { 'vat:11': '2027-01-01', 'advance:21': '2027-03-10' },
      }))
      expect(m.download.mock.calls).toEqual([[5, 'abo'], [6, 'abo']])
      wrapper.unmount()
    })
  })
})
