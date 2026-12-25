import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { stockApi, type SerialAssignmentStock } from '@/api/stock'

const m = vi.hoisted(() => ({
  item: {} as Record<string, unknown>,
  levels: [] as Array<Record<string, unknown>>,
  context: null as Record<string, unknown> | null,
  vatRates: [{ id: 1, rate_percent: 21, is_reverse_charge: false }] as Array<Record<string, unknown>>,
  deniedWrite: new Set<string>(),
  readInvoices: true,
  inventory: [] as Array<Record<string, unknown>>,
  assignmentStock: [] as SerialAssignmentStock[],
  assignSerialNumbers: vi.fn(),
  listLocations: vi.fn(),
  quantities: [] as Array<Record<string, unknown>>,
  reservations: vi.fn(),
}))

vi.mock('@/api/preferences', () => ({
  preferencesApi: {
    getPreferences: vi.fn(async () => ({})),
    putPreference: vi.fn(async () => ({})),
    listFilters: vi.fn(async () => []),
  },
}))

vi.mock('@/api/stock', () => ({
  stockApi: {
    getItem: vi.fn(async () => ({
      id: 42,
      supplier_id: 1,
      sku: 'ITEM-42',
      name: 'Synthetic item',
      item_type: 'goods',
      unit: 'pcs',
      tracking_mode: 'none',
      lifecycle_status: 'ready',
      is_active: true,
      is_stocked: true,
      ...m.item,
    })),
    itemMovements: vi.fn(async () => ({ opening_balance: '0', items: [] })),
    itemTracking: vi.fn(async () => ({ tracking_mode: m.item.tracking_mode, base_unit: 'pcs', inventory: m.inventory, serial_assignment_stock: m.assignmentStock })),
    assignSerialNumbers: m.assignSerialNumbers,
    listLocations: m.listLocations,
    itemMovementsExportUrl: vi.fn(() => ''),
    levels: vi.fn(async () => ({ data: m.levels, meta: { total: m.levels.length } })),
  },
}))
vi.mock('@/api/purchaseOrders', () => ({
  purchaseOrdersApi: { quantities: vi.fn(async () => ({ items: m.quantities })), reservations: m.reservations },
}))
vi.mock('@/api/productMasters', () => ({
  productMastersApi: { getProductContext: vi.fn(async () => m.context) },
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: { vatRates: vi.fn(async () => m.vatRates) },
}))
vi.mock('@/api/eshop', () => ({
  eshopApi: {
    listAttributes: vi.fn(async () => [
      { id: 8, name: 'Power', data_type: 'number', unit: 'kW', display_order: 2 },
      { id: 7, name: 'Colour', data_type: 'enum', unit: null, display_order: 1 },
    ]),
    listAttributeOptions: vi.fn(async () => [{ id: 70, attribute_id: 7, label: 'Red' }, { id: 71, attribute_id: 7, label: 'Black' }]),
  },
}))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (value: number) => value.toFixed(2),
  formatUnitPrice: (value: number) => value.toFixed(2),
  formatDate: (value: string) => value,
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: (key: string) => key !== 'invoices' || m.readInvoices, canWrite: (key: string) => !m.deniedWrite.has(key) }),
}))
const supplier = reactive({ currentSupplierId: 1, currentSupplier: { id: 1, is_vat_payer: true } })
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '42' }, query: {} }),
  useRouter: () => ({ push: vi.fn() }),
  RouterLink: { template: '<a><slot /></a>' },
}))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }),
}))

import ItemDetail from '../ItemDetail.vue'

