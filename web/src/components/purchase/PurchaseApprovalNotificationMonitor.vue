<script setup lang="ts">
import { computed, onUnmounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { isAxiosError } from 'axios'
import { api } from '@/api/client'
import { useToast } from '@/composables/useToast'
import { useSessionAwarePolling } from '@/composables/useSessionAwarePolling'
import { usePurchaseApprovalNotificationPreference } from '@/composables/usePurchaseApprovalNotificationPreference'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import { createPurchaseApprovalNotificationSurface } from '@/utils/purchaseApprovalNotifications'

const props = defineProps<{ managed: boolean }>()
const emit = defineEmits<{ pending: [count: number] }>()
const { t } = useI18n()
const toast = useToast()
const security = useSessionSecurityStore()
const preference = usePurchaseApprovalNotificationPreference(() => props.managed)
const optedScope = computed(() => preference.enabled.value ? preference.scope.value : null)
const optedKey = computed(() => optedScope.value?.key ?? null)
const surface = createPurchaseApprovalNotificationSurface()
let lastTasks: Set<string> | null = null
let version = 0
let notice: number | null = null
let ownsSurface = false

function clearSurface() {
  if (notice !== null) toast.dismiss(notice)
  notice = null
  if (ownsSurface) surface.clear()
  ownsSurface = false
}

watch(() => security.privacyCurtain, locked => { if (locked) clearSurface() }, { flush: 'sync' })
onUnmounted(clearSurface)

interface Snapshot {
  supplier_id: number
  user_id: number
  managed: boolean
  task_ids: string[]
}

const polling = useSessionAwarePolling(async signal => {
  const scope = optedScope.value
  if (!scope) return
  const started = version
  const current = () => !signal.aborted && started === version && scope.key === optedKey.value && !security.privacyCurtain
  try {
    const { data } = await api.get<Snapshot>('/purchase-invoice-approvals/notification-snapshot', {
      headers: { 'X-Supplier-Id': String(scope.supplierId) }, signal,
    })
    if (!current()) return
    if (data.supplier_id !== scope.supplierId || data.user_id !== scope.userId || data.managed !== true || !Array.isArray(data.task_ids)) {
      lastTasks = null
      clearSurface()
      return
    }

    const ids = new Set(data.task_ids)
    const alreadyKnown = lastTasks
    const added = alreadyKnown !== null && [...ids].some(id => !alreadyKnown.has(id))
    lastTasks = ids
    emit('pending', ids.size)
    if (ids.size === 0) {
      if (alreadyKnown === null) ownsSurface = true
      clearSurface()
      return
    }
    surface.setBadge(ids.size, current)
    ownsSurface = true
    if (added) {
      surface.show(t('flow_notifications.new_task'), current, () => {
        if (notice !== null) toast.dismiss(notice)
        notice = toast.trackedInfo(t('flow_notifications.new_task'))
      })
    }
  } catch (error) {
    if (current() && isAxiosError(error) && [401, 403, 404].includes(error.response?.status ?? 0)) {
      lastTasks = null
      clearSurface()
    }
  }
}, 30_000, () => optedKey.value !== null)

watch(optedKey, (key, previous) => {
  if (previous) version++
  lastTasks = null
  clearSurface()
  if (key && previous) polling.restart()
}, { flush: 'sync' })
</script>

<template></template>
