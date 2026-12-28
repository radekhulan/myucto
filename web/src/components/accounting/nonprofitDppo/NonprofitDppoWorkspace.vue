<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import StepListLayout from '@/components/ui/StepListLayout.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import { formControl } from '@/components/ui/formStyles'
import { apiErrorCode } from '@/api/errors'
import InvalidReturnInputs from '@/components/tax/InvalidReturnInputs.vue'
import NonprofitDppoReductionEditor from './NonprofitDppoReductionEditor.vue'
import NonprofitDppoProfileCard from './NonprofitDppoProfileCard.vue'
import NonprofitDppoReadinessCard from './NonprofitDppoReadinessCard.vue'
import NonprofitDppoSavingsCard from './NonprofitDppoSavingsCard.vue'
import NonprofitDppoAcceptanceCard from './NonprofitDppoAcceptanceCard.vue'
import NonprofitDppoReturnCard from './NonprofitDppoReturnCard.vue'
import { nonprofitDppoApi as api } from '@/api/nonprofitDppo'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import { accountingPeriodStatusClass, fiscalPeriodLabel } from '@/utils/accountingPeriod'
import { appIsoDate } from '@/utils/date'
import { formatDate } from '@/composables/useFormat'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import { confirmDiscardChanges } from '@/composables/useConfirmDialog'
import type { AccountingPeriod } from '@/api/accounting'
import type { AcceptanceState, LegalConfirm, LegalOverview, NonprofitDppoState, SavingConfirm, SavingOverview, SavingPlan, SavingReverseConfirm, SavingSource, SavingUseInput } from '@/api/nonprofitDppoTypes'
import type { J6HistoryHead } from '@/api/nonprofitTaxJ6Types'
import type { NonprofitDppoStepKey } from '@/components/accounting/nonprofitTax/nonprofitTaxSteps'
import { nonprofitDppoReturnBlock, type NonprofitDppoStatus } from './nonprofitDppoStatus'
import { centsOf, focusFirstInvalid, differs, emptyAcceptanceForm, emptySavingsForm, profileFormOf } from './nonprofitDppoForms'
import { nonprofitDppoAcceptanceHelps, NOT_ACCEPTED_CODE, SOURCES_INCOMPLETE_CODE, assessmentFix, firstFailedStep, nonprofitDppoNextStep, type NativeResult } from './nonprofitDppoNextStep'
import { dayAfter, fallbackPeriod, lastEndedPeriod, periodLocked, usableAsDefault } from './nonprofitDppoPeriod'
const props = withDefaults(defineProps<{ supplier: number; canManage: boolean; canEditReturn?: boolean; canWriteAccounting?: boolean; canReadReports?: boolean; canCreatePeriod?: boolean; initialPeriod?: number; initialYear?: number; /** Krok před ověřením, který má box Postup na řadě. */ stepTodo?: 'profile' | 'assessment' | null; /** Ověření je v seznamu kroků nedostupné nebo čeká. */ readinessWaits?: boolean; /** Krok na řadě ze seznamu kroků; `loading` = teprve se zjišťuje, null = seznam není a panely stojí pod sebou. */ currentStep?: NonprofitDppoStepKey | 'loading' | null; /** Krok z adresy: otevřel ho odkaz, nebo uživatel. */ step?: NonprofitDppoStepKey | null }>(), { stepTodo: null, currentStep: null, step: null, canReadReports: true })
const emit = defineEmits<{ period: [id: number]; status: [value: NonprofitDppoStatus]; step: [value: NonprofitDppoStepKey | null] }>()
const { t, locale } = useI18n()
const periods = ref<AccountingPeriod[]>([]), period = ref(0), legal = ref<LegalOverview | null>(null), savings = ref<SavingOverview | null>(null), native = ref<NonprofitDppoState | null>(null)
const acceptance = ref<AcceptanceState | null>(null)
const busy = ref(false), checking = ref(false), error = ref(''), notice = ref(''), uncertain = ref(false), acknowledged = ref(false)
const periodsLoaded = ref(false), periodsFailed = ref(false), profileFailed = ref(false), acceptanceFailed = ref(false), savingsFailed = ref(false)
const nativeFailure = ref<{ kind: 'network' | 'rejected'; message: string } | null>(null)
const profileForm = reactive(profileFormOf(null)), acceptanceForm = reactive(emptyAcceptanceForm()), savingsForm = reactive(emptySavingsForm())
/** Formulář, který uživatel sám otevřel; nepotvrzený profil je otevřený vždy. */
const openedForm = ref<'profile' | 'accept' | 'revoke' | null>(null), profileIncomplete = ref<'fields' | 'activity' | null>(null), savingIncomplete = ref<'use' | 'reverse' | null>(null)
/** Krok, jehož akce skončila chybou; bez kroku (i když mezitím zmizel) je chyba pod hlavičkou stránky. */
const errorCard = ref<NonprofitDppoStepKey | null>(null)
const reductionState = ref({ locked: false, uncertain: false, dirty: false, failed: false })
const findingCount = ref<number | null>(null), findingTotal = ref(0), recheckAfterSaving = ref(false)
/** Krok, který si uživatel otevřel; null = panel ukazuje krok na řadě a po dokončení přejde na další, jako průvodce uzávěrkou. */
const selected = ref<NonprofitDppoStepKey | null>(props.step)
// Dokud čeká odkaz, adresu drží on.
watch(selected, value => { if (value !== props.step && !link) emit('step', value) })
const plan = ref<SavingPlan | null>(null), root = ref<HTMLElement | null>(null)
type Pending = { kind: 'profile'; supplier: number; period: number; body: LegalConfirm } | { kind: 'use'; supplier: number; source: number; body: SavingConfirm } | { kind: 'reverse'; supplier: number; source: number; event: number; body: SavingReverseConfirm }
const pending = ref<Pending | null>(null)
/** Potvrzení je na cestě: čekající požadavek musí zůstat, aby ho po ztracené odpovědi šlo zopakovat beze změny. */
const sending = ref(false)
/** Nové úspory ještě nedorazily (nebo se nenačetly): dosavadní zůstanou vidět i s rozepsaným formulářem, ale zamčené. */
const savingsLoading = ref(false)

let alive = true, generation = 0, savingsTicket = 0, revision = 0
/** Profil přečtený při volbě výchozího období, aby se nečetl dvakrát. */
let preloaded: LegalOverview | null = null
const selectedPeriod = computed(() => periods.value.find(p => p.id === period.value))
const locked = computed(() => busy.value || uncertain.value || reductionState.value.locked)
// Rozepsaná práce: změna období, obnova a odchod ze stránky se na ni zeptají.
const profileDirty = computed(() => Boolean(legal.value) && differs(profileForm, profileFormOf(legal.value?.latest)))
const savingsDirty = computed(() => differs(savingsForm, emptySavingsForm(), ['sourceId']))
const dirty = computed(() => uncertain.value || profileDirty.value || savingsDirty.value || reductionState.value.dirty || differs(acceptanceForm, emptyAcceptanceForm()))
const guard = useUnsavedGuard(dirty)

/**
 * Odkaz na období a krok u už otevřené obrazovky. Během zápisu, s nejistým výsledkem a při dotazu na rozepsané údaje počká;
 * je jen jeden, poslední nahradí předchozí. Když zápis skončí chybou, odkaz zanikne a zůstane krok s chybou. Období se čte až při otevření z adresy (`period`: patří k odkazu i ono).
 */
