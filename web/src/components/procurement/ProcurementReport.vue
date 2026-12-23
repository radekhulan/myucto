<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { procurementApi, type ProcurementReport, type ProcurementReportAmounts, type ProcurementReportFilters, type ProcurementLookups } from '@/api/procurement'
import { apiErrorMessage } from '@/api/errors'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { dimensionLabel, procurementDetail } from '@/pages/procurement/procurementModel'
import { downloadApiFile } from '@/utils/downloadFile'
import EmptyState from '@/components/ui/EmptyState.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ filters: ProcurementReportFilters; dimensions: ProcurementLookups['dimensions']; embedded?: boolean }>()
const { t, te } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const report = ref<ProcurementReport | null>(null)
const loading = ref(false)
const failed = ref(false)
const exporting = ref(false)
const page = ref(1)
const pageSize = 25
let generation = 0

const columns = computed<(keyof ProcurementReportAmounts)[]>(() =>
  props.filters.view === 'forecast' ? ['forecast_czk'] : ['ordered_czk', 'billed_czk', 'remaining_czk'])

async function load() {
  const request = ++generation
  loading.value = true
  failed.value = false
  try {
    const result = await procurementApi.report({ ...props.filters, limit: pageSize, offset: (page.value - 1) * pageSize })
    if (request !== generation) return
    const lastPage = Math.max(1, Math.ceil(result.total / pageSize))
    if (page.value > lastPage) {
      page.value = lastPage
      return
    }
    report.value = result
  } catch {
    if (request === generation) failed.value = true
  } finally {
    if (request === generation) loading.value = false
  }
}

async function exportCsv() {
  if (exporting.value) return
  const filter = props.filters
  const params = new URLSearchParams({ view: filter.view, format: 'csv' })
  for (const [key, value] of Object.entries(filter)) {
    if (value !== undefined && key !== 'limit' && key !== 'offset') params.set(key, String(value))
  }
  exporting.value = true
  try {
    await downloadApiFile(`/procurement/report?${params}`, `procurement-${filter.view}.csv`)
  } catch (reason) {
    toast.error(apiErrorMessage(reason, t('errors.generic')))
  } finally {
    exporting.value = false
  }
}

function alertLabel(code: string) {
  const key = `procurement.alert.${code}`
  return t(te(key) ? key : 'procurement.alert.other')
}

watch(() => props.filters, () => {
  if (page.value === 1) void load()
  else page.value = 1
}, { immediate: true })
watch(page, load)
onActivated(() => {
  if (!loading.value) void load()
})
</script>

