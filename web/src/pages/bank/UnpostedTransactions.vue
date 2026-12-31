<script setup lang="ts">
import AiAssistantContextModal from '@/components/ai/AiAssistantContextModal.vue'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import type { BankTransaction } from '@/api/bank'
import { useDocumentListFilters, type FetchDocumentListInsights } from '@/composables/useDocumentListFilters'
import { useSavedFilters } from '@/composables/useSavedFilters'
import SavedFiltersMenu from '@/components/ui/SavedFiltersMenu.vue'
import DocumentListFilterPanel from '@/components/document-list/DocumentListFilterPanel.vue'
import DocumentListFilterActions from '@/components/document-list/DocumentListFilterActions.vue'
import DocumentListFilterFooter from '@/components/document-list/DocumentListFilterFooter.vue'
import DocumentListColumnFilter from '@/components/document-list/DocumentListColumnFilter.vue'
import DocumentWorkView from '@/components/documents/DocumentWorkView.vue'
import { useDocumentWorkRecord } from '@/composables/useDocumentWorkRecord'
import DocumentWorkMenu from '@/components/documents/DocumentWorkMenu.vue'
import FilterBar from '@/components/ui/FilterBar.vue'
import type { DocumentWorkRow } from '@/components/documents/documentWorkRows'
import BankMovementWorkForm from '@/components/bank/BankMovementWorkForm.vue'
import { bankAppearanceKey } from '@/components/bank/bankAppearance'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { computed, onMounted, onUnmounted, provide, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatAccountNumber } from '@/utils/bankAccount'
import { useFillViewportHeight } from '@/composables/useFillViewportHeight'
import { useScrollLoadMore } from '@/composables/useScrollLoadMore'
import { useBankFilterMemory } from '@/composables/useBankFilterMemory'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { downloadApiFile } from '@/utils/downloadFile'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import BulkActionBar from '@/components/ui/BulkActionBar.vue'
import BulkActionsDialog from '@/components/bulk/BulkActionsDialog.vue'
import { useListBulkActions } from '@/components/bulk/useListBulkActions'
import { bulkActionsApi } from '@/api/bulkActions'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import BankTransactionRow from '@/components/bank/BankTransactionRow.vue'
import BankTransactionDialogs from '@/components/bank/BankTransactionDialogs.vue'
import BankMatchModal from '@/components/bank/BankMatchModal.vue'
import BankBatchMatchModal from '@/components/bank/BankBatchMatchModal.vue'
import BankCreatePurchaseModal from '@/components/bank/BankCreatePurchaseModal.vue'
import BankRequestDocModal from '@/components/bank/BankRequestDocModal.vue'
import { bankPostingApi, type UnpostedBankTransaction } from '@/api/bankPosting'
import { BANK_BATCH_MATCH_LIMIT, bankApi, type BankAccountOption, type BankTransactionSortKey, type MatchSuggestion } from '@/api/bank'
import { useBankTransactionActions } from '@/composables/useBankTransactionActions'
import { useBankTransactionSort } from '@/composables/useBankTransactionSort'
import EmptyState from '@/components/ui/EmptyState.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import ColumnDragHandle from '@/components/ui/ColumnDragHandle.vue'
import { bankTransactionCellText, BANK_TRANSACTION_COLUMN_SORT, type BankTransactionColumnKey } from '@/components/bank/bankTransactionColumns'
import { useDocumentWorkColumns } from '@/composables/useDocumentWorkColumns'
import { useBankTransactionColumns } from '@/composables/useBankTransactionColumns'
import BankTransactionSortSelect from '@/components/bank/BankTransactionSortSelect.vue'

