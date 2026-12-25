<script setup lang="ts">
import { computed, onActivated, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { nonprofitDppoApi } from '@/api/nonprofitDppo'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6HistoryHead } from '@/api/nonprofitTaxJ6Types'
import type { AcceptanceState, LegalOverview } from '@/api/nonprofitDppoTypes'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import J6AssessmentWorkspace from '@/components/accounting/nonprofitTax/J6AssessmentWorkspace.vue'
import { nonprofitDppoReturnBlock } from '@/components/accounting/nonprofitDppo/nonprofitDppoStatus'
import NonprofitTaxProgress from '@/components/accounting/nonprofitTax/NonprofitTaxProgress.vue'
import type { J6WorkspaceProgress } from '@/components/accounting/nonprofitTax/j6WorkspaceProgress'
import type { NonprofitTaxProgressState } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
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

/** `?verify=1`: odkaz z DPPO, uzávěrky nebo pozdějšího roku ví, že potvrzená revize nemusí platit. Vyřešený příznak z adresy zmizí. */
const verifyRequested = computed(() => route.query?.verify === '1')
function verifyDone() {
  if (verifyRequested.value) void router.replace({ query: { ...route.query, verify: undefined } })
}
const previewBlocked = ref(false)
/** Poslední načtená revize období; výpadek přehledu ji nesmaže. */
let knownRevision: number | null = null

let activationCount = 0

watch([periodId, supplierId], () => { reloadKey.value += 1 })
onActivated(() => { if (activationCount++ > 0) reloadKey.value += 1 })

const workspace = ref<InstanceType<typeof J6AssessmentWorkspace> | null>(null)
/** Poslední stav plochy tohoto období; během obnovy přehledu zůstává a box jen nenabízí akce. */
const progress = shallowRef<J6WorkspaceProgress | null>(null)
const progressLoading = ref(true)
const acceptance = shallowRef<AcceptanceState | null>(null)
/** Právní profil období: formulář přiznání pro akceptaci, u čtenáře i stav profilu (plocha ho čte s konceptem, který čtenář nemá). */
const legal = shallowRef<LegalOverview | null>(null)
const legalFailed = ref(false)
const periodLocked = (profile: LegalOverview) => !['open', 'closing'].includes(profile.period.status)
/** Revize profilu, se kterou se načetl přehled (null = bez profilu, undefined = zatím nepřečtená), a jestli bylo období uzavřené. Mění je jen nový přehled, ne návrat. */
const overviewProfile = ref<number | null>()
const overviewLocked = ref(false)
/** Profil se potvrdil nebo období otevřelo či uzavřelo jinde a přehled plochy o něm ještě neví: jeho stav i dřívější ověření aktuálnosti jsou neznámé. */
const profileOutdated = computed(() => canManage.value && legal.value !== null && overviewProfile.value !== undefined
  && ((legal.value.latest?.id ?? null) !== overviewProfile.value || periodLocked(legal.value) !== overviewLocked.value))
/** Hlava historie po návratu na stránku, liší-li se od načteného přehledu: revize nebo její shoda s profilem se změnily jinde. */
const returnedHead = shallowRef<J6HistoryHead | null>(null)
/** Poslední návrat, při kterém se hlava historie nenačetla (0 = načetla): shoda revize je do dalšího čtení neověřená. */
const headUnread = ref(0)
let extrasTicket = 0, returnTicket = 0

