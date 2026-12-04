import { ref } from 'vue'
import { purchaseApprovalsApi } from '@/api/purchaseApprovals'

/**
 * Počet dokladů čekajících na rozhodnutí přihlášeného schvalovatele. Sdílený stav
 * (badge v menu, stránka Ke schválení): po rozhodnutí na stránce se menu přepočítá
 * hned, bez čekání na další načtení rámce.
 */
const pending = ref(0)
const workflowEnabled = ref(false)
let inFlight: Promise<void> | null = null
let generation = 0

async function refresh(afterCurrent = false): Promise<void> {
  if (inFlight) return afterCurrent ? inFlight.then(() => refresh()) : inFlight
  const current = generation
  inFlight = purchaseApprovalsApi.countSummary()
    .then((result) => {
      if (current !== generation) return
      pending.value = result.pending
      workflowEnabled.value = result.workflow_enabled
    })
    .catch(() => { /* badge je jen doplněk, selhání nic nehlásí */ })
    .finally(() => { if (current === generation) inFlight = null })
  return inFlight
}

function reset(): void {
  pending.value = 0
  workflowEnabled.value = false
  generation++
  inFlight = null
}

export function usePurchaseApprovalCount() {
  return { pending, workflowEnabled, refresh, reset, set: (n: number) => { pending.value = n } }
}
