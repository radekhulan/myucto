<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollRunComponentSummaryApi, type PayrollRunComponentSummary } from '@/api/payrollRunComponentSummary'
import { apiErrorMessage } from '@/api/errors'
import { formatMoneyMinor, formatPeriod } from '@/composables/useFormat'
import Modal from '@/components/ui/Modal.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ runId: number; refreshKey: number }>()
const { t } = useI18n()
const open = ref(false)
const report = ref<PayrollRunComponentSummary | null>(null)
const pending = ref(false)
const downloading = ref(false)
const error = ref('')

watch([open, () => props.refreshKey, () => props.runId], async ([visible], _previous, onCleanup) => {
  if (!visible) return
  let current = true
  onCleanup(() => { current = false })
  report.value = null
  error.value = ''
  pending.value = true
  try {
    const response = await payrollRunComponentSummaryApi.load(props.runId)
    if (current) report.value = response
  } catch (failure) {
    if (current) error.value = apiErrorMessage(failure, t('payroll.runs.component_summary.load_failed'))
  } finally {
    if (current) pending.value = false
  }
})

async function download() {
  if (!report.value?.has_result || downloading.value) return
  downloading.value = true
  error.value = ''
  try {
    await payrollRunComponentSummaryApi.download(props.runId, report.value.revision_no)
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.runs.component_summary.download_failed'))
  } finally {
    downloading.value = false
  }
}
</script>

<template>
  <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :data-testid="`payroll-run-${runId}-component-summary`" @click="open = true">
    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.table" /></svg>
    {{ t('payroll.runs.component_summary.title') }}
  </button>
  <Modal v-if="open" :title="t('payroll.runs.component_summary.title')" width-class="max-w-3xl" @close="open = false">
    <p v-if="pending" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="rounded-lg border border-danger-400 bg-danger-50 px-3 py-2 text-sm text-danger-700">{{ error }}</p>
    <template v-if="report">
      <p v-if="!report.has_result" class="text-sm text-neutral-600">{{ t('payroll.runs.component_summary.no_result') }}</p>
      <template v-else>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <p class="text-sm text-neutral-700">{{ t('payroll.runs.component_summary.revision', { period: formatPeriod(report.period_start.slice(0, 7)), revision: report.revision_no }) }}</p>
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="downloading" data-testid="run-component-summary-download" @click="download">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
            {{ t('payroll.runs.component_summary.download') }}
          </button>
        </div>
        <p v-if="report.items.length === 0" class="text-sm text-neutral-600">{{ t('payroll.runs.component_summary.empty') }}</p>
        <div v-else class="max-h-96 overflow-auto rounded-lg border border-neutral-200">
          <table class="min-w-full divide-y divide-neutral-200 text-sm" data-testid="run-component-summary-table">
            <thead class="sticky top-0 bg-surface text-xs font-medium text-neutral-600">
              <tr>
                <th scope="col" class="px-3 py-2 text-left">{{ t('payroll.runs.component_summary.code') }}</th>
                <th scope="col" class="px-3 py-2 text-left">{{ t('payroll.runs.component_summary.name') }}</th>
                <th scope="col" class="px-3 py-2 text-right">{{ t('payroll.runs.component_summary.people') }}</th>
                <th scope="col" class="px-3 py-2 text-right">{{ t('payroll.runs.component_summary.inputs') }}</th>
                <th scope="col" class="px-3 py-2 text-right">{{ t('payroll.runs.component_summary.amount') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="item in report.items" :key="item.code">
                <th scope="row" class="whitespace-nowrap px-3 py-2 text-left font-mono text-xs font-normal text-neutral-700">{{ item.code }}</th>
                <td class="px-3 py-2 font-medium text-neutral-900">{{ item.name }}</td>
                <td class="px-3 py-2 text-right tabular-nums text-neutral-700">{{ item.employee_count }}</td>
                <td class="px-3 py-2 text-right tabular-nums text-neutral-700">{{ item.input_count }}</td>
                <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-neutral-900">{{ formatMoneyMinor(item.amount_minor) }}</td>
              </tr>
            </tbody>
            <tfoot class="bg-neutral-50 font-medium text-neutral-900">
              <tr>
                <th scope="row" colspan="4" class="px-3 py-2 text-left">{{ t('payroll.runs.component_summary.total') }}</th>
                <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ formatMoneyMinor(report.total_minor) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </template>
    </template>
  </Modal>
</template>
