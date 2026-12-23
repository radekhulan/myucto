<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6AssessmentHistoryPage, J6AssessmentSummary, J6DocumentFormat } from '@/api/nonprofitTaxJ6Types'
import EmptyState from '@/components/ui/EmptyState.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formLabel, formTextarea } from '@/components/ui/formStyles'
import { useToast } from '@/composables/useToast'
import J6AssessmentEvidence from './J6AssessmentEvidence.vue'
import { money } from './j6Labels'

/**
 * Historie posouzení období: revize, důkaz, stažení dokumentů, odvolání a převod starší revize.
 * Stránku historie vlastní plocha (hlava historie je podmínkou potvrzení); panel ji jen listuje a hlásí změny.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  history: J6AssessmentHistoryPage
  canManage: boolean
  busy: boolean
  asOf?: string | null
}>()
const emit = defineEmits<{
  'update:history': [value: J6AssessmentHistoryPage]
  /** Hláška pro uživatele bez chyby (kurzor historie zastaral). */
  notice: [message: string]
  /** Začala akce nad historií: plocha smaže předchozí chybu. */
  started: []
  /** Odvolání nebo převod proběhly: plocha načte období znovu. */
  changed: []
  failed: [error: unknown]
  /** Běží odvolání nebo převod: plocha zatím nenačte přehled, odpojený panel by výsledek ani chybu nepředal. */
  writing: [value: boolean]
}>()
const { t, locale } = useI18n()
const toast = useToast()
const PAGE_LIMIT = 100

const action = ref<{ kind: 'withdraw' | 'convert'; row: J6AssessmentSummary; key: string } | null>(null)
const reason = ref('')
const acknowledged = ref(false)
const acting = ref(false)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
const selectedAssessment = ref<number | null>(null)

function idempotencyKey() {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID()
  return 'j6-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2)
}
async function load(position: string | null) {
  try {
    emit('update:history', await nonprofitTaxJ6Api.history(props.supplierId, props.periodId, position, PAGE_LIMIT))
    cursor.value = position
  } catch (value) {
    if (position !== null && apiErrorCode(value) === 'nonprofit_tax_cursor_stale') {
      // Mezitím vznikla nová revize: kurzor patří staré hlavě historie, načteme ji od začátku.
      back.value = []
      emit('notice', t('nonprofitTaxJ6.historyChanged'))
      await load(null)
      return
    }
    emit('failed', value)
  }
}
async function next() {
  if (!props.history.after) return
  back.value.push(cursor.value)
  await load(props.history.after)
}
async function previous() {
  const position = back.value.pop()
  if (position === undefined) return
  await load(position)
}
const isPaged = (row: J6AssessmentSummary) => row.storage_version === 'paged_v2'
const canWithdraw = (row: J6AssessmentSummary) => props.canManage && isPaged(row) && row.status === 'confirmed'
  && row.id === props.history.head.assessment_id
const canConvert = (row: J6AssessmentSummary) => props.canManage && !isPaged(row) && !!row.source_input_hash
function start(kind: 'withdraw' | 'convert', row: J6AssessmentSummary) {
  action.value = { kind, row, key: idempotencyKey() }
  reason.value = ''
  acknowledged.value = false
}
function setActing(value: boolean) {
  if (acting.value === value) return
  acting.value = value
  emit('writing', value)
}
onBeforeUnmount(() => setActing(false))
async function run() {
  const current = action.value
  if (!current || props.busy || acting.value || !acknowledged.value || !reason.value.trim()) return
  setActing(true)
  emit('started')
  try {
    if (current.kind === 'withdraw') {
      await nonprofitTaxJ6Api.withdraw(props.supplierId, props.periodId, current.row.id,
        { reason: reason.value.trim(), idempotency_key: current.key })
    } else {
      await nonprofitTaxJ6Api.convert(props.supplierId, props.periodId, current.row.id, {
        expected_storage_version: current.row.storage_version,
        expected_input_hash: current.row.source_input_hash ?? '', reason: reason.value.trim() })
    }
    action.value = null
    setActing(false)
    toast.success(t(current.kind === 'withdraw' ? 'nonprofitTaxJ6.toast.withdrawn' : 'nonprofitTaxJ6.toast.converted'))
    emit('changed')
  } catch (value) {
    setActing(false)
    emit('failed', value)
  }
}
function saveBlob(data: Blob, name: string) {
  const url = URL.createObjectURL(data)
  const link = document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  URL.revokeObjectURL(url)
}
async function downloadDocument(id: number, format: J6DocumentFormat) {
  try {
    const response = await nonprofitTaxJ6Api.document(props.supplierId, id, format)
    saveBlob(response.data as Blob, 'danove-posouzeni-' + id + '.' + format)
  } catch (value) { emit('failed', value) }
}
async function downloadExport(id: number) {
  try {
    const response = await nonprofitTaxJ6Api.export(props.supplierId, id)
    saveBlob(response.data as Blob, 'danove-posouzeni-' + id + '.ndjson')
  } catch (value) { emit('failed', value) }
}
</script>

