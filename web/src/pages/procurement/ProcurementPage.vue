<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { procurementApi, type ProcurementDocumentFilters, type ProcurementLookups, type ProcurementReportFilters, type ProcurementSettings, type ProcurementStatus } from '@/api/procurement'
import ProcurementBudgets from '@/components/procurement/ProcurementBudgets.vue'
import ProcurementDocuments from '@/components/procurement/ProcurementDocuments.vue'
import ProcurementReport from '@/components/procurement/ProcurementReport.vue'
import ProcurementAlertsLink from '@/components/procurement/ProcurementAlertsLink.vue'
import VendorPicker from '@/components/purchase/VendorPicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import { ICONS, btnFilled, btnOutline, type ActionIcon } from '@/components/ui/buttonStyles'
import { useSupplierStore } from '@/stores/supplier'
import { dimensionLabel, fieldClass, labelClass, procurementStatuses } from './procurementModel'

type Tab = 'orders' | 'contracts' | 'balances' | 'budgets' | 'forecast' | 'alerts'
const tabIcons: Record<Tab, ActionIcon> = { orders: 'box', contracts: 'doc', balances: 'table', budgets: 'coin', forecast: 'calendar', alerts: 'bell' }
const route = useRoute()
const router = useRouter()
const supplier = useSupplierStore()
const { t } = useI18n()
const settings = ref<ProcurementSettings | null>(null)
const lookups = ref<ProcurementLookups | null>(null)
const loading = ref(false)
const failed = ref('')
let generation = 0

function query(key: string) {
  const value = route.query[key]
  return typeof value === 'string' ? value : ''
}
function queryId(key: string): number | undefined {
  const value = Number(query(key))
  return value > 0 && Number.isSafeInteger(value) ? value : undefined
}

const tabs = computed(() => {
  const enabled: Tab[] = ['orders']
  if (settings.value?.contracts_enabled) enabled.push('contracts')
  enabled.push('balances')
  if (settings.value?.budget_enabled) enabled.push('budgets')
  if (settings.value?.forecast_enabled) enabled.push('forecast')
  if (settings.value?.alerts_enabled) enabled.push('alerts')
  return enabled.map(key => ({ key, label: t(`procurement.tabs.${key}`), icon: tabIcons[key] }))
})
const tab = computed<Tab>({
  get: () => tabs.value.find(item => item.key === route.query.tab)?.key ?? 'orders',
  set: (key) => { void router.replace({ query: key === 'orders' ? {} : { tab: key } }) },
})
const isList = computed(() => tab.value === 'orders' || tab.value === 'contracts')
const documentFilters = computed<ProcurementDocumentFilters>(() => {
  const status = query('status') as ProcurementStatus
  return {
    kind: tab.value === 'contracts' ? 'contract' : 'order',
    status: procurementStatuses.includes(status) ? status : undefined,
    q: query('q') || undefined, dimension_id: queryId('dimension_id'), vendor_id: queryId('vendor_id'),
  }
})
const reportFilters = computed<ProcurementReportFilters>(() => ({
  view: tab.value === 'forecast' || tab.value === 'alerts' ? tab.value : 'balances',
  q: query('q') || undefined, dimension_id: queryId('dimension_id'), vendor_id: queryId('vendor_id'),
  requester_id: queryId('requester_id'), from: query('from') || undefined, to: query('to') || undefined,
}))

const q = ref('')
const vendor = ref<number | null>(null)
const requester = ref<number | null>(null)
const dimension = ref<number | null>(null)
const status = ref<ProcurementStatus | ''>('')
const from = ref('')
const to = ref('')
const hasFilters = computed(() => ['q', 'vendor_id', 'requester_id', 'dimension_id', 'status', 'from', 'to'].some(key => query(key)))

watch(() => route.query, () => {
  q.value = query('q')
  vendor.value = queryId('vendor_id') ?? null
  requester.value = queryId('requester_id') ?? null
  dimension.value = queryId('dimension_id') ?? null
  status.value = documentFilters.value.status ?? ''
  from.value = query('from')
  to.value = query('to')
}, { immediate: true })

function submitFilters() {
  void router.replace({ query: {
    tab: tab.value === 'orders' ? undefined : tab.value,
    q: q.value.trim() || undefined, vendor_id: vendor.value || undefined,
    dimension_id: dimension.value || undefined,
    status: isList.value && status.value ? status.value : undefined,
    requester_id: !isList.value && requester.value ? requester.value : undefined,
    from: !isList.value && from.value ? from.value : undefined,
    to: !isList.value && to.value ? to.value : undefined,
  } })
}
function clearFilters() {
  void router.replace({ query: tab.value === 'orders' ? {} : { tab: tab.value } })
}

