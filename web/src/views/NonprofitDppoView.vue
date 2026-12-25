<script setup lang="ts">
import { computed, ref, shallowRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { reportYearFromQuery } from '@/composables/useReportPeriodQuery'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { ReadinessStep } from '@/api/nonprofitDppoTypes'
import type { J6AssessmentHistoryPage } from '@/api/nonprofitTaxJ6Types'
import NonprofitDppoWorkspace from '@/components/accounting/nonprofitDppo/NonprofitDppoWorkspace.vue'
import { SOURCES_INCOMPLETE_CODE } from '@/components/accounting/nonprofitDppo/nonprofitDppoNextStep'
import type { NonprofitDppoStatus } from '@/components/accounting/nonprofitDppo/nonprofitDppoStatus'
import NonprofitTaxProgress from '@/components/accounting/nonprofitTax/NonprofitTaxProgress.vue'
import { nonprofitTaxSteps, type NonprofitTaxProgressState, type NonprofitTaxStepAction, type NonprofitTaxStepPlace } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'
const supplier = useSupplierStore(), auth = useAuthStore(), route = useRoute(), router = useRouter()
// Odkaz z daňového posouzení J6 předvybere jeho období (?period=ID).
const initialPeriod = computed(() => Number(route.query.period) || 0)
// Odkaz z daně z příjmů bez známého období nese jen účetní rok (?year=); na období ho převede plocha po načtení seznamu.
const initialYear = computed(() => reportYearFromQuery(route.query.year) ?? 0)
const id = computed(() => Number(supplier.currentSupplierId))
// Vybrané období se drží v adrese, aby další proklik na jiné (i dřív otevřené) období změnu poznal.
function syncPeriod(period: number) {
  const { year, ...query } = route.query
  if (Number(query.period) !== period || year !== undefined) void router.replace({ query: { ...query, period: String(period) } })
}
const canManage = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('accounting.periods.close', 'write')))
const canEditReturn = computed(() => Boolean(auth.user && auth.csrfToken && auth.can('reports', 'write')))
const canWriteAccounting = computed(() => auth.can('accounting', 'write'))
const canReadReports = computed(() => auth.can('reports', 'read'))
const canCreatePeriod = computed(() => auth.can('accounting.periods.manage', 'write'))

const workspace = ref<InstanceType<typeof NonprofitDppoWorkspace> | null>(null)
const status = shallowRef<NonprofitDppoStatus | null>(null)
/** Potvrzení daňového posouzení období; plocha DPPO ho nečte. null = neznámé (načítá se nebo selhalo). */
const head = shallowRef<J6AssessmentHistoryPage['head'] | null>(null)
let headFor = ''
let headTicket = 0
/** Revize a stav posouzení z prvního čtení po načtení plochy; jiná znamená, že údaje plochy už neplatí. */
let headSeen = ''
async function loadHead() {
  const current = status.value
  const ticket = ++headTicket
  if (!current?.period) return
  try {
    const page = await nonprofitTaxJ6Api.history(current.supplier, current.period.id, null, 1)
    if (ticket !== headTicket) return
    const seen = [page.head.assessment_id, page.head.revision_no, page.head.status].join(':')
    if (headSeen && headSeen !== seen) workspace.value?.outsideChanged()
    headSeen = seen
    head.value = page.head
  } catch {
    if (ticket === headTicket) head.value = null
  }
}
/** Revize profilu, kterou ověření připravenosti už přijalo; platí i po novém načtení. */
const verifiedProfile = ref(0)
/** Hlava se čte s každým novým načtením údajů období a s každým ověřením připravenosti, ať se neukazuje dřívější stav. */
function statusChanged(next: NonprofitDppoStatus) {
  const previous = status.value
  if (next.profile && next.readiness.steps.some(step => step.step === 'legal_profile' && step.status === 'ok')) verifiedProfile.value = next.profile.id
  status.value = next
  const key = next.period ? next.supplier + ':' + next.period.id : ''
  const changed = key !== headFor
  // Ani hlava téhož období nepřežije nové načtení: posouzení se mezitím mohlo odvolat.
  if (changed || next.loading) {
    headFor = key
    headTicket++
    headSeen = ''
    head.value = null
  }
  if (!next.loading && (changed || previous?.loading || (next.readiness.checked && !previous?.readiness.checked))) void loadHead()
}
// Posouzení se mezitím mohlo potvrdit nebo odvolat v jiné záložce.
useReturnRefresh(() => { if (status.value && !status.value.loading) void loadHead() })

