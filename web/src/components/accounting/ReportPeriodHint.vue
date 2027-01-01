<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AccountingPeriod } from '@/api/accounting'
import { appIsoDate } from '@/utils/date'
import { fiscalPeriodLabel, findAccountingPeriod, lastEndedPeriod, runningPeriod } from '@/utils/accountingPeriod'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

/** Říká, že sestava ukazuje minulý neuzavřený rok (nebo právě začatý), a jedním kliknutím přepne na druhý z nich. */
const props = defineProps<{ periods: readonly AccountingPeriod[]; periodId: number | '' }>()
const emit = defineEmits<{ switch: [periodId: number] }>()
const { t } = useI18n()

const ended = computed(() => {
  const period = lastEndedPeriod(props.periods, appIsoDate())
  return period && (period.status === 'open' || period.status === 'closing') ? period : undefined
})
const running = computed(() => runningPeriod(props.periods, appIsoDate()))
const shown = computed(() => findAccountingPeriod(props.periods, props.periodId))
const other = computed(() => {
  if (!ended.value || !running.value || !shown.value) return undefined
  if (shown.value.id === ended.value.id) return running.value
  return shown.value.id === running.value.id ? ended.value : undefined
})
</script>

<template>
  <div v-if="other && shown" class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-primary-200 bg-primary-50 px-3 py-2 text-sm text-primary-900" role="note" data-test="report-period-hint">
    <span>{{ t(other === running ? 'accounting.period_hint.ended' : 'accounting.period_hint.running', { year: fiscalPeriodLabel(shown.fiscal_year), other: fiscalPeriodLabel(other.fiscal_year) }) }}</span>
    <button type="button" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-test="report-period-switch" @click="emit('switch', other.id)">
      <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.calendar" /></svg>
      {{ t('accounting.period_hint.switch', { year: fiscalPeriodLabel(other.fiscal_year) }) }}
    </button>
  </div>
</template>
