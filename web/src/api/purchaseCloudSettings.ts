import { api } from '@/api/client'
import { requestSupplierId } from '@/workspace/supplierContext'

function scope() {
  const id = requestSupplierId()
  return id ? { headers: { 'X-Supplier-Id': id } } : {}
}

const PATH = '/purchase-invoice-submissions/cloud-settings'

export type PurchaseCloudProvider = 'google' | 'sharepoint' | 'onedrive'

export interface PurchaseCloudSource {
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
  enabled: boolean
  paused: boolean
}

export type PurchaseCloudConnections = Record<PurchaseCloudProvider, PurchaseCloudSettings>

export interface PurchaseCloudOneDriveLogin {
  session: string
  user_code: string
  verification_url: string
}

export interface MicrosoftCloudOptions {
  personal: boolean
  business: { folder_name: string; archive_name: string; archive_available: boolean } | null
}

export interface MicrosoftCloudFolder { id: string; name: string }

type MicrosoftCloudCommand =
  | { command: 'personal_start'; archive: boolean }
  | { command: 'personal_poll'; session: string }
  | { command: 'personal_folders'; session: string; parent: string | null; cursor: string | null }
  | { command: 'personal_save'; session: string; folder: string; archive: string; since: string | null }
  | { command: 'business_save'; revision: string | null; archive: boolean; since: string | null }
  | { command: 'business_consent' }

export const purchaseCloudSettingsApi = {
  microsoftOptions: () => api.get<MicrosoftCloudOptions>(`${PATH}/microsoft`, scope()).then(r => r.data),
  microsoft: <T>(command: MicrosoftCloudCommand) => api.post<T>(`${PATH}/microsoft`, command, scope()).then(r => r.data),
  getAll: () => api.get<PurchaseCloudConnections>(PATH, { ...scope(), params: { all: 1 } }).then(r => r.data),
  save: (data: PurchaseCloudSource & {
    revision: string | null
    credential?: string
    certificate?: string
    private_key?: string
  }) => api.put<PurchaseCloudSettings>(PATH, data, scope()).then(r => r.data),
  remove: (revision: string) => api.delete<PurchaseCloudSettings>(PATH, { ...scope(), data: { revision } }).then(r => r.data),
  verify: (revision: string) => api.post<PurchaseCloudSettings>(`${PATH}/verify`, { revision }, scope()).then(r => r.data),
  setEnabled: (revision: string, enabled: boolean) =>
    api.post<PurchaseCloudSettings>(`${PATH}/enabled`, { revision, enabled }, scope()).then(r => r.data),
  startOneDrive: (revision: string) => api.post<PurchaseCloudOneDriveLogin>(`${PATH}/onedrive/start`, { revision }, scope()).then(r => r.data),
  pollOneDrive: (revision: string, session: string) =>
    api.post<{ pending: true } | { pending: false; settings: PurchaseCloudSettings }>(
      `${PATH}/onedrive/poll`, { revision, session }, scope(),
    ).then(r => r.data),
}
