import { computed, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'

export function useDocumentRequestLink(loading: Ref<boolean>) {
  const route = useRoute()
  const requestId = computed(() => {
    const value = Number(/^#document-request-(\d+)$/.exec(route.hash)?.[1])
    return Number.isSafeInteger(value) && value > 0 ? value : null
  })
  watch([requestId, loading], ([id, busy]) => {
    if (busy || id === null) return
    const matches = document.querySelectorAll<HTMLElement>(`[data-document-request-id="${id}"]`)
    const visible = Array.from(matches).find(row => row.getClientRects().length > 0)
    visible?.scrollIntoView?.({ block: 'center' })
  }, { flush: 'post', immediate: true })
  return requestId
}
