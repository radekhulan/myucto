import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, shallowMount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// Celková hodnota dokladu na obrazovce: stejný součet jako řádek Celkem v PDF.

const m = vi.hoisted(() => ({
  getDocument: vi.fn(),
  updateDocument: vi.fn(),
  updateDocumentLandedCosts: vi.fn(),
  postDocument: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
  supplier: { currentSupplier: null as { stock_fifo_accounting_from?: string | null } | null },
}))

vi.mock('@/api/stock', async importOriginal => ({
  ...await importOriginal<typeof import('@/api/stock')>(),
  stockApi: new Proxy({ getDocument: m.getDocument, updateDocument: m.updateDocument, updateDocumentLandedCosts: m.updateDocumentLandedCosts, postDocument: m.postDocument } as Record<string, unknown>, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  }),
}))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { units: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ hasCommercialFeatures: true, canRead: () => true, canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import StockItemLink from '@/components/stock/StockItemLink.vue'
import DocumentEditor from '../DocumentEditor.vue'

afterEach(() => { vi.clearAllMocks(); m.supplier.currentSupplier = null })

type Vm = {
  form: { warehouse_id: number | null }
  landedCosts: Array<{ description: string; amount: string; allocation: 'by_value' | 'by_qty' }>
  documentTotal: { total: number; goods: number; extra: number } | null
}

async function open(doc: Record<string, unknown>): Promise<{ vm: Vm; unmount: () => void }> {
  m.getDocument.mockResolvedValue(doc)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
  await router.push(`/stock/documents/${doc.id}`)
  const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
  const vm = wrapper.vm as unknown as Vm
  await vi.waitFor(() => expect(vm.form.warehouse_id).toBe(3))
  return { vm, unmount: () => wrapper.unmount() }
}

const line = (over: Record<string, unknown>) => ({ stock_item_id: 7, qty: '1', unit_cost: '0', extra_cost: '0', sku: 'M1', name: 'Výfuk', unit: 'ks', tracking_mode: 'none', tracking_allocations: [], ...over })
const base = { warehouse_id: 3, warehouse_to_id: null, doc_date: '2026-12-16', description: 'Příjem', partner_name: null }

describe('DocumentEditor: celková hodnota dokladu', () => {
  it('rozpracovaná příjemka sčítá množství × cenu a vedlejší náklady průběžně', async () => {
    const { vm, unmount } = await open({ id: 5, status: 'draft', doc_type: 'receipt', ...base,
      lines: [line({ qty: '2', unit_cost: '100' }), line({ stock_item_id: 8, qty: '3', unit_cost: '0.335' })] })
    // 2 × 100 + 3 × 0,335 = 201,01 (každý řádek zaokrouhlený na haléře jako hodnota řádku)
    expect(vm.documentTotal).toEqual({ total: 20101, goods: 20101, extra: 0 })
    vm.landedCosts.push({ description: 'Doprava', amount: '50', allocation: 'by_value' })
    expect(vm.documentTotal).toEqual({ total: 25101, goods: 20101, extra: 5000 })
    unmount()
  })

  it('zaúčtovaný doklad sčítá uložené hodnoty řádků včetně rozpuštěných nákladů', async () => {
    const { vm, unmount } = await open({ id: 6, status: 'posted', doc_type: 'receipt', ...base,
      lines: [line({ qty: '2', unit_cost: '100', extra_cost: '10', value_total: '210.00' }), line({ stock_item_id: 8, qty: '1', unit_cost: '900', value_total: '900.00' })] })
    expect(vm.documentTotal).toEqual({ total: 111000, goods: 110000, extra: 1000 })
    unmount()
  })

  it('rozpracovaná výdejka hodnotu neukazuje, ocení se až zaúčtováním', async () => {
    const { vm, unmount } = await open({ id: 7, status: 'draft', doc_type: 'issue', ...base, lines: [line({ qty: '2' })] })
    expect(vm.documentTotal).toBeNull()
    unmount()
  })
})

describe('DocumentEditor: karta z řádku', () => {
  it.each([['draft', [true]], ['posted', []]] as const)('doklad ve stavu %s', async (status, expected) => {
    m.getDocument.mockResolvedValue({ id: 5, status, doc_type: 'receipt', ...base, lines: [line({})] })
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/5')
    const wrapper = shallowMount(DocumentEditor, { global: { plugins: [router], directives: { math: {}, 'select-on-focus': {} } } })
    await flushPromises()
    expect(wrapper.findAllComponents(StockItemLink).map(link => link.props('newTab'))).toEqual(expected)
    wrapper.unmount()
  })
})
