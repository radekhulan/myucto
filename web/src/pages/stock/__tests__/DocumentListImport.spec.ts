import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive, ref } from 'vue'

const m = vi.hoisted(() => ({
  listDocuments: vi.fn(), listWarehouses: vi.fn(), canWrite: vi.fn(), replace: vi.fn(), push: vi.fn(),
  route: undefined as any,
}))
vi.mock('@/api/stock', () => ({ stockApi: { listDocuments: m.listDocuments, listWarehouses: m.listWarehouses } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value }))
vi.mock('@/composables/useRowLink', () => ({ useRowLink: () => vi.fn() }))
vi.mock('@/composables/useTablePrefs', () => ({
  useTablePrefs: () => ({ densityClass: ref(''), isVisible: () => true }),
}))
vi.mock('@/composables/useSavedFilters', () => ({
  useSavedFilters: () => ({ filters: ref([]), activeId: ref(null), applyDefaultIfAny: async () => false }),
  savedFilterTone: () => 'neutral',
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({
  useRoute: () => m.route,
  useRouter: () => ({ replace: m.replace, push: m.push }),
  RouterLink: { props: ['to'], template: '<a :href="typeof to === \'string\' ? to : to.path"><slot /></a>' },
}))

vi.mock('@/components/stock/ReceiptImportModal.vue', () => ({
  default: { name: 'ReceiptImportModal', emits: ['close', 'created'], template: '<div data-test="receipt-import-modal"><button data-test="modal-created" @click="$emit(\'created\', 42)" /></div>' },
}))

import DocumentList from '../DocumentList.vue'

function mountPage() {
  return mount(DocumentList, { attachTo: document.body, global: {
    directives: { 'column-labels': {} },
    stubs: {
      FilterBar: { template: '<div><slot name="primary" /><slot /><slot name="actions" /></div>' },
      SavedFiltersMenu: true, ColumnPicker: true, DensityToggle: true, EmptyState: true,
    },
  } })
}

beforeEach(() => {
  vi.clearAllMocks()
  m.route = reactive({ query: {} as Record<string, string | undefined> })
  m.replace.mockImplementation(async ({ query }) => { m.route.query = query })
  m.canWrite.mockReturnValue(true)
  m.listWarehouses.mockResolvedValue([{ id: 3, code: 'HL', name: 'Hlavní' }])
  m.listDocuments.mockResolvedValue({ items: [{ id: 1, doc_number: 'SYN-1', doc_type: 'receipt', doc_date: '2026-01-01', status: 'posted', origin: 'manual' }], total: 1, limit: 50 })
})

describe('DocumentList import tab', () => {
  it('shows import entrypoints only in the tab and preserves document filters without an import API type', async () => {
    const wrapper = mountPage()
    await flushPromises()
    expect(wrapper.find('a[href="/stock/opening-import"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/stock/history-import"]').exists()).toBe(false)
    const tab = (key: string) => wrapper.findAll('button').find(button => button.text() === `stock.documents.tab_${key}`)!
    expect(wrapper.findAll('button').filter(button => button.text().startsWith('stock.documents.tab_')).map(button => button.text())).toEqual([
      'stock.documents.tab_all', 'stock.documents.tab_receipts', 'stock.documents.tab_issues', 'stock.documents.tab_transfers', 'stock.documents.tab_import',
    ])
    await tab('receipts').trigger('click')
    await wrapper.get('select[title="stock.documents.filter_warehouse"]').setValue('3')
    await wrapper.get('select[title="stock.documents.filter_status"]').setValue('posted')
    await wrapper.get('input[type="search"]').setValue('SYN')
    await flushPromises()
    const callsBeforeImport = m.listDocuments.mock.calls.length
    await tab('import').trigger('click')
    await flushPromises()
    expect(wrapper.find('input[type="search"]').isVisible()).toBe(false)
    expect(wrapper.get('a[href="/stock/opening-import"]').isVisible()).toBe(true)
    expect(wrapper.get('a[href="/stock/history-import"]').isVisible()).toBe(true)
    expect(m.listDocuments).toHaveBeenCalledTimes(callsBeforeImport)
    expect(m.route.query.type).toBe('receipt')
    await tab('receipts').trigger('click')
    await flushPromises()
    expect(wrapper.get('input[type="search"]').isVisible()).toBe(true)
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('SYN')
    expect(wrapper.find('a[href="/stock/opening-import"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('SYN-1')
    expect(m.listDocuments).toHaveBeenLastCalledWith(expect.objectContaining({ doc_type: 'receipt', warehouse_id: 3, status: 'posted', q: 'SYN' }))
    expect(m.listDocuments.mock.calls.every(([query]) => query.doc_type !== 'import')).toBe(true)
    expect(m.replace.mock.calls.every(([navigation]) => navigation.query.type !== 'import')).toBe(true)
    wrapper.unmount()
  })

  it.each(['stock', 'stock.documents.write'])('keeps import unavailable without %s permission', async denied => {
    m.canWrite.mockImplementation((permission: string) => permission !== denied)
    const wrapper = mountPage()
    await flushPromises()
    expect(wrapper.findAll('button').some(button => button.text() === 'stock.documents.tab_import')).toBe(false)
    expect(wrapper.find('a[href="/stock/opening-import"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/stock/history-import"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="receipt-import-open"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('DocumentList receipt import', () => {
  it('opens the receipt import from the header and the import tab, then opens the created draft', async () => {
    const wrapper = mountPage()
    await flushPromises()
    expect(wrapper.find('[data-test="receipt-import-modal"]').exists()).toBe(false)
    await wrapper.get('[data-test="receipt-import-open"]').trigger('click')
    expect(wrapper.find('[data-test="receipt-import-modal"]').exists()).toBe(true)
    await wrapper.get('[data-test="modal-created"]').trigger('click')
    await flushPromises()
    expect(m.push).toHaveBeenCalledWith('/stock/documents/42')
    expect(wrapper.find('[data-test="receipt-import-modal"]').exists()).toBe(false)

    const tab = wrapper.findAll('button').find(button => button.text() === 'stock.documents.tab_import')!
    await tab.trigger('click')
    await wrapper.get('[data-test="receipt-import-tab"]').trigger('click')
    expect(wrapper.find('[data-test="receipt-import-modal"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('opens the receipt import from the receipt_import query and removes the parameter', async () => {
    m.route.query = { receipt_import: '1', type: 'receipt' }
    const wrapper = mountPage()
    await flushPromises()
    expect(wrapper.find('[data-test="receipt-import-modal"]').exists()).toBe(true)
    expect(m.replace).toHaveBeenCalledWith({ query: { type: 'receipt' } })
    wrapper.unmount()
  })
})

describe('DocumentList filtry', () => {
  it('oddělí ruční a automatické doklady a výběr drží v adrese', async () => {
    const wrapper = mountPage()
    await flushPromises()
    const origin = wrapper.get('select[title="stock.documents.filter_origin"]')
    expect(origin.findAll('option').map(option => option.attributes('value'))).toEqual(
      ['', 'manual', 'auto', 'invoice', 'credit_note', 'purchase_invoice', 'purchase_order', 'inventory', 'serial_assignment'])
    await origin.setValue('auto')
    await flushPromises()
    expect(m.listDocuments).toHaveBeenLastCalledWith(expect.objectContaining({ origin: 'auto' }))
    expect(m.route.query).toEqual({ origin: 'auto' })
    wrapper.unmount()
  })

  it('po zániku poslední stránky načte dostupnou stránku a obnoví odkaz z importu', async () => {
    m.listDocuments.mockResolvedValueOnce({ items: [], total: 1, limit: 50 })
    m.route.query = { doc_type: 'receipt', page: '2' }
    const wrapper = mountPage()
    await flushPromises()
    expect(m.listDocuments).toHaveBeenLastCalledWith(expect.objectContaining({ doc_type: 'receipt', offset: 0 }))
    expect(m.route.query).toEqual({ type: 'receipt' })
    expect(wrapper.text()).toContain('SYN-1')
    wrapper.unmount()
  })

  it('po návratu z dokladu obnoví záložku, filtry i stránku', async () => {
    m.listDocuments.mockResolvedValue({ items: [], total: 120, limit: 50 })
    m.route.query = { type: 'issue', origin: 'manual', status: 'posted', warehouse_id: '3', q: 'SYN', page: '2' }
    const wrapper = mountPage()
    await flushPromises()
    expect(m.listDocuments).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
      doc_type: 'issue', origin: 'manual', status: 'posted', warehouse_id: 3, q: 'SYN', offset: 50,
    }))
    wrapper.unmount()
  })
})
