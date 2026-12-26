<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { apiErrorCode } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6Draft, J6DraftEnvelope, J6TaxDecision } from '@/api/nonprofitTaxJ6Types'
import type { PeriodRecordItem, PeriodRecordMode, PeriodRecordScope } from '@/api/nonprofitTaxPeriodRecords'
import { BTN_DISABLED_NOTE, ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formSubBox } from '@/components/ui/formStyles'
import StepPanel from '@/components/ui/StepPanel.vue'
import { useToast } from '@/composables/useToast'
import J6PeriodFundingItems, { type FundingListItem } from './J6PeriodFundingItems.vue'
import J6PeriodRecordDifferences from './J6PeriodRecordDifferences.vue'
import J6PeriodRecordList from './J6PeriodRecordList.vue'
import { activityKindLabel, loadActivityKinds, titleLabel, utcDateTimeLabel } from './j6Labels'
import { PERIOD_FUNDING_CLASSES, planActions } from './j6PeriodFunding'
import { PERIOD_RECORD_CLASSES, PERIOD_RECORD_RENEWED, invalidatedByPlan, offersReplace, periodEntryLabel, periodErrorMessage, periodRowLabel, savedForLabel, performedClasses, touchesOtherRows, writesSomething, writtenCount } from './j6PeriodRecords'
import { useJ6PeriodRecords } from './useJ6PeriodRecords'

/**
 * Rozhodnutí uložená k období (#402 bod 8): účetní uloží rozhodnutí konceptu pro ostatní a po resetu, nebo uložená použije.
 * Nejdřív vždy náhled s počty, zápis až po potvrzení. Přepsání cizího a nahrazení ručního rozhodnutí je výslovná volba.
 * Chyby hlásí pracovní plocha; důvod zastavení zůstane i u panelu.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  /** Bez konceptu zbývá jen seznam uložených. */
  draft: J6Draft | null
  canManage: boolean
  /** Uložit a použít teď nejde; zrušení uložených na stavu konceptu nezávisí. */
  disabled: boolean
  disabledReason?: string
  /** Na ploše běží jiná akce. */
  busy?: boolean
  /** Uzavřené období: uložená rozhodnutí se jen zobrazí. */
  locked?: boolean
  /** Založí na začátku zápisu hlášku pro případ, že uživatel mezitím odejde. */
  leaveReport?: () => (message: string) => void
}>()
const emit = defineEmits<{
  /** Koncept po použití uložených rozhodnutí. */
  changed: [envelope: J6DraftEnvelope]
  failed: [error: unknown]
  /** Po zápisu není jisté, že plocha drží aktuální koncept. */
  outdated: []
  /** Začíná nová akce: hláška předchozí už neplatí. */
  started: []
  /** Zrušena uložená rozhodnutí období. */
  cancelled: []
  /** Zápis k období proběhl, celý nebo zčásti; `head` = stav období po něm (id posledního záznamu). */
  stored: [head: number]
  /** Náhled je hotový nad tímto stavem období (id posledního záznamu). */
  planned: [head: number]
  busy: [value: boolean]
  /** Běží zápis: plocha zatím nenačte přehled. */
  writing: [value: boolean]
  /** Změněný řádek: otevřít editor předvyplněný uloženým rozhodnutím. */
  assess: [target: { source_id: string; payload: J6TaxDecision; decided: boolean }]
}>()
const { t, te, locale } = useI18n()
const toast = useToast()
const records = useJ6PeriodRecords({ supplierId: () => props.supplierId, periodId: () => props.periodId, draftId: () => props.draft?.id ?? 0 })
const { phase, plan, result, failure, done } = records
const replace = ref(false)
const listOpen = ref(false)
const listToken = ref(0)
const kinds = ref<DimensionValue[]>([])
const section = ref<HTMLElement | null>(null)
/** Skupina, na kterou je akce omezená (popisek pro uživatele). */
const group = ref('')
/** Zápis včetně následného načtení konceptu. */
const acting = ref(false)
const cancelling = ref(false)
/** Koncept nebo uložená rozhodnutí se od náhledu změnily: místo něj se nabídne nový. */
const outdated = ref(false)
const replaceBox = ref<HTMLInputElement | null>(null)

