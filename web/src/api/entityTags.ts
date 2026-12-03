import { api } from './client'

/** Prefix routy záznamu: `/api/{resource}/tags` (našeptávač) a `/api/{resource}/{id}/tags`. */
export type TagResource = 'recurring' | 'invoices' | 'clients' | 'projects' | 'sales-quotes'
/** Kategorie štítku = druh záznamu, u kterého se štítek nabízí. */
export type TagCategory = 'invoices' | 'recurring' | 'clients' | 'sales_quotes' | 'projects'
export const TAG_CATEGORIES: TagCategory[] = ['invoices', 'recurring', 'clients', 'sales_quotes', 'projects']
export const DEFAULT_TAG_COLOR = '#64748b'

export interface EntityTag { id: number; name: string; color?: string }
export interface ManagedEntityTag { id: number; name: string; color: string; categories: TagCategory[] }
export interface ManagedEntityTagDetail extends ManagedEntityTag { usage: Record<TagCategory, number> }
export interface ManagedEntityTagInput { name?: string; color?: string; categories?: TagCategory[] }

export async function tagsById(resource: TagResource, ids: string): Promise<EntityTag[]> {
  const { data } = await api.get<EntityTag[]>(`/${resource}/tags`, { params: { ids } })
  return data
}

export type TagSelection = EntityTag[] | 'none'

export function tagFilter(selection: TagSelection): string | undefined {
  return selection === 'none' ? 'none' : selection.map(tag => tag.id).join(',') || undefined
}

export async function suggestTags(resource: TagResource, q: string): Promise<EntityTag[]> {
  const { data } = await api.get<EntityTag[]>(`/${resource}/tags`, { params: { q } })
  return data
}

/** Nahradí štítky klienta, zakázky nebo nabídky bez úpravy ostatních polí. */
export async function setEntityTags(resource: 'clients' | 'projects' | 'sales-quotes', id: number, tags: string[]): Promise<EntityTag[]> {
  const { data } = await api.post<{ id: number; tags: EntityTag[] }>(`/${resource}/${id}/tags`, { tags })
  return data.tags
}

/** Nastavení → Štítky: firemní číselník. */
export const entityTagSettingsApi = {
  async list(params: { category?: TagCategory; q?: string } = {}): Promise<ManagedEntityTag[]> {
    const { data } = await api.get<ManagedEntityTag[]>('/settings/tags', { params })
    return data
  },
  async get(id: number): Promise<ManagedEntityTagDetail> {
    const { data } = await api.get<ManagedEntityTagDetail>(`/settings/tags/${id}`)
    return data
  },
  async create(body: Required<ManagedEntityTagInput>): Promise<ManagedEntityTag> {
    const { data } = await api.post<ManagedEntityTag>('/settings/tags', body)
    return data
  },
  async update(id: number, body: ManagedEntityTagInput): Promise<ManagedEntityTag> {
    const { data } = await api.put<ManagedEntityTag>(`/settings/tags/${id}`, body)
    return data
  },
  async remove(id: number): Promise<void> {
    await api.delete(`/settings/tags/${id}`)
  },
}
