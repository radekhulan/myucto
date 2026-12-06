<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PayrollQuickHoursStatus, PayrollWorkedTime } from '@/api/payroll'
import { formatPayrollDuration } from '@/pages/payroll/payrollDuration'
import { formatMoneyMinor } from '@/composables/useFormat'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

/** `inline` = jedna řádka pro řádek tabulky rychlého vstupu (tlačítko na začátku). */
const props = defineProps<{ value: PayrollWorkedTime; settlementOnly?: boolean; inline?: boolean; compact?: boolean; status?: PayrollQuickHoursStatus | null }>()
defineEmits<{ open: [] }>()
const { t } = useI18n()
const compactHours = computed(() => {
  const { worked_duration_units: worked, manual_summary: summary, import_suggestion: imported, month } = props.value
  if (worked !== null) return worked
  if (month?.work_source === 'manual_summary' && summary?.segments.length) {
    return summary.segments.reduce((sum, segment) => sum + segment.worked_duration_units, 0)
  }
  return imported?.worked_duration_units ?? null
})
</script>

<template>
  <div v-if="compact" class="flex min-w-32 flex-col items-start gap-1" data-test="worked-hours-summary">
    <button type="button" class="inline-flex items-center gap-1.5 whitespace-nowrap rounded px-1 text-sm font-medium text-payroll-700 hover:bg-payroll-50 focus-visible:outline-payroll-600" data-test="worked-hours-open" aria-haspopup="dialog" @click="$emit('open')">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clock" /></svg>
      {{ t(settlementOnly ? 'payroll.hourly_preview.open_settlement' : 'payroll.worked_hours.open') }}
      <span v-if="!settlementOnly && compactHours !== null" class="tabular-nums">{{ formatPayrollDuration(compactHours) }}</span>
    </button>
    <span v-if="status || value.hourly_rate_minor != null" class="px-1 text-xs text-neutral-500">
      <span v-if="value.hourly_rate_minor != null">{{ t('payroll.quick_inputs.hours_view.rate', { amount: formatMoneyMinor(value.hourly_rate_minor) }) }}</span>
      <span v-if="status" :class="status === 'review' || status === 'missing' ? 'text-warning-800' : status === 'approved' ? 'text-success-700' : ''">{{ value.hourly_rate_minor != null ? ' · ' : '' }}{{ t(`payroll.quick_inputs.hours_view.status.${status}`) }}</span>
    </span>
    <span v-else-if="value.month?.status === 'approved' && !value.jmhz_confirmed" class="px-1 text-xs text-warning-800">{{ t('payroll.worked_hours.jmhz_pending') }}</span>
  </div>
  <div v-else :class="inline ? 'flex flex-wrap items-center gap-x-3 gap-y-1 text-xs' : 'mt-2 space-y-1 text-xs'" data-test="worked-hours-summary">
    <button v-if="inline" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="worked-hours-open" @click="$emit('open')">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.table" /></svg>
      {{ t(settlementOnly ? 'payroll.hourly_preview.open_settlement' : 'payroll.worked_hours.open') }}
    </button>
    <template v-if="!settlementOnly">
    <component :is="inline ? 'span' : 'p'" class="font-medium text-neutral-900">
      {{ t('payroll.worked_hours.worked') }}:
      {{ value.worked_duration_units === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(value.worked_duration_units) }}
    </component>
    <component :is="inline ? 'span' : 'p'" class="text-neutral-500">
      {{ t(!value.month?.id ? 'payroll.worked_hours.source_none' : value.month.work_source === 'manual_summary' ? 'payroll.worked_hours.source_manual' : value.month.work_source === 'import_summary' ? 'payroll.worked_hours.source_import' : 'payroll.worked_hours.source_attendance') }} ·
      {{ t(value.month?.status === 'approved' ? 'payroll.worked_hours.approved' : 'payroll.worked_hours.unapproved') }}
      <span v-if="value.month"> · {{ t('payroll.worked_hours.revision', { number: value.month.revision_no }) }}</span>
    </component>
    <component :is="inline ? 'span' : 'p'" v-if="value.month?.status === 'approved' && !value.jmhz_confirmed" class="text-warning-700">{{ t('payroll.worked_hours.jmhz_pending') }}</component>
    </template>
    <button v-if="!inline" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="worked-hours-open" @click="$emit('open')">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.table" /></svg>
      {{ t(settlementOnly ? 'payroll.hourly_preview.open_settlement' : 'payroll.worked_hours.open') }}
    </button>
  </div>
</template>