const running = computed(() => phase.value === 'planning' || acting.value || cancelling.value || fundingBusy.value)
const blocked = computed(() => props.disabled || !!props.busy || running.value)
const classes = computed(() => plan.value ? PERIOD_RECORD_CLASSES[plan.value.mode].filter(name => (plan.value!.counts[name] ?? 0) > 0) : [])
/** Výsledek uvádí jen provedené změny. Stav konceptu a co zbývá, může za chvíli být jiné, ukáže je nový náhled. */
const performed = computed(() => {
  if (!result.value) return { classes: [], activities: [], funding: [] }
  const { mode, replace: replaced, counts, activities, funding: written } = result.value
  const names = performedClasses(mode, replaced)
  return { classes: names.filter(name => (counts[name] ?? 0) > 0), activities: activities.filter(item => names.includes(item.class)),
    funding: (['pool', 'link'] as const).map(kind => ({ kind, count: written[kind] ?? 0 })).filter(item => item.count > 0) }
})
/** Řádky k řešení a zvlášť ty pro informaci: uložení znovu zavede dřív zrušené, nebo vlastní rozhodnutí po zrušení uloženého zůstává. */
const listOf = (item: string) => PERIOD_RECORD_RENEWED.includes(item) ? 'renewed' : item === 'kept' ? 'kept' : 'items'
const itemLists = computed(() => plan.value ? (['items', 'renewed', 'kept'] as const).map(name => ({
  name, rows: plan.value!.items.filter(item => listOf(item.class) === name),
  total: Object.entries(plan.value!.itemTotals).reduce((total, [item, count]) => total + (listOf(item) === name ? count : 0), 0),
})).filter(list => list.rows.length) : [])
const replaceable = computed(() => !!plan.value && offersReplace(plan.value))
const invalidated = computed(() => plan.value ? invalidatedByPlan(plan.value, replace.value) : [])
/** Proč zapsat nejde nic: čeká to na volbu, na vypsané řádky, nebo opravdu nic není. */
const nothingKey = computed(() => {
  if (!plan.value) return ''
  if (replaceable.value && !replace.value) return 'nothingReplace'
  return plan.value.items.length || plan.value.activities.length || plan.value.funding.some(item => item.plan.item_count) ? 'nothingListed' : 'nothing'
})
/** Fondy a vazby celého konceptu: počty tříd a záznamy k řešení. */
const funding = computed(() => (plan.value?.funding ?? []).map(({ kind, plan: step }) => ({ kind, step,
  classes: PERIOD_FUNDING_CLASSES[plan.value!.mode].filter(name => (step.counts[name] ?? 0) > 0),
  items: step.items.map((item): FundingListItem => ({ kind, key: item.record_key, text: t(`nonprofitTaxPeriodRecords.funding.${plan.value!.mode}.one.${item.class}`),
    reasons: item.reasons, reasonCount: item.reason_count, conflicts: item.conflicts, error: item.error?.message, saved: item.saved, actions: planActions(plan.value!.mode, item) })),
})).filter(item => item.classes.length))
const fundingBusy = ref(false)
const runnable = computed(() => !!plan.value && writesSomething(plan.value, replace.value))
/** Zapsat jde jen náhled revize, ze které vznikl. */
watch(() => [props.draft?.id, props.draft?.revision_no], ([id], [previous]) => {
  if (phase.value === 'planning' || (phase.value === 'planned' && id !== previous)) records.reset()
  else if (phase.value === 'planned') outdated.value = true
})
watch(running, value => emit('busy', value))
watch(() => acting.value || cancelling.value || fundingBusy.value, value => emit('writing', value))
let gone = false
onBeforeUnmount(() => {
  gone = true
  if (running.value) emit('busy', false)
  if (acting.value || cancelling.value || fundingBusy.value) emit('writing', false)
})
onMounted(async () => {
  try { kinds.value = await loadActivityKinds() } catch { /* Bez číselníku zůstane číslo druhu činnosti. */ }
})

