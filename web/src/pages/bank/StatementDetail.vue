<script setup lang="ts">
import AiAssistantContextModal from '@/components/ai/AiAssistantContextModal.vue'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import FilterBar from '@/components/ui/FilterBar.vue'
import { useDocumentListFilters, type FetchDocumentListInsights } from '@/composables/useDocumentListFilters'
import { useSavedFilters } from '@/composables/useSavedFilters'
import SavedFiltersMenu from '@/components/ui/SavedFiltersMenu.vue'
import DocumentListFilterPanel from '@/components/document-list/DocumentListFilterPanel.vue'
import DocumentListFilterActions from '@/components/document-list/DocumentListFilterActions.vue'
import DocumentListFilterFooter from '@/components/document-list/DocumentListFilterFooter.vue'
import DocumentListColumnFilter from '@/components/document-list/DocumentListColumnFilter.vue'
import BankMovementBulkActions from '@/components/bank/BankMovementBulkActions.vue'
import { useBankMovementSelection } from '@/composables/useBankMovementSelection'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { ref, computed, onMounted, onUnmounted, provide, watch, nextTick } from 'vue'
import { useIsPhone } from '@/composables/useIsPhone'
import { useRoute, RouterLink, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  bankApi,
  type BankStatementDetail,
  type BankTransaction,
  type MatchStatus,
  type PostingFilter,
} from '@/api/bank'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { formatAccountNumber } from '@/utils/bankAccount'
import { statementClosingBalance, statementDownloadsWithMovements, statementGpcUrl, statementGpcTitle, statementHasGpc } from '@/utils/bankStatement'
import Modal from '@/components/ui/Modal.vue'
import { downloadApiFile } from '@/utils/downloadFile'
import RuleHintBanner from '@/components/bank/RuleHintBanner.vue'
import BankTransactionRow from '@/components/bank/BankTransactionRow.vue'
import BankTransactionDialogs from '@/components/bank/BankTransactionDialogs.vue'
import BankMatchModal from '@/components/bank/BankMatchModal.vue'
import { bankAppearanceKey } from '@/components/bank/bankAppearance'
import BankMovementWorkForm from '@/components/bank/BankMovementWorkForm.vue'
import DocumentWorkView from '@/components/documents/DocumentWorkView.vue'
import { useDocumentWorkRecord } from '@/composables/useDocumentWorkRecord'
import DocumentWorkMenu from '@/components/documents/DocumentWorkMenu.vue'
import type { DocumentWorkRow } from '@/components/documents/documentWorkRows'
import BankCreatePurchaseModal from '@/components/bank/BankCreatePurchaseModal.vue'
import BankRequestDocModal from '@/components/bank/BankRequestDocModal.vue'
import BankAdvancesFromPaymentsModal from '@/components/bank/BankAdvancesFromPaymentsModal.vue'
import { bankPostingApi, type PostResult } from '@/api/bankPosting'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { useBankTransactionActions } from '@/composables/useBankTransactionActions'
import { useBankTransactionSort } from '@/composables/useBankTransactionSort'
import { useFillViewportHeight } from '@/composables/useFillViewportHeight'
import { useScrollLoadMore } from '@/composables/useScrollLoadMore'
import { useBankFilterMemory } from '@/composables/useBankFilterMemory'
import { usePaneDom } from '@/composables/usePaneDom'
import SortableTh from '@/components/ui/SortableTh.vue'
import ColumnDragHandle from '@/components/ui/ColumnDragHandle.vue'
import { bankTransactionCellText, BANK_TRANSACTION_COLUMN_FILTER, BANK_TRANSACTION_COLUMN_SORT } from '@/components/bank/bankTransactionColumns'
import { useDocumentWorkColumns } from '@/composables/useDocumentWorkColumns'
import { useBankTransactionColumns } from '@/composables/useBankTransactionColumns'
import BankTransactionSortSelect from '@/components/bank/BankTransactionSortSelect.vue'

const { t, locale } = useI18n()
const toast = useToast()
const router = useRouter()
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const paneDom = usePaneDom()
const workView = ref<InstanceType<typeof DocumentWorkView> | null>(null)
const workTable = ref(true)
const listBox = ref<HTMLElement | null>(null)
const loadMoreTarget = ref<HTMLElement | null>(null)
useFillViewportHeight(listBox, { enabled: workTable })

