import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// Vedlejší náklad se při uložení konceptu rozpustí do extra_cost řádků.
// Další uložení nebo zaúčtování ho nesmí přičíst znovu.

const m = vi.hoisted(() => ({
  getDocument: vi.fn(),
  accountingCalendar: vi.fn().mockResolvedValue([]),
  updateDocument: vi.fn(),
  previewDocumentLandedCosts: vi.fn(),
  updateDocumentLandedCosts: vi.fn(),
  postDocument: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
  supplier: { currentSupplier: null as { accounting_mode?: string; stock_fifo_accounting_from?: string | null } | null },
}))

vi.mock('@/api/stock', async importOriginal => ({
  ...await importOriginal<typeof import('@/api/stock')>(),
  stockApi: new Proxy({ getDocument: m.getDocument, accountingCalendar: m.accountingCalendar, updateDocument: m.updateDocument,
    previewDocumentLandedCosts: m.previewDocumentLandedCosts, updateDocumentLandedCosts: m.updateDocumentLandedCosts, postDocument: m.postDocument } as Record<string, unknown>, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  }),
}))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { units: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, n: (value: number) => String(value), te: () => false, locale: { value: 'cs' } }),
}))

import DocumentEditor from '../DocumentEditor.vue'

afterEach(() => { vi.clearAllMocks(); m.supplier.currentSupplier = null; m.accountingCalendar.mockResolvedValue([]) })