type StepLink = { step: NonprofitDppoStepKey | null; period: boolean; /** Co se mezitím uložilo. */ done?: string; /** Seznam období se kvůli odkazu už obnovil. */ refreshed?: boolean; /** Uživatel už souhlasil se zahozením rozepsaných údajů. */ agreed?: boolean }
let link: StepLink | null = null
/** Čeká se na odpověď na dotaz nebo na nový seznam období. */
let asking = false
/** Dokončený zápis teprve přechází na další krok; odkaz platí až po něm. */
let settling = false
function settled() { settling = false; void followLink() }
/** Rok z odkazu, ke kterému období není: plocha ukazuje jiné období a musí to říct. Tlačítko obnovení na období roku přepne, jakmile přibude. */
const unresolvedYear = ref(0)
/** Odkaz vedl na období, které neexistuje. */
const unknownPeriod = ref(false)
/** Vlastní výběr, který se teprve vrátí v adrese; bez něj by nešel odlišit od odkazu na stejné období. */
let echo: number | null = null
function report(value: number) {
  if (value !== props.initialPeriod || props.initialYear) echo = value
  emit('period', value)
}
const missingYear = computed(() => period.value && !periods.value.some(p => p.fiscal_year === unresolvedYear.value) ? unresolvedYear.value : 0)
/** Zrušený odkaz vrátí do adresy, co obrazovka ukazuje. */
function dropLink() {
  if (!link) return
  const { done } = link
  link = null
  if (period.value) report(period.value)
  if (selected.value !== props.step) emit('step', selected.value)
  if (done) notice.value = done
}
/** Krok patřil období, které se neotevře: zmizí i z adresy. */
function forgetStep() { link = null; selected.value = null; if (props.step) emit('step', null) }
async function followLink() {
  const goal = link
  if (!goal || asking || settling || locked.value) return
  let next = goal.period ? linkedPeriod(periods.value) : undefined
  if (goal.period && !next && props.initialPeriod) {
    // Období mohlo přibýt v jiné záložce.
    if (!goal.refreshed) {
      goal.refreshed = asking = true
      let failure: unknown
      const fresh = await api.periods(props.supplier).catch((e: unknown) => { failure = e; return null })
      asking = false
      if (!alive) return
      if (fresh) periods.value = fresh
      else goal.refreshed = false
      if (link !== goal || locked.value) { void followLink(); return }
      next = linkedPeriod(periods.value)
      if (!fresh && !next) {
        // Výpadek neříká, že období neexistuje. Bez načtené stránky zůstane odkaz v adrese pro obnovení.
        if (period.value) { error.value = message(failure); showError(null) } else { link = null; selected.value = goal.step }
        return
      }
    }
    if (!next) {
      unknownPeriod.value = true
      if (period.value) dropLink(); else { forgetStep(); void reload() }
      return
    }
  }
  const before = selectedPeriod.value
  if (next && next !== period.value) {
    if (dirty.value && !goal.agreed) {
      asking = true
      const leave = await guard.confirmLeave()
      asking = false
      if (!alive) return
      if (link !== goal) { void followLink(); return }
      if (!leave) { dropLink(); return }
      if (locked.value) return
    }
    unresolvedYear.value = 0
    clearDrafts()
    period.value = next; periodsFailed.value = false
    // Rok bez období nic nepřepíná a v adrese zůstane.
  } else if (goal.period && period.value && (next || !props.initialYear) && props.initialPeriod !== period.value) report(period.value)
  link = null
  if (goal.step !== selected.value) { selected.value = goal.step; notice.value = '' }
  if (!goal.done) return
  if (selectedPeriod.value === before) { notice.value = goal.done; return }
  // Načítání jiného období hlášky maže, potvrzení patří až za něj.
  await nextTick()
  if (alive && !link) notice.value = t('nonprofitDppo.doneInPeriod', { year: fiscalPeriodLabel(before?.fiscal_year), text: goal.done })
}
/** Dotaz na rozepsané údaje při vlastní akci. Odkaz, který během něj přijde, se řídí stejnou odpovědí. */
async function leaveDrafts(): Promise<boolean> {
  if (!dirty.value) return true
  asking = true
  const leave = await guard.confirmLeave()
  asking = false
  if (alive && !leave) dropLink()
  return alive && leave
}
/** Vlastní výběr období: bez rozepsané práce hned, jinak až po souhlasu. */
async function switchPeriod(next: number): Promise<boolean> {
  if (asking) return false
  if (dirty.value) {
    link = null
    if (!await leaveDrafts()) return false
    // Odkaz mohl přijít během dotazu; typová kontrola to přes čekání nevidí.
    const arrived = link as StepLink | null
    if (arrived) { arrived.agreed = true; if (!locked.value) clearDrafts(); void followLink(); return false }
  }
  if (locked.value || !periods.value.some(p => p.id === next)) return false
  link = null; unresolvedYear.value = 0; unknownPeriod.value = false
  clearDrafts()
  period.value = next; periodsFailed.value = false
  return true
}
async function choosePeriod(event: Event) {
  const select = event.target as HTMLSelectElement
  if (await switchPeriod(Number(select.value))) selected.value = null
  else select.value = String(period.value)
}
/** Období z adresy: přednost má období, jinak období účetního roku. */
function linkedPeriod(list: AccountingPeriod[]): number | undefined {
  return (list.find(p => p.id === props.initialPeriod) ?? list.find(p => p.fiscal_year === props.initialYear))?.id
}
watch(() => [props.initialPeriod, props.initialYear, props.step] as const, ([linked, year, step], [linkedBefore, yearBefore]) => {
  const moved = linked !== linkedBefore || year !== yearBefore, own = moved && !year && linked === echo
  if (moved) {
    const next = linkedPeriod(periods.value)
    echo = null
    if (!own) unknownPeriod.value = false
    // Rok bez období upozornění zapne, odkaz na existující období ho zruší. Ozvěna vlastního výběru ho nemění.
    if (year) unresolvedYear.value = next ? 0 : year
    else if (next && !own) unresolvedYear.value = 0
  }
  // Vlastní změna, která se vrátila v adrese.
  if ((!moved || own) && step === (link ? link.step : selected.value)) return
  // Dokud se vlastní výběr období nevrátil, je v adrese ještě předchozí.
  link = { step, period: moved ? !own : echo === null }
  void followLink()
})
// Až po překreslení: teprve pak editor snížení ví, že se jeho údaje uložily, a neptá se na jejich zahození.
watch(locked, value => { if (!value) void nextTick(followLink) })

// Úspora se použije nebo dodaní v období, které začíná dnem po konci období snížení (i zkráceném).
const followingStart = (s: { source: { basis: { period: { ends_on: string } } } }) => dayAfter(s.source.basis.period.ends_on)
const usableSources = computed(() => (savings.value?.sources ?? []).filter(s => followingStart(s) === selectedPeriod.value?.starts_on || !periods.value.some(p => p.starts_on === followingStart(s))))
const otherSources = computed(() => (savings.value?.sources ?? []).filter(s => !usableSources.value.includes(s)))
const source = computed(() => usableSources.value.find(s => s.source.id === savingsForm.sourceId))
const cost = computed(() => source.value?.eligible_costs.find(c => c.cost_line_id === savingsForm.costId))
const reversible = computed(() => source.value?.events.filter(e => e.operation === 'use' && !source.value?.events.some(r => r.operation === 'reverse_use' && r.original_id === e.id)) || [])
const nextPeriodMissing = computed(() => { const selected = selectedPeriod.value; return Boolean(selected) && !periods.value.some(p => p.starts_on === dayAfter(selected!.ends_on)) })
watch(usableSources, sources => {
 if (pending.value && pending.value.kind !== 'profile' && (sending.value || uncertain.value)) return
 if (!sources.some(s => s.source.id === savingsForm.sourceId)) { Object.assign(savingsForm, emptySavingsForm(sources.length === 1 ? sources[0]!.source.id : 0)); return }
 // Rozepsané použití zůstává, jen z něj zmizí volba, kterou nové podklady už nenabízejí. Formulář nedostupné úspory není vidět, nesmí tedy zůstat rozepsaný.
 if (!reversible.value.some(e => e.id === savingsForm.eventId)) savingsForm.eventId = 0
 if (source.value?.void || !source.value?.eligibility.ready || Number(source.value.remaining_cents) <= 0) { const { sourceId, eventId, reverseReason } = savingsForm; Object.assign(savingsForm, emptySavingsForm(sourceId), { eventId, reverseReason }); return }
 if (!cost.value) savingsForm.costId = 0
 else if (!cost.value.allowed_purposes.includes(savingsForm.purpose)) savingsForm.purpose = ''
})

