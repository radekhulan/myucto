<script setup lang="ts">
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { reportsApi, type S74bPreview, type S74bRow } from '@/api/reports'
import { apiErrorMessage } from '@/api/errors'
import { useYearOptions } from '@/composables/useYearOptions'
import { useVatReportPeriod } from '@/composables/useVatReportPeriod'
import { useAuthStore } from '@/stores/auth'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'

const { t, locale } = useI18n()
const auth = useAuthStore()

const { year, month, ready, settingsError, initialize } = useVatReportPeriod('monthly')

const preview = ref<S74bPreview | null>(null)
const loading = ref(true)
const recording = ref(false)
const error = ref('')
const recordedMsg = ref('')
// Výběr dokladů k zaevidování / označení. Po každém načtení náhledu = výchozí výběr serveru.
const selected = ref<Set<number>>(new Set())

const canRecord = computed(() => auth.canWrite('reports.finalize'))
let previewSeq = 0
onBeforeUnmount(() => { ++previewSeq })

function applyPreview(result: S74bPreview) {
  preview.value = result
  selected.value = new Set(result.rows.filter(r => r.movement !== null && r.selected_by_default).map(r => r.purchase_invoice_id))
}

async function loadPreview() {
  if (!ready.value) {
    loading.value = true
    error.value = ''
    await initialize()
    return
  }
  const seq = ++previewSeq
  const requestedYear = year.value
  const requestedMonth = month.value
  const current = () => seq === previewSeq && ready.value && requestedYear === year.value && requestedMonth === month.value
  loading.value = true
  preview.value = null
  error.value = ''
  recordedMsg.value = ''
  try {
    const result = await reportsApi.s74bPreview(requestedYear, requestedMonth)
    if (current()) applyPreview(result)
  } catch (e) {
    if (current()) error.value = apiErrorMessage(e)
  } finally {
    if (seq === previewSeq) loading.value = false
  }
}

const selectableRows = computed<S74bRow[]>(() => (preview.value?.rows ?? []).filter(r => r.movement !== null))
const selectedRows = computed<S74bRow[]>(() => selectableRows.value.filter(r => selected.value.has(r.purchase_invoice_id)))
const selectedReductions = computed(() => selectedRows.value.filter(r => r.movement === 'reduction'))
const allSelected = computed(() => selectableRows.value.length > 0 && selectedRows.value.length === selectableRows.value.length)
const someSelected = computed(() => selectedRows.value.length > 0 && !allSelected.value)

