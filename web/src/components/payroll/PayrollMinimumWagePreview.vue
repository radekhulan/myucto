<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PayrollMinimumWagePreview } from '@/api/payroll'
import { formatDate, formatMoneyMinor } from '@/composables/useFormat'
import { formatPayrollDuration } from '@/pages/payroll/payrollDuration'
import { uniqueBy } from '@/pages/payroll/payrollFieldFeedback'
const props = defineProps<{ value: PayrollMinimumWagePreview; omitBlockerCodes?: readonly string[] }>()
const { t, te } = useI18n()
function amount(minor: number | null | undefined): string { return minor == null ? t('payroll.worked_hours.unknown') : formatMoneyMinor(minor) }
function exclusionReason(reason: string): string {
  if (reason === 'embedded_agreement_premium') return t('payroll.minimum.excluded_embedded')
  return t(reason === 'source_period_other' ? 'payroll.minimum.excluded_source_period' : 'payroll.minimum.excluded_component')
}
function blockerText(blocker: { code: string, message: string }): string {
  const key = `payroll.minimum.blockers.${blocker.code}`
  return te(key) ? t(key) : blocker.message
}
/** Stejná věta za každý úsek pracovní doby je pro účetní pořád jedna věc k vyřízení. */
const blockerMessages = computed(() => uniqueBy(props.value.blockers
  .filter(blocker => !props.omitBlockerCodes?.includes(blocker.code)).map(blockerText), message => message))
const topUp = computed(() => props.value.complete && props.value.claim.ready ? props.value.claim.payable_minor : null)
</script>

<template>
  <section class="mt-3 space-y-2 rounded-md border border-neutral-200 bg-surface p-3" data-test="minimum-wage-preview">
    <p v-if="topUp === 0" class="font-medium text-neutral-700" data-test="minimum-no-top-up">{{ t('payroll.minimum.no_top_up') }}</p>
    <p v-else-if="topUp !== null" class="font-semibold text-warning-800">{{ t('payroll.minimum.top_up') }} · <span data-test="minimum-top-up">{{ amount(topUp) }}</span></p>
    <p v-else class="font-medium text-warning-800" data-test="minimum-incomplete">{{ t('payroll.minimum.incomplete') }}</p>
    <ul v-if="blockerMessages.length" class="list-disc space-y-1 pl-4 text-warning-700" data-test="minimum-blockers"><li v-for="message in blockerMessages" :key="message">{{ message }}</li></ul>
    <details>
      <summary class="cursor-pointer font-medium text-payroll-700">{{ t('payroll.minimum.calculation_details') }}</summary>
      <div class="mt-2 space-y-2 border-t border-neutral-200 pt-2">
        <p>{{ t(value.assessment_evidence.assessment === 'monthly' ? 'payroll.minimum.monthly' : 'payroll.minimum.hourly') }}</p>
        <dl class="grid gap-3 sm:grid-cols-3">
          <div><dt class="text-neutral-500">{{ t('payroll.minimum.required') }}</dt><dd class="font-medium" data-test="minimum-required">{{ amount(value.complete ? value.assessment_evidence.threshold?.analytical_minor : null) }}</dd></div>
          <div><dt class="text-neutral-500">{{ t('payroll.minimum.eligible') }}</dt><dd class="font-medium" data-test="minimum-eligible">{{ amount(value.complete ? value.assessment_evidence.eligible?.analytical_minor : null) }}</dd></div>
          <div v-if="topUp === null || topUp === 0"><dt class="text-neutral-500">{{ t('payroll.minimum.top_up') }}</dt><dd class="font-medium" data-test="minimum-top-up">{{ amount(topUp) }}</dd></div>
        </dl>
        <p v-if="value.complete && value.claim.duration_units === 0" class="text-neutral-500" data-test="minimum-confirmed-zero">{{ t('payroll.minimum.confirmed_zero') }}</p>
        <div v-if="value.assessment_evidence.excluded.length" class="space-y-1">
          <p class="font-medium">{{ t('payroll.minimum.excluded') }}</p>
          <p v-for="(item, index) in value.assessment_evidence.excluded" :key="index" class="text-neutral-600" data-test="minimum-excluded-item">{{ item.component_code ?? t('payroll.minimum.embedded_amount') }} · {{ amount(item.analytical_minor) }} · {{ exclusionReason(item.reason) }}</p>
        </div>
        <p v-else-if="!value.complete" class="text-neutral-500">{{ t('payroll.minimum.excluded_unknown') }}</p>
        <details v-if="value.assessment_evidence.parts.length" class="border-t border-neutral-200 pt-2">
          <summary class="cursor-pointer font-medium">{{ t('payroll.minimum.parts') }}</summary>
          <p v-for="(part, index) in value.assessment_evidence.parts" :key="index" class="mt-1 text-neutral-600" data-test="minimum-part">{{ formatDate(part.date_from) }} – {{ formatDate(part.date_to) }} · {{ formatPayrollDuration(part.regular_worked_duration_units) }} · {{ t('payroll.minimum.statutory_weekly') }}: {{ part.stated_weekly_minutes === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(part.stated_weekly_minutes * 50) }} · {{ t('payroll.minimum.hourly_rate', { amount: amount(part.minimum_hourly_minor) }) }} · {{ amount(part.analytical_minor) }}</p>
        </details>
        <p v-if="topUp !== null && topUp > 0" class="text-neutral-500">{{ t('payroll.minimum.rounding_hint') }}</p>
      </div>
    </details>
  </section>
</template>
