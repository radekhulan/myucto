<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { onBeforeRouteUpdate } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { cashJournalOpeningsApi as api, type OpeningEntry, type OpeningReport } from '@/api/cashJournalOpenings'
import { apiErrorMessage } from '@/api/errors'
import DateInput from '@/components/ui/DateInput.vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import { btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { confirmDialog } from '@/composables/useConfirmDialog'
import { formatDate, formatDateTime, formatMoney } from '@/composables/useFormat'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { useToast } from '@/composables/useToast'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { buildCsv, downloadCsv } from '@/utils/bulkJobCsv'
import { requestSupplierId } from '@/workspace/supplierContext'
import { openingRows, rowPreview, totalsByInstrument, type OpeningRow } from './cashJournalOpeningRows'

const props = defineProps<{ initialDate: string }>()
const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const supplier = useSupplierStore()
const id = useId()
const panel = ref<HTMLElement>()
const date = ref(props.initialDate)
const invalidDate = ref(false)
const report = ref<OpeningReport>()
const rows = ref<OpeningRow[]>([])
const reviewing = ref(false)
const busy = ref(false)
const conflict = ref(false)
const error = ref('')
const imported = ref(0)
const editable = computed(() => auth.canWrite('tax_evidence') && report.value && !report.value.locked)
const previews = computed(() => rows.value.map(rowPreview))
const changed = computed(() => previews.value.filter(p => p.changed))
const ready = computed(() => editable.value && !busy.value && !conflict.value && !invalidDate.value && report.value?.effective_on === date.value)
const tooMany = computed(() => {
  const files = changed.value.filter(p => !p.row.cancel && p.row.proof)
  return changed.value.length > 100 || files.length > 20 || files.reduce((sum, p) => sum + p.row.proof!.size, 0) > 20 * 1024 * 1024
})
const valid = computed(() => ready.value && !tooMany.value && changed.value.length > 0 && changed.value.every(p => p.change))
const totals = computed(() => totalsByInstrument(previews.value, report.value?.prior_closing ?? null))
const guard = useUnsavedGuard(() => changed.value.length > 0)
onBeforeRouteUpdate((to, from) => to.path !== from.path || to.query.tab === from.query.tab || guard.confirmLeave())

const inputClass = 'w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface'
const uploadClass = 'relative focus-within:ring-2 focus-within:ring-primary-500'
const fileClass = 'absolute inset-0 w-full h-full opacity-0 cursor-pointer'
const maxBytes = 5 * 1024 * 1024
let sequence = 0
let loadedFor: string | null
function current(seq: number) {
  return seq === sequence && loadedFor === requestSupplierId()
}

async function load(effectiveOn: string) {
  const seq = ++sequence
  loadedFor = requestSupplierId()
  date.value = effectiveOn
  invalidDate.value = false
  busy.value = true
  reviewing.value = false
  error.value = ''
  conflict.value = false
  imported.value = 0
  report.value = undefined
  rows.value = []
  try {
    const result = await api.get(effectiveOn)
    if (!current(seq)) return
    report.value = result
    rows.value = openingRows(result)
  } catch (e) {
    if (current(seq)) error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    if (seq === sequence) busy.value = false
  }
}

async function refresh(effectiveOn: string) {
  if (busy.value || !effectiveOn) return
  const seq = sequence
  if (!(await guard.confirmLeave())) {
    date.value = report.value?.effective_on ?? props.initialDate
    return
  }
  if (seq === sequence) {
    await load(effectiveOn)
    if (report.value?.effective_on === effectiveOn) focusPanel()
  }
}

function focusPanel() {
  void nextTick(() => panel.value?.focus())
}

function review(value: boolean) {
  if (value && !valid.value) return
  reviewing.value = value
  focusPanel()
}

async function save() {
  if (!reviewing.value || !valid.value || !report.value || !current(sequence)) return
  const seq = sequence
  busy.value = true
  error.value = ''
  try {
    await api.save(report.value, changed.value.map(p => p.change!))
    if (!current(seq)) return
    toast.success(t('tax_evidence.openings.saved'))
    await load(date.value)
    focusPanel()
  } catch (e) {
    if (!current(seq)) return
    conflict.value = (e as { response?: { status?: number } })?.response?.status === 409
    error.value = conflict.value ? t('tax_evidence.openings.conflict') : apiErrorMessage(e, t('common.error'))
    focusPanel()
  } finally {
    if (seq === sequence) busy.value = false
  }
}

