<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { btnOutlineSm } from '@/components/ui/buttonStyles'

const props = defineProps<{ period: string; environment: 'production' | 'test' }>()
const { t } = useI18n()
const query = computed(() => ({ period: props.period, environment: props.environment }))
</script>

<template>
  <details class="max-w-full" data-test="payroll-outside-filing">
    <summary :class="[btnOutlineSm('neutral'), 'inline-flex list-none']">{{ t('payroll.outside_filing.title') }}</summary>
    <div class="mt-2 flex flex-wrap gap-2 text-sm">
      <RouterLink :to="{ name: 'payroll-submissions-tab', params: { tab: 'jmhz' }, query, hash: '#external-submissions' }" class="text-payroll-700 underline" data-test="payroll-outside-jmhz">{{ t('payroll.outside_filing.jmhz') }}</RouterLink>
      <RouterLink :to="{ name: 'payroll-submissions-tab', params: { tab: 'health' }, query }" class="text-payroll-700 underline" data-test="payroll-outside-health">{{ t('payroll.outside_filing.health') }}</RouterLink>
      <RouterLink :to="{ name: 'payroll-submissions-tab', params: { tab: 'statutory' }, query }" class="text-payroll-700 underline" data-test="payroll-outside-other">{{ t('payroll.outside_filing.other') }}</RouterLink>
      <RouterLink v-if="environment === 'production'" :to="{ name: 'payroll-dashboard', hash: '#payroll-deadlines' }" class="text-payroll-700 underline" data-test="payroll-outside-bulk">{{ t('payroll.outside_filing.bulk') }}</RouterLink>
    </div>
    <p class="mt-2 text-xs text-neutral-600">{{ t('payroll.outside_filing.proof') }}</p>
  </details>
</template>
