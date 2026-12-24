<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import { closingApi } from '@/api/closing'
import { apiErrorMessage } from '@/api/errors'
import CollapsibleSection from '@/components/ui/CollapsibleSection.vue'
import StepList, { type StepListItem } from '@/components/ui/StepList.vue'
import { ICONS, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { useIsPhone } from '@/composables/useIsPhone'
import {
  currentStepIndex, nonprofitTaxSteps, verificationStep,
  type NonprofitTaxProgressState, type NonprofitTaxStep, type NonprofitTaxStepAction, type NonprofitTaxStepKey, type NonprofitTaxStepNote, type NonprofitTaxVerification,
} from './nonprofitTaxSteps'

/**
 * Box „Postup“ (#402 bod 7): kde uživatel v daňovém posouzení a DPPO je a co má udělat teď. Stav dodá stránka z toho, co už
 * načetla; box sám volá jen kontrolu aktuálnosti, a to na tlačítko.
 */
const props = defineProps<{
  periodId: number
  state: Omit<NonprofitTaxProgressState, 'verification'>
  /** Změna podkladů, revize nebo konceptu: výsledek ověření už neplatí. */
  signature?: string
  /** Stránka stav právě obnovuje: box ukazuje poslední známý a akce nenabízí. */
  loading?: boolean
  /** Stránka přiznání, když už ho jde dokončit. */
  returnLink?: RouteLocationRaw
}>()
/** Krok, který se dělá na této stránce; ostatní vedou odkazem na druhou. */
const emit = defineEmits<{ go: [action: NonprofitTaxStepAction] }>()
const { t, te, locale } = useI18n()

const verification = ref<NonprofitTaxVerification | null>(null)
const verifying = ref(false)
const verifyError = ref('')
/** Výsledek, který nepatří k žádnému kroku (smíšené rámce, období bez posouzení). */
const banner = ref('')
let ticket = 0
function resetVerification() {
  ticket++
  verification.value = null
  verifying.value = false
  verifyError.value = ''
  banner.value = ''
}
watch(() => [props.periodId, props.signature, props.state.page], resetVerification)

function findingText(code: string): string {
  // Šablony místo skládání řetězců: podle nich mapa překladů pozná, že trasa potřebuje i prostor `checks`.
  if (te(`checks.nonprofit_tax_findings.${code}`)) return t(`checks.nonprofit_tax_findings.${code}`)
  return te(`nonprofitTax.findings.${code}`) ? t(`nonprofitTax.findings.${code}`) : code
}
function codes(value: unknown): string[] {
  if (!Array.isArray(value)) return []
  return [...new Set(value.map(item => (item as { code?: unknown } | null)?.code).filter((code): code is string => typeof code === 'string'))]
}
async function verify() {
  if (verifying.value) return
  resetVerification()
  const current = ticket
  verifying.value = true
  try {
    const { value } = await closingApi.checkFindings(props.periodId, 'nonprofit_tax_assessment')
    if (current !== ticket) return
    const result = (value ?? {}) as { applicable?: boolean; complete?: boolean; findings?: unknown; warnings?: unknown }
    if (result.applicable === false) { banner.value = t('nonprofitTaxProgress.notRequired'); return }
    // Nedokončená kontrola bez nálezů není potvrzení aktuálnosti.
    if (result.complete !== true && codes(result.findings).length === 0) { verifyError.value = t('nonprofitTaxProgress.checkFailed'); return }
    const next: NonprofitTaxVerification = { at: new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit' }).format(new Date()),
      dimensions: [], profile: [], assessment: [], warnings: codes(result.warnings) }
    let mixed = false
    for (const code of codes(result.findings)) {
      const step = verificationStep(code)
      if (step === 'mixed') { mixed = true; banner.value = findingText(code) }
      else next[step].push(findingText(code))
    }
    // Smíšené rámce server dál neposuzuje: o aktuálnosti revize výsledek nic neříká.
    if (!mixed) verification.value = next
  } catch (error) {
    if (current !== ticket) return
    if ((error as { response?: { status?: number } })?.response?.status === 404) banner.value = t('nonprofitTaxProgress.notRequired')
    else verifyError.value = apiErrorMessage(error)
  } finally {
    if (current === ticket) verifying.value = false
  }
}

const steps = computed(() => nonprofitTaxSteps({ ...props.state, verification: verification.value }))
function noteText(note: NonprofitTaxStepNote | null): string {
  if (!note) return ''
  if ('text' in note) return note.text
  const key = 'nonprofitTaxProgress.notes.' + note.code
  return note.count !== undefined ? t(key, note.params ?? {}, note.count) : t(key, note.params ?? {})
}
function describe(step: NonprofitTaxStep): string {
  const extra = step.key === 'assessment' ? (verification.value?.warnings ?? []).map(code => te(`checks.nonprofit_tax_warning.${code}`) ? t(`checks.nonprofit_tax_warning.${code}`) : code) : []
  return [noteText(step.note), ...extra, step.who ? t('nonprofitTaxProgress.who.' + step.who) : ''].filter(Boolean).join(' · ')
}
const items = computed<StepListItem<NonprofitTaxStepKey>[]>(() => steps.value.map(step => ({
  key: step.key, label: t('nonprofitTaxProgress.steps.' + step.key), status: step.status,
  statusLabel: t('nonprofitTaxProgress.status.' + step.status), note: describe(step),
})))
const actionOf = computed(() => new Map(steps.value.map(step => [step.key, step.action])))
const current = computed(() => currentStepIndex(steps.value))

const DPPO_ACTIONS: ReadonlySet<NonprofitTaxStepAction> = new Set(['profile', 'acceptance', 'readiness', 'readinessIssues', 'filing'])
/** Odkaz na druhou stránku se stejným obdobím; null = krok se dělá tady. */
function linkOf(action: NonprofitTaxStepAction): RouteLocationRaw | null {
  if (action === 'filing' && props.returnLink) return props.returnLink
  const onDppo = DPPO_ACTIONS.has(action)
  if (onDppo === (props.state.page === 'dppo')) return null
  // Profil, který server odmítl použít, by druhá stránka bez ověření připravenosti ukázala jako hotový a poslala zpět.
  const rejected = action === 'profile' && props.state.profileRevision !== null && (props.state.profile === 'unavailable' || (verification.value?.profile.length ?? 0) > 0)
  return onDppo ? { name: 'accounting-nonprofit-dppo', query: { period: String(props.periodId), ...(rejected ? { rejected_profile: String(props.state.profileRevision) } : {}) } }
    : { name: 'accounting-nonprofit-tax', params: { id: String(props.periodId) }, ...(action === 'findings' ? { query: { findings: '1' } } : {}) }
}
/** Stejné ikony jako u týchž akcí na stránce; přechod jinam má šipku. */
const ACTION_ICON: Partial<Record<NonprofitTaxStepAction, keyof typeof ICONS>> = {
  verify: 'cycle', count: 'cycle', findings: 'eye', decisions: 'eye', preview: 'eye', openDraft: 'plus', restore: 'uturn', confirm: 'check', readiness: 'search',
}
/** Krok „udělat teď“ má plnohodnotné tlačítko, ať se dělá tady, nebo na druhé stránce. */
function buttonClass(status: StepListItem['status'], action: NonprofitTaxStepAction): string {
  return 'whitespace-nowrap ' + (status === 'todo' ? btnOutline(action === 'confirm' ? 'success' : 'primary') : btnOutlineSm('neutral'))
}
function run(action: NonprofitTaxStepAction) {
  if (action === 'verify') void verify()
  else emit('go', action)
}
function actionLabel(action: NonprofitTaxStepAction): string {
  if (action === 'verify' && verifyError.value) return t('nonprofitTaxProgress.actions.retry')
  if (action === 'filing' && props.state.page === 'dppo') return t(props.returnLink ? 'nonprofitDppo.openFiling' : 'nonprofitTaxProgress.actions.filingState')
  return t('nonprofitTaxProgress.actions.' + action)
}

/** Na telefonu je box sbalený a nadpis nese aktuální krok. */
const isPhone = useIsPhone()
const title = computed(() => {
  const step = items.value[current.value]
  if (!isPhone.value || !step) return t('nonprofitTaxProgress.title')
  return t('nonprofitTaxProgress.stepOf', { step: current.value + 1, total: items.value.length }) + ' ' + step.label + (step.note ? ' · ' + step.note : '')
})
</script>

<template>
  <CollapsibleSection :key="String(isPhone)" data-test="nonprofit-tax-progress" variant="card" :title="title" :default-open="!isPhone" :aria-busy="loading || undefined">
   <div class="space-y-3">
    <p v-if="banner" role="status" data-test="progress-banner" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ banner }}</p>
    <p v-if="verifyError" role="alert" data-test="progress-error" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ verifyError }}</p>
    <StepList :steps="items" :numbered="state.page !== 'dppo'">
      <template #action="{ step }">
        <template v-for="action in [actionOf.get(step.key)]" :key="action ?? ''">
          <template v-if="action">
            <RouterLink v-if="linkOf(action)" :to="linkOf(action)!" :data-action="action" :class="buttonClass(step.status, action)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS[ACTION_ICON[action] ?? 'chevronRight']" /></svg>{{ actionLabel(action) }}</RouterLink>
            <button v-else type="button" :data-action="action" :class="buttonClass(step.status, action)" :disabled="loading || (action === 'verify' && verifying)" @click="run(action)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS[ACTION_ICON[action] ?? 'chevronRight']" /></svg>{{ action === 'verify' && verifying ? t('nonprofitTaxProgress.verifying') : actionLabel(action) }}
            </button>
          </template>
        </template>
      </template>
    </StepList>
   </div>
  </CollapsibleSection>
</template>
