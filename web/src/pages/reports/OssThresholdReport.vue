<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { apiErrorMessage } from '@/api/errors'
import { reportsApi, type OssThresholdProgress } from '@/api/reports'
import OssThresholdCard from '@/components/reports/OssThresholdCard.vue'
import OssThresholdReview from '@/components/reports/OssThresholdReview.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useSupplierStore } from '@/stores/supplier'
import { appYear } from '@/utils/date'

const { t } = useI18n()
const supplierStore = useSupplierStore()
const filingEnabled = computed(() => supplierStore.currentSupplier?.oss_enabled === true)
const progress = ref<OssThresholdProgress | null>(null)
const loading = ref(true)
const error = ref('')
let requestId = 0

async function loadProgress(clear = false) {
  const id = ++requestId
  loading.value = true
  error.value = ''
  if (clear) progress.value = null
  try {
    const result = await reportsApi.ossThreshold(Number(appYear()))
    if (requestId === id) progress.value = result
  } catch (e) {
    if (requestId === id) error.value = apiErrorMessage(e)
  } finally {
    if (requestId === id) loading.value = false
  }
}

watch(() => supplierStore.currentSupplierId, () => { void loadProgress(true) }, { immediate: true })
let activatedOnce = false
onActivated(() => {
  if (activatedOnce) void loadProgress()
  activatedOnce = true
})
onBeforeUnmount(() => { ++requestId })
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('nav.reports_oss_threshold') }}</h1>
        <p class="mt-0.5 text-sm text-neutral-500">{{ t('reports.oss.threshold_years_intro') }}</p>
      </div>
      <RouterLink v-if="filingEnabled" :to="{ name: 'reports-oss' }" :class="btnOutline('primary')" class="whitespace-nowrap">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
        {{ t('nav.reports_oss') }}
      </RouterLink>
    </div>

    <div v-if="error" role="alert" class="flex flex-wrap items-center gap-3 rounded-md border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-700">
      <span>{{ error }}</span>
      <button type="button" :class="btnOutline('neutral')" @click="loadProgress()">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
        {{ t('common.retry') }}
      </button>
    </div>
    <div v-if="loading && !progress" role="status" class="rounded-lg border border-neutral-200 bg-surface p-8 text-center text-neutral-500">
      {{ t('common.loading') }}…
    </div>

    <template v-if="progress">
      <div v-if="progress.exceeded_in_either_year" role="status"
        class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-800"
        data-test="oss-threshold-legal-effect">
        {{ progress.previous_year.exceeded
          ? t('reports.oss.threshold_previous_effect', { year: progress.year })
          : t('reports.oss.threshold_current_effect') }}
        {{ t('reports.oss.threshold_registration_options') }}
      </div>

      <div class="grid gap-3 md:grid-cols-2" :aria-busy="loading">
        <OssThresholdCard :progress="progress" :title="t('reports.oss.threshold_current_year', { year: progress.year })" />
        <OssThresholdCard :progress="progress.previous_year"
          :title="t('reports.oss.threshold_previous_year', { year: progress.previous_year.year })" />
      </div>
      <p class="text-sm text-neutral-500">{{ t('reports.oss.threshold_note') }}</p>

      <OssThresholdReview :key="supplierStore.currentSupplierId" :current-year="progress.year"
        :previous-year="progress.previous_year.year" @saved="loadProgress()" />
    </template>
  </div>
</template>
