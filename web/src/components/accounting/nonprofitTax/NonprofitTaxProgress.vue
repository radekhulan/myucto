<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import { closingApi } from '@/api/closing'
import { apiErrorMessage } from '@/api/errors'
import CollapsibleSection from '@/components/ui/CollapsibleSection.vue'
import StepList, { type StepListItem } from '@/components/ui/StepList.vue'
import { ICONS, btnOutlineSmWrap } from '@/components/ui/buttonStyles'
import { useIsPhone } from '@/composables/useIsPhone'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { priorYearLabel, useNonprofitTaxFindingText, type NonprofitTaxPriorYear } from '../nonprofitTaxFindingText'
import {
  currentStepIndex, nonprofitTaxSteps, nonprofitTaxStepPlace, verificationStep,
  type NonprofitDppoStepKey, type NonprofitTaxProgressState, type NonprofitTaxStep, type NonprofitTaxStepAction, type NonprofitTaxStepKey, type NonprofitTaxStepNote, type NonprofitTaxStepPlace, type NonprofitTaxVerification,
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
  /** Jen DPPO: krok otevřený v panelu vedle a kroky s rozepsaným formulářem. */
  selected?: NonprofitTaxStepKey
  unsaved?: readonly NonprofitTaxStepKey[]
}>()
/**
 * Na daňovém posouzení `go` = udělat krok a `open` = jen ukázat jeho místo, ostatní kroky vedou odkazem na DPPO.
 * Na DPPO má každý krok svůj panel i s akcí: klik ho otevře (`select`) a tlačítka v seznamu nejsou.
 */
const emit = defineEmits<{ go: [action: NonprofitTaxStepAction]; open: [place: NonprofitTaxStepPlace]; select: [key: NonprofitTaxStepKey]; /** Náhled teď nemá smysl: nejdřív odvolání nebo dřívější roky. */ previewBlocked: [blocked: boolean]; /** Kontrola proběhla bez nálezu. */ verified: [] }>()
const { t, te, locale } = useI18n()

const verification = ref<NonprofitTaxVerification | null>(null)
const verifying = ref(false)
const verifyError = ref('')
/** Výsledek, který nepatří k žádnému kroku (smíšené rámce, období bez posouzení). */
const banner = ref('')
/** Změněné dřívější roky z posledního ověření. Přežijí odvolání, po kterém je kontrola už nevrací, a platí do návratu na stránku, náhledu nebo nového potvrzení. */
const priorYears = ref<{ id: number | null; text: string } | null>(null)
onActivated(() => { priorYears.value = null })
watch(() => props.state.preview || props.state.assessment?.status === 'confirmed', done => { if (done) priorYears.value = null })
/** Revize, u které ověření našlo problém. I když výsledek už neplatí, hotová není, dokud nové ověření neprojde bez nálezu. */
const doubted = ref<number | null>(null)
watch(() => props.periodId, () => { doubted.value = null })
// Příčinu nálezu mohl mezitím někdo odstranit: po návratu ho box netvrdí dál a nabídne nové ověření.
useReturnRefresh(() => {
  const found = verification.value
  if (!found || !(found.assessment.length + found.profile.length + found.dimensions.length)) return
  resetVerification()
})
let ticket = 0
function resetVerification() {
  ticket++
  verification.value = null
  verifying.value = false
  verifyError.value = ''
  banner.value = ''
}
// Každý zdroj zvlášť: jedno pole by bylo pokaždé nové a běžící ověření by zahodila každá změna stavu, třeba dopočtené skupiny.
watch([() => props.periodId, () => props.signature, () => props.state.page], resetVerification)

