<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ObligationSummary } from '@/api/portfolioAgendas'
import { ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatMoneyWhole } from '@/composables/useFormat'
import { TONE_BADGE } from './agendaState'
import { dayShort, DUTY_TONE, periodShort } from './duties'

/** Jedna povinnost firmy: stav podání a pod ním nezaplacená daň. Klik otevře detail období. */
const props = defineProps<{ duty: ObligationSummary; code: string; showName?: boolean }>()
const emit = defineEmits<{ inspect: []; open: [path: string] }>()
const { t } = useI18n()
const name = computed(() => t(`portfolio.agendas.catalog.${props.code}`))
const late = computed(() => props.duty.state === 'missing' || props.duty.state === 'unconfirmed')
const isPayment = computed(() => props.code === 'tax_advances')
const label = computed(() => {
  const { state, period } = props.duty
  if (state === 'soon' || state === 'planned') return t('portfolio.duties.by', { date: dayShort(period.deadline) })
  if (isPayment.value && state === 'missing') return t('portfolio.duties.state.unpaid')
  if (isPayment.value && state === 'done') return t('portfolio.duties.state.paid')
  return t(`portfolio.duties.state.${state}`)
})
const detail = computed(() => {
  const { period, overdue } = props.duty
  const more = overdue > 1 ? ` +${overdue - 1}` : ''
  return late.value ? `${periodShort(period)}${more} · ${t('portfolio.duties.days_late', { n: Math.abs(period.days_until_deadline ?? 0) })}` : periodShort(period)
})
const title = computed(() => [
  `${name.value} ${periodShort(props.duty.period)}`,
  t(`portfolio.duties.hint.${props.duty.state}`),
  props.duty.period.deadline ? t('portfolio.duties.deadline', { date: formatDate(props.duty.period.deadline) }) : '',
  props.duty.overdue > 1 ? t('portfolio.duties.more', { n: props.duty.overdue }) : '',
].filter(Boolean).join('\n'))
const unpaid = computed(() => isPayment.value ? null : props.duty.unpaid)
</script>

<template>
  <div class="min-w-0 space-y-1" :data-duty="code" :data-duty-state="duty.state">
    <button type="button" :title="title" class="block w-full min-w-0 cursor-pointer rounded-md px-1.5 py-1 text-left ring-1 ring-inset hover:brightness-95 focus-visible:outline focus-visible:outline-primary-500"
      :class="TONE_BADGE[DUTY_TONE[duty.state]]" @click="emit('inspect')">
      <span v-if="showName" class="block truncate text-[11px] font-medium opacity-80">{{ name }}</span>
      <span class="block truncate text-xs font-semibold">{{ label }}</span>
      <span class="block truncate text-[11px] tabular-nums opacity-80">{{ detail }}</span>
    </button>
    <button v-if="unpaid" type="button" class="flex w-full min-w-0 cursor-pointer items-center gap-1 rounded-md px-1.5 py-0.5 text-left text-[11px] font-medium ring-1 ring-inset hover:underline"
      :class="TONE_BADGE[unpaid.status === 'unpaid' ? 'danger' : 'neutral']" :data-duty-unpaid="unpaid.status"
      :title="`${t(`portfolio.agendas.payment_hint.${unpaid.status}`)}\n${formatMoneyWhole(unpaid.amount)}`" @click="emit('open', unpaid.link)">
      <svg class="h-3 w-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
      <span class="truncate tabular-nums">{{ unpaid.status === 'unpaid' ? formatMoneyWhole(unpaid.amount) : t('portfolio.duties.unverified') }}</span>
    </button>
  </div>
</template>