function problemStep(step: ReadinessStep): 'profile' | 'dimensions' | 'assessment' {
  if (step.step === 'legal_profile') return 'profile'
  return step.code === SOURCES_INCOMPLETE_CODE ? 'dimensions' : 'assessment'
}
const boxState = computed<Omit<NonprofitTaxProgressState, 'verification'> | null>(() => {
  const s = status.value
  // Bez načteného profilu stránka nemá karty, na které by tlačítka vedla; chybu ukazuje sama.
  if (!s?.period || s.loading || s.profileError || s.outdated) return null
  // Období v jiném účetním rámci: postup pro neziskové organizace se ho netýká, důvod píše stránka.
  if (s.returnBlock?.code === 'nonprofit_legal_profile_framework_required') return null
  const legalStep = s.readiness.steps.find(step => step.step === 'legal_profile')
  // Odkaz z posouzení nese revizi profilu, kterou server odmítl; nová revize nebo ověřený profil ho přebije.
  const rejected = s.profile !== null && Number(route.query.rejected_profile) === s.profile.id && verifiedProfile.value !== s.profile.id
  // Server umí vrátit víc selhaných kroků; profil je první krok postupu, bez něj posouzení založit nejde.
  const failed = legalStep?.status === 'failed' ? legalStep : s.readiness.steps.find(step => step.status === 'failed')
  return {
    page: 'dppo',
    canManage: canManage.value,
    canClassify: canWriteAccounting.value,
    canReadReports: canReadReports.value,
    canFinalizeReturn: auth.can('reports.finalize', 'write'),
    locked: !['open', 'closing'].includes(s.period.status),
    profile: !s.profile ? 'missing' : rejected ? 'unavailable' : 'confirmed',
    profileRevision: s.profile?.id ?? null,
    returnBlock: s.returnBlock,
    findings: null,
    draft: null,
    groups: { state: 'none' },
    preview: false,
    assessment: head.value ? { revision: head.value.revision_no, status: head.value.status, conversionRequired: false, sameSources: null } : null,
    acceptance: s.acceptance && !s.acceptanceError ? { accepted: s.acceptance.accepted, stale: s.acceptance.stale, canChange: s.acceptance.can_change } : null,
    filing: { checked: s.readiness.checked, calculationReady: s.readiness.calculationReady, ready: s.filingReady, finalized: s.finalized, acceptanceHelps: s.acceptanceHelps,
      // Údaje přiznání (return_data) nemají v boxu vlastní krok, důvod ukazuje karta připravenosti.
      problem: failed && failed.step !== 'return_data' ? { step: problemStep(failed), text: failed.message ?? failed.code ?? '' } : null },
  }
})
/** Připravené přiznání se dělá na své stránce, karta tady na něj jen odkazuje. */
const returnLink = computed(() => status.value?.filingReady && status.value.period
  ? { name: 'reports-income-tax', query: { type: 'po', year: String(status.value.period.fiscal_year), tab: 'nahled' } } : undefined)
/** Hlavní akce plochy se řídí přímo krokem boxu, aby si neprotiřečily. */
const stepTodo = computed(() => {
  const todo = boxState.value && nonprofitTaxSteps({ ...boxState.value, verification: null }).find(step => step.status === 'todo')
  return todo?.key === 'profile' || todo?.key === 'assessment' ? todo.key : null
})
/** Klik na krok jen ukáže jeho kartu, nic nespustí. */
function showCard(place: NonprofitTaxStepPlace) {
  if (place === 'profile' || place === 'filing') workspace.value?.focusCard(place)
}
function goToCard(action: NonprofitTaxStepAction) {
  if (action === 'profile') workspace.value?.focusCard('profile')
  if (action === 'readiness' || action === 'readinessIssues') workspace.value?.focusCard('readiness')
  // Karta před prvním ověřením vlastní tlačítko nemá, proto ověření spustí rovnou krok.
  if (action === 'readiness') void workspace.value?.checkReadiness()
  // Bez načtené akceptace vede krok na kartu, kde jde čtení zopakovat.
  if (action === 'acceptance' && status.value?.acceptance && !status.value.acceptanceError) workspace.value?.openAcceptance()
  else if (action === 'acceptance' || action === 'filing') workspace.value?.focusCard('filing')
}
</script>
<template>
  <NonprofitDppoWorkspace v-if="id" ref="workspace" :key="id" :supplier="id" :can-manage="canManage" :can-edit-return="canEditReturn" :can-write-accounting="canWriteAccounting" :can-read-reports="canReadReports" :can-create-period="canCreatePeriod" :initial-period="initialPeriod" :initial-year="initialYear" :step-todo="stepTodo" @period="syncPeriod" @status="statusChanged">
    <template #progress>
      <NonprofitTaxProgress v-if="boxState && status?.period" :key="status.period.id" :period-id="status.period.id" :state="boxState" :loading="status.locked" :return-link="returnLink" @go="goToCard" @open="showCard" />
    </template>
  </NonprofitDppoWorkspace>
</template>
