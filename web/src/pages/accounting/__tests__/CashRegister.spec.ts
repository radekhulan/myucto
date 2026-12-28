import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { computed, ref } from 'vue'
import type { CashDocument, CashDocumentStatus } from '@/api/cash'

const m = vi.hoisted(() => ({
  listRegisters: vi.fn(),
  listDocuments: vi.fn(),
  getDocument: vi.fn(),
  route: { query: {} as Record<string, string> },
  deleteDocument: vi.fn(),
  postDocument: vi.fn(),
  reverseDocument: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  toastWarning: vi.fn(),
  canWrite: vi.fn((_permission: string) => true),
  canRead: vi.fn((_permission: string) => false),
  commercial: true,
  supplier: { currentSupplier: { accounting_mode: 'tax_evidence' } as { accounting_mode: string } },
}))

vi.mock('@/api/cash', () => ({
  cashApi: {
    listRegisters: m.listRegisters,
    listDocuments: m.listDocuments,
    getDocument: m.getDocument,
    deleteDocument: m.deleteDocument,
    postDocument: m.postDocument,
    reverseDocument: m.reverseDocument,
    documentPdfUrl: (id: number) => `/pdf/${id}`,
  },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite, canRead: m.canRead, get hasCommercialFeatures() { return m.commercial } }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/api/accounting', () => ({
  accountingApi: { accountingDocumentPdfUrl: (source: string, id: number) => `/pdf/${source}/${id}` },
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.toastSuccess, error: m.toastError, warning: m.toastWarning }),
}))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number, currency?: string) => currency ? `${v} ${currency}` : String(v),
  formatDate: (v: string) => v,
}))
vi.mock('@/composables/useTablePrefs', () => ({
  useTablePrefs: (_k: string, columns: any[]) => ({
    columns,
    isVisible: () => true,
    densityClass: computed(() => ''),
  }),
}))
vi.mock('@/composables/useSavedFilters', () => ({
  useSavedFilters: () => ({
    filters: ref([]),
    activeId: ref(null),
    ready: ref(true),
    applyDefaultIfAny: async () => false,
    apply: () => undefined,
    clearActive: () => undefined,
  }),
  savedFilterTone: () => 'neutral',
}))
vi.mock('@/components/ui/buttonStyles', () => ({
  ICONS: { edit: 'M0 0', check: 'M0 0', download: 'M0 0', uturn: 'M0 0', trash: 'M0 0', doc: 'M0 0', plus: 'M0 0', x: 'M0 0' },
  BTN_BASE: 'btn',
  FILLED: { primary: '', success: '', warning: '', danger: '', neutral: '', accent: '' },
  OUTLINE: { primary: '', success: '', warning: '', danger: '', neutral: '', accent: '' },
  MENU_ICON: { primary: '', success: '', warning: '', danger: '', neutral: '', accent: '' },
  btnOutline: () => 'btn-outline',
  btnFilled: () => 'btn-filled',
  btnIconSm: () => 'btn-icon-sm',
  btnOutlineSm: () => 'btn-outline-sm',
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string, p?: Record<string, unknown>) => (p ? `${key}:${JSON.stringify(p)}` : key) }),
}))
vi.mock('vue-router', async () => {
  const { reactive } = await import('vue')
  m.route = reactive(m.route)
  return {
    RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
    useRoute: () => m.route,
    useRouter: () => ({}),
  }
})
// Sdílené UI komponenty čtou preferences API / plný tvar composable ctrl — pro tenhle
// test jsou irelevantní, stačí prázdné stuby.
vi.mock('@/components/ui/SavedFiltersMenu.vue', () => ({ default: { name: 'SavedFiltersMenu', props: ['ctrl'], template: '<div />' } }))
vi.mock('@/components/ui/ColumnPicker.vue', () => ({ default: { name: 'ColumnPicker', props: ['ctrl'], template: '<div />' } }))
vi.mock('@/components/ui/DensityToggle.vue', () => ({ default: { name: 'DensityToggle', props: ['ctrl'], template: '<div />' } }))
vi.mock('@/components/ui/EmptyState.vue', () => ({ default: { name: 'EmptyState', props: ['title', 'cta', 'boxed', 'accent', 'icon', 'dense'], template: '<div />' } }))
vi.mock('@/components/ui/PaginationBar.vue', () => ({ default: { name: 'PaginationBar', props: ['page', 'perPage', 'total'], template: '<div />' } }))
vi.mock('@/components/cash/CashRegisterManager.vue', () => ({
  default: { name: 'CashRegisterManager', template: '<div />' },
}))
vi.mock('@/components/accounting/CashDocumentDetail.vue', () => ({
  default: { name: 'CashDocumentDetail', props: ['doc', 'purposeLabel'], template: '<div />' },
}))

