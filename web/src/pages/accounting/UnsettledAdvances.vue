<script setup lang="ts">
import { ref, reactive, computed, watch, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'
import {
  unsettledAdvancesApi,
  type AdvanceSide,
  type AdvanceSort,
  type AdvanceState,
  type UnsettledAdvanceItem,
  type UnsettledAdvancesReport,
} from '@/api/unsettledAdvances'
import type { SortPref } from '@/api/preferences'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import DateInput from '@/components/ui/DateInput.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'

const { t } = useI18n()
const toast = useToast()
const route = useRoute()

const PER_PAGE = 50
const SIDES: AdvanceSide[] = ['issued', 'received']
const SORTS: AdvanceSort[] = ['number', 'partner', 'issue_date', 'due_date', 'paid_on', 'amount', 'paid', 'drawn', 'remaining', 'age']

function today(): string {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

function queryString(key: string): string {
  const v = route.query[key]
  return typeof v === 'string' ? v : ''
}

const initialSort = queryString('sort') as AdvanceSort
const filters = reactive({
  side: (queryString('side') === 'received' ? 'received' : 'issued') as AdvanceSide,
  as_of: /^\d{4}-\d{2}-\d{2}$/.test(queryString('as_of')) ? queryString('as_of') : today(),
  partner_id: Number(queryString('partner_id')) > 0 ? Number(queryString('partner_id')) : null as number | null,
  currency: /^[A-Z]{3}$/.test(queryString('currency')) ? queryString('currency') : '',
  min_age: Number(queryString('min_age')) > 0 ? Number(queryString('min_age')) : null as number | null,
  include_unpaid: queryString('include_unpaid') === '1',
})
const sort = ref<SortPref>({
  key: SORTS.includes(initialSort) ? initialSort : 'issue_date',
  dir: queryString('dir') === 'desc' ? 'desc' : 'asc',
})
const page = ref(1)

const data = ref<UnsettledAdvancesReport | null>(null)
const loading = ref(false)
const exporting = ref<'' | 'csv' | 'xlsx'>('')
const knownCurrencies = ref<string[]>(filters.currency ? [filters.currency] : [])

function currentFilter() {
  return {
    side: filters.side,
    as_of: filters.as_of || undefined,
    partner_id: filters.partner_id,
    currency: filters.currency || undefined,
    min_age: filters.min_age,
    include_unpaid: filters.include_unpaid,
    sort: sort.value.key as AdvanceSort,
    dir: sort.value.dir,
  }
}

let requestSeq = 0
async function load() {
  loading.value = true
  const seq = ++requestSeq
  try {
    const result = await unsettledAdvancesApi.get({ ...currentFilter(), page: page.value, per_page: PER_PAGE })
    if (seq !== requestSeq) return
    data.value = result
    if (!filters.currency) {
      knownCurrencies.value = [...new Set([...knownCurrencies.value, ...result.totals.map(row => row.currency)])].sort()
    }
  } catch (e: any) {
    if (seq !== requestSeq) return
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    if (seq === requestSeq) loading.value = false
  }
}
onMounted(load)

function reload() {
  page.value = 1
  load()
}

watch(() => [filters.side, filters.as_of, filters.partner_id, filters.currency, filters.include_unpaid], reload)

function setSide(side: AdvanceSide) {
  if (filters.side === side) return
  filters.partner_id = null
  filters.side = side
}

function toggleSort(key: string) {
  sort.value = sort.value.key === key
    ? { key, dir: sort.value.dir === 'asc' ? 'desc' : 'asc' }
    : { key, dir: key === 'remaining' || key === 'age' || key === 'amount' ? 'desc' : 'asc' }
  reload()
}

function setPage(next: number) {
  page.value = next
  load()
}

async function exportFile(format: 'csv' | 'xlsx') {
  exporting.value = format
  try {
    await unsettledAdvancesApi.exportFile(currentFilter(), format)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    exporting.value = ''
  }
}

const isIssued = computed(() => filters.side === 'issued')
const items = computed(() => data.value?.items ?? [])
const reconciliation = computed(() => data.value?.reconciliation ?? null)

const STATE_CLASS: Record<AdvanceState, string> = {
  unpaid: 'bg-neutral-100 text-neutral-700',
  paid_without_tax_document: 'bg-warning-50 text-warning-700',
  paid_with_tax_document: 'bg-primary-50 text-primary-700',
  paid: 'bg-primary-50 text-primary-700',
  partially_drawn: 'bg-success-50 text-success-700',
  overdrawn: 'bg-danger-50 text-danger-700',
}

function docRoute(id: number) {
  return { name: isIssued.value ? 'invoice-detail' : 'purchase-invoice-detail', params: { id } }
}

/** Konečné faktury odběratele / dodavatele, ze kterých se záloha čerpá. */
function finalsRoute(item: UnsettledAdvanceItem) {
  if (!item.partner_id) return null
  return isIssued.value
    ? { name: 'invoices', query: { client_id: String(item.partner_id), type: 'invoice', year: 'all' } }
    : { name: 'purchase-invoices', query: { vendor: String(item.partner_id), kind: 'invoice', year: 'all' } }
}

const STATE_HINTS: AdvanceState[] = ['unpaid', 'paid_without_tax_document', 'paid_with_tax_document', 'partially_drawn', 'overdrawn']
</script>

<template>
  <div>
    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('unsettledAdvances.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('unsettledAdvances.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" :class="btnOutline()" :disabled="!!exporting" data-testid="ua-export-csv" @click="exportFile('csv')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          CSV
        </button>
        <button type="button" :class="btnOutline()" :disabled="!!exporting" data-testid="ua-export-xlsx" @click="exportFile('xlsx')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          XLSX
        </button>
      </div>
    </div>

    <nav role="tablist" class="mb-4 flex flex-wrap gap-1 border-b border-neutral-200">
      <button v-for="s in SIDES" :key="s" type="button" role="tab" :aria-selected="filters.side === s"
        :data-testid="`ua-tab-${s}`"
        class="-mb-px inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium transition-colors"
        :class="filters.side === s ? 'border-primary-600 text-primary-600' : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900'"
        @click="setSide(s)">
        {{ t(`unsettledAdvances.tab.${s}`) }}
      </button>
    </nav>

    <div class="flex flex-wrap items-end gap-3 mb-4">
      <label class="flex flex-col gap-1 text-xs text-neutral-600">
        {{ t('unsettledAdvances.filter.as_of') }}
        <DateInput v-model="filters.as_of" required :aria-label="t('unsettledAdvances.filter.as_of')" />
      </label>
      <div class="flex flex-col gap-1 text-xs text-neutral-600 min-w-[16rem]">
        {{ isIssued ? t('unsettledAdvances.filter.customer') : t('unsettledAdvances.filter.vendor') }}
        <ClientSearchSelect :key="filters.side" v-model="filters.partner_id" :role="isIssued ? 'customers' : 'vendors'"
          :placeholder="t('unsettledAdvances.filter.partner_all')" />
      </div>
      <label class="flex flex-col gap-1 text-xs text-neutral-600">
        {{ t('unsettledAdvances.filter.currency') }}
        <select v-model="filters.currency" data-testid="ua-currency"
          class="h-9 px-2 text-sm border border-neutral-300 rounded-md text-neutral-700 bg-surface">
          <option value="">{{ t('unsettledAdvances.filter.currency_all') }}</option>
          <option v-for="c in knownCurrencies" :key="c" :value="c">{{ c }}</option>
        </select>
      </label>
      <label class="flex flex-col gap-1 text-xs text-neutral-600">
        {{ t('unsettledAdvances.filter.min_age') }}
        <input v-model.number="filters.min_age" type="number" min="0" max="36500" data-testid="ua-min-age"
          class="h-9 w-24 px-2 text-sm border border-neutral-300 rounded-md text-neutral-700 bg-surface" @change="reload" />
      </label>
      <label class="flex items-center gap-2 h-9 text-sm text-neutral-700">
        <input v-model="filters.include_unpaid" type="checkbox" data-testid="ua-include-unpaid" class="rounded border-neutral-300" />
        {{ t('unsettledAdvances.filter.include_unpaid') }}
      </label>
    </div>

    <div v-if="reconciliation" data-testid="ua-reconciliation"
      class="mb-4 px-4 py-3 rounded-lg border text-sm"
      :class="reconciliation.matches ? 'border-success-500/30 bg-success-50 text-success-700' : 'border-warning-500/30 bg-warning-50 text-warning-700'">
      <div class="font-medium">
        {{ reconciliation.matches
          ? t('unsettledAdvances.reconciliation.matches', { account: reconciliation.account_code })
          : t('unsettledAdvances.reconciliation.mismatch', { account: reconciliation.account_code }) }}
      </div>
      <div class="mt-1 flex flex-wrap gap-x-6 gap-y-1 text-xs">
        <span>{{ t('unsettledAdvances.reconciliation.balance', { account: reconciliation.account_code }) }}: <b class="font-mono">{{ formatMoney(reconciliation.balance, 'CZK') }}</b></span>
        <span>{{ t('unsettledAdvances.reconciliation.documents') }}: <b class="font-mono">{{ formatMoney(reconciliation.documents_total_czk, 'CZK') }}</b></span>
        <span>{{ t('unsettledAdvances.reconciliation.difference') }}: <b class="font-mono">{{ formatMoney(reconciliation.difference, 'CZK') }}</b></span>
      </div>
      <p class="mt-1 text-xs opacity-80">{{ t('unsettledAdvances.reconciliation.note') }}</p>
      <p v-if="reconciliation.fx_estimate" class="mt-1 text-xs opacity-80">{{ t('unsettledAdvances.reconciliation.fx_estimate') }}</p>
      <p v-if="reconciliation.missing_rate_count > 0" class="mt-1 text-xs">
        {{ t('unsettledAdvances.reconciliation.missing_rate', { count: reconciliation.missing_rate_count }) }}
      </p>
    </div>

    <div v-if="data?.totals.length" class="mb-4 flex flex-wrap gap-2" data-testid="ua-totals">
      <div v-for="row in data.totals" :key="row.currency" class="px-3 py-2 rounded-lg border border-neutral-200 bg-surface text-sm">
        <div class="text-xs text-neutral-500">{{ t('unsettledAdvances.totals.count', { count: row.count, currency: row.currency }) }}</div>
        <div class="font-mono font-semibold">{{ formatMoney(row.remaining, row.currency) }}</div>
        <div class="text-xs text-neutral-500">
          {{ t('unsettledAdvances.totals.paid') }} {{ formatMoney(row.paid, row.currency) }} ·
          {{ t('unsettledAdvances.totals.drawn') }} {{ formatMoney(row.drawn, row.currency) }}
          <template v-if="row.unpaid > 0"> · {{ t('unsettledAdvances.totals.unpaid') }} {{ formatMoney(row.unpaid, row.currency) }}</template>
        </div>
      </div>
    </div>

    <div v-if="loading && !data" class="text-center text-neutral-500 py-8 text-sm">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="data && items.length === 0" boxed accent="success" icon="checkCircle"
      :title="t('unsettledAdvances.empty')" />
    <div v-else-if="data" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto" :class="{ 'opacity-60': loading }">
      <table class="w-full text-sm">
        <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
          <tr>
            <SortableTh :label="t('unsettledAdvances.col.number')" sort-key="number" :sort="sort" @toggle="toggleSort" />
            <SortableTh :label="isIssued ? t('unsettledAdvances.col.customer') : t('unsettledAdvances.col.vendor')" sort-key="partner" :sort="sort" @toggle="toggleSort" />
            <SortableTh :label="t('unsettledAdvances.col.issue_date')" sort-key="issue_date" :sort="sort" @toggle="toggleSort" />
            <SortableTh :label="t('unsettledAdvances.col.due_date')" sort-key="due_date" :sort="sort" @toggle="toggleSort" />
            <SortableTh :label="t('unsettledAdvances.col.amount')" sort-key="amount" :sort="sort" align="right" @toggle="toggleSort" />
            <SortableTh :label="t('unsettledAdvances.col.paid')" sort-key="paid" :sort="sort" align="right" @toggle="toggleSort" />
            <th class="px-3 py-2 text-left font-medium">{{ t('unsettledAdvances.col.tax_documents') }}</th>
            <SortableTh :label="t('unsettledAdvances.col.drawn')" sort-key="drawn" :sort="sort" align="right" @toggle="toggleSort" />
            <SortableTh :label="t('unsettledAdvances.col.remaining')" sort-key="remaining" :sort="sort" align="right" @toggle="toggleSort" />
            <SortableTh :label="t('unsettledAdvances.col.age')" sort-key="age" :sort="sort" align="right" @toggle="toggleSort" />
            <th class="px-3 py-2 text-left font-medium">{{ t('unsettledAdvances.col.state') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="item in items" :key="item.id" class="hover:bg-neutral-50 align-top" data-testid="ua-row">
            <td class="px-3 py-2 whitespace-nowrap">
              <RouterLink :to="docRoute(item.id)" class="font-mono text-primary-600 hover:underline">{{ item.number }}</RouterLink>
              <div v-if="item.payment_vs && item.payment_vs !== item.number" class="text-xs text-neutral-400">
                {{ t('unsettledAdvances.vs') }} {{ item.payment_vs }}
              </div>
            </td>
            <td class="px-3 py-2">
              <div>{{ item.partner_name || '—' }}</div>
              <RouterLink v-if="finalsRoute(item)" :to="finalsRoute(item)!" class="text-xs text-primary-600 hover:underline">
                {{ t('unsettledAdvances.partner_finals') }} →
              </RouterLink>
            </td>
            <td class="px-3 py-2 whitespace-nowrap">{{ formatDate(item.issue_date) }}</td>
            <td class="px-3 py-2 whitespace-nowrap">{{ item.due_date ? formatDate(item.due_date) : '—' }}</td>
            <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ formatMoney(item.amount, item.currency) }}</td>
            <td class="px-3 py-2 text-right font-mono whitespace-nowrap">
              {{ formatMoney(item.paid, item.currency) }}
              <div v-if="item.paid_on" class="text-xs text-neutral-400 font-sans">{{ formatDate(item.paid_on) }}</div>
            </td>
            <td class="px-3 py-2">
              <template v-if="item.tax_documents.length">
                <RouterLink v-for="doc in item.tax_documents" :key="doc.id" :to="docRoute(doc.id)"
                  class="block font-mono text-xs text-primary-600 hover:underline">{{ doc.number }}</RouterLink>
              </template>
              <span v-else class="text-neutral-400">—</span>
            </td>
            <td class="px-3 py-2 text-right font-mono whitespace-nowrap">
              {{ formatMoney(item.drawn, item.currency) }}
              <RouterLink v-for="doc in item.finals" :key="doc.id" :to="docRoute(doc.id)"
                class="block text-xs text-primary-600 hover:underline">{{ doc.number }}</RouterLink>
            </td>
            <td class="px-3 py-2 text-right font-mono whitespace-nowrap font-semibold">
              {{ formatMoney(item.remaining, item.currency) }}
              <div v-if="item.remaining_base !== null && item.remaining_vat !== null" class="text-xs text-neutral-400 font-normal">
                {{ t('unsettledAdvances.base_vat', { base: formatMoney(item.remaining_base, item.currency), vat: formatMoney(item.remaining_vat, item.currency) }) }}
              </div>
            </td>
            <td class="px-3 py-2 text-right whitespace-nowrap">{{ item.age_days }}</td>
            <td class="px-3 py-2">
              <span class="text-xs px-2 py-0.5 rounded whitespace-nowrap" :class="STATE_CLASS[item.state]">
                {{ t(`unsettledAdvances.state.${item.state}`) }}
              </span>
            </td>
          </tr>
        </tbody>
      </table>
      <PaginationBar v-if="data.total > PER_PAGE" embedded :page="page" :per-page="PER_PAGE" :total="data.total" @update:page="setPage" />
    </div>

    <details class="mt-6 text-sm text-neutral-600">
      <summary class="cursor-pointer font-medium">{{ t('unsettledAdvances.help.title') }}</summary>
      <ul class="mt-2 space-y-1 list-disc pl-5">
        <li v-for="state in STATE_HINTS" :key="state">
          <b>{{ t(`unsettledAdvances.state.${state}`) }}:</b> {{ t(`unsettledAdvances.help.${state}`) }}
        </li>
      </ul>
    </details>
  </div>
</template>