const profileWritable = computed(() => props.canManage && legal.value?.capabilities.can_confirm === true && !periodLocked(legal.value.period))
const savingsWritable = computed(() => props.canManage && savings.value?.capabilities.can_confirm === true)
type Capabilities = LegalOverview['capabilities']
function calculationReady(c: Capabilities) { return (c.calculation_ready ?? c.filing_ready) === true }
function canLoadNative(c: Capabilities) { return props.canReadReports && c.native_dppo === true && calculationReady(c) && c.operations?.compute?.allowed !== false }
function canFinalize(c: Capabilities) { return c.operations?.finalize ? c.operations.finalize.allowed === true : true }
function kc(value: number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(value) }
function httpStatus(e: unknown) { return (e as { response?: { status?: number } }).response?.status }
function message(e: unknown) { const r = (e as { response?: { status?: number; data?: { error?: { message?: string } } } }).response; return r?.data?.error?.message || (r?.status === 409 ? t('nonprofitDppo.stale') : t('nonprofitDppo.error')) }
/** Změna formuláře ruší jen svou rekapitulaci; `form` vynechá, kdo ruší kteroukoli. */
function resetReview(form?: 'profile' | 'savings') {
 revision++
 if (uncertain.value || sending.value || (form && pending.value && (pending.value.kind === 'profile') !== (form === 'profile'))) return
 pending.value = null; plan.value = null; acknowledged.value = false
}
watch(error, value => { if (!value) errorCard.value = null }, { flush: 'sync' })
watch(profileForm, () => { profileIncomplete.value = null; resetReview('profile') }, { flush: 'sync', deep: true })
watch(savingsForm, () => { savingIncomplete.value = null; resetReview('savings') }, { flush: 'sync', deep: true })
// Rozepsané použití patří ke svému zdroji; u jiného nebo žádného by zůstalo skryté.
watch(() => savingsForm.sourceId, id => { Object.assign(savingsForm, emptySavingsForm(id)) })
watch(() => savingsForm.costId, () => { savingsForm.purpose = ''; savingsForm.activityConfirmed = false; savingsForm.activityReason = '' })
watch(() => Boolean(native.value?.computed.nonprofit), shown => { if (!shown) reductionState.value = { locked: false, uncertain: false, dirty: false, failed: false } }, { flush: 'sync' })
onBeforeUnmount(() => { alive = false; generation++; savingsTicket++ })
function current(ticket: number, supplier: number) { return alive && ticket === generation && supplier === props.supplier }
function clearDrafts() {
 Object.assign(profileForm, profileFormOf(legal.value?.latest)); Object.assign(acceptanceForm, emptyAcceptanceForm()); Object.assign(savingsForm, emptySavingsForm(savingsForm.sourceId))
 openedForm.value = null; notice.value = ''; recheckAfterSaving.value = false; profileIncomplete.value = null; savingIncomplete.value = null
}
/** Výpočet přiznání se může nenačíst sám o sobě; profil ani připravenost tím neplatnost neztrácejí. */
async function loadNativeIfReady(ticket: number, supplier: number) {
 if (!legal.value || !canLoadNative(legal.value.capabilities)) return
 try {
  const result = await api.native(supplier, legal.value.period.fiscal_year)
  if (current(ticket, supplier)) native.value = result
 } catch (e) {
  if (!current(ticket, supplier)) return
  const status = httpStatus(e)
  nativeFailure.value = { kind: status && status < 500 ? 'rejected' : 'network', message: message(e) }
 }
}
/** `keepProfile` = profil se nemění a rozepsaný formulář zůstává; nová revize odjinud ho přesto nahradí. */
async function loadProfile(keepProfile = false) {
 const supplier = props.supplier, selected = period.value, ticket = ++generation, previous = legal.value?.latest?.id, keep = keepProfile && Boolean(legal.value)
 const ready = preloaded?.period.id === selected ? preloaded : null; preloaded = null
 legal.value = null; native.value = null; nativeFailure.value = null; findingCount.value = null; acceptance.value = null; profileFailed.value = false; acceptanceFailed.value = false; resetReview()
 if (!selected) { busy.value = false; return }
 busy.value = true; error.value = ''; outdated.value = false; assessmentLoad = loadAssessment()
 try {
  const data = ready ?? await api.profile(supplier, selected)
  if (!current(ticket, supplier)) return
  legal.value = data
  if (!keep || data.latest?.id !== previous) { Object.assign(profileForm, profileFormOf(data.latest)); if (openedForm.value === 'profile') openedForm.value = null }
  await loadAcceptance(ticket, supplier)
  if (current(ticket, supplier)) await loadNativeIfReady(ticket, supplier)
 } catch (e) { if (current(ticket, supplier)) { profileFailed.value = true; error.value = message(e) } } finally { if (current(ticket, supplier)) busy.value = false }
}
async function loadAcceptance(ticket: number, supplier: number) {
 try {
  const accepted = await api.acceptance(supplier, legal.value?.capabilities.form_manifest?.form_code)
  if (current(ticket, supplier)) { acceptance.value = accepted ?? null; acceptanceFailed.value = false; dropSettledAcceptance() }
 } catch (e) { if (current(ticket, supplier)) { acceptance.value = null; acceptanceFailed.value = true; error.value = message(e) } }
}
/** Znovu načte jen akceptaci a dostupné operace, výsledek kontroly platí dál. */
async function retryAcceptance() {
 if (locked.value) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''; notice.value = ''
 await loadAcceptance(ticket, supplier)
 if (current(ticket, supplier) && !acceptanceFailed.value) await refreshOperations(ticket, supplier)
 if (!current(ticket, supplier)) return
 busy.value = false
 showError('acceptance')
}
/** Rozepsaná akceptace nebo odvolání, které už platí, by zůstaly skryté a stránka by se na ně dál ptala. */
function dropSettledAcceptance() {
 if ((openedForm.value !== 'accept' && openedForm.value !== 'revoke') || acceptance.value?.accepted !== (openedForm.value === 'accept')) return
 Object.assign(acceptanceForm, emptyAcceptanceForm()); openedForm.value = null
}
// Odstranění neplatného uloženého vstupu přiznání po potvrzení uživatelem.
async function removeInvalidInput(removal: Record<string, unknown>) {
 if (!native.value || locked.value) return
 // Odstranění snížení přepíše i jeho rozepsanou opravu.
 if ('reduction_kc' in Object(removal.nonprofit) && (!await mayDropReduction() || !native.value || locked.value)) return
 const item = native.value.invalid_inputs?.find(i => JSON.stringify(i.removal) === JSON.stringify(removal))
 const supplier = props.supplier, ticket = ++generation, before = native.value.return; busy.value = true; error.value = ''; notice.value = ''
 const read = () => api.native(supplier, before.year).catch(() => null)
 const removed = () => { const done = t('nonprofitDppo.inputRemoved'); selected.value = 'reduction'; if (link) link.done = done; else notice.value = done }
 try { const saved = await api.saveInputs(supplier, before.year, before.row_version, removal); if (current(ticket, supplier)) { native.value = saved; removed() } }
 catch (e) {
  if (!current(ticket, supplier)) return
  const status = httpStatus(e), lost = !status || status >= 500
  if (lost) {
   // Bez odpovědi mohlo projít: rozhodne přiznání na serveru.
   const fresh = await read()
   if (!current(ticket, supplier)) return
   if (fresh) native.value = fresh
   if (fresh && fresh.return.row_version !== before.row_version && !(fresh.invalid_inputs ?? []).some(i => i.kind === item?.kind && i.code === item.code && i.message === item.message && i.amount === item.amount)) { removed(); return }
   error.value = fresh ? message(e) : t('nonprofitDppo.inputUnknown')
  } else error.value = message(e)
  showError('reduction')
  // Přiznání mezitím změněné jinde: bez nového načtení by opakování skončilo na staré revizi znovu.
  if (apiErrorCode(e) === 'version_conflict') { const fresh = await read(); if (fresh && current(ticket, supplier)) native.value = fresh }
 } finally { if (current(ticket, supplier)) busy.value = false }
}
/** Rozepsané snížení zmizí s výpočtem, který akce zahodí. */
async function mayDropReduction() { return !reductionState.value.dirty || await confirmDiscardChanges() }
/** Výsledek kontroly i výpočet zahodit hned: co přijde potom (chyba, výpadek), nesmí nechat staré „v pořádku“. */
function dropReadiness() {
 native.value = null; nativeFailure.value = null; findingCount.value = null
 if (legal.value) legal.value = { ...legal.value, capabilities: { ...legal.value.capabilities, readiness_checked: false, calculation_ready: false, filing_ready: false, readiness_steps: [], preparation_findings: [] } }
}
async function checkReadiness() {
 // Změnu odjinud nejdřív načíst: ověření nad starým stavem by se hned po něm zahodilo a muselo se opakovat.
 if (outdated.value) {
  const wanted = period.value
  await refresh()
  if (outdated.value || error.value || link || period.value !== wanted) return
 }
 if (!legal.value || locked.value || !await mayDropReduction() || !legal.value || locked.value) return
 selected.value = 'readiness'
 const supplier = props.supplier, ticket = ++generation; busy.value = true; checking.value = true; error.value = ''; notice.value = ''; const checkedPeriod = legal.value.period.id
 dropReadiness(); void loadAssessment(true)
 try {
  const data = await api.readiness(supplier, checkedPeriod)
  if (!current(ticket, supplier) || !legal.value) return
  legal.value = { ...legal.value, capabilities: data.capabilities }; recheckAfterSaving.value = false
  if (data.capabilities.readiness_steps?.some(step => step.status === 'failed' && step.step === 'sources' && [SOURCES_INCOMPLETE_CODE, 'nonprofit_dppo_j6_receipt_invalid'].includes(step.code ?? ''))) void countFindings(ticket, supplier, checkedPeriod)
  await loadAcceptance(ticket, supplier)
  if (!current(ticket, supplier)) return
  showError('acceptance')
  await loadNativeIfReady(ticket, supplier)
  // Výsledek k opravě zůstává na očích; hotový krok pustí na další. Nenačtený výpočet se ověřuje znovu tady.
  if (current(ticket, supplier) && !error.value && calculationReady(data.capabilities) && !['network', 'mismatch'].includes(nativeResult.value)) { settling = true; busy.value = false; await advance('readiness') }
  // Tlačítko se během ověření vypnulo a fokus spadl na začátek stránky.
  else if (current(ticket, supplier) && !error.value) { await nextTick(); scrollToCard('readiness', false, document.hasFocus()) }
 } catch (e) { if (current(ticket, supplier)) { error.value = message(e); showError('readiness') } } finally { if (current(ticket, supplier)) { busy.value = false; checking.value = false } settled() }
}
/** Jen doplněk k hlášce: bez počtu (chyba, souběžná změna, nula) zůstává text serveru. */
async function countFindings(ticket: number, supplier: number, selected: number) {
 try { const summary = await nonprofitTaxJ6Api.sourceFindings(supplier, selected); if (current(ticket, supplier) && summary.line_count > 0) { findingCount.value = summary.line_count; findingTotal.value = summary.source.finding_count } } catch { /* věta bez počtu */ }
}
/** Úspory se čtou samostatně: u velkého deníku jde o nejdražší část a jejich chyba nesmí shodit zbytek stránky. */
async function loadSavings() {
 const supplier = props.supplier, ticket = ++savingsTicket; savingsLoading.value = true
 try { const overview = await api.savings(supplier); if (alive && ticket === savingsTicket && supplier === props.supplier) { savings.value = overview; savingsFailed.value = false } }
 catch { if (alive && ticket === savingsTicket && supplier === props.supplier) savingsFailed.value = true }
 finally { if (alive && ticket === savingsTicket) savingsLoading.value = false }
}
/** Výchozí období: poslední ukončené (uzavřené jen s potvrzeným profilem), jinak běžící. Chyba čtení nesmí tiše otevřít jiný rok. */
async function defaultPeriod(available: AccountingPeriod[], supplier: number): Promise<number> {
 const today = appIsoDate(), candidate = lastEndedPeriod(available, today), fallback = fallbackPeriod(available, today)?.id ?? 0
 if (!candidate || candidate.id === fallback) return candidate?.id ?? fallback
 try { const overview = await api.profile(supplier, candidate.id); if (!usableAsDefault(overview)) return fallback; preloaded = overview } catch { /* chybu ukáže načtení období */ }
 return candidate.id
}
async function reload(followYear = false, keepProfile = false) {
 if (uncertain.value) return
 // Hned na začátku: po výpadku zůstane chyba s tlačítkem a obnova se neopakuje sama. Ponechaný profil je starý, dokud se nenačte nový.
 if (!keepProfile) outdated.value = false
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''; periodsFailed.value = false; profileFailed.value = false
 void loadSavings()
 if (!keepProfile) { legal.value = null; native.value = null }
 resetReview()
 try {
  const available = await api.periods(supplier)
  if (!current(ticket, supplier)) return
  periods.value = available; periodsLoaded.value = true
  if (!period.value) {
   unresolvedYear.value = linkedPeriod(available) ? 0 : props.initialYear ?? 0
   // Krok v adrese patřil jinému období, třeba předchozí firmy; stránka se otevře na výchozím bez hlášky, tu má jen nový odkaz.
   if (props.initialPeriod && !linkedPeriod(available)) { if (link?.period) unknownPeriod.value = true; forgetStep() }
  }
  const known = (followYear && available.find(p => p.fiscal_year === unresolvedYear.value)?.id) || (available.some(p => p.id === period.value) ? period.value : 0) || linkedPeriod(available)
  let next = known || await defaultPeriod(available, supplier)
  if (!current(ticket, supplier)) return
  // Odkaz, který přišel během volby výchozího období, má přednost.
  if (!known && link?.period) {
   next = linkedPeriod(available) ?? next
   if (props.initialPeriod && !linkedPeriod(available)) { unknownPeriod.value = true; forgetStep() }
  }
  if (period.value === next) await loadProfile(keepProfile); else period.value = next
 } catch (e) { if (current(ticket, supplier)) { periodsFailed.value = true; error.value = message(e) } } finally { if (current(ticket, supplier)) busy.value = false }
}
async function refresh() {
 if (locked.value || asking || !await leaveDrafts() || locked.value) return
 clearDrafts(); await reload(true)
}
/** Podklady blokované úspory se opravují na jiné stránce: po návratu se znovu načtou jen úspory, rozepsané formuláře zůstanou. */
async function refreshBlockedSavings() {
 // Po chybě se zkusí celé znovu.
 if (savingsFailed.value) { await loadSavings(); return }
 if (!savings.value?.sources.some(s => !s.void && !s.eligibility.ready)) return
 const supplier = props.supplier, ticket = ++savingsTicket; savingsRefreshing.value = true
 try {
  const overview = await api.savings(supplier)
  if (!alive || ticket !== savingsTicket || supplier !== props.supplier) return
  // Otevřená rekapitulace drží zobrazené úspory: nové se načtou po ní.
  if (pending.value) savingsDue.value = true
  else savings.value = overview
 } catch { /* zůstává poslední načtený stav */ } finally { savingsRefreshing.value = false }
}
/** Podklady se změnily na jiné stránce. Načtou se znovu celé, ale nikdy přes rozepsané údaje. */
const outdated = ref(false)
// Po výpadku s ponechaným profilem zůstane upozornění i tlačítko; sama se obnova neopakuje.
watch(() => outdated.value && !(periodsFailed.value && legal.value) && !dirty.value && !locked.value && !pending.value, due => {
 if (due) void reload()
})
/** Návrat do záložky žádá porovnání se serverem. Běží jen v klidu a proti tomu, co je právě vidět, takže vlastní zápis není cizí změna. */
const compareDue = ref(false)
/** Čtení přiznání trvá u velkého období sekundy: běží nejvýš jedno porovnání, další návraty se spojí do jednoho po něm. */
const comparing = ref(false)
/** Úspory počkají na konec zápisu, rekapitulace i svého běžícího čtení: to mohlo začít ještě před opravou podkladů. */
const savingsDue = ref(false)
/** Tiché čtení po návratu; kartu úspor na rozdíl od `savingsLoading` nezamyká. */
const savingsRefreshing = ref(false)
useReturnRefresh(() => { savingsDue.value = true; compareDue.value = true })
watch(() => savingsDue.value && !locked.value && !pending.value && !savingsLoading.value && !savingsRefreshing.value, due => { if (due) { savingsDue.value = false; void refreshBlockedSavings() } })
watch(() => compareDue.value && !locked.value && !comparing.value, due => { if (due) void compareWithServer() })
async function compareWithServer() {
 compareDue.value = false
 const supplier = props.supplier, shown = { legal: legal.value, acceptance: acceptance.value, native: native.value, assessment: assessment.value }
 if (!shown.legal || outdated.value) return
 comparing.value = true
 // Co se během čtení změnilo přímo tady, porovná se znovu až s novým stavem.
 const settled = () => {
  if (!alive || supplier !== props.supplier) return false
  if (!locked.value && legal.value === shown.legal && acceptance.value === shown.acceptance && native.value === shown.native && assessment.value === shown.assessment) return true
  compareDue.value = true
  return false
 }
 try {
  const fresh = await api.profile(supplier, shown.legal.period.id)
  if (!settled()) return
  let changed = fresh.latest?.id !== shown.legal.latest?.id || fresh.period.status !== shown.legal.period.status
  if (!changed && shown.acceptance) {
   const accepted = await api.acceptance(supplier, fresh.capabilities.form_manifest?.form_code)
   if (!settled()) return
   changed = accepted.accepted !== shown.acceptance.accepted || accepted.stale !== shown.acceptance.stale
  }
  if (!changed && shown.assessment) {
   const { head } = await nonprofitTaxJ6Api.history(supplier, shown.legal.period.id, null, 1)
   if (!settled()) return
   changed = head.assessment_id !== shown.assessment.assessment_id || head.revision_no !== shown.assessment.revision_no || head.status !== shown.assessment.status
    || JSON.stringify(head.legal_status) !== JSON.stringify(shown.assessment.legal_status)
  }
  // Přiznání se dokončuje na své stránce a snížení v něm jde změnit i před akceptací; seznam kroků i akceptace ho ukazují.
  // Otisk podkladů pozná i úsporu použitou jinde, revize přiznání ne.
  if (!changed && shown.native) {
   // Přiznání, které server po cizí změně odmítne spočítat, je také změna; výpadek není.
   const fresh = await api.native(supplier, shown.native.return.year).catch((e: unknown) => { if ([404, 409, 422].includes(httpStatus(e) ?? 0)) return null; throw e })
   if (!settled()) return
   changed = !fresh || fresh.return.status !== shown.native.return.status || fresh.return.row_version !== shown.native.return.row_version || fresh.nonprofit_filing_proof_hash !== shown.native.nonprofit_filing_proof_hash
  }
  if (changed) outdated.value = true
  // Napoprvé nepřečtená hlava posouzení: není s čím porovnat, jen se doplní.
  // Tiché dočtení: stav „načítá se“ by schoval panely i s rozepsaným snížením.
  else if (!shown.assessment) void loadAssessment(true)
 } catch { /* zůstává poslední načtený stav */ } finally { comparing.value = false }
}
/** Hlava historie daňového posouzení období; null = neznámá (čte se nebo selhala). Čte se s profilem a se začátkem ověření. */
const assessment = shallowRef<J6HistoryHead | null>(null), assessmentLoading = ref(false)
let assessmentTicket = 0, assessmentLoad: Promise<void> = Promise.resolve()
async function loadAssessment(keep = false) {
 const ticket = ++assessmentTicket, supplier = props.supplier, selected = period.value
 if (!keep) { assessment.value = null; assessmentLoading.value = Boolean(selected) }
 if (!selected) return
 try {
  const page = await nonprofitTaxJ6Api.history(supplier, selected, null, 1)
  if (alive && ticket === assessmentTicket && supplier === props.supplier && selected === period.value) assessment.value = page.head
 } catch { if (ticket === assessmentTicket) assessment.value = null } finally { if (ticket === assessmentTicket) assessmentLoading.value = false }
}
watch(period, value => { if (value) { report(value); void loadProfile() } })
watch(() => props.supplier, () => { generation++; uncertain.value = false; sending.value = false; pending.value = null; preloaded = null; period.value = 0; periods.value = []; periodsLoaded.value = false; savingsForm.sourceId = 0; legal.value = null; savings.value = null; native.value = null; acceptance.value = null; clearDrafts(); void reload() }, { immediate: true })
function profileReview() {
 if (!profileWritable.value || locked.value || !legal.value) return
 const f = profileForm
 // Co server nepřijme, nesmí dojít až do rekapitulace.
 const kinds = legal.value.allowed_kinds?.[f.entity] ?? legal.value.kinds
 profileIncomplete.value = null
 if (!f.kind || !kinds.includes(f.kind) || !legal.value.entity_types.includes(f.entity) || !f.legalBasis.trim() || !f.evidence.trim() || !f.reason.trim()) profileIncomplete.value = 'fields'
 else if (!f.nonbusiness) profileIncomplete.value = 'activity'
 if (profileIncomplete.value || !f.kind) { void focusFirstInvalid(panelOf('profile')); if (errorCard.value === 'profile') error.value = ''; return }
 plan.value = null; acknowledged.value = false
 pending.value = { kind: 'profile', supplier: props.supplier, period: period.value, body: { expected_revision: legal.value.latest?.revision_no || 0, profile: { kind: f.kind, entity_type: f.entity, main_activity_nonbusiness: f.nonbusiness, legal_basis: f.legalBasis.trim(), evidence: f.evidence.trim() }, reason: f.reason.trim(), idempotency_key: crypto.randomUUID() } }
}
async function reviewSaving(reverse = false) {
 const f = savingsForm, selected = source.value, amountCents = centsOf(f.amount)
 if (!selected || !savingsWritable.value || locked.value || (!reverse && (selected.void || !selected.eligibility.ready))) return
 const complete = reverse ? reversible.value.some(e => e.id === f.eventId) && Boolean(f.reverseReason.trim())
  : Boolean(cost.value?.allowed_purposes.includes(f.purpose) && amountCents && f.evidence.trim() && (!cost.value.requires_nonbusiness_confirmation || (f.activityConfirmed && f.activityReason.trim())))
 savingIncomplete.value = complete ? null : reverse ? 'reverse' : 'use'
 // Stará chyba serveru patří k minulému pokusu, vedle výzvy by mátla.
 if (!complete) { void focusFirstInvalid(panelOf('savings')); if (errorCard.value === 'savings') error.value = ''; return }
 const supplier = props.supplier, ticket = ++generation, edit = revision; busy.value = true; error.value = ''; notice.value = ''; pending.value = null; acknowledged.value = false
 const use: SavingUseInput = { cost_line_id: f.costId, amount_cents: amountCents || '0', purpose: f.purpose, evidence: f.evidence.trim(), ...(cost.value?.requires_nonbusiness_confirmation ? { nonbusiness_confirmed: true as const, nonbusiness_reason: f.activityReason.trim() } : {}) }, why = f.reverseReason.trim(), selectedEvent = f.eventId
 try { const preview = reverse ? await api.previewReverse(supplier, selected.source.id, selectedEvent, why) : await api.previewUse(supplier, selected.source.id, use); if (!current(ticket, supplier) || edit !== revision) return; if (preview.source_id !== selected.source.id || preview.head_hash !== selected.head_hash || preview.operation !== (reverse ? 'reverse_use' : 'use') || (!reverse && (preview.cost_line_id !== use.cost_line_id || preview.amount_cents !== use.amount_cents || preview.period_id !== cost.value?.period_id))) throw new Error('preview_changed'); plan.value = preview
  pending.value = reverse ? { kind: 'reverse', supplier, source: selected.source.id, event: selectedEvent, body: { reason: why, preview_hash: preview.preview_hash, expected_head_hash: preview.head_hash, idempotency_key: crypto.randomUUID() } } : { kind: 'use', supplier, source: selected.source.id, body: { input: use, preview_hash: preview.preview_hash, expected_head_hash: preview.head_hash, idempotency_key: crypto.randomUUID() } }
 } catch (e) { if (current(ticket, supplier)) { error.value = message(e); showError('savings') } } finally { if (current(ticket, supplier)) busy.value = false }
}
async function confirm() {
 const request = pending.value; if (!request || busy.value || reductionState.value.locked || !props.canManage || (!uncertain.value && !acknowledged.value) || request.supplier !== props.supplier || (request.kind === 'profile' ? !profileWritable.value : !savingsWritable.value)) return
 if (!uncertain.value && (!await mayDropReduction() || pending.value !== request || busy.value)) return
 // Po změně profilu jinde ho načtení po zápisu nahradí i s rozepsaným formulářem.
 if (!uncertain.value && request.kind !== 'profile' && outdated.value && profileDirty.value && (!await confirmDiscardChanges() || pending.value !== request || busy.value)) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; sending.value = true; error.value = ''; notice.value = ''
 try {
  if (request.kind === 'profile') await api.confirmProfile(request.supplier, request.period, request.body); else if (request.kind === 'use') await api.confirmUse(request.supplier, request.source, request.body); else await api.confirmReverse(request.supplier, request.source, request.event, request.body)
  if (!current(ticket, supplier)) return
  settling = true; sending.value = false; uncertain.value = false; pending.value = null; busy.value = false
  const shown = period.value
  // Potvrzení zneplatní připravenost; rozepsané formuláře ostatních karet zůstanou.
  if (request.kind === 'profile') { if (openedForm.value === 'profile') openedForm.value = null; recheckAfterSaving.value = false; await reload() }
  else { Object.assign(savingsForm, emptySavingsForm(savingsForm.sourceId)); recheckAfterSaving.value = legal.value?.capabilities.readiness_checked === true || recheckAfterSaving.value; dropReadiness(); await reload(false, true) }
  // Odkaz mohl mezitím přepnout období; jeho načítání stránku neposouvá.
  if (alive && period.value === shown) { if (error.value) { notice.value = t(`nonprofitDppo.done.${request.kind}`); showError(null) } else await advance(request.kind) }
 }
 catch (e) { if (!current(ticket, supplier)) return; const status = httpStatus(e); uncertain.value = !status || status >= 500; error.value = uncertain.value ? t('nonprofitDppo.uncertain') : message(e); if (!uncertain.value) { pending.value = null; plan.value = null; acknowledged.value = false } showError(request.kind === 'profile' ? 'profile' : 'savings') }
 finally { if (current(ticket, supplier)) { busy.value = false; sending.value = false } settled() }
}
async function changeAcceptance(operation: 'accept' | 'revoke') {
 const state = acceptance.value, form = acceptanceForm
 if (!state?.can_change || locked.value || !form.confirmed || !form.reason.trim() || (operation === 'accept' && (!form.reference.trim() || !canSubmitAcceptance.value))) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''; notice.value = ''
 try {
  const next = await api.changeAcceptance(supplier, operation, { form_code: state.binding?.form_code, confirmed: form.confirmed, verification_reference: form.reference.trim(),
   reason: form.reason.trim(), idempotency_key: crypto.randomUUID(), expected_head_id: state.head?.id ?? null })
  if (!current(ticket, supplier)) return
  acceptance.value = next
  await acceptanceSaved(ticket, supplier)
 } catch (e) {
  if (!current(ticket, supplier)) return
  const status = httpStatus(e)
  // Bez odpovědi není jisté, zda se akceptace uložila, a po souběžné změně platí jiný stav: rozhodne znovu načtený.
  if (status === 409) {
   await loadAcceptance(ticket, supplier)
   if (current(ticket, supplier) && !acceptanceFailed.value) { error.value = message(e); showError('acceptance'); await refreshOperations(ticket, supplier) }
   else if (current(ticket, supplier)) distrustOperations()
  } else if (!status || status >= 500) {
   await loadAcceptance(ticket, supplier)
   if (current(ticket, supplier) && !acceptanceFailed.value && acceptance.value?.accepted === (operation === 'accept')) { error.value = ''; await acceptanceSaved(ticket, supplier); return }
   if (current(ticket, supplier) && acceptanceFailed.value) distrustOperations()
  }
  // Hláška, která už v kartě stojí, stránku podruhé neposouvá.
  const text = acceptanceFailed.value && (!status || status >= 500) ? t('nonprofitDppo.acceptance.unknownResult') : message(e)
  if (current(ticket, supplier) && (errorCard.value !== 'acceptance' || error.value !== text)) { error.value = text; showError('acceptance') }
 } finally { if (current(ticket, supplier)) busy.value = false }
}
async function acceptanceSaved(ticket: number, supplier: number) {
 const operation = acceptance.value?.accepted ? 'accept' as const : 'revoke' as const
 Object.assign(acceptanceForm, emptyAcceptanceForm()); openedForm.value = null
 await refreshOperations(ticket, supplier)
 if (!current(ticket, supplier)) return
 if (error.value) { notice.value = t(`nonprofitDppo.done.${operation}`); showError('acceptance') } else await advance(operation)
}
/** Akceptace mění jen dostupné operace; výsledek kontroly i výpočet platí dál a znovu se nesestavují. */
async function refreshOperations(ticket: number, supplier: number) {
 const before = legal.value
 if (!before) return
 try {
  const fresh = await api.profile(supplier, before.period.id)
  if (!current(ticket, supplier)) return
  if (fresh.latest?.id !== before.latest?.id) { const shown = error.value, loaded = loadProfile(), own = generation; await loaded; if (current(own, supplier)) { if (!error.value) error.value = shown || t('nonprofitDppo.profileChanged'); showError(null) } return }
  const { operations, calculation_accepted, form_manifest } = fresh.capabilities, ready = before.capabilities.calculation_ready === true, finalize = operations?.finalize
  const findings = before.capabilities.preparation_findings.filter(finding => finding.code !== NOT_ACCEPTED_CODE && finding.code !== finalize?.code)
  if (ready && finalize && !finalize.allowed) findings.push({ code: finalize.code ?? '', message: finalize.message ?? '' })
  legal.value = { ...before, capabilities: { ...before.capabilities, operations, calculation_accepted, form_manifest, filing_ready: ready && (finalize ? finalize.allowed : fresh.capabilities.filing_ready), preparation_findings: findings } }
 } catch (e) {
  if (!current(ticket, supplier)) return
  error.value = message(e)
  distrustOperations()
 }
}
/** Bez nového stavu nesmí po změně akceptace zůstat operace nabídnuté jako dostupné. Důvody, které na akceptaci nezávisí, platí dál. */
function distrustOperations() {
 if (!legal.value) return
 const caps = legal.value.capabilities, unknown = { allowed: false, code: null, message: t('nonprofitDppo.operations.unknown') }
 const operations = caps.operations && Object.fromEntries(Object.entries(caps.operations).map(([key, op]) => [key, key !== 'compute' && op && (op.allowed || op.code === NOT_ACCEPTED_CODE) ? { ...op, ...unknown } : op]))
 legal.value = { ...legal.value, capabilities: { ...caps, operations, filing_ready: false } }
}