// scope='all' → záložka „Všechny pohyby": tatáž tabulka, ale i zaúčtované pohyby, napříč účty.
const props = withDefaults(defineProps<{ scope?: 'unposted' | 'all' }>(), { scope: 'unposted' })
const emit = defineEmits<{ 'counts-changed': [] }>()
const { t } = useI18n()
const { control: appearance } = useDocumentDensity('bank-movement')
provide(bankAppearanceKey, appearance)
const supplierStore = useSupplierStore()
const auth = useAuthStore()
const companyFilterOpen = ref(false)
const documentFilters = useDocumentListFilters('bank')
const summaryOpen = ref(false)
const fetchDocumentInsights: FetchDocumentListInsights = options => {
  const params = { ...listFilterParams(), page: 1, per_page: 1, ...options }
  return (props.scope === 'all' ? bankPostingApi.listMovements(params) : bankPostingApi.listUnposted(params)).then(result => result.insights)
}
const documentInsightContext = computed(() => JSON.stringify([props.scope, listFilterParams()]))
const toast = useToast()
const listBox = ref<HTMLElement | null>(null)
const loadMoreTarget = ref<HTMLElement | null>(null)
useFillViewportHeight(listBox)
const items = ref<UnpostedBankTransaction[]>([])
const page = ref(1)
const perPage = ref(50)
const total = ref(0)
const loading = ref(false)
const loadingMore = ref(false)
let internalPageChange = false
let silentPageChange = false
let loadGeneration = 0
const years = ref<number[]>([])
const year = ref<number | null>(null)
const search = ref('')
const accounts = ref<BankAccountOption[]>([])
const accountFilter = ref<string>('')
const statusFilter = ref<'' | 'unmatched' | 'auto_exact' | 'auto_partial' | 'manual' | 'ignored'>('')
const postingFilter = ref<'' | 'unposted' | 'posted'>('')
const STATUS_OPTIONS = ['unmatched', 'auto_exact', 'auto_partial', 'manual', 'ignored'] as const
function statusLabel(status: string): string {
  return t(`bank.match_status.${status}`)
}
function accountLabel(a: BankAccountOption): string {
  const num = formatAccountNumber(a.account_number, a.bank_code)
  return a.label ? `${num} - ${a.label}` : num
}

// Sdílená akční logika nad transakcí (match/ignore/unmatch/create/request-doc/…) —
// stejná komponenta i logika jako detail výpisu (BankTransactionRow.vue, #52).
// reload = changed() (přepočítá i county v záložkách bank sekce).
const { entry: assistantEntry, canAsk: canAskAssistant, open: openAssistant, close: closeAssistant } = useAssistantEntry()
function askAboutTransaction(tx: BankTransaction) {
  openAssistant({ kind: 'bank_transaction', id: tx.id, as_of: tx.posted_at.slice(0, 10),
    currency: tx.currency || 'CZK' || undefined, intent: 'explain_document' },
    undefined, `/bank/${tx.statement_id}?tx=${tx.id}&detail=1`)
}

const bankActions = useBankTransactionActions({ reload: () => changed(), refresh: () => changed(true) })
// „Všechny pohyby" vidí každá firma s výpisy; stav zaúčtování, kontace a akce zaúčtování
// jen podvojné účetnictví s komerčními funkcemi (stejná podmínka jako detail výpisu).
const isDoubleEntry = computed(() => !auth.isClientRole && auth.hasCommercialFeatures && supplierStore.currentSupplier?.accounting_mode === 'double_entry'
  && supplierStore.currentSupplier?.accounting_enabled !== false)
// Volba sloupců sdílí definici s detailem výpisu; preference zvlášť pro každou záložku.
const { tbl: txColumns, columnDrag, visibleKeys: txColumnKeys, labelKey: txColumnLabel } = useBankTransactionColumns(`bank-movements-${props.scope}`, {
  account: () => props.scope === 'all',
  counterAccount: () => isDoubleEntry.value,
})
const colspan = computed(() => txColumnKeys.value.length + 1 + (showSelection.value ? 1 : 0))
function columnSortKey(key: BankTransactionColumnKey): BankTransactionSortKey | undefined {
  if (key === 'status') return isDoubleEntry.value ? 'posting' : 'status'
  return BANK_TRANSACTION_COLUMN_SORT[key]
}
function columnHeaderLabel(key: BankTransactionColumnKey): string {
  return t(key === 'status' && isDoubleEntry.value ? 'bank.posting_state' : txColumnLabel(key))
}
const COLUMN_FILTER_FIELDS: Partial<Record<BankTransactionColumnKey, string>> = { date: 'booked', amount: 'amount', variable_symbol: 'variable_symbol', counterparty: 'partner',
  account: 'own_account', message: 'description' }
function columnFilterField(key: BankTransactionColumnKey): string | undefined {
  if (key === 'status') return isDoubleEntry.value ? undefined : 'status'
  return COLUMN_FILTER_FIELDS[key]
}
// Řazení podle sloupce — seznam je stránkovaný na serveru, řadí se tam (výchozí = nejnovější nahoře).
const txSort = useBankTransactionSort(['posted_at', 'amount', 'account', 'variable_symbol', 'counterparty', 'invoice', 'posting', 'status'])
const sortKeys = computed(() => txSort.keys.filter(k =>
  (k !== 'account' || props.scope === 'all')
  && (k !== 'posting' || isDoubleEntry.value)
  && (k !== 'status' || !isDoubleEntry.value)))
