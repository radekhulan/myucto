<script setup lang="ts">
import DocumentCloneMenu from '@/components/documents/DocumentCloneMenu.vue'
import { useDocumentListFilters, type FetchDocumentListInsights } from '@/composables/useDocumentListFilters'
import DocumentListFilterPanel from '@/components/document-list/DocumentListFilterPanel.vue'
import DocumentListFilterActions from '@/components/document-list/DocumentListFilterActions.vue'
import DocumentListFilterFooter from '@/components/document-list/DocumentListFilterFooter.vue'
import DocumentListColumnFilter from '@/components/document-list/DocumentListColumnFilter.vue'
import DocumentListCellFilter from '@/components/document-list/DocumentListCellFilter.vue'
import { useSavedFilters } from '@/composables/useSavedFilters'
import SavedFiltersMenu from '@/components/ui/SavedFiltersMenu.vue'
import DocumentWorkView from '@/components/documents/DocumentWorkView.vue'
import DocumentWorkMenu from '@/components/documents/DocumentWorkMenu.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { useDocumentWorkColumns } from '@/composables/useDocumentWorkColumns'
import type { DocumentWorkRow } from '@/components/documents/documentWorkRows'
import { computed, onActivated, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import {
  internalDocumentsApi, internalDocumentSchedulesApi, INTERNAL_DOCUMENT_KINDS,
  type InternalDocument, type InternalDocumentFilters, type InternalDocumentKind, type InternalDocumentStatus,
} from '@/api/internalDocuments'
import type { Client } from '@/api/clients'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { downloadApiFile } from '@/utils/downloadFile'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import DateInput from '@/components/ui/DateInput.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'
import type { SortPref } from '@/api/preferences'
import { useFillViewportHeight } from '@/composables/useFillViewportHeight'
import { useScrollLoadMore } from '@/composables/useScrollLoadMore'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'
import InternalDocumentSchedules from '@/components/accounting/InternalDocumentSchedules.vue'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const companyFilterOpen = ref(false)
const documentFilters = useDocumentListFilters('internal')
const summaryOpen = ref(false)
const summarySelection = ref<number[]>([])
const fetchDocumentInsights: FetchDocumentListInsights = options => internalDocumentsApi.list({ ...filters.value, page: 1, per_page: 1, ...options }).then(result => result.insights)
const documentInsightContext = computed(() => JSON.stringify(filters.value))

// Záložky: doklady, plány opakování a návrhy opakování z deníku (odkaz z měsíční kontroly).
type Tab = 'documents' | 'recurring' | 'offers'
const TABS: Tab[] = ['documents', 'recurring', 'offers']
const tab = computed<Tab>(() => TABS.includes(route.query.tab as Tab) ? route.query.tab as Tab : 'documents')
const offerCount = ref<number | null>(null)
function selectTab(next: Tab) {
  void router.replace({ query: { ...route.query, tab: next === 'documents' ? undefined : next, work_view: undefined, work_document: undefined } })
}
async function loadOfferCount() {
  try {
    offerCount.value = (await internalDocumentSchedulesApi.candidates()).length
  } catch {
    offerCount.value = null
  }
}
const toast = useToast()
const loading = ref(false)
const loadingMore = ref(false)
const exporting = ref(false)
const listBox = ref<HTMLElement | null>(null)
const loadMoreTarget = ref<HTMLElement | null>(null)
useFillViewportHeight(listBox)
const sort = ref<SortPref | null>(null)
const items = ref<InternalDocument[]>([])
const total = ref(0)
const postedAmount = ref(0)
const page = ref(1)
const perPage = ref(50)
const removingId = ref<number | null>(null)
const status = ref<'' | InternalDocumentStatus>('')
const kind = ref<'' | InternalDocumentKind>('')
const partnerId = ref<number | null>(null)
const partnerLabel = ref('')
const search = ref('')
const searchPending = ref(false)
const dateFrom = ref('')
const dateTo = ref('')
let searchTimer: ReturnType<typeof setTimeout> | null = null
let loadRequest = 0

const canWrite = computed(() => auth.canWrite('accounting.journal.write'))
const pages = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)))
const canLoadMore = computed(() => !loading.value && !loadingMore.value && !searchPending.value && page.value < pages.value)
useScrollLoadMore(loadMoreTarget, () => canLoadMore.value, () => load(true))

