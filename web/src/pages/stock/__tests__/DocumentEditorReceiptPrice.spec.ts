import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// Jednotková cena příjemky je nákupní cena a jde do ocenění skladu. Prodejní cena karty do ní nepatří.

const m = vi.hoisted(() => ({
  searchItems: vi.fn(),
  createDocument: vi.fn(),
  postDocument: vi.fn(),
  confirmDialog: vi.fn(),
  listClients: vi.fn(),
  clientsRead: true,
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}))

vi.mock('@/api/stock', async importOriginal => ({
  ...await importOriginal<typeof import('@/api/stock')>(),
  stockApi: new Proxy({ searchItems: m.searchItems, createDocument: m.createDocument, postDocument: m.postDocument } as Record<string, unknown>, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  }),
}))
vi.mock('@/composables/useConfirmDialog', () => ({ confirmDialog: m.confirmDialog }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { units: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: m.listClients } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: (key: string) => key !== 'clients' || m.clientsRead, canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: null }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import DocumentEditor from '../DocumentEditor.vue'

afterEach(() => { vi.clearAllMocks(); m.clientsRead = true })

type Vm = {
  form: { warehouse_id: number | null; description: string }
  post: () => Promise<void>
  lines: Array<{ stock_item_id: number | null; unit_cost: string }>
  onSearch: (row: number, q: string) => Promise<void>
  onSelect: (row: number, id: number | null) => void
  rowOptions: Record<number, Array<{ secondary?: string }>>
  partnerOptions: string[]
  suggestPartners: (q: string) => Promise<void>
}

async function openNewReceipt(): Promise<{ vm: Vm; unmount: () => void }> {
  m.searchItems.mockResolvedValue([{ id: 7, sku: 'F-1', name: 'Filtr', unit: 'ks', tracking_mode: 'none', sale_price_without_vat: '391.82' }])
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/new', component: { render: () => null } }] })
  await router.push('/stock/documents/new?type=receipt')
  const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
  const vm = wrapper.vm as unknown as Vm
  await flushPromises()
  await vm.onSearch(0, 'F-1')
  return { vm, unmount: () => wrapper.unmount() }
}

describe('DocumentEditor: nákupní cena ruční příjemky', () => {
  it('výběr karty nechá cenu prázdnou, prodejní cenu nenabídne', async () => {
    const { vm, unmount } = await openNewReceipt()
    vm.onSelect(0, 7)
    expect(vm.lines[0]!.stock_item_id).toBe(7)
    expect(vm.lines[0]!.unit_cost).toBe('')
    unmount()
  })

  it('cena zadaná před výběrem karty zůstane', async () => {
    const { vm, unmount } = await openNewReceipt()
    vm.lines[0]!.unit_cost = '119.75'
    vm.onSelect(0, 7)
    expect(vm.lines[0]!.unit_cost).toBe('119.75')
    unmount()
  })

  it('před zaúčtováním řádku bez nákupní ceny se zeptá a po odmítnutí nic neuloží', async () => {
    const { vm, unmount } = await openNewReceipt()
    vm.onSelect(0, 7)
    vm.form.warehouse_id = 3
    vm.form.description = 'Příjem'
    m.confirmDialog.mockResolvedValue(false)
    await vm.post()
    expect(m.confirmDialog).toHaveBeenCalledTimes(1)
    expect(m.createDocument).not.toHaveBeenCalled()

    m.confirmDialog.mockResolvedValue(true)
    m.createDocument.mockResolvedValue({ id: 5, doc_type: 'receipt', status: 'draft', lines: [] })
    m.postDocument.mockResolvedValue({ id: 5, doc_type: 'receipt', status: 'posted', lines: [] })
    await vm.post()
    expect(m.postDocument).toHaveBeenCalledWith(5)
    unmount()
  })

  it('příjemku s vyplněnou cenou zaúčtuje bez dotazu', async () => {
    const { vm, unmount } = await openNewReceipt()
    vm.onSelect(0, 7)
    vm.lines[0]!.unit_cost = '119.75'
    vm.form.warehouse_id = 3
    vm.form.description = 'Příjem'
    m.createDocument.mockResolvedValue({ id: 5, doc_type: 'receipt', status: 'draft', lines: [] })
    m.postDocument.mockResolvedValue({ id: 5, doc_type: 'receipt', status: 'posted', lines: [] })
    await vm.post()
    expect(m.confirmDialog).not.toHaveBeenCalled()
    expect(m.postDocument).toHaveBeenCalledWith(5)
    unmount()
  })

  it('v našeptávači karet příjemky neukazuje prodejní cenu', async () => {
    const { vm, unmount } = await openNewReceipt()
    expect(vm.rowOptions[0]![0]!.secondary).toBe('ks')
    unmount()
  })

  it('bez práva na adresář nevolá jeho API', async () => {
    m.clientsRead = false
    const { vm, unmount } = await openNewReceipt()
    await vm.suggestPartners('abc')
    expect(m.listClients).not.toHaveBeenCalled()
    expect(vm.partnerOptions).toEqual([])
    unmount()
  })

  it('dodavatele nabídne z adresáře, starší odpověď novější nepřepíše', async () => {
    const { vm, unmount } = await openNewReceipt()
    m.listClients.mockResolvedValueOnce({ data: [{ id: 1, company_name: 'Příklad s.r.o.' }] })
    await vm.suggestPartners('')
    expect(m.listClients).toHaveBeenLastCalledWith(expect.objectContaining({ role: 'vendors', archived: false }))
    expect(vm.partnerOptions).toEqual(['Příklad s.r.o.'])

    let finishOld: (value: unknown) => void = () => {}
    m.listClients.mockReturnValueOnce(new Promise(resolve => { finishOld = resolve }))
    m.listClients.mockResolvedValueOnce({ data: [{ id: 2, company_name: 'Novější a.s.' }] })
    const old = vm.suggestPartners('no')
    await vm.suggestPartners('nov')
    finishOld({ data: [{ id: 3, company_name: 'Starší a.s.' }] })
    await old
    expect(vm.partnerOptions).toEqual(['Novější a.s.'])
    unmount()
  })
})