const cancelledText = (saved: { author: string | null; created_at: string; note: string | null }) => t('nonprofitTaxPeriodRecords.cancelledActivity',
  { author: saved.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: utcDateTimeLabel(locale.value, saved.created_at) }) + (saved.note ? ' ' + t('nonprofitTaxPeriodRecords.cancelNote', { note: saved.note }) : '')
const kindLabel = (id: string) => activityKindLabel(t, kinds.value.find(kind => String(kind.id) === id), id)

async function open(mode: PeriodRecordMode, scope: PeriodRecordScope = {}, replacing = false, label = '') {
  if (blocked.value || !props.canManage || !props.draft) return
  // Zastaralý náhled se do přepočtu nevrací na obrazovku.
  if (outdated.value) records.reset()
  replace.value = replacing
  group.value = label
  outdated.value = false
  emit('started')
  section.value?.scrollIntoView?.({ block: 'nearest' })
  section.value?.focus({ preventScroll: true })
  const prepared = await records.prepare(mode, scope, props.draft.revision_no, replacing)
  if (prepared) emit('planned', prepared.head)
  else if (records.failure.value) emit('failed', records.failure.value)
}
/** Akce jednoho vypsaného řádku: rozhodnout změněný, přepsat uložené, nebo se k uloženému vrátit. */
function itemAction(mode: PeriodRecordMode, item: PeriodRecordItem) {
  const scope: PeriodRecordScope = { source_ids: [item.source_id] }
  if (mode === 'save') return item.class === 'overwrite' ? { label: 'overwriteOne', icon: ICONS.archive, run: () => open('save', scope, true) } : null
  // Zrušené jde rozhodnout znovu se stejným obsahem, stejně jako změněný řádek.
  if (['confirm', 'confirm_removed', 'removed', 'cancelled'].includes(item.class) && item.saved) {
    const payload = item.saved.payload
    return { label: 'assess', icon: ICONS.edit, run: () => emit('assess', { source_id: item.source_id, payload, decided: item.title !== null }) }
  }
  if ((item.class === 'manual' || item.class === 'manual_refused') && item.saved?.state === 'active' && !item.row_changed) return { label: 'revert', icon: ICONS.uturn, run: () => open('apply', scope, true) }
  return null
}
/** Nahrazení ručních rozhodnutí mění rozřazení řádků a přepsání rozhodnutí to, které fondy jde uložit: náhled se spočítá znovu. */
async function toggleReplace() {
  if (!plan.value || (plan.value.mode === 'save' && !funding.value.length)) return
  await open(plan.value.mode, plan.value.scope, replace.value, group.value)
  await nextTick()
  replaceBox.value?.focus()
}
/** Zaniklo tlačítko, které mělo fokus: vrátit ho na panel, aby klávesnice nezačínala od začátku stránky. */
async function keepFocus() {
  await nextTick()
  if (!gone && (!document.activeElement || document.activeElement === document.body)) section.value?.focus({ preventScroll: true })
}
function close() {
  records.reset()
  void keepFocus()
}
/** Zrušení ze seznamu: náhled už neodpovídá období a stav uložených verzí ukazují i návrhy přenosu na ploše. */
function cancelled() {
  outdated.value = true
  emit('cancelled')
}
/** Fond nebo vazbu změnila karta Financování: seznam uložených i náhled ukazují starší stav období. */
function periodChanged() {
  outdated.value = true
  listToken.value++
}
/** Převzetí nebo zrušení jednoho záznamu ze seznamu náhledu. */
function fundingChanged(value: J6DraftEnvelope | null) {
  listToken.value++
  if (value) emit('changed', value)
  else cancelled()
}
function refresh() {
  if (plan.value) void open(plan.value.mode, plan.value.scope, replace.value, group.value)
}
/** Co po zápisu zbývá vyřešit: nový náhled téhož rozsahu. */
function showRest() {
  if (result.value) void open(result.value.mode, result.value.scope, false, group.value)
}
async function run() {
  if (blocked.value || !runnable.value || outdated.value || !props.draft) return
  emit('started')
  const mode = plan.value!.mode
  const { supplierId, periodId } = props
  const { id, revision_no: before } = props.draft
  const left = () => gone || supplierId !== props.supplierId || periodId !== props.periodId || id !== props.draft?.id
  const report = props.leaveReport?.()
  acting.value = true
  try {
    const out = await records.run(replace.value)
    if (!out) return
    const count = writtenCount(mode, out.counts, out.replace)
    const interrupted = () => {
      if (!out.complete) report?.([t('nonprofitTaxPeriodRecords.' + (out.failure ? 'leftStopped' : 'left'), { count: out.changes }), out.failure ? periodErrorMessage(t, te, out.failure) : ''].filter(Boolean).join(' '))
    }
    if (out.left || left()) return interrupted()
    listToken.value++
    // Koncept předat dřív než chybu: jeho převzetí hlášku plochy smaže.
    // Po chybě i beze změny známé revize: odpověď zapsané dávky se mohla ztratit.
    // Nenačtený koncept, cizí revize nebo ztracená odpověď (dávka se může zapsat i po načtení): srovná to jen nový přehled.
    let uncertain = false
    if (out.revision !== before || (mode === 'apply' && !out.complete)) {
      try {
        const envelope = await nonprofitTaxJ6Api.getDraft(supplierId, periodId, id)
        if (left()) return interrupted()
        emit('changed', envelope)
        uncertain = envelope.draft.revision_no !== out.revision || (!out.complete && !apiErrorCode(out.failure))
      } catch (value) {
        uncertain = true
        if (out.complete && !left()) emit('failed', value)
      }
    }
    if (left()) return interrupted()
    // Uložení revizi konceptu nemění, karty Financování by jinak dál ukazovaly dřívější stav.
    emit('stored', out.head)
    if (!out.complete) emit('failed', out.failure)
    else {
      const written = performed.value.funding.map(item => t(`nonprofitTaxPeriodRecords.funding.${mode}.written.${item.kind}`, { count: item.count }))
      toast.success([...(count || !written.length ? [t(`nonprofitTaxPeriodRecords.${mode}.done`, { count }, count)] : []), ...written].join(' '))
    }
    if (uncertain) emit('outdated')
  } finally {
    acting.value = false
    void keepFocus()
  }
}
defineExpose({ open, periodChanged })
</script>

