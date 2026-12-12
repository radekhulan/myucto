import { computed, shallowRef, ref, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import { documentWorkId } from './documentAppearancePreferences'

export function useDocumentWorkRecord<T extends { id: number }>(
  rows: Readonly<Ref<readonly T[]>>,
  load: (id: number) => Promise<T | null>,
  context: () => string | number,
) {
  const route = useRoute()
  const id = computed(() => documentWorkId(route.query))
  const listed = computed(() => rows.value.find(row => row.id === id.value))
  const linked = shallowRef<T | null>(null)
  const pending = ref(false)
  const revision = ref(0)

  watch([id, listed, context, revision], async ([selected, row], _, onCleanup) => {
    linked.value = null
    pending.value = false
    if (!selected || row) return
    let cancelled = false
    onCleanup(() => { cancelled = true })
    pending.value = true
    try {
      const record = await load(selected)
      if (!cancelled) linked.value = record
    } catch {
      if (!cancelled) linked.value = null
    } finally {
      if (!cancelled) pending.value = false
    }
  }, { immediate: true })

  const record = computed(() => listed.value ?? (linked.value?.id === id.value ? linked.value : null))
  return { record, pending, refresh: () => { revision.value++ } }
}
