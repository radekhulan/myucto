import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { cashIntakeApi, type CashIntakeSettings } from '@/api/cashIntake'

export function canUseCashIntake(auth: ReturnType<typeof useAuthStore>) {
  return !auth.isClientRole && auth.canWrite('cash.document.write') && auth.canWrite('purchase_invoices')
    && auth.canWrite('purchase_invoices.transition') && auth.canRead('cash')
}

export function canImportCashReceipts(auth: ReturnType<typeof useAuthStore>) {
  return canUseCashIntake(auth) && auth.canRead('documents') && auth.canWrite('documents.upload')
    && auth.canWrite('documents.move')
}

export function useCashIntake(direct: () => boolean = () => false) {
  const auth = useAuthStore()
  const suppliers = useSupplierStore()
  const available = computed(() => canImportCashReceipts(auth))
  const settings = ref<CashIntakeSettings>()
  const mixedImport = computed(() => !!settings.value && (settings.value.mode !== 'invoice' || settings.value.settle_invoices))
  const batch = ref<{ ids: number[]; automatic: boolean; direct: boolean }>()
  const enabled = ref(false)
  const loading = ref(false)
  const autoIssue = ref(true)
  const automatic = computed(() => auth.hasCommercialFeatures && enabled.value && !direct() && settings.value?.mode === 'auto' && settings.value.auto_issue && !!settings.value.cash_register_id)
  let version = 0
  let pending: Promise<void> | undefined

  watch(() => [suppliers.currentSupplierId, available.value, direct()] as const, ([, allowed, cash]) => {
    const current = ++version
    batch.value = undefined
    settings.value = undefined
    enabled.value = allowed && cash
    loading.value = allowed
    autoIssue.value = true
    if (!allowed) return
    pending = cashIntakeApi.settings().then(value => {
      if (current !== version) return
      settings.value = value
      enabled.value = cash || mixedImport.value
    }).catch(() => undefined).finally(() => {
      if (current === version) loading.value = false
    })
  }, { immediate: true, flush: 'sync' })
  onBeforeUnmount(() => { version++ })

  async function review(ids: number[], fresh: boolean, otherwise: () => void) {
    if (!ids.length) return
    const current = version
    if (pending) await pending
    if (version !== current) return
    if (enabled.value && available.value) {
      const manual = !!settings.value && !mixedImport.value
      batch.value = { ids, automatic: fresh && automatic.value && autoIssue.value, direct: direct() || manual }
    } else {
      otherwise()
    }
  }

  return { available, settings, mixedImport, batch, enabled, automatic, autoIssue, review, loading }
}