// Stažení jde přes axios, aby nesl hlavičku X-Supplier-Id. Holý odkaz ji nepošle
// a server by u výpisu jiné než výchozí firmy vrátil not_found.
async function downloadStatementFile(url: string | undefined, fallbackName: string) {
  if (!url) return
  try {
    await downloadApiFile(url, fallbackName)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}
const sendingUnmatched = ref(false)
async function sendUnmatchedToClient() {
  const id = Number(route.params.id)
  sendingUnmatched.value = true
  try {
    const preview = await bankApi.unmatchedRecipients(id)
    if (preview.count === 0) {
      toast.error(t('bank.unmatched_export.empty'))
      return
    }
    if (preview.to.length === 0) {
      toast.error(t('bank.unmatched_export.no_recipients'))
      return
    }
    if (!window.confirm(t('bank.unmatched_export.confirm', {
      count: preview.count,
      account: preview.account,
      recipients: preview.to.join(', '),
    }))) return
    const result = await bankApi.sendUnmatched(id)
    toast.success(t(result.deferred ? 'bank.unmatched_export.queued' : 'bank.unmatched_export.sent', { count: result.count }))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    sendingUnmatched.value = false
  }
}
const isDoubleEntry = computed(() => !auth.isClientRole && auth.hasCommercialFeatures && supplierStore.currentSupplier?.accounting_mode === 'double_entry'
  && supplierStore.currentSupplier?.accounting_enabled !== false)

// Počet transakcí s návrhem zaúčtování (pro chip v headeru) — počítá backend přes
// VŠECHNY transakce výpisu, ne jen aktuálně načtenou stránku (viz transactions_meta).
const pendingPostingCount = computed(() => statement.value?.pending_posting_count ?? 0)

// Learned hint banner po ručním zaúčtování (in-memory, zmizí reloadem).
const hintTx = ref<BankTransaction | null>(null)
const hintData = ref<{ count: number; debit: string; credit: string } | null>(null)
function onTxPosted(payload: { result: PostResult; debit: string; credit: string }, tx: BankTransaction) {
  if (payload.result.similar && payload.result.similar.count > 0) {
    hintTx.value = tx
    hintData.value = { count: payload.result.similar.count, debit: payload.debit, credit: payload.credit }
  }
  // Šetrné obnovení: zachová načtené stránky i pozici rolování (#272).
  void refreshTransactions()
}
function closeHint() { hintTx.value = null; hintData.value = null }

// Sdílená akční logika nad transakcí (match/ignore/unmatch/create/request-doc/…) —
// extrahováno do BankTransactionRow.vue + useBankTransactionActions, ať ji sdílí
// i „Všechny pohyby" (UnpostedTransactions.vue), #52.
const { entry: assistantEntry, canAsk: canAskAssistant, open: openAssistant, close: closeAssistant } = useAssistantEntry()
function askAboutTransaction(tx: BankTransaction) {
  openAssistant({ kind: 'bank_transaction', id: tx.id, as_of: tx.posted_at.slice(0, 10),
    currency: tx.currency || statement.value?.currency || undefined, intent: 'explain_document' },
    undefined, `/bank/${tx.statement_id}?tx=${tx.id}&detail=1`)
}

const bankActions = useBankTransactionActions({
  reload: () => refreshTransactions(), refresh: () => refreshTransactions(), fallbackCurrency: () => statement.value?.currency,
})

// E-mailová avíza jsou měsíční agregát (statement_date = 1. den měsíce) → název měsíce.
function monthLabel(dateStr: string): string {
  const d = new Date(dateStr)
  if (isNaN(d.getTime())) return dateStr
  return d.toLocaleDateString(locale.value === 'en' ? 'en-US' : 'cs-CZ', { month: 'long', year: 'numeric' })
}

const route = useRoute()
const statement = ref<BankStatementDetail | null>(null)
const confirmedPeriod = computed(() => {
  const balance = statement.value?.balance_calculation
  return balance?.fio_month_verified && balance.status === 'confirmed' ? balance : null
})
const openingBalance = computed(() =>
  confirmedPeriod.value?.opening ?? statement.value?.prev_balance ?? statement.value?.balance_calculation?.opening
)
const closingBalance = computed(() =>
  confirmedPeriod.value?.closing ?? (statement.value && statementClosingBalance(statement.value))
)
const loading = ref(true)
const loadingMore = ref(false)
const refreshing = ref(false)
let loadGeneration = 0
let pendingLoadMore: { generation: number; promise: Promise<void> } | null = null
const isVirtual = computed(() =>
  statement.value?.source === 'email_notice' || statement.value?.source === 'idoklad'
)

// Stránkování transakcí (load-more) — viz transactions_meta v odpovědi detailu.
const txPage = ref(1)
const txPages = ref(1)
const txTotal = ref(0)

// Filtr transakcí dle stavu spárování ('' = vše) — řeší se server-side (query `status`).
const STATUS_OPTIONS = ['unmatched', 'auto_exact', 'auto_partial', 'manual', 'ignored'] as const
function statusLabel(s: string): string {
  const key = `bank.match_status.${s}`
  const label = t(key)
  return label === key ? s : label
}
const statusFilter = ref<string>('')
const postingFilter = ref<PostingFilter | ''>(route.query.posting_status === 'unposted' ? 'unposted' : '')
const search = ref('')
const appliedSearch = ref('')
const documentFilters = useDocumentListFilters('bank')
const companyFilterOpen = ref(false)
const summaryOpen = ref(false)
// Řazení podle sloupce — řadí server přes všechny stránky (stránkuje se tam).
const txSort = useBankTransactionSort(['posted_at', 'amount', 'variable_symbol', 'counterparty', 'invoice', 'status'])
const { tbl: txColumns, columnDrag, visibleKeys: txColumnKeys, labelKey: txColumnLabel } = useBankTransactionColumns('bank-statement-transactions', {
  counterAccount: () => isDoubleEntry.value,
})
useBankFilterMemory(() => `${supplierStore.currentSupplierId}:statement:${route.params.id}`, () => ({
  status: statusFilter.value, posting: postingFilter.value, sort: txSort.selectValue.value,
  search: search.value, advanced_filter: documentFilters.serialized.value,
}), value => {
  search.value = typeof value.search === 'string' ? value.search : ''
  appliedSearch.value = search.value.trim()
  documentFilters.setFromQuery(value.advanced_filter)
  statusFilter.value = STATUS_OPTIONS.includes(value.status as never) ? value.status! : ''
  postingFilter.value = route.query.posting_status === 'unposted' ? 'unposted'
    : value.posting === 'unposted' || value.posting === 'posted' ? value.posting : ''
  txSort.selectValue.value = typeof value.sort === 'string' ? value.sort : ''
})
const saved = useSavedFilters('bank_statement', {
  getQuery: () => Object.fromEntries(Object.entries({ q: search.value.trim(), status: statusFilter.value, posting: postingFilter.value,
    sort: txSort.selectValue.value, advanced_filter: documentFilters.serialized.value }).filter(([, value]) => value)),
  applyQuery: query => {
    search.value = query.q ?? ''
    appliedSearch.value = search.value.trim()
    statusFilter.value = STATUS_OPTIONS.find(status => status === query.status) ?? ''
    postingFilter.value = query.posting === 'unposted' || query.posting === 'posted' ? query.posting : ''
    txSort.selectValue.value = query.sort ?? ''
    documentFilters.setFromQuery(query.advanced_filter)
  },
})
/** Filtr a řazení pohybů tak, jak jdou na server (bez stránkování). */
function listFilterParams() {
  return {
    status: statusFilter.value ? (statusFilter.value as MatchStatus) : undefined,
    posting_status: postingFilter.value || undefined,
    ...(appliedSearch.value ? { q: appliedSearch.value } : {}),
    ...documentFilters.queryParams(),
    ...txSort.params.value,
  }
}
function filterKey(): string {
  return JSON.stringify(listFilterParams())
}
const activeFilterCount = computed(() => [appliedSearch.value, statusFilter.value, postingFilter.value,
  documentFilters.dimension.value?.ids.length].filter(Boolean).length + documentFilters.conditionCount.value)
const fetchDocumentInsights: FetchDocumentListInsights = options =>
  bankApi.get(Number(route.params.id), { ...listFilterParams(), page: 1, per_page: 1, ...options }).then(result => result.insights)
const documentInsightContext = computed(() => JSON.stringify([route.params.id, listFilterParams()]))
useScrollLoadMore(loadMoreTarget, () => workTable.value && !loading.value && !loadingMore.value && !refreshing.value && txPage.value < txPages.value, () => load(false))
function onListScroll(event: Event) {
  const el = event.currentTarget as HTMLElement
  if (workTable.value && el.scrollTop + el.clientHeight >= el.scrollHeight - 240 && !loading.value && !loadingMore.value && !refreshing.value && txPage.value < txPages.value) void load(false)
}

// Aktuálně načtené (a serverem filtrované) transakce — název ponechán kvůli šabloně.
const filteredTransactions = computed<BankTransaction[]>(() => statement.value?.transactions ?? [])
const selection = useBankMovementSelection({
  items: filteredTransactions, total: txTotal, summaryOpen,
  listQuery: () => ({ ...JSON.parse(filterKey()), statement_id: Number(route.params.id), scope: 'all' }),
  batchMatch: () => !isVirtual.value,
  // Avíza nejsou pohyby účtu, hromadné změny nad nimi server neprovádí.
  bulkActions: () => !isVirtual.value,
})
const { selectedIds, bulk, bulkAvailable, showSelection, allLoadedSelected, toggleSelected, toggleAllLoaded, loadBulkAvailability } = selection
const txColspan = computed(() => txColumnKeys.value.length + 1 + (showSelection.value ? 1 : 0))
const { record: linkedWorkMovement, pending: workMovementLoading, refresh: refreshWorkMovement } = useDocumentWorkRecord<BankTransaction>(
  filteredTransactions,
  async id => {
    const movement = await bankPostingApi.getMovement(id)
    return movement.statement_id === Number(route.params.id) ? movement : null
  },
  currentStatementKey,
)
const preferredWorkRowId = computed(() => {
  const id = linkedTxId()
  return id !== null && filteredTransactions.value.some(tx => tx.id === id) ? id : null
})
const workColumns = useDocumentWorkColumns('bank-statement', txColumns, ['date', 'counterparty', 'variable_symbol', 'amount'], 'counterparty')
const workRows = computed<DocumentWorkRow[]>(() => filteredTransactions.value.map(tx => ({
  id: tx.id,
  cell: key => bankTransactionCellText(tx, key, statement.value?.currency ?? 'CZK', statusLabel, permission => auth.canRead(permission)),
})))
// Souhrn pro měsíční avízo-výpis: disponibilní zůstatek z nejnovějšího avíza,
// které ho neslo (Creditas/Fio/RB), + součty příjmů/výdajů měsíce — počítá backend
// přes VŠECHNY transakce výpisu (notice_summary), ne jen aktuálně načtenou stránku.
const noticeSummary = computed(() => {
  const s = statement.value
  if (!s || !isVirtual.value || !s.notice_summary) return null
  return {
    balance: s.notice_summary.balance,
    balanceAt: s.notice_summary.balance_at,
    credit: s.notice_summary.credit,
    debit: s.notice_summary.debit,
  }
})

async function load(reset = true) {
  if (reset) return loadPage(true)
  if (refreshing.value) return
  if (pendingLoadMore?.generation === loadGeneration) return pendingLoadMore.promise
  const promise = loadPage(false)
  pendingLoadMore = { generation: loadGeneration, promise }
  try {
    await promise
  } finally {
    if (pendingLoadMore?.promise === promise) pendingLoadMore = null
  }
}
async function loadPage(reset: boolean) {
  const generation = ++loadGeneration
  const requestedPage = reset ? 1 : txPage.value + 1
  refreshing.value = false
  if (reset) {
    loading.value = true
    txPage.value = 1
  } else {
    loadingMore.value = true
  }
  try {
    const statementId = Number(route.params.id)
    const filters = filterKey()
    const [res, suggestionsResult] = await Promise.all([
      bankApi.get(statementId, {
        page: requestedPage,
        ...listFilterParams(),
      }),
      reset
        ? bankApi.matchSuggestions(statementId)
        : Promise.resolve(null),
    ])
    if (generation !== loadGeneration || statementId !== Number(route.params.id) || filters !== filterKey()) return
    const transactions = reset || !statement.value
      ? res.transactions
      : [...statement.value.transactions, ...res.transactions]
    statement.value = { ...res, transactions }
    if (reset) selection.syncSelection(false)
    txPage.value = requestedPage
    if (suggestionsResult) {
      const map = new Map(suggestionsResult.suggestions
        .filter(s => s.status === 'pending')
        .map(s => [s.bank_transaction_id, s]))
      bankActions.setSuggestions(map)
    }
    txTotal.value = res.transactions_meta.total
    txPages.value = res.transactions_meta.pages
  } finally {
    if (generation === loadGeneration) {
      loading.value = false
      loadingMore.value = false
    }
  }
}
async function refreshTransactions() {
  const generation = ++loadGeneration
  refreshing.value = true
  const statementId = Number(route.params.id)
  const filters = filterKey()
  const requestedPage = txPage.value
  const params = listFilterParams()
  try {
    const [first, suggestions] = await Promise.all([
      bankApi.get(statementId, { ...params, page: 1 }), bankApi.matchSuggestions(statementId),
    ])
    if (generation !== loadGeneration) return
    const lastPage = Math.max(1, Math.min(requestedPage, first.transactions_meta.pages))
    const remaining = await Promise.all(Array.from({ length: lastPage - 1 }, (_, index) =>
      bankApi.get(statementId, { ...params, page: index + 2 })))
    if (generation !== loadGeneration || statementId !== Number(route.params.id) || filters !== filterKey()) return
    statement.value = { ...first, transactions: [first, ...remaining].flatMap(result => result.transactions) }
    selection.syncSelection(true)
    txPage.value = lastPage
    txTotal.value = first.transactions_meta.total
    txPages.value = first.transactions_meta.pages
    bankActions.setSuggestions(new Map(suggestions.suggestions.filter(s => s.status === 'pending').map(s => [s.bank_transaction_id, s])))
    refreshWorkMovement()
  } finally {
    if (generation === loadGeneration) {
      refreshing.value = false
      loading.value = false
      loadingMore.value = false
    }
  }
}

let linkedTxGeneration = 0
let disposed = false
let linkedStatementKey = ''

function linkedTxId(): number | null {
  const id = Number(route.query.tx)
  return Number.isInteger(id) && id > 0 ? id : null
}

function wantsLinkedTxDetail(): boolean {
  return route.query.detail === '1' && linkedTxId() !== null
}

function currentStatementKey(): string {
  return `${supplierStore.currentSupplierId}:${route.params.id}`
}

async function loadLinkedStatement(): Promise<void> {
  const generation = ++linkedTxGeneration
  linkedStatementKey = currentStatementKey()
  statement.value = null
  bankActions.textDetail.value = null
  // Odkaz na konkrétní pohyb musí fungovat i s dříve zapamatovaným filtrem.
  if (wantsLinkedTxDetail()) {
    search.value = ''
    appliedSearch.value = ''
    statusFilter.value = ''
    postingFilter.value = ''
    documentFilters.setFromQuery('')
  }
  try {
    await load(true)
    if (!disposed && generation === linkedTxGeneration) await highlightLinkedTx()
  } catch (error) {
    if (!disposed && generation === linkedTxGeneration) toast.error(apiErrorMessage(error))
  }
}

async function focusLinkedTx(): Promise<void> {
  const generation = ++linkedTxGeneration
  bankActions.textDetail.value = null
  try {
    await highlightLinkedTx()
  } catch (error) {
    if (!disposed && generation === linkedTxGeneration) toast.error(apiErrorMessage(error))
  }
}

onMounted(() => { void loadLinkedStatement() })

// Router recykluje stránku výpisu i při navigaci uvnitř aplikačního panelu.
// Celé načtení jen při změně výpisu; jiný pohyb téhož výpisu se jen dohledá.
watch([() => route.params.id, () => route.query.tx, () => route.query.detail,
  () => supplierStore.currentSupplierId], () => {
  const sameStatement = statement.value !== null && linkedStatementKey === currentStatementKey()
  const filtersHideDetail = wantsLinkedTxDetail() && (statusFilter.value !== '' || postingFilter.value !== ''
    || appliedSearch.value !== '' || documentFilters.conditionCount.value > 0)
  if (sameStatement && !filtersHideDetail) void focusLinkedTx()
  else void loadLinkedStatement()
})

/** `?tx=` zvýrazní řádek; `&detail=1` navíc otevře jeho existující detail. */
async function highlightLinkedTx(): Promise<void> {
  const id = linkedTxId()
  if (id === null) return
  const generation = linkedTxGeneration
  const statementId = route.params.id
  const supplierId = supplierStore.currentSupplierId
  const detail = route.query.detail
  const isCurrent = () => !disposed && generation === linkedTxGeneration
    && statementId === route.params.id && supplierId === supplierStore.currentSupplierId
    && linkedTxId() === id && route.query.detail === detail
  let tx = statement.value?.transactions.find(tx => tx.id === id)
  while (!tx && txPage.value < txPages.value) {
    if (!isCurrent() || refreshing.value) return
    const previousPage = txPage.value
    await load(false)
    // Chyba či zneplatněný request nesmí vyvolat další hledání téže stránky.
    if (!isCurrent() || txPage.value <= previousPage) return
    tx = statement.value?.transactions.find(tx => tx.id === id)
  }
  // Střediskový filtr platí pro celou firmu, odkaz ho nemění: skrytý pohyb se dočte samostatně.
  if (!tx && detail === '1' && documentFilters.dimension.value?.ids.length) {
    const movement = await bankPostingApi.getMovement(id).catch(() => null)
    if (movement?.statement_id === Number(statementId)) tx = movement
  }
  await nextTick()
  if (!isCurrent() || !tx) return
  if (detail === '1') bankActions.textDetail.value = tx
  const row = [...paneDom.querySelectorAll<HTMLElement>(`[data-work-row="${id}"], [data-tx-id="${id}"]`)]
    .find(element => element.getClientRects().length > 0)
  if (!row) return
  row.scrollIntoView({ block: 'center', behavior: 'smooth' })
  row.classList.add('row-flash')
  setTimeout(() => row.classList.remove('row-flash'), 2000)
}

// Změna filtru stavu spárování → reset na 1. stránku (server-side filtr).
watch([statusFilter, postingFilter, appliedSearch, documentFilters.requestKey, txSort.sort, () => route.params.id, () => supplierStore.currentSupplierId], () => { loadGeneration++ }, { flush: 'sync' })
onUnmounted(() => { disposed = true; loadGeneration++; linkedTxGeneration++ })
watch([statusFilter, postingFilter, appliedSearch, documentFilters.requestKey, txSort.sort], () => {
  if (statement.value) load(true)
})

// --- Hledání a hromadné akce ---
let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(search, value => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => { appliedSearch.value = value.trim() }, 300)
})
onUnmounted(() => clearTimeout(searchTimer))
onMounted(() => { void loadBulkAvailability() })
watch(() => supplierStore.currentSupplierId, () => { void loadBulkAvailability() })

