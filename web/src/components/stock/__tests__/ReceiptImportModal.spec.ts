import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReceiptImportLine, ReceiptImportPreview, ReceiptImportSample } from '@/api/receiptImport'

const m = vi.hoisted(() => ({
  upload: vi.fn(), sample: vi.fn(), listProfiles: vi.fn(), createProfile: vi.fn(), updateProfile: vi.fn(),
  preview: vi.fn(), confirm: vi.fn(), listWarehouses: vi.fn(), canWrite: vi.fn(), success: vi.fn(),
}))

vi.mock('@/api/receiptImport', () => ({
  receiptImportApi: {
    upload: m.upload, sample: m.sample, listProfiles: m.listProfiles, createProfile: m.createProfile,
    updateProfile: m.updateProfile, preview: m.preview, confirm: m.confirm,
  },
}))
vi.mock('@/api/stock', () => ({ stockApi: { listWarehouses: m.listWarehouses } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1 }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (value: string) => `${value} Kč`,
  formatUnitPrice: (value: string) => `${value} Kč`,
  formatNumber: (value: number) => String(value),
}))
vi.mock('@/utils/date', () => ({ appIsoDate: () => '2026-12-14' }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, te: (key: string) => !key.endsWith('.unknown_code') }),
}))

import ReceiptImportModal from '../ReceiptImportModal.vue'

const sample: ReceiptImportSample = {
  source: { id: 5, original_name: 'dodavka.csv', format: 'csv', size_bytes: 120, sha256: 'x', created_at: '2026-12-01' },
  header: ['EAN', 'Ks', 'Cena', 'Nazev', 'Velikost'],
  rows: [['8594000000005', '2', '100', 'Triko', 'M']],
  fields: ['ean', 'quantity', 'purchase_price', 'name'],
  required: ['ean', 'quantity', 'purchase_price'],
  attributes: [{ id: 7, name: 'Velikost', code: 'size', data_type: 'enum' }],
  suggestion: { mapping: { ean: 'EAN', quantity: 'Ks', purchase_price: 'Cena', name: 'Nazev' }, attributes: [{ attribute_id: 7, header: 'Velikost' }] },
  vendor_profile: null,
}

function line(over: Partial<ReceiptImportLine>): ReceiptImportLine {
  return {
    line_no: 1, source_rows: [2], status: 'matched', ean: '8594000000005', name: 'Triko', quantity: '2', unit: 'ks',
    unit_cost: '100', value: '200', sale_price: null, vat_rate: null, vat_rate_id: null, model_code: null,
    model_create: false, manufacturer_name: null, manufacturer_id: null, manufacturer_create: false, sku: null, vendor_sku: null, note: null,
    attribute_values: [], stock_item: { id: 9, sku: 'TR-M', name: 'Triko M', unit: 'ks', row_version: 1 },
    match_source: 'ean', card_fill: [], errors: [], warnings: [], ...over,
  }
}

function preview(over: Partial<ReceiptImportPreview>): ReceiptImportPreview {
  return {
    token: 'tok', expires_in_hours: 24, source: { id: 5, name: 'dodavka.csv' },
    header: { warehouse_id: 3, warehouse_name: 'Hlavní', doc_date: '2026-12-14', vendor_id: null, vendor_name: null, document_id: null, document_number: null, description: null },
    lines: [line({})], counts: { all: 1, matched: 1, new: 0, error: 0, warning: 0 }, total_value: '200',
    manufacturers_to_create: [], attribute_options_to_create: [], masters_to_create: [], can_confirm: true,
    options: { create_missing_manufacturers: true, create_missing_attribute_options: true, fill_empty_card_fields: false, remember_vendor_sku: false, update_vendor_offers: false },
    ...over,
  }
}

function mountModal(props: Record<string, unknown> = {}) {
  return mount(ReceiptImportModal, {
    props,
    global: {
      stubs: {
        Modal: { props: ['title'], template: '<div><slot /><slot name="footer" /></div>' },
        DateInput: { props: ['modelValue'], template: '<input type="date" :value="modelValue" />' },
        ClientSearchSelect: { props: ['modelValue'], template: '<div data-test="vendor" />' },
        RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
      },
    },
  })
}