import CashRegister from '@/pages/accounting/CashRegister.vue'

function doc(status: CashDocumentStatus, id = 1): CashDocument {
  return {
    id, supplier_id: 1, register_id: 1, doc_type: 'in', purpose: 'sale',
    doc_number: status === 'draft' ? null : 'PPD-2093-0001',
    issue_date: '2093-03-01', tax_date: null,
    partner_name: null, partner_ic: null, partner_dic: null, description: 'Prodej',
    total_amount: 100, currency_code: 'CZK', vat_mode: 'none', vat_lines: [],
    invoice_id: null, purchase_invoice_id: null, rule_key: null, counter_account_code: null,
    status, journal_entry_id: null, reversal_entry_id: null, created_by: null, created_at: '2093-03-01',
  } as CashDocument
}

async function mountList(items: CashDocument[]) {
  m.listDocuments.mockResolvedValue({ items, total: items.length, page: 1, per_page: 50 })
  const wrapper = mount(CashRegister)
  await flushPromises()
  return wrapper
}

describe('CashRegister.vue', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.route.query = {}
    m.listRegisters.mockResolvedValue([{
      id: 1, supplier_id: 1, name: 'Pokladna', currency_code: 'CZK', account_code: '211.100',
      account_id: 1, account_name: 'Pokladna', is_default: true, is_active: true,
      documents_count: 1, balance: 100, balance_date: '2093-03-01', created_at: '2093-01-01',
    }])
    m.canWrite.mockImplementation((_p: string) => true)
    m.canRead.mockImplementation((_p: string) => false)
    m.commercial = true
    m.supplier.currentSupplier = { accounting_mode: 'tax_evidence' }
    m.deleteDocument.mockResolvedValue({ deleted: true, warnings: [] })
    m.postDocument.mockResolvedValue({ doc_number: 'PPD-2093-0002', journal_entry_id: 5, warnings: [] })
  })

  it('valutový zůstatek zobrazí v měně pokladny a korunovou účetní hodnotu zvlášť', async () => {
    m.listRegisters.mockResolvedValue([{
      id: 1, supplier_id: 1, name: 'Pokladna EUR', currency_code: 'EUR', account_code: '211.100',
      account_id: 1, account_name: 'Pokladna EUR', is_default: true, is_active: true,
      documents_count: 0, balance: 12640, balance_foreign: 510.25, balance_date: '2093-03-01',
    }])
    const wrapper = await mountList([])

    expect(wrapper.text()).toContain('510.25 EUR')
    expect(wrapper.text()).toContain('cash.balance_czk_value:{"amount":"12640"}')
    wrapper.unmount()
  })

  it('zobrazí detail odkazovaného pohybu mimo stránku a období seznamu i pouze pro čtení', async () => {
    m.canWrite.mockReturnValue(false)
    m.route.query = { document_id: '91', from: '2094-01-01', to: '2094-12-31' }
    const linked = { ...doc('posted', 91), doc_number: 'PPD-2093-0091', description: 'Odkazovaný pohyb' }
    m.getDocument.mockResolvedValue(linked)
    const wrapper = await mountList([])

    expect(m.getDocument).toHaveBeenCalledWith(91)
    const detail = wrapper.get('[data-test="cash-linked-document"]')
    expect(detail.text()).toContain('PPD-2093-0091')
    expect(detail.text()).toContain('2093-03-01')
    expect(detail.text()).toContain('Odkazovaný pohyb')
    expect(detail.findComponent({ name: 'CashDocumentDetail' }).props('doc')).toEqual(linked)
    expect(m.listDocuments).toHaveBeenCalledWith(expect.objectContaining({ from: '2094-01-01', to: '2094-12-31' }))
    wrapper.unmount()
  })

  it('při změně odkazu na stejné stránce ignoruje opožděnou odpověď a při zavření detail odstraní', async () => {
    let first!: (value: CashDocument) => void
    m.route.query = { document_id: '91' }
    m.getDocument.mockImplementationOnce(() => new Promise<CashDocument>(resolve => { first = resolve }))
      .mockResolvedValueOnce({ ...doc('posted', 92), description: 'Aktuální pohyb' })
    const wrapper = await mountList([])

    m.route.query = { document_id: '92' }
    await flushPromises()
    expect(wrapper.get('[data-test="cash-linked-document"]').text()).toContain('Aktuální pohyb')
    first({ ...doc('posted', 91), description: 'Opožděný pohyb' })
    await flushPromises()
    expect(wrapper.text()).not.toContain('Opožděný pohyb')
    m.route.query = {}
    await flushPromises()
    expect(wrapper.find('[data-test="cash-linked-document"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('chybu odkazovaného dokladu zobrazí a při dalším odkazu znovu načte detail', async () => {
    m.route.query = { document_id: '91' }
    m.getDocument.mockRejectedValueOnce({ response: { data: { error: { message: 'Doklad nenalezen.' } } } })
      .mockResolvedValueOnce(doc('posted', 92))
    const wrapper = await mountList([])

    expect(wrapper.get('[role="alert"]').text()).toContain('Doklad nenalezen.')
    m.route.query = { document_id: '92' }
    await flushPromises()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'CashDocumentDetail' }).props('doc').id).toBe(92)
    wrapper.unmount()
  })

  it('vystavený doklad se maže tvrdě (force), rozpracovaný ne', async () => {
    const wrapper = await mountList([doc('posted', 1)])
    const vm = wrapper.vm as any

    vm.openDelete(doc('posted', 1))
    await vm.submitDelete()
    expect(m.deleteDocument).toHaveBeenLastCalledWith(1, true)

    vm.openDelete(doc('draft', 2))
    await vm.submitDelete()
    expect(m.deleteDocument).toHaveBeenLastCalledWith(2, false)
  })

  it('filtr stavu nabízí i rozpracované doklady', async () => {
    const wrapper = await mountList([])
    const options = wrapper.findAll('option').map(o => o.attributes('value'))
    expect(options).toContain('draft')
  })

  it('účetní doklad nabízí jen u vystaveného dokladu v podvojném účetnictví s právem číst účetnictví', async () => {
    const label = '[aria-label="accounting.accounting_document.print"]'
    const open = vi.spyOn(window, 'open').mockImplementation(() => null)

    // Daňová evidence: deník a předkontace neexistují.
    m.canRead.mockImplementation((p: string) => p === 'accounting')
    expect((await mountList([doc('posted', 1)])).find(label).exists()).toBe(false)

    // Podvojné účetnictví bez práva číst účetnictví.
    m.supplier.currentSupplier = { accounting_mode: 'double_entry' }
    m.canRead.mockImplementation(() => false)
    expect((await mountList([doc('posted', 1)])).find(label).exists()).toBe(false)

    // Pokladna je i bez licence, účetní doklad (placené účetnictví) ne.
    m.canRead.mockImplementation((p: string) => p === 'accounting')
    m.commercial = false
    expect((await mountList([doc('posted', 1)])).find(label).exists()).toBe(false)

    m.commercial = true
    const wrapper = await mountList([doc('posted', 7), doc('draft', 8)])
    // Tabulka i mobilní karty jsou v DOM (přepíná je CSS): dvě tlačítka = jen vystavený doklad, koncept žádné.
    const buttons = wrapper.findAll(label)
    expect(buttons).toHaveLength(2)
    await buttons[0].trigger('click')
    expect(open).toHaveBeenCalledWith('/pdf/cash-documents/7', '_blank', 'noopener')
    open.mockRestore()
  })

  it('rozpracovaný doklad jde vystavit ze seznamu', async () => {
    const wrapper = await mountList([doc('draft', 3)])
    const vm = wrapper.vm as any
    await vm.postDraft(doc('draft', 3))

    expect(m.postDocument).toHaveBeenCalledWith(3)
    expect(m.toastSuccess).toHaveBeenCalled()
    // Po vystavení se musí přenačíst i zůstatek pokladny.
    expect(m.listRegisters).toHaveBeenCalledTimes(2)
  })

  it('varování z vystavení draftu se zobrazí uživateli', async () => {
    m.postDocument.mockResolvedValue({ doc_number: 'PPD-1', journal_entry_id: 5, warnings: ['cash.warning.negative_balance'] })
    const wrapper = await mountList([doc('draft', 3)])
    await (wrapper.vm as any).postDraft(doc('draft', 3))
    expect(m.toastWarning).toHaveBeenCalledWith('cash.warning.negative_balance', undefined)
  })

  it('storno bez důvodu hlásí větu, ne popisek pole', async () => {
    const wrapper = await mountList([doc('posted', 1)])
    const vm = wrapper.vm as any
    vm.openReverse(doc('posted', 1))
    vm.reverseReason = ' '
    await vm.submitReverse()

    expect(vm.reverseError).toBe('cash.validation.reason')
    expect(m.reverseDocument).not.toHaveBeenCalled()
  })

  it('akce hlavičky jdou přes ActionBar a mají tiery i ikony', async () => {
    const wrapper = await mountList([])
    const actions = (wrapper.vm as any).headerActions as any[]

    expect(wrapper.findComponent({ name: 'ActionBar' }).exists()).toBe(true)
    expect(actions.map(a => a.key)).toEqual(['new-in', 'new-out', 'cash-import', 'book', 'registers', 'renumber'])
    expect(actions.find(a => a.key === 'cash-import')).toMatchObject({ show: false })
    expect(actions.every(a => a.icon && a.variant)).toBe(true)
    // Správa pokladen a přečíslování jsou utility → patří do „…", ne mezi tlačítka hlavičky.
    expect(actions.find(a => a.key === 'registers').tier).toBe('overflow')
    expect(actions.find(a => a.key === 'renumber')).toMatchObject({
      tier: 'overflow', to: { path: '/purchase-invoices/renumber', query: { agenda: 'cash' } },
    })
  })

  it('otevře import účtenek s právě vybranou korunovou pokladnou', async () => {
    m.canRead.mockReturnValue(true)
    const wrapper = await mountList([])
    const actions = (wrapper.vm as any).headerActions as any[]
    expect(actions.find(a => a.key === 'cash-import')).toMatchObject({
      show: true, to: { path: '/purchase-invoices/ai-import', query: { cash: '1', cash_register_id: 1 } },
    })
  })

  it('znaménko částky nese číslo, ne ručně slepený prefix', async () => {
    const wrapper = await mountList([doc('posted', 1)])
    const vm = wrapper.vm as any
    expect(vm.signedAmount({ doc_type: 'in', total_amount: 100 })).toBe(100)
    expect(vm.signedAmount({ doc_type: 'out', total_amount: 100 })).toBe(-100)
    expect(wrapper.text()).not.toContain('−100')
  })

  it('varování o díře v číselné řadě se po smazání zobrazí', async () => {
    // Odpověď mazání se dřív zahazovala (`.then(() => true)`), takže jediný
    // warning, který server u mazání posílá, se k uživateli nikdy nedostal.
    m.deleteDocument.mockResolvedValue({
      deleted: true, warnings: ['cash.warning.series_gap'], doc_number: 'PPD-2093-0001',
    })
    const wrapper = await mountList([doc('posted', 1)])
    const vm = wrapper.vm as any
    vm.openDelete(doc('posted', 1))
    await vm.submitDelete()
    expect(m.toastWarning).toHaveBeenCalledWith('cash.warning.series_gap')
  })

  it('trvalé smazání se bez práva cash.close nenabízí', async () => {
    // Server chce na `?force=1` právo `cash.close`; role „Pokladní" (jen
    // cash.document.write) dřív tlačítko viděla a 403 dostala až po potvrzení.
    m.canWrite.mockImplementation((p: string) => p !== 'cash.close')
    const wrapper = await mountList([doc('posted', 1), doc('draft', 2)])
    const vm = wrapper.vm as any
    expect(vm.canDelete(doc('posted', 1))).toBe(false)
    expect(vm.canDelete(doc('draft', 2))).toBe(true)
  })

  it('správa pokladen je gatovaná na modul cash, ne na doklady', async () => {
    m.canWrite.mockImplementation((p: string) => p !== 'cash')
    const wrapper = await mountList([])
    const actions = (wrapper.vm as any).headerActions as any[]
    expect(actions.find(a => a.key === 'registers').show).toBe(false)
  })

  it('selhání načtení pokladen se nespolkne (prázdný seznam svádí k duplicitní pokladně)', async () => {
    m.listRegisters.mockRejectedValue({ response: { data: { error: { code: 'cash.error.validation', message: 'Nedostupné.' } } } })
    await mountList([])
    expect(m.toastError).toHaveBeenCalledWith('Nedostupné.')
  })
})