const filters = computed<InternalDocumentFilters>(() => ({
  ...documentFilters.queryParams(),
  ...(status.value ? { status: status.value } : { status: 'all' as const }),
  ...(kind.value ? { kind: kind.value } : {}),
  ...(partnerId.value ? { partner_id: partnerId.value } : {}),
  ...(search.value.trim() ? { q: search.value.trim() } : {}),
  ...(dateFrom.value ? { from: dateFrom.value } : {}),
  ...(dateTo.value ? { to: dateTo.value } : {}),
  ...(sort.value ? { sort_by: sort.value.key, sort_dir: sort.value.dir } : {}),
}))

const saved = useSavedFilters('internal_documents', {
  getQuery: () => ({ ...Object.fromEntries(Object.entries(filters.value).filter(([key, value]) => value && key !== 'status' && !key.startsWith('global_')).map(([key, value]) => [key, String(value)])),
    ...(status.value ? { status: status.value } : {}) }),
  applyQuery: query => {
    status.value = query.status === 'draft' || query.status === 'posted' || query.status === 'reversed' ? query.status : ''
    kind.value = INTERNAL_DOCUMENT_KINDS.find(candidate => candidate === query.kind) ?? ''
    partnerId.value = Number(query.partner_id) || null
    partnerLabel.value = ''
    search.value = query.q ?? ''; dateFrom.value = query.from ?? ''; dateTo.value = query.to ?? ''
    sort.value = query.sort_by && ['asc', 'desc'].includes(query.sort_dir ?? '') ? { key: query.sort_by, dir: query.sort_dir as SortPref['dir'] } : null
    documentFilters.setFromQuery(query.advanced_filter)
  },
})

const actions = computed<ActionItem[]>(() => [
  { key: 'new', label: t('internal_documents.new'), icon: 'plus', tier: 'primary', variant: 'primary',
    show: workTable.value && canWrite.value, to: { name: 'accounting-internal-document-new' } },
  { key: 'export', label: t('internal_documents.export_csv'), icon: 'download', tier: 'secondary', variant: 'neutral',
    disabled: exporting.value || total.value === 0, run: () => void exportCsv() },
  { key: 'renumber', label: t('common.renumber_by_date'), icon: 'cycle', tier: 'overflow', variant: 'warning',
    show: canWrite.value && !auth.isClientRole, to: { path: '/purchase-invoices/renumber', query: { agenda: 'internal' } } },
])

function toggleSort(key: string) {
  sort.value = sort.value?.key !== key ? { key, dir: 'desc' }
    : sort.value.dir === 'desc' ? { key, dir: 'asc' } : null
}

function onListScroll(event: Event) {
  const el = event.currentTarget as HTMLElement
  if (canLoadMore.value && el.scrollHeight - el.scrollTop - el.clientHeight < 240) void load(true)
}

function badgeClass(doc: InternalDocument): string {
  if (doc.status === 'posted') return 'bg-success-50 text-success-700'
  if (doc.status === 'reversed') return 'bg-neutral-100 text-neutral-500'
  return 'bg-warning-50 text-warning-700'
}

function onPartnerSelected(client: Client | null) {
  partnerLabel.value = client?.company_name || ''
}