<template>
  <section class="space-y-3">
    <h2 class="text-lg font-semibold">{{ t('nonprofitTaxJ6.history') }}</h2>
    <article v-for="row in history.rows" :key="row.id" data-test="history-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <strong>{{ t('nonprofitTaxJ6.revision', { revision: row.revision_no }) }}</strong>
            <span :class="row.status === 'confirmed' ? 'rounded-full bg-success-50 px-2 py-0.5 text-xs text-success-700' : 'rounded-full bg-neutral-100 px-2 py-0.5 text-xs text-neutral-700'">{{ t('nonprofitTaxJ6.status.' + row.status) }}</span>
            <span v-if="!isPaged(row)" class="rounded-full bg-warning-50 px-2 py-0.5 text-xs text-warning-800">{{ t('nonprofitTaxJ6.conversionRequired') }}</span>
          </div>
          <p class="text-sm text-neutral-600">{{ row.created_at }} · {{ row.reason }}</p>
          <p v-if="row.summary" class="text-sm">{{ t('nonprofitTaxJ6.assessedResult') }}: <span class="font-mono">{{ money(locale, row.summary.assessed_result_cents) }}</span></p>
        </div>
        <div class="flex flex-wrap gap-2">
          <template v-if="isPaged(row)">
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="selectedAssessment = row.id"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.eye" /></svg>{{ t('nonprofitTaxJ6.openEvidence') }}</button>
            <button v-for="format in (['pdf', 'xlsx'] as const)" :key="format" type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :data-test="'download-' + format" @click="downloadDocument(row.id, format)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxJ6.download.' + format) }}</button>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="downloadExport(row.id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.download" /></svg>{{ t('nonprofitTaxJ6.downloadNdjson') }}</button>
          </template>
          <button v-if="canWithdraw(row)" type="button" data-test="withdraw" class="whitespace-nowrap" :class="btnOutline('warning')" :disabled="busy || acting" @click="start('withdraw', row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitTaxJ6.withdraw') }}</button>
          <button v-if="canConvert(row)" type="button" data-test="convert" class="whitespace-nowrap" :class="btnOutline('primary')" :disabled="busy || acting" @click="start('convert', row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.convert') }}</button>
        </div>
      </div>
      <div v-if="action && action.row.id === row.id" data-test="history-action" class="mt-4 space-y-3 border-t border-neutral-200 pt-4">
        <p class="text-sm text-warning-700">{{ t('nonprofitTaxJ6.' + action.kind + 'Hint') }}</p>
        <label :class="formLabel">{{ t('nonprofitTaxJ6.actionReason') }}<textarea v-model="reason" data-test="history-reason" rows="2" maxlength="500" :class="formTextarea" class="mt-1" /></label>
        <div class="flex flex-wrap items-center gap-3">
          <label class="flex items-start gap-2 text-sm"><input v-model="acknowledged" data-test="history-ack" type="checkbox" class="mt-1" /><span>{{ t('nonprofitTaxJ6.' + action.kind + 'Acknowledge') }}</span></label>
          <button type="button" data-test="history-confirm" class="whitespace-nowrap" :class="action.kind === 'withdraw' ? btnOutline('warning') : btnOutline('primary')" :disabled="busy || acting || !acknowledged || !reason.trim()" @click="run"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.' + action.kind) }}</button>
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="action = null"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.cancel') }}</button>
        </div>
      </div>
    </article>
    <EmptyState v-if="!history.rows.length" data-test="history-empty" icon="clock" :title="t('nonprofitTaxJ6.noHistory')" dense boxed />
    <div class="flex flex-wrap gap-2"><button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!back.length" @click="previous"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button><button type="button" data-test="history-next" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!history.after" @click="next"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button></div>
    <J6AssessmentEvidence v-if="selectedAssessment" :key="selectedAssessment" :supplier-id="supplierId" :period-id="periodId" :assessment-id="selectedAssessment" :as-of="asOf" @failed="value => emit('failed', value)" />
  </section>
</template>
