import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  offsetContext: vi.fn(),
  offsetLines: vi.fn(),
  offsetPreview: vi.fn(),
  offset: vi.fn(),
  attachOffset: vi.fn(),
  listAccounts: vi.fn(),
  success: vi.fn(),
}))

vi.mock('@/api/otherItems', () => ({
  otherItemsApi: { offsetContext: m.offsetContext, offsetLines: m.offsetLines, offsetPreview: m.offsetPreview, offset: m.offset, attachOffset: m.attachOffset },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: m.listAccounts } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (v: string) => v,
  formatMoney: (v: number, currency = 'CZK') => `${v} ${currency}`,
  formatNumber: (v: number) => String(v),
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key,
    te: (key: string) => key.startsWith('other_items.error.'),
  }),
}))

import OtherItemOffsetModal from '../OtherItemOffsetModal.vue'

const stubs = {
  Modal: { template: '<div><slot /><slot name="footer" /></div>' },
  RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
  DateInput: { props: ['modelValue'], template: '<input data-test="date" :value="modelValue" />' },
  ChartAccountSelect: {
    name: 'ChartAccountSelect',
    props: ['modelValue', 'accounts'],
    emits: ['update:modelValue'],
    template: '<input data-test="account" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
  },
}

const item = { id: 7, side: 'receivable', currency: 'CZK', document_no: 'OP2099001', remaining_amount: 1000 }
const context = {
  supported: true,
  account: { id: 31, code: '315' },
  side: 'credit',
  remaining: 1000,
  suggested_accounts: [
    { account_id: 395, account_code: '395', name: 'Vnitřní zúčtování' },
    { account_id: 321, account_code: '321', name: 'Dodavatelé' },
  ],
}
const accounts = [
  { id: 395, account_code: '395', parent_id: null, is_active: true, account_type: 'asset' },
  { id: 321, account_code: '321', parent_id: null, is_active: true, account_type: 'liability' },
  { id: 31, account_code: '315', parent_id: null, is_active: true, account_type: 'asset' },
  { id: 343, account_code: '343', parent_id: null, is_active: true, account_type: 'liability' },
  { id: 518, account_code: '518', parent_id: null, is_active: true, account_type: 'expense' },
  { id: 751, account_code: '751', parent_id: null, is_active: true, account_type: 'offbalance' },
]

function mountModal(props: Record<string, unknown> = {}) {
  return mount(OtherItemOffsetModal, {
    props: { item, canPost: true, canAttach: true, ...props } as any,
    global: { stubs },
  })
}