async function load() {
  const request = ++generation
  loading.value = true
  failed.value = ''
  try {
    const value = await procurementApi.settings()
    if (request !== generation) return
    settings.value = value
    const options = value.enabled ? await procurementApi.lookups() : null
    if (request === generation) lookups.value = options
  } catch (reason) {
    if (request === generation) failed.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) loading.value = false
  }
}

watch(() => supplier.currentSupplierId, () => {
  settings.value = null
  lookups.value = null
  void load()
}, { immediate: true })
onActivated(() => {
  if (!loading.value) void load()
})
</script>

<template>
  <div class="space-y-4">
    <header class="flex flex-wrap items-start justify-between gap-3">
      <h1 class="text-2xl font-semibold">{{ t('procurement.title') }}</h1>
      <div v-if="settings?.enabled && lookups" class="flex flex-wrap items-center gap-2">
        <ProcurementAlertsLink v-if="settings.alerts_enabled && tab !== 'alerts'" />
        <RouterLink v-if="lookups.can_write && isList" :to="{ name: 'procurement-new', query: tab === 'contracts' ? { tab } : {} }" :class="btnFilled('primary')">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
          {{ t(tab === 'contracts' ? 'procurement.editor.new_contract' : 'procurement.editor.new_order') }}
        </RouterLink>
      </div>
    </header>
    <p v-if="loading" role="status" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="failed" boxed variant="failed" :message="failed" @action="load" />
    <EmptyState v-else-if="!settings?.enabled" boxed icon="lock" :title="t('procurement.disabled')" />
    <LocalTabs v-else-if="lookups" v-model="tab" :items="tabs" :label="t('procurement.title')">
      <div class="space-y-4 pt-4">
        <form v-if="tab !== 'budgets'" class="grid items-end gap-3 rounded-lg border border-neutral-200 bg-surface p-3 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="submitFilters">
          <label :class="labelClass">
            {{ t('common.search_label') }}
            <input v-model="q" type="search" :placeholder="t('common.search')" maxlength="100" :class="fieldClass" />
          </label>
          <VendorPicker v-model="vendor" />
          <label :class="labelClass">
            {{ t('procurement.fields.dimensions') }}
            <select v-model="dimension" :class="fieldClass">
              <option :value="null">{{ t('common.all') }}</option>
              <option v-if="dimension && !lookups.dimensions.some(item => item.id === dimension)" :value="dimension">#{{ dimension }}</option>
              <option v-for="item in lookups.dimensions" :key="item.id" :value="item.id">{{ dimensionLabel(lookups.dimensions, item.id) }}</option>
            </select>
          </label>
          <label v-if="isList" :class="labelClass">
            {{ t('procurement.fields.status') }}
            <select v-model="status" :class="fieldClass">
              <option value="">{{ t('common.all') }}</option>
              <option v-for="item in procurementStatuses" :key="item" :value="item">{{ t(`procurement.status.${item}`) }}</option>
            </select>
          </label>
          <template v-else>
            <label :class="labelClass">
              {{ t('procurement.fields.requester') }}
              <select v-model="requester" :class="fieldClass">
                <option :value="null">{{ t('common.all') }}</option>
                <option v-if="requester && !lookups.users.some(item => item.id === requester)" :value="requester">#{{ requester }}</option>
                <option v-for="item in lookups.users" :key="item.id" :value="item.id">{{ item.name }}</option>
              </select>
            </label>
            <label :class="labelClass">
              {{ t(tab === 'forecast' ? 'procurement.report.from' : 'procurement.report.document_from') }}
              <input v-model="from" type="date" :max="to || undefined" :class="fieldClass" />
            </label>
            <label :class="labelClass">
              {{ t(tab === 'forecast' ? 'procurement.report.to' : 'procurement.report.document_to') }}
              <input v-model="to" type="date" :min="from || undefined" :class="fieldClass" />
            </label>
          </template>
          <div class="flex flex-wrap gap-2 sm:col-span-2">
            <button type="submit" :class="btnOutline('primary')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.funnel" /></svg>
              {{ t('common.filter') }}
            </button>
            <button v-if="hasFilters" type="button" :class="btnOutline('neutral')" @click="clearFilters">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('common.filter_clear_all') }}
            </button>
          </div>
        </form>
        <ProcurementDocuments v-if="isList" :key="tab" :filters="documentFilters" />
        <ProcurementBudgets v-else-if="tab === 'budgets'" :lookups="lookups" />
        <ProcurementReport v-else :key="tab" :filters="reportFilters" :dimensions="lookups.dimensions" />
      </div>
    </LocalTabs>
  </div>
</template>