// --- PDF příloha (nahrání / smazání) ---
const uploadingPdf = ref(false)

async function onPdfSelected(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file || !statement.value) return
  uploadingPdf.value = true
  try {
    await bankApi.uploadPdf(statement.value.id, file)
    toast.success(t('bank.pdf_uploaded'))
    await load()
  } catch (err) {
    toast.error(apiErrorMessage(err, t('bank.pdf_upload_failed')))
  } finally {
    uploadingPdf.value = false
    if (input) input.value = ''
  }
}

async function onDeletePdf() {
  if (!statement.value) return
  if (!confirm(t('bank.pdf_delete_confirm'))) return
  try {
    await bankApi.deletePdf(statement.value.id)
    toast.success(t('bank.pdf_deleted'))
    await load()
  } catch (err) {
    toast.error(apiErrorMessage(err, t('bank.pdf_delete_failed')))
  }
}

// Stažení z banky jsou za jednou akcí, u účtu s feedem jich jsou za měsíc desítky.
// Prázdná se nenabízejí, duplicita je vždycky stažení s pohyby.
const bankDownloads = computed(() => statementDownloadsWithMovements(statement.value))
const bankDownloadsOpen = ref(false)
function openBankDownload(id: number) {
  bankDownloadsOpen.value = false
  void router.push({ name: 'bank-detail', params: { id } })
}

