<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxPeriodRecordsApi, type PeriodRecord, type PeriodRecordFilter, type PeriodRecordPage } from '@/api/nonprofitTaxPeriodRecords'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useTabList } from '@/composables/useTabList'
import { useToast } from '@/composables/useToast'
import J6PeriodCancelDialog from './J6PeriodCancelDialog.vue'
import { activityKindLabel, titleLabel, utcDateTimeLabel } from './j6Labels'
import { fundingContent, fundingKeyLabel } from './j6PeriodFunding'
import { periodEntryLabel, periodErrorMessage, periodPosture, periodRowLabel } from './j6PeriodRecords'

/**
 * Seznam rozhodnutí, činností, fondů a vazeb uložených k období, jejich historie a zrušení; zrušené zůstávají dohledatelné i pro čtenáře. Zobrazí i záznamy, jejichž řádek nebo druh činnosti
 * už v podkladech konceptu není. Zrušení vyžaduje důvod; koncepty zrušené rozhodnutí odeberou až dalším použitím uložených.
 */
const props = defineProps<{ supplierId: number; periodId: number; draftId: number | null; kinds: DimensionValue[]; editable: boolean; reloadToken: number
  /** Hláška pro případ, že uživatel odejde dřív, než zrušení skončí. */
  leaveReport?: () => (message: string) => void }>()