function templateCsv() {
  downloadCsv('opening-balances.csv', buildCsv(t('tax_evidence.openings.columns').split(';'), [
    [t('tax_evidence.openings.bank'), '1000000005/0100', 'CZK', '12000', '12000'],
    [t('tax_evidence.openings.cash'), t('tax_evidence.openings.cash_example'), 'EUR', '100', '2510'],
  ]))
}

function selectedFile(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  return file
}

async function importFile(event: Event) {
  const file = selectedFile(event)
  if (!file || !ready.value || !current(sequence)) return
  error.value = ''
  imported.value = 0
  if (!file.size || file.size > maxBytes || !/\.(csv|xlsx)$/i.test(file.name)) {
    error.value = t('tax_evidence.openings.file_error')
    return
  }
  const seq = sequence
  busy.value = true
  try {
    const incoming = await api.preview(date.value, file)
    if (!current(seq)) return
    const byKey = new Map(incoming.map(item => [item.account_key, item]))
    const affected = previews.value.filter(p => byKey.has(p.row.account_key))
    if (!affected.length || affected.length !== incoming.length) {
      error.value = t('tax_evidence.openings.account_error')
      return
    }
    if (affected.some(p => p.changed || p.row.original)) {
      const confirmed = await confirmDialog({
        title: t('tax_evidence.openings.replace_title'),
        message: t('tax_evidence.openings.replace_hint'),
        confirmLabel: t('tax_evidence.openings.replace'),
        variant: 'warning',
      })
      if (!confirmed || !current(seq)) return
    }
    for (const { row } of affected) {
      const item = byKey.get(row.account_key)!
      row.cancel = false
      row.amount = item.amount
      row.czk = item.amount_czk ?? ''
    }
    imported.value = affected.length
  } catch (e) {
    if (current(seq)) error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    if (seq === sequence) busy.value = false
  }
}

function useStatement(row: OpeningRow) {
  if (row.statement_amount == null) return
  if (row.currency !== 'CZK' && rowPreview(row).statementDiffers) row.czk = ''
  row.amount = String(row.statement_amount)
}

function attach(row: OpeningRow, event: Event) {
  const file = selectedFile(event)
  if (!file || !ready.value) return
  if (!file.size || file.size > maxBytes || !/\.(pdf|jpe?g|png)$/i.test(file.name)) {
    toast.error(t('tax_evidence.openings.proof_error'))
    return
  }
  row.proof = file
  row.removeProof = false
}

async function download(entry: OpeningEntry) {
  if (!current(sequence)) return
  try {
    await api.proof(entry)
  } catch (e) {
    toast.error(apiErrorMessage(e, t('common.error')))
  }
}

watch(() => supplier.currentSupplierId, () => { void load(props.initialDate) }, { immediate: true })
watch(() => props.initialDate, value => { if (value !== date.value) void refresh(value) })
useReturnRefresh(() => {
  if (!busy.value && !invalidDate.value && date.value && !guard.isDirty() && report.value?.effective_on === date.value) void load(date.value)
})
onBeforeUnmount(() => { ++sequence })
</script>

