import { computed, onMounted, onUnmounted, ref, toValue, type MaybeRefOrGetter } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const prefix = 'myinvoice.approval_notifications.'
const changes = ref(0)

export function usePurchaseApprovalNotificationPreference(managed: MaybeRefOrGetter<boolean>) {
  const auth = useAuthStore()
  const supplier = useSupplierStore()
  const scope = computed(() => {
    const userId = auth.user?.id
    const supplierId = supplier.currentSupplierId
    if (!toValue(managed) || !userId || !supplierId || auth.permissionsLoading || auth.isClientRole
      || !auth.canRead('purchase_invoices.approve')) return null
    return { userId, supplierId, key: `${prefix}${userId}.${supplierId}` }
  })

  const enabled = computed(() => {
    const key = scope.value?.key
    if (!key) return false
    void changes.value
    try { return window.localStorage.getItem(key) === '1' } catch { return false }
  })

  function setEnabled(value: boolean): boolean {
    const key = scope.value?.key
    if (!key) return false
    try {
      if (value) window.localStorage.setItem(key, '1')
      else window.localStorage.removeItem(key)
      changes.value++
      return true
    } catch { return false }
  }

  function storageChanged(event: StorageEvent) {
    if (event.key === null || event.key === scope.value?.key) changes.value++
  }

  onMounted(() => window.addEventListener('storage', storageChanged))
  onUnmounted(() => window.removeEventListener('storage', storageChanged))

  return { scope, enabled, setEnabled }
}
