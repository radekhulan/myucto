import { computed, inject, shallowRef } from 'vue'
import { useRoute } from 'vue-router'
import type { AiAssistantContext } from '@/api/aiAssistant'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { rememberAssistantEntry, type AiAssistantEntry } from '@/utils/aiAssistantContext'
import { windowContextKey } from '@/workspace/windowContext'

export function useAssistantEntry() {
  const auth = useAuthStore()
  const supplier = useSupplierStore()
  const route = useRoute()
  const workspace = inject(windowContextKey, null)
  const entry = shallowRef<AiAssistantEntry | null>(null)
  const canAsk = computed(() => auth.canRead('accounting') && supplier.currentSupplier?.accounting_mode === 'double_entry')

  function open(context: AiAssistantContext, label?: string, origin?: string) {
    if (!canAsk.value) return
    const next = { context, label, origin: origin ?? route.fullPath }
    if (workspace?.openRight) {
      const token = rememberAssistantEntry(next, `${auth.user?.id}:${supplier.currentSupplierId}`)
      if (token && workspace.openRight({ name: 'accounting-ai-assistant', query: { context: token } })) return
    }
    entry.value = next
  }

  function close() { entry.value = null }
  return { entry, canAsk, open, close }
}