describe('ItemDetail overview', () => {
  it('přiřadí čísla ve vybraném skladu a lokaci, při chybě zachová vstup a po uložení obnoví přehled', async () => {
    m.item = { tracking_mode: 'serial' }
    m.assignmentStock = [
      { warehouse_id: 1, warehouse_code: 'MAIN', quantity: 1 },
      { warehouse_id: 2, warehouse_code: 'SHOW', quantity: 1001 },
    ]
    m.listLocations.mockImplementation(async (warehouseId: number) => [
      { id: warehouseId * 10, warehouse_id: warehouseId, code: 'CURRENT', name: 'Current', is_active: true },
      { id: 100, warehouse_id: warehouseId, code: 'INACTIVE', name: 'Inactive', is_active: false },
    ])
    m.assignSerialNumbers.mockRejectedValueOnce({
      isAxiosError: true,
      response: { data: { error: { message: 'Sériové číslo už je skladem.', serial_number: '0007' } } },
    }).mockImplementationOnce(async () => {
      m.assignmentStock = []
      m.inventory = [{ stock_tracking_unit_id: 12, warehouse_id: 2, location_id: 20, serial_number: '0008', quantity: '1' }]
      return { document_id: 12, assigned: 2 }
    })
    vi.mocked(stockApi.itemTracking).mockClear()
    vi.mocked(stockApi.levels).mockClear()
    const wrapper = mount(ItemDetail, {
      global: { stubs: {
        ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true,
        RouterLink: { template: '<a><slot /></a>' }, Modal: { template: '<div role="dialog"><slot /></div>' },
      } },
    })
    try {
      await flushPromises()
      await wrapper.get('[data-test="open-serial-assignment"]').trigger('click')
      supplier.currentSupplierId = 2
      await flushPromises()
      expect(wrapper.find('[data-test="open-serial-assignment"]').exists()).toBe(false)
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      supplier.currentSupplierId = 1
      await flushPromises()
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      await wrapper.get('[data-test="open-serial-assignment"]').trigger('click')
      await flushPromises()
      const input = wrapper.get<HTMLTextAreaElement>('textarea')
      const location = wrapper.get<HTMLSelectElement>('[data-test="serial-assignment-location"]')
      const submit = wrapper.get<HTMLButtonElement>('[data-action="assign-serials"]')
      expect(location.text()).not.toContain('INACTIVE')
      await location.setValue('10')
      await input.setValue(' 0007 \r\n\r\n SN-B ')
      await input.trigger('keydown', { key: 'Enter' })
      expect(submit.element.disabled).toBe(true)
      expect(m.assignSerialNumbers).not.toHaveBeenCalled()
      await wrapper.get('[data-test="serial-assignment-warehouse"]').setValue('2')
      await flushPromises()
      expect(location.element.selectedIndex).toBe(0)
      await location.setValue('20')
      await input.setValue(Array.from({ length: 1001 }, (_, index) => `SN-${index}`).join('\n'))
      expect(submit.element.disabled).toBe(true)
      expect(wrapper.get('[role="alert"]').text()).toContain('stock.tracking.serial_assignment.batch_limit')
      await input.setValue(' 0007 \r\n\r\n SN-B ')
      await submit.trigger('click')
      await flushPromises()
      expect(m.assignSerialNumbers).toHaveBeenNthCalledWith(1, 42, {
        warehouse_id: 2, location_id: 20, serial_numbers: ['0007', 'SN-B'],
      })
      expect(wrapper.get('[role="alert"]').text()).toBe('Sériové číslo už je skladem. (0007)')
      expect(input.element.value).toContain('0007')
      expect(location.element.selectedIndex).toBe(1)
      await input.setValue('0008\nSN-B')
      await submit.trigger('click')
      await flushPromises()
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="open-serial-assignment"]').exists()).toBe(false)
      expect(wrapper.text()).toContain('0008')
      expect(stockApi.itemTracking).toHaveBeenCalledTimes(2)
      expect(stockApi.levels).toHaveBeenCalledTimes(2)
    } finally {
      wrapper.unmount()
      supplier.currentSupplierId = 1
      m.item = {}
      m.assignmentStock = []
      m.inventory = []
      m.assignSerialNumbers.mockReset()
      m.listLocations.mockReset()
    }
  })

  it.each([
    { mode: 'serial', quantity: 1, canWrite: false },
    { mode: 'serial', quantity: 0, canWrite: true },
    { mode: 'lot', quantity: 1, canWrite: true },
  ])('nenabízí přiřazení mimo dostupnou sériovou zásobu s právem zápisu ($mode, $quantity, $canWrite)', async ({ mode, quantity, canWrite }) => {
    m.item = { tracking_mode: mode }
    m.assignmentStock = [{ warehouse_id: 1, warehouse_code: 'MAIN', quantity }]
    if (!canWrite) m.deniedWrite.add('stock.documents.write')
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' } } },
    })
    try {
      await flushPromises()
      expect(wrapper.find('[data-test="open-serial-assignment"]').exists()).toBe(false)
    } finally {
      wrapper.unmount()
      m.item = {}
      m.assignmentStock = []
      m.deniedWrite.clear()
    }
  })

  it('stránkuje sériová čísla a hledá podle čísla, skladu a pozice', async () => {
    m.item = { tracking_mode: 'serial' }
    m.inventory = Array.from({ length: 24 }, (_, index) => ({
      stock_tracking_unit_id: index + 1, warehouse_id: 1, location_id: index + 1,
      serial_number: `SN-${100 + index}`, warehouse_code: 'MAIN', location_code: `BIN-${100 + index}`, quantity: '1',
    }))
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' } } },
    })
    try {
      await flushPromises()
      expect(wrapper.text()).toContain('stock.tracking.mode_serial')
      expect(wrapper.text()).toContain('SN-100')
      expect(wrapper.text()).not.toContain('SN-123')
      await wrapper.findAll('button').find(button => button.text() === 'common.next')!.trigger('click')
      expect(wrapper.text()).toContain('SN-123')
      const search = wrapper.get('input[type="search"]')
      await search.setValue('sn-102 main bin-102')
      expect(wrapper.text()).toContain('SN-102')
      expect(wrapper.text()).not.toContain('SN-123')
      await search.setValue('missing')
      expect(wrapper.text()).toContain('stock.tracking.inventory_no_matches')
    } finally {
      wrapper.unmount()
      m.item = {}
      m.inventory = []
    }
  })

  it('ukáže stav po skladech, cenu s DPH, parametry, poznámku a rychlé doklady', async () => {
    m.item = { sale_price_without_vat: '1000.00', effective_price: '1000.00', vat_rate_id: 1, note: 'Synthetic note' }
    m.levels = [
      { warehouse_id: 1, warehouse_code: 'MAIN', warehouse_name: 'Main', qty: '2.000', avg_unit_cost: '500.00', value_total: '1000.00' },
      { warehouse_id: 2, warehouse_code: 'SHOW', warehouse_name: 'Showroom', qty: '1.000', avg_unit_cost: '800.00', value_total: '800.00' },
      { warehouse_id: 3, warehouse_code: 'OLD', warehouse_name: 'Old', qty: '0.000', avg_unit_cost: '0.00', value_total: '0.00' },
    ]
    m.context = { attributes: [{ attribute_id: 8, value_num: '12.500000' }, { attribute_id: 7, option_id: 71 }, { attribute_id: 7, option_id: 70 }] }
    const actionBar = { props: ['actions'], template: '<div />' }
    const wrapper = mount(ItemDetail, {
      global: {
        stubs: {
          ActionBar: actionBar, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true,
          ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' },
        },
      },
    })
    await flushPromises()

    expect(stockApi.itemMovements).toHaveBeenLastCalledWith(42, { order: 'desc', limit: 50, offset: 0 })
    const toggle = wrapper.findAll('button').find(b => b.text().includes('cash.book_newest_first'))!
    expect(toggle.attributes('aria-pressed')).toBe('true')
    await toggle.trigger('click')
    await flushPromises()
    expect(stockApi.itemMovements).toHaveBeenLastCalledWith(42, { order: 'asc', limit: 50, offset: 0 })
    await toggle.trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="sale-price-with-vat"]').text()).toBe('stock.item_detail.price_with_vat {"price":"1210.00"}')

    const levels = wrapper.get('[data-test="warehouse-levels"]')
    const rows = levels.findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('Main')
    expect(rows[0]!.text()).toContain('500.00')
    expect(levels.get('tfoot').text()).toContain('3 pcs')
    expect(levels.get('tfoot').text()).toContain('600.00')
    expect(levels.get('tfoot').text()).toContain('1800.00')

    const parameters = wrapper.get('[data-test="item-parameters"]').findAll('dl > div').map(row => row.text())
    expect(parameters).toEqual(['ColourBlack, Red', 'Power12.5 kW'])
    expect(wrapper.get('[data-test="item-note"]').text()).toContain('Synthetic note')

    const actions = wrapper.findComponent(actionBar).props('actions') as Array<{ key: string; to?: { query?: Record<string, unknown> } }>
    expect(actions.find(a => a.key === 'new-receipt')?.to?.query).toEqual({ doc_type: 'receipt', stock_item_id: 42 })
    expect(actions.find(a => a.key === 'new-transfer')?.to?.query).toEqual({ doc_type: 'transfer', stock_item_id: 42 })
    wrapper.unmount()
    m.item = {}
    m.levels = []
    m.context = null
  })

  it('při načtení dalších pohybů nezopakuje řádek posunutý souběžným zaúčtováním', async () => {
    const row = (lineId: number) => ({
      line_id: lineId, document_id: lineId, doc_number: `PRI-${lineId}`, doc_type: 'receipt', origin: 'manual', status: 'posted',
      doc_date: '2099-01-01', line_no: 1, warehouse_id: 1, warehouse_code: 'MAIN', qty_signed: '1.000', qty: '1.000',
      unit_cost: '1.000000', value_total: '1.00', note: null, invoice_id: null, invoice_number: null, invoice_type: null,
      purchase_invoice_id: null, purchase_invoice_number: null, partner: null, sale_unit_price: null, sale_unit: null,
      sale_currency: null, balance_after: '1.000',
    })
    const firstPage = Array.from({ length: 50 }, (_, i) => row(100 - i))
    vi.mocked(stockApi.itemMovements)
      .mockResolvedValueOnce({ opening_balance: '0', items: firstPage } as never)
      .mockResolvedValueOnce({ opening_balance: '0', items: [row(51), row(50)] } as never)
    const wrapper = mount(ItemDetail, {
      global: {
        stubs: {
          ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true,
          ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' },
        },
      },
    })
    await flushPromises()

    await wrapper.findAll('button').find(b => b.text().includes('stock.item_detail.load_more'))!.trigger('click')
    await flushPromises()
    expect(stockApi.itemMovements).toHaveBeenLastCalledWith(42, { order: 'desc', limit: 50, offset: 50 })
    const documents = wrapper.findAll('tbody tr').map(tr => tr.text()).filter(text => text.includes('PRI-'))
    expect(documents.filter(text => text.includes('PRI-51'))).toHaveLength(1)
    expect(documents.some(text => text.includes('PRI-50'))).toBe(true)
    wrapper.unmount()
  })

  it('nenabídne příjemku ani převodku bez práva zapisovat skladové doklady', async () => {
    m.deniedWrite = new Set(['stock.documents.write'])
    const actionBar = { props: ['actions'], template: '<div />' }
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: actionBar, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' } } },
    })
    await flushPromises()

    const actions = wrapper.findComponent(actionBar).props('actions') as Array<{ key: string; show?: boolean }>
    expect(actions.find(a => a.key === 'new-receipt')?.show).toBe(false)
    expect(actions.find(a => a.key === 'new-transfer')?.show).toBe(false)
    wrapper.unmount()
    m.deniedWrite = new Set()
  })

  it('u firmy s cenami včetně DPH ukáže výrazně zadanou cenu s DPH a menším bez DPH', async () => {
    m.item = { sale_price_without_vat: '123.884298', sale_price_with_vat: '149.90', effective_price: '123.884298', vat_rate_id: 1 }
    Object.assign(supplier.currentSupplier, { default_prices_include_vat: true })
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' } } },
    })
    await flushPromises()

    const gross = wrapper.get('[data-test="sale-price-with-vat"]')
    expect(gross.classes()).toContain('text-lg')
    expect(gross.text()).toBe('stock.item_detail.price_with_vat {"price":"149.90"}')
    expect(wrapper.get('[data-test="sale-price-without-vat"]').text()).toBe('stock.item_detail.price_without_vat {"price":"123.88"}')
    wrapper.unmount()
    Object.assign(supplier.currentSupplier, { default_prices_include_vat: false })
    m.item = {}
  })

  it('u sazby s přenesenou daňovou povinností cenu s DPH neukáže', async () => {
    m.item = { sale_price_without_vat: '1000.00', effective_price: '1000.00', vat_rate_id: 2 }
    m.vatRates = [{ id: 2, rate_percent: 21, is_reverse_charge: true }]
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true, RouterLink: { template: '<a><slot /></a>' } } },
    })
    await flushPromises()

    expect(wrapper.find('[data-test="sale-price-with-vat"]').exists()).toBe(false)
    wrapper.unmount()
    m.item = {}
    m.vatRates = [{ id: 1, rate_percent: 21, is_reverse_charge: false }]
  })
})

