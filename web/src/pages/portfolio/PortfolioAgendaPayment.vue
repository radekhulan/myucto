<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AgendaPeriod } from '@/api/portfolioAgendas'
import { ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatMoneyWhole } from '@/composables/useFormat'
import { paymentTone, TONE_BADGE } from './agendaState'

const props = defineProps<{ period: AgendaPeriod; disabled?: boolean }>()
const emit = defineEmits<{ open: [path: string] }>()
const { t } = useI18n()
const payment = computed(() => props.period.payment!)
const label = computed(() => t(`portfolio.agendas.payment.${payment.value.status}`))
const amount = computed(() => {
  const { status, amount, paid_amount } = payment.value
  return formatMoneyWhole(status === 'paid' || status === 'refund' || status === 'confirmed' ? amount : amount - paid_amount)
})
const title = computed(() => {
  const { due_on, paid_at, ordered_at, status, paid_amount } = payment.value
  return [
    t(`portfolio.agendas.payment_hint.${status}`),
    due_on ? t('portfolio.agendas.payment_due', { date: formatDate(due_on) }) : '',
    paid_at ? t('portfolio.agendas.payment_paid', { date: formatDate(paid_at), amount: formatMoneyWhole(paid_amount) }) : '',
    ordered_at && status !== 'paid' ? t('portfolio.agendas.payment_ordered', { date: formatDate(ordered_at.slice(0, 10)) }) : '',
  ].filter(Boolean).join('\n')
})
</script>

<template>
  <button type="button" :disabled="disabled" :title="title" :data-agenda-payment="payment.status"
    class="inline-flex max-w-full cursor-pointer items-center gap-1 rounded px-1.5 py-0.5 text-left text-xs font-medium ring-1 ring-inset hover:underline focus-visible:outline focus-visible:outline-primary-500"
    :class="TONE_BADGE[paymentTone(period)]" @click="emit('open', payment.link)">
    <svg class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
    <span class="min-w-0 break-words">{{ label }} <span class="whitespace-nowrap tabular-nums">{{ amount }}</span></span>
  </button>
</template>