const nativeProofMatches = computed(() => legal.value?.capabilities.native_dppo === true && Boolean(native.value?.nonprofit_filing_proof_hash && native.value.computed.nonprofit) && native.value?.return.type === 'po' && native.value.return.year === legal.value.period.fiscal_year && native.value.podklady.accounting_decree === '504' && (native.value.podklady.period as { id?: number } | undefined)?.id === legal.value.period.id)
const preliminary = computed(() => nativeProofMatches.value && native.value?.preliminary === true)
const filingReady = computed(() => Boolean(legal.value && !acceptanceFailed.value && acceptance.value?.accepted !== false && nativeProofMatches.value && !preliminary.value && legal.value.capabilities.filing_ready === true && canFinalize(legal.value.capabilities)))
/** Zveřejněná struktura nepřijímá začátek období: chybu nejde opravit v datech, jen vysvětlit a odkázat na zdroj. */
const formPeriodUnsupported = computed(() => Object.values(legal.value?.capabilities.operations ?? {}).some(op => op?.code === 'nonprofit_dppo_form_period_not_supported'))
const supported = computed(() => legal.value?.capabilities.operations?.compute?.allowed !== false)
const nativeResult = computed<NativeResult>(() => {
 if (!legal.value || !calculationReady(legal.value.capabilities)) return 'none'
 if (!props.canReadReports) return 'forbidden'
 if (nativeFailure.value) return nativeFailure.value.kind
 if (!native.value) return 'none'
 return !nativeProofMatches.value ? 'mismatch' : preliminary.value ? 'preliminary' : 'ok'
})
/** Formulář platí, jen dokud k němu má stav obrazovky důvod. Rozepsaná akceptace zůstává vidět i po ztrátě připravenosti, jen nejde uložit. */
const activeForm = computed(() => openedForm.value === 'accept' ? (legal.value && acceptance.value && !acceptance.value.accepted && acceptance.value.can_change ? 'accept' : null)
 : openedForm.value === 'revoke' ? (acceptance.value?.accepted && acceptance.value.can_change ? 'revoke' : null)
 : openedForm.value === 'profile' && legal.value?.latest && props.canManage && !periodLocked(legal.value.period) ? 'profile' : null)