function toggle(id: number) {
  const next = new Set(selected.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  selected.value = next
}
function selectAll() { selected.value = new Set(selectableRows.value.map(r => r.purchase_invoice_id)) }
function selectNone() { selected.value = new Set() }
function toggleAll() { if (allSelected.value) selectNone(); else selectAll() }

function sumTotals(rows: S74bRow[]) {
  let reduction = 0
  let restoration = 0
  for (const r of rows) {
    if (r.movement === 'reduction') reduction += Number(r.delta) || 0
    else if (r.movement === 'restoration') restoration += -(Number(r.delta) || 0)
  }
  return { reduction, restoration, net_delta: reduction - restoration }
}
const selectedTotals = computed(() => sumTotals(selectedRows.value))

async function record() {
  if (!ready.value || loading.value || !canRecord.value || selectedRows.value.length === 0) return
  if (!confirm(t('reports.s74b.record_confirm', { count: selectedRows.value.length }))) return
  recording.value = true
  error.value = ''
  recordedMsg.value = ''
  try {
    const res = await reportsApi.s74bRecord(year.value, month.value, selectedRows.value.map(r => r.purchase_invoice_id))
    applyPreview({ period: res.period, rows: res.rows, totals: res.totals })
    recordedMsg.value = t('reports.s74b.record_done', { count: res.recorded })
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    recording.value = false
  }
}

// ── Opraveno mimo MyÚčto ──────────────────────────────────────────────────────
const externalDialog = ref(false)
const externalNote = ref('')
const externalSkipped = computed(() => selectedRows.value.length - selectedReductions.value.length)

function openExternal() {
  if (selectedReductions.value.length === 0) return
  externalNote.value = ''
  externalDialog.value = true
}

async function markExternal() {
  if (!ready.value || selectedReductions.value.length === 0) return
  recording.value = true
  error.value = ''
  recordedMsg.value = ''
  try {
    const note = externalNote.value.trim()
    const res = await reportsApi.s74bMarkExternal(year.value, month.value, selectedReductions.value.map(r => r.purchase_invoice_id), note === '' ? null : note)
    applyPreview({ period: res.period, rows: res.rows, totals: res.totals })
    externalDialog.value = false
    recordedMsg.value = t('reports.s74b.external.done', { count: res.marked })
  } catch (e) {
    error.value = apiErrorMessage(e)
    externalDialog.value = false
  } finally {
    recording.value = false
  }
}

async function undoExternal(row: S74bRow) {
  if (!row.external_mark || !canRecord.value || recording.value) return
  if (!confirm(t('reports.s74b.external.undo_confirm', { doc: docLabel(row) }))) return
  recording.value = true
  error.value = ''
  recordedMsg.value = ''
  try {
    await reportsApi.s74bUndoExternal(row.external_mark.id)
    recording.value = false
    await loadPreview()
    recordedMsg.value = t('reports.s74b.external.undo_done', { doc: docLabel(row) })
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    recording.value = false
  }
}

const externalActions = computed<DialogAction[]>(() => [
  { key: 'cancel', label: t('common.cancel'), icon: 'x', variant: 'neutral', disabled: recording.value, run: () => { externalDialog.value = false } },
  {
    key: 'confirm', label: t('reports.s74b.external.confirm'), icon: 'check', tier: 'primary', variant: 'warning',
    disabled: recording.value, loading: recording.value, run: markExternal,
  },
])

const monthOptions = computed(() =>
  Array.from({ length: 12 }, (_, i) =>
    new Date(2000, i, 1).toLocaleDateString(locale.value === 'en' ? 'en-US' : 'cs-CZ', { month: 'long' })
  )
)
const yearOptions = useYearOptions('combined', year)

function fmtMoney(v: number): string {
  return new Intl.NumberFormat(locale.value === 'en' ? 'en-US' : 'cs-CZ', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(Number(v) || 0)
}

function fmtDate(iso: string | null | undefined): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (isNaN(d.getTime())) return ''
  return d.toLocaleDateString(locale.value === 'en' ? 'en-US' : 'cs-CZ')
}

function fmtPct(ratio: number): string {
  return new Intl.NumberFormat(locale.value === 'en' ? 'en-US' : 'cs-CZ', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 1,
  }).format((Number(ratio) || 0) * 100) + ' %'
}

/** 'YYYY-MM' → 'MM/RRRR' */
function fmtPeriod(ym: string | null | undefined): string {
  if (!ym) return ''
  const [y, m] = ym.split('-')
  return `${m}/${y}`
}

function docLabel(row: S74bRow): string {
  return row.vendor_invoice_number || ('#' + row.purchase_invoice_id)
}

// „Dosud korigováno" = kumulativní cíl mínus pohyb tohoto období (co bylo zaevidováno dřív).
function alreadyCorrected(row: { target_reduction: number; delta: number }): number {
  return (Number(row.target_reduction) || 0) - (Number(row.delta) || 0)
}

const hasRows = computed(() => (preview.value?.rows.length ?? 0) > 0)
const busy = computed(() => loading.value || recording.value)