useBankFilterMemory(() => `${supplierStore.currentSupplierId}:movements:${props.scope}`, () => ({
  search: search.value, year: year.value, account: accountFilter.value, status: statusFilter.value,
  posting: postingFilter.value, sort: txSort.selectValue.value, advanced_filter: documentFilters.serialized.value,
}), value => {
  search.value = typeof value.search === 'string' ? value.search : ''
  year.value = typeof value.year === 'number' && Number.isInteger(value.year) ? value.year : null
  accountFilter.value = typeof value.account === 'string' ? value.account : ''
  statusFilter.value = STATUS_OPTIONS.includes(value.status as never) ? value.status! : ''
  postingFilter.value = value.posting === 'unposted' || value.posting === 'posted' ? value.posting : ''
  txSort.selectValue.value = typeof value.sort === 'string' ? value.sort : ''
  documentFilters.setFromQuery(value.advanced_filter)
})
const saved = useSavedFilters(props.scope === 'all' ? 'bank_movements_all' : 'bank_movements_unposted', {
  getQuery: () => ({ ...Object.fromEntries(Object.entries({ q: search.value, year: year.value, account: accountFilter.value,
    status: statusFilter.value, posting: postingFilter.value, sort: txSort.selectValue.value,
    advanced_filter: documentFilters.serialized.value }).filter(([, value]) => value).map(([key, value]) => [key, String(value)])) }),
  applyQuery: query => {
    search.value = query.q ?? ''; year.value = Number(query.year) || null; accountFilter.value = query.account ?? ''
    statusFilter.value = STATUS_OPTIONS.find(status => status === query.status) ?? ''
    postingFilter.value = query.posting === 'unposted' || query.posting === 'posted' ? query.posting : ''
    txSort.selectValue.value = query.sort ?? ''
    documentFilters.setFromQuery(query.advanced_filter)
  },
})
const totalPages = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)))
useScrollLoadMore(loadMoreTarget, () => !loading.value && !loadingMore.value && page.value < totalPages.value, loadMore)
function loadMore(): Promise<void> {
  if (loading.value || loadingMore.value || page.value >= totalPages.value) return Promise.resolve()
  return load(false, true)
}
function onListScroll(event: Event) {
  const el = event.currentTarget as HTMLElement
  if (el.scrollTop + el.clientHeight >= el.scrollHeight - 240) void loadMore()
}
// ── Výběr pohybů a hromadné akce (oprava variabilního symbolu) ───────────────
// Tabulka nepoužívá useAdaptiveTableRows (žádné ovládací buňky na krajích), takže
// zaškrtávátko má vlastní úzký první sloupec jako ostatní seznamy s výběrem.
const selectedIds = ref<number[]>([])
const bulk = useListBulkActions({
  target: 'bank_transaction',
  selectedIds,
  // Týž filtr jako načtení seznamu, bez stránkování; scope odliší „Všechny pohyby" od „K zaúčtování".
  listQuery: () => ({ ...listFilterParams(), scope: props.scope }),
  total,
})
/** Výběr a položku v „…" ukáže jen server: oprava VS potřebuje hromadné změny i párování pohybů. */
const bulkAvailable = ref(false)
const canBatchMatch = computed(() => props.scope === 'all' && !auth.isClientRole && auth.canRead('bank') && auth.canWrite('bank.match')
  && (auth.canRead('invoices') || auth.canRead('purchase_invoices')))