/** Proč po ověření není k dispozici výpočet přiznání; kartu Snížení i Přiznání vysvětluje stejně. */
const nativeReason = computed(() => nativeFailure.value?.message ?? (nativeResult.value === 'mismatch' ? t('nonprofitDppo.reductionState.mismatch') : ''))
const acceptanceHelps = computed(() => Boolean(legal.value) && nonprofitDppoAcceptanceHelps({ supported: supported.value, formPeriodUnsupported: formPeriodUnsupported.value, nativeReason: nativeReason.value || (preliminary.value ? t('nonprofitDppo.notReadyPreliminary') : ''), finalize: legal.value?.capabilities.operations?.finalize }))
/** Akceptovat jde jen ověřený výpočet, který se podařilo načíst; rozepsaný formulář jinak zůstane vidět bez možnosti uložit. */
const canSubmitAcceptance = computed(() => Boolean(legal.value && calculationReady(legal.value.capabilities) && !nativeReason.value))
/** Období ani profil ještě nedorazily; do té doby stránka karty nemá. */
const loading = computed(() => !legal.value && !periodsFailed.value && !profileFailed.value && (busy.value || !periodsLoaded.value))
/** Formulář ani rekapitulace ve skrytém kroku neberou hlavní tlačítko kroku, který je na obrazovce. */
const reviewShown = computed(() => Boolean(pending.value) && (!shownStep.value || shownStep.value === (pending.value!.kind === 'profile' ? 'profile' : 'savings')))
const formShown = computed(() => !shownStep.value || shownStep.value === (activeForm.value === 'profile' ? 'profile' : 'acceptance'))
const nextStep = computed(() => {
 const caps = legal.value?.capabilities, finalize = caps?.operations?.finalize
 return nonprofitDppoNextStep({
  loading: loading.value,
  uncertain: uncertain.value || reductionState.value.uncertain, loadFailed: periodsFailed.value || profileFailed.value, outdated: outdated.value, hasPeriods: periods.value.length > 0, periodSelected: Boolean(legal.value),
  reviewOpen: reviewShown.value, form: !formShown.value || (activeForm.value === 'accept' && !canSubmitAcceptance.value) ? null : activeForm.value, supported: supported.value, hasProfile: Boolean(legal.value?.latest), periodLocked: Boolean(legal.value && periodLocked(legal.value.period)),
  stepTodo: props.stepTodo, readinessWaits: props.readinessWaits,
  readinessChecked: caps?.readiness_checked === true || Boolean(caps && calculationReady(caps)), calculationReady: Boolean(caps && calculationReady(caps)),
  failedStep: firstFailedStep(caps?.readiness_steps), native: nativeResult.value,
  finalizeBlock: finalize && !finalize.allowed ? finalize.code ?? '' : null, accepted: acceptance.value ? acceptance.value.accepted : caps?.calculation_accepted !== false, filingReady: filingReady.value,
  can: { manage: props.canManage, writeAccounting: props.canWriteAccounting, createPeriod: props.canCreatePeriod, accept: acceptance.value?.can_change === true },
 })
})
const actions = computed<ActionItem[]>(() => {
 const step = nextStep.value, id = String(legal.value?.period.id ?? '')
 const assessment = assessmentProblem.value ? assessmentFix(Number(id), assessmentProblem.value, false).to : { name: 'accounting-nonprofit-tax', params: { id } }
 const refreshAction: ActionItem = { key: 'refresh', label: t('nonprofitDppo.refresh'), icon: 'cycle', variant: step === 'refresh' ? 'primary' : 'neutral', tier: step === 'refresh' ? 'primary' : 'secondary', disabled: locked.value, run: () => { void refresh() } }
 const primary: Partial<Record<typeof step, ActionItem>> = {
  createPeriod: { key: 'create-period', label: t('nonprofitDppo.createPeriod'), icon: 'calendar', variant: 'primary', to: { name: 'accounting-periods' } },
 }
 const main = primary[step]
 return [...(main ? [{ ...main, tier: 'primary' as const, disabled: locked.value }] : []), refreshAction,
  { key: 'assessment', label: t('nonprofitDppo.assessment'), icon: 'clipboardCheck', variant: 'neutral', tier: 'secondary', show: Boolean(legal.value) && step !== 'assessment', disabled: locked.value, to: assessment }]
})
/** Potvrzení posouzení je hlavní akce, jen dokud ho neověřila připravenost; pak stojí u jejího řádku. */
/** V panelu připravenosti je hlavní oprava u řádku i tehdy, když formulář profilu stojí ve vedlejším kroku. Panely pod sebou mají plné tlačítko jen v profilu. */
const readinessNext = computed(() => nextStep.value !== 'profileForm' && nextStep.value !== 'editProfile' ? nextStep.value : shownStep.value ? 'editProfile' as const : 'none' as const)
const assessmentActions = computed<ActionItem[]>(() => {
 const period = legal.value?.period.id ?? 0, fix = assessmentProblem.value ? assessmentFix(period, assessmentProblem.value, props.canWriteAccounting && !!legal.value && !periodLocked(legal.value.period)) : null
 return [{ key: 'open-assessment', label: t(fix?.label ?? 'nonprofitDppo.readiness.links.sources'), icon: 'clipboardCheck', variant: 'primary', tier: ['assessment', 'findings'].includes(nextStep.value) && (shownStep.value === 'assessment' || !legal.value?.capabilities.readiness_checked) ? 'primary' : 'secondary', disabled: locked.value,
  to: fix?.to ?? { name: 'accounting-nonprofit-tax', params: { id: String(period) } } }]
})
/** Co ověření odmítlo na posouzení nebo podkladech: krok to musí říct sám, i když je poslední revize potvrzená. */
const assessmentProblem = computed(() => {
 const failed = legal.value?.capabilities.readiness_checked ? firstFailedStep(legal.value.capabilities.readiness_steps) : null
 return failed && (failed.step === 'sources' || failed.step === 'profile_match') ? failed : null
})
const profileProblem = computed(() => {
 const failed = legal.value?.capabilities.readiness_checked ? firstFailedStep(legal.value.capabilities.readiness_steps) : null
 return failed?.step === 'legal_profile' ? failed.message ?? '' : ''
})
const assessmentState = computed(() => assessment.value ? assessment.value.status ?? 'missing' : 'unknown')
/** Proč snížení zatím nejde zadat; výpočet, který k němu patří, se nenačetl. */
const reductionBlock = computed(() => {
 const caps = legal.value?.capabilities
 if (!caps || (native.value?.computed.nonprofit && nativeProofMatches.value)) return ''
 if (!supported.value) return caps.operations?.compute?.message ?? ''
 if (legal.value && !legal.value.latest && !calculationReady(caps)) return periodLocked(legal.value.period) ? t('nonprofitDppo.reductionState.profileClosed') : t(props.canManage ? 'nonprofitDppo.reductionState.profile' : 'nonprofitDppo.profileNoRight')
 if (calculationReady(caps)) return nativeResult.value === 'forbidden' ? t('nonprofitDppo.reductionState.noRight') : nativeReason.value
 const failed = caps.readiness_checked ? firstFailedStep(caps.readiness_steps) : null
 return failed ? t('nonprofitDppo.reductionState.fixFirst', { step: t(`nonprofitDppo.readiness.steps.${failed.step}`) }) : t('nonprofitDppo.reductionState.check')
})
/** Server posílá ustanovení jako kód; neznámý zůstane, jak přišel. */
const FILING_BASES = ['zdp_38m', 'zdp_38mb_a', 'zdp_38mb_b']
function filingBasis(code: string) { return FILING_BASES.includes(code) ? t(`nonprofitDppo.filingBasis.${code}`) : code }
const profileReviewData = computed(() => pending.value?.kind === 'profile' ? pending.value.body : null)

