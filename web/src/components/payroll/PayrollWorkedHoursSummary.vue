<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PayrollQuickHoursStatus, PayrollWorkedTime } from '@/api/payroll'
import { formatPayrollDuration } from '@/pages/payroll/payrollDuration'
import { formatMoneyMinor } from '@/composables/useFormat'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

/** `inline` = jedna řádka pro řádek tabulky rychlého vstupu (tlačítko na začátku). */
const props = defineProps<{ value: PayrollWorkedTime; settlementOnly?: boolean; inline?: boolean; compact?: boolean; status?: PayrollQuickHoursStatus | null; readOnly?: boolean }>()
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
const viewOnly = computed(() => props.readOnly || props.status === 'closed'
  || props.status === 'approved' || props.value.month?.status === 'approved')
const actionLabel = computed(() => {
  if (props.settlementOnly) return t('payroll.hourly_preview.open_settlement')
  if (viewOnly.value) return t('payroll.quick_inputs.hours_view.view_hours')
  if (props.status === 'missing' || !props.value.month?.id) return t('payroll.quick_inputs.hours_view.enter_hours')
  if (props.status === 'review') return t('payroll.quick_inputs.hours_view.review_hours')
  return t('payroll.quick_inputs.hours_view.edit_hours')
})

</script>

<template>
  <div v-if="compact" class="flex min-w-32 flex-col items-start gap-1" data-test="worked-hours-summary">
    <button type="button" :class="[btnOutlineSm(viewOnly ? 'neutral' : 'primary'), 'min-h-8']" data-test="worked-hours-open" aria-haspopup="dialog" @click="$emit('open')">
      <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="viewOnly ? ICONS.eye : ICONS.clock" /></svg>
      {{ actionLabel }}
      <svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
    </button>
    <div v-if="!settlementOnly" class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 text-xs text-neutral-600">
      <strong v-if="compactHours !== null" class="font-medium tabular-nums text-neutral-900">{{ formatPayrollDuration(compactHours) }}</strong>
      <span v-if="value.hourly_rate_minor != null">{{ t('payroll.quick_inputs.hours_view.rate', { amount: formatMoneyMinor(value.hourly_rate_minor) }) }}</span>
      <span v-if="status && (status !== 'missing' || viewOnly)" :class="status === 'review' || status === 'missing' ? 'text-warning-800' : status === 'approved' ? 'text-success-700' : ''">{{ t(`payroll.quick_inputs.hours_view.status.${status}`) }}</span>
      <span v-else-if="!status && value.month?.status === 'approved' && !value.jmhz_confirmed" class="text-warning-800">{{ t('payroll.worked_hours.jmhz_pending') }}</span>
    </div>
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
