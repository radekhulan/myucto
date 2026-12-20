<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockApi, type StockCutoffReport } from '@/api/stock'
import { formatMoney } from '@/composables/useFormat'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ date: string }>()
const { t } = useI18n()
const supplier = useSupplierStore()
const report = ref<StockCutoffReport | null>(null)
const loading = ref(false)
const failed = ref(false)

watch([() => props.date, () => supplier.currentSupplier?.id], async ([date, company], _, onCleanup) => {
  report.value = null
  failed.value = false
  loading.value = Boolean(date && company)
  if (!date || !company) return
  let active = true
  onCleanup(() => { active = false })
  try {
    const result = await stockApi.reportCutoff(date)
    if (active) report.value = result
  } catch {
    if (active) failed.value = true
  } finally {
    if (active) loading.value = false
  }
}, { immediate: true })
</script>

<template>
  <section class="space-y-5" data-test="stock-cutoff-report">
    <p v-if="loading" role="status">{{ t('common.loading') }}</p>
    <p v-else-if="failed" role="alert" class="text-danger-700">{{ t('stock.cutoff.error') }}</p>
    <template v-else-if="report">
      <p class="text-sm text-neutral-500">{{ t('stock.cutoff.period', { from: report.starts_on, to: report.as_of }) }}</p>
      <div class="space-y-2">
        <h3 class="font-semibold">{{ t('stock.cutoff.findings') }}</h3>
        <p v-if="!report.exceptions.length" class="text-sm">{{ t('stock.cutoff.no_findings') }}</p>
        <ul v-else class="divide-y border-y text-sm">
          <li v-for="(row, index) in report.exceptions" :key="index" class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2">
            <span class="font-medium">{{ t(`stock.cutoff.${row.kind}`) }}</span>
            <span>{{ row.sku }} · {{ row.name }}</span>
            <span v-if="row.quantity !== null">{{ row.quantity }} {{ row.unit }}</span>
            <RouterLink v-if="row.document_id" :to="{ name: 'stock-document-detail', params: { id: row.document_id } }" class="text-primary-700 underline">
              {{ row.doc_number || `#${row.document_id}` }} · {{ row.doc_date }}
            </RouterLink>
            <RouterLink v-if="row.invoice_id" :to="{ name: 'invoice-detail', params: { id: row.invoice_id } }" class="text-primary-700 underline">
              {{ row.invoice_number || `#${row.invoice_id}` }} · {{ row.invoice_date }}
            </RouterLink>
          </li>
        </ul>
      </div>
      <div class="space-y-2">
        <h3 class="font-semibold">{{ t('stock.cutoff.costs') }}</h3>
        <p v-if="!report.costs.length" class="text-sm">{{ t('stock.cutoff.no_costs') }}</p>
        <ul v-else class="divide-y border-y text-sm">
          <li v-for="(row, index) in report.costs" :key="index" class="flex flex-wrap items-baseline gap-x-3 gap-y-1 py-2">
            <RouterLink :to="{ name: 'stock-document-detail', params: { id: row.document_id } }" class="text-primary-700 underline">
              {{ row.doc_number || `#${row.document_id}` }} · {{ row.doc_date }}
            </RouterLink>
            <span>{{ t(row.reverses_document_id ? 'stock.cutoff.reversal' : `stock.cutoff.${row.doc_type}`) }}</span>
            <span v-if="row.account_code && row.side">{{ t(`stock.analytics.side.${row.side}`) }} {{ row.account_code }} · {{ formatMoney(row.amount) }}</span>
            <span v-else>{{ t('stock.cutoff.no_entry') }}</span>
            <span v-for="(dimension, dimIndex) in row.dimensions" :key="dimIndex" class="text-neutral-600">{{ dimension.type }} · {{ dimension.value }}</span>
          </li>
        </ul>
      </div>
      <p v-if="report.has_more" class="text-sm text-neutral-600">{{ t('stock.cutoff.truncated') }}</p>
    </template>
  </section>
</template>
