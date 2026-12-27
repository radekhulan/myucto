<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { aiErrorMessage, appliedId, type AiApplied, type AiInternalDocument, type AiOtherItem } from '@/api/aiAssistant'
import { aiAssistantProposalsApi, type AiProposalStatus } from '@/api/aiAssistantProposals'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { confirmDialog } from '@/composables/useConfirmDialog'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { btnFilled, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { isCalendarIsoDate } from '@/utils/date'

type BatchRow = { index: number; key: string } & (
  | { kind: 'internal_document'; proposal: AiInternalDocument }
  | { kind: 'other_item'; proposal: AiOtherItem }
)
type BatchKind = BatchRow['kind']
interface RowState { preview?: AiProposalStatus; error?: string; outcome?: 'saved' | 'existing' }

const props = defineProps<{
  messageId: number
  internalDocuments: AiInternalDocument[]
  otherItems: AiOtherItem[]
  applied?: AiApplied
  sourceBlocked: boolean
  embedded?: boolean
}>()
const emit = defineEmits<{ applied: [kind: BatchKind, index: number, targetId: number] }>()
const { t } = useI18n()
const auth = useAuthStore()
const supplier = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const scope = computed(() => `${supplier.currentSupplierId}:${auth.user?.id}:${props.messageId}`)
const expanded = ref(false)
const reading = ref(false)
const busy = ref(false)
const selection = ref<string[]>([])
const state = reactive<Record<string, RowState>>({})
let generation = 0

const rows = computed<BatchRow[]>(() => [
  ...(props.internalDocuments.length > 1 ? props.internalDocuments.map((proposal, index) => ({
    kind: 'internal_document' as const, key: `document-${index}`, index, proposal,
  })) : []),
  ...(props.otherItems.length > 1 ? props.otherItems.map((proposal, index) => ({
    kind: 'other_item' as const, key: `item-${index}`, index, proposal,
  })) : []),
])

function duplicateKey(row: BatchRow): string {
  const proposal = row.proposal
  const title = (proposal.title || '').trim().toLocaleLowerCase().replace(/\s+/g, ' ')
  const partner = proposal.partner_id || proposal.partner_ico || proposal.partner_name?.trim().toLocaleLowerCase() || ''
  return row.kind === 'internal_document'
    ? JSON.stringify([row.kind, row.proposal.document_date, partner, row.proposal.total_debit, title])
    : JSON.stringify([row.kind, row.proposal.side, row.proposal.issued_on, row.proposal.due_on, partner, row.proposal.amount, row.proposal.currency, title])
}

const duplicates = computed(() => {
  const seen = new Set<string>()
  const repeated = new Set<string>()
  for (const row of rows.value) {
    const key = duplicateKey(row)
    if (seen.has(key)) repeated.add(key)
    seen.add(key)
  }
  return repeated
})

function blocked(row: BatchRow): string | null {
  const preview = state[row.key]?.preview
  if (props.sourceBlocked || preview?.source_blocked) return t('accounting.ai_assistant.apply.source_blocked')
  if (!auth.canWrite(row.kind === 'internal_document' ? 'accounting.journal.write' : 'other_items')) return t('accounting.ai_assistant.batch.no_permission')
  if (duplicates.value.has(duplicateKey(row))) return t('accounting.ai_assistant.batch.duplicate')
  if (row.kind === 'internal_document') {
    if (preview?.posting_problem) return preview.posting_problem
    if (!row.proposal.postable || !row.proposal.lines?.length || row.proposal.unknown_accounts?.length || row.proposal.problems?.length) {
      return row.proposal.problems?.[0] || t('accounting.ai_assistant.internal_document.problems_reason')
    }
  } else {
    const item = row.proposal
    if (!item.title?.trim() || !Number.isFinite(item.amount) || item.amount <= 0 || !isCalendarIsoDate(item.issued_on)
        || !isCalendarIsoDate(item.due_on) || item.unknown_accounts?.length || (item.installments?.length && !item.installments_valid)) {
      return t('accounting.ai_assistant.batch.incomplete')
    }
  }
  if (preview?.attachment_count && !auth.canWrite('documents.move')) return t('accounting.ai_assistant.batch.attachment_permission')
  return null
}

function targetId(row: BatchRow): number | null {
  return state[row.key]?.preview?.target_id ?? appliedId(props.applied, row.kind, row.index)
}

function selectable(row: BatchRow): boolean {
  return !targetId(row) && !!state[row.key]?.preview?.revision && !state[row.key]?.error && !blocked(row)
}

const chosen = computed(() => rows.value.filter(row => selection.value.includes(row.key) && selectable(row)))

function keepResult(row: BatchRow, preview: AiProposalStatus, outcome: RowState['outcome']) {
  state[row.key] = { preview, outcome }
  if (preview.target_id) emit('applied', row.kind, row.index, preview.target_id)
}

async function previewBatch() {
  if (reading.value || busy.value) return
  const current = ++generation
  reading.value = true
  selection.value = []
  for (const row of rows.value) {
    const previous = state[row.key]
    if (previous?.preview?.target_id) continue
    delete state[row.key]
  }
  try {
    await Promise.all(rows.value.filter(row => !state[row.key]?.preview?.target_id && !blocked(row)).map(async row => {
      try {
        const result = await aiAssistantProposalsApi.preview({ messageId: props.messageId, kind: row.kind, index: row.index })
        if (current === generation) keepResult(row, result, result.target_id ? 'existing' : undefined)
      } catch (e) {
        if (current === generation) state[row.key] = { error: aiErrorMessage(e, t('accounting.ai_assistant.batch.preview_failed')) }
      }
    }))
  } finally {
    if (current === generation) reading.value = false
  }
}

function toggle() {
  if (busy.value) return
  expanded.value = !expanded.value
  if (expanded.value) void previewBatch()
}

async function createDrafts() {
  if (reading.value || busy.value || !chosen.value.length || blockDemoMutation()) return
  const current = generation
  const messageId = props.messageId
  const candidates = chosen.value.map(row => ({ row, revision: state[row.key]!.preview!.revision }))
  busy.value = true
  try {
    const confirmed = await confirmDialog({
      title: t('accounting.ai_assistant.batch.title'),
      message: t('accounting.ai_assistant.batch.confirm', { count: candidates.length }),
      confirmLabel: t('accounting.ai_assistant.batch.save'),
    })
    if (!confirmed || current !== generation || blockDemoMutation()) return
    selection.value = []
    for (const { row, revision } of candidates) {
      if (current !== generation || blockDemoMutation()) break
      if (!selectable(row)) continue
      try {
        const result = await aiAssistantProposalsApi.apply({ messageId, kind: row.kind, index: row.index }, revision, 'draft')
        if (current !== generation) break
        if (!result.target_id) {
          state[row.key] = { error: t('accounting.ai_assistant.batch.failed') }
          continue
        }
        keepResult(row, result, result.replayed ? 'existing' : 'saved')
      } catch (e) {
        if (current !== generation) break
        state[row.key] = { error: aiErrorMessage(e, t('accounting.ai_assistant.batch.failed')) }
      }
    }
  } finally {
    if (current === generation) busy.value = false
  }
}

function detailsPath(row: BatchRow, id: number) {
  return row.kind === 'internal_document' ? `/accounting/internal-documents/${id}` : `/other-items/${id}`
}

watch(scope, () => {
  generation++
  selection.value = []
  expanded.value = false
  reading.value = false
  busy.value = false
  for (const key of Object.keys(state)) delete state[key]
}, { flush: 'sync' })
onBeforeUnmount(() => { generation++ })
</script>

<template>
  <section class="rounded-lg border border-neutral-200 bg-surface" data-test="ai-draft-batch">
    <button type="button" class="flex w-full cursor-pointer items-center justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm font-medium text-neutral-800 hover:bg-neutral-50"
      :aria-expanded="expanded" :disabled="busy" data-test="ai-draft-review" @click="toggle">
      <span class="inline-flex items-center gap-2">
        <svg class="w-4 h-4 shrink-0 text-primary-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
        {{ t('accounting.ai_assistant.batch.title') }}
      </span>
      <svg class="w-3.5 h-3.5 shrink-0 text-neutral-500 transition-transform" :class="expanded ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
    </button>
    <div v-if="expanded" class="space-y-2 border-t border-neutral-200 p-3">
      <p class="text-xs text-neutral-600">{{ t('accounting.ai_assistant.batch.hint') }}</p>
      <ul class="divide-y divide-neutral-100">
        <li v-for="row in rows" :key="row.key" class="space-y-1 py-2 text-sm" data-test="ai-draft-row">
          <label class="flex min-w-0 items-start gap-2">
            <input v-model="selection" type="checkbox" :value="row.key" :disabled="busy || reading || !selectable(row)"
              class="mt-0.5 h-4 w-4 shrink-0 rounded border-neutral-300" />
            <span class="min-w-0 font-medium wrap-anywhere">{{ row.proposal.title }}</span>
            <span class="shrink-0 text-xs tabular-nums text-neutral-600">
              {{ row.kind === 'internal_document' ? formatMoney(row.proposal.total_debit) : formatMoney(row.proposal.amount, row.proposal.currency) }}
            </span>
          </label>
          <details class="ml-6 text-xs text-neutral-600">
            <summary class="cursor-pointer">{{ t('accounting.ai_assistant.batch.details') }}</summary>
            <template v-if="row.kind === 'internal_document'">
              <p class="mt-1">{{ t('accounting.ai_assistant.internal_document.document_date') }} {{ formatDate(row.proposal.document_date) }}</p>
              <p>{{ t('accounting.ai_assistant.internal_document.entry_date') }} {{ formatDate(row.proposal.entry_date) }}</p>
              <p v-if="row.proposal.partner_name">{{ row.proposal.partner_name }}</p>
              <ul class="mt-1 space-y-0.5 tabular-nums">
                <li v-for="(line, index) in row.proposal.lines" :key="index">
                  {{ t(line.side === 'debit' ? 'accounting.ai_assistant.proposal.debit' : 'accounting.ai_assistant.proposal.credit') }} {{ line.account_code }} · {{ formatMoney(line.amount) }}
                </li>
              </ul>
            </template>
            <template v-else>
              <p class="mt-1">{{ t('accounting.ai_assistant.other_item.issued_on') }} {{ formatDate(row.proposal.issued_on) }}</p>
              <p>{{ t('accounting.ai_assistant.other_item.due_on') }} {{ formatDate(row.proposal.due_on) }}</p>
              <p v-if="row.proposal.partner_name">{{ row.proposal.partner_name }}</p>
              <p v-if="row.proposal.account_code || row.proposal.counter_account_code">{{ row.proposal.account_code }} → {{ row.proposal.counter_account_code }}</p>
              <template v-if="row.proposal.installments?.length">
                <p class="mt-1">{{ t('accounting.ai_assistant.batch.installments', { count: row.proposal.installments.length }) }}</p>
                <ul class="space-y-0.5 tabular-nums">
                  <li v-for="(payment, index) in row.proposal.installments" :key="index">
                    {{ formatDate(payment.due_on) }} · {{ formatMoney(payment.amount, row.proposal.currency) }}
                  </li>
                </ul>
              </template>
            </template>
            <p v-if="state[row.key]?.preview?.attachment_count" class="mt-1">{{ t('accounting.ai_assistant.apply.attachments', { count: state[row.key]?.preview?.attachment_count }) }}</p>
          </details>
          <div class="ml-6 text-xs">
            <template v-if="targetId(row)">
              <RouterLink :to="detailsPath(row, targetId(row)!)" :data-workspace-open="embedded ? 'tab' : undefined" class="font-medium text-success-700 underline underline-offset-2">
                {{ t(state[row.key]?.outcome === 'saved' ? 'accounting.ai_assistant.batch.saved' : 'accounting.ai_assistant.batch.existing', { id: targetId(row) }) }}
              </RouterLink>
              <p v-if="state[row.key]?.preview?.pending_attachment_ids.length" class="mt-0.5 text-warning-700">{{ t('accounting.ai_assistant.apply.attachment_pending') }}</p>
              <p v-for="(warning, index) in state[row.key]?.preview?.dimension_warnings ?? []" :key="index" class="mt-0.5 text-warning-700">{{ warning.message }}</p>
            </template>
            <p v-else-if="state[row.key]?.error || blocked(row)" class="text-warning-700">{{ state[row.key]?.error || blocked(row) }}</p>
            <p v-else-if="selectable(row)" class="text-success-700">{{ t('accounting.ai_assistant.batch.ready') }}</p>
          </div>
        </li>
      </ul>
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" :class="btnFilled('primary')" :disabled="busy || reading || !chosen.length" data-test="ai-draft-save" @click="createDrafts">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
          {{ t('accounting.ai_assistant.batch.save') }}
        </button>
        <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy || reading" data-test="ai-draft-refresh" @click="previewBatch">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
          {{ t('accounting.ai_assistant.batch.refresh') }}
        </button>
        <span class="text-xs text-neutral-600" role="status" aria-live="polite">
          {{ reading ? t('common.loading') : busy ? t('accounting.ai_assistant.batch.saving') : t('accounting.ai_assistant.batch.selected', { count: chosen.length }) }}
        </span>
      </div>
    </div>
  </section>
</template>
