import { api } from './client'
import type { StockDocument } from './stock'

export type ReceiptImportField =
  | 'ean' | 'quantity' | 'unit' | 'purchase_price' | 'sale_price' | 'vat_rate'
  | 'model_code' | 'manufacturer_name' | 'name' | 'sku' | 'vendor_sku' | 'note'

export type ReceiptImportRequiredField = 'ean' | 'quantity' | 'purchase_price'

export interface ReceiptImportSource {
  id: number
  original_name: string
  format: 'csv' | 'xlsx'
  size_bytes: number
  sha256: string
  created_at: string
}

export interface ReceiptImportAttribute {
  id: number
  name: string
  code: string
  data_type: 'text' | 'number' | 'bool' | 'enum'
}

export interface ReceiptImportAttributeMapping {
  attribute_id: number
  header: string
}

export interface ReceiptImportReader {
  encoding: 'UTF-8' | 'Windows-1250' | 'ISO-8859-2'
  delimiter: ';' | ',' | '\t' | '|'
  sheet: number
}

export interface ReceiptImportOptions {
  create_missing_manufacturers: boolean
  create_missing_attribute_options: boolean
  fill_empty_card_fields: boolean
  remember_vendor_sku: boolean
  update_vendor_offers: boolean
}

export interface ReceiptImportConfig {
  mapping: Partial<Record<ReceiptImportField, string>>
  attributes: ReceiptImportAttributeMapping[]
  reader: ReceiptImportReader
  options: ReceiptImportOptions
}

export interface ReceiptImportProfile {
  id: number
  name: string
  vendor_id: number | null
  vendor_name: string | null
  is_vendor_default: boolean
  version: number
  config: ReceiptImportConfig
  updated_at: string
}

export interface ReceiptImportSample {
  source: ReceiptImportSource
  header: string[]
  rows: string[][]
  fields: ReceiptImportField[]
  required: ReceiptImportRequiredField[]
  attributes: ReceiptImportAttribute[]
  suggestion: {
    mapping: Partial<Record<ReceiptImportField, string>>
    attributes: ReceiptImportAttributeMapping[]
  }
  vendor_profile: ReceiptImportProfile | null
}

export interface ReceiptImportSampleParams {
  encoding?: ReceiptImportReader['encoding']
  delimiter?: ReceiptImportReader['delimiter']
  sheet?: number
  vendor_id?: number
}

export interface ReceiptImportIssue {
  code: string
  message: string
  params: Record<string, any>
}

export interface ReceiptImportCardRef {
  id: number
  sku: string
  name: string
}

export interface ReceiptImportAttributeValue {
  attribute_id: number
  attribute_name: string
  data_type: ReceiptImportAttribute['data_type']
  value: string
  option_id: number | null
  create_option: boolean
}

export interface ReceiptImportLine {
  line_no: number
  source_rows: number[]
  status: 'matched' | 'new' | 'error'
  ean: string | null
  name: string | null
  quantity: string | null
  unit: string | null
  unit_cost: string | null
  value: string | null
  sale_price: string | null
  vat_rate: string | null
  vat_rate_id: number | null
  model_code: string | null
  model_create: boolean
  manufacturer_name: string | null
  manufacturer_id: number | null
  manufacturer_create: boolean
  sku: string | null
  vendor_sku: string | null
  note: string | null
  attribute_values: ReceiptImportAttributeValue[]
  stock_item: { id: number; sku: string; name: string; unit: string; row_version: number } | null
  match_source: 'vendor_sku' | 'ean' | null
  card_fill: Array<'ean' | 'vat_rate' | 'manufacturer_name' | 'note' | 'sale_price'>
  errors: ReceiptImportIssue[]
  warnings: ReceiptImportIssue[]
}

export interface ReceiptImportPreviewRequest {
  source_id: number
  config: ReceiptImportConfig
  warehouse_id?: number
  doc_date: string
  vendor_id?: number
  document_id?: number
  description?: string
}

export interface ReceiptImportPreview {
  token: string
  expires_in_hours: number
  source: { id: number; name: string } | null
  header: {
    warehouse_id: number | null
    warehouse_name: string | null
    doc_date: string
    vendor_id: number | null
    vendor_name: string | null
    document_id: number | null
    document_number: string | null
    description: string | null
  }
  lines: ReceiptImportLine[]
  counts: { all: number; matched: number; new: number; error: number; warning: number }
  total_value: string
  manufacturers_to_create: string[]
  attribute_options_to_create: Array<{ attribute_id: number; attribute_name: string; label: string }>
  masters_to_create: string[]
  options: ReceiptImportOptions
  can_confirm: boolean
}

export interface ReceiptImportConfirmResult {
  document: StockDocument
  already_applied: boolean
  created_items: ReceiptImportCardRef[]
  created_manufacturers: Array<{ id: number; name: string }>
  created_masters: Array<{ id: number; model_code: string; name: string | null }>
  filled_items: number[]
  line_count: number
  appended: boolean
}

export interface ReceiptImportProfilePayload {
  name: string
  vendor_id?: number | null
  is_vendor_default?: boolean
  config: ReceiptImportConfig
}

export const receiptImportApi = {
  upload: (file: File) => {
    const data = new FormData()
    data.append('file', file)
    return api.post<ReceiptImportSource>('/stock/receipt-import/sources', data, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },
  sample: (id: number, params: ReceiptImportSampleParams) =>
    api.get<ReceiptImportSample>(`/stock/receipt-import/sources/${id}/sample`, { params }).then(r => r.data),
  listProfiles: () =>
    api.get<{ items: ReceiptImportProfile[] }>('/stock/receipt-import/profiles').then(r => r.data.items),
  createProfile: (payload: ReceiptImportProfilePayload) =>
    api.post<ReceiptImportProfile>('/stock/receipt-import/profiles', payload).then(r => r.data),
  updateProfile: (id: number, payload: ReceiptImportProfilePayload & { version: number }) =>
    api.put<ReceiptImportProfile>(`/stock/receipt-import/profiles/${id}`, payload).then(r => r.data),
  deleteProfile: (id: number) =>
    api.delete<{ deleted: boolean }>(`/stock/receipt-import/profiles/${id}`).then(r => r.data),
  preview: (payload: ReceiptImportPreviewRequest) =>
    api.post<ReceiptImportPreview>('/stock/receipt-import/preview', payload).then(r => r.data),
  confirm: (token: string) =>
    api.post<ReceiptImportConfirmResult>('/stock/receipt-import/confirm', { token }).then(r => r.data),
}