async function uploadFile(wrapper: ReturnType<typeof mountModal>) {
  const input = wrapper.get('[data-test="file-input"]')
  Object.defineProperty(input.element, 'files', { value: [new File(['EAN;Ks'], 'dodavka.csv', { type: 'text/csv' })], configurable: true })
  await input.trigger('change')
  await flushPromises()
}

beforeEach(() => {
  vi.clearAllMocks()
  m.canWrite.mockReturnValue(true)
  m.listWarehouses.mockResolvedValue([{ id: 2, code: 'B', name: 'Vedlejší', is_default: false }, { id: 3, code: 'HL', name: 'Hlavní', is_default: true }])
  m.listProfiles.mockResolvedValue([])
  m.upload.mockResolvedValue(sample.source)
  m.sample.mockResolvedValue(sample)
})

describe('ReceiptImportModal', () => {
  it('nahrání, mapování ze serverového návrhu, náhled se záložkami a potvrzení vytvoří koncept', async () => {
    m.preview.mockResolvedValue(preview({}))
    m.confirm.mockResolvedValue({ document: { id: 77 }, already_applied: false, created_items: [], created_manufacturers: [], created_masters: [], filled_items: [], line_count: 1, appended: false })
    const wrapper = mountModal()
    await flushPromises()
    await uploadFile(wrapper)

    expect(m.sample).toHaveBeenCalledWith(5, { encoding: 'UTF-8', delimiter: ';', sheet: 0, vendor_id: undefined })
    expect((wrapper.get('[data-test="map-ean"]').element as HTMLSelectElement).value).toBe('EAN')
    expect(wrapper.findAll('[data-required-mark]').length).toBeGreaterThanOrEqual(3)

    await wrapper.get('[data-test="run-preview"]').trigger('click')
    await flushPromises()
    expect(m.preview).toHaveBeenCalledWith(expect.objectContaining({
      source_id: 5, warehouse_id: 3, document_id: undefined,
      config: expect.objectContaining({
        mapping: { ean: 'EAN', quantity: 'Ks', purchase_price: 'Cena', name: 'Nazev' },
        attributes: [{ attribute_id: 7, header: 'Velikost' }],
        options: expect.objectContaining({ create_missing_manufacturers: true, create_missing_attribute_options: true, fill_empty_card_fields: false }),
      }),
    }))
    expect(wrapper.findAll('[role="tab"]').map(tab => tab.attributes('data-tab'))).toEqual(['all', 'matched', 'new', 'error'])
    expect(wrapper.find('a[href="/stock/items/9"]').exists()).toBe(true)

    await wrapper.get('[data-test="confirm-import"]').trigger('click')
    await flushPromises()
    expect(m.confirm).toHaveBeenCalledWith('tok')
    expect(m.success).toHaveBeenCalled()
    expect(wrapper.emitted('created')).toEqual([[77]])
  })

  it('varianty jednoho modelu ukážou zakládaný hlavní produkt v náhledu i po potvrzení', async () => {
    const variant = { status: 'new' as const, stock_item: null, match_source: null, model_code: 'ALFA-01', model_create: true }
    m.preview.mockResolvedValue(preview({
      counts: { all: 2, matched: 0, new: 2, error: 0, warning: 0 },
      lines: [line({ ...variant, sku: 'ALFA-S' }), line({ ...variant, line_no: 2, source_rows: [3], sku: 'ALFA-M' })],
      masters_to_create: ['ALFA-01'],
    }))
    m.confirm.mockResolvedValue({
      document: { id: 78 }, already_applied: false, created_items: [], created_manufacturers: [],
      created_masters: [{ id: 4, model_code: 'ALFA-01', name: 'Triko Alfa' }], filled_items: [], line_count: 2, appended: false,
    })
    const wrapper = mountModal()
    await flushPromises()
    await uploadFile(wrapper)
    await wrapper.get('[data-test="run-preview"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="masters-to-create"]').text()).toContain('stock.receipt_import.summary.masters_to_create')
    expect(wrapper.get('[data-line="2"]').text()).toContain('stock.receipt_import.model')

    await wrapper.get('[data-test="confirm-import"]').trigger('click')
    await flushPromises()
    expect(m.success).toHaveBeenCalledWith('stock.receipt_import.toast_createdstock.receipt_import.toast_masters')
  })

  it('chybné řádky ukáže v záložce Chyby s cestou k opravě a bez potvrzení', async () => {
    m.preview.mockResolvedValue(preview({
      can_confirm: false,
      counts: { all: 2, matched: 1, new: 0, error: 1, warning: 0 },
      lines: [
        line({}),
        line({
          line_no: 2, source_rows: [3], status: 'error', stock_item: null, match_source: null, manufacturer_name: 'Acme',
          errors: [
            { code: 'ean_ambiguous', message: 'EAN má více karet.', params: { cards: [{ id: 11, sku: 'A', name: 'Karta A' }, { id: 12, sku: 'B', name: 'Karta B' }] } },
            { code: 'manufacturer_unknown', message: 'Výrobce není v číselníku.', params: { manufacturer_name: 'Acme' } },
            { code: 'unknown_code', message: 'Serverová hláška', params: {} },
          ],
        }),
      ],
    }))
    const wrapper = mountModal()
    await flushPromises()
    await uploadFile(wrapper)
    await wrapper.get('[data-test="run-preview"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[role="tab"][aria-selected="true"]').attributes('data-tab')).toBe('error')
    expect(wrapper.find('[data-line="1"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/stock/items/11"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/stock/items/12"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/eshop?tab=manufacturers"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('stock.receipt_import.line_error.ean_ambiguous')
    expect(wrapper.text()).toContain('Serverová hláška')
    expect(wrapper.find('[data-test="confirm-import"]').exists()).toBe(false)

    await wrapper.get('[role="tab"][data-tab="all"]').trigger('click')
    expect(wrapper.find('[data-line="1"]').exists()).toBe(true)
  })

  it('připojení do konceptu nebere sklad ze vstupu a posílá document_id', async () => {
    m.preview.mockResolvedValue(preview({}))
    const wrapper = mountModal({ documentId: 15, documentDate: '2026-12-01' })
    await flushPromises()
    expect(m.listWarehouses).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="warehouse"]').exists()).toBe(false)
    await uploadFile(wrapper)
    await wrapper.get('[data-test="run-preview"]').trigger('click')
    await flushPromises()
    expect(m.preview).toHaveBeenCalledWith(expect.objectContaining({ document_id: 15, warehouse_id: undefined, doc_date: '2026-12-01' }))
    expect(wrapper.text()).toContain('stock.receipt_import.confirm_append')
  })

  it('bez práva na karty neposílá volby zapisující na karty a zastaralý náhled nabídne vytvořit znovu', async () => {
    m.canWrite.mockImplementation((permission: string) => permission !== 'stock.items.write')
    m.preview.mockResolvedValue(preview({}))
    m.confirm.mockRejectedValue({ response: { data: { error: { code: 'stock.receipt_import.preview_stale', message: 'Náhled je zastaralý.' } } } })
    const wrapper = mountModal()
    await flushPromises()
    await uploadFile(wrapper)
    expect(wrapper.get('[data-test="option-fill_empty_card_fields"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="run-preview"]').trigger('click')
    await flushPromises()
    expect(m.preview.mock.calls[0][0].config.options).toMatchObject({ fill_empty_card_fields: false, remember_vendor_sku: false, update_vendor_offers: false })

    await wrapper.get('[data-test="confirm-import"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-test="import-error"]').text()).toBe('stock.receipt_import.error.preview_stale')
    await wrapper.get('[data-test="refresh-preview"]').trigger('click')
    await flushPromises()
    expect(m.preview).toHaveBeenCalledTimes(2)
  })
})
