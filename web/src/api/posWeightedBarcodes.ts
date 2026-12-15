import { api } from './client'

export interface PosWeightedBarcodeInput {
  prefix: '28' | '29'
  plu: string
  sku: string
  verify_weight_digit: boolean
}

export interface PosWeightedBarcode extends PosWeightedBarcodeInput {
  name: string
  unit: string
  eligible: boolean
}

export const posWeightedBarcodesApi = {
  list: (company: number, page: number, signal: AbortSignal) =>
    api.get<{ data: PosWeightedBarcode[], meta: { page: number, pages: number } }>('/stock/pos-weighted-barcodes', {
      headers: { 'X-Supplier-Id': String(company) }, params: { page }, signal,
    }).then(response => response.data),
  add: (company: number, body: PosWeightedBarcodeInput) =>
    api.post('/stock/pos-weighted-barcodes', body, { headers: { 'X-Supplier-Id': String(company) } }),
  remove: (company: number, rule: PosWeightedBarcode) =>
    api.delete(`/stock/pos-weighted-barcodes/${rule.prefix}/${rule.plu}`, { headers: { 'X-Supplier-Id': String(company) } }),
}