// Smazání avízo-výpisu (e-mailová avíza, iDoklad) smí každý s bankou k zápisu, kdo
// není klient — stejně jako backend. Backend ho odmítne, dokud na výpisu visí živě
// spárovaná položka (typicky před převzetím oficiálním výpisem); tlačítko je pak
// neaktivní s vysvětlením.
const deletingStatement = ref(false)
const noticeDeleteBlocked = computed(() => isVirtual.value && (statement.value?.matched_count ?? 0) > 0)
async function onDeleteStatement() {
  if (!statement.value) return
  if (!confirm(t(statement.value.api_evidence ? 'bank.statement_delete_evidence_confirm' : 'bank.statement_delete_confirm'))) return
  deletingStatement.value = true
  try {
    await bankApi.delete(statement.value.id)
    toast.success(t('bank.statement_deleted'))
    router.push({ name: 'bank-statements' })
  } catch (err) {
    toast.error(apiErrorMessage(err, t('bank.statement_delete_failed')))
  } finally {
    deletingStatement.value = false
  }
}

const rematching = ref(false)
async function rematchStatement() {
  if (!statement.value || rematching.value) return
  if (!confirm(t('bank.rematch_confirm'))) return
  rematching.value = true
  try {
    const r = await bankApi.rematch(statement.value.id)
    toast.success(t('bank.rematch_done', {
      matched: r.newly_matched,
      partial: r.newly_partial,
      remaining: r.still_unmatched,
    }))
    // Nahrazená avíza jsou samostatná zpráva: netýkají se párování, ale toho, že ze
    // seznamu zmizely duplicitní řádky - bez vysvětlení by to mátlo.
    if (r.superseded > 0) toast.info(t('bank.rematch_superseded', { count: r.superseded }))
    await load()
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('bank.rematch_failed')))
  } finally {
    rematching.value = false
  }
}