const batchMatchIds = ref<number[] | null>(null)
function isBatchMatchable(tx: UnpostedBankTransaction) {
  return tx.source === 'statement' && tx.match_status === 'unmatched' && tx.match_available !== false
    && !tx.resolution && !tx.matched_other_items?.length && !tx.matched_membership_claims?.length
    && tx.amount !== 0 && auth.canRead(tx.amount > 0 ? 'invoices' : 'purchase_invoices')
}
const selectableItems = computed(() => bulkAvailable.value || summaryOpen.value ? items.value : items.value.filter(isBatchMatchable))
const showSelection = computed(() => summaryOpen.value || bulkAvailable.value || (canBatchMatch.value && selectableItems.value.length > 0))
const batchSelectionError = computed(() => {
  const ids = new Set(selectedIds.value)
  const selected = items.value.filter(tx => ids.has(tx.id))
  if (selected.length < 2) return t('bank.batch_match.needs_multiple')
  if (selected.length > BANK_BATCH_MATCH_LIMIT) return t('bank.batch_match.limit', { limit: BANK_BATCH_MATCH_LIMIT })
  if (selected.some(tx => !isBatchMatchable(tx)) || new Set(selected.map(tx => Math.sign(tx.amount))).size > 1) {
    return t('bank.batch_match.incompatible_selection')
  }
  if (new Set(selected.map(tx => tx.currency?.toUpperCase() ?? 'CZK')).size > 1) return t('bank.batch_match.currency')
  return ''
})
function openBatchMatch() {
  if (canBatchMatch.value && selectedIds.value.length > 1 && !batchSelectionError.value) {
    batchMatchIds.value = [...selectedIds.value]
  }
}
watch(canBatchMatch, allowed => { if (!allowed) batchMatchIds.value = null })
let bulkGeneration = 0
async function loadBulkAvailability() {
  const generation = ++bulkGeneration
  try {
    if (!bulk.canUse.value) { bulkAvailable.value = false; return }
    const status = await bulkActionsApi.status('bank_transaction')
    if (generation !== bulkGeneration) return
    bulkAvailable.value = status.operations.some(o => o.key === 'set_variable_symbol' && o.available)
  } catch {
    if (generation === bulkGeneration) bulkAvailable.value = false
  }
}
const allLoadedSelected = computed(() => selectableItems.value.length > 0 && selectableItems.value.every(tx => selectedIds.value.includes(tx.id)))
function toggleSelected(id: number) {
  selectedIds.value = selectedIds.value.includes(id)
    ? selectedIds.value.filter(x => x !== id)
    : [...selectedIds.value, id]
}
function toggleAllLoaded() {
  selectedIds.value = allLoadedSelected.value ? [] : selectableItems.value.map(tx => tx.id)
}
const toolbarActions = computed<ActionItem[]>(() => [
  { key: 'export', label: t('bank.unmatched_export.download'), icon: 'download', tier: 'overflow', show: props.scope === 'all' && !auth.isClientRole, run: exportUnmatched },
  { ...bulk.menuItem.value, show: bulkAvailable.value },
  { key: 'bank-bulk-link', label: t('bulk_actions.bank_link'), icon: 'table', tier: 'overflow', variant: 'primary', show: isDoubleEntry.value && auth.canRead('accounting'), to: { name: 'accounting-posting-backfill' } },
])

async function exportUnmatched() {
  try {
    await downloadApiFile(bankApi.unmatchedAllExportUrl({
      ...(year.value ? { year: year.value } : {}),
      ...(search.value.trim() ? { q: search.value.trim() } : {}),
      ...(accountFilter.value ? { account: accountFilter.value } : {}),
      ...(postingFilter.value ? { posting_status: postingFilter.value } : {}),
      ...txSort.params.value,
    }), 'nesparovane-pohyby.xlsx')
  } catch (error) { toast.error(apiErrorMessage(error)) }
}


// Match v2 („⏳ návrh párování") je párovaný per-výpis na BE — „Všechny pohyby"
// agreguje víc výpisů, takže návrhy načte jeden dávkový požadavek za všechny výpisy
// v seznamu. Po akci nebo obnovení z jiného okna se znovu ptá jen na výpisy, jejichž
// pohyby se změnily; při dočtení další stránky jen na nové výpisy. Best-effort —
// selhání jen připraví o badge, ne o zbytek stránky.
const suggestionStatements = new Set<number>()
let suggestionQueryKey: string | null = null

function suggestionTargets(previous: UnpostedBankTransaction[], current: UnpostedBankTransaction[], reset: boolean): number[] {
  const statements = [...new Set(current.map(tx => tx.statement_id))]
  if (reset) return statements
  const before = new Map(previous.map(tx => [tx.id, JSON.stringify(tx)]))
  const changed = new Set<number>()
  // Nový řádek z už načteného výpisu návrh má (dávka vrací návrhy celého výpisu); obnovují se jen změněné.
  for (const tx of current) {
    const signature = before.get(tx.id)
    if (signature !== undefined && signature !== JSON.stringify(tx)) changed.add(tx.statement_id)
  }
  const currentIds = new Set(current.map(tx => tx.id))
  for (const tx of previous) if (!currentIds.has(tx.id)) changed.add(tx.statement_id)
  return statements.filter(id => !suggestionStatements.has(id) || changed.has(id))
}