const sharedText = useNonprofitTaxFindingText()
/** Zjištění podkladů mají text v číselníku daňového posouzení. */
const findingText = (finding: unknown) => sharedText(finding, code => te(`nonprofitTax.findings.${code}`) ? t(`nonprofitTax.findings.${code}`) : code) ?? ''
function codes(value: unknown): string[] {
  if (!Array.isArray(value)) return []
  return [...new Set(value.map(item => (item as { code?: unknown } | null)?.code).filter((code): code is string => typeof code === 'string'))]
}
async function verify() {
  if (verifying.value) return
  resetVerification()
  priorYears.value = null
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
    for (const finding of (Array.isArray(result.findings) ? result.findings : []) as ({ code?: unknown } | null)[]) {
      const code = finding?.code
      if (typeof code !== 'string') continue
      const step = verificationStep(code)
      if (step === 'mixed') { mixed = true; banner.value = findingText(finding) }
      else next[step].push(findingText(finding))
      if (code !== 'assessment_prior_year_stale') continue
      next.withdrawFirst = true
      // Vede na nejnovější z nich: navazuje-li sám na dřívější, musí se odvolat dřív než on. Odtud stejná kontrola vede dál.
      const years = [...(finding as { prior_years?: NonprofitTaxPriorYear[] }).prior_years ?? []].sort((a, b) => a.starts_on.localeCompare(b.starts_on))
      if (years.length) priorYears.value = { id: years.at(-1)!.period_id ?? null, text: years.map(priorYearLabel).join('; ') }
    }
    // Smíšené rámce server dál neposuzuje: o aktuálnosti revize výsledek nic neříká.
    if (!mixed) {
      verification.value = next
      doubted.value = result.complete === true ? null : props.state.assessment?.revision ?? null
    }
    if (result.complete === true && !mixed) emit('verified')
  } catch (error) {
    if (current !== ticket) return
    if ((error as { response?: { status?: number } })?.response?.status === 404) banner.value = t('nonprofitTaxProgress.notRequired')
    else verifyError.value = apiErrorMessage(error)
  } finally {
    if (current === ticket) verifying.value = false
  }
}

const steps = computed(() => nonprofitTaxSteps({ ...props.state, ...(props.state.assessment && doubted.value === props.state.assessment.revision ? { assessment: { ...props.state.assessment, rejected: true } } : {}), verification: verification.value, priorYears: priorYears.value?.text }))
watch(() => verification.value?.withdrawFirst === true || (priorYears.value !== null && props.state.assessment?.status === 'withdrawn'), blocked => emit('previewBlocked', blocked))
function noteText(note: NonprofitTaxStepNote | null): string {
  if (!note) return ''
  if ('text' in note) return note.text
  const key = 'nonprofitTaxProgress.notes.' + note.code
  return note.count !== undefined ? t(key, note.params ?? {}, note.count) : t(key, note.params ?? {})
}
function describe(step: NonprofitTaxStep): string {
  const extra = step.key === 'assessment' ? (verification.value?.warnings ?? []).map(code => te(`checks.nonprofit_tax_warning.${code}`) ? t(`checks.nonprofit_tax_warning.${code}`) : code) : []
  return [noteText(step.note), props.unsaved?.includes(step.key) ? t('nonprofitTaxProgress.notes.unsaved') : '', ...extra, step.who ? t('nonprofitTaxProgress.who.' + step.who) : ''].filter(Boolean).join(' · ')
}
const onDppo = computed(() => props.state.page === 'dppo')
const items = computed<StepListItem<NonprofitTaxStepKey>[]>(() => steps.value.map(step => {
  const to = onDppo.value ? undefined : stepLink(step.key, step.action)
  return { key: step.key, label: t('nonprofitTaxProgress.steps.' + step.key), status: step.status,
    statusLabel: t('nonprofitTaxProgress.status.' + step.status), note: describe(step), to, open: onDppo.value || (!to && nonprofitTaxStepPlace(step.key, props.state) !== null) }
}))
/** Tlačítko má krok na řadě a to, co se jinak než tlačítkem spustit nedá; jinam vede klik na řádek. */
const RUNS: ReadonlySet<NonprofitTaxStepAction> = new Set(['verify', 'count'])
const actionOf = computed(() => new Map(steps.value.map(step =>
  [step.key, !onDppo.value && step.action && (step.status === 'todo' || step.status === 'ready' || RUNS.has(step.action)) ? step.action : null])))
const current = computed(() => { const open = steps.value.findIndex(step => step.key === props.selected); return open >= 0 ? open : currentStepIndex(steps.value) })

