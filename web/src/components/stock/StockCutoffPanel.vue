<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockApi, type StockCutoffReport } from '@/api/stock'
import { apiErrorCode } from '@/api/errors'
import { formatMoney } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import StockCutoffEvidencePanel from './StockCutoffEvidencePanel.vue'
import { useSupplierStore } from '@/stores/supplier'
import { btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'
import { downloadApiFile } from '@/utils/downloadFile'

const props = defineProps<{ date: string }>()
const { t, locale } = useI18n()
const supplier = useSupplierStore()
const auth = useAuthStore()
const evidence = ref<{ line?: number; quantity?: string; amount?: string }>()
const report = ref<StockCutoffReport | null>(null)
const loading = ref(false)
const exporting = ref(false)
const error = ref('')
let request = 0

async function load(section?: 'exceptions' | 'costs', direction = 0) {
  const turn = ++request
  const snapshot = report.value
  error.value = ''
  if (!props.date || !supplier.currentSupplier?.id) return
  loading.value = true
  const selection = section && snapshot ? {
    exceptions_page: snapshot.exceptions_page + (section === 'exceptions' ? direction : 0),
    costs_page: snapshot.costs_page + (section === 'costs' ? direction : 0),
    fingerprint: snapshot.fingerprint,
  } : undefined
  try {
    const next = await stockApi.reportCutoff(props.date, selection)
    if (turn === request) report.value = next
  } catch (e) {
    if (turn === request) error.value = apiErrorCode(e) === 'stock_cutoff_changed' ? 'changed' : 'error'
  } finally {
    if (turn === request) loading.value = false
  }
}

watch([() => props.date, () => supplier.currentSupplier?.id], () => {
  report.value = null
  evidence.value = undefined
  loading.value = false
  void load()
}, { immediate: true })

async function exportReport() {
  const snapshot = report.value
  if (!snapshot) return
  const turn = request
  exporting.value = true
  error.value = ''
  try {
    const query = new URLSearchParams({ date: snapshot.as_of, format: 'csv', fingerprint: snapshot.fingerprint, lang: locale.value.startsWith('en') ? 'en' : 'cs' })
    await downloadApiFile('/stock/reports/cutoff?' + query, 'stock-cutoff-' + snapshot.as_of + '.csv')
  } catch (e) {
    if (turn === request) error.value = apiErrorCode(e) === 'stock_cutoff_changed' ? 'changed' : 'export_error'
  } finally {
    exporting.value = false
  }
}

function pages(section: 'exceptions' | 'costs') {
  return Math.max(1, Math.ceil((report.value?.[`${section}_count`] ?? 0) / (report.value?.page_size ?? 200)))
}
</script>

<template>
  <section class="space-y-5" data-test="stock-cutoff-report">
    <p v-if="loading" role="status">{{ t('common.loading') }}</p>
    <div v-if="error" class="flex flex-wrap items-center gap-2">
      <p role="alert" class="text-danger-700">{{ t(`stock.cutoff.${error}`) }}</p>
      <button type="button" :class="btnOutline('neutral')" @click="load()">
        <TabIcon name="cycle" /> {{ t('stock.cutoff.refresh') }}
      </button>
    </div>
    <template v-if="report">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm text-neutral-500">{{ t('stock.cutoff.period', { from: report.starts_on, to: report.as_of }) }}</p>
        <button type="button" :class="btnOutline('neutral')" :disabled="loading || exporting || error === 'changed'" @click="exportReport">
          <TabIcon name="download" /> {{ t('stock.cutoff.export_csv') }}
        </button>
      </div>
      <p class="text-sm text-neutral-600">{{ t('stock.cutoff.evidence_note') }}</p>
      <p class="text-sm text-warning-800">{{ t('stock.cutoff.delivery_review') }}</p>
      <button v-if="!evidence" type="button" :class="btnOutline('neutral')" @click="evidence = {}">
        <TabIcon name="link" /> {{ t('stock.cutoff_evidence.title') }}
      </button>
      <StockCutoffEvidencePanel v-if="evidence" :date="report.as_of" :initial-line="evidence.line"
        :initial-quantity="evidence.quantity" :initial-amount="evidence.amount" :can-write="auth.canWrite('accounting.journal.post')"
        @changed="load()" @close="evidence = undefined" />
      <div class="space-y-2">
        <h3 class="font-semibold">{{ t('stock.cutoff.findings') }} ({{ report.exceptions_count }})</h3>
        <p v-if="!report.exceptions.length" class="text-sm">{{ t('stock.cutoff.no_findings') }}</p>
        <ul v-else class="divide-y border-y text-sm">
          <li v-for="row in report.exceptions" :key="`${row.kind}-${row.stock_line_id}-${row.invoice_line_id}`" class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2">
            <span class="font-medium">{{ t(`stock.cutoff.${row.kind}`) }}</span>
            <span class="text-neutral-600">
              {{ t(row.evidence === 'current_invoice' ? 'stock.cutoff.current_invoice' : 'stock.cutoff.stock_and_journal') }}
            </span>
            <span>{{ row.sku }} · {{ row.name }}</span>
            <span v-if="row.quantity !== null">{{ row.quantity }} {{ row.unit }}</span>
            <span v-if="row.value_to_review && row.currency">
              {{ t('stock.cutoff.value_to_review', { amount: formatMoney(row.value_to_review, row.currency) }) }}
            </span>
            <RouterLink v-if="row.document_id" :to="{ name: 'stock-document-detail', params: { id: row.document_id } }" class="text-primary-700 underline">
              {{ row.doc_number || `#${row.document_id}` }} · {{ row.doc_date }}
              <span v-if="row.stock_line_no"> · {{ t('stock.cutoff.line', { line: row.stock_line_no }) }}</span>
            </RouterLink>
            <RouterLink v-if="row.invoice_id" :to="{ name: 'invoice-detail', params: { id: row.invoice_id } }" class="text-primary-700 underline">
              {{ row.invoice_number || `#${row.invoice_id}` }}<span v-if="row.invoice_date"> · {{ t('stock.cutoff.invoice_date', { date: row.invoice_date }) }}</span>
            </RouterLink>
            <span v-if="row.revenue_date">{{ t('stock.cutoff.revenue_date', { date: row.revenue_date }) }}</span>
            <button v-if="row.stock_line_id && row.quantity && auth.canWrite('accounting.journal.post')" type="button" :class="btnOutline('neutral')"
              @click="evidence = { line: row.stock_line_id, quantity: row.quantity, amount: row.currency === 'CZK' ? row.value_to_review ?? undefined : undefined }">
              <TabIcon name="link" /> {{ t('stock.cutoff_evidence.add') }}
            </button>
          </li>
        </ul>
        <div v-if="pages('exceptions') > 1" class="flex flex-wrap items-center gap-2">
          <button type="button" :class="btnOutline('neutral')" :disabled="loading || report.exceptions_page <= 1 || error === 'changed'" @click="load('exceptions', -1)">
            <TabIcon name="chevronLeft" /> {{ t('stock.cutoff.previous') }}
          </button>
          <span>{{ t('stock.cutoff.page', { page: report.exceptions_page, total: pages('exceptions') }) }}</span>
          <button type="button" :class="btnOutline('neutral')" :disabled="loading || report.exceptions_page >= pages('exceptions') || error === 'changed'" @click="load('exceptions', 1)">
            <TabIcon name="chevronRight" /> {{ t('stock.cutoff.next') }}
          </button>
        </div>
      </div>
      <div class="space-y-2">
        <h3 class="font-semibold">{{ t('stock.cutoff.costs') }} ({{ report.costs_count }})</h3>
        <p v-if="!report.costs.length" class="text-sm">{{ t('stock.cutoff.no_costs') }}</p>
        <p v-else class="text-sm">{{ t('stock.cutoff.cost_total', { amount: formatMoney(report.cost_total) }) }}</p>
        <ul v-if="report.costs.length" class="divide-y border-y text-sm">
          <li v-for="row in report.costs" :key="`${row.document_id}-${row.journal_line_id}`" class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2">
            <RouterLink :to="{ name: 'stock-document-detail', params: { id: row.document_id } }" class="text-primary-700 underline">
              {{ row.doc_number || `#${row.document_id}` }} · {{ row.doc_date }}
            </RouterLink>
            <span>{{ t(`stock.cutoff.${row.cost_kind === 'movement' ? row.doc_type : row.cost_kind}`) }}</span>
            <RouterLink v-if="row.journal_entry_id" :to="{ name: 'accounting-journal', query: { entry_id: row.journal_entry_id } }" class="text-primary-700 underline">
              {{ t('stock.cutoff.entry_date', { date: row.entry_date }) }}
            </RouterLink>
            <span v-if="row.account_code && row.side">{{ t(`stock.analytics.side.${row.side}`) }} {{ row.account_code }} · {{ formatMoney(row.amount) }}</span>
            <span v-else>{{ t('stock.cutoff.no_entry') }}</span>
            <span v-for="(dimension, dimIndex) in row.dimensions" :key="dimIndex" class="text-neutral-600">{{ dimension.type }} · {{ dimension.value }}</span>
            <RouterLink v-if="row.reverses_document_id" :to="{ name: 'stock-document-detail', params: { id: row.reverses_document_id } }"
              class="text-primary-700 underline">{{ t('stock.cutoff.original_movement') }}</RouterLink>
            <RouterLink v-if="row.reverses_entry_id" :to="{ name: 'accounting-journal', query: { entry_id: row.reverses_entry_id } }"
              class="text-primary-700 underline">{{ t('stock.cutoff.original_entry') }}</RouterLink>
            <div v-if="row.related_documents.length" class="flex w-full flex-wrap gap-2">
              <span>{{ t(row.original_line_id ? 'stock.cutoff.original_movement' : 'stock.cutoff.related_movements') }}</span>
              <RouterLink v-for="source in row.related_documents" :key="source.id" :to="{ name: 'stock-document-detail', params: { id: source.id } }"
                class="text-primary-700 underline">{{ source.number || `#${source.id}` }} · {{ source.date }}</RouterLink>
              <span v-if="row.source_count > row.related_documents.length">{{ t('stock.cutoff.source_count', { count: row.source_count }) }}</span>
            </div>
          </li>
        </ul>
        <div v-if="pages('costs') > 1" class="flex flex-wrap items-center gap-2">
          <button type="button" :class="btnOutline('neutral')" :disabled="loading || report.costs_page <= 1 || error === 'changed'" @click="load('costs', -1)">
            <TabIcon name="chevronLeft" /> {{ t('stock.cutoff.previous') }}
          </button>
          <span>{{ t('stock.cutoff.page', { page: report.costs_page, total: pages('costs') }) }}</span>
          <button type="button" :class="btnOutline('neutral')" :disabled="loading || report.costs_page >= pages('costs') || error === 'changed'" @click="load('costs', 1)">
            <TabIcon name="chevronRight" /> {{ t('stock.cutoff.next') }}
          </button>
        </div>
      </div>
      <details class="text-xs text-neutral-600">
        <summary class="cursor-pointer">{{ t('stock.cutoff.fingerprint') }}</summary>
        <code class="break-all">{{ report.fingerprint }}</code>
      </details>
    </template>
  </section>
</template>