async function openForm(form: 'profile' | 'accept' | 'revoke' | null) {
 if (locked.value) return
 // Otevřený je jen jeden formulář: rozepsaný se nesmí schovat ani smazat bez dotazu.
 const leavesProfile = activeForm.value === 'profile' && form !== 'profile'
 if (((leavesProfile && profileDirty.value) || differs(acceptanceForm, emptyAcceptanceForm())) && (!await confirmDiscardChanges() || locked.value)) return
 if (leavesProfile) Object.assign(profileForm, profileFormOf(legal.value?.latest))
 Object.assign(acceptanceForm, emptyAcceptanceForm())
 openedForm.value = form
 // I po zrušení formuláře: tlačítko, které ho zavřelo, zmizelo a fokus by spadl na začátek stránky.
 await nextTick(); focusCard(form === 'profile' || (!form && leavesProfile) ? 'profile' : 'acceptance', Boolean(form))
}
async function cancelProfile() {
 if (locked.value || (profileDirty.value && !await confirmDiscardChanges())) return
 Object.assign(profileForm, profileFormOf(legal.value?.latest)); openedForm.value = null
 await nextTick(); focusCard('profile')
}
/** Krok úspor otevřený z odkazu stojí na místě i během prvního čtení. */
const savingsShown = computed(() => savingsFailed.value || Boolean(savings.value?.sources.length) || (selected.value === 'savings' && !savings.value && savingsLoading.value))
/** Firma úspory nemá: krok z adresy se zruší i v ní. */
watch(() => selected.value === 'savings' && Boolean(savings.value) && !savingsLoading.value && !savingsShown.value, gone => { if (gone) selected.value = null })
/** Otevřený krok; krok, který mezitím zmizel, nahradí ten na řadě. */
const shownStep = computed<NonprofitDppoStepKey | null>(() => {
 if (!props.currentStep || props.currentStep === 'loading') return null
 return selected.value && (selected.value !== 'savings' || savingsShown.value) ? selected.value : props.currentStep
})
/** Panely zůstávají na stránce i skryté, aby se přepnutím kroku neztratil rozepsaný formulář. */
const visible = (card: NonprofitDppoStepKey) => !props.currentStep || shownStep.value === card
const noticeFor = (card: NonprofitDppoStepKey) => shownStep.value === card ? notice.value : ''
/** Otevře krok, posune na něj stránku a zaměří nadpis (`field` = první pole formuláře, `focus` = false jen posune). Hledá jen ve vlastní ploše, stránka může být otevřená ve více panelech. */
function focusCard(card: NonprofitDppoStepKey, field = false) {
 selected.value = card
 void nextTick(() => scrollToCard(card, field, true))
}
const panelOf = (card: NonprofitDppoStepKey) => root.value?.querySelector<HTMLElement>(`article[data-step="${card}"]`)
function scrollToCard(card: NonprofitDppoStepKey, field: boolean, focus: boolean) {
 const element = panelOf(card)
 if (!element) return
 element.scrollIntoView?.({ block: 'start', behavior: 'smooth' })
 const target = (field && element.querySelector<HTMLElement>('fieldset:not(:disabled) select, fieldset:not(:disabled) textarea')) || element.querySelector<HTMLElement>('h2')
 if (focus) target?.focus({ preventScroll: true })
}
/** Krok vybraný v seznamu. */
function openStep(card: NonprofitDppoStepKey) { if (locked.value) return; notice.value = ''; focusCard(card) }
/** Dokončený krok potvrdí a ukáže další na řadě, stejně jako průvodce uzávěrkou. */
const DONE_STEP = { profile: 'profile', readiness: 'readiness', reduction: 'reduction', use: 'savings', reverse: 'savings', accept: 'acceptance', revoke: 'acceptance' } as const
async function advance(done: keyof typeof DONE_STEP) {
  // Čeká-li odkaz, otevře se jeho krok, ne další v pořadí; co se uložilo, řekne tam.
  if (link) { link.done = t(`nonprofitDppo.done.${done}`); return }
 const shown = period.value
 notice.value = t(`nonprofitDppo.done.${done}`); selected.value = null
 await assessmentLoad; await nextTick(); await nextTick()
 if (alive && period.value === shown && !selected.value) scrollToCard(shownStep.value ?? DONE_STEP[done], false, document.hasFocus())
}
function reductionChanged(state: typeof reductionState.value) {
 const ended = reductionState.value.locked && !state.locked
 reductionState.value = state
 if (ended && state.failed && link) { selected.value = 'reduction'; dropLink() }
}
/** Bez uložení (přiznání mezitím změnil někdo jiný) zůstane krok otevřený i s hláškou editoru. */
function reductionUpdated(state: NonprofitDppoState, saved: boolean) {
 native.value = state
 if (saved) void advance('reduction')
 else selected.value = 'reduction'
}
/** Chybu akce ukáže v kartě, ze které vzešla, a přesune na ni stránku i fokus: hláška mimo obrazovku vypadá, jako by se nic nestalo. */
function showError(card: NonprofitDppoStepKey | null) {
 if (!error.value) return
 errorCard.value = card
 if (card) selected.value = card
 if (!uncertain.value) dropLink()
 void nextTick(() => {
  const element = root.value?.querySelector<HTMLElement>('[data-action-error]')
  element?.scrollIntoView?.({ block: 'center', behavior: 'smooth' })
  // Píše-li uživatel mezitím v jiném panelu, klávesnici mu nebere.
  if (document.hasFocus()) element?.focus({ preventScroll: true })
 })
}
const errorIn = computed(() => errorCard.value && (errorCard.value === 'savings' ? savingsShown.value : legal.value) ? errorCard.value : null)
const cardError = (card: NonprofitDppoStepKey) => errorIn.value === card ? error.value : ''
defineExpose({ openStep })
/** Kroky, jejichž formulář má neuložené změny; přepnutím se neztratí, seznam je jen označí. */
const unsaved = computed(() => {
 const drafts: Partial<Record<NonprofitDppoStepKey, boolean>> = { profile: profileDirty.value, reduction: reductionState.value.dirty, savings: savingsDirty.value, acceptance: differs(acceptanceForm, emptyAcceptanceForm()) }
 return (Object.keys(drafts) as NonprofitDppoStepKey[]).filter(key => drafts[key])
})

