import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'

const m = vi.hoisted(() => ({
  purchasePreview: vi.fn(),
  purchaseRenumber: vi.fn(),
  agendaPreview: vi.fn(),
  agendaRenumber: vi.fn(),
  listRegisters: vi.fn(),
  numberSeriesOptions: vi.fn(),
  replace: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  writable: new Set<string>(),
  query: {} as Record<string, string>,
  mode: 'double_entry',
}))

vi.mock('@/api/purchaseInvoices', () => ({
  purchaseInvoicesApi: { renumberPreview: m.purchasePreview, renumber: m.purchaseRenumber },
}))
vi.mock('@/api/renumber', () => ({
  renumberApi: { preview: m.agendaPreview, renumber: m.agendaRenumber },
}))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: m.listRegisters } }))
vi.mock('@/api/numberSeries', () => ({ numberSeriesApi: { options: m.numberSeriesOptions } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: () => 'chyba',
  apiErrorCode: (e: any) => e?.response?.data?.error?.code ?? '',
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.toastSuccess, error: m.toastError }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canWrite: (key: string) => m.writable.has(key),
    isClientRole: false,
    hasCommercialFeatures: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: m.mode } }),
}))
const route = reactive({ query: m.query })
vi.mock('vue-router', () => ({
  useRoute: () => route,
  useRouter: () => ({ replace: m.replace }),
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key }),
}))

import Renumber from '../Renumber.vue'

const emptyPlan = { period: '209908', date_basis: 'issue', changes: [], kept: [], blocked: [] }

function purchaseRow(id: number, varsymbol: string, extra: Record<string, unknown> = {}) {
  return {
    id, varsymbol, vendor_invoice_number: `DOD-${id}`, vendor_name: 'Syntetický dodavatel', document_kind: 'invoice',
    issue_date: '2099-08-02', received_at: '2099-08-20', tax_date: '', date: '2099-08-20', date_fallback: false,
    ...extra,
  }
}

function receivedPlan() {
  return {
    period: '209908',
    date_basis: 'received',
    changes: [
      purchaseRow(2, 'PF9908002', { issue_date: '2099-08-10', received_at: '0000-00-00', date: '2099-08-10', date_fallback: true, new_varsymbol: 'PF9908001', changed: true }),
      purchaseRow(1, 'PF9908001', { new_varsymbol: 'PF9908002', changed: true }),
      purchaseRow(4, 'PF9907002', { issue_date: '2099-07-31', received_at: '2099-08-21', date: '2099-08-21', new_varsymbol: 'PF9908003', changed: true, from_period: '209907' }),
    ],
    kept: [purchaseRow(3, 'PF9907001', { issue_date: '2099-07-30', received_at: '2099-08-03', date: '2099-08-03', reason: 'number_month_locked', from_period: '209907' })],
    blocked: [],
  }
}

function cashPlan() {
  return {
    period: '209908',
    changes: [
      { id: 2, number: 'VPD-2099-0002', new_number: 'VPD-2099-0001', changed: true, date: '2099-08-05', partner: 'Syntetický partner', description: 'Kancelář', amount: 100, currency: 'CZK', status: 'posted', doc_type: 'out' },
      { id: 1, number: 'VPD-2099-0001', new_number: 'VPD-2099-0002', changed: true, date: '2099-08-20', partner: 'Syntetický partner', description: 'Pošta', amount: 50, currency: 'CZK', status: 'posted', doc_type: 'out' },
    ],
    kept: [{ id: 3, number: 'PPD-2099-0001', date: '2099-08-01', partner: '', description: 'Tržba', amount: 10, currency: 'CZK', status: 'posted', doc_type: 'in', reason: 'cash_in' }],
    blocked: [],
  }
}