<template>
  <!-- Obal nese fokus po zavření náhledu, vzhled panelu je sdílený se sousedními bloky plochy. -->
  <div ref="section" data-test="period-records" tabindex="-1" role="region" :aria-label="t('nonprofitTaxPeriodRecords.title')" class="rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-400">
  <StepPanel class="text-sm" :title="t('nonprofitTaxPeriodRecords.title')" :description="t('nonprofitTaxPeriodRecords.help')">
    <template #aside>
      <div class="flex flex-wrap gap-2">
        <template v-if="props.canManage && props.draft && !props.locked">
          <button type="button" data-test="period-records-apply" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="blocked" @click="open('apply')">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxPeriodRecords.apply.action') }}
          </button>
          <button type="button" data-test="period-records-save" class="whitespace-nowrap" :class="btnOutline('success')" :disabled="blocked" @click="open('save')">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.archive" /></svg>{{ t('nonprofitTaxPeriodRecords.save.action') }}
          </button>
        </template>
        <button type="button" data-test="period-records-list-toggle" class="whitespace-nowrap" :class="btnOutline('neutral')" :aria-expanded="listOpen" @click="listOpen = !listOpen">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.list" /></svg>{{ t(listOpen ? 'nonprofitTaxPeriodRecords.list.hide' : 'nonprofitTaxPeriodRecords.list.show') }}
        </button>
      </div>
    </template>
    <p v-if="props.canManage && props.draft && !props.locked && props.disabled && props.disabledReason" data-test="period-records-reason" :class="BTN_DISABLED_NOTE">{{ props.disabledReason }}</p>
    <!-- Oznamovací oblast je v dokumentu trvale, jinak čtečka její první obsah nemusí ohlásit. -->
    <div role="status" data-test="period-records-status" class="text-neutral-600" :class="{ 'sr-only': phase !== 'planning' && phase !== 'writing' }">
      <p v-if="phase === 'planning' || phase === 'writing'" data-test="period-records-progress">{{ t('nonprofitTaxPeriodRecords.progress.' + phase, { count: done }, done) }}</p>
      <template v-else-if="phase === 'planned'">{{ t('nonprofitTaxPeriodRecords.progress.planned') }}</template>
    </div>

    <p v-if="phase === 'stopped' && failure" data-test="period-records-error" class="text-danger-700">{{ periodErrorMessage(t, te, failure) }}</p>
    <!-- Zastaralý náhled o řádcích nic nedokládá: rozhodnutý řádek by nabízel znovu s dřívějším obsahem. -->
    <div v-if="plan && outdated" data-test="period-records-outdated" :class="formSubBox">
      <h3 class="font-medium">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.planTitle`) }}</h3>
      <p class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.outdated') }}</p>
      <div class="flex flex-wrap gap-2">
        <button type="button" data-test="period-records-refresh" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="blocked" @click="refresh">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxPeriodRecords.refresh') }}
        </button>
        <button type="button" data-test="period-records-close" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="close">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('common.close') }}
        </button>
      </div>
    </div>
    <div v-else-if="plan" data-test="period-records-summary" :class="formSubBox">
      <h3 class="font-medium">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.` + 'planTitle') }}</h3>
      <p v-if="plan.scope.group || plan.scope.source_ids" class="text-xs text-neutral-600">{{ group ? t('nonprofitTaxPeriodRecords.groupScope', { group }) : t('nonprofitTaxPeriodRecords.partialScope') }}</p>
      <ul v-if="classes.length" class="space-y-1">
        <li v-for="name in classes" :key="name" :data-test="'period-records-count-' + name">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.classes.${name}`, { count: plan.counts[name] ?? 0 }, plan.counts[name] ?? 0) }}</li>
      </ul>
      <p v-else>{{ t('nonprofitTaxPeriodRecords.noRows') }}</p>
      <ul v-if="plan.activities.length" class="space-y-1 border-t border-neutral-200 pt-2">
        <li v-for="item in plan.activities" :key="item.activity_kind_id" data-test="period-records-activity">
          <span class="font-medium">{{ kindLabel(item.activity_kind_id) }}</span>: {{ t(`nonprofitTaxPeriodRecords.${plan.mode}.activities.${item.class}`) }}
          <p v-if="item.saved?.state === 'cancelled'" data-test="period-records-activity-cancelled" class="text-xs text-warning-700">{{ cancelledText(item.saved) }}</p>
          <J6PeriodRecordDifferences v-if="item.differences && item.class !== 'link'" :items="item.differences" :cancelled="item.saved?.state === 'cancelled'" />
          <p v-if="item.removed_cohorts?.length" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.removedCohorts', { cohorts: item.removed_cohorts.join(', ') }) }}</p>
        </li>
      </ul>
      <ul v-if="invalidated.length" class="space-y-1 text-warning-700">
        <li v-for="item in invalidated" :key="item.activity_kind_id" data-test="period-records-invalidated">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.` + (item.pending ? 'invalidated' : 'invalidatedNow'), { count: item.decisions, kind: kindLabel(item.activity_kind_id) }, item.decisions) }}</li>
      </ul>
      <p v-if="touchesOtherRows(plan)" data-test="period-records-other-rows" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.apply.otherRows') }}</p>
      <div v-for="list in itemLists" :key="list.name" :data-test="'period-records-' + list.name" class="space-y-2 border-t border-neutral-200 pt-2">
        <h4 class="font-medium">{{ t('nonprofitTaxPeriodRecords.' + list.name, { count: list.total }, list.total) }}</h4>
        <ul class="space-y-2 sm:max-h-96 sm:overflow-y-auto">
          <li v-for="item in list.rows" :key="item.source_id" data-test="period-records-item" class="rounded border border-neutral-200 p-2">
            <p class="font-medium">{{ periodRowLabel(t, locale, item.row, item.source_id) }}</p>
            <p v-if="periodEntryLabel(item.entry)" data-test="period-record-entry" class="break-words text-xs">{{ periodEntryLabel(item.entry) }}</p>
            <p class="text-xs text-neutral-600">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.reasons.${item.class}`) }}</p>
            <p v-if="item.own_refused" data-test="period-records-own-refused" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.apply.reasons.manual_refused') }}</p>
            <p v-if="item.error" class="text-xs text-warning-700">{{ item.error.message }}</p>
            <p v-if="item.title" data-test="period-records-draft-decision" class="text-xs">{{ t('nonprofitTaxPeriodRecords.draftDecision', { title: titleLabel(t, te, item.title) }) }}</p>
            <template v-if="item.saved">
              <p class="text-xs">{{ t(item.saved.state === 'cancelled' ? 'nonprofitTaxPeriodRecords.cancelledDecision' : 'nonprofitTaxPeriodRecords.savedDecision', { title: titleLabel(t, te, item.saved.payload.title), author: item.saved.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: utcDateTimeLabel(locale, item.saved.created_at) }) }}</p>
              <p v-if="item.saved.state === 'cancelled' && item.saved.note" data-test="period-records-cancel-note" class="text-xs">{{ t('nonprofitTaxPeriodRecords.cancelNote', { note: item.saved.note }) }}</p>
              <J6PeriodRecordDifferences v-if="item.differences && item.class !== 'resave'" :items="item.differences" :cancelled="item.saved.state === 'cancelled'" />
              <p v-if="(['confirm', 'confirm_removed'].includes(item.class) || item.row_changed) && item.saved.row" data-test="period-records-saved-for" class="text-xs text-warning-700">{{ savedForLabel(t, locale, item.saved.row, item.row, item.source_id, kindLabel) }}</p>
            </template>
            <button v-if="itemAction(plan.mode, item)" type="button" :data-test="'period-records-item-' + itemAction(plan.mode, item)!.label" class="mt-2 whitespace-nowrap" :class="btnOutline('neutral')" :disabled="blocked" @click="itemAction(plan.mode, item)!.run()">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="itemAction(plan.mode, item)!.icon" /></svg>{{ t('nonprofitTaxPeriodRecords.itemActions.' + itemAction(plan.mode, item)!.label) }}
            </button>
          </li>
        </ul>
        <p v-if="list.total > list.rows.length" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: list.rows.length, total: list.total }) }}</p>
      </div>
      <div v-for="part in funding" :key="part.kind" :data-test="'period-records-funding-' + part.kind" class="space-y-2 border-t border-neutral-200 pt-2">
        <h4 class="font-medium">{{ t('nonprofitTaxPeriodRecords.funding.kinds.' + part.kind) }}</h4>
        <ul class="space-y-1">
          <li v-for="name in part.classes" :key="name" :data-test="`period-funding-count-${part.kind}-${name}`">{{ t(`nonprofitTaxPeriodRecords.funding.${plan.mode}.many.${name}`, { count: part.step.counts[name] ?? 0 }) }}</li>
        </ul>
        <J6PeriodFundingItems v-if="part.items.length && props.draft" class="sm:max-h-96 sm:overflow-y-auto" :supplier-id="props.supplierId" :period-id="props.periodId" :draft="props.draft" :items="part.items" :entries="part.step.entries" :head="part.step.head"
          :editable="props.canManage && !props.locked && !props.disabled" :busy="!!props.busy || running" @changed="fundingChanged" @done="fundingChanged(null)" @failed="value => emit('failed', value)" @busy="value => { fundingBusy = value }" />
        <p v-if="part.step.item_count > part.items.length" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.moreItems', { shown: part.items.length, total: part.step.item_count }) }}</p>
      </div>
      <p v-if="replace && (plan.affected.pool || plan.affected.link)" data-test="period-records-affected-funding" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.affected', plan.affected) }}</p>
      <label v-if="replaceable" class="flex items-start gap-2">
        <input ref="replaceBox" v-model="replace" type="checkbox" data-test="period-records-replace" class="mt-0.5" :disabled="blocked" @change="toggleReplace" />
        <span>{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.replace`) }}</span>
      </label>
      <div class="flex flex-wrap gap-2">
        <button type="button" data-test="period-records-run" class="whitespace-nowrap" :class="btnFilled(plan.mode === 'save' ? 'success' : 'primary')" :disabled="blocked || !runnable" @click="run">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.run`) }}
        </button>
        <button type="button" data-test="period-records-close" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="acting" @click="close">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t(runnable ? 'common.cancel' : 'common.close') }}
        </button>
      </div>
      <p v-if="!runnable" data-test="period-records-nothing" class="text-xs text-neutral-600">{{ t(`nonprofitTaxPeriodRecords.${plan.mode}.${nothingKey}`) }}</p>
    </div>

    <div v-else-if="result" data-test="period-records-result" :class="formSubBox">
      <h3 class="font-medium">{{ t(`nonprofitTaxPeriodRecords.${result.mode}.` + (result.complete ? 'resultTitle' : 'stoppedTitle')) }}</h3>
      <p v-if="result.scope.group || result.scope.source_ids" class="text-xs text-neutral-600">{{ group ? t('nonprofitTaxPeriodRecords.groupScope', { group }) : t('nonprofitTaxPeriodRecords.partialScope') }}</p>
      <p v-if="!result.complete" data-test="period-records-stopped" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.stopped') }}</p>
      <p v-if="!performed.classes.length && !performed.activities.length && !performed.funding.length" data-test="period-records-empty">{{ t('nonprofitTaxPeriodRecords.stoppedEmpty') }}</p>
      <ul v-if="performed.classes.length" class="space-y-1">
        <li v-for="name in performed.classes" :key="name" :data-test="'period-records-count-' + name">{{ t(`nonprofitTaxPeriodRecords.result.${result.mode}.classes.${name}`, { count: result.counts[name] ?? 0 }, result.counts[name] ?? 0) }}</li>
      </ul>
      <ul v-if="performed.funding.length" class="space-y-1">
        <li v-for="item in performed.funding" :key="item.kind" :data-test="'period-records-funding-done-' + item.kind">{{ t(`nonprofitTaxPeriodRecords.funding.${result.mode}.written.${item.kind}`, { count: item.count }) }}</li>
      </ul>
      <ul v-if="performed.activities.length" class="space-y-1 border-t border-neutral-200 pt-2">
        <li v-for="item in performed.activities" :key="item.activity_kind_id" data-test="period-records-activity"><span class="font-medium">{{ kindLabel(item.activity_kind_id) }}</span>: {{ t(`nonprofitTaxPeriodRecords.result.${result.mode}.activities.${item.class}`) }}</li>
      </ul>
      <p v-if="result.refused" data-test="period-records-funding-refused" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.refusedAfter', { count: result.refused }) }}</p>
      <p v-if="touchesOtherRows(result)" data-test="period-records-other-rows" class="text-warning-700">{{ t('nonprofitTaxPeriodRecords.apply.otherRows') }}</p>
      <div class="flex flex-wrap gap-2">
        <button type="button" data-test="period-records-rest" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="blocked" @click="showRest">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxPeriodRecords.showRest') }}
        </button>
        <button type="button" data-test="period-records-close" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="acting" @click="close">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('common.close') }}
        </button>
      </div>
    </div>

    <J6PeriodRecordList v-if="listOpen" :key="props.supplierId + ':' + props.periodId + ':' + (props.draft?.id ?? 0)" :supplier-id="props.supplierId" :period-id="props.periodId" :draft-id="props.draft?.id ?? null"
      :kinds="kinds" :editable="props.canManage && !props.locked && !props.busy && !running" :reload-token="listToken"
      :leave-report="props.leaveReport" @started="emit('started')" @changed="cancelled" @writing="value => { cancelling = value }" @failed="value => emit('failed', value)" />
  </StepPanel>
  </div>
</template>