const actions = computed<ActionItem[]>(() => [
  {
    key: 'preview', label: t('reports.s74b.action_preview'), icon: 'chart',
    tier: 'primary', variant: 'primary',
    show: auth.canRead('reports'), disabled: busy.value,
    loading: loading.value, run: loadPreview,
  },
  {
    key: 'record', label: t('reports.s74b.action_record'), icon: 'clipboardCheck',
    tier: 'secondary', variant: 'success',
    show: canRecord.value, disabled: busy.value || selectedRows.value.length === 0,
    disabledReason: hasRows.value && selectedRows.value.length === 0 ? t('reports.s74b.no_selection') : undefined,
    loading: recording.value, title: t('reports.s74b.record_hint'), run: record,
  },
  {
    key: 'external', label: t('reports.s74b.external.action'), icon: 'badgeCheck',
    tier: 'secondary', variant: 'warning',
    show: canRecord.value && hasRows.value, disabled: busy.value || selectedReductions.value.length === 0,
    disabledReason: hasRows.value && selectedReductions.value.length === 0 ? t('reports.s74b.external.no_selection') : undefined,
    title: t('reports.s74b.external.hint'), run: openExternal,
  },
])

watch([ready, year, month], () => {
  if (ready.value) void loadPreview()
  else { ++previewSeq; preview.value = null; loading.value = !settingsError.value }
})
watch(settingsError, value => {
  if (value) { error.value = apiErrorMessage(value); loading.value = false }
})
onMounted(() => { void initialize() })
</script>

