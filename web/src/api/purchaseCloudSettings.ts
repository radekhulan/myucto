import { api } from '@/api/client'
import { requestSupplierId } from '@/workspace/supplierContext'

function scope() {
  const id = requestSupplierId()
  return id ? { headers: { 'X-Supplier-Id': id } } : {}
}

export type PurchaseCloudProvider = 'google' | 'sharepoint' | 'onedrive'

export interface PurchaseCloudSource {
  microsoft_work_library?: boolean
  provider: PurchaseCloudProvider
  folder: string
  archive: string
  drive_id: string
  library_url: string
  tenant_id: string
  client_id: string
  import_since: string | null
  microsoft_managed?: boolean
}

export interface PurchaseCloudSettings {
  config: PurchaseCloudSource | null
  revision: string | null
  credentials_saved: boolean
  verified_at: string | null
  folder_name?: string | null
  archive_name?: string | null
  enabled: boolean
  paused: boolean
  /** Doklady jiných firem jdou podle odběratele rovnou do nich (jen aplikace účetní). */
  distribute_to_suppliers?: boolean
}

export type PurchaseCloudConnections = Record<PurchaseCloudProvider, PurchaseCloudSettings>

export interface PurchaseCloudOneDriveLogin {
  session: string
  user_code: string
  verification_url: string
}

export interface MicrosoftCloudOptions {
  personal: boolean
  work?: boolean
  business: { folders_configured: boolean; archive_available: boolean; local_folder_setup?: boolean } | null
}

export interface MicrosoftCloudFolder { id: string; name: string }

type MicrosoftCloudCommand =
  | { command: 'personal_start'; archive: boolean }
  | { command: 'work_start'; archive: boolean; discover: boolean }
  | { command: 'work_locations'; session: string; site: string | null; search: string | null; cursor: string | null }
  | { command: 'work_choose_library'; session: string; library: string }
  | { command: 'personal_poll' | 'work_poll'; session: string }
  | { command: 'personal_folders' | 'work_folders'; session: string; parent: string | null; cursor: string | null }
  | { command: 'personal_save' | 'work_save'; session: string; folder: string; archive: string; since: string | null }
  | { command: 'business_save'; revision: string | null; archive: boolean; since: string | null }
  | { command: 'business_save_local'; revision: string | null; since: string | null; drive_id: string; folder: string; archive_folder: string }
  | { command: 'business_consent' }

function createPurchaseCloudSettingsApi(path: string) {
  return {
    microsoftOptions: () => api.get<MicrosoftCloudOptions>(`${path}/microsoft`, scope()).then(r => r.data),
    microsoft: <T>(command: MicrosoftCloudCommand) => api.post<T>(`${path}/microsoft`, command, scope()).then(r => r.data),
    getAll: () => api.get<PurchaseCloudConnections>(path, { ...scope(), params: { all: 1 } }).then(r => r.data),
    save: (data: PurchaseCloudSource & {
      revision: string | null
      credential?: string
      certificate?: string
      private_key?: string
    }) => api.put<PurchaseCloudSettings>(path, data, scope()).then(r => r.data),
    remove: (revision: string) => api.delete<PurchaseCloudSettings>(path, { ...scope(), data: { revision } }).then(r => r.data),
    verify: (revision: string) => api.post<PurchaseCloudSettings>(`${path}/verify`, { revision }, scope()).then(r => r.data),
    setEnabled: (revision: string, enabled: boolean) =>
      api.post<PurchaseCloudSettings>(`${path}/enabled`, { revision, enabled }, scope()).then(r => r.data),
    setDistribution: (revision: string, enabled: boolean) =>
      api.post<PurchaseCloudSettings>(`${path}/distribution`, { revision, enabled }, scope()).then(r => r.data),
    startOneDrive: (revision: string) => api.post<PurchaseCloudOneDriveLogin>(`${path}/onedrive/start`, { revision }, scope()).then(r => r.data),
    pollOneDrive: (revision: string, session: string) =>
      api.post<{ pending: true } | { pending: false; settings: PurchaseCloudSettings }>(
        `${path}/onedrive/poll`, { revision, session }, scope(),
      ).then(r => r.data),
  }
}

const path = '/purchase-invoice-submissions/cloud-settings'
export const purchaseCloudSettingsApi = createPurchaseCloudSettingsApi(path)
export const portalPurchaseCloudSettingsApi = createPurchaseCloudSettingsApi('/portal' + path)