/** Snížení podle § 20 uložené v návrhu přiznání, v celých Kč. */
const savedReduction = computed(() => native.value ? Number((native.value.return.inputs.nonprofit as { reduction_kc?: number } | undefined)?.reduction_kc ?? 0) : null)
/** Jen úspory, které se používají ve vybraném období; nová, k níž další období ještě neexistuje, sem nepatří. */
const savingsUsed = computed(() => {
 const valid = usableSources.value.filter(s => !s.void && followingStart(s) === selectedPeriod.value?.starts_on), sum = (pick: (s: SavingSource) => string) => valid.reduce((total, s) => total + Number(pick(s)), 0)
 const remaining = sum(s => s.remaining_cents), used = sum(s => s.source.saving_cents) - remaining
 return used > 0 ? { used, remaining } : null
})
const status = computed<NonprofitDppoStatus>(() => {
 // Profil jiného než vybraného období se nikdy neposílá: po přepnutí platí `loading`, dokud nedojdou údaje nového období.
 const own = legal.value?.period.id === period.value ? legal.value : null, caps = own?.capabilities, checked = Boolean(own && caps?.readiness_checked)
 return {
  supplier: props.supplier, period: selectedPeriod.value ?? null, locked: locked.value,
  loading: assessmentLoading.value || (!own && !periodsFailed.value && !profileFailed.value && (busy.value || !periodsLoaded.value || period.value !== 0)),
  profile: own?.latest ?? null, profileError: !own && (periodsFailed.value || profileFailed.value),
  readiness: { checked, reload: checked && ['network', 'mismatch'].includes(nativeResult.value), calculationReady: checked && caps?.calculation_ready === true, steps: checked ? caps?.readiness_steps ?? [] : [] },
  acceptance: own ? acceptance.value : null, acceptanceError: acceptanceFailed.value, acceptanceHelps: Boolean(own) && acceptanceHelps.value, outdated: outdated.value, assessment: own ? assessment.value : null, filingReady: Boolean(own) && filingReady.value, finalized: Boolean(own) && native.value?.return.status === 'final', reduction: savedReduction.value, savings: savingsShown.value, savingsFailed: savingsFailed.value || !savings.value, savingsUsed: savingsUsed.value, unsaved: unsaved.value,
  formPeriodUnsupported: Boolean(own) && formPeriodUnsupported.value,
  returnBlock: caps ? nonprofitDppoReturnBlock(caps) : null,
 }
})
watch(status, value => emit('status', value), { immediate: true })
</script>
<template>
 <section ref="root" class="min-w-0 space-y-4" :aria-busy="busy">
  <header class="flex flex-wrap items-start justify-between gap-3">
   <div class="min-w-0">
    <h1 class="text-2xl font-semibold">{{ t('nonprofitDppo.title') }}</h1>
    <div v-if="periods.length" class="mt-1.5 flex flex-wrap items-center gap-2" data-test="period-row">
     <select :value="period" data-field="period" :aria-label="t('nonprofitDppo.period')" :class="formControl" :disabled="locked" @change="choosePeriod"><option v-if="!period" :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="p in periods" :key="p.id" :value="p.id">{{ formatDate(p.starts_on) }} – {{ formatDate(p.ends_on) }}</option></select>
     <span v-if="selectedPeriod" class="rounded px-2 py-0.5 text-xs font-medium" :class="accountingPeriodStatusClass(selectedPeriod.status)" data-test="period-status">{{ t(`accounting.closing.status.${selectedPeriod.status}`) }}</span>
    </div>
    <p v-if="!selectedPeriod" class="mt-1 text-sm text-neutral-500">{{ t('nonprofitDppo.intro') }}</p>
   </div>
   <ActionBar :actions="actions" />
  </header>
  <p v-if="error && !errorIn" role="alert" tabindex="-1" data-action-error class="focus:outline-none rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-700">{{ error }}</p><p v-if="notice && !shownStep" role="status" class="rounded-lg border border-success-300 bg-success-50 p-3 text-success-700 dark:text-success-800">{{ notice }}</p>
  <p v-if="unknownPeriod && period" role="status" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="unknown-period">{{ t('nonprofitDppo.unknownPeriod') }}</p>
  <p v-if="missingYear" role="status" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="missing-year">{{ t('nonprofitDppo.missingYear', { year: fiscalPeriodLabel(missingYear) }) }}</p>
  <p v-if="selectedPeriod && selectedPeriod.ends_on >= appIsoDate()" class="text-sm text-neutral-500" data-test="period-running">{{ t('nonprofitDppo.periodRunning') }}</p>
  <p v-if="periodsLoaded && !periods.length" class="text-sm text-neutral-600" data-test="no-periods">{{ t(canCreatePeriod ? 'nonprofitDppo.noPeriods' : 'nonprofitDppo.noPeriodsNoRight') }}</p>
  <p v-if="loading" role="status" class="text-sm text-neutral-500" data-test="loading">{{ t('common.loading') }}</p>
  <p v-if="outdated" role="status" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="outdated">{{ t('nonprofitDppo.outdated') }}</p>
  <StepListLayout>
  <template #steps><slot name="progress" :selected="shownStep" /></template>
  <template v-if="legal && currentStep !== 'loading'">
   <NonprofitDppoProfileCard v-show="visible('profile')" v-model:form="profileForm" v-model:acknowledged="acknowledged" :legal="legal" :can-manage="canManage" :editing="activeForm === 'profile'" :primary="nextStep === 'profileForm'" :edit-primary="nextStep === 'editProfile'" :incomplete="profileIncomplete" :confirm-primary="nextStep === 'confirmForm'" :locked="locked" :busy="busy" :uncertain="uncertain" :review="profileReviewData" :problem="shownStep === 'profile' ? profileProblem : ''" :error="cardError('profile')" :notice="noticeFor('profile')" @edit="openForm('profile')" @cancel="cancelProfile" @review="profileReview" @confirm="confirm" />
   <StepPanel v-show="visible('assessment')" data-step="assessment" :title="t('nonprofitTaxProgress.steps.assessment')" :description="t('nonprofitDppo.assessmentHelp')" :notice="noticeFor('assessment')">
    <p data-test="assessment-state"><StatusBadge :tone="assessmentState === 'confirmed' ? (assessmentProblem || assessment?.legal_status?.conflict !== false || assessment.legal_status.manual ? 'neutral' : 'success') : assessmentState === 'unknown' ? 'neutral' : 'warning'">{{ t(`nonprofitDppo.assessmentState.${assessmentState}`, { revision: assessment?.revision_no ?? 0 }) }}</StatusBadge></p>
    <p v-if="shownStep === 'assessment' && assessmentProblem?.message" class="text-sm text-warning-700" data-test="assessment-problem">{{ assessmentProblem.message }}</p>
    <p v-if="(assessmentState !== 'confirmed' || assessmentProblem) && periodLocked(legal.period)" class="text-sm text-warning-700">{{ t(String(legal.period.status) === 'approved' ? 'nonprofitDppo.readiness.approvedPeriod' : 'nonprofitDppo.readiness.closedPeriod') }}</p>
    <p v-else-if="assessmentState !== 'confirmed' && !canManage" class="text-sm text-neutral-500">{{ t('nonprofitDppo.readiness.assessmentNoRight') }}</p>
    <ActionBar align-start :actions="assessmentActions" />
   </StepPanel>
   <NonprofitDppoReadinessCard v-show="visible('readiness')" :legal="legal" :supported="supported" :can-manage="canManage" :can-write-accounting="canWriteAccounting" :next-step="readinessNext" :locked="locked" :loading="checking" :error="cardError('readiness')" :notice="noticeFor('readiness')" :finding-count="findingCount" :finding-total="findingTotal" :recheck="recheckAfterSaving" @check="checkReadiness" @profile="focusCard('profile')" />
   <StepPanel v-show="visible('reduction')" data-step="reduction" :title="t('nonprofitTaxProgress.steps.reduction')" :description="t('nonprofitDppo.reductionHelp')" :error="cardError('reduction')" :notice="noticeFor('reduction')">
    <p v-if="reductionBlock" class="text-sm text-neutral-500" data-test="reduction-block">{{ reductionBlock }}</p>
    <p v-if="native?.return.status === 'final'" class="text-sm text-neutral-500" data-test="reduction-final">{{ t('nonprofitDppo.reductionState.final') }}</p>
    <p v-else-if="native && !canEditReturn" class="text-sm text-neutral-500" data-test="reduction-no-right">{{ t('nonprofitDppo.reductionState.noWrite') }}</p>
    <dl v-if="native?.computed.nonprofit" class="grid gap-3 sm:grid-cols-2"><div><dt>{{ t('nonprofitDppo.filingObligation') }}</dt><dd>{{ t(native.computed.nonprofit.filing_obligation.required ? 'nonprofitDppo.required' : 'nonprofitDppo.notRequired') }} · {{ filingBasis(native.computed.nonprofit.filing_obligation.legal_basis) }}</dd></div><div><dt>{{ t(preliminary ? 'nonprofitDppo.taxSavingPreliminary' : 'nonprofitDppo.taxSaving') }}</dt><dd>{{ kc(native.computed.nonprofit.saving.saving_kc) }}</dd></div></dl>
    <InvalidReturnInputs v-if="native" :items="native.invalid_inputs ?? []" :can-edit="Boolean(canEditReturn && native.return.status === 'draft')" :busy="locked" @remove="removeInvalidInput" />
    <NonprofitDppoReductionEditor v-if="native?.computed.nonprofit" :supplier="supplier" :state="native" :next-period-missing="nextPeriodMissing" :can-edit="Boolean(nativeProofMatches && canEditReturn && legal.capabilities.can_edit_reduction) && !busy && !uncertain" @updated="reductionUpdated" @state="reductionChanged" />
   </StepPanel>
  </template>
  <NonprofitDppoSavingsCard v-if="savingsShown && currentStep !== 'loading'" v-show="visible('savings')" v-model:form="savingsForm" v-model:acknowledged="acknowledged" :sources="usableSources" :elsewhere="otherSources" :periods="periods" :source="source" :cost="cost" :reversible="reversible" :plan="plan" :review-open="Boolean(pending && pending.kind !== 'profile')" :writable="savingsWritable" :can-manage="canManage" :confirm-primary="nextStep === 'confirmForm'" :stale="savingsLoading || savingsFailed" :locked="locked" :busy="busy" :uncertain="uncertain" :failed="savingsFailed" :incomplete="savingIncomplete" :error="cardError('savings')" :notice="noticeFor('savings')" @review="reviewSaving" @confirm="confirm" @period="switchPeriod" @retry="loadSavings" />
  <template v-if="legal && currentStep !== 'loading'">
   <NonprofitDppoAcceptanceCard v-show="visible('acceptance')" :reduction="savedReduction" v-model:form="acceptanceForm" :legal="legal" :acceptance="acceptance" :acceptance-failed="acceptanceFailed" :native-reason="nativeReason" :acceptance-helps="acceptanceHelps" :form-period-unsupported="formPeriodUnsupported" :open="activeForm === 'profile' ? null : activeForm" :next-step="nextStep" :locked="locked" :error="cardError('acceptance')" :notice="noticeFor('acceptance')" @open="openForm" @change="changeAcceptance" @retry="retryAcceptance" @reduction="focusCard('reduction')" />
   <NonprofitDppoReturnCard v-show="visible('return')" :legal="legal" :native="native" :native-result="nativeResult" :native-reason="nativeReason" :filing-ready="filingReady" :form-period-unsupported="formPeriodUnsupported" :can-read-reports="canReadReports" :next-step="nextStep" :notice="noticeFor('return')" />
  </template>
  </StepListLayout>
 </section>
</template>