<template>
  <div class="max-w-full">
    <!-- Topbar -->
    <div class="flex items-center justify-between mb-4 gap-3 flex-wrap">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('reports.s74b.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('reports.s74b.subtitle') }}</p>
      </div>
      <div class="flex items-center gap-2 flex-wrap">
        <select v-model.number="month" :disabled="!ready || recording" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
          <option v-for="(label, i) in monthOptions" :key="i + 1" :value="i + 1">{{ label }}</option>
        </select>
        <select v-model.number="year" :disabled="!ready || recording" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
          <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
        </select>
      </div>
    </div>

    <ActionBar :actions="actions" class="mb-4" />

    <!-- Vysvětlivka dry-run vs. zaevidování -->
    <div class="bg-primary-50 border border-primary-200 rounded-lg p-4 mb-4 text-sm text-neutral-700">
      <p class="font-medium text-primary-800 mb-1">{{ t('reports.s74b.explainer_title') }}</p>
      <p>{{ t('reports.s74b.explainer_body') }}</p>
      <p class="mt-2">{{ t('reports.s74b.explainer_selection') }}</p>
    </div>

    <div v-if="recordedMsg" class="bg-success-50 border border-success-200 text-success-700 rounded-md p-3 text-sm mb-4">
      {{ recordedMsg }}
    </div>
    <div v-if="error" class="bg-danger-50 border border-danger-500/40 text-danger-500 rounded-md p-3 text-sm mb-4" data-test="s74b-error">
      {{ error }}
    </div>

    <div v-if="loading" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-8 text-center text-neutral-400">
      {{ t('common.loading') }}…
    </div>

    <div v-else-if="preview" class="space-y-4">
      <!-- Období -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4 flex items-center justify-between flex-wrap gap-2">
        <div>
          <div class="text-xs uppercase tracking-wide text-neutral-500 font-medium mb-1">
            {{ t('reports.s74b.period_label') }}
          </div>
          <div class="text-lg font-semibold font-mono">
            {{ preview.period.month.toString().padStart(2, '0') }}/{{ preview.period.year }}
          </div>
        </div>
        <div class="text-xs text-neutral-500">
          {{ t('reports.s74b.period_end_label') }}: <span class="font-mono">{{ fmtDate(preview.period.period_end) }}</span>
        </div>
      </div>

      <!-- Prázdný stav -->
      <EmptyState v-if="!hasRows" boxed accent="neutral" icon="coin" :title="t('reports.s74b.no_data')" />

      <template v-else>
        <!-- Výběr -->
        <div class="flex items-center justify-between flex-wrap gap-2 text-xs">
          <span class="text-neutral-600" data-test="s74b-selection-count">
            {{ t('reports.s74b.selection_count', { selected: selectedRows.length, total: selectableRows.length }) }}
          </span>
          <div class="flex items-center gap-3">
            <button type="button" class="cursor-pointer text-primary-600 hover:text-primary-700 disabled:text-neutral-300 whitespace-nowrap"
              :disabled="busy || selectableRows.length === 0" data-test="s74b-select-all" @click="selectAll">{{ t('reports.s74b.select_all') }}</button>
            <span class="text-neutral-300">|</span>
            <button type="button" class="cursor-pointer text-neutral-500 hover:text-neutral-700 disabled:text-neutral-300 whitespace-nowrap"
              :disabled="busy || selectedRows.length === 0" data-test="s74b-select-none" @click="selectNone">{{ t('reports.s74b.select_none') }}</button>
          </div>
        </div>

        <!-- Tabulka řádků -->
        <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
          <div class="overflow-x-auto">
            <table class="w-full text-xs">
              <thead class="bg-neutral-50 text-neutral-500">
                <tr>
                  <th class="px-2 py-2 w-6">
                    <input type="checkbox" class="h-4 w-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500"
                      :checked="allSelected" :indeterminate="someSelected" :disabled="busy || selectableRows.length === 0"
                      :aria-label="t('reports.s74b.select_all')" data-test="s74b-toggle-all" @change="toggleAll" />
                  </th>
                  <th class="px-2 py-2 text-left font-medium">{{ t('reports.s74b.col.vendor') }}</th>
                  <th class="px-2 py-2 text-left font-medium whitespace-nowrap">{{ t('reports.s74b.col.doc_number') }}</th>
                  <th class="px-2 py-2 text-left font-medium whitespace-nowrap">{{ t('reports.s74b.col.tax_date') }}</th>
                  <th class="px-2 py-2 text-left font-medium whitespace-nowrap">{{ t('reports.s74b.col.due_date') }}</th>
                  <th class="px-2 py-2 text-left font-medium whitespace-nowrap">{{ t('reports.s74b.col.lapse_period') }}</th>
                  <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ t('reports.s74b.col.total_with_vat') }}</th>
                  <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ t('reports.s74b.col.claimed_deduction_vat') }}</th>
                  <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ t('reports.s74b.col.unpaid_ratio') }}</th>
                  <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ t('reports.s74b.col.target_reduction') }}</th>
                  <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ t('reports.s74b.col.already_corrected') }}</th>
                  <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ t('reports.s74b.col.delta') }}</th>
                  <th class="px-2 py-2 text-center font-medium whitespace-nowrap">{{ t('reports.s74b.col.movement') }}</th>
                  <th class="px-2 py-2 text-left font-medium whitespace-nowrap">{{ t('reports.s74b.col.state') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <tr v-for="row in preview.rows" :key="row.purchase_invoice_id"
                  :data-test="'s74b-row-' + row.purchase_invoice_id"
                  :class="[row.aged ? '' : 'text-neutral-500', selected.has(row.purchase_invoice_id) ? 'bg-primary-50/60' : '']">
                  <td class="px-2 py-1.5 align-top">
                    <input v-if="row.movement !== null" type="checkbox"
                      class="h-4 w-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500"
                      :checked="selected.has(row.purchase_invoice_id)" :disabled="busy"
                      :aria-label="docLabel(row)" data-test="s74b-row-check"
                      @change="toggle(row.purchase_invoice_id)" />
                  </td>
                  <td class="px-2 py-1.5">
                    <div>{{ row.vendor_name }}</div>
                    <div v-if="row.vendor_dic" class="font-mono text-[10px] text-neutral-400">{{ row.vendor_dic }}</div>
                  </td>
                  <td class="px-2 py-1.5 font-mono whitespace-nowrap">
                    <RouterLink :to="{ name: 'purchase-invoice-detail', params: { id: row.purchase_invoice_id } }"
                      class="text-primary-600 hover:underline">
                      {{ docLabel(row) }}
                    </RouterLink>
                  </td>
                  <td class="px-2 py-1.5 font-mono whitespace-nowrap">{{ fmtDate(row.tax_date) }}</td>
                  <td class="px-2 py-1.5 font-mono whitespace-nowrap">{{ fmtDate(row.due_date) }}</td>
                  <td class="px-2 py-1.5">
                    <span class="font-mono whitespace-nowrap" :class="row.catch_up ? 'text-warning-700 font-semibold' : ''">{{ fmtPeriod(row.lapse_period) }}</span>
                    <p v-if="row.catch_up" class="mt-0.5 min-w-[14rem] max-w-xs text-[11px] leading-snug text-warning-700" data-test="s74b-catch-up-note">
                      {{ t('reports.s74b.catch_up_note', { period: fmtPeriod(row.lapse_period) }) }}
                    </p>
                    <p v-if="row.later_movement_period" class="mt-0.5 min-w-[14rem] max-w-xs text-[11px] leading-snug text-warning-700" data-test="s74b-later-movement-note">
                      {{ t('reports.s74b.later_movement_note', { period: fmtPeriod(row.later_movement_period) }) }}
                    </p>
                    <div v-if="row.external_mark" class="mt-0.5 flex flex-wrap items-center gap-1.5" data-test="s74b-external-mark">
                      <span class="inline-block bg-warning-100 text-warning-700 text-[10px] font-bold px-1.5 py-px rounded whitespace-nowrap"
                        :title="row.external_mark.note || undefined">
                        {{ t('reports.s74b.external.badge', { period: fmtPeriod(row.external_mark.period) }) }}
                      </span>
                      <button v-if="canRecord" type="button" :class="btnOutline('danger')"
                        class="!px-1.5 !py-0.5 !text-[10px] whitespace-nowrap" :disabled="busy"
                        data-test="s74b-external-undo" @click="undoExternal(row)">
                        <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                        {{ t('reports.s74b.external.undo') }}
                      </button>
                    </div>
                  </td>
                  <td class="px-2 py-1.5 text-right font-mono whitespace-nowrap">{{ fmtMoney(row.total_with_vat) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono whitespace-nowrap">{{ fmtMoney(row.claimed_deduction_vat) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono whitespace-nowrap">{{ fmtPct(row.unpaid_ratio) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono whitespace-nowrap">{{ fmtMoney(row.target_reduction) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono whitespace-nowrap text-neutral-500">{{ fmtMoney(alreadyCorrected(row)) }}</td>
                  <td class="px-2 py-1.5 text-right font-mono whitespace-nowrap font-semibold"
                    :class="row.delta < 0 ? 'text-danger-600' : (row.delta > 0 ? 'text-success-700' : '')">
                    {{ fmtMoney(row.delta) }}
                  </td>
                  <td class="px-2 py-1.5 text-center whitespace-nowrap">
                    <span v-if="row.movement === 'reduction'"
                      class="inline-block bg-danger-100 text-danger-700 text-[10px] font-bold px-1.5 py-px rounded">
                      {{ t('reports.s74b.movement.reduction') }}
                    </span>
                    <span v-else-if="row.movement === 'restoration'"
                      class="inline-block bg-success-100 text-success-700 text-[10px] font-bold px-1.5 py-px rounded">
                      {{ t('reports.s74b.movement.restoration') }}
                    </span>
                    <span v-else class="text-neutral-300">—</span>
                  </td>
                  <td class="px-2 py-1.5 whitespace-nowrap">
                    <span class="text-neutral-500">{{ row.state }}</span>
                    <span v-if="row.kh_zdph_44"
                      class="ml-1 inline-block bg-warning-100 text-warning-700 text-[10px] font-bold px-1 py-px rounded"
                      :title="t('reports.s74b.kh_zdph_44_hint')">{{ t('reports.kh.correction_code', { code: row.kh_zdph_44 }) }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Souhrn: vybráno (co se zaeviduje) a celkem (celý náhled) -->
        <div class="grid gap-4 md:grid-cols-3" data-test="s74b-totals">
          <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4">
            <div class="text-[11px] uppercase tracking-wide text-neutral-400 font-medium">{{ t('reports.s74b.totals.reduction') }}</div>
            <div class="text-lg font-bold font-mono text-danger-600" data-test="s74b-selected-reduction">{{ fmtMoney(selectedTotals.reduction) }}</div>
            <div class="text-[11px] text-neutral-500">{{ t('reports.s74b.totals.of_total', { total: fmtMoney(preview.totals.reduction) }) }}</div>
          </div>
          <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4">
            <div class="text-[11px] uppercase tracking-wide text-neutral-400 font-medium">{{ t('reports.s74b.totals.restoration') }}</div>
            <div class="text-lg font-bold font-mono text-success-700" data-test="s74b-selected-restoration">{{ fmtMoney(selectedTotals.restoration) }}</div>
            <div class="text-[11px] text-neutral-500">{{ t('reports.s74b.totals.of_total', { total: fmtMoney(preview.totals.restoration) }) }}</div>
          </div>
          <div class="bg-surface border rounded-lg shadow-sm p-4"
            :class="selectedTotals.net_delta < 0 ? 'border-danger-200 bg-danger-50' : 'border-primary-200 bg-primary-50'">
            <div class="text-[11px] uppercase tracking-wide font-medium"
              :class="selectedTotals.net_delta < 0 ? 'text-danger-700' : 'text-primary-700'">
              {{ t('reports.s74b.totals.net_delta') }}
            </div>
            <div class="text-lg font-bold font-mono"
              :class="selectedTotals.net_delta < 0 ? 'text-danger-700' : 'text-primary-700'" data-test="s74b-selected-net">
              {{ fmtMoney(selectedTotals.net_delta) }}
            </div>
            <div class="text-[11px]" :class="selectedTotals.net_delta < 0 ? 'text-danger-700' : 'text-primary-700'">
              {{ t('reports.s74b.totals.of_total', { total: fmtMoney(preview.totals.net_delta) }) }}
            </div>
          </div>
        </div>
        <p class="text-xs text-neutral-500">{{ t('reports.s74b.totals.selected_hint') }}</p>

        <p class="text-xs text-neutral-400 italic">{{ t('reports.s74b.dphdp3_note') }}</p>
      </template>
    </div>

    <Modal v-if="externalDialog" :title="t('reports.s74b.external.title')" width-class="max-w-lg" @close="externalDialog = false">
      <div class="space-y-3 text-sm text-neutral-700" data-test="s74b-external-dialog">
        <p>{{ t('reports.s74b.external.body', { count: selectedReductions.length }) }}</p>
        <ul class="max-h-40 overflow-y-auto rounded border border-neutral-200 divide-y divide-neutral-100 text-xs">
          <li v-for="row in selectedReductions" :key="row.purchase_invoice_id" class="flex justify-between gap-3 px-2 py-1">
            <span class="truncate">{{ docLabel(row) }} · {{ row.vendor_name }}</span>
            <span class="font-mono whitespace-nowrap">{{ fmtPeriod(row.lapse_period) }} · {{ fmtMoney(row.delta) }}</span>
          </li>
        </ul>
        <p v-if="externalSkipped > 0" class="text-xs text-neutral-500">{{ t('reports.s74b.external.skipped', { count: externalSkipped }) }}</p>
        <p class="text-xs text-neutral-500">{{ t('reports.s74b.external.effect') }}</p>
        <label class="block">
          <span class="font-medium">{{ t('reports.s74b.external.note') }}</span>
          <textarea v-model="externalNote" rows="2" maxlength="255" class="form-input mt-1 w-full" :disabled="recording"
            :placeholder="t('reports.s74b.external.note_placeholder')" data-test="s74b-external-note" />
        </label>
        <DialogActions :actions="externalActions" />
      </div>
    </Modal>
  </div>
</template>