<template>
  <div class="space-y-3" data-test="procurement-report">
    <div v-if="!embedded" class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-sm text-neutral-600">{{ t(`procurement.report.help_${filters.view}`) }}</p>
      <button v-if="report?.items.length && !failed && !loading" type="button" :class="btnOutline('neutral')" :disabled="exporting" @click="exportCsv">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
        {{ t('procurement.report.export') }}
      </button>
    </div>
    <p v-if="loading" role="status" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="failed" boxed variant="failed" @action="load" />
    <EmptyState v-else-if="!report?.items.length" boxed :icon="filters.view === 'alerts' ? 'checkCircle' : 'table'" :title="t(`procurement.empty.${filters.view}`)" />
    <template v-else>
      <dl v-if="filters.view !== 'alerts'" class="grid gap-2 sm:grid-cols-3">
        <div v-for="key in columns" :key="key" class="rounded-md border border-neutral-200 bg-surface px-3 py-2">
          <dt class="text-xs font-medium text-neutral-600">{{ t(`procurement.report.${key}`) }}</dt>
          <dd class="font-mono text-lg font-semibold">{{ formatMoney(report.totals[key]) }}</dd>
        </div>
        <div v-if="filters.view === 'forecast' && report.totals.forecast_unscheduled_czk != null" class="rounded-md border border-neutral-200 bg-surface px-3 py-2">
          <dt class="text-xs font-medium text-neutral-600">{{ t('procurement.report.forecast_unscheduled_czk') }}</dt>
          <dd class="font-mono text-lg font-semibold">{{ formatMoney(report.totals.forecast_unscheduled_czk) }}</dd>
        </div>
      </dl>
      <div class="overflow-hidden rounded-lg border border-neutral-200 bg-surface">
        <div class="hidden overflow-x-auto md:block">
          <table class="w-full text-sm">
            <thead class="bg-neutral-50 text-left text-xs text-neutral-600">
              <tr>
                <th class="px-3 py-2">{{ t('procurement.fields.description') }}</th>
                <th v-if="filters.view === 'alerts'" class="px-3 py-2">{{ t('procurement.tabs.alerts') }}</th>
                <th class="px-3 py-2">{{ t('procurement.fields.due_date') }}</th>
                <th v-for="key in columns" :key="key" class="px-3 py-2 text-right">{{ t(`procurement.report.${key}`) }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200">
              <tr v-for="row in report.items" :key="`${row.document_id}-${row.line_id}`" class="hover:bg-neutral-50">
                <td class="px-3 py-2">
                  <RouterLink :to="procurementDetail(row.document_id, row.line_id)" class="font-medium text-primary-700 hover:underline">
                    {{ row.number }} · {{ row.description || row.title }}
                  </RouterLink>
                  <div class="text-xs text-neutral-600">
                    {{ [row.vendor_name, row.requester_name, ...(row.dimension_ids ?? []).map(id => dimensionLabel(dimensions, id))].filter(Boolean).join(' · ') }}
                  </div>
                  <p v-if="row.exchange_rate != null && row.currency !== 'CZK'" class="text-xs text-neutral-600">
                    {{ t('procurement.report.exchange_rate', { rate: formatNumber(Number(row.exchange_rate), { maximumFractionDigits: 8 }), currency: row.currency }) }}
                  </p>
                  <div v-if="row.invoices?.length" class="mt-1 flex flex-wrap gap-1">
                    <component :is="auth.canRead('purchase_invoices') ? RouterLink : 'span'" v-for="invoice in row.invoices" :key="invoice.id"
                      :to="{ name: 'purchase-invoice-detail', params: { id: invoice.id } }" class="rounded bg-neutral-100 px-1.5 py-0.5 text-xs text-primary-700 hover:underline">
                      {{ invoice.number || '#' + invoice.id }}
                    </component>
                  </div>
                </td>
                <td v-if="filters.view === 'alerts'" class="px-3 py-2 text-warning-800">{{ row.alert ? alertLabel(row.alert) : '—' }}</td>
                <td class="whitespace-nowrap px-3 py-2">{{ row.due_date ? formatDate(row.due_date) : t('procurement.no_date') }}</td>
                <td v-for="key in columns" :key="key" class="whitespace-nowrap px-3 py-2 text-right font-mono">{{ formatMoney(row[key]) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <ul class="divide-y divide-neutral-200 md:hidden">
          <li v-for="row in report.items" :key="`${row.document_id}-${row.line_id}`" class="space-y-2 p-3 text-sm">
            <RouterLink :to="procurementDetail(row.document_id, row.line_id)" class="font-medium text-primary-700 hover:underline">
              {{ row.number }} · {{ row.description || row.title }}
            </RouterLink>
            <p class="text-xs text-neutral-600">
              {{ [row.vendor_name, row.requester_name, ...(row.dimension_ids ?? []).map(id => dimensionLabel(dimensions, id))].filter(Boolean).join(' · ') }}
            </p>
            <p v-if="row.exchange_rate != null && row.currency !== 'CZK'" class="text-xs text-neutral-600">
              {{ t('procurement.report.exchange_rate', { rate: formatNumber(Number(row.exchange_rate), { maximumFractionDigits: 8 }), currency: row.currency }) }}
            </p>
            <p v-if="row.alert && filters.view === 'alerts'" class="text-warning-800">{{ alertLabel(row.alert) }}</p>
            <p>{{ row.due_date ? formatDate(row.due_date) : t('procurement.no_date') }}</p>
            <dl class="flex flex-wrap gap-x-3 gap-y-1">
              <div v-for="key in columns" :key="key">
                <dt class="text-xs text-neutral-600">{{ t(`procurement.report.${key}`) }}</dt>
                <dd class="font-mono">{{ formatMoney(row[key]) }}</dd>
              </div>
            </dl>
            <div v-if="row.invoices?.length" class="mt-1 flex flex-wrap gap-1">
              <RouterLink v-for="invoice in row.invoices" :key="invoice.id" :to="{ name: 'purchase-invoice-detail', params: { id: invoice.id } }"
                class="rounded bg-neutral-100 px-1.5 py-0.5 text-xs text-primary-700 hover:underline">{{ invoice.number || '#' + invoice.id }}</RouterLink>
            </div>
          </li>
        </ul>
        <PaginationBar v-model:page="page" :per-page="pageSize" :total="report.total" embedded />
      </div>
    </template>
  </div>
</template>