<template>
  <div ref="panel" tabindex="-1" class="max-w-6xl space-y-4 text-sm outline-none" :aria-busy="busy">
    <section class="rounded-lg border border-neutral-200 bg-surface shadow-sm">
      <div class="p-4 space-y-3">
        <h2 class="text-base font-semibold">
          {{ reviewing ? t('tax_evidence.openings.confirm', { date: formatDate(date) }) : t('tax_evidence.openings.title') }}
        </h2>
        <p class="text-neutral-600">{{ t('tax_evidence.openings.balance_hint') }}</p>
        <div v-if="!reviewing" class="flex flex-wrap items-end gap-2">
          <div>
            <label :for="id" class="mb-1 block font-medium">{{ t('tax_evidence.openings.date') }}</label>
            <DateInput v-model="date" :input-id="id" class="h-9 px-2 border border-neutral-300 rounded-md"
              min="2000-01-01" max="2099-12-31" required :disabled="busy" @change="refresh"
              @blur="invalidDate = !($event.target as HTMLInputElement).validity.valid" />
          </div>
          <button type="button" :class="btnOutline('neutral')" :disabled="busy || !date || invalidDate" @click="refresh(date)">
            <TabIcon name="cycle" />{{ t('common.refresh') }}
          </button>
        </div>
        <p v-if="busy" role="status">{{ t('common.loading') }}</p>
        <div v-if="error" role="alert" class="rounded-md border border-danger-200 bg-danger-50 p-3 text-danger-700">
          {{ error }}
          <button v-if="conflict && reviewing" type="button" :class="btnOutlineSm('neutral')" @click="refresh(date)">
            <TabIcon name="cycle" />{{ t('common.refresh') }}
          </button>
        </div>
        <template v-if="report">
          <p v-if="report.locked" class="text-warning-700">{{ report.lock_reason || t('tax_evidence.openings.locked') }}</p>
          <p v-else-if="!editable" class="text-neutral-600">{{ t('tax_evidence.openings.read_only') }}</p>
          <p v-else-if="!rows.length">{{ t('tax_evidence.openings.empty') }}</p>
          <template v-else-if="!reviewing">
            <p>{{ t('tax_evidence.openings.instructions') }}</p>
            <details class="rounded-md border border-neutral-200 p-3">
              <summary class="cursor-pointer font-medium text-primary-700">{{ t('tax_evidence.openings.import') }}</summary>
              <p class="my-2 text-neutral-600">{{ t('tax_evidence.openings.import_help') }}</p>
              <code class="break-words">{{ t('tax_evidence.openings.columns') }}</code>
              <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" :class="btnOutlineSm('neutral')" @click="templateCsv">
                  <TabIcon name="download" />{{ t('tax_evidence.openings.template') }}
                </button>
                <label :class="[btnOutlineSm('primary'), uploadClass]">
                  <TabIcon name="upload" />{{ t('tax_evidence.openings.choose') }}
                  <input type="file" :class="fileClass" accept=".csv,.xlsx" :disabled="!ready" @change="importFile" />
                </label>
              </div>
            </details>
            <p v-if="imported" role="status" class="text-primary-700">{{ t('tax_evidence.openings.imported', { count: imported }) }}</p>
          </template>
          <p v-else>{{ t('tax_evidence.openings.confirm_hint', { count: changed.length }) }}</p>
        </template>
      </div>
      <template v-if="report && rows.length">
        <article v-for="p in reviewing ? changed : previews" :key="p.row.account_key"
          class="grid grid-cols-1 gap-3 border-t border-neutral-200 p-4 md:grid-cols-3" data-test="opening-row">
          <div class="min-w-0 space-y-1">
            <div class="text-xs text-neutral-500">
              {{ p.row.instrument === 'bank' ? t('tax_evidence.openings.bank') : t('tax_evidence.openings.cash') }} · {{ p.row.currency }}
            </div>
            <h3 class="font-semibold break-words">{{ p.row.label }}</h3>
            <div class="text-neutral-600">{{ t('tax_evidence.openings.previous', { amount: formatMoney(p.row.previous_czk) }) }}</div>
            <div v-if="p.row.original" class="text-primary-700">
              {{ t('tax_evidence.openings.existing', { amount: formatMoney(p.row.original.amount, p.row.currency, 2) }) }}
              <span v-if="p.row.currency !== 'CZK'">({{ formatMoney(p.row.original.amount_czk) }})</span>
            </div>
            <template v-if="p.row.statement_amount != null">
              <p>{{ t('tax_evidence.openings.statement', { date: formatDate(p.row.statement_date), amount: formatMoney(p.row.statement_amount, p.row.currency, 2) }) }}</p>
              <button v-if="editable && !reviewing && !p.row.cancel" type="button" :class="btnOutlineSm('primary')"
                :disabled="!ready" @click="useStatement(p.row)">
                <TabIcon name="uturn" />{{ t('tax_evidence.openings.use_statement') }}
              </button>
              <p v-if="p.statementDiffers" class="text-warning-700">{{ t('tax_evidence.openings.discrepancy') }}</p>
            </template>
          </div>
          <div class="min-w-0 space-y-2">
            <p v-if="p.row.cancel" class="font-medium text-danger-700">{{ t('tax_evidence.openings.cancel_pending') }}</p>
            <template v-else-if="editable && !reviewing">
              <label class="block">
                {{ t('tax_evidence.openings.amount', { currency: p.row.currency }) }}
                <input v-model="p.row.amount" inputmode="decimal" :class="[inputClass, 'mt-1 text-right font-mono']"
                  :disabled="!ready" data-test="opening-amount" />
              </label>
              <label v-if="p.row.currency !== 'CZK'" class="block">
                {{ t('tax_evidence.openings.amount_czk') }}
                <input v-model="p.row.czk" inputmode="decimal" :class="[inputClass, 'mt-1 text-right font-mono']"
                  :disabled="!ready" data-test="opening-czk" />
              </label>
              <p v-if="p.invalid" class="text-danger-700">{{ t(p.row.currency === 'CZK' ? 'tax_evidence.openings.invalid' : 'tax_evidence.openings.invalid_fx') }}</p>
            </template>
            <strong v-else-if="reviewing" class="block text-primary-700">
              {{ t(p.row.original ? 'tax_evidence.openings.replace_title' : 'tax_evidence.openings.new') }}
              {{ formatMoney(p.amount, p.row.currency, 2) }}
            </strong>
            <div v-if="p.changed && !p.invalid" class="font-mono tabular-nums">
              {{ formatMoney(p.was) }} → {{ formatMoney(p.proposed) }}
              <div class="text-xs">{{ t('tax_evidence.openings.difference', { amount: formatMoney(p.difference) }) }}</div>
            </div>
            <button v-if="p.row.original && editable && !reviewing" type="button" :class="btnOutlineSm(p.row.cancel ? 'neutral' : 'danger')"
              :disabled="!ready" data-test="cancel-opening" @click="p.row.cancel = !p.row.cancel">
              <TabIcon :name="p.row.cancel ? 'uturn' : 'trash'" />{{ t(p.row.cancel ? 'tax_evidence.openings.undo' : 'tax_evidence.openings.cancel') }}
            </button>
          </div>
          <div v-if="!p.row.cancel" class="min-w-0 space-y-2">
            <template v-if="editable && !reviewing">
              <label class="block">
                {{ t('tax_evidence.openings.note') }}
                <input v-model="p.row.note" maxlength="500" :class="[inputClass, 'mt-1']" :disabled="!ready" data-test="opening-note" />
              </label>
              <label :class="[btnOutlineSm('neutral'), uploadClass]">
                <TabIcon name="upload" />{{ t('tax_evidence.openings.attach') }}
                <input type="file" :class="fileClass" accept=".pdf,.jpg,.jpeg,.png" :disabled="!ready" @change="attach(p.row, $event)" />
              </label>
              <p class="text-xs text-neutral-500">{{ t('tax_evidence.openings.proof_formats') }}</p>
            </template>
            <p v-else-if="p.row.note" class="break-words">{{ p.row.note }}</p>
            <p v-else-if="p.row.original?.note" class="text-warning-700">{{ t('tax_evidence.openings.note_removed') }}</p>
            <div v-if="p.row.proof || p.row.original?.proof_name" class="flex flex-wrap items-center gap-2">
              <span v-if="p.row.proof" class="break-all">{{ p.row.proof.name }}</span>
              <span v-else-if="p.row.removeProof" class="text-danger-700">{{ t('tax_evidence.openings.removed') }}</span>
              <button v-else-if="p.row.original" type="button" :class="btnOutlineSm('primary')" :title="p.row.original.proof_name ?? ''" @click="download(p.row.original)">
                <TabIcon name="download" />{{ t('tax_evidence.openings.proof') }}
              </button>
              <button v-if="editable && !reviewing" type="button" :class="btnOutlineSm('neutral')" :disabled="!ready"
                @click="p.row.proof ? p.row.proof = undefined : p.row.removeProof = !p.row.removeProof">
                <TabIcon :name="p.row.removeProof ? 'uturn' : 'x'" />{{ t(p.row.removeProof ? 'tax_evidence.openings.undo' : 'common.remove') }}
              </button>
            </div>
          </div>
        </article>
        <div class="space-y-3 border-t border-neutral-200 p-4">
          <h3 class="font-medium">{{ t('tax_evidence.openings.result', { date: formatDate(report.effective_on) }) }}</h3>
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div v-for="sum in totals" :key="sum.instrument" class="rounded-md p-3"
              :class="sum.mismatch && !sum.invalid ? 'bg-warning-50 text-warning-700' : 'bg-neutral-50'">
              {{ t('tax_evidence.cash_journal.instrument_' + sum.instrument) }}
              <strong class="ml-1 font-mono">{{ sum.invalid ? t('tax_evidence.openings.incomplete') : formatMoney(sum.total) }}</strong>
              <p v-if="sum.prior != null" class="mt-1 text-xs">{{ t('tax_evidence.openings.prior', { amount: formatMoney(sum.prior) }) }}</p>
              <p v-if="sum.mismatch && !sum.invalid" class="mt-1">{{ t('tax_evidence.openings.mismatch') }}</p>
            </div>
          </div>
          <p v-if="tooMany" role="alert" class="text-danger-700">{{ t('tax_evidence.openings.limits') }}</p>
          <div v-if="editable" class="flex flex-wrap gap-2">
            <template v-if="reviewing">
              <button type="button" :class="btnOutline('neutral')" :disabled="busy" data-test="back" @click="review(false)">
                <TabIcon name="chevronLeft" />{{ t('tax_evidence.openings.back') }}
              </button>
              <button type="button" :class="btnFilled('success')" :disabled="!valid" data-test="save" @click="save">
                <TabIcon name="check" />{{ t('tax_evidence.openings.save') }}
              </button>
            </template>
            <button v-else type="button" :class="btnFilled('primary')" :disabled="!valid" data-test="review" @click="review(true)">
              <TabIcon name="chevronRight" />{{ t('tax_evidence.openings.review') }}
            </button>
          </div>
        </div>
      </template>
    </section>
    <details v-if="report?.history.length && !reviewing" class="rounded-lg border border-neutral-200 bg-surface shadow-sm">
      <summary class="cursor-pointer p-4 font-medium">{{ t('tax_evidence.openings.history', { count: report.history.length }) }}</summary>
      <div v-for="entry in report.history" :key="entry.id" class="flex flex-wrap items-start justify-between gap-3 border-t border-neutral-200 p-4">
        <div class="min-w-0">
          <strong class="break-words">{{ formatDate(entry.effective_on) }} · {{ entry.label }}</strong>
          <span class="ml-2">{{ t(entry.cancelled ? 'tax_evidence.openings.cancelled' : entry.active ? 'tax_evidence.openings.active' : 'tax_evidence.openings.replaced') }}</span>
          <p class="font-mono">{{ formatMoney(entry.amount, entry.currency, 2) }} <span v-if="entry.currency !== 'CZK'">({{ formatMoney(entry.amount_czk) }})</span></p>
          <p v-if="entry.note" class="break-words">{{ entry.note }}</p>
          <p class="mt-1 text-xs text-neutral-500">
            {{ formatDateTime(entry.created_at) }}
            <span v-if="entry.created_by"> · {{ t('tax_evidence.openings.user', { id: entry.created_by }) }}</span>
          </p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button v-if="entry.proof_name" type="button" :class="btnOutlineSm('primary')" :title="entry.proof_name" @click="download(entry)">
            <TabIcon name="download" />{{ t('tax_evidence.openings.proof') }}
          </button>
          <button v-if="entry.effective_on !== report.effective_on" type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="refresh(entry.effective_on)">
            <TabIcon name="calendar" />{{ t('tax_evidence.openings.open_date') }}
          </button>
        </div>
      </div>
    </details>
  </div>
</template>