const emit = defineEmits<{ failed: [error: unknown]; started: []; writing: [value: boolean]
  /** Zrušeno: náhled otevřený v panelu už neodpovídá období. */
  changed: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const MAX_CANCEL = 500
type View = 'decision' | 'activity' | 'pool' | 'link' | 'vanished' | 'cancelled'
const TAB_ICONS: Record<View, string> = { decision: ICONS.clipboardCheck, activity: ICONS.tag, pool: ICONS.archive, link: ICONS.swap, vanished: ICONS.link, cancelled: ICONS.trash }
/** Zaniklé řádky se poznají podle podkladů konceptu. */
const VIEWS = computed<View[]>(() => props.draftId === null ? ['decision', 'activity', 'pool', 'link', 'cancelled'] : ['decision', 'activity', 'pool', 'link', 'vanished', 'cancelled'])

const view = ref<View>('decision')
/** Skupina řádku, na kterou je seznam zúžený (jen rozhodnutí téhož postavení). */
const group = ref<{ group: string; posture: string; label: string } | null>(null)
const rows = ref<PeriodRecord[]>([])
const next = ref<number | null>(null)
const head = ref(0)
const loading = ref(false)
const loaded = ref(false)
const history = ref<{ id: number; versions: PeriodRecord[] } | null>(null)
const cancelling = ref<PeriodRecord[] | null>(null)
const saving = ref(false)
let ticket = 0
let historyTicket = 0
let gone = false
/** Ověření podkladů první stránky zaniklých: další stránky je znovu nečtou. */
let check: string | null = null
onBeforeUnmount(() => {
  ticket++
  gone = true
  if (saving.value) emit('writing', false)
})

const cancellable = computed(() => rows.value.slice(0, MAX_CANCEL))
const offersBulk = computed(() => (view.value === 'vanished' || group.value !== null) && rows.value.length > 1)

function request(after: number | null): Promise<PeriodRecordPage> {
  if (view.value === 'vanished' && props.draftId !== null) return nonprofitTaxPeriodRecordsApi.vanished(props.supplierId, props.periodId, props.draftId, after, check)
  if (view.value === 'cancelled') return nonprofitTaxPeriodRecordsApi.list(props.supplierId, props.periodId, { kind: 'all', state: 'cancelled' }, after)
  const filter: PeriodRecordFilter = { kind: view.value === 'vanished' ? 'decision' : view.value, ...(group.value ? { group: group.value.group, posture: group.value.posture } : {}) }
  return nonprofitTaxPeriodRecordsApi.list(props.supplierId, props.periodId, filter, after)
}
async function load(after: number | null = null) {
  const current = ++ticket
  loading.value = true
  if (after === null) {
    rows.value = []
    next.value = null
    history.value = null
    loaded.value = false
    check = null
  }
  try {
    let page = await request(after)
    if (current === ticket) check = page.check ?? null
    // Stránka zaniklých prochází uložené záznamy a může být prázdná, i když další něco najde.
    while (current === ticket && !page.rows.length && page.next !== null) {
      page = await request(page.next)
      if (current === ticket) check = page.check ?? null
    }
    if (current !== ticket) return
    // Stav období platí od první stránky: změnu mezi stránkami zachytí zrušení jako souběžnou.
    if (after === null) head.value = page.head
    rows.value = [...rows.value, ...page.rows]
    next.value = page.next
    loaded.value = true
  } catch (value) {
    if (current === ticket) emit('failed', value)
  } finally {
    if (current === ticket) loading.value = false
  }
}
onMounted(() => load())
watch(() => props.reloadToken, () => load())
function select(value: View) {
  if (view.value === value && !group.value) return
  view.value = value
  group.value = null
  void load()
}
const tabs = useTabList('j6-period-records', () => VIEWS.value, () => view.value, select)
function narrow(row: PeriodRecord) {
  if (row.record_kind !== 'decision') return
  group.value = { group: row.row.group, posture: row.posture_key, label: [row.row.account_code, kindLabel(row.row.activity_kind_id)].filter(Boolean).join(' · ') }
  void load()
}
function widen() {
  group.value = null
  void load()
}
const kindLabel = (id: string | number | null) => activityKindLabel(t, props.kinds.find(kind => String(kind.id) === String(id)), id)
const label = (row: PeriodRecord) => row.record_kind === 'activity' ? kindLabel(row.record_key)
  : row.record_kind === 'decision' ? periodRowLabel(t, locale.value, row.row, row.record_key) : fundingKeyLabel(t, row.record_kind, row.record_key, row.entries)
const entry = (row: PeriodRecord) => row.record_kind === 'decision' ? periodEntryLabel(row.entry) : ''
function content(row: PeriodRecord): string {
  if (row.record_kind === 'pool' || row.record_kind === 'link') return fundingContent(t, locale.value, row)
  return row.record_kind === 'activity' ? row.payload.evidence : [titleLabel(t, te, row.payload.title), row.payload.evidence].filter(Boolean).join(' · ')
}
function posture(row: PeriodRecord): string {
  const { kind, manual } = periodPosture(row)
  const name = te('nonprofitTaxJ6.profiles.' + kind) ? t('nonprofitTaxJ6.profiles.' + kind) : kind
  return manual ? t('nonprofitTaxPeriodRecords.list.manualPosture', { posture: name }) : name
}
async function toggleHistory(row: PeriodRecord) {
  const current = ticket
  const mine = ++historyTicket
  if (history.value?.id === row.id) { history.value = null; return }
  try {
    const versions = await nonprofitTaxPeriodRecordsApi.history(props.supplierId, props.periodId, row.id)
    if (current === ticket && mine === historyTicket) history.value = { id: row.id, versions }
  } catch (value) { if (current === ticket && mine === historyTicket) emit('failed', value) }
}
function askCancel(records: PeriodRecord[]) {
  if (!props.editable || loading.value || !records.length) return
  cancelling.value = records
}
const dependentLinks = computed(() => (cancelling.value ?? []).reduce((total, row) => total + (row.record_kind === 'pool' ? row.dependents ?? 0 : 0), 0))
const dependents = computed(() => (cancelling.value ?? []).reduce((total, row) => total + (row.record_kind === 'activity' ? row.dependents ?? 0 : 0), 0))
/** Fondy a vazby, které stojí na rušených rozhodnutích; jeden záznam jich může mít víc společných. */
const dependentFunding = computed(() => {
  const count = (kind: 'pool' | 'link') => new Set((cancelling.value ?? []).flatMap(row => row.record_kind === 'decision' ? row.funding?.[kind] ?? [] : [])).size
  return { pool: count('pool'), link: count('link') }
})
/** Rozběhnuté zrušení už zastavit nejde, dialog proto počká na jeho výsledek. */
function closeCancel() {
  if (!saving.value) cancelling.value = null
}
async function confirmCancel(note: string) {
  const records = cancelling.value
  if (!records || saving.value) return
  saving.value = true
  emit('started')
  emit('writing', true)
  const report = props.leaveReport?.()
  try {
    await nonprofitTaxPeriodRecordsApi.cancel(props.supplierId, props.periodId, { ids: records.map(row => row.id), note, expected_head: head.value })
    if (gone) return
    toast.success(t('nonprofitTaxPeriodRecords.list.cancelled', { count: records.length }, records.length))
    cancelling.value = null
    emit('changed')
    await load()
  } catch (value) {
    if (gone) {
      report?.(t('nonprofitTaxPeriodRecords.list.leftCancel') + ' ' + periodErrorMessage(t, te, value))
      return
    }
    cancelling.value = null
    await load()
    emit('failed', value)
  } finally {
    saving.value = false
    if (!gone) emit('writing', false)
  }
}
</script>

<template>
  <div data-test="period-record-list" class="space-y-3 border-t border-neutral-200 pt-3">
    <div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxPeriodRecords.list.view')">
      <button v-for="name in VIEWS" :key="name" type="button" v-bind="tabs.tab(name)" :data-test="'period-record-view-' + name"
        class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition"
        :class="view === name ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'" @click="select(name)" @keydown="tabs.onKeydown">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="TAB_ICONS[name]" /></svg>{{ t('nonprofitTaxPeriodRecords.list.views.' + name) }}
      </button>
    </div>
    <div v-bind="tabs.panel(view)" class="space-y-3">
    <p v-if="view === 'vanished' || view === 'cancelled'" class="text-xs text-neutral-600">{{ t(`nonprofitTaxPeriodRecords.list.${view}Help`) }}</p>
    <div v-if="group" data-test="period-record-group" class="flex flex-wrap items-center gap-2 text-sm">
      <span>{{ t('nonprofitTaxPeriodRecords.list.groupOnly', { group: group.label }) }}</span>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="widen">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxPeriodRecords.list.allGroups') }}
      </button>
    </div>
    <p v-if="loading && !rows.length" class="text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
    <p v-else-if="loaded && !rows.length" data-test="period-record-empty" class="text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.empty.' + view) }}</p>
    <ul class="space-y-2">
      <li v-for="row in rows" :key="row.id" data-test="period-record" class="rounded-lg border border-neutral-200 p-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="font-medium">{{ label(row) }}</p>
            <p v-if="entry(row)" data-test="period-record-entry" class="break-words text-xs">{{ entry(row) }}</p>
            <p class="break-words">{{ content(row) }}</p>
            <template v-if="row.state === 'cancelled'">
              <p data-test="period-record-cancelled-by" class="text-xs text-warning-700">{{ t('nonprofitTaxPeriodRecords.list.cancelledBy', { author: row.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: utcDateTimeLabel(locale, row.created_at) }) }}</p>
              <p v-if="row.note" class="break-words text-xs">{{ t('nonprofitTaxPeriodRecords.cancelNote', { note: row.note }) }}</p>
            </template>
            <p v-else class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.version', { version: row.version_no, author: row.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: utcDateTimeLabel(locale, row.created_at) }) }}</p>
            <p class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.posture', { posture: posture(row) }) }}</p>
            <p v-if="row.record_kind === 'pool' && row.state === 'active' && row.dependents" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.funding.dependents', { count: row.dependents }) }}</p>
            <p v-if="row.record_kind === 'activity' && row.state === 'active' && row.dependents" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.dependents', { count: row.dependents }, row.dependents) }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-if="row.record_kind === 'decision' && view === 'decision' && !group" type="button" data-test="period-record-narrow" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="narrow(row)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.funnel" /></svg>{{ t('nonprofitTaxPeriodRecords.list.narrow') }}
            </button>
            <button type="button" data-test="period-record-history" class="whitespace-nowrap" :class="btnOutline('neutral')" :aria-expanded="history?.id === row.id" @click="toggleHistory(row)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clock" /></svg>{{ t('nonprofitTaxPeriodRecords.list.history') }}
            </button>
            <button v-if="props.editable && row.state === 'active'" type="button" data-test="period-record-cancel" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="loading" @click="askCancel([row])">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxPeriodRecords.list.cancel') }}
            </button>
          </div>
        </div>
        <ol v-if="history?.id === row.id" data-test="period-record-versions" class="mt-2 space-y-1 border-t border-neutral-200 pt-2 text-xs">
          <li v-for="version in history.versions" :key="version.id">
            {{ t('nonprofitTaxPeriodRecords.list.version', { version: version.version_no, author: version.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: utcDateTimeLabel(locale, version.created_at) }) }} ·
            {{ version.state === 'cancelled' ? t('nonprofitTaxPeriodRecords.list.versionCancelled', { note: version.note ?? '' }) : content(version) }}
          </li>
        </ol>
      </li>
    </ul>
    <div class="flex flex-wrap gap-2">
      <button v-if="next !== null" type="button" data-test="period-record-more" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="load(next)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxPeriodRecords.list.more') }}
      </button>
      <button v-if="props.editable && offersBulk" type="button" data-test="period-record-cancel-shown" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="loading" @click="askCancel(cancellable)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxPeriodRecords.list.cancelShown', { count: cancellable.length }) }}
      </button>
    </div>
    </div>
    <J6PeriodCancelDialog v-if="cancelling" :count="cancelling.length" :busy="saving" @confirm="confirmCancel" @cancel="closeCancel">
      <p v-if="cancelling.length === 1" data-test="period-record-cancel-what" class="mt-2 text-sm"><span class="font-medium">{{ label(cancelling[0]!) }}</span><br /><template v-if="entry(cancelling[0]!)">{{ entry(cancelling[0]!) }}<br /></template>{{ content(cancelling[0]!) }}</p>
      <p v-if="dependents > 0" data-test="period-record-dependents" class="mt-2 text-sm text-warning-700">{{ t('nonprofitTaxPeriodRecords.list.dependentsLost', { count: dependents }, dependents) }}</p>
      <p v-if="dependentFunding.pool || dependentFunding.link" data-test="period-record-dependent-funding" class="mt-2 text-sm text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.dependentFunding', dependentFunding) }}</p>
      <p v-if="dependentLinks > 0" data-test="period-record-dependent-links" class="mt-2 text-sm text-warning-700">{{ t('nonprofitTaxPeriodRecords.funding.dependentLinks', { count: dependentLinks }) }}</p>
    </J6PeriodCancelDialog>
  </div>
</template>