async function loadMatchSuggestions(previous: UnpostedBankTransaction[], current: UnpostedBankTransaction[], generation: number, reset: boolean) {
  if (reset) {
    suggestionStatements.clear()
    bankActions.setSuggestions(new Map())
  }
  const targets = suggestionTargets(previous, current, reset)
  if (targets.length === 0) return
  let result: { suggestions: MatchSuggestion[] }
  try {
    result = await bankApi.matchSuggestionsBatch(targets)
  } catch {
    return
  }
  if (generation !== loadGeneration) return
  const refreshed = new Set(targets)
  const txStatement = new Map(current.map(tx => [tx.id, tx.statement_id]))
  const next = new Map(bankActions.matchSuggestions.value)
  for (const txId of [...next.keys()]) {
    const statementId = txStatement.get(txId)
    if (statementId !== undefined && refreshed.has(statementId)) next.delete(txId)
  }
  for (const s of result.suggestions) {
    if (s.status === 'pending') next.set(s.bank_transaction_id, s)
  }
  for (const id of targets) suggestionStatements.add(id)
  bankActions.setSuggestions(next)
}

/** Filtr a řazení seznamu tak, jak jdou na server (bez stránkování). */
function listFilterParams() {
  return {
    ...documentFilters.queryParams(),
    ...(props.scope === 'all' && statusFilter.value ? { status: statusFilter.value } : {}),
    ...(year.value ? { year: year.value } : {}),
    ...(search.value.trim() ? { q: search.value.trim() } : {}),
    ...(accountFilter.value ? { account: accountFilter.value } : {}),
    ...(props.scope === 'all' && isDoubleEntry.value && postingFilter.value ? { posting_status: postingFilter.value } : {}),
    ...txSort.params.value,
  }
}

async function load(silent = false, append = false) {
  const generation = ++loadGeneration
  if (append) loadingMore.value = true
  else if (!silent) loading.value = true
  try {
    const params = {
      page: append ? page.value + 1 : page.value,
      per_page: perPage.value,
      ...listFilterParams(),
    }
    // „Všechny pohyby" čtou bankovní endpoint (každý režim), fronta k zaúčtování účetní.
    const fetchPage = (p: typeof params) => props.scope === 'all'
      ? bankPostingApi.listMovements(p)
      : bankPostingApi.listUnposted({ ...p, scope: 'unposted' })
    const result = await fetchPage(params)
    if (generation !== loadGeneration) return
    if (append && result.items.length === 0) {
      total.value = result.total
      perPage.value = result.per_page
      const lastPage = Math.max(1, Math.ceil(result.total / result.per_page))
      if (page.value > lastPage) { internalPageChange = true; page.value = lastPage }
      await load(silent)
      return
    }
    if (result.items.length === 0 && result.total > 0 && page.value > 1) {
      silentPageChange = silent
      page.value = Math.max(1, Math.ceil(result.total / result.per_page))
      return
    }
    const preceding = !append && page.value > 1
      ? await Promise.all(Array.from({ length: page.value - 1 }, (_, index) => fetchPage({ ...params, page: index + 1 }))) : []
    if (generation !== loadGeneration) return
    const previousItems = items.value
    items.value = append ? [...items.value, ...result.items] : [...preceding.flatMap(part => part.items), ...result.items]
    // Nové načtení (filtr, hromadná akce) výběr zruší; tiché obnovení jen vyřadí pohyby, které ze seznamu zmizely.
    if (!append) {
      const loaded = new Set(items.value.map(tx => tx.id))
      selectedIds.value = silent ? selectedIds.value.filter(id => loaded.has(id)) : []
    }
    if (append) { internalPageChange = true; page.value = params.page }
    total.value = result.total
    perPage.value = result.per_page
    years.value = result.years ?? []
    accounts.value = result.accounts ?? []
    // Nový dotaz (filtr, řazení, firma) návrhy načte znovu celé; obnovení téhož seznamu jen změněné výpisy.
    const queryKey = JSON.stringify([props.scope, supplierStore.currentSupplierId, listFilterParams()])
    const resetSuggestions = queryKey !== suggestionQueryKey
    suggestionQueryKey = queryKey
    void loadMatchSuggestions(previousItems, items.value, generation, resetSuggestions)
  } finally {
    if (generation === loadGeneration) { loading.value = false; loadingMore.value = false }
  }
}

