<script setup lang="ts">
import { computed, onActivated, ref, shallowRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { nonprofitDppoApi } from '@/api/nonprofitDppo'
import type { AcceptanceState, LegalOverview } from '@/api/nonprofitDppoTypes'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import J6AssessmentWorkspace from '@/components/accounting/nonprofitTax/J6AssessmentWorkspace.vue'
import NonprofitTaxProgress from '@/components/accounting/nonprofitTax/NonprofitTaxProgress.vue'
import type { J6WorkspaceProgress } from '@/components/accounting/nonprofitTax/j6WorkspaceProgress'
import type { NonprofitTaxProgressState } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'

const route = useRoute()
const auth = useAuthStore()
const supplier = useSupplierStore()
const periodId = computed(() => Number(route.params.id))
const supplierId = computed(() => supplier.currentSupplierId)
const reloadKey = ref(0)
const canManage = computed(() => auth.can('accounting.periods.close', 'write'))
/** Proklik z průvodce uzávěrkou (`?findings=1`) rovnou spočítá zjištění podkladů. */
const showFindings = computed(() => route.query?.findings === '1')
/** `?bulk=1` otevře rovnou hromadné doplnění členění podkladů. */
const showBulk = computed(() => route.query?.bulk === '1')
let activationCount = 0

watch([periodId, supplierId], () => { reloadKey.value += 1 })
onActivated(() => { if (activationCount++ > 0) reloadKey.value += 1 })

const workspace = ref<InstanceType<typeof J6AssessmentWorkspace> | null>(null)
/** Poslední stav plochy tohoto období; během obnovy přehledu zůstává a box jen nenabízí akce. */
const progress = shallowRef<J6WorkspaceProgress | null>(null)
const progressLoading = ref(true)
const acceptance = shallowRef<AcceptanceState | null>(null)
/** Právní profil pro čtenáře: plocha ho čte s konceptem, který čtenář nemá. */
const readerProfile = shallowRef<LegalOverview | null>(null)
let extrasTicket = 0

watch([periodId, supplierId], () => {
  progress.value = null
  acceptance.value = null
  readerProfile.value = null
  extrasTicket++
}, { flush: 'sync' })
function progressChanged(state: J6WorkspaceProgress | null) {
  if (state && (state.periodId !== periodId.value || state.supplierId !== supplierId.value)) return
  const loaded = state !== null && progressLoading.value
  progressLoading.value = state === null
  if (state === null) return
  progress.value = state
  if (loaded) void loadExtras()
}
/** Údaje, které plocha nemá; po každém načtení přehledu, aby se ukázala i změna z jiné stránky. Chyba = krok zůstane neověřený. */
async function loadExtras() {
  const ticket = ++extrasTicket
  const [accepted, profile] = await Promise.allSettled([
    nonprofitDppoApi.acceptance(supplierId.value),
    canManage.value ? Promise.resolve(null) : nonprofitDppoApi.profile(supplierId.value, periodId.value),
  ])
  if (ticket !== extrasTicket) return
  acceptance.value = accepted.status === 'fulfilled' ? accepted.value : null
  readerProfile.value = profile.status === 'fulfilled' ? profile.value : null
}
const boxState = computed<Omit<NonprofitTaxProgressState, 'verification'> | null>(() => {
  const state = progress.value
  if (!state) return null
  const reader = readerProfile.value
  return {
    page: 'assessment',
    canManage: canManage.value,
    canClassify: auth.can('accounting', 'write'),
    canReadReports: auth.can('reports'),
    locked: state.locked || (reader !== null && !['open', 'closing'].includes(reader.period.status)),
    profile: state.profile ?? (reader ? (reader.latest ? 'confirmed' : 'missing') : null),
    findings: state.findings,
    draft: state.draft,
    groups: state.groups,
    preview: state.preview,
    assessment: state.assessment,
    acceptance: acceptance.value ? { accepted: acceptance.value.accepted, stale: acceptance.value.stale, canChange: acceptance.value.can_change } : null,
    filing: null,
  }
})
</script>

<template>
  <J6AssessmentWorkspace
    v-if="periodId > 0 && supplierId > 0"
    ref="workspace"
    :period-id="periodId"
    :supplier-id="supplierId"
    :can-manage="canManage"
    :reload-key="reloadKey"
    :show-findings="showFindings"
    :show-bulk="showBulk"
    @progress="progressChanged"
  >
    <template #progress>
      <NonprofitTaxProgress v-if="boxState" :key="supplierId + ':' + periodId" :period-id="periodId" :state="boxState" :signature="progress?.signature"
        :loading="progressLoading" @go="action => workspace?.goToStep(action)" />
    </template>
  </J6AssessmentWorkspace>
</template>