describe('ItemDetail rezervace', () => {
  const open = async () => {
    const wrapper = mount(ItemDetail, { global: { stubs: {
      ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true,
    } } })
    await flushPromises()
    return wrapper
  }

  it('ukáže doklady, které zboží drží, s odkazem na fakturu a prodejní objednávku', async () => {
    m.quantities = [{ on_hand: '5', reserved: '3', in_transit: '0', at_vendor: '0' }]
    m.reservations.mockResolvedValue({ items: [{
      stock_item_id: 42, sku: 'ITEM-42', name: 'Synthetic item', qty_reserved: '3',
      invoices: [{ invoice_id: 9, invoice_number: '2600009', client_name: 'Odběratel A', qty: '1', issue_date: '2099-01-05', due_date: '2099-01-19' }],
      sales_orders: [{ order_id: 4, order_number: 'PO-4', client_name: 'Odběratel B', qty: '2', reservation_expires_at: null }],
    }] })
    const wrapper = await open()
    const rows = wrapper.findAll('[data-test="reservation"]')
    expect(rows.map(row => row.get('a').attributes('to'))).toEqual(['/invoices/9', '/stock/sales-orders/4'])
    expect(rows[0]!.text()).toContain('2600009')
    expect(rows[0]!.text()).toContain('Odběratel A')
    expect(rows[1]!.text()).toContain('PO-4')
    wrapper.unmount()

    // Bez práva k fakturám server doklad i odběratele vynuluje, zůstane množství.
    m.reservations.mockResolvedValue({ items: [{
      stock_item_id: 42, sku: 'ITEM-42', name: 'Synthetic item', qty_reserved: '3', sales_orders: [],
      invoices: ['1', '2'].map(qty => ({ invoice_id: null, invoice_item_id: null, invoice_number: null, client_name: null, qty, issue_date: null, due_date: null })),
    }] })
    const restricted = await open()
    const hidden = restricted.findAll('[data-test="reservation"]')
    expect(hidden.map(row => row.find('a').exists())).toEqual([false, false])
    expect(hidden.map(row => row.text())).toEqual(['stock.quantities.reserved_invoice1 pcs', 'stock.quantities.reserved_invoice2 pcs'])
    restricted.unmount()
    m.quantities = []
  })

  it('bez rezervace se na rozpad neptá', async () => {
    m.reservations.mockClear()
    m.quantities = [{ on_hand: '5', reserved: '0', in_transit: '0', at_vendor: '0' }]
    const wrapper = await open()
    expect(m.reservations).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="reservation"]').exists()).toBe(false)
    wrapper.unmount()
    m.quantities = []
  })
})

