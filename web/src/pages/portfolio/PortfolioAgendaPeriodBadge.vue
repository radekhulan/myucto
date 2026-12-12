<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AgendaPeriod } from '@/api/portfolioAgendas'
import { formatDate } from '@/composables/useFormat'

const props = defineProps<{ period: AgendaPeriod; showPeriod?: boolean }>()
const { t } = useI18n()
const cadenceLabel = computed(() => {
  const { start, cadence } = props.period
  if (cadence === 'monthly') return ''
  const year = start.slice(0, 4)
  return cadence === 'yearly' ? year : `Q${Math.ceil(Number(start.slice(5, 7)) / 3)} ${year}`
})
const main = computed(() => {
  const period = props.period
  if (period.source_status && (period.completed || !period.manual_status)) return t(`portfolio.agendas.source.${period.source_status}`)
  return period.manual_status ? t(`portfolio.agendas.manual.${period.manual_status}`) : t('portfolio.agendas.pending')
})
const classes = computed(() => {
  if (props.period.completed) return 'bg-success-50 text-success-700 ring-success-200'
  if (props.period.attention === 'overdue') return 'bg-danger-50 text-danger-700 ring-danger-200'
  if (props.period.attention === 'upcoming') return 'bg-warning-50 text-warning-800 ring-warning-200'
  return 'bg-neutral-100 text-neutral-700 ring-neutral-200'
})
</script>

<template>
  <span class="flex min-w-0 flex-col items-start gap-1 text-left" :data-agenda-source="period.source_status" :data-agenda-manual="period.manual_status">
    <span v-if="showPeriod" class="break-words text-xs font-medium text-neutral-700">{{ formatDate(period.start) }} – {{ formatDate(period.end) }}</span>
    <span v-else-if="cadenceLabel" class="text-xs text-neutral-600">{{ cadenceLabel }}</span>
    <span class="max-w-full break-words rounded px-1.5 py-0.5 text-xs font-medium ring-1 ring-inset" :class="classes">{{ main }}</span>
    <span v-if="period.deadline" class="break-words text-xs text-neutral-600">
      {{ formatDate(period.deadline) }}<template v-if="period.attention"> · {{ t(`portfolio.agendas.${period.attention}`) }}</template>
    </span>
  </span>
</template>
