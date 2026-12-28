<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { fiscalPeriodFromQuery } from '@/composables/useReportPeriodQuery'
import type { ReadinessStep } from '@/api/nonprofitDppoTypes'
import NonprofitDppoWorkspace from '@/components/accounting/nonprofitDppo/NonprofitDppoWorkspace.vue'
import { SOURCES_INCOMPLETE_CODE, firstFailedStep } from '@/components/accounting/nonprofitDppo/nonprofitDppoNextStep'
import type { NonprofitDppoStatus } from '@/components/accounting/nonprofitDppo/nonprofitDppoStatus'
import NonprofitTaxProgress from '@/components/accounting/nonprofitTax/NonprofitTaxProgress.vue'
import { currentStepIndex, NONPROFIT_DPPO_STEPS, nonprofitTaxAssessmentState, nonprofitTaxSteps, type NonprofitDppoStepKey, type NonprofitTaxProgressState, type NonprofitTaxStepKey } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'
const supplier = useSupplierStore(), auth = useAuthStore(), route = useRoute(), router = useRouter(), { locale } = useI18n()
// Odkaz z daňového posouzení J6 předvybere jeho období (?period=ID).
const initialPeriod = computed(() => Number(route.query.period) || 0)
// Odkaz z daně z příjmů bez známého období nese jen účetní rok (?year=); na období ho převede plocha po načtení seznamu.
const initialYear = computed(() => fiscalPeriodFromQuery(route.query.year) ?? 0)
const id = computed(() => Number(supplier.currentSupplierId))
// Vybrané období se drží v adrese, aby další proklik na jiné (i dřív otevřené) období změnu poznal.
let changes: Record<string, string | undefined> = {}, syncing = false
/** Období a krok se mění i spolu: dvě přepsání adresy po sobě by si první změnu zahodila, proto se sloučí a jdou popořadě. */
async function syncQuery(change: Record<string, string | undefined>) {
  Object.assign(changes, change)
  if (syncing) return
  syncing = true
  await nextTick()
  while (Object.keys(changes).length) {
    const query = { ...route.query, ...changes }
    changes = {}
    for (const key of Object.keys(query)) if (query[key] === undefined) delete query[key]
    if (Object.keys(query).length !== Object.keys(route.query).length || Object.keys(query).some(key => query[key] !== route.query[key])) await router.replace({ query })
    await nextTick()
  }
  syncing = false
  step.value = linkedStep()
}
const isStep = (key: unknown): key is NonprofitDppoStepKey => (NONPROFIT_DPPO_STEPS as readonly unknown[]).includes(key)
const linkedStep = () => isStep(route.query.step) ? route.query.step : null
/** Otevřený krok se drží v adrese jako období: odkaz ho otevře a návrat na stránku ho neztratí. Bez něj se ukazuje krok na řadě. */
const step = ref(linkedStep())
// Vlastní zápis do adresy dobíhá se zpožděním; mezitím platí krok, který uživatel vidí.
watch(() => route.query.step, () => { if (!syncing) step.value = linkedStep() })
function stepChanged(key: NonprofitDppoStepKey | null) { step.value = key; void syncQuery({ step: key ?? undefined }) }
const canManage = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('accounting.periods.close', 'write')))
const canEditReturn = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('reports', 'write')))
const canWriteAccounting = computed(() => auth.can('accounting', 'write'))
const canReadReports = computed(() => auth.can('reports', 'read'))
const canCreatePeriod = computed(() => auth.can('accounting.periods.manage', 'write'))

const workspace = ref<InstanceType<typeof NonprofitDppoWorkspace> | null>(null)
const status = shallowRef<NonprofitDppoStatus | null>(null)
/** Revize profilu, kterou ověření připravenosti už přijalo; platí i po novém načtení. */
const verifiedProfile = ref(0)
function statusChanged(next: NonprofitDppoStatus) {
  status.value = next
  if (next.profile && next.readiness.steps.some(step => step.step === 'legal_profile' && step.status === 'ok')) verifiedProfile.value = next.profile.id
}

