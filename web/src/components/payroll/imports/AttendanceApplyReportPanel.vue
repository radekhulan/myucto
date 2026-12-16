<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollImportsApi, type AttendanceApplyReport } from '@/api/payrollImports'
import { apiErrorMessage } from '@/api/errors'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ report: AttendanceApplyReport; batchId: number; period: string }>()
const { t, te } = useI18n()
const errorsOnly = ref(props.report.counts.errors > 0)
const limit = ref(50)
const downloading = ref(false)
const error = ref('')
const visible = computed(() => errorsOnly.value ? props.report.entries.filter(entry => entry.status === 'error') : props.report.entries)
watch([() => props.batchId, errorsOnly], () => { limit.value = 50 })

async function download() {
  downloading.value = true
  error.value = ''
  try {
    await payrollImportsApi.downloadAttendanceReport(props.batchId)
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll_imports.attendance.report.download_failed'))
  } finally {
    downloading.value = false
  }
}

function meaningLabel(meaning: string): string {
  const key = `payroll_imports.meanings.${meaning}`
  return te(key) ? t(key) : meaning
}
</script>

<template>
  <section class="my-3 rounded-lg border border-neutral-200 bg-surface p-3 text-sm" data-testid="attendance-apply-report">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <p class="font-medium text-neutral-900">{{ t('payroll_imports.attendance.report.title') }}</p>
        <p class="text-xs text-neutral-700">{{ t('payroll_imports.attendance.report.counts', report.counts) }}</p>
      </div>
      <button type="button" class="whitespace-nowrap" :class="btnOutlineSm('neutral')" :disabled="downloading" data-testid="attendance-report-download" @click="download">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
        {{ t('payroll_imports.attendance.report.download') }}
      </button>
    </div>
    <p v-if="error" role="alert" class="mt-2 text-xs text-danger-700">{{ error }}</p>
    <template v-if="report.entries.length">
      <label v-if="report.counts.errors > 0" class="mt-2 flex items-center gap-2 text-xs text-neutral-700">
        <input v-model="errorsOnly" type="checkbox" class="rounded border-neutral-300 text-payroll-600">
        {{ t('payroll_imports.attendance.report.only_errors') }}
      </label>
      <ul class="mt-2 max-h-80 divide-y divide-neutral-100 overflow-auto text-xs">
        <li v-for="(entry, index) in visible.slice(0, limit)" :key="index" class="py-2">
          <span class="mr-1 font-medium" :class="entry.status === 'error' ? 'text-danger-700' : 'text-neutral-700'">{{ t(`payroll_imports.attendance.report.status.${entry.status}`) }}</span>
          <span v-if="entry.person" class="mr-1 font-medium text-neutral-900">{{ entry.person }}</span>
          <span v-if="entry.date" class="mr-1 text-neutral-600">{{ entry.date }}</span>
          <span v-if="entry.meaning" class="mr-1 text-neutral-600">{{ meaningLabel(entry.meaning) }}</span>
          <span class="text-neutral-700">{{ entry.message }}</span>
          <span v-if="entry.source" class="mt-0.5 block break-all font-mono text-neutral-600">{{ entry.source }}</span>
          <RouterLink v-if="entry.employment_id && entry.meaning && (entry.code?.startsWith('source_') || entry.code?.startsWith('absence_') || entry.absence_id)"
            :to="{ name: 'payroll-absences', query: { employment: String(entry.employment_id), period } }" :class="[btnOutlineSm('neutral'), 'mt-1 whitespace-nowrap']">
            <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
            {{ t('payroll_imports.attendance.report.open_absences') }}
          </RouterLink>
        </li>
      </ul>
      <button v-if="visible.length > limit" class="mt-2 whitespace-nowrap" type="button" :class="btnOutlineSm('neutral')" @click="limit += 50">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
        {{ t('payroll_imports.attendance.report.more', { count: visible.length - limit }) }}
      </button>
    </template>
  </section>
</template>