describe('ItemDetail tabs', () => {
  it('přepíná záložky šipkami, Home a End a přesouvá fokus', async () => {
    const wrapper = mount(ItemDetail, {
      attachTo: document.body,
      global: {
        stubs: {
          ActionBar: true,
          EmptyState: true,
          ItemDuplicateDialog: true,
          ItemTemplatesPanel: true,
          ProductRelationsPanel: true,
          RouterLink: { template: '<a><slot /></a>' },
        },
      },
    })
    await flushPromises()

    let tabs = wrapper.findAll('button[role="tab"]')
    expect(tabs[0]!.attributes('aria-selected')).toBe('true')

    await tabs[0]!.trigger('keydown', { key: 'ArrowRight' })
    await flushPromises()
    tabs = wrapper.findAll('button[role="tab"]')
    expect(tabs[1]!.attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(tabs[1]!.element)

    await tabs[1]!.trigger('keydown', { key: 'Home' })
    await flushPromises()
    tabs = wrapper.findAll('button[role="tab"]')
    expect(tabs[0]!.attributes('aria-selected')).toBe('true')
    expect(document.activeElement).toBe(tabs[0]!.element)

    await tabs[0]!.trigger('keydown', { key: 'End' })
    await flushPromises()
    tabs = wrapper.findAll('button[role="tab"]')
    expect(tabs[1]!.attributes('aria-selected')).toBe('true')

    await tabs[1]!.trigger('keydown', { key: 'ArrowLeft' })
    await flushPromises()
    expect(wrapper.findAll('button[role="tab"]')[0]!.attributes('aria-selected')).toBe('true')
    wrapper.unmount()
  })

  it.each([
    { stocked: false, readInvoices: true, title: 'stock.item_detail.no_movements_service', cta: 'stock.item_detail.sales' },
    { stocked: false, readInvoices: false, title: 'stock.item_detail.no_movements_service', cta: undefined },
    { stocked: true, readInvoices: true, title: 'stock.item_detail.empty_movements', cta: undefined },
  ])('prázdné pohyby při skladové evidenci $stocked a čtení faktur $readInvoices', async ({ stocked, readInvoices, title, cta }) => {
    m.item = { is_stocked: stocked }
    m.readInvoices = readInvoices
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: true, EmptyState: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true } },
    })
    await flushPromises()
    try {
      const state = wrapper.findAllComponents({ name: 'EmptyState' }).find(c => c.props('title') === title)!
      expect(state.props('cta')).toBe(cta)
      expect(state.props('to')).toBe(cta ? '/stock/reports?tab=sales&stock_item_id=42' : undefined)
      if (!readInvoices) expect(state.props('message')).toBeUndefined()
    } finally {
      wrapper.unmount()
      m.readInvoices = true
      m.item = {}
    }
  })

  it('po chybě načtení ukáže prodeje služby až po úspěšném opakování', async () => {
    m.item = { is_stocked: false }
    vi.mocked(stockApi.itemMovements).mockRejectedValueOnce(new Error('offline'))
    const wrapper = mount(ItemDetail, {
      global: { stubs: { ActionBar: true, ItemDuplicateDialog: true, ItemTemplatesPanel: true, ProductRelationsPanel: true } },
    })
    try {
      await flushPromises()
      const failed = wrapper.get('[data-empty-state="failed"]')
      expect(wrapper.text()).not.toContain('stock.item_detail.no_movements_service')
      await failed.get('button').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-empty-state="failed"]').exists()).toBe(false)
      expect(wrapper.text()).toContain('stock.item_detail.no_movements_service_hint')
    } finally {
      wrapper.unmount()
      m.item = {}
    }
  })
})
