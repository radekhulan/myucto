<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { OssThresholdAnnualProgress } from '@/api/reports'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'

const props = withDefaults(defineProps<{
  progress: OssThresholdAnnualProgress
  title?: string
  showAlerts?: boolean
}>(), { showAlerts: true })

const { t, locale } = useI18n()
const heading = computed(() => props.title ?? t('reports.oss.threshold_title', { year: props.progress.year }))
const progressWidth = computed(() => Math.max(0, Math.min(100, props.progress.pct)))
</script>

<template>
  <section class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-4" :aria-label="heading">
    <div class="flex flex-wrap items-baseline justify-between gap-2 mb-2">
      <h2 class="text-sm font-semibold text-neutral-800">{{ heading }}</h2>
      <p class="font-mono text-sm">
        {{ formatMoney(progress.total_eur, 'EUR', 2, locale) }} /
        {{ formatMoney(progress.threshold_eur, 'EUR', 0, locale) }}
      </p>
    </div>
    <div class="h-2 w-full rounded-full bg-neutral-200 overflow-hidden"
      role="progressbar" :aria-label="heading" :aria-valuenow="progressWidth" aria-valuemin="0" aria-valuemax="100">
      <div class="h-full rounded-full transition-all"
        :class="progress.exceeded ? 'bg-danger-500' : progress.near_threshold ? 'bg-warning-500' : 'bg-primary-500'"
        :style="{ width: progressWidth + '%' }" />
    </div>
    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-neutral-500">
      <span>{{ formatNumber(progress.pct, { maximumFractionDigits: 1 }) }} %</span>
      <span v-for="c in progress.by_country" :key="c.country" class="font-mono">
        {{ c.country }} {{ formatMoney(c.amount_eur, 'EUR', 2, locale) }}
      </span>
    </div>
    <div v-if="showAlerts && (progress.exceeded || progress.near_threshold || progress.unconverted_rows || progress.unclassified_rows)"
      class="mt-3 space-y-1 text-sm">
      <p v-if="progress.exceeded" class="font-medium text-danger-700" data-test="oss-threshold-exceeded">
        {{ progress.exceeded_on
          ? t('reports.oss.threshold_exceeded_on', { date: formatDate(progress.exceeded_on) })
          : t('reports.oss.threshold_exceeded') }}
      </p>
      <p v-else-if="progress.near_threshold" class="font-medium text-warning-700" data-test="oss-threshold-near">
        {{ t('reports.oss.threshold_near') }}
      </p>
      <p v-if="progress.unclassified_rows > 0" class="text-warning-700" data-test="oss-threshold-unclassified">
        {{ t('reports.oss.threshold_unclassified', { count: progress.unclassified_rows }) }}
      </p>
      <p v-if="progress.unconverted_rows > 0" class="text-warning-700" data-test="oss-threshold-unconverted">
        {{ t('reports.oss.threshold_unconverted', { count: progress.unconverted_rows }) }}
      </p>
    </div>
  </section>
</template>
