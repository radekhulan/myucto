<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formatPeriodNumeric } from '@/composables/useFormat'
import { addMonthsIso } from '@/utils/date'

const props = defineProps<{
  period: string
  environment?: 'production' | 'test'
  primary?: boolean
}>()

const { t } = useI18n()
const nextPeriod = computed(() => addMonthsIso(`${props.period}-01`, 1).slice(0, 7))
</script>

<template>
  <section class="flex flex-wrap items-start justify-between gap-4 rounded-xl border border-success-500/30 bg-success-50 p-4 text-sm" data-test="payroll-month-rollover">
    <div class="max-w-3xl space-y-1">
      <h2 class="font-semibold text-success-800">{{ t('payroll.month_guide.rollover.title', { period: formatPeriodNumeric(period) }) }}</h2>
      <p class="text-neutral-700">{{ t('payroll.month_guide.rollover.retained') }}</p>
      <p class="text-neutral-700">{{ t('payroll.month_guide.rollover.monthly') }}</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <RouterLink
        :to="{ name: 'payroll-month-guide', query: { period: nextPeriod, ...(environment ? { environment } : {}) } }"
        :class="[primary ? btnFilled('primary') : btnOutline('primary'), 'whitespace-nowrap']"
        data-test="payroll-month-rollover-next"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        {{ t('payroll.month_guide.rollover.next', { period: formatPeriodNumeric(nextPeriod) }) }}
      </RouterLink>
      <RouterLink
        :to="{ name: 'payroll-quick-inputs', query: { period: nextPeriod } }"
        :class="[btnOutline('neutral'), 'whitespace-nowrap']"
        data-test="payroll-month-rollover-inputs"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
        {{ t('payroll.month_guide.rollover.inputs', { period: formatPeriodNumeric(nextPeriod) }) }}
      </RouterLink>
    </div>
  </section>
</template>
