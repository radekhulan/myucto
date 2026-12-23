import { onMounted, ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { purchaseApprovalsApi } from '@/api/purchaseApprovals'

/**
 * Počet dokladů čekajících na rozhodnutí přihlášeného schvalovatele. Sdílený stav
 * (badge v menu, stránka Ke schválení): po rozhodnutí na stránce se menu přepočítá
 * hned, bez čekání na další načtení rámce.
 */
const pending = ref(0)
const workflowEnabled = ref(false)
const managedEnabled = ref(false)
const canWorkQueue = ref(false)
const procurementEnabled = ref(false)
const procurementAlertsEnabled = ref(false)
let inFlight: Promise<void> | null = null
let generation = 0

async function refresh(afterCurrent = false): Promise<void> {
  if (inFlight) return afterCurrent ? inFlight.then(() => refresh()) : inFlight
  const current = generation
  inFlight = Promise.resolve().then(() => purchaseApprovalsApi.countSummary())
    .then((result) => {
      if (current !== generation) return
      pending.value = result.pending
      workflowEnabled.value = result.workflow_enabled
      managedEnabled.value = !!result.managed_enabled
      canWorkQueue.value = !!result.can_work_queue
      procurementEnabled.value = !!result.procurement_enabled
      procurementAlertsEnabled.value = !!result.procurement_alerts_enabled
    })
    .catch(() => { /* badge je jen doplněk, selhání nic nehlásí */ })
    .finally(() => { if (current === generation) inFlight = null })
  return inFlight
}

function reset(): void {
  pending.value = 0
  workflowEnabled.value = false
  managedEnabled.value = false
  canWorkQueue.value = false
  procurementEnabled.value = false
  procurementAlertsEnabled.value = false
  generation++
  inFlight = null
}

export function usePurchaseApprovalCount(loadOnMount = false) {
  if (loadOnMount) {
    const auth = useAuthStore()
    onMounted(() => {
      if (!auth.isClientRole && (auth.canRead('purchase_invoices') || auth.canRead('purchase_invoices.approve'))) {
        void refresh()
      }
    })
  }
  return { pending, workflowEnabled, managedEnabled, canWorkQueue, procurementEnabled, procurementAlertsEnabled, refresh, reset, set: (n: number) => { pending.value = n } }
}
