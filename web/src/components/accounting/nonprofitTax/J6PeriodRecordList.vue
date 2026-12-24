<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxPeriodRecordsApi, type PeriodRecord, type PeriodRecordFilter, type PeriodRecordPage } from '@/api/nonprofitTaxPeriodRecords'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formLabel, formTextarea } from '@/components/ui/formStyles'
import { formatUtcDateTime } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { activityKindLabel, titleLabel } from './j6Labels'
import { periodPosture, periodRowLabel } from './j6PeriodRecords'

/**
 * Seznam rozhodnutí a činností uložených k období, jejich historie a zrušení. Zobrazí i záznamy, jejichž řádek nebo druh činnosti
 * už v podkladech konceptu není. Zrušení vyžaduje důvod; koncepty zrušené rozhodnutí odeberou až dalším použitím uložených.
 */
const props = defineProps<{ supplierId: number; periodId: number; draftId: number | null; kinds: DimensionValue[]; editable: boolean; reloadToken: number }>()
const emit = defineEmits<{ failed: [error: unknown] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const MAX_CANCEL = 500
type View = 'decision' | 'activity' | 'vanished'
/** Zaniklé řádky se poznají podle podkladů konceptu. */
const VIEWS = computed<View[]>(() => props.draftId === null ? ['decision', 'activity'] : ['decision', 'activity', 'vanished'])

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
const note = ref('')
const noteMissing = ref(false)
const saving = ref(false)
let ticket = 0
onBeforeUnmount(() => { ticket++ })

const cancellable = computed(() => rows.value.slice(0, MAX_CANCEL))
const offersBulk = computed(() => (view.value === 'vanished' || group.value !== null) && rows.value.length > 1)

function request(after: number | null): Promise<PeriodRecordPage> {
  if (view.value === 'vanished' && props.draftId !== null) return nonprofitTaxPeriodRecordsApi.vanished(props.supplierId, props.periodId, props.draftId, after)
  const filter: PeriodRecordFilter = { kind: view.value === 'activity' ? 'activity' : 'decision', ...(group.value ? { group: group.value.group, posture: group.value.posture } : {}) }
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
  }
  try {
    let page = await request(after)
    // Stránka zaniklých prochází uložené záznamy a může být prázdná, i když další něco najde.
    while (current === ticket && !page.rows.length && page.next !== null) page = await request(page.next)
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
const label = (row: PeriodRecord) => row.record_kind === 'activity' ? kindLabel(row.record_key) : periodRowLabel(t, locale.value, row.row, row.record_key)
function content(row: PeriodRecord): string {
  return row.record_kind === 'activity' ? row.payload.evidence : [titleLabel(t, te, row.payload.title), row.payload.evidence].filter(Boolean).join(' · ')
}
function posture(row: PeriodRecord): string {
  const { kind, manual } = periodPosture(row)
  const name = te('nonprofitTaxJ6.profiles.' + kind) ? t('nonprofitTaxJ6.profiles.' + kind) : kind
  return manual ? t('nonprofitTaxPeriodRecords.list.manualPosture', { posture: name }) : name
}
async function toggleHistory(row: PeriodRecord) {
  if (history.value?.id === row.id) { history.value = null; return }
  const current = ticket
  try {
    const versions = await nonprofitTaxPeriodRecordsApi.history(props.supplierId, props.periodId, row.id)
    if (current === ticket) history.value = { id: row.id, versions }
  } catch (value) { if (current === ticket) emit('failed', value) }
}
function askCancel(records: PeriodRecord[]) {
  if (!props.editable || loading.value || !records.length) return
  note.value = ''
  noteMissing.value = false
  cancelling.value = records
}
const dependents = computed(() => (cancelling.value ?? []).reduce((total, row) => total + (row.record_kind === 'activity' ? row.dependents ?? 0 : 0), 0))
async function confirmCancel() {
  const records = cancelling.value
  if (!records || saving.value) return
  noteMissing.value = note.value.trim() === ''
  if (noteMissing.value) return
  saving.value = true
  const current = ticket
  try {
    await nonprofitTaxPeriodRecordsApi.cancel(props.supplierId, props.periodId, { ids: records.map(row => row.id), note: note.value.trim(), expected_head: head.value })
    if (current !== ticket) return
    toast.success(t('nonprofitTaxPeriodRecords.list.cancelled', { count: records.length }, records.length))
    cancelling.value = null
    await load()
  } catch (value) {
    if (current !== ticket) return
    cancelling.value = null
    emit('failed', value)
    await load()
  } finally { saving.value = false }
}
</script>

<template>
  <div data-test="period-record-list" class="space-y-3 border-t border-neutral-200 pt-3">
    <div class="flex flex-wrap gap-2" role="group" :aria-label="t('nonprofitTaxPeriodRecords.list.view')">
      <button v-for="name in VIEWS" :key="name" type="button" class="whitespace-nowrap" :class="btnOutline(view === name ? 'primary' : 'neutral')" :aria-pressed="view === name" :data-test="'period-record-view-' + name" @click="select(name)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="name === 'decision' ? ICONS.clipboardCheck : name === 'activity' ? ICONS.tag : ICONS.link" /></svg>{{ t('nonprofitTaxPeriodRecords.list.views.' + name) }}
      </button>
    </div>
    <p v-if="view === 'vanished'" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.vanishedHelp') }}</p>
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
            <p class="break-words">{{ content(row) }}</p>
            <p class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.version', { version: row.version_no, author: row.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: formatUtcDateTime(row.created_at) }) }}</p>
            <p class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.posture', { posture: posture(row) }) }}</p>
            <p v-if="row.record_kind === 'activity' && row.dependents" class="text-xs text-neutral-600">{{ t('nonprofitTaxPeriodRecords.list.dependents', { count: row.dependents }, row.dependents) }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-if="row.record_kind === 'decision' && view === 'decision' && !group" type="button" data-test="period-record-narrow" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading" @click="narrow(row)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.funnel" /></svg>{{ t('nonprofitTaxPeriodRecords.list.narrow') }}
            </button>
            <button type="button" data-test="period-record-history" class="whitespace-nowrap" :class="btnOutline('neutral')" :aria-expanded="history?.id === row.id" @click="toggleHistory(row)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clock" /></svg>{{ t('nonprofitTaxPeriodRecords.list.history') }}
            </button>
            <button v-if="props.editable" type="button" data-test="period-record-cancel" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="loading" @click="askCancel([row])">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxPeriodRecords.list.cancel') }}
            </button>
          </div>
        </div>
        <ol v-if="history?.id === row.id" data-test="period-record-versions" class="mt-2 space-y-1 border-t border-neutral-200 pt-2 text-xs">
          <li v-for="version in history.versions" :key="version.id">
            {{ t('nonprofitTaxPeriodRecords.list.version', { version: version.version_no, author: version.author ?? t('nonprofitTaxPeriodRecords.unknownAuthor'), time: formatUtcDateTime(version.created_at) }) }} ·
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
    <ConfirmDialog v-if="cancelling" data-test="period-record-cancel-dialog" variant="danger" :busy="saving" :title="t('nonprofitTaxPeriodRecords.list.cancelTitle')"
      :message="t('nonprofitTaxPeriodRecords.list.cancelConfirm', { count: cancelling.length }, cancelling.length)" :confirm-label="t('nonprofitTaxPeriodRecords.list.cancelRun')" :cancel-label="t('nonprofitTaxPeriodRecords.list.keep')"
      @confirm="confirmCancel" @cancel="cancelling = null">
      <p v-if="dependents > 0" data-test="period-record-dependents" class="mt-2 text-sm text-warning-700">{{ t('nonprofitTaxPeriodRecords.list.dependentsLost', { count: dependents }, dependents) }}</p>
      <label class="mt-3" :class="formLabel"><span>{{ t('nonprofitTaxPeriodRecords.list.reason') }}<RequiredMark /></span>
        <textarea v-model="note" data-test="period-record-note" rows="2" maxlength="500" :class="formTextarea" @input="noteMissing = false" />
        <FieldNote :error="noteMissing ? t('nonprofitTaxPeriodRecords.list.reasonRequired') : null" />
      </label>
    </ConfirmDialog>
  </div>
</template>