async function changed(silent = false) {
  emit('counts-changed')
  await load(silent)
  refreshWorkMovement()
}

// Změna filtru vždy zpět na první stranu — jinak by uživatel skončil na prázdné stránce.
let searchTimer: ReturnType<typeof setTimeout> | undefined
watch([search, year, accountFilter, statusFilter, postingFilter, isDoubleEntry, () => props.scope, () => supplierStore.currentSupplierId, txSort.sort, documentFilters.requestKey], () => { loadGeneration++ }, { flush: 'sync' })
watch(page, () => { if (!internalPageChange) loadGeneration++ }, { flush: 'sync' })
function resetAndLoad() {
  if (page.value !== 1) { page.value = 1; return } // watch(page) načte sám
  void load()
}
watch(search, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(resetAndLoad, 300)
})
watch(year, resetAndLoad)
watch(accountFilter, resetAndLoad)
watch(statusFilter, resetAndLoad)
watch(postingFilter, resetAndLoad)
watch(isDoubleEntry, resetAndLoad)
watch(() => supplierStore.currentSupplierId, () => { items.value = []; resetAndLoad(); void loadBulkAvailability() })
watch(txSort.sort, resetAndLoad)
watch(documentFilters.requestKey, resetAndLoad)
watch(() => props.scope, () => {
  if (props.scope !== 'all' && txSort.sort.value?.key === 'account') txSort.sort.value = null
  resetAndLoad()
})

onMounted(() => {
  void load()
  void loadBulkAvailability()
})
onUnmounted(() => {
  clearTimeout(searchTimer)
  loadGeneration++
})
watch(page, () => {
  if (internalPageChange) { internalPageChange = false; return }
  const silent = silentPageChange
  silentPageChange = false
  void load(silent)
}, { flush: 'sync' })
useWindowRefresh(() => load(true))
const activeFilterCount = computed(() => [year.value, accountFilter.value, statusFilter.value, postingFilter.value,
  documentFilters.dimension.value?.ids.length].filter(Boolean).length + documentFilters.conditionCount.value)
const workTable = ref(true)
const workView = ref<InstanceType<typeof DocumentWorkView>>()
const { record: linkedWorkMovement, pending: workMovementLoading, refresh: refreshWorkMovement } = useDocumentWorkRecord(
  items,
  async id => props.scope === 'all' ? bankPostingApi.getMovement(id)
    : (await bankPostingApi.listUnposted({ id, per_page: 1 })).items[0] ?? null,
  () => `${supplierStore.currentSupplierId}:${props.scope}`,
)
const workColumns = useDocumentWorkColumns(`bank-movements-${props.scope}`, txColumns, ['date', 'counterparty', 'variable_symbol', 'amount'], 'counterparty')
const workRows = computed<DocumentWorkRow[]>(() => items.value.map(tx => ({
  id: tx.id,
  cell: key => bankTransactionCellText(tx, key, 'CZK', statusLabel, permission => auth.canRead(permission)),
})))
</script>