function problemStep(step: ReadinessStep): 'profile' | 'dimensions' | 'assessment' | 'readiness' {
  if (step.step === 'legal_profile') return 'profile'
  // Údaje přiznání vlastní krok nemají, řeší se u připravenosti.
  if (step.step === 'return_data') return 'readiness'
  return step.code === SOURCES_INCOMPLETE_CODE ? 'dimensions' : 'assessment'
}
function money(amount: number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK', maximumFractionDigits: Number.isInteger(amount) ? 0 : 2 }).format(amount) }
const boxState = computed<Omit<NonprofitTaxProgressState, 'verification'> | null>(() => {
  const s = status.value
  // Bez načteného profilu stránka nemá panely, které by kroky otevřely; chybu ukazuje sama.
  if (!s?.period || s.loading || s.profileError) return null
  // Období v jiném účetním rámci: postup pro neziskové organizace se ho netýká, důvod píše stránka.
  if (s.returnBlock?.code === 'nonprofit_legal_profile_framework_required') return null
  // Odkaz z posouzení nese revizi profilu, kterou server odmítl; nová revize nebo ověřený profil ho přebije.
  const rejected = s.profile !== null && Number(route.query.rejected_profile) === s.profile.id && verifiedProfile.value !== s.profile.id
  const failed = firstFailedStep(s.readiness.steps)
  return {
    page: 'dppo',
    outdated: s.outdated,
    canManage: canManage.value,
    canClassify: canWriteAccounting.value,
    canReadReports: canReadReports.value,
    canFinalizeReturn: auth.can('reports.finalize', 'write'),
    locked: !['open', 'closing'].includes(s.period.status),
    profile: !s.profile ? 'missing' : rejected || (s.assessment?.legal_status?.unprovable && !s.readiness.calculationReady) ? 'unavailable' : 'confirmed',
    profileRevision: s.profile?.id ?? null,
    returnBlock: s.returnBlock,
    findings: null,
    draft: null,
    groups: { state: 'none' },
    preview: false,
    assessment: s.assessment && nonprofitTaxAssessmentState(s.assessment),
    acceptance: s.acceptance && !s.acceptanceError ? { accepted: s.acceptance.accepted, stale: s.acceptance.stale, canChange: s.acceptance.can_change } : null,
    filing: { checked: s.readiness.checked, reload: s.readiness.reload, calculationReady: s.readiness.calculationReady && !s.readiness.reload, ready: s.filingReady, finalized: s.finalized, acceptanceHelps: s.acceptanceHelps, savings: s.savings, savingsFailed: s.savingsFailed,
      reduction: s.reduction === null ? null : s.reduction > 0 ? money(s.reduction) : '',
      savingsUsed: s.savingsUsed && { used: money(s.savingsUsed.used / 100), remaining: s.savingsUsed.remaining > 0 ? money(s.savingsUsed.remaining / 100) : '' },
      problem: failed ? problemStep(failed) : null },
  }
})
const steps = computed(() => boxState.value ? nonprofitTaxSteps({ ...boxState.value, verification: null }) : [])
/** Hlavní akce plochy se řídí přímo krokem ze seznamu, aby si neprotiřečily. */
const stepTodo = computed(() => {
  const todo = steps.value.find(item => item.status === 'todo')
  return todo?.key === 'profile' || todo?.key === 'assessment' ? todo.key : null
})
const readinessWaits = computed(() => ['waiting', 'unavailable'].includes(steps.value.find(item => item.key === 'readiness')?.status ?? ''))
let last: NonprofitDppoStepKey | null = null
/** Krok na řadě; dokud plocha drží zastaralé údaje, zůstává poslední známý, aby rozepsaný formulář nezmizel. */
const currentStep = computed(() => {
  if (!status.value || status.value.loading) return 'loading'
  if (!steps.value.length) return null
  const key = steps.value[currentStepIndex(steps.value)]!.key
  if (!status.value.outdated && isStep(key)) last = key
  return last ?? 'profile'
})
function select(key: NonprofitTaxStepKey) { if (isStep(key)) workspace.value?.openStep(key) }
</script>
<template>
  <NonprofitDppoWorkspace v-if="id" ref="workspace" :key="id" :supplier="id" :can-manage="canManage" :can-edit-return="canEditReturn" :can-write-accounting="canWriteAccounting" :can-read-reports="canReadReports" :can-create-period="canCreatePeriod" :initial-period="initialPeriod" :initial-year="initialYear" :step-todo="stepTodo" :readiness-waits="readinessWaits" :current-step="currentStep" :step="step" @step="stepChanged" @period="period => syncQuery({ period: String(period), year: undefined })" @status="statusChanged">
    <template #progress="{ selected }">
      <NonprofitTaxProgress v-if="boxState && status?.period" :key="status.period.id" :period-id="status.period.id" :state="boxState" :loading="status.locked" :selected="selected ?? undefined" :unsaved="status.unsaved" @select="select" />
    </template>
  </NonprofitDppoWorkspace>
</template>
