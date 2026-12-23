<script setup lang="ts">
import { onActivated, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { procurementApi, type ProcurementDocumentFilters, type ProcurementSummary } from '@/api/procurement'
import { formatDate, formatMoney } from '@/composables/useFormat'
import EmptyState from '@/components/ui/EmptyState.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { procurementDetail } from '@/pages/procurement/procurementModel'
import ProcurementStatusBadge from './ProcurementStatusBadge.vue'

const props = defineProps<{ filters: ProcurementDocumentFilters }>()
const { t } = useI18n()
const items = ref<ProcurementSummary[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = 25
const loading = ref(false)
const failed = ref(false)
let generation = 0

async function load() {
  const request = ++generation
  loading.value = true
  failed.value = false
  try {
    const result = await procurementApi.documents({ ...props.filters, limit: pageSize, offset: (page.value - 1) * pageSize })
    if (request !== generation) return
    const lastPage = Math.max(1, Math.ceil(result.total / pageSize))
    if (page.value > lastPage) {
      page.value = lastPage
      return
    }
    items.value = result.items
    total.value = result.total
  } catch {
    if (request === generation) failed.value = true
  } finally {
    if (request === generation) loading.value = false
  }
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
  <div class="space-y-2" data-test="procurement-documents">
    <p v-if="loading" role="status" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="failed" boxed variant="failed" @action="load" />
    <EmptyState v-else-if="!items.length" boxed :icon="filters.kind === 'contract' ? 'doc' : 'box'"
      :variant="filters.q || filters.status || filters.vendor_id || filters.dimension_id ? 'filtered' : 'empty'"
      :title="t(`procurement.empty.${filters.kind}`)" />
    <div v-else class="overflow-hidden rounded-lg border border-neutral-200 bg-surface">
      <div class="hidden overflow-x-auto md:block">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-left text-xs font-medium text-neutral-600">
            <tr>
              <th class="px-3 py-2">{{ t('procurement.fields.number') }}</th>
              <th class="px-3 py-2">{{ t('procurement.fields.vendor') }}</th>
              <th class="px-3 py-2">{{ t('procurement.fields.requester') }}</th>
              <th class="px-3 py-2">{{ t('procurement.fields.document_date') }}</th>
              <th class="px-3 py-2">{{ t('procurement.fields.status') }}</th>
              <th class="px-3 py-2 text-right">{{ t('procurement.fields.net') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-200">
            <tr v-for="row in items" :key="row.id" class="hover:bg-neutral-50">
              <td class="px-3 py-2">
                <RouterLink :to="procurementDetail(row.id)" class="font-medium text-primary-700 hover:underline">{{ row.number }}</RouterLink>
                <div class="text-sm text-neutral-700">{{ row.title }}</div>
              </td>
              <td class="px-3 py-2">{{ row.vendor_name || '—' }}</td>
              <td class="px-3 py-2">{{ row.requester_name || '—' }}</td>
              <td class="whitespace-nowrap px-3 py-2">{{ formatDate(row.document_date) }}</td>
              <td class="px-3 py-2">
                <ProcurementStatusBadge :status="row.status" />
                <div v-if="row.kind === 'contract' && row.contract_type" class="mt-1 whitespace-nowrap text-xs text-neutral-600">{{ t(`procurement.contract_type.${row.contract_type}`) }}</div>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-mono">{{ formatMoney(row.total_net, row.currency) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <ul class="divide-y divide-neutral-200 md:hidden">
        <li v-for="row in items" :key="row.id">
          <RouterLink :to="procurementDetail(row.id)" class="block space-y-1 px-3 py-3 hover:bg-neutral-50">
            <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
              <span class="font-medium text-primary-700">{{ row.number }}</span>
              <span class="font-mono">{{ formatMoney(row.total_net, row.currency) }}</span>
            </div>
            <p class="break-words text-sm">{{ row.title }} · {{ row.vendor_name || '—' }}</p>
            <div class="flex flex-wrap items-center gap-2 text-xs text-neutral-600">
              <ProcurementStatusBadge :status="row.status" />
              <span>{{ formatDate(row.document_date) }}</span>
              <span v-if="row.requester_name">{{ row.requester_name }}</span>
              <span v-if="row.kind === 'contract' && row.contract_type">{{ t(`procurement.contract_type.${row.contract_type}`) }}</span>
            </div>
          </RouterLink>
        </li>
      </ul>
      <PaginationBar v-model:page="page" :per-page="pageSize" :total="total" embedded />
    </div>
  </div>
</template>