describe('Renumber', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.writable.clear()
    for (const key of Object.keys(route.query)) delete route.query[key]
    m.mode = 'double_entry'
    m.purchasePreview.mockResolvedValue(emptyPlan)
    m.agendaPreview.mockResolvedValue(emptyPlan)
    m.listRegisters.mockResolvedValue([{ id: 7, name: 'Hlavní', is_default: true }, { id: 8, name: 'Vedlejší', is_default: false }])
    m.numberSeriesOptions.mockResolvedValue({ kind: 'purchase', series: [] })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
  })

  it('ukáže jen záložky agend s právem zápisu a výchozí jsou přijaté doklady', async () => {
    m.writable = new Set(['purchase_invoices', 'other_items'])
    const wrapper = mount(Renumber)
    await flushPromises()

    const tabs = wrapper.findAll('[role="tab"]').map(t => t.attributes('data-test'))
    expect(tabs).toEqual(['renumber-tab-purchase', 'renumber-tab-other_receivable', 'renumber-tab-other_payable'])
    expect(m.purchasePreview).toHaveBeenCalled()
    expect(m.agendaPreview).not.toHaveBeenCalled()

    await wrapper.find('[data-test="renumber-tab-other_payable"]').trigger('click')
    expect(m.replace).toHaveBeenCalledWith({ query: { agenda: 'other_payable' } })
  })

  it('bez práva k přijatým otevře první dostupnou agendu, interní doklady jen v podvojném účetnictví', async () => {
    m.writable = new Set(['accounting.journal.write'])
    m.mode = 'tax_evidence'
    const wrapper = mount(Renumber)
    await flushPromises()
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(0)
    expect(m.agendaPreview).not.toHaveBeenCalled()
    expect(m.purchasePreview).not.toHaveBeenCalled()

    m.mode = 'double_entry'
    const second = mount(Renumber)
    await flushPromises()
    expect(m.agendaPreview).toHaveBeenCalledWith('internal', expect.any(String), { register_id: undefined })
    second.unmount()
  })

  it('pokladna načte pokladny, náhled podle výchozí pokladny a přečísluje ji', async () => {
    m.writable = new Set(['purchase_invoices', 'cash.document.write'])
    route.query.agenda = 'cash'
    m.agendaPreview.mockResolvedValue(cashPlan())
    m.agendaRenumber.mockResolvedValue({ ...cashPlan(), renumbered: 2 })
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(m.listRegisters).toHaveBeenCalledTimes(1)
    expect(m.agendaPreview).toHaveBeenCalledWith('cash', expect.any(String), { register_id: 7 })
    expect(wrapper.text()).toContain('VPD-2099-0002')
    expect(wrapper.text()).toContain('cash.type.out_short')
    expect(m.purchasePreview).not.toHaveBeenCalled()

    await wrapper.find('[data-test="renumber-register"]').setValue('8')
    await flushPromises()
    expect(m.agendaPreview).toHaveBeenLastCalledWith('cash', expect.any(String), { register_id: 8 })

    await wrapper.find('[data-test="renumber-run"]').trigger('click')
    await flushPromises()
    expect(m.agendaRenumber).toHaveBeenCalledWith('cash', expect.any(String), { register_id: 8 })
  })

  it('přijaté doklady: výchozí volbu převezme z náhledu, změna přenačte náhled a přečíslování ji pošle', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.purchasePreview.mockResolvedValueOnce({ ...emptyPlan, date_basis: 'received' })
    m.purchasePreview.mockResolvedValue(receivedPlan())
    m.purchaseRenumber.mockResolvedValue({ ...receivedPlan(), renumbered: 2 })
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(m.purchasePreview).toHaveBeenNthCalledWith(1, expect.any(String), undefined)
    const select = wrapper.find('[data-test="renumber-basis"]')
    expect((select.element as HTMLSelectElement).value).toBe('received')
    expect(wrapper.text()).toContain('purchase_invoice.renumber.period_by_basis.received')

    await select.setValue('issue')
    await flushPromises()
    expect(m.purchasePreview).toHaveBeenLastCalledWith(expect.any(String), 'issue')

    await select.setValue('received')
    await flushPromises()
    expect(m.purchasePreview).toHaveBeenLastCalledWith(expect.any(String), 'received')
    expect(wrapper.find('[data-test="renumber-col-issued"]').text()).toBe('purchase_invoice.renumber.col_date')
    expect(wrapper.find('[data-test="renumber-col-received"]').text()).toBe('purchase_invoice.renumber.col_received')
    expect(wrapper.find('[data-test="renumber-col-taxDate"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="renumber-fallback"]').text()).toBe('purchase_invoice.renumber.fallback.received')

    await wrapper.find('[data-test="renumber-kept"] button').trigger('click')
    expect(wrapper.find('[data-test="renumber-kept-reason-3"]').text()).toBe('purchase_invoice.renumber.reason.number_month_locked')

    await wrapper.find('[data-test="renumber-run"]').trigger('click')
    await flushPromises()
    expect(m.purchaseRenumber).toHaveBeenCalledWith(expect.any(String), 'received')
  })

  it('podle DUZP ukáže i sloupec DUZP', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.purchasePreview.mockResolvedValue({ ...receivedPlan(), date_basis: 'tax' })
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(wrapper.find('[data-test="renumber-col-taxDate"]').text()).toBe('purchase_invoice.renumber.col_tax_date')
    expect(wrapper.find('[data-test="renumber-fallback"]').text()).toBe('purchase_invoice.renumber.fallback.tax')
  })

  it('rozliší převedené řady bez názvu a použije vybrané ID v náhledu', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.numberSeriesOptions.mockResolvedValue({
      kind: 'purchase',
      series: [
        { id: 31, label: '', name: '', storage: 'legacy', prefix: 'PF', template: '{PREFIX}{YY}{MM}{CCC}' },
        { id: 32, label: '', name: ' ', storage: 'legacy', prefix: 'PF', template: '{PREFIX}{YY}{MM}{CCC}' },
        { id: 33, label: 'Dovoz', name: 'Dovoz', storage: 'native', prefix: null, template: 'D-{YY}-{CCC}', next_preview: 'D-99-001' },
      ],
    })
    const wrapper = mount(Renumber)
    await flushPromises()

    const select = wrapper.get('[data-test="renumber-series"]')
    expect(select.findAll('optgroup option').map(option => option.text())).toEqual([
      'number_series.kinds.purchase (PF{YY}{MM}{CCC}) · #31',
      'number_series.kinds.purchase (PF{YY}{MM}{CCC}) · #32',
      'purchase_invoice.renumber.series_example:{"name":"Dovoz","number":"D-99-001"}',
    ])

    await select.setValue('32')
    await flushPromises()
    expect(m.purchasePreview).toHaveBeenLastCalledWith(expect.any(String), 'issue', {
      period_to: expect.any(String), number_series_id: 32,
    })
  })

  it('přijaté doklady: doklad s číslem jiného měsíce má poznámku o přesunu a dialog vysvětlí nastavení', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.purchasePreview.mockResolvedValue(receivedPlan())
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(wrapper.find('[data-test="renumber-basis-hint"]').text()).toBe('purchase_invoice.renumber.basis_hint')
    expect(wrapper.find('[data-test="renumber-col-note"]').text()).toBe('purchase_invoice.renumber.col_note')
    expect(wrapper.find('[data-test="renumber-moved-4"]').text()).toBe('purchase_invoice.renumber.moved_from:{"period":"07/2099"}')
    expect(wrapper.find('[data-test="renumber-moved-1"]').text()).toBe('')
  })

  it('bez přesunů z jiného měsíce sloupec poznámky nezobrazí', async () => {
    m.writable = new Set(['purchase_invoices'])
    const plan = receivedPlan()
    plan.changes = plan.changes.slice(0, 2)
    m.purchasePreview.mockResolvedValue(plan)
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(wrapper.find('[data-test="renumber-col-note"]').exists()).toBe(false)
  })

  it('texty úvodu, data a ponechaných čísel odpovídají režimu podle číselných řad', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.purchasePreview.mockResolvedValue(receivedPlan())
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(wrapper.find('[data-test="renumber-intro"]').text()).toBe('purchase_invoice.renumber.intro')
    expect(wrapper.find('[data-test="renumber-kept"]').text()).toContain('purchase_invoice.renumber.kept_hint')
    expect(wrapper.find('[data-test="renumber-kept"]').text()).not.toContain('kept_hint_series')

    await wrapper.get('[data-test="renumber-series"]').setValue('all')
    await flushPromises()
    expect(wrapper.find('[data-test="renumber-intro"]').text()).toBe('purchase_invoice.renumber.intro_series')
    expect(wrapper.find('[data-test="renumber-basis-hint"]').text()).toBe('purchase_invoice.renumber.basis_hint_series')
    expect(wrapper.find('[data-test="renumber-kept"]').text()).toContain('purchase_invoice.renumber.kept_hint_series')
  })

  it('výchozí režim vysvětlí ponechané doklady vlastních řad a nabídne přepnutí na číselné řady', async () => {
    m.writable = new Set(['purchase_invoices'])
    const plan = receivedPlan()
    plan.kept = [purchaseRow(5, 'D-99-001', { reason: 'native_series' })]
    m.purchasePreview.mockResolvedValue(plan)
    const wrapper = mount(Renumber)
    await flushPromises()

    expect(wrapper.find('[data-test="renumber-native-hint"]').text()).toContain('purchase_invoice.renumber.native_series_hint')
    await wrapper.find('[data-test="renumber-kept"] button').trigger('click')
    expect(wrapper.find('[data-test="renumber-kept-reason-5"]').text()).toBe('purchase_invoice.renumber.reason.native_series')

    await wrapper.get('[data-test="renumber-switch-series"]').trigger('click')
    await flushPromises()
    expect(m.purchasePreview).toHaveBeenLastCalledWith(expect.any(String), 'received', {
      period_to: expect.any(String), number_series_id: undefined,
    })
    expect(wrapper.find('[data-test="renumber-native-hint"]').exists()).toBe(false)
  })

  it('zastaralý náhled nehlásí jako chybu, zablokuje přečíslování a nabídne nový náhled', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.purchasePreview.mockResolvedValue({ ...receivedPlan(), hash: 'h1' })
    m.purchaseRenumber.mockRejectedValue({ response: { status: 409, data: { error: { code: 'renumber_plan_stale' } } } })
    const wrapper = mount(Renumber)
    await flushPromises()
    const calls = m.purchasePreview.mock.calls.length

    await wrapper.find('[data-test="renumber-run"]').trigger('click')
    await flushPromises()
    expect(m.toastError).not.toHaveBeenCalled()
    expect(m.purchasePreview).toHaveBeenCalledTimes(calls)
    expect(wrapper.find('[data-test="renumber-stale"]').text()).toContain('purchase_invoice.renumber.stale_plan')
    expect(wrapper.find('[data-test="renumber-run"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-test="renumber-stale-reload"]').trigger('click')
    await flushPromises()
    expect(m.purchasePreview).toHaveBeenCalledTimes(calls + 1)
    expect(wrapper.find('[data-test="renumber-stale"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="renumber-run"]').attributes('disabled')).toBeUndefined()
  })

  it('jiná chyba přečíslování zůstane chybou a náhled se načte znovu', async () => {
    m.writable = new Set(['purchase_invoices'])
    m.purchasePreview.mockResolvedValue({ ...receivedPlan(), hash: 'h1' })
    m.purchaseRenumber.mockRejectedValue({ response: { status: 409, data: { error: { code: 'period_locked' } } } })
    const wrapper = mount(Renumber)
    await flushPromises()

    await wrapper.find('[data-test="renumber-run"]').trigger('click')
    await flushPromises()
    expect(m.toastError).toHaveBeenCalledWith('chyba')
    expect(wrapper.find('[data-test="renumber-stale"]').exists()).toBe(false)
  })
})
