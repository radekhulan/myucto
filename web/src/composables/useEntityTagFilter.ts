import { computed, ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { tagFilter, tagsById, type EntityTag, type TagResource, type TagSelection } from '@/api/entityTags'

const FILTER_RE = /^(?:none|[1-9]\d{0,17}(?:,[1-9]\d{0,17}){0,63})$/

/**
 * Filtr seznamu podle interních štítků (průnik, `none` = bez štítku).
 * Štítky jsou volba firmy a klientská role je nevidí; vypnuté = filtr z URL nebo
 * uloženého filtru se ignoruje. `restore()` doplní názvy a barvy štítků podle ID.
 */
export function useEntityTagFilter(resource: TagResource) {
  const auth = useAuthStore()
  const supplierStore = useSupplierStore()
  const enabled = computed(() => !auth.isClientRole && supplierStore.currentSupplier?.tags_enabled === true)
  const selection = ref<TagSelection>([])
  /** Hodnota `tag_ids` pro API, URL a uložené filtry. */
  const active = computed(() => enabled.value ? tagFilter(selection.value) : undefined)
  const label = computed(() => selection.value === 'none' ? null : selection.value.map(tag => tag.name).join(', '))

  function add(tag: EntityTag) {
    const current = selection.value === 'none' ? [] : selection.value
    if (!current.some(item => item.id === tag.id)) selection.value = [...current, tag]
  }

  function clear() {
    selection.value = []
  }

  function restore(raw: unknown) {
    const value = typeof raw === 'string' && FILTER_RE.test(raw) ? raw : ''
    if (!enabled.value || value === '') { selection.value = []; return }
    if (value === 'none') { selection.value = 'none'; return }
    const ids = value.split(',').map(Number)
    selection.value = ids.map(id => ({ id, name: `#${id}` }))
    void tagsById(resource, value).then(tags => {
      if (tagFilter(selection.value) !== value) return
      const byId = new Map(tags.map(tag => [tag.id, tag]))
      selection.value = ids.map(id => byId.get(id) ?? { id, name: `#${id}` })
    }).catch(() => { /* Filtr dál funguje podle ID. */ })
  }

  return { enabled, selection, active, label, add, clear, restore }
}