watch([periodId, supplierId], () => {
  progress.value = null
  acceptance.value = null
  legal.value = null
  legalFailed.value = false
  overviewProfile.value = undefined
  returnedHead.value = null
  headUnread.value = 0
  returnTicket++
  previewBlocked.value = false
  knownRevision = null
  extrasTicket++
}, { flush: 'sync' })
function progressChanged(state: J6WorkspaceProgress | null) {
  if (state && (state.periodId !== periodId.value || state.supplierId !== supplierId.value)) return
  const loaded = state !== null && progressLoading.value
  progressLoading.value = state === null
  if (state === null) return
  // Odvolání nebo nová revize: té staré se odkaz už netýká. Samotný náhled nestačí, dá se zahodit.
  progress.value = state
  if (state.assessment) {
    const { status, revision } = state.assessment
    if (status === 'withdrawn' || (knownRevision !== null && knownRevision !== revision)) verifyDone()
    knownRevision = revision
  }
  if (loaded) {
    overviewProfile.value = undefined
    returnedHead.value = null
    headUnread.value = 0
    returnTicket++
  }
  if (loaded) void loadExtras()
}
/** Údaje, které plocha nemá; po každém načtení přehledu, aby se ukázala i změna z jiné stránky. Chyba = krok zůstane neověřený. */
async function loadExtras(returned = false) {
  const ticket = ++extrasTicket
  const supplierNow = supplierId.value
  // Načtený profil platí, dokud nepřijde nový: bez něj by uzavřené období čtenáře na chvíli vypadalo jako otevřené.
  if (!returned) acceptance.value = null
  let profileRead = false
  try {
    const profile = await nonprofitDppoApi.profile(supplierNow, periodId.value)
    if (ticket !== extrasTicket) return
    // Bez dřívějšího čtení není revizi s čím porovnat, jistá je jen změna z nepotvrzeného profilu.
    if (overviewProfile.value === undefined) {
      overviewProfile.value = returned && progress.value?.profile === 'missing' ? null : profile.latest?.id ?? null
      overviewLocked.value = periodLocked(profile)
    }
    legal.value = profile
    legalFailed.value = false
    profileRead = true
    // Akceptace se vede zvlášť pro každý formulář: bez kódu by server vrátil akceptaci staršího.
    const form = nonprofitDppoReturnBlock(profile.capabilities) ? null : profile.capabilities.form_manifest?.form_code
    if (!form) return void (acceptance.value = null)
    const accepted = await nonprofitDppoApi.acceptance(supplierNow, form)
    if (ticket === extrasTicket) acceptance.value = accepted
  } catch {
    // Nenačtený údaj je null, tedy neověřený. Výpadek samotné akceptace nesmí zahodit právě načtený profil.
    if (ticket !== extrasTicket) return
    acceptance.value = null
    // Po návratu zůstává poslední načtený profil, příští návrat ho porovná znovu.
    if (profileRead || (returned && legal.value)) return
    legal.value = null
    legalFailed.value = true
  }
}
// Profil i akceptace se potvrzují na obrazovce DPPO, třeba v jiné záložce. Celý přehled se kvůli novému profilu načte
// znovu, jen když není otevřený koncept s rozepsanými údaji; jinak Postup řekne, že je potřeba obnovit.
// Kdo koncept nemá, vidí profil rovnou z nového čtení.
useReturnRefresh(async () => {
  if (progressLoading.value) return
  const place = supplierId.value + ':' + periodId.value, ticket = ++returnTicket
  const [, head] = await Promise.all([loadExtras(true),
    nonprofitTaxJ6Api.history(supplierId.value, periodId.value, null, 1).then(page => page.head, () => null)])
  if (ticket !== returnTicket || place !== supplierId.value + ':' + periodId.value || progressLoading.value) return
  const shown = progress.value?.head
  if (!shown) return
  headUnread.value = head ? 0 : ticket
  const moved = head !== null && (head.assessment_id !== shown.assessment_id || JSON.stringify(head.legal_status) !== JSON.stringify(shown.legal_status))
  // Bez vlastního konceptu není o co přijít, přehled se načte celý.
  if ((moved && !canManage.value) || ((moved || profileOutdated.value) && progress.value?.draft === 'none')) return void (reloadKey.value += 1)
  if (head) returnedHead.value = moved ? head : null
})
const boxState = computed<Omit<NonprofitTaxProgressState, 'verification'> | null>(() => {
  const state = progress.value
  if (!state) return null
  const profile = legal.value, moved = returnedHead.value
  // Kdo nemá koncept, pozná uzavřené období jen z profilu. Bez něj by box nabízel, co server odmítne.
  if (!canManage.value && !profile) return null
  const conflict = (moved ?? state.head).legal_status.conflict
  return {
    page: 'assessment',
    canManage: canManage.value,
    canClassify: auth.can('accounting', 'write'),
    canReadReports: auth.can('reports'),
    canFinalizeReturn: auth.can('reports.finalize', 'write'),
    // Po návratu platí stav období z nového čtení, přehled ho mohl znát ještě uzavřené.
    locked: profileOutdated.value ? periodLocked(profile!) : state.locked || (profile !== null && periodLocked(profile)),
    profile: profileOutdated.value || moved?.legal_status.unprovable ? 'outdated' : state.profile ?? (profile && !canManage.value ? (!profile.latest ? 'missing' : state.head.legal_status.unprovable ? 'unavailable' : 'confirmed') : null),
    profileRevision: profile?.latest?.id ?? null,
    findings: state.findings,
    // Vlastní koncept se posuzoval proti dřívějšímu profilu; dokud se přehled neobnoví, nic nedokládá.
    draft: (moved || profileOutdated.value) && state.draft !== 'none' ? null : state.draft,
    groups: state.groups,
    preview: state.preview,
    assessment: state.assessment && { ...state.assessment, manual: moved ? moved.legal_status.manual : state.assessment.manual,
      profileConflict: headUnread.value && conflict === false ? null : conflict,
      rejected: verifyRequested.value || state.assessment.rejected || (moved !== null && moved.assessment_id !== state.head.assessment_id) },
    acceptance: acceptance.value ? { accepted: acceptance.value.accepted, stale: acceptance.value.stale, canChange: acceptance.value.can_change } : null,
    returnBlock: profile ? nonprofitDppoReturnBlock(profile.capabilities) : null,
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
    :preview-blocked="previewBlocked"
    @progress="progressChanged"
  >
    <template #progress>
      <NonprofitTaxProgress v-if="boxState" :key="supplierId + ':' + periodId" :period-id="periodId" :state="boxState" :signature="progress?.signature + (profileOutdated ? ':profile' + legal?.latest?.id + legal?.period.status : '') + (returnedHead ? JSON.stringify(returnedHead) : '') + (headUnread ? ':head' + headUnread : '')"
        :loading="progressLoading" @go="action => workspace?.goToStep(action)" @open="place => workspace?.openStep(place)" @preview-blocked="blocked => previewBlocked = blocked" @verified="verifyDone" />
      <p v-else-if="legalFailed" role="alert" data-test="progress-unavailable" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ t('nonprofitTaxProgress.loadFailed') }}</p>
    </template>
  </J6AssessmentWorkspace>
</template>
