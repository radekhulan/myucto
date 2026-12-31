<script setup lang="ts">
import AiAssistantContextButton from '@/components/ai/AiAssistantContextButton.vue'
import { ref, onMounted, reactive, computed, provide, watch, useId, nextTick, onBeforeUnmount } from 'vue'
import { createReusableTemplate } from '@vueuse/core'
import DocumentWorkView from '@/components/documents/DocumentWorkView.vue'
import DocumentListViewMenu from '@/components/documents/DocumentListViewMenu.vue'
import type { DocumentWorkRow } from '@/components/documents/documentWorkRows'
import { vatBreakdownText } from '@/utils/vatBreakdownText'
import { documentWorkId, documentWorkQuery } from '@/composables/documentAppearancePreferences'
import { useDocumentWorkRecord } from '@/composables/useDocumentWorkRecord'
import { documentWorkEditorKey, type DocumentWorkEditorHost } from '@/composables/useDocumentWorkEditor'
import ListLoadingSpinner from '@/components/ui/ListLoadingSpinner.vue'
import { useFillViewportHeight } from '@/composables/useFillViewportHeight'
import { useAdaptiveTableRows } from '@/composables/useAdaptiveTableRows'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import {
  accountingApi,
  type JournalEntry,
  type JournalEntryDetail,
  type AccountingPeriod,
  type ChartAccount,
  type JournalEntryPair,
  type JournalLine,
  type SaldoSettlementLine,
  type JournalFilters,
} from '@/api/accounting'
import { usePaneDom } from '@/composables/usePaneDom'
import { useDocumentListFilters, type DocumentListFilterParams, type FetchDocumentListInsights } from '@/composables/useDocumentListFilters'
import DocumentListFilterPanel from '@/components/document-list/DocumentListFilterPanel.vue'
import DocumentListFilterActions from '@/components/document-list/DocumentListFilterActions.vue'
import DocumentListFilterFooter from '@/components/document-list/DocumentListFilterFooter.vue'
import DocumentListColumnFilter from '@/components/document-list/DocumentListColumnFilter.vue'
import DocumentListCellFilter from '@/components/document-list/DocumentListCellFilter.vue'
import { requestSupplierId } from '@/workspace/supplierContext'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { hasFrameworkScope } from '@/security/frameworkScope'
import { useToast } from '@/composables/useToast'
import { formatDate, formatDateTime, formatMoney } from '@/composables/useFormat'
import SavedFiltersMenu from '@/components/ui/SavedFiltersMenu.vue'
import FilterBar, { type FilterChip } from '@/components/ui/FilterBar.vue'
import { useTableColors } from '@/composables/useTableColors'
import { useColumnDrag } from '@/composables/useColumnDrag'
import ColumnDragHandle from '@/components/ui/ColumnDragHandle.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { useDocumentWorkColumns } from '@/composables/useDocumentWorkColumns'
import { useScrollLoadMore } from '@/composables/useScrollLoadMore'
import { ensurePrefsLoaded } from '@/composables/useUserPrefs'
import { useSavedFilters, savedFilterTone, type SavedFilterTone } from '@/composables/useSavedFilters'
import type { SavedFilter } from '@/api/preferences'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { errorResponseData, responseFilename } from '@/utils/downloadFile'
import EmptyState from '@/components/ui/EmptyState.vue'
import AutomationBadge from '@/components/automation/AutomationBadge.vue'
import ActivationBanner from '@/components/settings/activation/ActivationBanner.vue'
import JournalSourceDrawer from '@/components/accounting/JournalSourceDrawer.vue'
import JournalEntryDetailPanel from '@/components/accounting/JournalEntryDetailPanel.vue'
import JournalPairsTable from '@/components/accounting/JournalPairsTable.vue'
import JournalDocumentPackage from '@/components/accounting/JournalDocumentPackage.vue'
import JournalEuroBalanceAction from '@/components/accounting/JournalEuroBalanceAction.vue'
import SaldoResidualDialog from '@/components/accounting/SaldoResidualDialog.vue'
import Modal from '@/components/ui/Modal.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import BulkActionBar from '@/components/ui/BulkActionBar.vue'
import BulkActionsDialog from '@/components/bulk/BulkActionsDialog.vue'
import { useListBulkActions } from '@/components/bulk/useListBulkActions'
import { useListKeyboard } from '@/composables/useListKeyboard'
import { journalListFilterParams } from '@/api/listQueries'
import { apiErrorText, hasAnySingle } from '@/utils/entryForm'
import { isEuroOtherItemBalanceAccount } from '@/utils/otherItemKind'
import LockedPeriodAckModal from '@/components/accounting/LockedPeriodAckModal.vue'
import { useLockedPeriodAck } from '@/composables/useLockedPeriodAck'
import { journalSourceLink, journalSourceRefLabel } from '@/utils/journalSourceLink'
import { compactJournalDescription, journalDescriptionWithFallback } from '@/utils/journalDescription'
import { findAccountingPeriod, fiscalPeriodLabel } from '@/utils/accountingPeriod'
import DateInput from '@/components/ui/DateInput.vue'
import DimensionReportFilters from '@/components/dimensions/DimensionReportFilters.vue'
import { dimensionFilterChip, dimensionValueIdsParam, parseDimensionValueIds } from '@/utils/dimensionFilter'
import VatBreakdownCell from '@/components/ui/VatBreakdownCell.vue'
import { useDimensions } from '@/composables/useDimensions'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import { journalSourceLabel } from '@/utils/codeLabel'

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const route = useRoute()
const router = useRouter()
const pageId = useId()
const paneDom = usePaneDom()
const workView = ref<InstanceType<typeof DocumentWorkView>>()
const workTable = ref(true)
const workSelection = computed(() => documentWorkId(route.query))
const preferredWorkEntryId = computed(() => entryIdFilter.value || expandedIds.value.at(-1))
const [DefineJournalDetail, ReuseJournalDetail] = createReusableTemplate<{ entry: JournalEntryDetail; appearanceInHeader?: boolean }>()
const tableEditors = new Set<Parameters<DocumentWorkEditorHost['attach']>[0]>()
provide(documentWorkEditorKey, {
  attach(editor) {
    tableEditors.add(editor)
    return () => { tableEditors.delete(editor) }
  },
  afterSave: () => {},
})
let removeTableGuard: (() => void) | undefined
onMounted(() => {
  removeTableGuard = router.beforeEach?.((to, from) => {
    if (!workTable.value
      || (to.path === from.path && !['split', 'form'].includes(documentWorkQuery(to.query).work_view ?? ''))) return true
    const editors = [...tableEditors]
    return !editors.some(editor => editor.busy())
      && (!editors.some(editor => editor.dirty()) || window.confirm(t('common.document_work.discard')))
  })
})
onBeforeUnmount(() => removeTableGuard?.())
let initialized = false
let disposed = false
let focusSeq = 0
let focusPending = false
onBeforeUnmount(() => { disposed = true; ++focusSeq; ++loadSeq })
const dims = useDimensions()
const { control: detailDensityControl, density: detailDensity, compact: compactDetail } = useDocumentDensity('journal-detail')
const companyFilterOpen = ref(false)
const documentFilters = useDocumentListFilters('journal')
const summaryOpen = ref(false)
const journalColumnFields: Readonly<Record<string, string>> = {
  date: 'entry_date', document_no: 'number', description: 'description', document_date: 'issued', amount: 'journal_amount',
  tax_date: 'tax', received_date: 'received', due_date: 'due', paid_date: 'paid_on', partner_name: 'partner', partner_ic: 'partner_ic',
  variable_symbol: 'variable_symbol', vendor_document_no: 'vendor_number', counterparty_account: 'counterparty_account', source: 'source', status: 'status',
  posted_at: 'posted_on', posted_by: 'created_by', created_at: 'created', debit_accounts: 'debit_account', credit_accounts: 'credit_account', dimensions: 'dimension',
}

const entries = ref<JournalEntry[]>([])
const periods = ref<AccountingPeriod[]>([])
const loading = ref(false)
const loadingMore = ref(false)
const loadMoreTarget = ref<HTMLElement | null>(null)

const page = ref(1)
const listBox = ref<HTMLElement | null>(null)
useAdaptiveTableRows(computed(() => listBox.value ? [listBox.value] : []))
useFillViewportHeight(listBox)

// Tabulka deníku je `w-max` a při užším okně se posouvá vodorovně; rozbalený detail (colspan přes
// celou tabulku) by pak byl široký jako celá tabulka a jeho pravá část (akce, částky) by zůstala
// mimo obrazovku. Detail proto drží šířku viditelné plochy a při posunu zůstává na místě.
// Pevná šířka je až na vnořeném divu: obal s nulovou vlastní šířkou (main.css, table-detail-row)
// nedovolí, aby detail ovlivnil šířku tabulky nebo rozdělení sloupců.
const listBoxWidth = ref(0)
let listBoxObserver: ResizeObserver | null = null
watch(listBox, el => {
  listBoxObserver?.disconnect()
  listBoxObserver = null
  if (!el) return
  listBoxWidth.value = el.clientWidth
  if (typeof ResizeObserver === 'undefined') return
  listBoxObserver = new ResizeObserver(() => { listBoxWidth.value = el.clientWidth })
  listBoxObserver.observe(el)
})
onBeforeUnmount(() => listBoxObserver?.disconnect())
/** Šířka obsahu detailu = viditelná plocha bez vnitřního odsazení buňky (px-3), nejvýš šířka buňky. */
const detailViewportStyle = computed(() => listBoxWidth.value > 48
  ? { position: 'sticky', left: '0.75rem', width: `${listBoxWidth.value - 24}px`, maxWidth: '100%' } as const
  : undefined)
const total = ref(0)
const perPage = ref(50)
const totalPages = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)))
function workCell(entry: JournalEntry, key: string): string {
  switch (key) {
    case 'date': return formatDate(entry.entry_date)
    case 'document_no': return entry.document_no || `#${entry.id}`
    case 'description': return entry.description || ''
    case 'source': return [sourceBadgeLabel(entry), journalSourceRefLabel(entry)].filter(Boolean).join(' ')
    case 'amount': return formatMoney(entry.amount ?? 0)
    case 'status': return t(entry.reversed_by ? 'accounting.journal.reversed_badge' : entry.posted_at ? 'accounting.journal.posted' : 'accounting.journal.draft')
    case 'vat_breakdown': return vatBreakdownText(entry.vat_breakdown, entry.source_currency || 'CZK')
    default: return extraValues(entry)[key] ?? ''
  }
}
const workRows = computed<DocumentWorkRow[]>(() => entries.value.map(entry => ({ id: entry.id, cell: key => workCell(entry, key) })))
useScrollLoadMore(loadMoreTarget, () => workTable.value && !loading.value && !loadingMore.value && page.value < totalPages.value, () => load(false))

const filters = reactive({
  document_no: '',
  period_id: '' as number | '',
  date_from: '',
  date_to: '',
  source_type: '' as '' | (typeof SOURCE_TYPES)[number],
  posted: '' as '' | 'posted' | 'draft',
  reversal: '' as '' | 'reversed' | 'reversal' | 'any' | 'none',
  automation: '' as '' | 'auto' | 'approved' | 'manual',
  // Featura D (audit 2026-07 follow-up) — fulltext + rozsah účtu/částky.
  q: '',
  account_from: '',
  account_to: '',
  amount_from: '' as number | '',
  amount_to: '' as number | '',
  // Nálezy noční kontroly integrity deníku (JournalIntegrityService). Backend si
  // seznam dotčených zápisů dopočítá naživo — proklik z dashboardu jinak umí
  // ukázat jen JEDEN zápis a u víc nálezů skončí na nefiltrovaném deníku.
  integrity: '' as '' | 'amount_mismatch',
  // Zápisy označené k ruční úpravě (M : N, které nejde rozdělit na dvojice); jen firmy s jednoduchou formou.
  pair_status: '' as '' | 'composite_mn',
  // Hodnota dimenze (Firma → Dimenze) včetně podřízených, stejně jako u sestav.
  dimension_value_ids: [] as number[],
  dimension_descendants: true,
})

// Účtová osnova pro našeptávání rozsahu účtu ve filtru. Datalist je stejný vzor,
// jaký používá editor zápisu — uživatel může dál psát i kód, který v osnově není
// (třeba zrušenou analytiku), filtr je textový rozsah, ne výběr z číselníku.
const accounts = ref<ChartAccount[]>([])
const activeAccounts = computed(() =>
  accounts.value.filter(a => a.is_active).sort((a, b) => a.account_code.localeCompare(b.account_code)))

function accountName(code: string): string {
  if (!code) return ''
  return accounts.value.find(a => a.account_code === code)?.name ?? ''
}

// Přeúčtování podle filtru jen pro jeden účet (rozsah od-do by na stránce přeúčtování nedával smysl).
const rebookLink = computed<RouteLocationRaw | null>(() => {
  const account = filters.account_from
  if (!account || (filters.account_to && filters.account_to !== account)) return null
  if (!auth.canWrite('accounting.journal.post')) return null
  const query: Record<string, string> = { from_account: account }
  if (filters.date_from) query.date_from = filters.date_from
  if (filters.date_to) query.date_to = filters.date_to
  return { name: 'accounting-journal-rebook', query }
})

