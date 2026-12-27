<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { AiJournalEntry, AiManualDraft } from '@/api/aiAssistant'
import { accountingApi } from '@/api/accounting'
import { compactDimensions } from '@/api/dimensions'
import { useAiProposal, type AiProposalProps } from './useAiProposal'
import { useAuthStore } from '@/stores/auth'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline, disabledTitle, BTN_DISABLED_NOTE } from '@/components/ui/buttonStyles'

const props = withDefaults(defineProps<AiProposalProps & {
  entry: AiJournalEntry
  linkDocumentIds?: number[]
}>(), { linkDocumentIds: () => [] })

const emit = defineEmits<{ posted: [entryId: number] }>()

const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const { apply, busy: posting, canRetryAttachments, reference, retryAttachments, targetId: postedId, unavailable } =
  useAiProposal(props, 'journal_entry', id => emit('posted', id), async () => {
    const entry = await accountingApi.createEntry({
      entry_date: props.entry.entry_date,
      description: props.entry.description || undefined,
      document_no: props.entry.document_no || undefined,
      lines: props.entry.lines.map(l => ({
        account_code: l.account_code, side: l.side, amount: Number(l.amount), line_text: l.note ?? undefined,
        ...(!Array.isArray(l.dimensions) && l.dimensions ? { dimensions: compactDimensions(l.dimensions) } : {}),
      })),
    })
    return entry.id
  })

const canWrite = computed(() => auth.canWrite('accounting.journal.write') && auth.canWrite('accounting'))
const totalDebit = computed(() => props.entry.lines.filter(l => l.side === 'debit').reduce((s, l) => s + Number(l.amount || 0), 0))
const totalCredit = computed(() => props.entry.lines.filter(l => l.side === 'credit').reduce((s, l) => s + Number(l.amount || 0), 0))
const unknown = computed(() => props.entry.unknown_accounts ?? [])

const blockReason = computed<string | null>(() => {
  if (unavailable.value) return unavailable.value
  if (!canWrite.value) return t('accounting.ai_assistant.proposal.no_permission')
  if (!props.entry.balanced) return t('accounting.ai_assistant.proposal.not_balanced_reason')
  if (props.entry.dimension_problems?.length) return props.entry.dimension_problems.join(' ')
  if (unknown.value.length) return t('accounting.ai_assistant.proposal.unknown_reason')
  if (!props.entry.lines.length) return t('accounting.ai_assistant.proposal.no_lines')
  return null
})

function post() {
  if (blockReason.value) return
  return apply('post', t('accounting.ai_assistant.proposal.confirm'),
    result => t('accounting.ai_assistant.proposal.posted', { id: result.target_id }))
}

function openInManualEntry() {
  if ((!reference.value && !props.documentAnalysisId) || unavailable.value) return
  const aiDraft: AiManualDraft = {
    entry_date: props.entry.entry_date,
    description: props.entry.description ?? '',
    document_no: props.entry.document_no ?? '',
    lines: props.entry.lines.map(l => ({ ...l, amount: Number(l.amount), line_text: l.note ?? undefined })),
    document_ids: props.documentAnalysisId ? [props.documentAnalysisId] : [],
  }
  router.push({
    name: 'accounting-journal-new',
    state: {
      aiDraft: JSON.parse(JSON.stringify(aiDraft)),
      ...(reference.value ? { aiProposal: { ...reference.value } } : { aiDocumentAnalysis: true }),
    },
  })
}
</script>