describe('DocumentEditor: vedlejší náklady', () => {
  it('ve způsobu A vyžaduje výběr faktury i položky a náklad odešle jako strukturovaný zdroj', async () => {
    m.supplier.currentSupplier = { accounting_mode: 'double_entry' }
    m.accountingCalendar.mockResolvedValue([{ starts_on: '2026-01-01', method: 'A' }])
    const draft = {
      id: 5, status: 'draft', doc_type: 'receipt', warehouse_id: 3, warehouse_to_id: null,
      doc_date: '2026-11-09', description: 'Příjem', partner_name: null,
      lines: [{ stock_item_id: 7, qty: '2', unit_cost: '100', extra_cost: '0', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none' }],
    }
    m.getDocument.mockResolvedValue(draft)
    m.updateDocument.mockResolvedValue(draft)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/5')
    const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
    const vm = wrapper.vm as unknown as {
      form: { warehouse_id: number | null }
      error: string
      landedCosts: Array<{ description: string; amount: string; allocation: 'by_value' | 'by_qty'; purchase_invoice_id?: number; purchase_invoice_item_id?: number }>
      saveDraft: () => Promise<void>
    }

    await vi.waitFor(() => expect(vm.form.warehouse_id).toBe(3))
    vm.landedCosts.push({ description: 'Doprava', amount: '100', allocation: 'by_value', purchase_invoice_id: 42 })
    await vm.saveDraft()
    expect(vm.error).toBe('stock.landed_source.required')
    expect(m.updateDocument).not.toHaveBeenCalled()

    vm.landedCosts[0].purchase_invoice_item_id = 420
    await vm.saveDraft()
    const payload = m.updateDocument.mock.calls[0]![1]
    expect(payload.landed_costs).toEqual([
      { description: 'Doprava', amount: 100, allocation: 'by_value', purchase_invoice_id: 42, purchase_invoice_item_id: 420 },
    ])
    expect(payload.lines[0].extra_cost).toBeUndefined()
    wrapper.unmount()
  })

  it('po uložení konceptu je zaúčtování nepřičte podruhé', async () => {
    let extraCost = '0'
    const draft = () => ({
      id: 5, status: 'draft', doc_type: 'receipt', warehouse_id: 3, warehouse_to_id: null,
      doc_date: '2026-11-09', description: 'Příjem', partner_name: null,
      lines: [{ stock_item_id: 7, qty: '2', unit_cost: '100', extra_cost: extraCost, sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [] }],
    })
    m.getDocument.mockImplementationOnce(async () => draft()).mockRejectedValue(new Error('network'))
    m.updateDocument.mockImplementation(async (_id: number, payload: { lines: Array<{ extra_cost?: string }> }) => {
      extraCost = payload.lines[0].extra_cost ?? '0'
      return draft()
    })
    m.postDocument.mockImplementation(async () => ({ ...draft(), status: 'posted' }))

    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/5')
    const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
    const vm = wrapper.vm as unknown as {
      form: { warehouse_id: number | null }
      landedCosts: Array<{ description: string; amount: string; allocation: 'by_value' | 'by_qty' }>
      saveDraft: () => Promise<void>
      post: () => Promise<void>
    }

    await vi.waitFor(() => expect(vm.form.warehouse_id).toBe(3))
    vm.landedCosts.push({ description: 'Doprava', amount: '1000', allocation: 'by_qty' })
    await vm.saveDraft()
    await flushPromises()
    expect(m.updateDocument.mock.calls[0][1].lines[0].extra_cost).toBe('1000.00')
    expect(vm.landedCosts).toEqual([])

    await vm.post()
    await flushPromises()
    expect(m.updateDocument.mock.calls[1][1].lines[0].extra_cost).toBe('1000.00')
    wrapper.unmount()
  })

  it('u příjemky s uloženými náklady pošle přidaný náklad v seznamu, ne do extra_cost', async () => {
    const stored = { id: 9, description: 'Freight Charge', amount: '122.28', allocation: 'by_value', purchase_invoice_id: 4, purchase_invoice_item_id: 41 }
    const draft = () => ({
      id: 6, status: 'draft', doc_type: 'receipt', origin: 'purchase_invoice', purchase_invoice_id: 4, warehouse_id: 3, warehouse_to_id: null,
      doc_date: '2026-11-04', description: 'Příjem z faktury', partner_name: null, landed_costs: [stored],
      lines: [{ stock_item_id: 7, qty: '1', unit_cost: '1000', extra_cost: '122.28', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [], purchase_invoice_item_id: 40 }],
    })
    m.getDocument.mockImplementation(async () => draft())
    m.updateDocument.mockImplementation(async () => draft())

    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/6')
    const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
    const vm = wrapper.vm as unknown as {
      form: { warehouse_id: number | null }
      landedCosts: Array<{ description: string; amount: string; allocation: 'by_value' | 'by_qty' }>
      saveDraft: () => Promise<void>
    }

    await vi.waitFor(() => expect(vm.landedCosts).toHaveLength(1))
    vm.landedCosts.push({ description: 'Doprava', amount: '38000', allocation: 'by_qty' })
    await vm.saveDraft()
    await flushPromises()

    const payload = m.updateDocument.mock.calls[0][1]
    expect(payload.landed_costs).toEqual([
      { description: 'Freight Charge', amount: 122.28, allocation: 'by_value', purchase_invoice_id: 4, purchase_invoice_item_id: 41 },
      { description: 'Doprava', amount: 38000, allocation: 'by_qty' },
    ])
    // Dopravu rozpustí server, klient ji do extra_cost řádku nepřičte.
    expect(payload.lines[0].extra_cost).toBe('122.28')
    wrapper.unmount()
  })

  it('když znovunačtení po uložení selže, další uložení uložené náklady nesmaže', async () => {
    const stored = { id: 9, description: 'Clo', amount: '40.00', allocation: 'by_qty', purchase_invoice_id: null, purchase_invoice_item_id: null }
    const draft = () => ({
      id: 8, status: 'draft', doc_type: 'receipt', warehouse_id: 3, warehouse_to_id: null,
      doc_date: '2026-11-04', description: 'Příjem z faktury', partner_name: null, landed_costs: [stored],
      lines: [{ stock_item_id: 7, qty: '1', unit_cost: '100', extra_cost: '40.00', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [] }],
    })
    m.getDocument.mockImplementationOnce(async () => draft()).mockRejectedValue(new Error('network'))
    m.updateDocument.mockImplementation(async () => draft())

    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/8')
    const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
    const vm = wrapper.vm as unknown as {
      landedCosts: Array<{ description: string; amount: string; allocation: 'by_value' | 'by_qty' }>
      saveDraft: () => Promise<void>
    }

    await vi.waitFor(() => expect(vm.landedCosts).toHaveLength(1))
    await vm.saveDraft()
    await flushPromises()
    await vm.saveDraft()
    await flushPromises()

    expect(m.updateDocument.mock.calls[1][1].landed_costs).toEqual([{ description: 'Clo', amount: 40, allocation: 'by_qty' }])
    wrapper.unmount()
  })

  it.each(['saveDraft', 'post'] as const)('neplatný vedlejší náklad zastaví uložení i zaúčtování a koš ho odstraní při %s', async operation => {
    const stored = { id: 9, description: 'Clo', amount: '40.00', allocation: 'by_qty', purchase_invoice_id: null, purchase_invoice_item_id: null }
    const draft = {
      id: 8, status: 'draft', doc_type: 'receipt', warehouse_id: 3, warehouse_to_id: null,
      doc_date: '2026-11-04', description: 'Příjem z faktury', partner_name: null, landed_costs: [stored],
      lines: [{ stock_item_id: 7, qty: '1', unit_cost: '100', extra_cost: '40.00', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [] }],
    }
    m.getDocument.mockResolvedValueOnce(draft).mockRejectedValue(new Error('network'))
    m.updateDocument.mockResolvedValue({ ...draft, landed_costs: [], lines: [{ ...draft.lines[0], extra_cost: '0.00' }] })
    m.postDocument.mockRejectedValueOnce(new Error('network'))

    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/8')
    const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
    const vm = wrapper.vm as unknown as {
      landedCosts: Array<{ description: string; amount: string }>
      saveDraft: () => Promise<void>
      post: () => Promise<void>
      removeLandedCost: (index: number) => void
      error: string
    }

    await vi.waitFor(() => expect(vm.landedCosts).toHaveLength(1))
    for (const amount of ['', '0', '-5', '0.001']) {
      vm.landedCosts[0].amount = amount
      await vm.saveDraft()
      expect(vm.error).toBe('stock.documents.landed_cost_invalid_amount')
      await vm.post()
      expect(vm.error).toBe('stock.documents.landed_cost_invalid_amount')
      expect(vm.landedCosts).toHaveLength(1)
    }

    vm.landedCosts[0].amount = '40.00'
    vm.landedCosts[0].description = 'ž'.repeat(256)
    await vm.saveDraft()
    expect(vm.error).toBe('stock.documents.landed_cost_invalid_description')
    expect(m.updateDocument).not.toHaveBeenCalled()
    expect(m.postDocument).not.toHaveBeenCalled()

    vm.removeLandedCost(0)
    await vm[operation]()
    expect(m.updateDocument).toHaveBeenCalledExactlyOnceWith(8, expect.objectContaining({ landed_costs: [] }))

    await vm.saveDraft()
    const retried = m.updateDocument.mock.calls[1][1]
    expect(retried.landed_costs).toBeUndefined()
    expect(retried.lines[0].extra_cost).toBeUndefined()
    wrapper.unmount()
  })

  it('příjemka bez uložených nákladů seznam neposílá', async () => {
    const draft = () => ({
      id: 7, status: 'draft', doc_type: 'receipt', warehouse_id: 3, warehouse_to_id: null,
      doc_date: '2026-11-04', description: 'Ruční příjem', partner_name: null, landed_costs: [],
      lines: [{ stock_item_id: 7, qty: '1', unit_cost: '100', extra_cost: '0', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [] }],
    })
    m.getDocument.mockImplementation(async () => draft())
    m.updateDocument.mockImplementation(async () => draft())

    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/7')
    const wrapper = mount({ ...DocumentEditor, render: () => null }, { global: { plugins: [router] } })
    const vm = wrapper.vm as unknown as {
      form: { warehouse_id: number | null }
      landedCosts: Array<{ description: string; amount: string; allocation: 'by_value' | 'by_qty' }>
      saveDraft: () => Promise<void>
    }

    await vi.waitFor(() => expect(vm.form.warehouse_id).toBe(3))
    vm.landedCosts.push({ description: 'Doprava', amount: '50', allocation: 'by_qty' })
    await vm.saveDraft()
    await flushPromises()

    const payload = m.updateDocument.mock.calls[0][1]
    expect(payload.landed_costs).toBeUndefined()
    expect(payload.lines[0].extra_cost).toBe('50.00')
    wrapper.unmount()
  })
})

describe('DocumentEditor: následné náklady zaúčtované příjemky', () => {
  const stored = { id: 9, description: 'Clo', amount: '40.00', allocation: 'by_qty', purchase_invoice_id: 4, purchase_invoice_item_id: 41 }
  const receipt = {
    id: 8, status: 'posted', doc_type: 'receipt', warehouse_id: 3, warehouse_to_id: null,
    doc_date: '2026-11-04', doc_number: 'PŘ-8', description: 'Ruční příjem', partner_name: null,
    landed_costs_revision: 0, can_update_landed_costs: true, landed_costs: [stored],
    lines: [{ stock_item_id: 7, qty: '1', unit_cost: '100', extra_cost: '40.00', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [] }],
  }
  async function mountPosted() {
    const router = createRouter({ history: createMemoryHistory(), routes: [
      { path: '/stock/documents/:id', name: 'stock-document-detail', component: { render: () => null } },
      { path: '/stock/documents', component: { render: () => null } },
      { path: '/stock/items/:id', name: 'stock-item-detail', component: { render: () => null } },
      { path: '/purchase-invoices/:id', component: { render: () => null } },
    ] })
    await router.push('/stock/documents/8')
    const wrapper = mount(DocumentEditor, { global: {
      plugins: [router], stubs: { ActionBar: true, DateInput: true, SearchableSelect: true, LandedCostSourcePicker: true, RouterLink: false },
      directives: { 'select-on-focus': {} },
    } })
    await flushPromises()
    await vi.waitFor(() => expect(wrapper.get('[data-test="stock-landed-costs"]').text()).toContain('Clo'))
    return wrapper
  }

  it('uloží pouze změnu rozpisu a předá přesnou revizi z detailu', async () => {
    const updated = { ...receipt, landed_costs_revision: 1, landed_costs: [{ ...stored, amount: '55.00' }] }
    m.getDocument.mockReset().mockResolvedValueOnce(receipt).mockResolvedValue(updated)
    m.updateDocumentLandedCosts.mockResolvedValue(updated)
    const wrapper = await mountPosted()
    const section = wrapper.get('[data-test="stock-landed-costs"]')
    expect(section.text()).toContain('Clo')
    expect(section.find('input').exists()).toBe(false)
    await section.get('[data-test="stock-edit-posted-landed-costs"]').trigger('click')
    expect(section.get('select').classes()).toContain('form-select')
    await section.get('input[type="number"]').setValue('55')
    await section.get('[data-test="stock-save-posted-landed-costs"]').trigger('click')
    await flushPromises()
    expect(m.updateDocumentLandedCosts).toHaveBeenCalledExactlyOnceWith(8, [
      { description: 'Clo', amount: 55, allocation: 'by_qty', purchase_invoice_id: 4, purchase_invoice_item_id: 41 },
    ], 0)
    expect(m.updateDocument).not.toHaveBeenCalled()
    expect(m.postDocument).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="stock-landed-costs"]').find('input').exists()).toBe(false)
    wrapper.unmount()
  })

  it('před potvrzením datované opravy ukáže konkrétní účely, účty a navazující skladové doklady', async () => {
    m.supplier.currentSupplier = { accounting_mode: 'double_entry' }
    m.accountingCalendar.mockResolvedValue([{ starts_on: '2026-01-01', method: 'A' }])
    m.getDocument.mockReset().mockResolvedValue({ ...receipt, dated_costs_enabled: true })
    m.previewDocumentLandedCosts.mockResolvedValue({
      correction_date: '2026-12-01', stock_value: '60.00', expense_value: '40.00', fingerprint: 'rozpad', rows: [], has_more: false,
      breakdown: [
        { source_line_id: 17, target_document_id: 25, target_line_id: 77, stock_item_id: 7, warehouse_id: 3,
          kind: 'assembly', purpose: 'assembly_receipt', quantity: '0.600', amount: '60.00', account_code: '123',
          counter_account_code: '111', entry_date: '2026-12-01', target_doc_number: 'PŘ-25', item_name: 'Výrobek', warehouse_name: 'Hlavní' },
        { source_line_id: 17, target_document_id: 26, target_line_id: 93, stock_item_id: 7, warehouse_id: 3,
          kind: 'expense', purpose: 'sale', quantity: '0.400', amount: '40.00', account_code: '542',
          counter_account_code: '111', entry_date: '2026-12-01', target_doc_number: 'VÝ-26', item_name: 'Materiál', warehouse_name: 'Druhý' },
      ],
    })
    const wrapper = await mountPosted()
    const section = wrapper.get('[data-test="stock-landed-costs"]')
    await section.get('[data-test="stock-edit-posted-landed-costs"]').trigger('click')
    await section.get('[data-test="stock-preview-posted-landed-costs"]').trigger('click')
    await flushPromises()
    const rows = section.get('[data-test="stock-dated-cost-breakdown"]').findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('123 / 111')
    expect(rows[0]!.get('a').attributes('href')).toBe('/stock/documents/25')
    expect(rows[1]!.text()).toContain('stock.perpetual.purposes.sale')
    expect(rows[1]!.text()).toContain('542 / 111')
    expect(rows[1]!.get('a').attributes('href')).toBe('/stock/documents/26')
    expect(m.updateDocumentLandedCosts).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('konflikt revizí nechá rozepsanou změnu a po zrušení načte novou revizi', async () => {
    m.getDocument.mockReset().mockResolvedValueOnce(receipt).mockResolvedValue({ ...receipt, landed_costs_revision: 1 })
    m.updateDocumentLandedCosts.mockRejectedValue({
      response: { data: { error: { code: 'stock.error.stock_document_changed', message: 'Doklad se mezitím změnil' } } },
    })
    const wrapper = await mountPosted()
    const section = wrapper.get('[data-test="stock-landed-costs"]')
    await section.get('[data-test="stock-edit-posted-landed-costs"]').trigger('click')
    await section.get('input[type="number"]').setValue('55')
    await section.get('[data-test="stock-save-posted-landed-costs"]').trigger('click')
    await flushPromises()
    expect(section.get('[role="alert"]').text()).toBe('Doklad se mezitím změnil')
    expect(section.get<HTMLInputElement>('input[type="number"]').element.value).toBe('55')
    await section.get('[data-test="stock-cancel-posted-landed-costs"]').trigger('click')
    await flushPromises()
    expect(m.getDocument).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-test="stock-landed-costs"]').find('input').exists()).toBe(false)
    wrapper.unmount()
  })

  it('bez oprávnění zobrazí rozpis pouze ke čtení', async () => {
    m.getDocument.mockReset().mockResolvedValue({ ...receipt, can_update_landed_costs: false })
    const wrapper = await mountPosted()
    const section = wrapper.get('[data-test="stock-landed-costs"]')
    expect(section.text()).toContain('Clo')
    expect(section.find('[data-test="stock-edit-posted-landed-costs"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="stock-landed-costs"]').find('input').exists()).toBe(false)
    wrapper.unmount()
  })
  it('v uzavřeném období místo tlačítka ukáže důvod a způsob rozpuštění', async () => {
    m.getDocument.mockReset().mockResolvedValue({ ...receipt, can_update_landed_costs: false, landed_costs_locked_reason: 'period_closed' })
    const wrapper = await mountPosted()
    const section = wrapper.get('[data-test="stock-landed-costs"]')
    expect(section.find('[data-test="stock-edit-posted-landed-costs"]').exists()).toBe(false)
    expect(section.get('[data-test="stock-landed-costs-locked"]').text()).toBe('stock.documents.landed_costs_locked_period_closed')
    expect(section.text()).toContain('stock.documents.landed_cost_allocated_by_qty')
    wrapper.unmount()
  })

  it('zaúčtovaná příjemka bez rozpisu v uzavřeném období ukáže důvod', async () => {
    m.getDocument.mockReset().mockResolvedValue({ ...receipt, landed_costs: [], can_update_landed_costs: false, landed_costs_locked_reason: 'period_closed' })
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/8')
    const wrapper = mount(DocumentEditor, { global: {
      plugins: [router], stubs: { ActionBar: true, DateInput: true, SearchableSelect: true, RouterLink: true },
      directives: { 'select-on-focus': {} },
    } })
    await flushPromises()
    await vi.waitFor(() => expect(wrapper.find('[data-test="stock-landed-costs-locked"]').exists()).toBe(true))
    wrapper.unmount()
  })
})

describe('DocumentEditor: ocenění výdeje', () => {
  const issue = {
    id: 12, status: 'draft', doc_type: 'issue', warehouse_id: 3, warehouse_to_id: null,
    doc_date: '2026-11-04', doc_number: null, description: 'Výdej', partner_name: null,
    lines: [{ stock_item_id: 7, qty: '4', unit_cost: '0', value_total: '0', extra_cost: '0', sku: 'M1', name: 'Motorka', unit: 'ks', tracking_mode: 'none', tracking_allocations: [] }],
  }
  async function mountIssue() {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/stock/documents/:id', component: { render: () => null } }] })
    await router.push('/stock/documents/12')
    const wrapper = mount(DocumentEditor, { global: {
      plugins: [router], stubs: { ActionBar: true, DateInput: true, SearchableSelect: true, RouterLink: true },
      directives: { 'select-on-focus': {} },
    } })
    await flushPromises()
    return wrapper
  }

  it('koncept u firmy bez účetního FIFO ukáže vážený průměr', async () => {
    m.getDocument.mockReset().mockResolvedValue(issue)
    const wrapper = await mountIssue()
    expect(wrapper.get('[data-test="stock-line-valuation-hint"]').text()).toBe('stock.documents.price_computed_hint')
    wrapper.unmount()
  })

  it('koncept od data účetního FIFO ukáže FIFO, dřívější datum vážený průměr', async () => {
    m.supplier.currentSupplier = { stock_fifo_accounting_from: '2026-01-01' }
    m.getDocument.mockReset().mockResolvedValue(issue)
    const wrapper = await mountIssue()
    expect(wrapper.get('[data-test="stock-line-valuation-hint"]').text()).toBe('stock.documents.price_computed_hint_fifo')
    m.getDocument.mockReset().mockResolvedValue({ ...issue, doc_date: '2025-12-31' })
    const older = await mountIssue()
    expect(older.get('[data-test="stock-line-valuation-hint"]').text()).toBe('stock.documents.price_computed_hint')
    wrapper.unmount()
    older.unmount()
  })

  it('zaúčtovaný výdej ukáže skutečnou hodnotu místo nápovědy', async () => {
    m.supplier.currentSupplier = { stock_fifo_accounting_from: '2026-01-01' }
    m.getDocument.mockReset().mockResolvedValue({ ...issue, status: 'posted', lines: [{ ...issue.lines[0], unit_cost: '125.5', value_total: '502.00' }] })
    const wrapper = await mountIssue()
    expect(wrapper.find('[data-test="stock-line-valuation-hint"]').exists()).toBe(false)
    const value = wrapper.get('[data-test="stock-line-posted-value"]')
    expect(value.text()).toContain('502')
    expect(value.text()).toContain('stock.documents.posted_unit_cost')
    wrapper.unmount()
  })
})