/** Akce, které se dělají na DPPO, a krok, který se tam má otevřít. */
const LINKS: Partial<Record<NonprofitTaxStepAction, NonprofitDppoStepKey>> = { profile: 'profile', readiness: 'readiness', acceptance: 'acceptance', filing: 'return' }
function dppoLink(step: NonprofitDppoStepKey): RouteLocationRaw {
  // Profil, který server odmítl použít, by druhá stránka bez ověření připravenosti ukázala jako hotový a poslala zpět.
  // U zastaralé plochy už může být potvrzená jiná revize, kterou nikdo neodmítl.
  const rejected = step === 'profile' && !props.state.outdated && props.state.profileRevision !== null && (props.state.profile === 'unavailable' || (verification.value?.profile.length ?? 0) > 0)
  return { name: 'accounting-nonprofit-dppo', query: { period: String(props.periodId), step, ...(rejected ? { rejected_profile: String(props.state.profileRevision) } : {}) } }
}
function actionLink(action: NonprofitTaxStepAction): RouteLocationRaw | null {
  if (action === 'priorYear') return priorYears.value?.id ? { name: 'accounting-nonprofit-tax', params: { id: String(priorYears.value.id) }, query: { verify: '1' } } : { name: 'accounting-periods' }
  return LINKS[action] ? dppoLink(LINKS[action]!) : null
}
/** Místo kroku na stránce DPPO; undefined = je tady. */
function stepLink(key: NonprofitTaxStepKey, action: NonprofitTaxStepAction | null): RouteLocationRaw | undefined {
  if (key === 'acceptance' && action === 'readiness') return dppoLink('readiness')
  return key === 'profile' || key === 'acceptance' || key === 'return' ? dppoLink(key) : undefined
}
function openStep(key: NonprofitTaxStepKey) {
  if (onDppo.value) return emit('select', key)
  const place = nonprofitTaxStepPlace(key, props.state)
  if (place) emit('open', place)
}
/** Stejné ikony jako u týchž akcí na stránce; přechod jinam má šipku. */
const ACTION_ICON: Partial<Record<NonprofitTaxStepAction, keyof typeof ICONS>> = {
  verify: 'cycle', count: 'cycle', findings: 'eye', decisions: 'eye', preview: 'eye', openDraft: 'plus', restore: 'uturn', history: 'eye', confirm: 'check',
}
/** Krok na řadě má barevné tlačítko, ostatní neutrální. V úzkém sloupci se delší popisek zalomí. */
function buttonClass(status: StepListItem['status'], action: NonprofitTaxStepAction): string {
  return btnOutlineSmWrap(status !== 'todo' && status !== 'ready' ? 'neutral' : action === 'confirm' ? 'success' : 'primary')
}
function run(action: NonprofitTaxStepAction) {
  if (action === 'verify') void verify()
  else emit('go', action)
}
function actionLabel(action: NonprofitTaxStepAction): string {
  if (action === 'verify' && verifyError.value) return t('nonprofitTaxProgress.actions.retry')
  return t('nonprofitTaxProgress.actions.' + action)
}

/** Na telefonu je box sbalený a nadpis nese aktuální krok. */
const isPhone = useIsPhone()
const title = computed(() => {
  const step = items.value[current.value]
  if (!isPhone.value || !step) return t('nonprofitTaxProgress.title')
  return t('nonprofitTaxProgress.stepOf', { step: current.value + 1, total: items.value.length }) + ' ' + step.label + (step.note ? ' · ' + (step.note.length > 80 ? step.statusLabel : step.note) : '')
})
</script>

<template>
  <component :is="isPhone ? CollapsibleSection : 'section'" :key="isPhone ? `phone:${selected ?? ''}` : ''" data-test="nonprofit-tax-progress" :aria-busy="loading || undefined"
    v-bind="isPhone ? { variant: 'card', title } : { 'aria-label': title, class: 'h-fit rounded-lg border border-neutral-200 bg-surface p-2 shadow-sm' }">
    <p v-if="banner" role="status" data-test="progress-banner" class="mb-2 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ banner }}</p>
    <p v-if="verifyError" role="alert" data-test="progress-error" class="mb-2 rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ verifyError }}</p>
    <StepList :steps="items" :selected="selected" :disabled="loading" @open="openStep">
      <template #action="{ step }">
        <template v-for="action in [actionOf.get(step.key)]" :key="action ?? ''">
          <div v-if="action" class="pb-2.5 pl-12 pr-3">
            <RouterLink v-if="actionLink(action) && !loading" :to="actionLink(action)!" :data-action="action" :class="buttonClass(step.status, action)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS[ACTION_ICON[action] ?? 'chevronRight']" /></svg>{{ actionLabel(action) }}</RouterLink>
            <button v-else type="button" :data-action="action" :class="buttonClass(step.status, action)" :disabled="loading || (action === 'verify' && verifying)" @click="run(action)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS[ACTION_ICON[action] ?? 'chevronRight']" /></svg>{{ action === 'verify' && verifying ? t('nonprofitTaxProgress.verifying') : actionLabel(action) }}
            </button>
          </div>
        </template>
      </template>
    </StepList>
  </component>
</template>
