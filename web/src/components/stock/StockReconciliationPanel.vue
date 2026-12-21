<script setup lang="ts">
import { computed, onActivated, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { downloadApiFile } from '@/utils/downloadFile'
import { stockApi, type StockReconciliation } from '@/api/stock'
import { appIsoDate } from '@/utils/date'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import DateInput from '@/components/ui/DateInput.vue'
import StockAllowanceCheck from '@/components/stock/StockAllowanceCheck.vue'
import StockCutoffPanel from '@/components/stock/StockCutoffPanel.vue'
import StockOpeningReviewPanel from '@/components/stock/StockOpeningReviewPanel.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import TabIcon from '@/components/ui/TabIcon.vue'
import StockAcquisitionCasesPanel from '@/components/stock/StockAcquisitionCasesPanel.vue'
import { btnOutline } from '@/components/ui/buttonStyles'

const props = defineProps<{ initialDate?: string; initialSection?: 'sources' | 'cases'; settlements?: boolean; tax?: boolean }>()
const { t } = useI18n()
const auth = useAuthStore()
const date = ref(props.initialDate || appIsoDate())
const section = ref<'summary' | 'sources' | 'cases' | 'opening' | 'cutoff'>('summary')
const selectInitial = () => {
  if (!canSeeCases.value || !props.initialSection || (props.initialSection === 'cases' && !props.settlements)) return
  section.value = props.initialSection
}

const canSeeCases = computed(() => data.value?.method === 'A' && auth.canRead('purchase_invoices'))
const tabs = computed(() => [
  { key: 'summary' as const, label: t('stock.acquisition.summary'), icon: 'clipboardCheck' as const },
  ...(canSeeCases.value ? [{ key: 'sources' as const, label: t('stock.acquisition.sources'), icon: 'list' as const }] : []),
  ...(props.settlements ? [{ key: 'opening' as const, label: t('stock.opening_review.title'), icon: 'calendar' as const }] : []),
  ...(props.settlements && auth.canRead('invoices')
    ? [{ key: 'cutoff' as const, label: t('stock.cutoff.title'), icon: 'calendar' as const }] : []),
  ...(canSeeCases.value && props.settlements === true
    ? [{ key: 'cases' as const, label: t('stock.acquisition.cases'), icon: 'archive' as const }] : []),
])
const data = ref<StockReconciliation>()
const error = ref('')
const busy = ref(false)
let sequence = 0

async function exportReport() {
  const day = data.value?.as_of
  if (!day || busy.value) return
  const request = ++sequence
  error.value = ''
  busy.value = true
  try {
    await downloadApiFile('/stock/reports/accounting?format=csv&date=' + encodeURIComponent(day), 'kontrola-zasob-' + day + '.csv')
  } catch {
    if (request === sequence) error.value = t('stock.perpetual.load_error')
  } finally {
    if (request === sequence) busy.value = false
  }
}

async function load() {
  const request = ++sequence
  error.value = ''
  busy.value = true
  try {
    const report = await stockApi.reconcile(date.value)
    if (request === sequence) data.value = report
  } catch (e: any) {
    if (request === sequence) error.value = e?.response?.data?.error?.message || t('stock.perpetual.load_error')
  } finally {
    if (request === sequence) busy.value = false
  }
}

watch(() => props.settlements, enabled => {
  if (enabled && props.initialSection === 'cases') selectInitial()
  if (!enabled && (section.value === 'cases' || section.value === 'opening' || section.value === 'cutoff')) section.value = 'summary'
})
watch(date, () => { ++sequence; busy.value = false; error.value = ''; data.value = undefined; section.value = 'summary' })
watch(() => props.initialSection, selectInitial)
watch(() => props.initialDate, value => {
  if (value && value !== date.value) {
    date.value = value
    void load().then(selectInitial)
  }
})
onMounted(() => { void load().then(selectInitial) })
onActivated(() => { if (data.value) void load() })
</script>

<template>
  <section class="mb-5 rounded-lg border border-neutral-200 bg-surface p-4" data-test="stock-accounting-check">
    <div class="space-y-3 text-sm">
      <form class="flex flex-wrap items-end gap-3" @submit.prevent="load">
        <label class="grid gap-1">
          {{ t('stock.perpetual.as_of') }}
          <DateInput v-model="date" class="h-10 rounded-md border border-neutral-300 px-3" />
        </label>
        <button type="submit" :disabled="busy || !date" :class="btnOutline('neutral')">
          <TabIcon name="cycle" /> {{ t('stock.perpetual.post') }}
        </button>
      </form>
      <p v-if="busy" role="status">{{ t('common.loading') }}</p>
      <p v-if="error" role="alert" class="text-danger-600">{{ error }}</p>
      <p v-if="data?.method === 'B'">{{ t('stock.perpetual.period_b') }}</p>
      <LocalTabs v-if="data?.method === 'A'" v-model="section" :items="tabs" :label="t('stock.perpetual.check')">
        <StockOpeningReviewPanel v-if="section === 'opening' && settlements" :date="data.as_of" />
        <StockCutoffPanel v-else-if="section === 'cutoff' && settlements && auth.canRead('invoices')" :date="data.as_of" />
        <StockAcquisitionCasesPanel v-else-if="(section === 'sources' || section === 'cases') && canSeeCases"
          :view="section" :date="data.as_of" :settlements="settlements" @changed="load" />
        <div v-else class="space-y-3 pt-3">
        <p role="status" class="font-medium" :class="data.ok ? 'text-success-700' : 'text-danger-600'">
          {{ data.ok ? t('stock.perpetual.ok') : t('stock.perpetual.failed') }}
        </p>
        <div class="overflow-x-auto">
          <table class="block w-full text-right tabular-nums md:table">
            <thead class="hidden bg-neutral-50 text-neutral-600 md:table-header-group">
              <tr>
                <th class="p-2 text-left">{{ t('accounting.closing.stock.col_type') }}</th>
                <th class="p-2">{{ t('stock.perpetual.stock') }}</th>
                <th class="p-2">{{ t('stock.perpetual.book') }}</th>
                <th class="p-2">{{ t('stock.perpetual.difference') }}</th>
              </tr>
            </thead>
            <tbody class="block divide-y divide-neutral-100 md:table-row-group">
              <tr v-for="(row, kind) in data.rows" :key="kind" class="block py-2 md:table-row">
                <td class="block bg-neutral-50 p-2 text-left font-medium md:table-cell md:bg-transparent">
                  {{ row.account }} · {{ t(`stock.perpetual.${kind}`) }}
                  <template v-if="Object.keys(row.accounts).some(code => code !== row.account)">
                    <div v-for="(amount, code) in row.accounts" :key="code" class="text-xs text-neutral-500">{{ code }} · {{ formatMoney(amount) }}</div>
                  </template>
                </td>
                <td class="flex flex-wrap justify-between gap-1 px-2 py-1 md:table-cell"><span class="text-neutral-500 md:hidden">{{ t('stock.perpetual.stock') }}</span>{{ formatMoney(row.stock) }}</td>
                <td class="flex flex-wrap justify-between gap-1 px-2 py-1 md:table-cell"><span class="text-neutral-500 md:hidden">{{ t('stock.perpetual.book') }}</span>{{ formatMoney(row.book) }}</td>
                <td class="flex flex-wrap justify-between gap-1 px-2 py-1 font-medium md:table-cell" :class="row.difference ? 'text-danger-600' : 'text-success-700'">
                  <span class="text-neutral-500 md:hidden">{{ t('stock.perpetual.difference') }}</span>{{ formatMoney(row.difference) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="data.analytics_enabled && data.analytics?.length" class="overflow-x-auto">
          <h3 class="font-medium">{{ t('stock.acquisition.analytics') }}</h3>
          <table class="w-full text-right tabular-nums" data-test="stock-accounting-analytics">
            <thead class="text-neutral-600">
              <tr>
                <th scope="col" class="p-2 text-left">{{ t('accounting.closing.stock.col_type') }}</th>
                <th scope="col" class="p-2">{{ t('stock.perpetual.stock') }}</th>
                <th scope="col" class="p-2">{{ t('stock.perpetual.book') }}</th>
                <th scope="col" class="p-2">{{ t('stock.perpetual.difference') }}</th>
                <th scope="col" class="p-2">{{ t('stock.perpetual.materialized') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="row in data.analytics" :key="`${row.kind}-${row.account}`">
                <th scope="row" class="p-2 text-left font-medium">{{ row.account }} · {{ t(`stock.perpetual.${row.kind}`) }}</th>
                <td class="p-2">{{ formatMoney(row.stock) }}</td>
                <td class="p-2">{{ formatMoney(row.book) }}</td>
                <td class="p-2 font-medium" :class="row.difference ? 'text-danger-600' : 'text-success-700'">{{ formatMoney(row.difference) }}</td>
                <td class="p-2" :class="{ 'text-danger-600 font-medium': row.current_difference }">
                  {{ row.current_stock == null ? t('stock.perpetual.later') : formatMoney(row.current_stock) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-for="(amount, code) in data.pending" :key="code" class="text-danger-600">
          {{ code }} · {{ formatMoney(amount) }} · {{ amount > 0 ? t('stock.perpetual.transit') : t('stock.perpetual.unbilled') }}
        </p>
        <div v-if="data.missing.length">
          <p class="font-medium">{{ t('stock.perpetual.missing') }}</p>
          <RouterLink v-for="doc in data.missing" :key="doc.id" class="mr-3 underline" :to="{ name: 'stock-document-detail', params: { id: doc.id } }">{{ doc.doc_number }}</RouterLink>
        </div>
        <div v-if="data.items.length" class="space-y-2 border-t border-neutral-200 pt-3">
          <p class="font-medium">{{ t('stock.perpetual.items') }}</p>
          <p class="text-neutral-600">{{ t('stock.perpetual.items_hint') }}</p>
          <p v-if="data.ok" class="text-warning-700">{{ t('stock.perpetual.review') }}</p>
          <div v-for="(item, i) in data.items" :key="i" class="flex flex-wrap items-center gap-3 border-b border-neutral-100 pb-1">
            <span>{{ item.code }} · {{ formatDate(item.entry_date) }} · {{ item.document_no }}</span>
            <RouterLink v-if="item.document_id" class="text-primary-700 underline" :to="{ name: 'stock-document-detail', params: { id: item.document_id } }">
              {{ t('stock.perpetual.stock') }} #{{ item.document_id }}
            </RouterLink>
            <RouterLink v-if="item.purchase_invoice_id && auth.canRead('purchase_invoices')" class="text-primary-700 underline"
              :to="{ name: 'purchase-invoice-detail', params: { id: item.purchase_invoice_id } }">
              {{ t('stock.perpetual.invoice') }} #{{ item.purchase_invoice_id }}
            </RouterLink>
            <strong class="ml-auto tabular-nums">{{ formatMoney(Number(item.balance)) }}</strong>
          </div>
          <p v-if="data.has_more">{{ t('stock.perpetual.more') }}</p>
        </div>
        <StockAllowanceCheck v-if="data.allowances" :report="data.allowances" :date="data.as_of" :can-open-register="tax === true" />
        <div v-if="canSeeCases">
          <button type="button" :class="btnOutline('neutral')" :disabled="busy" @click="exportReport">
            <TabIcon name="download" /> {{ t('stock.perpetual.export') }}
          </button>
        </div>
        <RouterLink v-if="auth.canWrite('accounting.journal.post')" class="inline-block text-primary-700 underline" :to="{ name: 'accounting-journal-new' }">{{ t('stock.perpetual.manual') }}</RouterLink>
        </div>
      </LocalTabs>
    </div>
  </section>
</template>