const pdfInput = ref<HTMLInputElement | null>(null)

// Zálohy z plateb (akce níž): stejná práva jako ruční párování a založení i vystavení faktury.
const advancesOpen = ref(false)
function onAdvancesDone() {
  void refreshTransactions()
}

/**
 * Akce nad výpisem pro sdílený ActionBar.
 *
 * Každé tlačítko si nese vlastní `loading`/`disabled` — tři nezávislé operace
 * (párování, nahrání PDF, mazání výpisu) můžou běžet každá zvlášť a sloučit je
 * do jednoho příznaku by zablokovalo i to, co běžet může.
 *
 * Stažení a nahrání PDF se navzájem vylučují stavem `has_pdf`, takže inline
 * trojice zůstává čitelná v obou případech.
 */
const statementActions = computed<ActionItem[]>(() => {
  const s = statement.value
  if (!s) return []
  return [
    {
      key: 'rematch',
      label: rematching.value ? t('bank.rematch_running') : t('bank.rematch'),
      icon: 'cycle',
      tier: 'primary',
      variant: 'primary',
      show: !auth.isClientRole && auth.canWrite('bank.match'),
      disabled: rematching.value,
      run: () => { void rematchStatement() },
    },
    {
      key: 'advances_from_payments',
      label: t('bank.advances_from_payments.action'),
      icon: 'doc',
      tier: 'overflow',
      show: !auth.isClientRole && auth.canWrite('bank.match') && auth.canWrite('invoices.create')
        && auth.canWrite('invoices.issue') && !isVirtual.value,
      title: t('bank.advances_from_payments.action_hint'),
      run: () => { advancesOpen.value = true },
    },
    { ...bulk.menuItem.value, show: bulkAvailable.value },
    { key: 'bank-bulk-link', label: t('bulk_actions.bank_link'), icon: 'table', tier: 'overflow', variant: 'primary',
      show: isDoubleEntry.value && !isVirtual.value && auth.canRead('accounting'), to: { name: 'accounting-posting-backfill' } },
    {
      key: 'unmatched_export',
      show: !auth.isClientRole,
      label: t('bank.unmatched_export.download'),
      icon: 'download',
      tier: 'overflow',
      run: () => { void downloadStatementFile(bankApi.unmatchedExportUrl(s.id), 'nesparovane-pohyby.xlsx') },
    },
    {
      key: 'unmatched_send',
      label: t('bank.unmatched_export.send'),
      icon: 'send',
      tier: 'overflow',
      variant: 'primary',
      show: !auth.isClientRole && auth.canWrite('bank'),
      loading: sendingUnmatched.value,
      disabled: sendingUnmatched.value,
      run: () => { void sendUnmatchedToClient() },
    },
    {
      key: 'gpc',
      label: 'GPC',
      icon: 'download',
      tier: 'secondary',
      show: statementHasGpc(s),
      disabled: !statementGpcUrl(s),
      disabledReason: t(`bank.balance_${s.balance_calculation?.status ?? 'unavailable'}`),
      title: t(statementGpcTitle(s)),
      run: () => { void downloadStatementFile(statementGpcUrl(s), 'vypis.gpc') },
    },
    {
      key: 'pdf',
      label: 'PDF',
      icon: 'download',
      tier: 'secondary',
      show: s.has_pdf,
      title: s.pdf_name ?? t('bank.download_pdf'),
      run: () => { void downloadStatementFile(bankApi.pdfUrl(s.id), s.pdf_name ?? 'vypis.pdf') },
    },
    ...(s.evidence_pdfs ?? []).map(pdf => ({
      key: `evidence_pdf_${pdf.id}`,
      label: t('bank.evidence_pdf', { name: pdf.pdf_name ?? String(pdf.id) }),
      icon: 'download' as const,
      tier: 'overflow' as const,
      run: () => { void downloadStatementFile(bankApi.pdfUrl(pdf.id), pdf.pdf_name ?? 'vypis.pdf') },
    })),
    {
      key: 'bank_downloads',
      label: t('bank.downloads_action', { count: bankDownloads.value.length }),
      icon: 'eye',
      tier: 'overflow',
      show: !auth.isClientRole && bankDownloads.value.length > 0,
      title: t('bank.downloads_hint'),
      run: () => { bankDownloadsOpen.value = true },
    },
    {
      key: 'pdf_upload',
      label: t('bank.pdf_upload'),
      icon: 'upload',
      tier: 'secondary',
      show: !auth.isClientRole && auth.canWrite('bank.import') && !s.has_pdf && !isVirtual.value,
      title: t('bank.pdf_upload_hint'),
      loading: uploadingPdf.value,
      run: () => pdfInput.value?.click(),
    },
    {
      key: 'pdf_delete',
      label: t('bank.pdf_delete'),
      icon: 'trash',
      tier: 'overflow',
      variant: 'danger',
      show: !auth.isClientRole && auth.canWrite('bank.import') && s.has_pdf,
      run: () => { void onDeletePdf() },
    },
    {
      key: 'statement_delete',
      label: t(s.api_evidence ? 'bank.statement_delete_evidence' : 'bank.statement_delete'),
      icon: 'trash',
      tier: 'advanced',
      variant: 'danger',
      show: !auth.isClientRole && (isVirtual.value ? auth.canWrite('bank') : auth.isCompanyAdminRole && s.api_evidence === true),
      title: t(s.api_evidence ? 'bank.statement_delete_evidence_hint' : 'bank.statement_delete_hint'),
      disabled: deletingStatement.value || noticeDeleteBlocked.value,
      disabledReason: noticeDeleteBlocked.value ? t('bank.statement_delete_has_matches') : undefined,
      loading: deletingStatement.value,
      run: () => { void onDeleteStatement() },
    },
  ]
})
useWindowRefresh(refreshTransactions)

