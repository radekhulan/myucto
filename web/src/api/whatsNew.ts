import { api } from './client'
import type { ReleaseEntry } from './update'

export interface WhatsNewResponse {
  current: string
  /** Poslední verze, jejíž novinky uživatel viděl. */
  seen: string | null
  unseen_count: number
  total: number
  releases: ReleaseEntry[]
}

export const whatsNewApi = {
  get: (limit = 20, offset = 0) =>
    api.get<WhatsNewResponse>('/whats-new', { params: { limit, offset } }).then((r) => r.data),
  markSeen: () => api.post<{ seen: string }>('/whats-new/seen').then((r) => r.data),
}