async function load(append = false) {
  if (append && !canLoadMore.value) return
  const request = ++loadRequest
  if (append) loadingMore.value = true
  else {
    loading.value = true
    loadingMore.value = false
  }
  const nextPage = append ? page.value + 1 : 1
  try {
    const result = await internalDocumentsApi.list({ ...filters.value, page: nextPage })
    if (request !== loadRequest) return
    items.value = append ? [...items.value, ...result.items] : result.items
    page.value = nextPage
    total.value = result.total
    perPage.value = result.per_page || 50
    postedAmount.value = result.totals?.posted_amount ?? 0
  } catch (error: any) {
    if (request !== loadRequest) return
    if (!append) {
      items.value = []
      total.value = 0
    }
    toast.error(error?.response?.data?.error?.message || t('common.error'))
  } finally {
    if (request === loadRequest) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

async function exportCsv() {
  if (exporting.value) return
  exporting.value = true
  try {
    await downloadApiFile(internalDocumentsApi.exportPath(filters.value), 'interni-doklady.csv')
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('common.error'))
  } finally {
    exporting.value = false
  }
}

async function removeDraft(doc: InternalDocument) {
  if (doc.status !== 'draft' || !canWrite.value || removingId.value !== null
    || !window.confirm(t('internal_documents.confirm_delete'))) return
  removingId.value = doc.id
  try {
    await internalDocumentsApi.remove(doc.id)
    toast.success(t('common.deleted'))
    await load()
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('common.error'))
  } finally {
    removingId.value = null
  }
}

watch([status, kind, partnerId, dateFrom, dateTo, sort, documentFilters.requestKey], () => { summarySelection.value = []; void load() })
watch(search, () => {
  summarySelection.value = []
  loadRequest++
  loadingMore.value = false
  searchPending.value = true
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { searchPending.value = false; void load() }, 300)
})
onBeforeUnmount(() => { loadRequest++; if (searchTimer) clearTimeout(searchTimer) })
onMounted(() => { void load(); void loadOfferCount() })
// V KeepAlive se seznam po návratu z detailu (zaúčtování, storno) načte znovu.
let mounted = false
onActivated(() => { if (mounted) void load(); mounted = true })
async function refreshWorkRows() {
  const request = ++loadRequest
  const loadedPages = page.value
  try {
    const results = await Promise.all(Array.from({ length: loadedPages }, (_, index) =>
      internalDocumentsApi.list({ ...filters.value, page: index + 1 })))
    if (request !== loadRequest || !results[0]) return
    items.value = results.flatMap(result => result.items)
    total.value = results[0].total
    postedAmount.value = results[0].totals?.posted_amount ?? 0
  } catch {
    // Po uložení zůstane poslední známý obsah seznamu.
  } finally {
    if (request === loadRequest) { loading.value = false; loadingMore.value = false }
  }
}

const workTable = ref(true)
const workView = ref<InstanceType<typeof DocumentWorkView>>()
const WORK_COLUMNS: ColumnDef[] = [
  { key: 'document_no', labelKey: 'internal_documents.document_no', required: true },
  { key: 'document_date', labelKey: 'internal_documents.document_date' },
  { key: 'title', labelKey: 'internal_documents.item' },
  { key: 'kind', labelKey: 'internal_documents.kind_label', defaultHidden: true },
  { key: 'partner', labelKey: 'internal_documents.partner' },
  { key: 'amount', labelKey: 'internal_documents.amount' },
  { key: 'status', labelKey: 'internal_documents.status_label' },
]
const workColumns = useDocumentWorkColumns('internal-documents', useTablePrefs('internal_documents', WORK_COLUMNS),
  ['document_no', 'document_date', 'title', 'amount'], 'title')
function workCell(doc: InternalDocument, key: string): string {
  switch (key) {
    case 'document_no': return doc.document_no || t('internal_documents.no_number')
    case 'document_date': return formatDate(doc.document_date)
    case 'title': return doc.title
    case 'kind': return t(`internal_documents.kind.${doc.kind}`)
    case 'partner': return doc.partner_name || ''
    case 'amount': return formatMoney(doc.amount)
    case 'status': return t(`internal_documents.status.${doc.status}`)
    default: return ''
  }
}
const workRows = computed<DocumentWorkRow[]>(() => items.value.map(doc => ({
  id: doc.id,
  cell: key => workCell(doc, key),
  to: { name: doc.status === 'draft' && canWrite.value ? 'accounting-internal-document-edit' : 'accounting-internal-document-detail', params: { id: doc.id } },
})))
</script>