<template>
  <AiAssistantContextModal v-if="assistantEntry" :entry="assistantEntry" @close="closeAssistant" />
  <div>
    <p class="text-sm text-neutral-500 mb-3">
      {{ scope !== 'all' ? t('bank.posting.unposted_hint') : isDoubleEntry ? t('bank.posting.all_hint') : t('bank.posting.all_hint_evidence') }}
    </p>

    <FilterBar collapsible inline-mobile-actions :active-count="activeFilterCount" class="relative">
      <template #primary>
        <div class="flex min-w-48 flex-1 items-center gap-2 max-md:min-w-0 max-md:basis-full">
          <div class="relative min-w-0 flex-1">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400"
              fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" />
            </svg>
            <input v-model="search" type="search" :placeholder="t('bank.posting.search_placeholder')"
              :aria-label="t('bank.posting.search_placeholder')"
              class="h-9 w-full min-w-0 rounded-md border border-neutral-300 bg-surface pl-9 pr-3 text-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20" />
          </div>
          <span class="text-xs text-neutral-500 whitespace-nowrap md:hidden">{{ t('bank.posting.count_found', { n: total }) }}</span>
        </div>
      </template>
      <select v-model="year" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
        <option :value="null">{{ t('bank.posting.all_years') }}</option>
        <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
      </select>
      <select v-if="accounts.length > 1" v-model="accountFilter"
        class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm min-w-0 max-w-full">
        <option value="">{{ t('bank.all_own_accounts') }}</option>
        <option v-for="a in accounts" :key="a.account_number" :value="a.account_number">{{ accountLabel(a) }}</option>
      </select>
      <select v-if="scope === 'all'" v-model="statusFilter" :aria-label="t('bank.filter_status')"
        class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm max-w-full">
        <option value="">{{ t('bank.filter_all') }}</option>
        <option v-for="status in STATUS_OPTIONS" :key="status" :value="status">{{ statusLabel(status) }}</option>
      </select>
      <select v-if="scope === 'all' && isDoubleEntry" v-model="postingFilter" :aria-label="t('bank.filter_posting')"
        class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm max-w-full">
        <option value="">{{ t('bank.filter_posting_all') }}</option>
        <option value="unposted">{{ t('bank.filter_posting_unposted') }}</option>
        <option value="posted">{{ t('bank.filter_posting_posted') }}</option>
      </select>
      <BankTransactionSortSelect v-model="txSort.selectValue.value" class="max-w-full" :class="{ 'md:hidden': workTable }" :keys="sortKeys" />
      <DocumentListFilterActions :controller="documentFilters" v-model:company-open="companyFilterOpen" />
      <template #actions>
        <SavedFiltersMenu :ctrl="saved" compact-mobile />
        <DocumentWorkMenu :page="`bank-movements-${scope}`" :work-columns="workColumns" compact-trigger :appearance="appearance" :columns="txColumns" :table-mode="workTable"
          :current-mode="workView?.mode" @change="workView?.changeMode($event)" />
        <ActionBar v-if="toolbarActions.some(a => a.show)" :actions="toolbarActions" data-test="bank-more-actions" />
        <span class="hidden whitespace-nowrap text-xs text-neutral-500 md:inline">{{ t('bank.posting.count_found', { n: total }) }}</span>
      </template>
      <template #below>
        <DocumentListFilterPanel :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
          :show-actions="false" v-model:company-open="companyFilterOpen" />
      </template>
    </FilterBar>
    <DocumentWorkView ref="workView" :page="`bank-movements-${scope}`" :columns="workColumns" :loading="loading || workMovementLoading" :get-rows="() => workRows"
      :next-page="page < totalPages ? loadMore : undefined" @table-mode="workTable = $event">
    <template #form="{ id }">
      <BankMovementWorkForm v-if="linkedWorkMovement?.id === id" :key="id" :transaction="linkedWorkMovement"
        :actions="bankActions" :ask-assistant="canAskAssistant ? askAboutTransaction : undefined" :is-double-entry="isDoubleEntry" @changed="changed()" />
      <p v-else role="status" class="text-sm text-neutral-500">{{ t(workMovementLoading ? 'common.loading' : 'common.document_work.empty_form') }}</p>
    </template>
    </DocumentWorkView>
    <div v-show="workTable" class="contents">
    <div v-if="loading && !items.length" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="items.length === 0 && (search || year || accountFilter || documentFilters.serialized.value || documentFilters.dimension.value?.ids.length || (scope === 'all' && (statusFilter || (isDoubleEntry && postingFilter))))" boxed variant="filtered"
      :title="t('bank.posting.no_match')" />
    <EmptyState v-else-if="items.length === 0 && scope === 'all'" boxed :title="t('bank.posting.all_empty')" />
    <EmptyState v-else-if="items.length === 0" boxed icon="checkCircle" accent="success" :title="t('bank.posting.unposted_empty')" />
    <div v-else class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
      <div ref="listBox" class="hidden md:block overflow-auto scrollbar-slim" @scroll.passive="onListScroll">
        <table v-column-labels="txColumns" class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide sticky top-0 z-20 shadow-sm">
            <tr>
              <th v-if="showSelection" class="pl-3 py-2 w-6">
                <input type="checkbox" class="h-4 w-4 cursor-pointer" :checked="allLoadedSelected"
                  :aria-label="t('common.select_all')" data-test="bank-select-all" @change="toggleAllLoaded" />
              </th>
              <template v-for="key in txColumnKeys" :key="key">
                <SortableTh v-if="columnSortKey(key)" v-bind="columnDrag.headerAttrs(key)" reorderable
                  :label="columnHeaderLabel(key)" :sort-key="columnSortKey(key)!" :sort="txSort.sort.value"
                  :align="key === 'amount' ? 'right' : 'left'" @toggle="txSort.toggle">
                  <template v-if="columnFilterField(key)" #trailing><DocumentListColumnFilter :controller="documentFilters" :field="columnFilterField(key)!" /></template>
                </SortableTh>
                <th v-else scope="col" class="px-3 py-2 text-left font-medium whitespace-nowrap" v-bind="columnDrag.headerAttrs(key)">
                  <ColumnDragHandle /> {{ columnHeaderLabel(key) }}
                </th>
              </template>
              <th class="px-3 py-2 w-32" data-column-key="actions"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <BankTransactionRow v-for="tx in items" :key="tx.id" :filter-controller="documentFilters"
              layout="desktop" :tx="tx" :is-double-entry="isDoubleEntry" :columns="txColumnKeys"
              fallback-currency="CZK" :show-account="scope === 'all'" :show-statement-link="true" :show-counter-account="isDoubleEntry"
              :colspan="colspan" :actions="bankActions" :ask-assistant="canAskAssistant ? askAboutTransaction : undefined"
              :selectable="showSelection" :selection-disabled="!summaryOpen && !bulkAvailable && !isBatchMatchable(tx)" :selected="selectedIds.includes(tx.id)"
              @changed="changed" @toggle-select="toggleSelected" />
          </tbody>
        </table>
      </div>

      <div class="md:hidden divide-y divide-neutral-100">
        <BankTransactionRow v-for="tx in items" :key="`m-${tx.id}`"
          layout="mobile" :tx="tx" :is-double-entry="isDoubleEntry"
          fallback-currency="CZK" :show-account="scope === 'all'" :show-statement-link="true" :show-counter-account="isDoubleEntry"
          :actions="bankActions" :ask-assistant="canAskAssistant ? askAboutTransaction : undefined"
          :selectable="showSelection" :selection-disabled="!summaryOpen && !bulkAvailable && !isBatchMatchable(tx)" :selected="selectedIds.includes(tx.id)"
          @changed="changed" @toggle-select="toggleSelected" />
      </div>
    </div>
    <div v-if="page < totalPages" ref="loadMoreTarget" class="text-center text-sm text-neutral-500 pointer-fine-hidden">
      <button type="button" :disabled="loading || loadingMore" class="cursor-pointer my-3 h-9 px-4 border border-neutral-300 rounded-md hover:bg-neutral-50 disabled:opacity-50" @click="loadMore">
        {{ loadingMore ? t('common.loading_more') : t('common.load_more') }}
      </button>
    </div>
    <DocumentListFilterFooter v-model:expanded="summaryOpen" :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
      :context-key="documentInsightContext" :selected-ids="selectedIds" />
    <BankMatchModal v-if="workTable" :actions="bankActions" fallback-currency="CZK" />
    </div>


    <BulkActionBar v-if="workTable && (bulkAvailable || canBatchMatch)" :count="selectedIds.length" @clear="selectedIds = []">
      <button v-if="canBatchMatch && selectedIds.length > 0" type="button" :class="btnOutline('primary')" class="whitespace-nowrap"
        data-test="bank-review-batch" :disabled="!!batchSelectionError" :title="batchSelectionError || undefined" @click="openBatchMatch">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
        {{ t('bank.batch_match.action') }}
      </button>
      <p v-if="canBatchMatch && selectedIds.length > 0 && batchSelectionError" class="max-w-56 px-2 text-xs"
        :class="selectedIds.length === 1 ? 'text-neutral-600' : 'text-danger-700'">
        {{ batchSelectionError }}
      </p>
      <button v-if="bulkAvailable" type="button" :class="btnOutline('warning')" class="whitespace-nowrap" data-test="bank-bulk-open" @click="bulk.open">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
        {{ t('bulk_actions.menu') }}
      </button>
    </BulkActionBar>
    <BankBatchMatchModal v-if="batchMatchIds" :ids="batchMatchIds" @close="batchMatchIds = null" @done="changed()" />
    <BulkActionsDialog v-if="bulk.dialog.value" target="bank_transaction"
      :selection="bulk.dialog.value.selection" :selection-count="bulk.dialog.value.selectionCount"
      :filter-selection="bulk.dialog.value.filterSelection" :filter-count="bulk.dialog.value.filterCount"
      @close="bulk.close" @changed="changed()" />

    <BankTransactionDialogs :actions="bankActions" fallback-currency="CZK" />
    <BankCreatePurchaseModal :actions="bankActions" />
    <BankRequestDocModal :actions="bankActions" />
  </div>
</template>
