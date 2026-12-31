<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { MatchSuggestionCandidate } from '@/api/bank'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { candidateSignals, candidateFlags } from '@/utils/matchSignals'
import ConfidenceLabel from '@/components/automation/ConfidenceLabel.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = withDefaults(defineProps<{
  candidate: MatchSuggestionCandidate
  reviewing: boolean
  canAccept: boolean
  /** true = kompaktní (mobil/modal): tlačítko na celou šířku pod obsahem. false = desktop expand řádek. */
  dense?: boolean
}>(), { dense: false })

const emit = defineEmits<{ accept: [] }>()
const { t } = useI18n()

function signalLabel(signal: string): string {
  return t(`bank.match_signal.${signal}`, { n: props.candidate.invoice_ids?.length ?? 1 })
}

function flagLabel(flag: string): string {
  const rawAmount = flag === 'fee_gap' ? props.candidate.fee_amount
    : flag === 'overpayment' ? props.candidate.overpayment_amount
      : null
  return t(`bank.match_flag.${flag}`, {
    n: props.candidate.invoice_ids?.length ?? 1,
    amount: rawAmount === null ? '—' : formatMoney(rawAmount, props.candidate.display.currency),
  })
}
</script>

<template>
  <div class="rounded-md border p-3" data-test="match-candidate"
    :class="[candidate.recommended ? 'border-success-500/60' : 'border-neutral-200', { 'bg-surface': dense, 'opacity-60': candidate.display.paid }]">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-1.5">
          <span class="font-mono text-sm text-neutral-800 break-words">{{ candidate.display.ref || '—' }}</span>
          <span v-if="candidate.recommended" data-test="match-candidate-recommended" :title="t('bank.match_v2.recommended_hint')"
            class="text-[10px] uppercase px-1.5 py-0.5 rounded font-semibold bg-success-50 text-success-700">{{ t('bank.match_v2.recommended') }}</span>
          <span v-if="candidate.display.paid" data-test="match-candidate-paid"
            class="text-[10px] uppercase px-1.5 py-0.5 rounded font-semibold bg-neutral-200 text-neutral-600">{{ t('bank.candidate_paid') }}</span>
        </div>
        <div v-if="candidate.display.party" class="text-xs text-neutral-500 truncate">{{ candidate.display.party }}</div>
        <div class="mt-1 font-mono text-sm">{{ formatMoney(candidate.display.amount, candidate.display.currency) }}</div>
        <div v-if="candidate.display.amount_now != null" class="text-xs text-neutral-500" data-test="match-candidate-amount-now">
          {{ t('invoice.retention.amount_now') }}: <span class="font-mono">{{ formatMoney(candidate.display.amount_now, candidate.display.currency) }}</span>
        </div>
        <div v-if="candidate.display.due_date" class="text-xs text-neutral-500">{{ t('bank.match_v2.due_date', { date: formatDate(candidate.display.due_date) }) }}</div>
      </div>
      <div v-if="!dense" class="flex flex-col items-end gap-2">
        <ConfidenceLabel :confidence="candidate.score" />
        <button v-if="canAccept" type="button" :disabled="reviewing" :class="btnOutline('success')" @click="emit('accept')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
          {{ t('bank.match_v2.accept') }}
        </button>
      </div>
      <ConfidenceLabel v-else :confidence="candidate.score" />
    </div>
    <ul v-if="candidateSignals(candidate).length" class="mt-2 space-y-1 text-xs text-neutral-600">
      <li v-for="signal in candidateSignals(candidate)" :key="signal" class="flex gap-1.5">
        <span class="text-success-600">✓</span><span>{{ signalLabel(signal) }}</span>
      </li>
    </ul>
    <ul v-if="candidateFlags(candidate).length" class="mt-2 space-y-1 text-xs text-warning-600">
      <li v-for="flag in candidateFlags(candidate)" :key="flag" class="flex gap-1.5">
        <span>⚠</span><span>{{ flagLabel(flag) }}</span>
      </li>
    </ul>
    <button v-if="dense && canAccept" type="button" :disabled="reviewing"
      class="mt-3 w-full justify-center" :class="btnOutline('success')" @click="emit('accept')">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
      {{ t('bank.match_v2.accept') }}
    </button>
  </div>
</template>