// Telefon: souhrn výpisu ve dvou sloupcích a dlouhé vysvětlení zůstatku za „Podrobnosti".
const isPhone = useIsPhone()
const balanceDetailsOpen = ref(false)
const showBalanceDetails = computed(() => !isPhone.value || balanceDetailsOpen.value)
const { control: densityControl, density: documentDensity } = useDocumentDensity('bank-statement')
provide(bankAppearanceKey, densityControl)
</script>

<template>
  <AiAssistantContextModal v-if="assistantEntry" :entry="assistantEntry" @close="closeAssistant" />
  <div v-if="loading && !statement" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

  <div v-else-if="statement" :data-document-density="documentDensity">
    <RouterLink to="/bank" class="text-sm text-neutral-600 hover:text-neutral-900">{{ t('bank.back') }}</RouterLink>
    <h1 data-density-title class="text-2xl font-semibold mt-1 flex items-center gap-2 flex-wrap">
      <span v-if="statement.source === 'email_notice'" :title="t('bank.email_notice_hint')"
        class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
        {{ t('bank.email_notice_badge') }}
      </span>
      <span v-if="statement.source === 'idoklad'" :title="t('bank.idoklad_source_hint')"
        class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded bg-neutral-100 text-neutral-500 font-medium">
        {{ t('bank.idoklad_source_badge') }}
      </span>
      <span v-if="statement.source === 'email_notice'">{{ t('bank.email_notice_statement_title', { month: monthLabel(statement.statement_date) }) }}</span>
      <span v-else-if="statement.source === 'idoklad'">{{ t('bank.idoklad_statement_title', { month: monthLabel(statement.statement_date) }) }}</span>
      <span v-else>{{ t('bank.statement_title', { number: statement.statement_number, date: formatDate(statement.statement_date) }) }}</span>
    </h1>
    <p class="text-sm text-neutral-500 mt-0.5 flex items-center gap-1.5 flex-wrap">
      <span class="text-neutral-500">{{ t('bank.account') }}</span>
      <span class="font-mono font-semibold text-neutral-800">{{ formatAccountNumber(statement.account_number, statement.bank_code) }}</span>
      <span v-if="statement.account_label" class="text-neutral-400">— {{ statement.account_label }}</span>
      <span v-if="statement.currency" class="text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-700 font-medium">{{ statement.currency }}</span>
      <span>· {{ statement.file_name }}</span>
    </p>

    <!-- Import pohyby uložil, ale jejich zpracování (párování, zaúčtování) spadlo.
         Opakované nahrání souboru je nezpracuje, dokončí je jen přepárování výpisu. -->
    <div v-if="statement.processing_failed" role="alert" data-testid="statement-processing-failed"
      class="mt-4 flex flex-wrap items-start gap-3 rounded-lg border border-warning-200 bg-warning-50 px-4 py-3 text-sm">
      <svg class="w-5 h-5 text-warning-600 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
      <div class="flex-1 min-w-56">
        <div class="font-semibold text-warning-800">{{ t('bank.processing_failed_title') }}</div>
        <p class="text-neutral-700 mt-0.5">{{ t('bank.processing_failed_text', { count: statement.unprocessed_count ?? 0 }) }}</p>
        <p v-if="statement.processing_error" class="text-xs text-neutral-500 mt-1 break-words">{{ t('bank.processing_failed_error', { error: statement.processing_error }) }}</p>
      </div>
      <button v-if="!auth.isClientRole && auth.canWrite('bank.match')" type="button" data-testid="statement-processing-rematch"
        :class="btnFilled('warning')" class="whitespace-nowrap" :disabled="rematching" @click="rematchStatement">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
        {{ rematching ? t('bank.rematch_running') : t('bank.rematch') }}
      </button>
    </div>

    <!-- Měsíční avízo-výpis: disponibilní zůstatek z nejnovějšího avíza (nesou ho
         Creditas/Fio/RB) + součty příjmů/výdajů měsíce spočtené z transakcí. -->
    <div v-if="isVirtual && noticeSummary" data-density-grid class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3 md:gap-4 mt-4 mb-4 max-md:grid-cols-2 max-md:gap-2">
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.available_balance') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all font-semibold">
          {{ noticeSummary.balance !== null ? formatMoney(noticeSummary.balance, statement.currency ?? 'CZK') : '—' }}
        </div>
      </div>
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.available_balance_as_of') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all">
          {{ noticeSummary.balanceAt !== null ? formatDate(noticeSummary.balanceAt) : '—' }}
        </div>
      </div>
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.credit_total') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all text-success-600">+{{ formatMoney(noticeSummary.credit, statement.currency ?? 'CZK') }}</div>
      </div>
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.debit_total') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all text-danger-500">−{{ formatMoney(noticeSummary.debit, statement.currency ?? 'CZK') }}</div>
      </div>
    </div>

    <div v-else-if="!isVirtual" data-density-grid class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3 md:gap-4 mt-4 mb-4 max-md:grid-cols-2 max-md:gap-2">
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.prev_balance') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all">{{ openingBalance == null ? '-' : formatMoney(openingBalance, statement.currency ?? 'CZK') }}</div>
      </div>
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.curr_balance') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all font-semibold">{{ closingBalance == null ? '-' : formatMoney(closingBalance, statement.currency ?? 'CZK') }}</div>
      </div>
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.credit_total') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all text-success-600">+{{ formatMoney(confirmedPeriod?.credit ?? statement.credit_total, statement.currency ?? 'CZK') }}</div>
      </div>
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm max-md:p-2.5">
        <div class="text-xs text-neutral-500 uppercase max-md:text-[11px] max-md:leading-tight">{{ t('bank.debit_total') }}</div>
        <div class="text-lg font-mono max-md:text-sm max-md:break-all text-danger-500">−{{ formatMoney(Math.abs(confirmedPeriod?.debit ?? statement.debit_total), statement.currency ?? 'CZK') }}</div>
      </div>
    </div>

    <div v-if="statement.balance_calculation" data-density-card class="mt-4 mb-4 rounded-lg border border-neutral-200 bg-surface p-4 text-sm max-md:p-3" role="status">
      <div v-if="isPhone" class="flex items-start justify-between gap-2">
        <strong>{{ t(`bank.balance_${statement.balance_calculation.status}`) }}</strong>
        <button type="button" data-test="balance-details-toggle" :aria-expanded="balanceDetailsOpen"
          class="cursor-pointer shrink-0 min-h-10 px-2 -my-2 -mr-2 text-xs text-primary-600 inline-flex items-center"
          @click="balanceDetailsOpen = !balanceDetailsOpen">
          {{ balanceDetailsOpen ? t('bank.balance_details_hide') : t('bank.balance_details_show') }}
        </button>
      </div>
      <strong v-else>{{ t(`bank.balance_${statement.balance_calculation.status}`) }}</strong>
      <template v-if="isPhone && !balanceDetailsOpen">
        <p v-if="statement.balance_calculation.status === 'mismatch'" class="text-danger-600 mt-1" data-test="balance-difference-short">
          {{ t('bank.balance_difference_short', { amount: formatMoney(statement.balance_calculation.difference, statement.currency ?? 'CZK') }) }}
        </p>
        <p v-if="statement.balance_calculation.unexplained_difference" class="text-danger-600 mt-1" data-testid="balance-unexplained">
          {{ t('bank.balance_difference_short', { amount: formatMoney(statement.balance_calculation.unexplained_difference, statement.currency ?? 'CZK') }) }}
        </p>
      </template>
      <template v-if="showBalanceDetails">
      <p v-if="statement.balance_calculation.bank_statement_id" class="mt-1">
        <RouterLink :to="`/bank/${statement.balance_calculation.bank_statement_id}`" class="text-primary-600 underline">{{ t('bank.balance_bank_evidence') }}</RouterLink>
      </p>
      <p v-if="statement.balance_calculation.from" class="mt-1">
        {{ t('bank.balance_period', { from: formatDate(statement.balance_calculation.from), to: formatDate(statement.balance_calculation.to ?? ''), count: statement.balance_calculation.transaction_count }) }}
      </p>
      <p v-if="statement.balance_calculation.status === 'mismatch'" class="text-danger-600 mt-1">
        {{ t('bank.balance_difference', { amount: formatMoney(statement.balance_calculation.difference, statement.currency ?? 'CZK') }) }}
      </p>
      <!-- Zůstatek z bankovního avíza proti součtu evidovaných pohybů: rozdíl znamená
           nenačtený (nebo přebývající) pohyb a nesmí zůstat tichý. -->
      <p v-if="statement.balance_calculation.unexplained_difference" class="text-danger-600 mt-1" data-testid="balance-unexplained">
        {{ t('bank.balance_difference', { amount: formatMoney(statement.balance_calculation.unexplained_difference, statement.currency ?? 'CZK') }) }}
      </p>
      <p class="text-neutral-500 mt-1">{{ t('bank.gpc_calculated_hint') }}</p>
      </template>
    </div>

    <RuleHintBanner v-if="isDoubleEntry && hintTx && hintData" class="mt-4"
      :count="hintData.count" :tx="hintTx"
      :debit-account-code="hintData.debit" :credit-account-code="hintData.credit"
      @close="closeHint" @created="load" />

    <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm mt-4"
      :class="workTable ? 'overflow-hidden' : 'overflow-clip'">
      <header class="px-4 md:px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 flex flex-wrap items-center gap-2">
          {{ t('bank.transactions') }}
          ({{ txTotal }}<span v-if="activeFilterCount > 0"> / {{ statement.transaction_count }}</span>)
          <span v-if="isDoubleEntry && pendingPostingCount > 0"
            class="inline-flex items-center bg-warning-50 text-warning-600 rounded-full px-2 py-0.5 text-xs normal-case font-medium">
            {{ t('bank.posting.pending_chip', { count: pendingPostingCount }) }}
          </span>
          <span v-if="isVirtual && (statement.superseded_count ?? 0) > 0" data-testid="statement-superseded-chip"
            :title="t('bank.notice_superseded_hint')"
            class="inline-flex items-center bg-neutral-100 text-neutral-500 rounded-full px-2 py-0.5 text-xs normal-case font-medium">
            {{ t('bank.notice_superseded_chip', { count: statement.superseded_count }) }}
          </span>
        </h2>
        <FilterBar embedded collapsible inline-mobile-actions :active-count="activeFilterCount" class="relative w-full">
          <template #primary>
            <div class="relative min-w-48 flex-1 max-md:min-w-0 max-md:basis-full">
              <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400"
                fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" />
              </svg>
              <input v-model="search" type="search" maxlength="100" data-test="statement-search"
                :placeholder="t('bank.posting.search_placeholder')" :aria-label="t('bank.posting.search_placeholder')"
                class="h-9 w-full min-w-0 rounded-md border border-neutral-300 bg-surface pl-9 pr-3 text-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20" />
            </div>
          </template>
          <select v-model="statusFilter"
            :title="t('bank.filter_status')" :aria-label="t('bank.filter_status')"
            class="h-9 max-w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-700">
            <option value="">{{ t('bank.filter_all') }}</option>
            <option v-for="s in STATUS_OPTIONS" :key="s" :value="s">{{ statusLabel(s) }}</option>
          </select>
          <select v-if="isDoubleEntry" v-model="postingFilter"
            :title="t('bank.filter_posting')" :aria-label="t('bank.filter_posting')"
            class="h-9 max-w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-700">
            <option value="">{{ t('bank.filter_posting_all') }}</option>
            <option value="unposted">{{ t('bank.filter_posting_unposted') }}</option>
            <option value="posted">{{ t('bank.filter_posting_posted') }}</option>
          </select>
          <!-- Mobilní karty nemají hlavičku tabulky — řazení přes výběr. -->
          <BankTransactionSortSelect v-model="txSort.selectValue.value" class="max-w-full" :class="{ 'md:hidden': workTable }" :keys="txSort.keys" />
          <DocumentListFilterActions :controller="documentFilters" v-model:company-open="companyFilterOpen" />
          <template #actions>
            <SavedFiltersMenu :ctrl="saved" compact-mobile />
            <DocumentWorkMenu page="bank-statement" :work-columns="workColumns" compact-trigger :appearance="densityControl" :columns="txColumns" :table-mode="workTable"
              :current-mode="workView?.mode" @change="workView?.changeMode($event)" />
            <ActionBar :actions="statementActions" />
            <input ref="pdfInput" type="file" accept=".pdf,application/pdf" class="hidden" @change="onPdfSelected" />
          </template>
          <template #below>
            <DocumentListFilterPanel :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
              :show-actions="false" v-model:company-open="companyFilterOpen" />
          </template>
        </FilterBar>
      </header>
      <p v-if="!filteredTransactions.length" role="status" class="px-4 py-8 text-center text-sm text-neutral-500" data-test="statement-movements-empty">
        {{ t(activeFilterCount > 0 ? 'bank.statement_no_matching_movements' : 'bank.statement_no_movements') }}
      </p>
      <DocumentWorkView v-show="filteredTransactions.length > 0 || !workTable" ref="workView" page="bank-statement" :columns="workColumns" :get-rows="() => workRows" :loading="loading || workMovementLoading"
        :preferred-row-id="preferredWorkRowId" :next-page="txPage < txPages ? () => load(false) : undefined"
        :class="{ 'p-2 md:p-3': !workTable }" @table-mode="workTable = $event">
        <template #form="{ id }">
          <BankMovementWorkForm v-if="linkedWorkMovement?.id === id" :key="id" :transaction="linkedWorkMovement"
            :actions="bankActions" :ask-assistant="canAskAssistant ? askAboutTransaction : undefined" :is-double-entry="isDoubleEntry" :fallback-currency="statement.currency" in-statement
            @posted="onTxPosted" @changed="refreshTransactions" />
          <p v-else role="status" class="text-sm text-neutral-500">{{ t(workMovementLoading ? 'common.loading' : 'common.document_work.empty_form') }}</p>
        </template>
      </DocumentWorkView>
      <div v-show="workTable && filteredTransactions.length > 0">
      <!-- Desktop: tabulka -->
      <div ref="listBox" class="hidden md:block overflow-auto scrollbar-slim" @scroll.passive="onListScroll">
      <table v-column-labels="txColumns" class="w-full text-sm table-sticky-first">
        <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide sticky top-0 z-20 shadow-sm">
          <tr>
            <th v-if="showSelection" class="pl-3 py-2 w-6">
              <input type="checkbox" class="h-4 w-4 cursor-pointer" :checked="allLoadedSelected"
                :aria-label="t('common.select_all')" data-test="bank-select-all" @change="toggleAllLoaded" />
            </th>
            <template v-for="key in txColumnKeys" :key="key">
              <SortableTh v-if="BANK_TRANSACTION_COLUMN_SORT[key]" v-bind="columnDrag.headerAttrs(key)" reorderable
                :label="t(txColumnLabel(key))" :sort-key="BANK_TRANSACTION_COLUMN_SORT[key]!"
                :sort="txSort.sort.value" :align="key === 'amount' ? 'right' : 'left'" @toggle="txSort.toggle">
                <template v-if="BANK_TRANSACTION_COLUMN_FILTER[key]" #trailing><DocumentListColumnFilter :controller="documentFilters" :field="BANK_TRANSACTION_COLUMN_FILTER[key]!" /></template>
              </SortableTh>
              <th v-else scope="col" class="px-3 py-2 text-left font-medium whitespace-nowrap" v-bind="columnDrag.headerAttrs(key)">
                <ColumnDragHandle /> {{ t(txColumnLabel(key)) }}
                <DocumentListColumnFilter v-if="BANK_TRANSACTION_COLUMN_FILTER[key]" :controller="documentFilters" :field="BANK_TRANSACTION_COLUMN_FILTER[key]!" class="align-middle" />
              </th>
            </template>
            <th class="px-3 py-2 w-32" data-column-key="actions"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <BankTransactionRow v-for="tx in filteredTransactions" :key="tx.id" :filter-controller="documentFilters"
            :selectable="showSelection" :selection-disabled="selection.selectionDisabled(tx)" :selected="selectedIds.includes(tx.id)"
            layout="desktop" :tx="tx" :is-double-entry="isDoubleEntry" :columns="txColumnKeys"
            :fallback-currency="statement.currency" :show-counter-account="isDoubleEntry" :colspan="txColspan" :actions="bankActions" :ask-assistant="canAskAssistant ? askAboutTransaction : undefined"
            @posted="onTxPosted" @changed="refreshTransactions" @toggle-select="toggleSelected" />
        </tbody>
      </table>
      </div>

      <!-- Mobile: stack karet -->
      <div class="md:hidden divide-y divide-neutral-100">
        <BankTransactionRow v-for="tx in filteredTransactions" :key="`m-${tx.id}`"
          :selectable="showSelection" :selection-disabled="selection.selectionDisabled(tx)" :selected="selectedIds.includes(tx.id)"
          layout="mobile" :tx="tx" :is-double-entry="isDoubleEntry"
          :fallback-currency="statement.currency" :show-counter-account="isDoubleEntry" :actions="bankActions" :ask-assistant="canAskAssistant ? askAboutTransaction : undefined"
          @posted="onTxPosted" @changed="refreshTransactions" @toggle-select="toggleSelected" />
      </div>

      <div v-if="txPage < txPages" ref="loadMoreTarget" class="text-center border-t border-neutral-200 pointer-fine-hidden">
        <button @click="load(false)" :disabled="loadingMore || refreshing"
          class="cursor-pointer my-3 h-9 px-4 text-sm border border-neutral-300 rounded-md hover:bg-neutral-50 disabled:opacity-50">
          {{ loadingMore ? t('common.loading_more') : t('common.load_more') }}
        </button>
      </div>
      </div>
      <DocumentListFilterFooter v-if="workTable && txTotal > 0" v-model:expanded="summaryOpen" :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
        :context-key="documentInsightContext" :selected-ids="selectedIds" />
    </div>

    <BankMovementBulkActions v-if="workTable" :selection="selection" @changed="refreshTransactions" />

    <BankTransactionDialogs :actions="bankActions" :fallback-currency="statement.currency" :own-account="statement.account_number" :own-bank-code="statement.bank_code" />
    <BankMatchModal v-if="workTable" :actions="bankActions" :fallback-currency="statement.currency" />
    <BankCreatePurchaseModal :actions="bankActions" />
    <BankRequestDocModal :actions="bankActions" />
    <BankAdvancesFromPaymentsModal v-if="advancesOpen" :statement-id="statement.id" @close="advancesOpen = false" @done="onAdvancesDone" />

    <Modal v-if="bankDownloadsOpen" :title="t('bank.downloads_title')" width-class="max-w-lg" @close="bankDownloadsOpen = false">
      <p class="text-sm text-neutral-500 mb-3">{{ t('bank.downloads_hint') }}</p>
      <ul class="divide-y divide-neutral-200 max-h-96 overflow-y-auto" data-test="bank-downloads">
        <li v-for="source in bankDownloads" :key="source.id" class="py-2 flex items-center justify-between gap-3 text-sm">
          <span>
            {{ source.statement_date ? formatDate(source.statement_date) : '—' }}
            <span class="text-neutral-500">· {{ t('bank.downloads_movements', { count: source.transaction_count }) }}</span>
          </span>
          <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="openBankDownload(source.id)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
            {{ t('bank.downloads_open') }}
          </button>
        </li>
      </ul>
    </Modal>
  </div>
</template>

<style scoped>
:deep([data-work-row].row-flash),
:deep(div[data-tx-id].row-flash) {
  animation: row-flash 1.6s var(--ease-quiet) 1;
}
</style>