describe('OtherItemOffsetModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.offsetContext.mockResolvedValue(context)
    m.listAccounts.mockResolvedValue(accounts)
    m.offsetLines.mockResolvedValue([])
  })

  it('zaúčtuje zápočet s předvoleným protiúčtem, zbývající částkou a náhledem kontace', async () => {
    m.offset.mockResolvedValue({ ...item, remaining_amount: 0 })
    const wrapper = mountModal()
    await flushPromises()

    expect(wrapper.findAll('[role="tab"]').map(tab => tab.text())).toEqual(['other_items.offset.tab_post', 'other_items.offset.tab_attach'])
    expect(wrapper.get('[data-test="offset-posting-hint"]').text()).toContain('395 MD / 315 D')
    // Protiúčet jen rozvahový, bez DPH 343 a účtu položky.
    expect(wrapper.findComponent({ name: 'ChartAccountSelect' }).props('accounts').map((a: { account_code: string }) => a.account_code))
      .toEqual(['395', '321'])
    await wrapper.findAll('[data-test="offset-suggested"] button')[1].trigger('click')
    expect(wrapper.get('[data-test="offset-posting-hint"]').text()).toContain('321 MD / 315 D')

    await wrapper.get('[data-test="offset-submit"]').trigger('click')
    await flushPromises()
    expect(m.offset).toHaveBeenCalledWith(7, expect.objectContaining({ account_id: 321, amount: 1000, note: null }))
    expect(wrapper.emitted('done')?.[0]?.[0]).toMatchObject({ remaining_amount: 0 })
  })

  it('závazek účtuje účet položky na MD', async () => {
    m.offsetContext.mockResolvedValue({ ...context, account: { id: 32, code: '325' }, side: 'debit' })
    const wrapper = mountModal({ item: { ...item, side: 'payable' } })
    await flushPromises()
    expect(wrapper.get('[data-test="offset-posting-hint"]').text()).toContain('325 MD / 395 D')
  })

  it('přiřadí vybraný řádek deníku nejvýš do volné částky', async () => {
    m.offsetLines.mockResolvedValue([{
      line_id: 55, entry_id: 9, line_no: 2, account_code: '315', side: 'credit', entry_date: '2099-02-12',
      document_no: 'ID2099001', description: 'Zápočet', line_amount: 700, free_amount: 400,
    }])
    m.attachOffset.mockResolvedValue({ ...item, remaining_amount: 600 })
    const wrapper = mountModal({ canPost: false })
    await flushPromises()

    expect(wrapper.findAll('[role="tab"]')).toHaveLength(0)
    expect(m.listAccounts).not.toHaveBeenCalled()
    expect((wrapper.get('[data-test="offset-submit"]').element as HTMLButtonElement).disabled).toBe(true)
    await wrapper.get('[data-test="offset-line"]').trigger('click')
    await wrapper.get('[data-test="offset-submit"]').trigger('click')
    await flushPromises()
    expect(m.attachOffset).toHaveBeenCalledWith(7, { line_id: 55, amount: 400 })
  })

  it('přeložená chyba ukáže podrobnost ze serveru', async () => {
    m.offset.mockRejectedValue({ response: { data: { error: {
      code: 'other_items.error.overpayment', message: 'Částka převyšuje zbývající dluh 1 000,00 Kč.', details: { remaining: 1000 },
    } } } })
    const wrapper = mountModal()
    await flushPromises()
    await wrapper.get('[data-test="offset-submit"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="offset-error"]').text()).toBe('other_items.error.overpayment:{"remaining":"1000 CZK","free":"","item_date":"","document_no":"","account":""}')
  })

  it('nepodporovanou položku nenabídne k vyrovnání (obecný důvod)', async () => {
    m.offsetContext.mockResolvedValue({ ...context, supported: false })
    const wrapper = mountModal()
    await flushPromises()
    expect(wrapper.get('[data-test="offset-error"]').text()).toBe('other_items.offset.unsupported')
    expect((wrapper.get('[data-test="offset-submit"]').element as HTMLButtonElement).disabled).toBe(true)
  })

  describe('eurová položka', () => {
    const euroItem = { ...item, side: 'payable', currency: 'EUR', remaining_amount: 100 }
    const euroContext = { ...context, currency: 'EUR', unsupported_reason: null, account: { id: 32, code: '325' }, side: 'debit', remaining: 100 }
    const preview = {
      currency: 'EUR', amount: 40, date: '2099-09-15', rate: 24, rate_date: '2099-09-15', rate_source: 'cnb',
      open_amount: 100, open_carrying: 2500, carrying_released: 1000, counter_value: 960, fx_difference: -40,
      fx_kind: 'gain', fx_account: '663', counter_foreign: false,
      lines: [
        { account_code: '325', side: 'debit', amount: 960, pair_no: 1 },
        { account_code: '395', side: 'credit', amount: 960, pair_no: 1 },
        { account_code: '325', side: 'debit', amount: 40, pair_no: 2 },
        { account_code: '663', side: 'credit', amount: 40, pair_no: 2 },
      ],
    }

    beforeEach(() => {
      vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
      m.offsetContext.mockResolvedValue(euroContext)
      m.offsetPreview.mockResolvedValue(preview)
    })
    afterEach(() => { vi.useRealTimers() })

    async function settle() {
      await flushPromises()
      vi.advanceTimersByTime(350)
      await flushPromises()
    }

    it('částku zadá v EUR a před potvrzením ukáže kurz, účetní hodnotu a kurzový zisk', async () => {
      m.offset.mockResolvedValue({ ...euroItem, remaining_amount: 60 })
      const wrapper = mountModal({ item: euroItem })
      await settle()

      expect(wrapper.text()).toContain('other_items.offset.amount_currency:{"currency":"EUR"}')
      expect(wrapper.find('[data-test="offset-posting-hint"]').exists()).toBe(false)
      await wrapper.get('[data-test="offset-amount"]').setValue('40')
      await settle()

      expect(m.offsetPreview).toHaveBeenLastCalledWith(7, expect.objectContaining({ amount: 40, account_id: 395 }))
      expect(wrapper.get('[data-test="offset-preview-rate"]').text()).toContain('24 Kč/EUR')
      expect(wrapper.get('[data-test="offset-preview-carrying"]').text()).toContain('1000 CZK')
      expect(wrapper.get('[data-test="offset-preview-value"]').text()).toBe('960 CZK')
      expect(wrapper.get('[data-test="offset-preview-fx"]').text()).toBe('other_items.offset.preview.fx_gain:{"amount":"40 CZK","account":"663"}')
      expect(wrapper.findAll('[data-test="offset-preview-lines"] li').map(li => li.text())).toEqual([
        '325 other_items.posting.debit 960 CZK', '395 other_items.posting.credit 960 CZK',
        '325 other_items.posting.debit 40 CZK', '663 other_items.posting.credit 40 CZK',
      ])

      await wrapper.get('[data-test="offset-submit"]').trigger('click')
      await flushPromises()
      expect(m.offset).toHaveBeenCalledWith(7, expect.objectContaining({ account_id: 395, amount: 40 }))
    })

    it('chybějící kurz odkáže na kurzy a zaúčtování nepustí', async () => {
      m.offsetPreview.mockRejectedValue({ response: { data: { error: { code: 'other_items.error.fx_rate_unavailable', message: 'Kurz EUR není k dispozici.' } } } })
      const wrapper = mountModal({ item: euroItem })
      await settle()

      expect(wrapper.get('[data-test="offset-preview-error"]').text()).toBe('other_items.error.fx_rate_unavailable:{"remaining":"","free":"","item_date":"","document_no":"","account":""}')
      expect(wrapper.get('[data-test="offset-fix-rates"]').attributes('data-to')).toContain('fx-rates')
      expect((wrapper.get('[data-test="offset-submit"]').element as HTMLButtonElement).disabled).toBe(true)
    })

    it('přiřadí jen celý eurový řádek a odmítnutí účetní hodnoty vede na zaúčtování z položky', async () => {
      m.offsetLines.mockResolvedValue([{
        line_id: 56, entry_id: 10, line_no: 1, account_code: '325', side: 'debit', entry_date: '2099-09-15',
        document_no: 'ZAP2099', description: 'Zápočet', line_amount: 960, free_amount: 960, currency_code: 'EUR', amount_foreign: 40,
      }])
      m.attachOffset.mockRejectedValue({ response: { data: { error: {
        code: 'other_items.error.offset_line_carrying', message: 'Zápis neodúčtuje účetní hodnotu.', details: { document_no: 'ZAP2099', carrying: 1000 },
      } } } })
      const wrapper = mountModal({ item: euroItem, canPost: true })
      await settle()
      await wrapper.findAll('[role="tab"]')[1].trigger('click')
      await settle()

      expect(wrapper.get('[data-test="offset-line"]').text()).toContain('40 EUR')
      await wrapper.get('[data-test="offset-line"]').trigger('click')
      const input = wrapper.get('[data-test="offset-attach-amount"]')
      expect((input.element as HTMLInputElement).readOnly).toBe(true)
      await wrapper.get('[data-test="offset-submit"]').trigger('click')
      await flushPromises()

      expect(m.attachOffset).toHaveBeenCalledWith(7, { line_id: 56, amount: 40 })
      expect(wrapper.get('[data-test="offset-error"]').text()).toContain('"carrying":"1000 CZK"')
      await wrapper.get('[data-test="offset-fix-post"]').trigger('click')
      await settle()
      expect(wrapper.find('[data-test="offset-post"]').exists()).toBe(true)
    })

    it('bez eurových řádků nabídne zaúčtování z položky', async () => {
      const wrapper = mountModal({ item: euroItem, canPost: true })
      await settle()
      await wrapper.findAll('[role="tab"]')[1].trigger('click')
      await settle()

      expect(wrapper.get('[data-test="offset-no-lines"]').text()).toContain('other_items.offset.no_lines_euro')
      await wrapper.get('[data-test="offset-no-lines-post"]').trigger('click')
      await settle()
      expect(wrapper.find('[data-test="offset-post"]').exists()).toBe(true)
    })

    it('položka na nevhodném účtu vysvětlí důvod a nabídne opravu zaúčtování', async () => {
      m.offsetContext.mockResolvedValue({ ...euroContext, supported: false, unsupported_reason: 'foreign_item_account' })
      const wrapper = mountModal({ item: euroItem, canRepost: true })
      await settle()

      expect(wrapper.get('[data-test="offset-error"]').text()).toBe('other_items.offset.unsupported_reason.foreign_item_account')
      expect(m.offsetPreview).not.toHaveBeenCalled()
      await wrapper.get('[data-test="offset-fix-repost"]').trigger('click')
      expect(wrapper.emitted('repost')).toHaveLength(1)
    })
  })
})