<template>
  <div class="border border-neutral-200 rounded-lg bg-surface overflow-hidden" data-test="ai-journal-proposal">
    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1 px-3 py-2 bg-neutral-50 border-b border-neutral-200">
      <span class="text-xs font-semibold uppercase tracking-wide text-neutral-500">{{ t('accounting.ai_assistant.proposal.title') }}</span>
      <span class="text-sm text-neutral-800 font-medium min-w-0 break-words">{{ entry.description || '—' }}</span>
      <span class="text-xs text-neutral-500 whitespace-nowrap">{{ formatDate(entry.entry_date) }}</span>
      <span v-if="entry.document_no" class="text-xs text-neutral-500 whitespace-nowrap">{{ t('accounting.ai_assistant.proposal.document_no') }}: {{ entry.document_no }}</span>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="text-xs text-neutral-500 uppercase tracking-wide">
          <tr>
            <th class="px-3 py-1.5 text-left font-medium">{{ t('accounting.ai_assistant.proposal.account') }}</th>
            <th class="px-3 py-1.5 text-right font-medium whitespace-nowrap">{{ t('accounting.ai_assistant.proposal.debit') }}</th>
            <th class="px-3 py-1.5 text-right font-medium whitespace-nowrap">{{ t('accounting.ai_assistant.proposal.credit') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(l, i) in entry.lines" :key="i" class="border-t border-neutral-100">
            <td class="px-3 py-1.5">
              <span class="font-mono" :class="unknown.includes(l.account_code) ? 'text-danger-600 font-semibold' : 'text-neutral-800'">{{ l.account_code }}</span>
              <span v-if="l.account_name" class="text-neutral-600"> · {{ l.account_name }}</span>
              <span v-if="l.note" class="block text-xs text-neutral-400">{{ l.note }}</span>
              <span v-if="l.dimension_labels?.length" class="block text-xs text-neutral-500">{{ l.dimension_labels.join(' · ') }}</span>
            </td>
            <td class="px-3 py-1.5 text-right tabular-nums whitespace-nowrap">{{ l.side === 'debit' ? formatMoney(l.amount) : '' }}</td>
            <td class="px-3 py-1.5 text-right tabular-nums whitespace-nowrap">{{ l.side === 'credit' ? formatMoney(l.amount) : '' }}</td>
          </tr>
        </tbody>
        <tfoot>
          <tr class="border-t border-neutral-200 font-medium">
            <td class="px-3 py-1.5 text-neutral-500">{{ t('accounting.ai_assistant.proposal.total') }}</td>
            <td class="px-3 py-1.5 text-right tabular-nums whitespace-nowrap">{{ formatMoney(totalDebit) }}</td>
            <td class="px-3 py-1.5 text-right tabular-nums whitespace-nowrap">{{ formatMoney(totalCredit) }}</td>
          </tr>
        </tfoot>
      </table>
    </div>

    <div v-if="!entry.balanced || unknown.length" class="px-3 py-2 space-y-1 border-t border-neutral-100">
      <p v-if="!entry.balanced" class="text-xs text-warning-700">{{ t('accounting.ai_assistant.proposal.not_balanced') }}</p>
      <p v-if="unknown.length" class="text-xs text-danger-600">{{ t('accounting.ai_assistant.proposal.unknown_accounts', { codes: unknown.join(', ') }) }}</p>
    </div>

    <div class="px-3 py-2 border-t border-neutral-100 space-y-1.5">
      <div class="flex flex-wrap items-center gap-2">
        <template v-if="postedId">
          <span class="inline-flex items-center gap-1.5 text-sm text-success-700 whitespace-nowrap">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.checkCircle" /></svg>
            {{ t('accounting.ai_assistant.proposal.posted_label', { id: postedId }) }}
          </span>
          <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: String(postedId) } }" :class="btnOutline('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
            {{ t('accounting.ai_assistant.proposal.open_entry') }}
          </RouterLink>
          <button v-if="canRetryAttachments" type="button" :class="btnOutline('primary')" :disabled="posting" @click="retryAttachments">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
            {{ t('accounting.ai_assistant.apply.retry_attachments') }}
          </button>
        </template>
        <template v-else>
          <button type="button" :class="btnFilled('success')" :disabled="!!blockReason || posting"
            :title="disabledTitle(!!blockReason, blockReason)" data-test="ai-proposal-post" @click="post">
            <svg v-if="posting" class="w-4 h-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" /><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round" /></svg>
            <svg v-else class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('accounting.ai_assistant.proposal.post') }}
          </button>
          <button v-if="canWrite && !unavailable" type="button" :class="btnOutline('primary')" data-test="ai-proposal-edit" @click="openInManualEntry">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
            {{ t('accounting.ai_assistant.proposal.edit') }}
          </button>
        </template>
      </div>
      <p v-if="blockReason && !postedId" :class="BTN_DISABLED_NOTE">{{ blockReason }}</p>
    </div>
  </div>
</template>