const SOURCE_TYPES = [
  'manual', 'invoice', 'purchase_invoice', 'other_item', 'bank', 'gopay', 'cash',
  'depreciation', 'payroll', 'asset', 'asset_disposal', 'unit_charge',
  'closing', 'opening', 'fx_revaluation', 'stock',
  'offset', 'settlement', 'vat_clearing', 'card_settlement', 'card_writeoff',
] as const
// Předpis SVJ vzniká jen u SVJ; proklik z URL ho přijme i jinde, výběr ho nenabízí.
const supplierStore = useSupplierStore()
const sourceTypeOptions = computed(() => SOURCE_TYPES.filter(type =>
  type !== 'unit_charge' || hasFrameworkScope(supplierStore.currentSupplier, 'svj')))

// Drill-down z detailu dokladu (FV/PF): ?source_type=&source_id= → filtruje deník na
// zápis(y) přesně tohoto dokladu. Deep-link, ne uživatelský ovladač → mimo saved filters;
// jakmile uživatel sáhne na filtry, omezení se uvolní (viz applyFilters/resetFilters).
const sourceIdFilter = ref<number | ''>('')

// Totéž pro ?entry_id= — odskok na JEDEN konkrétní zápis. Dřív se místo filtru jen
// zúžilo datum na entry_date, takže se vedle hledaného zápisu vypsal celý ten den;
// u prokliku z nálezu integrity deníku to mate, protože nesouvisející zápisy vypadají
// jako součást nálezu.
const entryIdFilter = ref<number | ''>('')

/** Filtr seznamu tak, jak jde na `GET /accounting/journal` (bez stránkování, řazení a sloupců). */
function listFilters(options?: DocumentListFilterParams): JournalFilters {
  const documentQuery = documentFilters.queryParams(options)
  if (sourceIdFilter.value || entryIdFilter.value) {
    delete documentQuery.global_dimension_value_id
    delete documentQuery.global_dimension_descendants
  }
  return {
    ...documentQuery,
    document_no: filters.document_no || undefined,
    period_id: filters.period_id || undefined,
    date_from: filters.date_from || undefined,
    date_to: filters.date_to || undefined,
    source_type: filters.source_type || undefined,
    source_id: sourceIdFilter.value || undefined,
    entry_id: entryIdFilter.value || undefined,
    posted: filters.posted === '' ? undefined : filters.posted === 'posted',
    reversal: filters.reversal === '' ? undefined : filters.reversal,
    automation: filters.automation || undefined,
    q: filters.q || undefined,
    account_from: filters.account_from || undefined,
    account_to: filters.account_to || undefined,
    amount_from: filters.amount_from === '' ? undefined : Number(filters.amount_from),
    amount_to: filters.amount_to === '' ? undefined : Number(filters.amount_to),
    integrity: filters.integrity || undefined,
    pair_status: filters.pair_status || undefined,
    dimension_value_id: dimensionValueIdsParam(filters.dimension_value_ids),
    dimension_descendants: filters.dimension_descendants,
  }
}

// ── Výběr řádků a hromadné akce ────────────────────────────────────────────
const appliedListFilters = ref<JournalFilters | null>(null)
const fetchDocumentInsights: FetchDocumentListInsights = options => {
  const request = { ...appliedListFilters.value, ...options, page: 1, per_page: 1 }
  if (request.source_id || request.entry_id) {
    delete request.global_dimension_value_id
    delete request.global_dimension_descendants
  }
  return accountingApi.listJournal(request).then(result => result.insights)
}
const documentInsightContext = computed(() => JSON.stringify([requestSupplierId(), appliedListFilters.value]))
const selectedIds = ref<number[]>([])
const bulk = useListBulkActions({
  target: 'journal_entry',
  selectedIds,
  listQuery: () => journalListFilterParams(listFilters()),
  total,
})
// Zaškrtávátka v seznamu slouží jen hromadným akcím, proto se ukážou až po jejich zapnutí
// v „…" a seznam jinak zůstane čistý.
const bulkMode = ref(false)
const bulkActive = computed(() => bulk.canUse.value && bulkMode.value)
const selectionActive = computed(() => bulkActive.value || summaryOpen.value)
function setBulkMode(on: boolean) {
  bulkMode.value = on
  if (!on && !summaryOpen.value) selectedIds.value = []
}
watch(selectionActive, active => { if (!active) selectedIds.value = [] })
const headerActions = computed<ActionItem[]>(() => [
  {
    key: 'document-list',
    label: t('accounting.journal.document_list'),
    icon: 'clipboardCheck',
    tier: 'overflow',
    variant: 'primary',
    disabled: exporting.value,
    run: openDocumentList,
  },
  {
    key: 'bulk-mode',
    label: t(bulkMode.value ? 'accounting.journal.bulk_mode_off' : 'accounting.journal.bulk_mode_on'),
    icon: bulkMode.value ? 'x' : 'check',
    tier: 'overflow',
    variant: 'neutral',
    show: bulk.canUse.value,
    run: async () => {
      if (!bulkMode.value && !workTable.value) await workView.value?.changeMode('table')
      if (workTable.value) setBulkMode(!bulkMode.value)
    },
  },
  { ...bulk.menuItem.value, show: bulkActive.value },
])
const allLoadedSelected = computed(() => entries.value.length > 0 && entries.value.every(e => selectedIds.value.includes(e.id)))
function toggleSelected(id: number) {
  selectedIds.value = selectedIds.value.includes(id)
    ? selectedIds.value.filter(x => x !== id)
    : [...selectedIds.value, id]
}
function toggleAllLoaded() {
  selectedIds.value = allLoadedSelected.value ? [] : entries.value.map(e => e.id)
}
async function onBulkChanged() {
  collapseAll()
  await load()
}