<template>
  <div>
    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('internal_documents.title') }}</h1>
        <p class="mt-0.5 text-sm text-neutral-500">{{ t('internal_documents.subtitle') }}</p>
      </div>
      <ActionBar :actions="actions" />
    </div>

    <nav class="mb-4 flex flex-wrap gap-1 border-b border-neutral-200" role="tablist" :aria-label="t('internal_documents.schedules.tabs_label')">
      <button v-for="key in TABS" :key="key" type="button" role="tab" :aria-selected="tab === key" :data-test="`tab-${key}`"
        class="-mb-px inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium transition-colors"
        :class="tab === key ? 'border-primary-600 text-primary-600' : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900'"
        @click="selectTab(key)">
        {{ t(`internal_documents.schedules.tab_${key}`) }}
        <span v-if="key === 'offers' && offerCount" class="rounded-full bg-primary-50 px-1.5 text-xs font-semibold text-primary-700">{{ offerCount }}</span>
      </button>
    </nav>

    <InternalDocumentSchedules v-if="tab !== 'documents'" :view="tab" @offers="offerCount = $event" @generated="load()" />

    <template v-else>
    <div class="relative mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-neutral-200 bg-surface p-3">
      <label class="min-w-36 flex-1 text-xs font-medium text-neutral-500">
        {{ t('internal_documents.status_label') }}
        <select v-model="status" data-test="filter-status" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-800">
          <option value="">{{ t('common.all') }}</option>
          <option value="draft">{{ t('internal_documents.status.draft') }}</option>
          <option value="posted">{{ t('internal_documents.status.posted') }}</option>
          <option value="reversed">{{ t('internal_documents.status.reversed') }}</option>
        </select>
      </label>
      <label class="min-w-36 flex-1 text-xs font-medium text-neutral-500">
        {{ t('internal_documents.kind_label') }}
        <select v-model="kind" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-800">
          <option value="">{{ t('common.all') }}</option>
          <option v-for="k in INTERNAL_DOCUMENT_KINDS" :key="k" :value="k">{{ t(`internal_documents.kind.${k}`) }}</option>
        </select>
      </label>
      <div class="min-w-52 flex-1 text-xs font-medium text-neutral-500">
        <span>{{ t('internal_documents.partner') }}</span>
        <ClientSearchSelect v-model="partnerId" :selected-label="partnerLabel" class="mt-1 block" @selected="onPartnerSelected" />
      </div>
      <label class="min-w-52 flex-1 text-xs font-medium text-neutral-500">
        {{ t('internal_documents.search') }}
        <input v-model="search" type="search" data-test="filter-search" :placeholder="t('internal_documents.search_placeholder')"
          class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-800" />
      </label>
      <label class="min-w-36 flex-1 text-xs font-medium text-neutral-500">
        {{ t('internal_documents.date_from') }}
        <DateInput v-model="dateFrom" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" />
      </label>
      <label class="min-w-36 flex-1 text-xs font-medium text-neutral-500">
        {{ t('internal_documents.date_to') }}
        <DateInput v-model="dateTo" class="mt-1 block h-9 w-full rounded-md border border-neutral-300 px-2 text-sm" />
      </label>
      <div class="flex w-full min-w-0 flex-wrap items-center justify-end gap-2">
        <DocumentListFilterActions :controller="documentFilters" v-model:company-open="companyFilterOpen" />
        <SavedFiltersMenu :ctrl="saved" compact-mobile />
        <DocumentWorkMenu page="internal-documents" :work-columns="workColumns" :current-mode="workView?.mode" @change="workView?.changeMode($event)" />
      </div>
      <DocumentListFilterPanel :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
        :show-actions="false" v-model:company-open="companyFilterOpen" />
    </div>
    <DocumentWorkView ref="workView" page="internal-documents" :columns="workColumns" :loading="loading" :get-rows="() => workRows"
      :route-names="['accounting-internal-document-new', 'accounting-internal-document-edit', 'accounting-internal-document-detail']"
      :new-to="canWrite ? { name: 'accounting-internal-document-new' } : undefined"
      :next-page="page < pages ? () => load(true) : undefined" @saved="refreshWorkRows" @table-mode="workTable = $event" />
    <div v-show="workTable" class="contents">
    <div v-if="loading" class="py-12 text-center text-sm text-neutral-500">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="items.length === 0" dense accent="primary" icon="doc" :title="t('internal_documents.empty')"
      :message="t('internal_documents.empty_hint')" />
    <template v-else>
      <div ref="listBox" class="hidden overflow-auto scrollbar-slim rounded-lg border border-neutral-200 bg-surface lg:block" @scroll.passive="onListScroll">
        <table class="w-full text-sm table-sticky-first">
          <thead class="sticky top-0 z-20 bg-neutral-50 text-xs text-neutral-500 shadow-sm">
            <tr>
              <th v-if="summaryOpen" scope="col" class="w-8 px-3 py-2"><span class="sr-only">{{ t('document_list_filter.summary_scope.selected') }}</span></th>
              <SortableTh :label="t('internal_documents.document_no')" sort-key="document_no" :sort="sort" @toggle="toggleSort" >
                <template #trailing><DocumentListColumnFilter :controller="documentFilters" field="number" /></template>
              </SortableTh>
              <SortableTh :label="t('internal_documents.document_date')" sort-key="document_date" :sort="sort" @toggle="toggleSort" >
                <template #trailing><DocumentListColumnFilter :controller="documentFilters" field="issued" /></template>
              </SortableTh>
              <SortableTh :label="t('internal_documents.item')" sort-key="title" :sort="sort" @toggle="toggleSort" >
                <template #trailing><DocumentListColumnFilter :controller="documentFilters" field="description" /></template>
              </SortableTh>
              <SortableTh :label="t('internal_documents.partner')" sort-key="partner_name" :sort="sort" @toggle="toggleSort" >
                <template #trailing><DocumentListColumnFilter :controller="documentFilters" field="partner" /></template>
              </SortableTh>
              <SortableTh :label="t('internal_documents.amount')" sort-key="amount" :sort="sort" align="right" @toggle="toggleSort" >
                <template #trailing><DocumentListColumnFilter :controller="documentFilters" field="amount" /></template>
              </SortableTh>
              <SortableTh :label="t('internal_documents.status_label')" sort-key="status" :sort="sort" @toggle="toggleSort" >
                <template #trailing><DocumentListColumnFilter :controller="documentFilters" field="status" /></template>
              </SortableTh>
              <th class="px-3 py-2 text-left font-medium">{{ t('common.actions') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="doc in items" :key="doc.id" class="hover:bg-neutral-50" data-test="internal-document-row">
              <td v-if="summaryOpen" class="px-3 py-3"><input v-model="summarySelection" type="checkbox" :value="doc.id" :aria-label="t('document_list_filter.select_row', { document: doc.document_no || doc.title })" class="rounded border-neutral-300" /></td>
              <td class="whitespace-nowrap px-3 py-3 font-mono text-xs">
                <RouterLink :to="{ name: 'accounting-internal-document-detail', params: { id: doc.id } }" class="font-medium text-primary-700 hover:underline">
                  {{ doc.document_no || t('internal_documents.no_number') }}
                </RouterLink>
              </td>
              <td class="whitespace-nowrap px-3 py-3">{{ formatDate(doc.document_date) }}</td>
              <td class="px-3 py-3">
                <span class="font-medium">{{ doc.title }}</span>
                <div class="mt-0.5 text-xs text-neutral-500">
                  {{ t(`internal_documents.kind.${doc.kind}`) }}
                  <span v-if="doc.document_count"> · {{ t('internal_documents.document_count', { count: doc.document_count }) }}</span>
                </div>
              </td>
              <td class="px-3 py-3"><DocumentListCellFilter :controller="documentFilters" field="partner" :value="doc.partner_name">{{ doc.partner_name || '–' }}</DocumentListCellFilter></td>
              <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums">{{ formatMoney(doc.amount) }}</td>
              <td class="px-3 py-3"><span class="rounded px-2 py-1 text-xs font-medium" :class="badgeClass(doc)">{{ t(`internal_documents.status.${doc.status}`) }}</span></td>
              <td class="px-3 py-3">
                <div class="flex flex-wrap gap-1.5">
                  <RouterLink :to="{ name: 'accounting-internal-document-detail', params: { id: doc.id } }" :class="btnOutlineSm('primary')">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
                    {{ t('common.detail') }}
                  </RouterLink>
                  <DocumentCloneMenu kind="internal" :id="doc.id" />
                  <RouterLink v-if="doc.status === 'draft' && canWrite" :to="{ name: 'accounting-internal-document-edit', params: { id: doc.id } }" :class="btnOutlineSm('neutral')">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                    {{ t('common.edit') }}
                  </RouterLink>
                  <button v-if="doc.status === 'draft' && canWrite" type="button" :disabled="removingId !== null" :class="btnOutlineSm('danger')" @click="removeDraft(doc)">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                    {{ t('common.delete') }}
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="space-y-2 lg:hidden">
        <div v-for="doc in items" :key="doc.id" class="rounded-lg border border-neutral-200 bg-surface p-3">
          <input v-if="summaryOpen" v-model="summarySelection" type="checkbox" :value="doc.id" :aria-label="t('document_list_filter.select_row', { document: doc.document_no || doc.title })" class="mb-2 rounded border-neutral-300" />
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
              <RouterLink :to="{ name: 'accounting-internal-document-detail', params: { id: doc.id } }" class="font-semibold text-primary-700">
                {{ doc.document_no || t('internal_documents.no_number') }}
              </RouterLink>
              <div class="truncate text-sm">{{ doc.title }}</div>
              <div class="text-xs text-neutral-500">{{ formatDate(doc.document_date) }} · {{ t(`internal_documents.kind.${doc.kind}`) }}</div>
            </div>
            <span class="rounded px-2 py-1 text-xs font-medium" :class="badgeClass(doc)">{{ t(`internal_documents.status.${doc.status}`) }}</span>
          </div>
          <div class="mt-2 flex flex-wrap justify-between gap-2 border-t border-neutral-100 pt-2 text-sm">
            <span>{{ doc.partner_name || '–' }}</span>
            <strong class="tabular-nums">{{ formatMoney(doc.amount) }}</strong>
          </div>
          <div class="mt-3 flex flex-wrap gap-1.5">
            <RouterLink :to="{ name: 'accounting-internal-document-detail', params: { id: doc.id } }" :class="btnOutlineSm('primary')">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
              {{ t('common.detail') }}
            </RouterLink>
            <DocumentCloneMenu kind="internal" :id="doc.id" />
            <RouterLink v-if="doc.status === 'draft' && canWrite" :to="{ name: 'accounting-internal-document-edit', params: { id: doc.id } }" :class="btnOutlineSm('neutral')">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
              {{ t('common.edit') }}
            </RouterLink>
            <button v-if="doc.status === 'draft' && canWrite" type="button" :disabled="removingId !== null" :class="btnOutlineSm('danger')" @click="removeDraft(doc)">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
              {{ t('common.delete') }}
            </button>
          </div>
        </div>
      </div>
      <div class="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm text-neutral-500">
        <span>{{ t('internal_documents.summary', { count: total }) }}</span>
        <span>{{ t('internal_documents.posted_total') }}: <strong class="tabular-nums text-neutral-800">{{ formatMoney(postedAmount) }}</strong></span>
      </div>
      <DocumentListFilterFooter v-model:expanded="summaryOpen" :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
        :context-key="documentInsightContext" :selected-ids="summarySelection" />
      <div v-if="page < pages" ref="loadMoreTarget" class="flex flex-wrap items-center justify-center gap-3 text-sm pointer-fine-hidden">
        <button type="button" class="my-4" :class="btnOutlineSm('neutral')" :disabled="loadingMore" @click="load(true)">
          <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t(loadingMore ? 'common.loading' : 'common.load_more') }}
        </button>
        <span>{{ items.length }} / {{ total }}</span>
      </div>
    </template>
    </div>
    </template>
  </div>
</template>
