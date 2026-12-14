import { api } from './client'
import type { CatalogJob } from './catalogJobs'

export type CatalogImportOperation = 'set' | 'preserve' | 'clear'
export type CatalogImportItemStatus = 'pending' | 'ready' | 'applied' | 'unchanged' | 'failed' | 'conflict' | 'skipped'

export interface CatalogImportSource {
  id: number
  original_name: string
  format: 'csv' | 'xlsx'
  size_bytes: number
  sha256: string
}

export interface CatalogImportConfig {
  identity: 'sku' | 'id' | 'external_id' | 'ean'
  source_key: string | null
  mode: 'create' | 'update' | 'upsert'
  mapping: Record<string, string>
  blank: 'preserve' | 'clear'
  operations: Record<string, CatalogImportOperation>
  reader: {
    encoding: 'UTF-8' | 'Windows-1250' | 'ISO-8859-2'
    delimiter: ';' | ',' | '\t' | '|'
    sheet: number
  }
  /** Neznámého výrobce z pole manufacturer_name založit. Starší uložené profily ho nemají. */
  create_missing_manufacturers?: boolean
  /** Chybějící volbu výběrového parametru (sloupec attr:<id>) založit. */
  create_missing_attribute_options?: boolean
  /** Parametry tvořící osy hlavního produktu, který se založí podle kódu modelu. */
  variant_attributes?: number[]
  vat_date?: string | null
}

/** Podrobnosti chyby řádku pro odkaz v náhledu (které karty, výrobce, parametr). */
export interface CatalogImportErrorDetails {
  ean?: string
  items?: Array<{ id: number; sku: string; name: string }>
  manufacturer_name?: string
  manufacturer_id?: number
  attribute_id?: number
  attribute_name?: string
  value?: string
  vat_rate?: string | null
  date?: string
  code?: string
  valid_from?: string | null
  valid_to?: string | null
  model_code?: string
  master_id?: number
}

export interface CatalogImportProfile {
  id: number
  name: string
  version: number
  config: CatalogImportConfig
}

export interface CatalogImportPreset {
  id: string
  system: 'abra_flexi' | 'pohoda'
  version: number
  format: CatalogImportSource['format']
  documentation_url: string
  schema_evidence: 'public_demo_header' | 'documented_ui_columns'
  version_export_verified: boolean
  supported_columns: Array<{ source: string; target: string }>
  config: CatalogImportConfig
}

export interface CatalogImportProfiles {
  items: CatalogImportProfile[]
  presets: CatalogImportPreset[]
}

export interface CatalogImportSample {
  source: CatalogImportSource
  header: string[]
  rows: string[][]
  fields: string[]
}

export interface CatalogImportItem {
  ordinal: number
  source_row: number | null
  stock_item_id: number | null
  status: CatalogImportItemStatus
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
  error_code: string | null
  input?: {
    raw?: string[]
    media?: Array<{ index: number; url_hash: string }> | { index: number; url_hash: string }
    error_details?: CatalogImportErrorDetails
  }
}

export interface CatalogImportItems {
  items: CatalogImportItem[]
  pagination: {
    page: number
    pages: number
    total: number
    limit: number
  }
}

export const catalogImportApi = {
  upload: (file: File, signal?: AbortSignal) => {
    const body = new FormData()
    body.append('file', file)
    return api.post<CatalogImportSource>('/eshop/imports/sources', body, {
      signal,
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(response => response.data)
  },
  sample: (id: number, reader: CatalogImportConfig['reader'], signal?: AbortSignal) => (
    api.get<CatalogImportSample>(`/eshop/imports/sources/${id}/sample`, {
      params: reader,
      signal,
    }).then(response => response.data)
  ),
  profiles: (signal?: AbortSignal) => (
    api.get<CatalogImportProfiles>('/eshop/imports/profiles', { signal })
      .then(response => response.data)
  ),
  createProfile: (name: string, config: CatalogImportConfig, signal?: AbortSignal) => (
    api.post<CatalogImportProfile>('/eshop/imports/profiles', { name, config }, { signal })
      .then(response => response.data)
  ),
  updateProfile: (
    id: number,
    name: string,
    config: CatalogImportConfig,
    version: number,
    signal?: AbortSignal,
  ) => (
    api.put<CatalogImportProfile>(`/eshop/imports/profiles/${id}`, { name, config, version }, { signal })
      .then(response => response.data)
  ),
  preview: (sourceId: number, config: CatalogImportConfig, signal?: AbortSignal) => (
    api.post<CatalogJob>('/eshop/imports/preview', { source_id: sourceId, config }, { signal })
      .then(response => response.data)
  ),
  apply: (id: number, signal?: AbortSignal) => (
    api.post<CatalogJob>(`/eshop/imports/${id}/apply`, undefined, { signal })
      .then(response => response.data)
  ),
  items: (id: number, page = 1, signal?: AbortSignal, status?: string) => (
    api.get<CatalogImportItems>(`/eshop/jobs/${id}/items`, {
      params: { page, limit: 50, ...(status ? { status } : {}) },
      signal,
    }).then(response => response.data)
  ),
}