let loadSeq = 0
let loadedAdvancedKey = ''
watch(documentFilters.requestKey, key => {
  if (initialized && key !== loadedAdvancedKey && !focusPending) applyFilters()
})
async function load(reset = true): Promise<boolean> {
  if (!reset && (loading.value || loadingMore.value || page.value >= totalPages.value)) return false
  const seq = ++loadSeq
  loadedAdvancedKey = documentFilters.requestKey.value
  const supplierId = requestSupplierId()
  if (reset) {
    loading.value = true
    loadingMore.value = false
    page.value = 1
  } else {
    loadingMore.value = true
    page.value++
  }
  const requestFilters = listFilters()
  try {
    const r = await accountingApi.listJournal({
      page: page.value,
      ...requestFilters,
      sort_key: tbl.sort.value?.key,
      sort_dir: tbl.sort.value?.dir,
      include_vat_breakdown: showsColumn('vat_breakdown'),
      include_posting_accounts: showsColumn('debit_accounts') || showsColumn('credit_accounts'),
      include_dimensions: showsColumn('dimensions'),
      include_notes: showsColumn('note'),
      include_documents: showsColumn('documents'),
    })
    if (seq !== loadSeq || disposed || supplierId !== requestSupplierId()) return false
    entries.value = reset ? r.items : [...entries.value, ...r.items]
    if (reset) {
      selectedIds.value = []
      appliedListFilters.value = requestFilters
    }
    total.value = r.total
    perPage.value = r.per_page
    return true
  } catch (e: any) {
    if (seq === loadSeq && !disposed && supplierId === requestSupplierId()) {
      if (!reset) page.value--
      // Neplatný filtr (např. rozsah účtů 6 až 5) vrací server jako 422 s hláškou.
      toast.error(e?.response?.data?.error?.message || t('common.error'))
    }
    return false
  } finally {
    if (seq === loadSeq && !disposed && supplierId === requestSupplierId()) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

function applyFilters() {
  ++focusSeq
  focusPending = false
  // Uživatel sáhl na filtry → uvolni drill-down omezení na konkrétní doklad i zápis.
  sourceIdFilter.value = ''
  entryIdFilter.value = ''
  page.value = 1
  syncFiltersToUrl()
  load()
}

function onPeriodChange() {
  const period = findAccountingPeriod(periods.value, filters.period_id)
  if (period) {
    filters.date_from = period.starts_on
    filters.date_to = period.ends_on
  } else {
    filters.date_from = ''
    filters.date_to = ''
  }
  applyFilters()
}
function resetFilters() {
  documentFilters.setFromQuery(null)
  filters.document_no = ''
  filters.period_id = ''
  filters.date_from = ''
  filters.date_to = ''
  filters.source_type = ''
  filters.posted = ''
  filters.reversal = ''
  filters.automation = ''
  filters.q = ''
  filters.account_from = ''
  filters.account_to = ''
  filters.amount_from = ''
  filters.amount_to = ''
  filters.integrity = ''
  filters.pair_status = ''
  filters.dimension_value_ids = []
  filters.dimension_descendants = true
  sourceIdFilter.value = ''
  entryIdFilter.value = ''
  applyFilters()
}

function onDimensionValues(valueIds: number[]) {
  filters.dimension_value_ids = valueIds
  applyFilters()
}
function onDimensionDescendants(value: boolean) {
  filters.dimension_descendants = value
  applyFilters()
}

function buildQuery(): Record<string, string> {
  const q: Record<string, string> = {}
  if (filters.document_no) q.document_no = filters.document_no
  if (filters.period_id !== '') q.period_id = String(filters.period_id)
  if (filters.date_from) q.date_from = filters.date_from
  if (filters.date_to) q.date_to = filters.date_to
  if (filters.source_type) q.source_type = filters.source_type
  if (filters.posted) q.posted = filters.posted
  if (filters.reversal) q.reversal = filters.reversal
  if (filters.automation) q.automation = filters.automation
  if (filters.q) q.q = filters.q
  if (filters.account_from) q.account_from = filters.account_from
  if (filters.account_to) q.account_to = filters.account_to
  if (filters.amount_from !== '') q.amount_from = String(filters.amount_from)
  if (filters.amount_to !== '') q.amount_to = String(filters.amount_to)
  if (filters.integrity) q.integrity = filters.integrity
  if (filters.pair_status) q.pair_status = filters.pair_status
  if (filters.dimension_value_ids.length > 0) {
    q.dimension_value_id = dimensionValueIdsParam(filters.dimension_value_ids) as string
    if (!filters.dimension_descendants) q.dimension_descendants = '0'
  }
  if (documentFilters.serialized.value) q.advanced_filter = documentFilters.serialized.value
  return q
}

/**
 * Aplikované filtry se zrcadlí do URL. Nejde jen o sdílitelný odkaz: bez query
 * v adrese je klik na „Účetní deník" v menu navigace na TOTOŽNOU cestu, kterou
 * router vůbec neprovede — stránka se nepřekreslí a filtry zůstanou viset.
 * S query je to skutečná změna adresy a `route.query` watcher níž filtry vyčistí.
 */
let suppressUrlSync = false
function syncFiltersToUrl() {
  if (suppressUrlSync) return
  void router.replace({ query: { ...buildQuery(), ...documentWorkQuery(route.query) } })
}

function hydrateFilters(q: Record<string, unknown>) {
  documentFilters.setFromQuery(q.advanced_filter)
  const value = (key: string) => typeof q[key] === 'string' ? q[key] : ''
  const numberValue = (key: string): number | '' => {
    const parsed = Number(value(key))
    return value(key) !== '' && Number.isFinite(parsed) ? parsed : ''
  }
  filters.document_no = value('document_no')
  const periodId = numberValue('period_id')
  filters.period_id = periodId !== '' && periodId > 0 ? periodId : ''
  filters.date_from = value('date_from')
  filters.date_to = value('date_to')
  filters.source_type = (SOURCE_TYPES as readonly string[]).includes(value('source_type'))
    ? (value('source_type') as typeof filters.source_type) : ''
  const posted = value('posted')
  filters.posted = posted === 'posted' || posted === '1'
    ? 'posted'
    : (posted === 'draft' || posted === '0' ? 'draft' : '')
  const reversal = value('reversal')
  filters.reversal = (['reversed', 'reversal', 'any', 'none'] as const)
    .includes(reversal as never) ? reversal as typeof filters.reversal : ''
  const automation = value('automation')
  filters.automation = automation === 'auto' || automation === 'approved' || automation === 'manual'
    ? automation : ''
  filters.q = value('q')
  filters.account_from = value('account_from')
  filters.account_to = value('account_to')
  filters.amount_from = numberValue('amount_from')
  filters.amount_to = numberValue('amount_to')
  filters.integrity = value('integrity') === 'amount_mismatch' ? 'amount_mismatch' : ''
  filters.pair_status = value('pair_status') === 'composite_mn' ? 'composite_mn' : ''
  filters.dimension_value_ids = parseDimensionValueIds(value('dimension_value_id'))
  filters.dimension_descendants = value('dimension_descendants') !== '0'
}

function applyQueryToPage(q: Record<string, string>) {
  // Uložený filtr přepisuje URL sám — sync i reset watcher se na ten jeden tick uspí,
  // ať se nepřepíšou navzájem (prázdný uložený filtr by se jinak vyhodnotil jako
  // „klik z menu" a hned se zase zrušil).
  suppressUrlSync = true
  setTimeout(() => { suppressUrlSync = false }, 0)
  void router.replace({ query: { ...q, ...documentWorkQuery(route.query) } })
  hydrateFilters(q)
  applyFilters()
}

/** Je nastavený aspoň jeden filtr (včetně drill-downu z jiné stránky)? */
function hasActiveFilters(): boolean {
  return Object.keys(buildQuery()).length > 0
    || sourceIdFilter.value !== '' || entryIdFilter.value !== ''
}

// Počet aktivních filtrů pro odznáček na tlačítku „Filtry" — stejný vzor jako u faktur.
const activeFilterCount = computed(() => {
  let n = 0
  if (filters.document_no) n++
  if (filters.period_id !== '') n++
  if (filters.date_from || filters.date_to) n++
  if (filters.source_type) n++
  if (filters.posted) n++
  if (filters.reversal) n++
  if (filters.automation) n++
  if (filters.q) n++
  if (filters.account_from || filters.account_to) n++
  if (filters.amount_from !== '' || filters.amount_to !== '') n++
  if (filters.integrity) n++
  if (filters.pair_status) n++
  if (filters.dimension_value_ids.length > 0) n++
  return n
})

/**
 * Aktivní filtry jako odstranitelné chipy — stejný vzor jako u vydaných i přijatých
 * faktur (FilterBar `chips`). Drill-down (`sourceIdFilter`/`entryIdFilter`) chip
 * nedostává schválně, ruší se přes „Zrušit filtry" jako dosud.
 */
const filterChips = computed<FilterChip[]>(() => {
  const chips: FilterChip[] = []
  if (filters.document_no) chips.push({ key: 'document_no', label: t('accounting.journal.filter_document_no'), value: filters.document_no })
  if (filters.period_id !== '') {
    const p = periods.value.find(x => x.id === filters.period_id)
    if (p) chips.push({ key: 'period', value: fiscalPeriodLabel(p.fiscal_year) })
  }
  if (filters.date_from || filters.date_to) {
    chips.push({ key: 'dates', value: `${filters.date_from ? formatDate(filters.date_from) : '…'} – ${filters.date_to ? formatDate(filters.date_to) : '…'}` })
  }
  if (filters.source_type) chips.push({ key: 'source_type', value: sourceLabel(filters.source_type) })
  if (filters.posted) chips.push({ key: 'posted', value: filters.posted === 'posted' ? t('accounting.journal.posted') : t('accounting.journal.draft') })
  if (filters.reversal) chips.push({ key: 'reversal', value: t(`accounting.journal.reversal_${filters.reversal}`) })
  if (filters.automation) chips.push({ key: 'automation', value: t(`automation.origin_${filters.automation}`) })
  if (filters.q) chips.push({ key: 'q', label: t('accounting.journal.filter_q'), value: filters.q })
  if (filters.account_from || filters.account_to) {
    chips.push({ key: 'account_range', label: t('accounting.journal.filter_account_from'), value: `${filters.account_from || '…'} – ${filters.account_to || '…'}` })
  }
  if (filters.amount_from !== '' || filters.amount_to !== '') {
    chips.push({ key: 'amount_range', label: t('accounting.journal.filter_amount_from'), value: `${filters.amount_from !== '' ? filters.amount_from : '…'} – ${filters.amount_to !== '' ? filters.amount_to : '…'}` })
  }
  if (filters.integrity) chips.push({ key: 'integrity', value: t('accounting.journal.filter_integrity') })
  if (filters.pair_status) chips.push({ key: 'pair_status', value: t('accounting.pairs.filter_mn') })
  if (filters.dimension_value_ids.length > 0) {
    chips.push({ key: 'dimension', ...dimensionFilterChip(dims, filters.dimension_value_ids, filters.dimension_descendants, t) })
  }
  return chips
})

function clearFilter(key: string) {
  switch (key) {
    case 'document_no': filters.document_no = ''; break
    case 'period': filters.period_id = ''; break
    case 'dates': filters.date_from = ''; filters.date_to = ''; break
    case 'source_type': filters.source_type = ''; break
    case 'posted': filters.posted = ''; break
    case 'reversal': filters.reversal = ''; break
    case 'automation': filters.automation = ''; break
    case 'q': filters.q = ''; break
    case 'account_range': filters.account_from = ''; filters.account_to = ''; break
    case 'amount_range': filters.amount_from = ''; filters.amount_to = ''; break
    case 'integrity': filters.integrity = ''; break
    case 'pair_status': filters.pair_status = ''; break
    case 'dimension': filters.dimension_value_ids = []; filters.dimension_descendants = true; break
  }
  applyFilters()
}

// Klik na „Účetní deník" v menu vede na cestu BEZ query — a to je jediný signál,
// podle kterého se dá poznat od navigace s drill-downem (`?entry_id=`, `?source_id=`)
// nebo z uloženého filtru. Prázdná query tedy znamená „chci čistý deník".
watch(() => route.query, (q) => {
  if (suppressUrlSync || Object.keys(q).length > 0 || !hasActiveFilters()) return
  suppressUrlSync = true
  resetFilters()
  setTimeout(() => { suppressUrlSync = false }, 0)
})

/**
 * Deep-link `?entry_id=` při navigaci na TUTÉŽ routu. `onMounted` se v takovém
 * případě znovu nespustí, takže bez tohohle watcheru by odkaz mířící z deníku do
 * deníku jen přepsal adresu a jinak neudělal nic.
 */
watch([() => route.query.entry_id, () => route.query.source_type, () => route.query.source_id], async ([raw]) => {
  const pending = focusPending
  focusPending = false
  ++focusSeq
  if (!initialized) return
  const id = Number(raw || 0)
  sourceDrawerEntryId.value = null
  if (Number.isSafeInteger(id) && id > 0) {
    if ((pending || id !== entryIdFilter.value) && !await focusEntry(id)) toast.error(t('common.error'))
    return
  }
  const sourceId = Number(route.query.source_id || 0)
  if ((Number.isSafeInteger(sourceId) && sourceId > 0) || entryIdFilter.value !== '' || sourceIdFilter.value !== '' || pending) {
    hydrateFilters(route.query)
    entryIdFilter.value = ''
    sourceIdFilter.value = Number.isSafeInteger(sourceId) && sourceId > 0 ? sourceId : ''
    collapseAll()
    await load()
  }
}, { flush: 'sync' })

const COLUMNS: ColumnDef[] = [
  { key: 'date', labelKey: 'accounting.journal.entry_date', required: true },
  { key: 'document_no', labelKey: 'accounting.journal.document_no' },
  { key: 'document_date', labelKey: 'accounting.journal.col_document_date', defaultHidden: true },
  { key: 'tax_date', labelKey: 'accounting.journal.col_tax_date', defaultHidden: true },
  { key: 'received_date', labelKey: 'accounting.journal.col_received_date', defaultHidden: true },
  { key: 'due_date', labelKey: 'accounting.journal.col_due_date', defaultHidden: true },
  { key: 'paid_date', labelKey: 'accounting.journal.col_paid_date', defaultHidden: true },
  { key: 'description', labelKey: 'accounting.journal.description', required: true },
  { key: 'partner_name', labelKey: 'accounting.journal.col_partner' },
  { key: 'partner_ic', labelKey: 'accounting.journal.col_partner_ic', defaultHidden: true },
  { key: 'variable_symbol', labelKey: 'accounting.journal.col_variable_symbol' },
  { key: 'vendor_document_no', labelKey: 'accounting.journal.col_vendor_document_no', defaultHidden: true },
  { key: 'counterparty_account', labelKey: 'accounting.journal.col_counterparty_account', defaultHidden: true },
  { key: 'source', labelKey: 'accounting.journal.source_col' },
  { key: 'amount', labelKey: 'accounting.journal.col_amount' },
  { key: 'status', labelKey: 'accounting.journal.status_col', defaultHidden: true },
  { key: 'posted_at', labelKey: 'accounting.journal.col_posted_at', defaultHidden: true },
  { key: 'posted_by', labelKey: 'accounting.journal.col_posted_by', defaultHidden: true },
  { key: 'entry_id', labelKey: 'accounting.journal.col_entry_id', defaultHidden: true },
  { key: 'created_at', labelKey: 'accounting.journal.created_at', defaultHidden: true },
  { key: 'updated_at', labelKey: 'accounting.journal.col_updated_at', defaultHidden: true },
  { key: 'vat_breakdown', labelKey: 'invoice.col_vat_breakdown', defaultHidden: true },
  { key: 'debit_accounts', labelKey: 'accounting.journal.col_debit_accounts' },
  { key: 'credit_accounts', labelKey: 'accounting.journal.col_credit_accounts' },
  { key: 'note', labelKey: 'accounting.journal.col_note', defaultHidden: true },
  { key: 'documents', labelKey: 'accounting.journal.col_documents', defaultHidden: true },
  { key: 'dimensions', labelKey: 'dimensions.title', defaultHidden: true, available: () => dims.enabled.value },
]
const tbl = useTablePrefs('journal', COLUMNS)
const workColumns = useDocumentWorkColumns('journal', tbl, ['date', 'document_no', 'description', 'amount'], 'description')
/** Údaj potřebuje tabulka nebo seznam vedle formuláře. */
const showsColumn = (key: string) => tbl.isVisible(key) || workColumns.isVisible(key)
const colors = useTableColors('journal')
const columnDrag = useColumnDrag(tbl)
const COLUMN_PRESETS = [
  { key: 'default', labelKey: 'common.columns_preset_default', visibleKeys: null, columnLabels: false },
  { key: 'accounting', labelKey: 'common.columns_preset_accounting', visibleKeys: ['date', 'tax_date', 'document_no', 'vendor_document_no', 'description', 'partner_name', 'partner_ic', 'variable_symbol', 'due_date', 'source', 'amount', 'status', 'vat_breakdown', 'debit_accounts', 'credit_accounts'] },
  { key: 'complete', labelKey: 'common.columns_preset_full', visibleKeys: COLUMNS.map(c => c.key) },
]
function onListScroll(event: Event) {
  const el = event.currentTarget as HTMLElement
  if (el.scrollTop + el.clientHeight >= el.scrollHeight - 240
    && !loading.value && !loadingMore.value && page.value < totalPages.value) void load(false)
}
watch(['vat_breakdown', 'debit_accounts', 'credit_accounts', 'dimensions', 'note', 'documents'].map(key => () => showsColumn(key)),
  () => { if (entries.value.length) void load() })
function postingAccounts(entry: JournalEntry, side: 'debit' | 'credit'): string {
  return [...new Set(entry.posting_lines?.filter(line => line.side === side).map(line => line.account_code) ?? [])].join(', ') || '—'
}
/** Údaje prvotního dokladu dopočítané v listu; podle nich server neřadí. */
const DOCUMENT_FACT_KEYS = ['partner_name', 'partner_ic', 'variable_symbol', 'vendor_document_no', 'counterparty_account', 'tax_date', 'received_date', 'due_date', 'paid_date'] as const
type DocumentFactKey = typeof DOCUMENT_FACT_KEYS[number]
const DOCUMENT_FACT_DATES = new Set<string>(['tax_date', 'received_date', 'due_date', 'paid_date'])
const DOCUMENT_FACT_MONO = new Set<string>(['partner_ic', 'variable_symbol', 'vendor_document_no', 'counterparty_account'])
function isDocumentFact(key: string): key is DocumentFactKey {
  return (DOCUMENT_FACT_KEYS as readonly string[]).includes(key)
}
function documentFact(entry: JournalEntry, key: DocumentFactKey): string {
  const value = entry[key]
  if (!value) return '—'
  return DOCUMENT_FACT_DATES.has(key) ? formatDate(value) : value
}
function extraValues(entry: JournalEntry): Record<string, string> {
  return {
    ...Object.fromEntries(DOCUMENT_FACT_KEYS.map(k => [k, documentFact(entry, k)])),
    document_date: entry.document_date ? formatDate(entry.document_date) : '—',
    posted_at: entry.posted_at ? formatDate(entry.posted_at) : '—',
    posted_by: entry.posted_by_name || '—',
    entry_id: String(entry.id),
    created_at: formatDateTime(entry.created_at),
    updated_at: formatDateTime(entry.updated_at),
    debit_accounts: postingAccounts(entry, 'debit'),
    credit_accounts: postingAccounts(entry, 'credit'),
    dimensions: entry.dimension_labels?.join(' · ') || '—',
    note: entry.note_preview || '—',
    documents: entry.document_count ? String(entry.document_count) : '—',
  }
}
function mobileExtraFields(entry: JournalEntry): Array<{ key: string; label: string; value: string }> {
  const values = extraValues(entry)
  return tbl.orderedColumns.value.filter(c => (c.defaultHidden || isDocumentFact(c.key)) && c.key !== 'vat_breakdown' && c.key !== 'status' && tbl.isVisible(c.key))
    .map(c => ({ key: c.key, label: t(c.labelKey), value: values[c.key] ?? '—' }))
}
function onSortToggle(key: string) {
  tbl.toggleSort(key)
  page.value = 1
  load()
}
function clearSort() {
  tbl.clearSort()
  page.value = 1
  load()
}
const saved = useSavedFilters('journal', { getQuery: buildQuery, applyQuery: applyQueryToPage })
const visibleColCount = computed(() => 2 + tbl.columns.filter(c => tbl.isVisible(c.key)).length)

/**
 * Řádek pohledů = uložené filtry vytažené z dropdownu do záložek nad seznamem.
 * Stejný vzor jako u vydaných faktur (InvoiceList.vue) — tečka barvou napovídá
 * povahu pohledu, aniž by účetní musel klikat, aby zjistil, co pohled dělá.
 */
const VIEW_DOT_CLASS: Record<SavedFilterTone, string> = {
  danger:  'bg-danger-500',
  warning: 'bg-warning-500',
  success: 'bg-success-500',
  neutral: 'bg-neutral-300',
}
function viewDotClass(f: SavedFilter): string {
  return VIEW_DOT_CLASS[savedFilterTone(f.payload)]
}
function onViewClick(f: SavedFilter) {
  if (saved.activeId.value === f.id) saved.clearActive()
  else saved.apply(f)
}

// ── Export PDF/XLSX (audit 2026-07) — respektuje AKTUÁLNĚ aplikované filtry ────
const exporting = ref(false)
function exportQueryParams(): Record<string, string | number> {
  return journalListFilterParams(listFilters())
}

async function exportFile(format: 'pdf' | 'xlsx') {
  exporting.value = true
  try {
    const r = await accountingApi.exportReport('/accounting/reports/journal/export', { ...exportQueryParams(), format })
    downloadBlob(r.data as unknown as Blob, `ucetni-denik.${format}`)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    exporting.value = false
  }
}
// ── Soupiska dokladů (#356): aktuální filtr + povinný rozsah účtů (výchozí nákladové) ──
// Rozsah účtů soupisky je samostatný (`line_account_*`): filtr Deníku včetně jeho rozsahu
// a hledání podle kódu účtu jde na server beze změny, takže soupiska bere tytéž zápisy.
const documentList = reactive({ open: false, from: '', to: '', error: '' })
const documentListFrom = ref<HTMLInputElement | null>(null)
function openDocumentList() {
  const fromFilter = filters.account_from !== '' && filters.account_to !== ''
  Object.assign(documentList, {
    open: true,
    from: fromFilter ? filters.account_from : '5',
    to: fromFilter ? filters.account_to : '5',
    error: '',
  })
  nextTick(() => documentListFrom.value?.focus())
}
// Výběr soupisky: tentýž filtr jako seznam (journalListFilterParams), aby soupiska i balíček
// podkladů braly přesně zápisy z obrazovky. Bez rozsahu účtů vrací null a ukáže chybu.
function documentListParams(): Record<string, unknown> | null {
  documentList.error = ''
  if (!documentList.from.trim() || !documentList.to.trim()) {
    documentList.error = t('accounting.journal.document_list_range_required')
    return null
  }
  return {
    ...journalListFilterParams(listFilters()),
    line_account_from: documentList.from.trim(),
    line_account_to: documentList.to.trim(),
  }
}
async function downloadDocumentList() {
  const params = documentListParams()
  if (params === null) return
  exporting.value = true
  try {
    const r = await accountingApi.exportReport('/accounting/reports/journal/document-list', { ...params, format: 'xlsx' })
    // Název se serveru nese období; bez něj by se soupisky za různá období přepisovaly.
    downloadBlob(r.data as unknown as Blob, responseFilename(r.headers?.['content-disposition'], 'soupiska-dokladu.xlsx'))
    documentList.open = false
  } catch (e: any) {
    documentList.error = (await errorResponseData(e))?.error?.message || t('common.error')
  } finally {
    exporting.value = false
  }
}
function downloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  document.body.appendChild(a); a.click(); a.remove()
  URL.revokeObjectURL(url)
}

onMounted(async () => {
  await Promise.all([
    ensurePrefsLoaded(),
    accountingApi.listPeriods().then(result => { periods.value = result }).catch(() => { periods.value = [] }),
  ])
  // Prvky dvojic (filtr M : N) se ukazují jen firmě, která někdy zapnula jednoduchý zápis.
  accountingApi.getEntryForm().then(v => { hasSingleForm.value = hasAnySingle(v.history) }).catch(() => { hasSingleForm.value = false })
  // Osnova jen pro našeptávání filtru — výpadek nesmí zabránit načtení deníku.
  accountingApi.listAccounts().then(v => { accounts.value = v }).catch(() => { accounts.value = [] })
  // Číselník dimenzí pro popisek chipu filtru; při vypnutých dimenzích nic nenačte.
  dims.load().catch(() => { /* chip ukáže #id */ })
  if (disposed) return
  hydrateFilters(route.query)
  initialized = true
  const qSourceId = Number(route.query.source_id || 0)
  if (Number.isSafeInteger(qSourceId) && qSourceId > 0) sourceIdFilter.value = qSourceId
  const entryId = Number(route.query.entry_id || 0)
  // Neexistující/cizí zápis → pokračuje běžné načtení.
  if (Number.isSafeInteger(entryId) && entryId > 0 && await focusEntry(entryId)) return
  if (Object.keys(route.query).length === 0 && await saved.applyDefaultIfAny()) return
  await load()
})

const hasSingleForm = ref(false)

// ── Dvojice jednoduchého zápisu: storno a přeúčtování vybraných dvojic ─────
// Akce visí na výběru dvojic v tabulce dvojic (JournalPairsTable + ActionBar). Server rozhoduje
// o pravidlech (zámky, mzdy 409); tady se akce jen neukazují tam, kde je jisté, že nepůjdou:
// protizápis, stornovaný zápis, mzdy. U dokladů (faktury, banka, pokladna ...) jen přeúčtování,
// čisté storno dvojice jen u ručních a interních zápisů (jinak by zápis nesedel s dokladem).
const pairSelection = ref<Record<number, number[]>>({})
const pairBusy = ref(false)
const repostPairDialog = reactive({ open: false, entry: null as JournalEntryDetail | null, pair: null as JournalEntryPair | null,
  debit: '', credit: '', text: '', date: '', saving: false, error: '' })

function selectedPairs(entryId: number): number[] { return pairSelection.value[entryId] ?? [] }
function setSelectedPairs(entryId: number, nos: number[]) { pairSelection.value = { ...pairSelection.value, [entryId]: nos } }
function entryHasPairs(d: JournalEntryDetail): boolean { return (d.pairs?.length ?? 0) > 0 }
function pairsEditable(d: JournalEntryDetail): boolean {
  return auth.canWrite('accounting') && entryHasPairs(d) && !d.reversed_by && !d.reverses_entry_id
    && !d.source_type.startsWith('payroll')
}
function pairsDisabled(d: JournalEntryDetail): number[] {
  return (d.pairs ?? []).filter(p => p.reversed_by_entry_id).map(p => p.pair_no)
}
function pairActions(d: JournalEntryDetail): ActionItem[] {
  const picked = selectedPairs(d.id)
  const canPureReverse = d.source_type === 'manual' || !!d.internal_document
  return [
    {
      key: 'pair-repost', label: t('accounting.pairs.action_repost'), icon: 'edit', tier: 'primary', variant: 'warning',
      show: pairsEditable(d), disabled: picked.length !== 1 || pairBusy.value,
      disabledReason: picked.length === 1 ? undefined : t('accounting.pairs.repost_pick_one'),
      run: () => openRepostPair(d),
    },
    {
      key: 'pair-reverse', label: t('accounting.pairs.action_reverse'), icon: 'uturn', tier: 'secondary', variant: 'danger',
      show: pairsEditable(d) && canPureReverse, disabled: picked.length === 0 || pairBusy.value,
      disabledReason: picked.length === 0 ? t('accounting.pairs.reverse_pick_some') : undefined,
      run: () => reversePairs(d),
    },
  ]
}

/** Čeká na potvrzení stylovaným dialogem (místo nativního confirm()). */
const reversePairsConfirm = reactive({ open: false, entry: null as JournalEntryDetail | null, nos: [] as number[] })

function reversePairs(d: JournalEntryDetail) {
  const nos = selectedPairs(d.id)
  if (nos.length === 0) return
  Object.assign(reversePairsConfirm, { open: true, entry: d, nos })
}

async function confirmReversePairs() {
  const d = reversePairsConfirm.entry
  const nos = reversePairsConfirm.nos
  reversePairsConfirm.open = false
  if (!d || nos.length === 0) return
  pairBusy.value = true
  try {
    const created = await accountingApi.reversePairs(d.id, { pair_nos: nos })
    toast.success(t('accounting.pairs.reversed', { id: created.id }))
    pairSelection.value = { ...pairSelection.value, [d.id]: [] }
    collapseAll()
    await load()
  } catch (e) {
    toast.error(apiErrorText(e, t))
  } finally {
    pairBusy.value = false
  }
}

function openRepostPair(d: JournalEntryDetail) {
  const pair = (d.pairs ?? []).find(p => p.pair_no === selectedPairs(d.id)[0]) ?? null
  if (!pair) return
  Object.assign(repostPairDialog, {
    open: true, entry: d, pair, debit: pair.debit_account_code, credit: pair.credit_account_code,
    text: pair.line_text ?? '', date: '', saving: false, error: '',
  })
}

async function submitRepostPair() {
  const d = repostPairDialog.entry
  const pair = repostPairDialog.pair
  if (!d || !pair) return
  repostPairDialog.error = ''
  if (!repostPairDialog.debit.trim()) { repostPairDialog.error = t('accounting.error.pair_missing_debit_account'); return }
  if (!repostPairDialog.credit.trim()) { repostPairDialog.error = t('accounting.error.pair_missing_credit_account'); return }
  if (repostPairDialog.debit.trim() === repostPairDialog.credit.trim()) { repostPairDialog.error = t('accounting.error.pair_same_account'); return }
  repostPairDialog.saving = true
  try {
    const result = await accountingApi.repostPair(d.id, pair.pair_no, {
      debit_account_code: repostPairDialog.debit.trim(),
      credit_account_code: repostPairDialog.credit.trim(),
      ...(repostPairDialog.text.trim() ? { line_text: repostPairDialog.text.trim() } : {}),
      ...(repostPairDialog.date ? { entry_date: repostPairDialog.date } : {}),
    })
    toast.success(t(['in_place', 'tax_neutral', 'correction_entry'].includes(result.mode)
      ? `accounting.pairs.repost_done_${result.mode}` : 'accounting.pairs.repost_done'))
    repostPairDialog.open = false
    pairSelection.value = { ...pairSelection.value, [d.id]: [] }
    collapseAll()
    await load()
  } catch (e) {
    repostPairDialog.error = apiErrorText(e, t)
  } finally {
    repostPairDialog.saving = false
  }
}

// ── Expand / detail ────────────────────────────────────────────────────────
// Rozbalených zápisů může být VÍC najednou: účetní typicky porovnává doklad s jeho
// úhradou nebo se stornem, a akordeon, který při otevření druhého zavřel první,
// znamenal skákání nahoru a dolů. Detaily se drží per ID a při přechodu na jinou
// stránku (nebo po zásahu, který data mění) se zahodí.
const expandedIds = ref<number[]>([])
const details = ref<Record<number, JournalEntryDetail>>({})
const detailLoadingIds = ref<number[]>([])
const { record: workEntry, pending: workEntryLoading, refresh: refreshWorkEntry } = useDocumentWorkRecord(
  computed(() => Object.values(details.value)),
  async id => reactive(await accountingApi.getEntry(id)),
  () => requestSupplierId() ?? '',
)

const euroBalance = ref<{ line: SaldoSettlementLine; accountName: string; supplierId: string } | null>(null)
const adoptedEuroBalances = ref<Record<number, number>>({})
const canAdoptEuro = computed(() => auth.canWrite('accounting.journal.write') && auth.canWrite('other_items'))
watch(() => supplierStore.currentSupplierId, () => {
  euroBalance.value = null
  adoptedEuroBalances.value = {}
})

function canAdoptEuroLine(entry: JournalEntryDetail, line: JournalLine): boolean {
  return canAdoptEuro.value && !!entry.posted_at && !entry.reversed_by && !entry.reverses_entry_id
    && (entry.source_type === 'manual' || entry.source_type === 'opening')
    && !line.is_red_storno && line.currency_code === 'EUR'
    && isEuroOtherItemBalanceAccount(line.account_code)
    && Number(line.amount) > 0 && Number(line.amount_foreign) > 0 && Number(line.fx_rate) > 0
}

function euroLinesInPair(entry: JournalEntryDetail, pairNo: number): JournalLine[] {
  const pair = entry.pairs?.find(p => p.pair_no === pairNo)
  if (!pair || pair.is_red_storno || pair.reversed_by_entry_id) return []
  return entry.lines.filter(line => (line.id === pair.debit_line_id || line.id === pair.credit_line_id)
    && canAdoptEuroLine(entry, line))
}

function openEuroBalance(entry: JournalEntryDetail, line: JournalLine) {
  const supplierId = requestSupplierId()
  if (supplierId == null || !canAdoptEuroLine(entry, line) || adoptedEuroBalances.value[line.id]) return
  const amount = Number(line.amount)
  euroBalance.value = {
    supplierId,
    accountName: line.account_name ?? '',
    line: {
      line_id: line.id, entry_id: entry.id, line_no: line.line_no, account_id: line.account_id,
      account_code: line.account_code ?? '', side: line.side, entry_date: entry.entry_date,
      document_no: entry.document_no, description: line.line_text || entry.description,
      line_amount: amount, free_amount: amount, currency_code: 'EUR',
      amount_foreign: Number(line.amount_foreign), fx_rate: Number(line.fx_rate),
      links: [], amount_match: false, doc_match: false, partner_match: false,
    },
  }
}

function onEuroBalanceAdopted(itemId: number) {
  const balance = euroBalance.value
  euroBalance.value = null
  if (!balance || balance.supplierId !== requestSupplierId()) return
  adoptedEuroBalances.value[balance.line.line_id] = itemId
  onLinksChanged(balance.line.entry_id)
}

function isExpanded(id: number): boolean { return expandedIds.value.includes(id) }
function isDetailLoading(id: number): boolean { return detailLoadingIds.value.includes(id) }

function collapseAll() {
  pairSelection.value = {}
  expandedIds.value = []
  details.value = {}
  detailLoadingIds.value = []
  refreshWorkEntry()
}

async function toggleExpand(entry: JournalEntry) {
  if (isExpanded(entry.id)) {
    expandedIds.value = expandedIds.value.filter(id => id !== entry.id)
    delete details.value[entry.id]
    return
  }
  expandedIds.value = [...expandedIds.value, entry.id]
  detailLoadingIds.value = [...detailLoadingIds.value, entry.id]
  try {
    details.value = { ...details.value, [entry.id]: await accountingApi.getEntry(entry.id) }
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
    expandedIds.value = expandedIds.value.filter(id => id !== entry.id)
  } finally {
    detailLoadingIds.value = detailLoadingIds.value.filter(id => id !== entry.id)
  }
}

// Pohyb po zápisech klávesnicí (šipky, j/k), Enter rozbalí detail, x označí zápis
// pro hromadné akce, jsou-li zapnuté.
const { activeIndex } = useListKeyboard({
  enabled: () => workTable.value,
  count: () => entries.value.length,
  open: (i) => { const e = entries.value[i]; if (e) void toggleExpand(e) },
  toggle: (i) => { const e = entries.value[i]; if (e && selectionActive.value) toggleSelected(e.id) },
  clear: () => { selectedIds.value = [] },
})
function onRowClick(entry: JournalEntry, index: number) {
  activeIndex.value = index
  void toggleExpand(entry)
}

// ── Drawer se zdrojovým dokladem ───────────────────────────────────────────
// Akordeon (řádky, historie, přílohy, poznámky) zůstává; drawer je navíc a visí
// na ikoně ve sloupci ZDROJ. Drží se ID ZÁPISU, ne source_type/source_id.
const sourceDrawerEntryId = ref<number | null>(null)

function openSourceDrawer(entry: JournalEntry) {
  sourceDrawerEntryId.value = entry.id
}

async function reverse(entry: JournalEntryDetail) {
  if (!confirm(t('accounting.journal.reverse_confirm', { id: entry.id }))) return
  try {
    await accountingApi.reverseEntry(entry.id)
    toast.success(t('accounting.journal.reversed'))
    collapseAll()
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}

// Uzamčené datum (po podání přiznání) tlačítko neskrývá — server vrátí varování,
// které účetní potvrdí ({@link LockedPeriodAckModal}). Zavřené období ano.
const lockedAck = useLockedPeriodAck()

function canDeleteEntry(entry: JournalEntryDetail): boolean {
  if (entry.reversed_by || entry.reverses_entry_id) return false
  if (!['manual', 'invoice', 'purchase_invoice', 'bank', 'depreciation', 'vat_clearing', 'other_item'].includes(entry.source_type)) return false
  if (entry.source_type === 'other_item' && (!auth.canWrite('other_items') || !auth.canWrite('accounting.journal.post'))) return false
  if (entry.source_type !== 'manual' && !entry.source_id) return false
  return periods.value.find(period => period.id === entry.period_id)?.status === 'open'
}

async function deleteEntry(entry: JournalEntryDetail) {
  const confirmKey = entry.source_type === 'other_item'
    ? 'accounting.journal.delete_other_item_confirm'
    : entry.source_type === 'depreciation'
    ? 'accounting.journal.delete_depreciation_confirm'
    : entry.source_type === 'bank'
      ? 'accounting.journal.delete_bank_confirm'
      : entry.source_type === 'manual'
        ? 'accounting.journal.delete_manual_confirm'
        : 'accounting.journal.delete_confirm'
  if (!confirm(t(confirmKey, { id: entry.id }))) return
  try {
    if (await lockedAck.run(ack => accountingApi.deleteEntry(entry.id, ack)) === null) return
    const successKey = entry.source_type === 'depreciation'
      ? 'accounting.journal.depreciation_deleted'
      : entry.source_type === 'bank'
        ? 'accounting.journal.bank_deleted'
        : entry.source_type === 'manual'
          ? 'accounting.journal.manual_deleted'
          : 'accounting.journal.deleted'
    toast.success(t(successKey))
    await reloadAfterRemoval(entry.id)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}

// Přeúčtování zápis přepíše na místě, nebo ho stornuje a přidá nový — v obou
// případech se seznam i rozbalené detaily musí načíst znovu.
async function onReposted() {
  collapseAll()
  await load()
}

/**
 * Stornovaný zápis i jeho protizápis jdou z deníku odstranit úplně, dokud je období
 * otevřené. Obě strany se vzájemně ruší, takže se smazáním nezmění žádný zůstatek ani
 * výkaz — v deníku jen zmizí dvojice, která tam nikdy neměla být (typicky duplicitní
 * bankovní pohyb). Období protizápisu ověřuje server; tady se řídíme obdobím zápisu,
 * protože storno vzniká k témuž datu.
 */
function canDeletePair(entry: JournalEntryDetail): boolean {
  if (!entry.reversed_by) return false
  if (!['manual', 'invoice', 'purchase_invoice', 'bank', 'vat_clearing'].includes(entry.source_type)) return false
  return periods.value.find(period => period.id === entry.period_id)?.status === 'open'
}

async function deleteEntryPair(entry: JournalEntryDetail) {
  if (!confirm(t('accounting.journal.delete_pair_confirm', { id: entry.id, reversal: entry.reversed_by ?? 0 }))) return
  try {
    if (await lockedAck.run(ack => accountingApi.deleteEntryReversalPair(entry.id, ack)) === null) return
    toast.success(t('accounting.journal.pair_deleted'))
    await reloadAfterRemoval(entry.id)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}

/** Sync editovaného description zpět do řádku listu i do detailu (Epic F7). */
function onDescriptionUpdated(entryId: number, description: string, rowVersion: number) {
  const d = details.value[entryId] ?? (workEntry.value?.id === entryId ? workEntry.value : null)
  if (d) {
    d.description = description
    d.row_version = rowVersion
  }
  const row = entries.value.find(e => e.id === entryId)
  if (row) { row.description = description; row.row_version = rowVersion }
}

/**
 * Vazby na doklady se změnily. Panel „Souvisí" i odznak ve sloupci Zdroj z nich
 * čtou, takže se překreslí panel (bump verze v `:key`) a rovnou se rozsvítí
 * odznak — jinak by seznam tvrdil „bez vazby" u zápisu, který ji právě dostal.
 */
const relatedVersion = ref<Record<number, number>>({})
function onLinksChanged(entryId: number) {
  relatedVersion.value = { ...relatedVersion.value, [entryId]: (relatedVersion.value[entryId] ?? 0) + 1 }
  void accountingApi.getJournalRelated(entryId)
    .then(r => {
      const row = entries.value.find(e => e.id === entryId)
      if (row) row.has_related = r.items.length > 0
    })
    .catch(() => { /* odznak zůstane, jak byl — doplňková informace */ })
}

/**
 * Odskok na JEDEN konkrétní zápis v rámci téže stránky — společná cesta pro
 * deep-link `?entry_id=`, proklik na stornující zápis i proklik z panelu „Souvisí".
 *
 * Kolizní filtry se ruší schválně: hledaný zápis by jimi nemusel projít a proklik
 * by navenek „nefungoval". Omezení dělá `entry_id`, datum se nastavuje jen jako
 * viditelný kontext (uživatel hned vidí, kde v čase je), takže se vedle hledaného
 * zápisu neukážou nesouvisející zápisy z téhož dne.
 *
 * @returns false, když zápis neexistuje nebo patří jinému tenantovi; překonaný
 * požadavek vrací true, aby už nespouštěl náhradní načtení ani chybovou hlášku.
 */
async function focusEntry(entryId: number): Promise<boolean> {
  const seq = ++focusSeq
  focusPending = true
  const supplierId = requestSupplierId()
  const current = () => !disposed && seq === focusSeq && supplierId === requestSupplierId()
  ++loadSeq
  loading.value = true
  entryIdFilter.value = ''
  collapseAll()
  let d: JournalEntryDetail
  try {
    d = await accountingApi.getEntry(entryId)
  } catch {
    if (!current()) return true
    focusPending = false
    loading.value = false
    return false
  }
  if (!current()) return true
  documentFilters.setFromQuery(null)
  filters.document_no = ''
  filters.period_id = ''
  filters.source_type = ''
  filters.posted = ''
  filters.reversal = ''
  filters.automation = ''
  filters.q = ''
  filters.account_from = ''
  filters.account_to = ''
  filters.amount_from = ''
  filters.amount_to = ''
  filters.integrity = ''
  filters.pair_status = ''
  filters.dimension_value_ids = []
  filters.dimension_descendants = true
  sourceIdFilter.value = ''
  entryIdFilter.value = entryId
  filters.date_from = d.entry_date
  filters.date_to = d.entry_date
  page.value = 1
  const loaded = await load()
  if (!current()) return true
  focusPending = false
  if (!loaded || !entries.value.some(entry => entry.id === entryId)) return false
  // Proklik na konkrétní zápis ho ukáže rozbalený sám, ostatní k němu nepatří.
  expandedIds.value = [entryId]
  details.value = { [entryId]: d }
  detailLoadingIds.value = []
  await nextTick()
  if (!current()) return true
  const target = [...paneDom.querySelectorAll<HTMLElement>(`[data-journal-entry="${entryId}"]`)]
    .find(el => el.getClientRects().length > 0)
  target?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' })
  return true
}

/** Proklik na stornující zápis. */
async function openReversal(id: number) {
  if (!workTable.value) { await selectWorkEntry(id); return }
  if (!await focusEntry(id)) toast.error(t('common.error'))
}

async function selectWorkEntry(id: number | null, replace = false) {
  const view = workView.value?.mode
  if (!view || view === 'table') return
  const destination = id === null ? undefined : String(id)
  if (route.query.work_document === destination) return
  const location = { query: { ...route.query, work_view: view, work_document: destination } }
  const failure = await (replace ? router.replace(location) : router.push(location))
  if (!failure) sourceDrawerEntryId.value = null
}

async function reloadAfterRemoval(id: number) {
  collapseAll()
  if (await load() && workSelection.value === id) {
    await selectWorkEntry(entries.value[0]?.id ?? null, true)
  }
}

/**
 * Proklik z panelu „Souvisí" na zaúčtování protějšku. Drawer se zavírá — jinak by
 * zůstal viset přes výsledek a odskok by nebyl vidět.
 */
async function onFocusEntry(entryId: number) {
  if (!workTable.value) { await selectWorkEntry(entryId); return }
  sourceDrawerEntryId.value = null
  const seq = focusSeq + 1
  if (!await focusEntry(entryId)) {
    toast.error(t('common.error'))
    return
  }
  if (seq !== focusSeq || disposed) return
  // Adresa musí odpovídat tomu, co je vidět (sdílitelný odkaz, zpětné tlačítko).
  void router.replace({ query: { entry_id: String(entryId), ...documentWorkQuery(route.query) } })
}

function sourceLabel(type: string): string {
  return journalSourceLabel(t, type)
}
/** Štítek s číslem dokladu stačí se zkratkou typu (FV, PF); plný název je v tooltipu. */
function sourceBadgeLabel(entry: JournalEntry): string {
  const key = `accounting.journal.source_short.${entry.source_type}`
  const short = entry.source_ref ? t(key) : key
  return short === key ? sourceLabel(entry.source_type) : short
}
/** Popis v seznamu bez údajů, které ukazují zapnuté sloupce (Doklad, Zdroj, Firma, VS). */
function listDescription(entry: JournalEntry): string {
  return journalDescriptionWithFallback(
    compactJournalDescription(entry.description, entry.description_parts, key => tbl.isVisible(key)),
    entry,
  )
}

/**
 * Cíl drill-down odkazu na zdrojový doklad. Mapování source_type → routa je sdílené
 * s opisem účtu a rozpadem měsíce v hlavní knize (utils/journalSourceLink.ts) —
 * dokud žilo jen tady, vedla z opisu účtu proklikem jen faktura.
 */
function sourceLink(entry: JournalEntry): RouteLocationRaw | null {
  if (entry.source_type === 'other_item' && !auth.canRead('other_items')) return null
  return journalSourceLink(entry)
}

function entryRange(entry: JournalEntryDetail): { from: string; to: string } {
  const period = periods.value.find(item => item.id === entry.period_id)
  const year = entry.entry_date.slice(0, 4)
  return {
    from: filters.date_from || period?.starts_on || `${year}-01-01`,
    to: filters.date_to || period?.ends_on || `${year}-12-31`,
  }
}
</script>

<template>
  <div>
    <ActivationBanner />
    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('accounting.journal.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">
          {{ t('accounting.journal.subtitle') }}
          <span v-if="!loading && total > 0" class="ml-2 whitespace-nowrap">· {{ t('common.loaded_count', { loaded: entries.length, total }) }}</span>
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" :disabled="exporting" :class="btnOutline('primary')" @click="exportFile('pdf')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          {{ t('accounting.journal.export_pdf') }}
        </button>
        <button type="button" :disabled="exporting" :class="btnOutline('primary')" @click="exportFile('xlsx')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          {{ t('accounting.journal.export_xlsx') }}
        </button>
        <RouterLink v-if="rebookLink" :to="rebookLink" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="journal-rebook-by-filter">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
          {{ t('accounting.journal.rebook_by_filter') }}
        </RouterLink>
        <ActionBar :actions="headerActions" data-test="journal-more-actions" />
        <RouterLink v-if="auth.canWrite('accounting.journal.write') || auth.isDemo" to="/accounting/journal/new" :class="btnFilled('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('accounting.journal.new') }}
        </RouterLink>
      </div>
    </div>

    <!-- Řádek pohledů. Bez jediného uloženého pohledu se nevykresluje vůbec —
         osamocené „Vše" nad seznamem nic neříká a jen ubírá výšku. -->
    <div
      v-if="saved.filters.value.length"
      role="tablist"
      :aria-label="t('common.saved_views')"
      class="mb-3 flex items-center gap-1.5 overflow-x-auto pb-1"
    >
      <button
        type="button"
        role="tab"
        :aria-selected="saved.activeId.value === null"
        @click="saved.clearActive()"
        class="cursor-pointer shrink-0 h-8 px-3 inline-flex items-center rounded-full border text-sm transition-colors"
        :class="saved.activeId.value === null
          ? 'border-primary-300 bg-primary-50 text-primary-700 font-medium'
          : 'border-neutral-200 text-neutral-600 hover:bg-neutral-50'"
      >{{ t('common.saved_view_all') }}</button>

      <button
        v-for="f in saved.filters.value"
        :key="f.id"
        type="button"
        role="tab"
        :aria-selected="saved.activeId.value === f.id"
        :title="saved.activeId.value === f.id ? t('common.saved_view_clear') : f.name"
        @click="onViewClick(f)"
        class="cursor-pointer shrink-0 max-w-56 h-8 px-3 inline-flex items-center gap-1.5 rounded-full border text-sm transition-colors"
        :class="saved.activeId.value === f.id
          ? 'border-primary-300 bg-primary-50 text-primary-700 font-medium'
          : 'border-neutral-200 text-neutral-600 hover:bg-neutral-50'"
      >
        <span class="shrink-0 w-1.5 h-1.5 rounded-full" :class="viewDotClass(f)" aria-hidden="true"></span>
        <span class="truncate">{{ f.name }}</span>
      </button>
    </div>

    <!-- Filtry -->
    <FilterBar
      :active-count="activeFilterCount + documentFilters.conditionCount.value + Number(Boolean(documentFilters.dimension.value?.ids.length))"
      collapsible
      class="relative"
      :chips="filterChips"
      @clear="clearFilter"
      @clear-all="resetFilters"
    >
      <!-- Hledání zůstává viditelné i se sbalenými filtry — je to nejpoužívanější
           prvek lišty a schovat ho za „Filtry" znamená dvě kliknutí na každé hledání. -->
      <template #primary>
        <div class="relative min-w-56 flex-1 max-md:min-w-0 max-md:basis-full">
          <svg class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-neutral-400"
            fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11a6 6 0 1 1-12 0 6 6 0 0 1 12 0z" />
          </svg>
          <input v-model.trim="filters.q" type="search" @keyup.enter="applyFilters" @search="applyFilters"
            :aria-label="t('accounting.journal.filter_q')"
            :placeholder="t('accounting.journal.filter_q_placeholder')"
            class="w-full h-9 pl-9 pr-3 border border-neutral-300 rounded-md text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
        </div>
      </template>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-7 gap-3">
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_document_no') }}</label>
          <input v-model.trim="filters.document_no" type="search" @keyup.enter="applyFilters" @search="applyFilters"
            :placeholder="t('accounting.journal.filter_document_no_placeholder')"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_period') }}</label>
          <select v-model="filters.period_id" @change="onPeriodChange"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('common.all') }}</option>
            <option v-for="p in periods" :key="p.id" :value="p.id">{{ fiscalPeriodLabel(p.fiscal_year) }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_date_from') }}</label>
          <DateInput v-model="filters.date_from" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_date_to') }}</label>
          <DateInput v-model="filters.date_to" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_source') }}</label>
          <select v-model="filters.source_type" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('common.all') }}</option>
            <option v-for="s in sourceTypeOptions" :key="s" :value="s">{{ sourceLabel(s) }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_posted') }}</label>
          <select v-model="filters.posted" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('common.all') }}</option>
            <option value="posted">{{ t('accounting.journal.posted') }}</option>
            <option value="draft">{{ t('accounting.journal.draft') }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_reversal') }}</label>
          <select v-model="filters.reversal" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('common.all') }}</option>
            <option value="reversed">{{ t('accounting.journal.reversal_reversed') }}</option>
            <option value="reversal">{{ t('accounting.journal.reversal_reversal') }}</option>
            <option value="any">{{ t('accounting.journal.reversal_any') }}</option>
            <option value="none">{{ t('accounting.journal.reversal_none') }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('automation.journal_origin') }}</label>
          <select v-model="filters.automation" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('automation.origin_all') }}</option>
            <option value="auto">{{ t('automation.origin_auto') }}</option>
            <option value="approved">{{ t('automation.origin_approved') }}</option>
            <option value="manual">{{ t('automation.origin_manual') }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_integrity') }}</label>
          <select v-model="filters.integrity" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('common.all') }}</option>
            <option value="amount_mismatch">{{ t('accounting.journal.filter_integrity_amount_mismatch') }}</option>
          </select>
        </div>
        <div v-if="hasSingleForm">
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.pairs.filter_status') }}</label>
          <select v-model="filters.pair_status" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="">{{ t('common.all') }}</option>
            <option value="composite_mn">{{ t('accounting.pairs.filter_mn') }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_account_from') }}</label>
          <input v-model.trim="filters.account_from" type="text" :list="`${pageId}-journal-coa`" @change="applyFilters"
            :title="accountName(filters.account_from) || undefined"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
          <div v-if="accountName(filters.account_from)" class="mt-1 text-xs text-neutral-500 truncate">
            {{ accountName(filters.account_from) }}
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_account_to') }}</label>
          <input v-model.trim="filters.account_to" type="text" :list="`${pageId}-journal-coa`" @change="applyFilters"
            :title="accountName(filters.account_to) || undefined"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
          <div v-if="accountName(filters.account_to)" class="mt-1 text-xs text-neutral-500 truncate">
            {{ accountName(filters.account_to) }}
          </div>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_amount_from') }}</label>
          <input v-model.number="filters.amount_from" type="number" step="0.01" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.journal.filter_amount_to') }}</label>
          <input v-model.number="filters.amount_to" type="number" step="0.01" @change="applyFilters"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </div>
      </div>
      <!-- Hodnota dimenze: jen u firmy se zapnutými dimenzemi (komponenta se jinak nevykreslí). -->
      <DimensionReportFilters class="mt-3"
        :value-ids="filters.dimension_value_ids" :descendants="filters.dimension_descendants"
        @update:value-ids="onDimensionValues" @update:descendants="onDimensionDescendants" />
        <DocumentListFilterActions :controller="documentFilters" v-model:company-open="companyFilterOpen" />
      <template #actions>
        <button @click="resetFilters" class="cursor-pointer text-xs text-neutral-500 hover:text-neutral-700">{{ t('accounting.journal.reset_filters') }}</button>
        <SavedFiltersMenu :ctrl="saved" compact-mobile />
        <DocumentListViewMenu page="journal" :current-mode="workView?.mode" :table-mode="workTable" :ctrl="tbl" :colors="colors" :work-columns="workColumns"
          :presets="COLUMN_PRESETS" @change="workView?.changeMode($event)" />
      </template>
      <template #below>
        <DocumentListFilterPanel :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
          :show-actions="false" v-model:company-open="companyFilterOpen" />
      </template>
    </FilterBar>

    <DefineJournalDetail v-slot="{ entry, appearanceInHeader }">
      <div v-if="!appearanceInHeader" class="mb-2 flex flex-wrap items-center gap-2">
        <AiAssistantContextButton :context="{ kind: 'journal_entry', id: entry.id, as_of: entry.entry_date, intent: 'explain_document' }"
          :label="entry.document_no || undefined" :origin="`/accounting/journal?entry_id=${entry.id}`" />
        <DensityToggle :ctrl="detailDensityControl" document-appearance data-test="document-density-toggle" />
      </div>
      <section v-if="entryHasPairs(entry)" :class="compactDetail ? 'mb-2' : 'mb-3'" data-test="journal-entry-pairs">
        <div class="mb-1 text-xs font-medium text-neutral-600">{{ t('accounting.pairs.title') }}</div>
        <JournalPairsTable :pairs="entry.pairs!" :selectable="pairsEditable(entry)"
          :dense="compactDetail" data-density-table
          :model-value="selectedPairs(entry.id)" :disabled-pairs="pairsDisabled(entry)"
          :actions="pairActions(entry)" @update:model-value="nos => setSelectedPairs(entry.id, nos)"
          @open-entry="onFocusEntry">
          <template v-if="canAdoptEuro" #pair-actions="{ pair }">
            <JournalEuroBalanceAction v-for="line in euroLinesInPair(entry, pair.pair_no)" :key="line.id"
              :account-code="line.account_code" :item-id="adoptedEuroBalances[line.id]" @open="openEuroBalance(entry, line)" />
          </template>
        </JournalPairsTable>
        <p v-if="pairsEditable(entry) && entry.source_type !== 'manual' && !entry.internal_document"
          class="mt-1 text-xs text-neutral-500">{{ t('accounting.pairs.document_repost_only') }}</p>
      </section>
      <JournalEntryDetailPanel :compact="compactDetail"
        :detail="entry" :related-key="relatedVersion[entry.id] ?? 0"
        :can-write="auth.canWrite('accounting')" :can-delete="canDeleteEntry(entry)"
        :can-delete-pair="canDeletePair(entry)"
        :date-from="entryRange(entry).from" :date-to="entryRange(entry).to"
        @preview="id => sourceDrawerEntryId = id" @focus-entry="onFocusEntry"
        @description-updated="onDescriptionUpdated" @links-changed="onLinksChanged"
        @reverse="reverse" @remove="deleteEntry" @remove-pair="deleteEntryPair" @open-reversal="openReversal"
        @reposted="onReposted">
        <template v-if="canAdoptEuro" #line-actions="{ line }">
          <JournalEuroBalanceAction v-if="canAdoptEuroLine(entry, line)"
            :account-code="line.account_code" :item-id="adoptedEuroBalances[line.id]" @open="openEuroBalance(entry, line)" />
        </template>
      </JournalEntryDetailPanel>
    </DefineJournalDetail>

    <DocumentWorkView ref="workView" page="journal" :columns="workColumns" :colors="colors" :get-rows="() => workRows" :loading="loading || loadingMore"
      :preferred-row-id="preferredWorkEntryId" :next-page="page < totalPages ? () => load(false) : undefined"
      @table-mode="workTable = $event">
      <template #form="{ id }">
        <article v-if="workEntry?.id === id" :key="id" :data-document-density="detailDensity"
          class="min-w-0" data-test="journal-work-entry" :data-entry-id="id">
          <header class="mb-3 flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0">
              <h2 class="wrap-anywhere font-semibold">{{ workEntry.document_no || `#${id}` }}<span v-if="workEntry.description"> · {{ workEntry.description }}</span></h2>
              <p class="wrap-anywhere text-sm text-neutral-500">
                {{ formatDate(workEntry.entry_date) }} · {{ sourceLabel(workEntry.source_type) }}
                <span v-if="workEntry.partner_name"> · {{ workEntry.partner_name }}</span>
              </p>
            </div>
            <div class="ml-auto flex flex-wrap items-center justify-end gap-2">
              <button v-if="sourceLink(workEntry)" type="button" :class="btnOutlineSm('primary')" @click="openSourceDrawer(workEntry)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.doc" /></svg>
                {{ t('accounting.journal.source_drawer.open') }}
              </button>
              <AiAssistantContextButton :context="{ kind: 'journal_entry', id: workEntry.id, as_of: workEntry.entry_date, intent: 'explain_document' }"
                :label="workEntry.document_no || undefined" :origin="`/accounting/journal?entry_id=${workEntry.id}`" />
              <DensityToggle :ctrl="detailDensityControl" document-appearance compact-trigger data-test="document-density-toggle" />
            </div>
          </header>
          <ReuseJournalDetail :entry="workEntry" :appearance-in-header="true" />
        </article>
        <p v-else role="status" class="text-sm text-neutral-500">
          {{ t(workEntryLoading || workSelection !== id ? 'common.loading' : 'common.document_work.empty_form') }}
        </p>
      </template>
    </DocumentWorkView>

    <template v-if="workTable">
    <div v-if="loading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

    <EmptyState v-else-if="entries.length === 0" boxed
      :variant="hasActiveFilters() ? 'filtered' : 'empty'"
      :icon="hasActiveFilters() ? 'search' : 'doc'"
      :title="t('accounting.journal.empty')"
      :cta="hasActiveFilters() ? t('accounting.journal.reset_filters') : undefined"
      @action="resetFilters" />

    <div v-else class="bg-surface border border-neutral-200 rounded-lg shadow-sm">
      <!-- Desktop: tabulka. Na mobilu se jedenáct sloupců deníku nedá zúžit ani
           vodorovným posunem — rozbalený detail se schová do buňky široké jako
           obrazovka a čte se přes scrollbar. Proto stack karet. -->
      <div ref="listBox" class="hidden md:block overflow-auto scrollbar-slim" @scroll.passive="onListScroll">
        <table v-column-labels="tbl" class="w-max min-w-full text-sm singleline-list-table list-gutter-first-line" :class="[tbl.densityClass.value, selectionActive ? '' : 'list-gutter-mini']">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide sticky top-0 z-20 shadow-sm">
            <tr>
              <!-- Výběr řádku sdílí první buňku se šipkou rozbalení: useAdaptiveTableRows
                   bere první a poslední buňku jako ovládací a do rozložení sloupců je nepočítá. -->
              <th class="px-3 py-2" :class="selectionActive ? 'w-16' : 'w-8'">
                <input v-if="selectionActive" type="checkbox" class="h-4 w-4 cursor-pointer align-middle" :checked="allLoadedSelected"
                  :aria-label="t('common.select_all')" data-test="journal-select-all" @change="toggleAllLoaded" />
              </th>
              <template v-for="c in tbl.orderedColumns.value.filter(c => tbl.isVisible(c.key))" :key="c.key">
                <th v-if="c.key === 'dimensions' || isDocumentFact(c.key)" scope="col" class="px-3 py-2 text-left font-medium whitespace-nowrap" v-bind="columnDrag.headerAttrs(c.key)"><ColumnDragHandle /> {{ t(c.labelKey) }}</th>
                <SortableTh v-else v-bind="columnDrag.headerAttrs(c.key)" reorderable :label="t(c.labelKey)" :sort-key="c.key" :sort="tbl.sort.value"
                  :align="c.key === 'amount' ? 'right' : 'left'" :data-adaptive-weight="c.key === 'description' ? 2 : undefined" :data-adaptive-max="c.key === 'description' ? 224 : undefined" :class="c.key === 'description' ? 'wrap-cell' : ''" @toggle="onSortToggle">
                  <template v-if="journalColumnFields[c.key]" #trailing>
                    <DocumentListColumnFilter :controller="documentFilters" :field="journalColumnFields[c.key]!" />
                  </template>
                </SortableTh>
              </template>
              <th class="px-1 py-2 w-8">
                <button v-if="tbl.sort.value" type="button" class="inline-flex h-6 w-6 items-center justify-center rounded text-neutral-500 hover:bg-neutral-200 hover:text-neutral-800"
                  :title="t('common.reset_sort')" :aria-label="t('common.reset_sort')" @click.stop="clearSort">×</button>
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <template v-for="(e, rowIndex) in entries" :key="e.id">
              <!-- Rozbalený zápis je podbarvený i s hlavičkou a nese levou lištu
                   v akcentu: detail je vysoký přes celou obrazovku a bez toho se
                   při odrolování ztratí, na kterém řádku vlastně pracuju. -->
              <tr class="cursor-pointer scroll-mt-12" :data-journal-entry="e.id" :data-row-active="rowIndex === activeIndex" :aria-current="entryIdFilter === e.id ? 'true' : undefined" :class="[
                    e.reversed_by && !colors.hasColors.value ? 'opacity-60' : '',
                    entryIdFilter === e.id ? 'ring-2 ring-inset ring-primary-500' : '',
                    isExpanded(e.id)
                      ? 'bg-primary-50/60 list-expanded-edge border-t-2 border-primary-500/60'
                      : entryIdFilter === e.id ? 'bg-primary-50' : 'hover:bg-neutral-50',
                  ]" @click="onRowClick(e, rowIndex)">
                <td class="px-3 py-2 text-neutral-400 whitespace-nowrap">
                  <div class="flex items-center gap-2" :class="selectionActive ? '' : 'justify-center'">
                    <input v-if="selectionActive" type="checkbox" class="h-4 w-4 shrink-0 cursor-pointer" :checked="selectedIds.includes(e.id)"
                      :aria-label="e.document_no || String(e.id)" data-test="journal-row-select" @click.stop @change="toggleSelected(e.id)" />
                    <span class="inline-flex h-4 w-3 shrink-0 items-center justify-center leading-none transition-transform" :class="{ 'rotate-90': isExpanded(e.id) }" aria-hidden="true">▸</span>
                  </div>
                </td>
                <template v-for="c in tbl.orderedColumns.value.filter(c => tbl.isVisible(c.key))" :key="c.key">
                <td v-if="c.key === 'date'" :data-custom-color="!!colors.color('date')" :style="colors.cellStyle('date')" class="px-3 py-2 whitespace-nowrap">{{ formatDate(e.entry_date) }}</td>
                <td v-else-if="c.key === 'document_no'" :data-custom-color="!!colors.color('document_no')" :style="colors.cellStyle('document_no')" class="px-3 py-2 font-mono text-xs">
                  <DocumentListCellFilter :controller="documentFilters" field="number" :value="e.document_no">
                    {{ e.document_no || '—' }}
                  </DocumentListCellFilter>
                  <div v-if="e.source_bank_ref && e.source_bank_ref !== e.document_no"
                       class="text-[10px] text-neutral-400 whitespace-nowrap truncate max-w-[9rem]"
                       :title="t('accounting.journal.bank_ref_hint', { ref: e.source_bank_ref })">{{ e.source_bank_ref }}</div>
                  <RouterLink v-if="e.internal_document" :to="{ name: 'accounting-internal-document-detail', params: { id: e.internal_document.id } }"
                    class="block whitespace-nowrap font-sans text-[10px] text-primary-700 hover:underline" data-test="journal-internal-document" @click.stop>
                    {{ t(e.internal_document.role === 'reversal' ? 'accounting.journal.internal_document_reversal_badge' : 'accounting.journal.internal_document_badge') }}
                  </RouterLink>
                </td>
                <td v-else-if="c.key === 'document_date'" :data-custom-color="!!colors.color('document_date')" :style="colors.cellStyle('document_date')" class="px-3 py-2 whitespace-nowrap">{{ e.document_date ? formatDate(e.document_date) : '—' }}</td>
                <td v-else-if="c.key === 'description'" :data-custom-color="!!colors.color('description')" :style="colors.cellStyle('description')" class="px-3 py-2 wrap-cell" :title="e.description || undefined">
                  <div class="adaptive-text-cap">
                    <span class="adaptive-primary-text">{{ listDescription(e) || '—' }}</span>
                    <span v-if="e.reversed_by" class="ml-1 text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500">{{ t('accounting.journal.reversed_badge') }}</span>
                    <span v-if="!e.posted_at && !tbl.isVisible('status')" class="ml-1 text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500" data-test="journal-draft-badge">{{ t('accounting.journal.draft') }}</span>
                  </div>
                </td>
                <td v-else-if="c.key === 'source'" :data-custom-color="!!colors.color('source')" :style="colors.cellStyle('source')" class="px-3 py-2 whitespace-nowrap clip-cell">
                  <!-- Jeden řádek: `flex-wrap` lámal odznak automatu a značku
                       vazby pod odkaz a sloupec pak vypadal jako dva různé údaje. -->
                  <div class="flex items-center gap-1.5">
                    <!--
                      Tlačítko, ne obarvený text: otevírá náhledový drawer, tedy
                      DĚLÁ něco, zatímco modrý text v tabulce slibuje navigaci.
                      Účetní tak vidí doklad bez ztráty pozice v deníku; odkaz na
                      plný detail je uvnitř draweru. @click.stop, ať se nepřepne akordeon.
                    -->
                    <!-- Ikona oka, ne „otevřít v novém": tlačítko dělá totéž co
                         „Náhled" v panelu Souvisí — otevře náhledový drawer, ne
                         navigaci pryč. Stejná akce má vypadat stejně. -->
                    <button v-if="sourceLink(e)" type="button" @click.stop="openSourceDrawer(e)"
                      :class="btnOutlineSm('primary')"
                      :title="`${sourceLabel(e.source_type)} ${journalSourceRefLabel(e)} · ${t('accounting.journal.source_drawer.open')}`">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round"
                          d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                      </svg>
                      {{ sourceBadgeLabel(e) }} {{ journalSourceRefLabel(e) }}
                    </button>
                    <span v-else class="text-neutral-500 text-xs">{{ sourceLabel(e.source_type) }}</span>
                    <AutomationBadge v-if="e.automation?.mode === 'auto'" variant="auto" />
                    <span v-if="e.pair_status === 'composite_mn'" :title="t('accounting.pairs.badge_mn_title')"
                      class="whitespace-nowrap text-[10px] px-1.5 py-0.5 rounded bg-warning-50 text-warning-600 font-medium" data-test="pair-badge-mn">{{ t('accounting.pairs.badge_mn') }}</span>
                    <!--
                      Odznak „má protějšek" (doklad ↔ úhrada). Bez něj by účetní musel
                      rozbalit každý řádek, aby zjistil, jestli je zápis na něco navázaný;
                      obsah vazby ukáže panel Souvisí v rozbaleném detailu.
                    -->
                    <span v-if="e.has_related" :title="t('accounting.journal.related.badge_title')"
                      class="inline-flex items-center text-neutral-400">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" />
                      </svg>
                    </span>
                  </div>
                </td>
                <td v-else-if="c.key === 'amount'" :style="colors.cellStyle('amount')" :data-custom-color="!!colors.color('amount')" class="px-3 py-2 text-right font-mono">
                  <DocumentListCellFilter v-if="!filters.account_from && !filters.account_to" :controller="documentFilters" field="journal_amount" :value="e.amount">
                    {{ formatMoney(e.amount ?? 0) }}
                  </DocumentListCellFilter>
                  <template v-else>{{ formatMoney(e.amount ?? 0) }}</template>
                  <!-- Jen při filtru na účet (account_from/account_to) — jinak by MD/Dal
                       značka naznačovala stranu SOUČTU zápisu, který žádnou jednoznačnou
                       stranu nemá (Σ MD = Σ Dal u vyváženého zápisu). -->
                  <span v-if="e.amount_side" class="ml-1 text-xs font-sans text-neutral-400"
                    :title="t('accounting.journal.filter_account_amount_hint')">
                    {{ t(`accounting.journal.side.${e.amount_side}`) }}
                  </span>
                </td>
                <td v-else-if="c.key === 'status'" :data-custom-color="!!colors.color('status')" :style="colors.cellStyle('status')" class="px-3 py-2 text-center">
                  <span v-if="e.posted_at" class="text-xs px-2 py-0.5 rounded font-medium bg-success-50 text-success-600">{{ t('accounting.journal.posted') }}</span>
                  <span v-else class="text-xs px-2 py-0.5 rounded font-medium bg-neutral-100 text-neutral-500">{{ t('accounting.journal.draft') }}</span>
                </td>
                <td v-else-if="c.key === 'posted_at'" :data-custom-color="!!colors.color('posted_at')" :style="colors.cellStyle('posted_at')" class="px-3 py-2 whitespace-nowrap">{{ e.posted_at ? formatDate(e.posted_at) : '—' }}</td>
                <td v-else-if="c.key === 'posted_by'" :data-custom-color="!!colors.color('posted_by')" :style="colors.cellStyle('posted_by')" class="px-3 py-2 truncate max-w-[10rem]">{{ e.posted_by_name || '—' }}</td>
                <td v-else-if="c.key === 'entry_id'" :data-custom-color="!!colors.color('entry_id')" :style="colors.cellStyle('entry_id')" class="px-3 py-2 text-right font-mono text-xs">{{ e.id }}</td>
                <td v-else-if="c.key === 'created_at'" :data-custom-color="!!colors.color('created_at')" :style="colors.cellStyle('created_at')" class="px-3 py-2 whitespace-nowrap text-xs">{{ formatDateTime(e.created_at) }}</td>
                <td v-else-if="c.key === 'updated_at'" :data-custom-color="!!colors.color('updated_at')" :style="colors.cellStyle('updated_at')" class="px-3 py-2 whitespace-nowrap text-xs">{{ formatDateTime(e.updated_at) }}</td>
                <td v-else-if="c.key === 'vat_breakdown'" :data-custom-color="!!colors.color('vat_breakdown')" :style="colors.cellStyle('vat_breakdown')" class="px-3 py-2"><VatBreakdownCell :rows="e.vat_breakdown" :currency="e.source_currency || 'CZK'" /></td>
                <td v-else-if="c.key === 'debit_accounts'" :data-custom-color="!!colors.color('debit_accounts')" :style="colors.cellStyle('debit_accounts')" class="px-3 py-2 font-mono text-xs truncate max-w-[11rem]" :title="postingAccounts(e, 'debit')">{{ postingAccounts(e, 'debit') }}</td>
                <td v-else-if="c.key === 'credit_accounts'" :data-custom-color="!!colors.color('credit_accounts')" :style="colors.cellStyle('credit_accounts')" class="px-3 py-2 font-mono text-xs truncate max-w-[11rem]" :title="postingAccounts(e, 'credit')">{{ postingAccounts(e, 'credit') }}</td>
                <td v-else-if="c.key === 'note'" :data-custom-color="!!colors.color('note')" :style="colors.cellStyle('note')" class="px-3 py-2 text-xs max-w-64 truncate" :title="e.note_preview || undefined">
                  <template v-if="e.note_preview">{{ e.note_preview }}<span v-if="(e.note_count ?? 0) > 1" class="ml-1 text-neutral-400">+{{ (e.note_count ?? 0) - 1 }}</span></template>
                  <span v-else class="text-neutral-400">—</span>
                </td>
                <td v-else-if="c.key === 'documents'" :data-custom-color="!!colors.color('documents')" :style="colors.cellStyle('documents')" class="px-3 py-2 whitespace-nowrap text-xs">
                  <span v-if="e.document_count" class="inline-flex items-center gap-1 text-neutral-600" :title="t('accounting.journal.col_documents_hint', { n: e.document_count })">
                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>{{ e.document_count }}
                  </span>
                  <span v-else class="text-neutral-400">—</span>
                </td>
                <td v-else-if="isDocumentFact(c.key)" :data-custom-color="!!colors.color(c.key)" :style="colors.cellStyle(c.key)"
                  class="px-3 py-2" :class="[DOCUMENT_FACT_MONO.has(c.key) ? 'font-mono text-xs whitespace-nowrap' : '', DOCUMENT_FACT_DATES.has(c.key) ? 'whitespace-nowrap' : '', c.key === 'partner_name' ? 'truncate max-w-[16rem]' : '']"
                  :title="c.key === 'partner_name' ? (e.partner_name || undefined) : undefined">{{ documentFact(e, c.key) }}</td>
                <td v-else-if="c.key === 'dimensions'" :data-custom-color="!!colors.color('dimensions')" :style="colors.cellStyle('dimensions')" class="px-3 py-2 text-xs max-w-64 truncate" :title="e.dimension_labels?.join(' · ')">{{ e.dimension_labels?.join(' · ') || '—' }}</td>
                </template>
                <td class="w-8"></td>
              </tr>
              <!-- Detail (rozbalený) -->
              <tr v-if="isExpanded(e.id)" class="table-detail-row">
                <td :colspan="visibleColCount"
                  class="px-3 py-3 bg-primary-50/60 list-expanded-edge border-b-2 border-primary-500/60">
                  <div>
                  <div data-test="journal-detail-viewport" :style="detailViewportStyle" :data-document-density="detailDensity">
                  <div v-if="isDetailLoading(e.id)" class="text-center text-neutral-500 py-4 text-sm">{{ t('common.loading') }}</div>
                  <ReuseJournalDetail v-else-if="details[e.id]" :entry="details[e.id]!" />
                  </div>
                  </div>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <!-- Mobil: stack karet. Sloupce, které si uživatel skryl přes ColumnPicker,
           se neskrývají — picker je desktopový ovladač a na kartě jde o jiné,
           vertikální rozvržení, kde se zápis stejně vejde celý. -->
      <div class="md:hidden divide-y divide-neutral-100">
        <div v-for="e in entries" :key="`m-${e.id}`" :data-journal-entry="e.id" :aria-current="entryIdFilter === e.id ? 'true' : undefined" class="scroll-mt-12"
          :class="[isExpanded(e.id) || entryIdFilter === e.id ? 'bg-primary-50/60' : '', entryIdFilter === e.id ? 'ring-2 ring-inset ring-primary-500' : '']">
          <div class="flex items-start">
          <label v-if="selectionActive" class="shrink-0 pl-3 pt-3.5 cursor-pointer">
            <input type="checkbox" class="h-4 w-4 cursor-pointer" :checked="selectedIds.includes(e.id)"
              :aria-label="e.document_no || String(e.id)" data-test="journal-card-select" @change="toggleSelected(e.id)" />
          </label>
          <button type="button" class="cursor-pointer min-w-0 flex-1 text-left p-3 space-y-1.5"
            :class="e.reversed_by && !colors.hasColors.value ? 'opacity-60' : ''" @click="toggleExpand(e)">
            <div class="flex items-baseline justify-between gap-2">
              <span class="flex items-baseline gap-1.5 min-w-0">
                <span class="text-neutral-400 shrink-0 inline-block transition-transform"
                  :class="{ 'rotate-90': isExpanded(e.id) }">▸</span>
                <span class="font-mono text-xs text-neutral-600" :data-custom-color="!!colors.color('document_no')" :style="colors.cellStyle('document_no')">{{ e.document_no || '—' }}</span>
                <span v-if="e.source_bank_ref && e.source_bank_ref !== e.document_no"
                      class="font-mono text-[10px] text-neutral-400 truncate"
                      :title="t('accounting.journal.bank_ref_hint', { ref: e.source_bank_ref })">{{ e.source_bank_ref }}</span>
                <RouterLink v-if="e.internal_document" :to="{ name: 'accounting-internal-document-detail', params: { id: e.internal_document.id } }"
                  class="whitespace-nowrap text-[10px] text-primary-700 hover:underline" @click.stop>
                  {{ t(e.internal_document.role === 'reversal' ? 'accounting.journal.internal_document_reversal_badge' : 'accounting.journal.internal_document_badge') }}
                </RouterLink>
              </span>
              <span class="font-mono text-sm font-semibold whitespace-nowrap" :data-custom-color="!!colors.color('amount')" :style="colors.cellStyle('amount')">
                {{ formatMoney(e.amount ?? 0) }}
                <span v-if="e.amount_side" class="ml-1 text-xs font-sans font-normal text-neutral-400">
                  {{ t(`accounting.journal.side.${e.amount_side}`) }}
                </span>
              </span>
            </div>
            <div class="text-sm text-neutral-900" :data-custom-color="!!colors.color('description')" :style="colors.cellStyle('description')">
              {{ listDescription(e) || '—' }}
              <span v-if="e.reversed_by" class="ml-1 text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-500">{{ t('accounting.journal.reversed_badge') }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-neutral-500">
              <span class="font-mono" :data-custom-color="!!colors.color('date')" :style="colors.cellStyle('date')">{{ formatDate(e.entry_date) }}</span>
              <span class="text-neutral-400">·</span>
              <span :data-custom-color="!!colors.color('source')" :style="colors.cellStyle('source')">{{ sourceLabel(e.source_type) }}<span v-if="journalSourceRefLabel(e)" class="ml-1">{{ journalSourceRefLabel(e) }}</span></span>
              <AutomationBadge v-if="e.automation?.mode === 'auto'" variant="auto" />
              <span v-if="e.pair_status === 'composite_mn'" :title="t('accounting.pairs.badge_mn_title')"
                class="whitespace-nowrap text-[10px] px-1.5 py-0.5 rounded bg-warning-50 text-warning-600 font-medium">{{ t('accounting.pairs.badge_mn') }}</span>
              <span v-if="e.has_related" :title="t('accounting.journal.related.badge_title')" class="inline-flex items-center text-neutral-400">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" />
                </svg>
              </span>
              <span v-if="e.posted_at" class="text-xs px-2 py-0.5 rounded font-medium bg-success-50 text-success-600" :data-custom-color="!!colors.color('status')" :style="colors.cellStyle('status')">{{ t('accounting.journal.posted') }}</span>
              <span v-else class="text-xs px-2 py-0.5 rounded font-medium bg-neutral-100 text-neutral-500" :data-custom-color="!!colors.color('status')" :style="colors.cellStyle('status')">{{ t('accounting.journal.draft') }}</span>
            </div>
            <div v-if="mobileExtraFields(e).length || tbl.isVisible('vat_breakdown')" class="mt-2 border-t border-neutral-200 pt-2 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
              <div v-for="field in mobileExtraFields(e)" :key="field.key" :data-custom-color="!!colors.color(field.key)" :style="colors.cellStyle(field.key)" class="min-w-0">
                <div class="text-neutral-500">{{ field.label }}</div>
                <div class="font-medium text-neutral-800 break-words">{{ field.value }}</div>
              </div>
              <div v-if="tbl.isVisible('vat_breakdown')" class="col-span-2" :data-custom-color="!!colors.color('vat_breakdown')" :style="colors.cellStyle('vat_breakdown')">
                <div class="text-neutral-500 mb-1">{{ t('invoice.col_vat_breakdown') }}</div>
                <VatBreakdownCell :rows="e.vat_breakdown" :currency="e.source_currency || 'CZK'" />
              </div>
            </div>
          </button>
          </div>
          <!-- Náhled dokladu mimo rozbalovací tlačítko: vnořené tlačítko není
               platné HTML a klik by se protáhl do akordeonu. -->
          <div v-if="sourceLink(e)" class="px-3 pb-3 -mt-1">
            <button type="button" :class="btnOutlineSm('primary')" @click="openSourceDrawer(e)">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round"
                  d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
              {{ t('accounting.journal.source_drawer.open') }}
            </button>
          </div>
          <div v-if="isExpanded(e.id)" class="px-3 pb-3 border-t border-primary-500/30">
            <div v-if="isDetailLoading(e.id)" class="text-center text-neutral-500 py-4 text-sm">{{ t('common.loading') }}</div>
            <div v-else-if="details[e.id]" class="pt-3 min-w-0" :data-document-density="detailDensity">
              <ReuseJournalDetail :entry="details[e.id]!" />
            </div>
          </div>
        </div>
      </div>
    </div>

    <div v-if="!loading && total > perPage" class="text-center text-sm">
      <div v-if="page < totalPages" ref="loadMoreTarget" class="text-center text-sm text-neutral-500 pointer-fine-hidden">
      </div>
    </div>
    </template>
    <ListLoadingSpinner :show="loading || loadingMore" />
    <DocumentListFilterFooter v-model:expanded="summaryOpen" :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
      :context-key="documentInsightContext" :selected-ids="selectedIds" />

    <BulkActionBar v-if="bulkActive" :count="selectedIds.length" @clear="selectedIds = []">
      <button type="button" :class="btnOutline('warning')" class="whitespace-nowrap" data-test="journal-bulk-open" @click="bulk.open">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
        {{ t('bulk_actions.menu') }}
      </button>
    </BulkActionBar>
    <BulkActionsDialog v-if="bulk.dialog.value" target="journal_entry"
      :selection="bulk.dialog.value.selection" :selection-count="bulk.dialog.value.selectionCount"
      :filter-selection="bulk.dialog.value.filterSelection" :filter-count="bulk.dialog.value.filterCount"
      @close="bulk.close" @changed="onBulkChanged" />

    <SaldoResidualDialog v-if="euroBalance" :account-code="euroBalance.line.account_code" :account-name="euroBalance.accountName"
      :as-of="euroBalance.line.entry_date" :initial-line="euroBalance.line" @close="euroBalance = null" @done="onEuroBalanceAdopted" />
    <JournalSourceDrawer v-if="sourceDrawerEntryId" :entry-id="sourceDrawerEntryId"
      @close="sourceDrawerEntryId = null" @focus-entry="onFocusEntry" />
    <LockedPeriodAckModal :ref="(el: any) => { lockedAck.modal.value = el }" />

    <ConfirmDialog v-if="reversePairsConfirm.open"
      :title="t('accounting.pairs.action_reverse')"
      :message="t('accounting.pairs.reverse_confirm', { n: reversePairsConfirm.nos.length, nos: reversePairsConfirm.nos.join(', ') }, reversePairsConfirm.nos.length)"
      :confirm-label="t('accounting.pairs.action_reverse')" variant="danger"
      @confirm="confirmReversePairs" @cancel="reversePairsConfirm.open = false" />

    <Modal v-if="documentList.open" :title="t('accounting.journal.document_list')" width-class="max-w-lg" @close="documentList.open = false">
      <form :id="`${pageId}-document-list`" class="space-y-3" novalidate @submit.prevent="downloadDocumentList">
        <p class="text-sm text-neutral-600">{{ t('accounting.journal.document_list_hint') }}</p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label :for="`${pageId}-document-list-from`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.journal.filter_account_from') }}</label>
            <input :id="`${pageId}-document-list-from`" ref="documentListFrom" v-model.trim="documentList.from" type="text" maxlength="10" :list="`${pageId}-journal-coa`"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" data-test="document-list-from" />
          </div>
          <div>
            <label :for="`${pageId}-document-list-to`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.journal.filter_account_to') }}</label>
            <input :id="`${pageId}-document-list-to`" v-model.trim="documentList.to" type="text" maxlength="10" :list="`${pageId}-journal-coa`"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" data-test="document-list-to" />
          </div>
        </div>
        <div v-if="documentList.error" class="text-sm text-danger-500" role="alert" data-test="document-list-error">{{ documentList.error }}</div>
      </form>
      <JournalDocumentPackage class="mt-4" :build-params="documentListParams" :id-prefix="pageId" />
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="documentList.open = false">{{ t('common.cancel') }}</button>
          <button type="submit" :form="`${pageId}-document-list`" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="exporting" data-test="document-list-download">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
            {{ exporting ? t('accounting.journal.document_list_preparing') : t('accounting.journal.document_list_download') }}
          </button>
        </div>
      </template>
    </Modal>
    <!-- Přeúčtování jedné dvojice: nové účty MD/Dal, částka zůstává. Na místě, nebo opravným zápisem
         rozhodne server podle zámků a období. -->
    <Modal v-if="repostPairDialog.open && repostPairDialog.pair" :title="t('accounting.pairs.repost_title', { n: repostPairDialog.pair.pair_no })"
      width-class="max-w-lg" @close="repostPairDialog.open = false">
      <div class="space-y-3">
        <p class="text-sm text-neutral-600">{{ t('accounting.pairs.repost_hint', { amount: formatMoney(repostPairDialog.pair.amount) }) }}</p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.pairs.col_debit') }}</label>
            <input v-model.trim="repostPairDialog.debit" type="text" :list="`${pageId}-journal-coa`"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" data-test="repost-debit" />
            <div v-if="accountName(repostPairDialog.debit)" class="mt-1 text-xs text-neutral-500 truncate">{{ accountName(repostPairDialog.debit) }}</div>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.pairs.col_credit') }}</label>
            <input v-model.trim="repostPairDialog.credit" type="text" :list="`${pageId}-journal-coa`"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" data-test="repost-credit" />
            <div v-if="accountName(repostPairDialog.credit)" class="mt-1 text-xs text-neutral-500 truncate">{{ accountName(repostPairDialog.credit) }}</div>
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.pairs.col_text') }}</label>
            <input v-model="repostPairDialog.text" type="text" maxlength="255" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('accounting.pairs.repost_date') }}</label>
            <DateInput v-model="repostPairDialog.date" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            <p class="mt-1 text-xs text-neutral-500">{{ t('accounting.pairs.repost_date_hint') }}</p>
          </div>
        </div>
        <div v-if="repostPairDialog.error" class="text-sm text-danger-500" role="alert" data-test="repost-error">{{ repostPairDialog.error }}</div>
      </div>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" @click="repostPairDialog.open = false">{{ t('common.cancel') }}</button>
          <button type="button" :class="btnFilled('warning')" :disabled="repostPairDialog.saving" data-test="repost-save" @click="submitRepostPair">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ repostPairDialog.saving ? t('common.saving') : t('accounting.pairs.action_repost') }}
          </button>
        </div>
      </template>
    </Modal>

    <datalist :id="`${pageId}-journal-coa`">
      <option v-for="a in activeAccounts" :key="a.id" :value="a.account_code">
        {{ a.account_code }} - {{ a.name }}
      </option>
    </datalist>
  </div>
</template>
