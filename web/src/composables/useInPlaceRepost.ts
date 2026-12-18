import { computed, onActivated, ref, watch } from 'vue'
import { accountingApi, type JournalInPlaceSource, type RepostPlan } from '@/api/accounting'

export function useInPlaceRepost(source: JournalInPlaceSource, activeId: () => number | null) {
  const plan = ref<RepostPlan | null>(null)
  const open = ref(false)
  const revision = ref(0)
  let request = 0

  async function refresh() {
    const id = activeId()
    const seq = ++request
    plan.value = null
    if (id === null) return
    try {
      const current = await accountingApi.repostPlan(source, id)
      if (seq === request) plan.value = current
    } catch {
      if (seq === request) plan.value = null
    }
  }

  watch(activeId, () => {
    open.value = false
    void refresh()
  }, { immediate: true })

  onActivated(() => { if (activeId() !== null) void refresh() })

  function updated() {
    open.value = false
    revision.value++
    void refresh()
  }

  return {
    open,
    revision,
    updated,
    canRepost: computed(() => plan.value?.strategy === 'replace'),
    blockedReason: computed(() => plan.value?.strategy === 'blocked' ? plan.value.reason_code : null),
  }
}
