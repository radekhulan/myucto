<script setup lang="ts">
import AiAssistantContextButton from '@/components/ai/AiAssistantContextButton.vue'
import { useDocumentListFilters, type FetchDocumentListInsights } from '@/composables/useDocumentListFilters'
import DocumentListFilterPanel from '@/components/document-list/DocumentListFilterPanel.vue'
import DocumentListFilterActions from '@/components/document-list/DocumentListFilterActions.vue'
import DocumentListFilterFooter from '@/components/document-list/DocumentListFilterFooter.vue'
import DocumentListColumnFilter from '@/components/document-list/DocumentListColumnFilter.vue'
import DocumentListCellFilter from '@/components/document-list/DocumentListCellFilter.vue'
import DocumentWorkView from '@/components/documents/DocumentWorkView.vue'
import DocumentListViewMenu from '@/components/documents/DocumentListViewMenu.vue'
import { documentWorkQuery, withoutDocumentWorkQuery } from '@/composables/documentAppearancePreferences'
import type { DocumentWorkRow } from '@/components/documents/documentWorkRows'
import { vatBreakdownText } from '@/utils/vatBreakdownText'
import { invoiceListSubtitle } from './invoiceListSubtitle'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { ref, reactive, computed, onMounted, onUnmounted, nextTick, watch } from 'vue'
import ListLoadingSpinner from '@/components/ui/ListLoadingSpinner.vue'
import { useFillViewportHeight } from '@/composables/useFillViewportHeight'
import { useAdaptiveTableRows } from '@/composables/useAdaptiveTableRows'
import { useExpandableItems } from '@/composables/useExpandableItems'
import { useRouter, useRoute, RouterLink } from 'vue-router'
import { invoicesApi, type MonthGroup, type InvoiceListItem, type InvoiceItem,
  type OssBulkResult, type OssBulkScope, type OssBulkSet, type OssBulkFailure, type OssReviewScope } from '@/api/invoices'
import { formatMoney, formatMoneyWhole, formatUnitPrice, formatDate, formatMonth, formatNumber, statusLabel, typeLabel, invoiceTypeLabel, statusBadgeClass, isOverdue, invoiceRowClass, displayStatus, taxDateClass } from '@/composables/useFormat'
import { isCalendarType } from '@/utils/invoiceCalendar'
import { invoicePaymentMethodLabel } from '@/utils/invoicePaymentMethod'
import { bulkIssueConfirmMessage } from '@/pages/invoices/invoiceBulkIssue'
import BulkDimensionsModal from '@/components/dimensions/BulkDimensionsModal.vue'
import { bulkDimensionsSummary } from '@/components/dimensions/bulkDimensions'
import type { BulkDocumentDimensionsResult } from '@/api/dimensions'
import { mergeMonthGroups } from '@/utils/monthGroups'
import { useRowLink } from '@/composables/useRowLink'
import { useListNavigationSource } from '@/composables/useListNavigation'
import { useToast } from '@/composables/useToast'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { clientsApi, type Client } from '@/api/clients'
import { revenueCategoriesApi, type RevenueCategory } from '@/api/revenueCategories'
import { codebooksApi, type Currency, type Country } from '@/api/codebooks'
import { useYearOptions } from '@/composables/useYearOptions'
import TableSkeleton from '@/components/ui/TableSkeleton.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import MultiSelectFilter, { type MultiSelectOption } from '@/components/ui/MultiSelectFilter.vue'
import FilterBar, { type FilterChip } from '@/components/ui/FilterBar.vue'
import BulkActionBar from '@/components/ui/BulkActionBar.vue'
import BulkSelectionTotals from '@/components/ui/BulkSelectionTotals.vue'
import SearchInput from '@/components/ui/SearchInput.vue'
import { selectionTotals, useSelectedRowSnapshots } from '@/utils/selectionTotals'
import { useBookDownloadActions } from '@/composables/useBookDownloadActions'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import BulkActionsDialog from '@/components/bulk/BulkActionsDialog.vue'
import { useListBulkActions } from '@/components/bulk/useListBulkActions'
import EntityTagFilter from '@/components/tags/EntityTagFilter.vue'
import { tagFilter, tagsById, type TagSelection } from '@/api/entityTags'
import { invoiceListFilterParams } from '@/api/listQueries'
import { markRowsTouched, consumeFlashedRows } from '@/composables/useRowFlash'
import { useListKeyboard } from '@/composables/useListKeyboard'
import WorkReportModal from '@/components/modals/WorkReportModal.vue'
import OriginalPdfBulkUploadModal from '@/components/invoices/OriginalPdfBulkUploadModal.vue'
import AdvanceVsBulkModal from '@/components/invoices/AdvanceVsBulkModal.vue'
import BulkMarkPaidModal, { type BulkMarkPaidPayload } from '@/components/invoices/BulkMarkPaidModal.vue'
import SavedFiltersMenu from '@/components/ui/SavedFiltersMenu.vue'
import { useTableColors } from '@/composables/useTableColors'
import { useColumnDrag } from '@/composables/useColumnDrag'
import ColumnDragHandle from '@/components/ui/ColumnDragHandle.vue'
import SortableTh from '@/components/ui/SortableTh.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { useDocumentWorkColumns } from '@/composables/useDocumentWorkColumns'
import { useDimensions } from '@/composables/useDimensions'
import DimensionReportFilters from '@/components/dimensions/DimensionReportFilters.vue'
import { dimensionFilterChip, dimensionValueIdsParam, parseDimensionValueIds } from '@/utils/dimensionFilter'
import { useScrollLoadMore } from '@/composables/useScrollLoadMore'
import { ensurePrefsLoaded } from '@/composables/useUserPrefs'
import { useSavedFilters, savedFilterTone, type SavedFilterTone } from '@/composables/useSavedFilters'
import type { SavedFilter } from '@/api/preferences'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import JournalSourceDrawer from '@/components/accounting/JournalSourceDrawer.vue'
import PostingBadge from '@/components/ui/PostingBadge.vue'
import VatBreakdownCell from '@/components/ui/VatBreakdownCell.vue'
import { accountingApi, postingErrorI18nKey } from '@/api/accounting'
import { ACCOUNTING_PERIOD_MISSING_CODES, accountingPeriodRoute, numberingSettingsTarget } from '@/api/errors'
import WorkspaceDragHandle from '@/components/workspace/WorkspaceDragHandle.vue'
import { appIsoDate, overdueDays } from '@/utils/date'
import DateInput from '@/components/ui/DateInput.vue'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import { useIsPhone } from '@/composables/useIsPhone'

const { t, tm, rt } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const companyFilterOpen = ref(false)
const documentFilters = useDocumentListFilters('issued')
const filterColumn: Record<string, string> = { client: 'partner', client_ic: 'partner_ic', client_dic: 'partner_dic', type: 'kind', issue_date: 'issued', issued: 'tax',
  amount: 'payable', total: 'amount', payment_vs: 'variable_symbol', paid_total: 'paid', remaining_amount: 'remaining', paid_at: 'paid_on', booked_at: 'posted_on',
  sent_at: 'sent', debit_accounts: 'debit_account', credit_accounts: 'credit_account', dimensions: 'dimension' }
const fetchDocumentInsights: FetchDocumentListInsights = options => invoicesApi.listGrouped({ ...listParams(), page: 1, per_page: 5, ...options }).then(result => result.insights)
const documentInsightContext = computed(() => JSON.stringify(listParams()))
const supplierStore = useSupplierStore()
const dimensions = useDimensions()
const thanksEnabled = computed(() => supplierStore.currentSupplier?.payment_thanks_enabled ?? false)
// Účetní badge „Zaúčtováno / Nezaúčtováno" jen v podvojném účetnictví (daňová evidence doklady neúčtuje).
const isDoubleEntry = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.accounting_mode === 'double_entry')

const router = useRouter()
const route = useRoute()

const groups = ref<MonthGroup[]>([])
/**
 * Postupné nabíhání řádků (.stagger-in) běží JEN u prvního vykreslení seznamu.
 * Při filtrování by animace zdržovala práci — a filtr je tady to nejpoužívanější,
 * co uživatel dělá. Vypínáme ho hned, jak dorazí první dávka dat.
 */
const staggerRows = ref(true)
/**
 * Řádky k probliknutí po hromadné akci. Značku zapisují bulk handlery přes
 * markRowsTouched(), tady se po překreslení jednou spotřebuje — bez toho se
 * seznam po akci překreslí úplně stejně a uživatel nevidí, čeho se to týkalo.
 */
const flashedIds = ref<Set<number>>(new Set())
const total = ref(0)
const page = ref(1)
const pages = ref(1)
const loading = ref(false)
const loadingMore = ref(false)
const loadMoreTarget = ref<HTMLElement | null>(null)
useScrollLoadMore(loadMoreTarget, () => !loading.value && !loadingMore.value && page.value < pages.value, () => load(false))
const search = ref('')
const statusFilter = ref<string>('')
const typeFilter = ref<string>('')
const clientFilter = ref<number | ''>('')
const yearFilter = ref<number | ''>('')
const monthFilter = ref<number | ''>('')
const dateFrom = ref<string>('')
const dateTo = ref<string>('')
const cashflowDraftUnscheduled = ref(false)
const overdueOnly = ref(false)
// Otevřené pozastávky (zádržné) — neuhrazené části faktur zadržené do dokončení díla.
const retentionOpenOnly = ref(false)
const unpaidOnly = ref(false)
// Neuhrazené K DATU X (task #4) — historický protějšek unpaidOnly (dnešní status).
// Prázdný řetězec = filtr vypnutý.
const unpaidAsOf = ref<string>('')
// Zaúčtováno/nezaúčtováno (0.9) — jen podvojné účetnictví. '' = vše, '1' = zaúčtováno, '0' = nezaúčtováno.
const bookedFilter = ref<'' | '1' | '0'>('')
/**
 * Doklady s řádkem k ručnímu posouzení místa plnění (OSS). Záměrně NENÍ podmíněné
 * zapnutým OSS: příznak vzniká i u firmy, která OSS nepoužívá (číselník členských států
 * nepotvrdí sazbu → řádek zůstane mimo OSS, ale označený). Kdyby byl filtr schovaný za
 * `oss_enabled`, byly by ty doklady u takové firmy nedohledatelné.
 *
 * Tři hodnoty místo zaškrtávátka, protože sporné řádky končí na DVOU místech a každé se
 * řeší jinak: řádek v OSS = zkontrolovat zemi a typ sazby (případně vrátit do tuzemska),
 * řádek v tuzemsku = zkontrolovat, jestli tam vůbec patří. Zaškrtávátko chytalo jen ten
 * druhý, takže si uživatel filtr vyčistil a půlka mu zůstala schovaná v náhledu podání
 * a v reportu importu, který po zavření stránky zmizí. Select (ne dva selecty ani dvě
 * zaškrtávátka) kopíruje sousední filtr „Zaúčtováno" — týž tvar „vše / A / B" — a drží
 * počet aktivních filtrů na jedné položce.
 */
const ossReviewFilter = ref<'' | OssReviewScope>('')
const currencyFilter = ref<string>('')
/**
 * Kategorie tržby — jeden výběr, dva režimy. `include` ponechá jen vybrané, `exclude`
 * je naopak schová; přesně kvůli druhému případu filtr vznikl (drobné faktury za
 * předplatné mají vlastní kategorii a v seznamu jen překáží).
 *
 * Hodnoty jsou stringy, protože seznam míchá ID číselníku se sentinelem `none`
 * (doklad bez kategorie) — ten se přes číslo vyjádřit nedá a bez něj by „bez kategorie"
 * nešlo ani vybrat, ani vyloučit.
 */
const REVENUE_CATEGORY_NONE = 'none'
const revenueCategoryMode = ref<'include' | 'exclude'>('include')
const revenueCategoryIds = ref<string[]>([])
const tagIds = ref('')
// Interní štítky jsou volba firmy; vypnuté = filtr z URL nebo uloženého filtru se ignoruje.
const tagsEnabled = computed(() => !auth.isClientRole && supplierStore.currentSupplier?.tags_enabled === true)
// Interní poznámka dokladu (#389): volitelný sloupec jen se zapnutou volbou firmy.
const internalNoteEnabled = computed(() => supplierStore.currentSupplier?.invoice_internal_note_enabled === true)
const activeTagIds = computed(() => tagsEnabled.value ? tagIds.value : '')
const tagNames = ref(new Map<number, string>())
const selectedTags = computed<TagSelection>({
  get: () => tagIds.value === 'none' ? 'none' : tagIds.value.split(',').filter(Boolean)
    .map(id => ({ id: Number(id), name: tagNames.value.get(Number(id)) ?? `#${id}` })),
  set: (selection) => {
    if (selection !== 'none') for (const tag of selection) tagNames.value.set(tag.id, tag.name)
    tagIds.value = tagFilter(selection) ?? ''
  },
})

function restoreTags(raw: unknown) {
  const value = typeof raw === 'string' && /^(?:none|[1-9]\d{0,17}(?:,[1-9]\d{0,17}){0,63})$/.test(raw) ? raw : ''
  tagIds.value = auth.isClientRole ? '' : value
  if (!tagsEnabled.value || !tagIds.value || value === 'none') return
  const missing = value.split(',').filter(id => !tagNames.value.has(Number(id)))
  if (missing.length) {
    void tagsById('invoices', missing.join(',')).then(tags => {
      for (const tag of tags) tagNames.value.set(tag.id, tag.name)
    }).catch(() => { /* Filtr dál funguje podle ID. */ })
  }
}

const revenueCategories = ref<RevenueCategory[]>([])
// Hodnoty dimenzí (stejný výběr jako v účetním deníku); jen u firmy se zapnutými dimenzemi.
const dimensionValueIds = ref<number[]>([])
const dimensionDescendants = ref(true)
const clients = ref<Client[]>([])
const currencies = ref<Currency[]>([])

// Archivované kategorie v nabídce ZŮSTÁVAJÍ — visí na starých fakturách, takže bez nich
// by je nešlo ani najít, ani vyloučit.
const revenueCategoryOptions = computed<MultiSelectOption[]>(() => [
  { value: REVENUE_CATEGORY_NONE, label: t('invoice.revenue_category_filter_none') },
  ...revenueCategories.value.map(c => ({
    value: String(c.id),
    label: c.label,
    secondary: c.archived ? t('invoice.revenue_category_filter_archived') : undefined,
  })),
])

function revenueCategoryLabel(value: string): string {
  if (value === REVENUE_CATEGORY_NONE) return t('invoice.revenue_category_filter_none')
  return revenueCategories.value.find(c => String(c.id) === value)?.label ?? value
}

// Počet aktivních filtrů pro odznáček na mobilním tlačítku „Filtry" (rok i hledání se nepočítají — rok má výchozí hodnotu, hledání je vždy vidět)
const activeFilterCount = computed(() => {
  let n = 0
  if (statusFilter.value) n++
  if (typeFilter.value) n++
  if (clientFilter.value !== '') n++
  if (currencyFilter.value) n++
  if (monthFilter.value !== '') n++
  if (dateFrom.value || dateTo.value) n++
  if (cashflowDraftUnscheduled.value) n++
  if (overdueOnly.value) n++
  if (retentionOpenOnly.value) n++
  if (unpaidOnly.value) n++
  if (unpaidAsOf.value) n++
  if (bookedFilter.value) n++
  if (ossReviewFilter.value) n++
  if (activeTagIds.value) n++
  if (revenueCategoryIds.value.length) n++
  if (dimensionValueIds.value.length) n++
  return n
})

/**
 * Aktivní filtry jako odstranitelné chipy pod lištou.
 *
 * Why: filtry jsou nově sbalené za tlačítko „Filtry (N)" i na desktopu — deset
 * trvale rozbalených selectů zabíralo dva řádky nad každým seznamem, i když
 * uživatel nefiltroval. Chipy nesou tutéž informaci čitelněji: rovnou vidíš CO
 * je zapnuté, místo abys v řadě ovládacích prvků hledal, který není na výchozí
 * hodnotě. Rok se nezobrazuje ze stejného důvodu, proč se nepočítá do
 * `activeFilterCount` — má výchozí hodnotu a byl by v chipech pořád.
 */
const filterChips = computed<FilterChip[]>(() => {
  const chips: FilterChip[] = []
  // Hledaný text je štítek jako ostatní filtry, aby ho zrušil jeho křížek i „Zrušit vše“.
  if (search.value.trim()) chips.push({ key: 'search', label: t('common.search_label'), value: search.value.trim() })
  if (activeTagIds.value) chips.push({ key: 'tags', label: t('entity_tags.label'),
    value: selectedTags.value === 'none' ? t('entity_tags.none') : selectedTags.value.map(tag => tag.name).join(', ') })
  if (statusFilter.value) chips.push({ key: 'status', value: statusLabel(statusFilter.value) })
  if (typeFilter.value) chips.push({ key: 'type', value: typeLabel(typeFilter.value) })
  if (clientFilter.value !== '') {
    const c = clients.value.find(x => x.id === clientFilter.value)
    if (c) chips.push({ key: 'client', value: c.company_name })
  }
  if (currencyFilter.value) chips.push({ key: 'currency', value: currencyFilter.value })
  if (monthFilter.value !== '') {
    chips.push({ key: 'month', value: monthOptions.value[Number(monthFilter.value) - 1] ?? String(monthFilter.value) })
  }
  if (dateFrom.value || dateTo.value) {
    chips.push({ key: 'dates', value: `${dateFrom.value ? formatDate(dateFrom.value) : '…'} – ${dateTo.value ? formatDate(dateTo.value) : '…'}` })
  }
  if (cashflowDraftUnscheduled.value) chips.push({ key: 'cashflow_draft_unscheduled', value: t('crm.cash_flow.unscheduled_drafts_filter') })
  if (overdueOnly.value) chips.push({ key: 'overdue', value: t('invoice.overdue_only') })
  if (retentionOpenOnly.value) chips.push({ key: 'retention', value: t('invoice.retention.filter_open') })
  if (unpaidOnly.value) chips.push({ key: 'unpaid', value: t('invoice.unpaid_only') })
  if (unpaidAsOf.value) {
    chips.push({ key: 'unpaid_as_of', value: `${t('invoice.unpaid_as_of_label')}: ${formatDate(unpaidAsOf.value)}` })
  }
  if (bookedFilter.value) {
    chips.push({ key: 'booked', value: bookedFilter.value === '1' ? t('common.booked_badge') : t('common.unbooked_badge') })
  }
  // Chip nese i ROZSAH, ne jen „filtr je zapnutý" — jinak by po přepnutí na jednu
  // z větví vypadal stejně jako „vše nejisté" a uživatel by nevěděl, co má před sebou.
  if (ossReviewFilter.value) {
    chips.push({ key: 'oss_review', value: t(`invoice.oss_review_scope.${ossReviewFilter.value}`) })
  }
  // Chip musí nést i REŽIM — „Kategorie: Předplatné" a „Kategorie mimo: Předplatné"
  // jsou opačné výsledky a bez rozlišení by chip lhal.
  if (revenueCategoryIds.value.length) {
    const names = revenueCategoryIds.value.map(revenueCategoryLabel)
    const shown = names.slice(0, 2).join(', ')
    chips.push({
      key: 'revenue_category',
      label: revenueCategoryMode.value === 'exclude'
        ? t('invoice.revenue_category_filter_excluded')
        : t('invoice.revenue_category_filter'),
      value: names.length > 2
        ? `${shown} ${t('invoice.revenue_category_filter_more', { n: names.length - 2 })}`
        : shown,
    })
  }
  if (dimensionValueIds.value.length) {
    chips.push({ key: 'dimension', ...dimensionFilterChip(dimensions, dimensionValueIds.value, dimensionDescendants.value, t) })
  }
  return chips
})

function retentionRowTitle(inv: InvoiceListItem): string {
  const st = inv.retention_state
  if (!st) return ''
  return t('invoice.retention.row_title', {
    amount: formatMoney(st.outstanding, inv.currency),
    due: st.due_date ? formatDate(st.due_date) : t('invoice.retention.until_completion'),
  })
}

function clearFilter(key: string) {
  switch (key) {
    case 'search': search.value = ''; break
    case 'tags': tagIds.value = ''; break
    case 'status': statusFilter.value = ''; break
    case 'type': typeFilter.value = ''; break
    case 'client': clientFilter.value = ''; break
    case 'currency': currencyFilter.value = ''; break
    case 'month': monthFilter.value = ''; break
    case 'dates': dateFrom.value = ''; dateTo.value = ''; break
    case 'cashflow_draft_unscheduled': cashflowDraftUnscheduled.value = false; break
    case 'overdue': overdueOnly.value = false; break
    case 'retention': retentionOpenOnly.value = false; break
    case 'unpaid': unpaidOnly.value = false; break
    case 'unpaid_as_of': unpaidAsOf.value = ''; break
    case 'booked': bookedFilter.value = ''; break
    case 'oss_review': ossReviewFilter.value = ''; break
    case 'revenue_category': revenueCategoryIds.value = []; break
    case 'dimension': dimensionValueIds.value = []; dimensionDescendants.value = true; break
  }
}

function clearAllFilters() {
  for (const chip of filterChips.value) clearFilter(chip.key)
}

// Prázdný seznam po filtrování je jiný stav než prázdná agenda — nabídka
// „vystav první fakturu" by tu lhala, faktury existují, jen je schoval filtr.
const hasActiveFilters = computed(() => activeFilterCount.value > 0 || !!search.value || !!documentFilters.serialized.value || !!documentFilters.dimension.value?.ids.length)
function clearFiltersAndSearch() {
  documentFilters.setFromQuery('')
  documentFilters.setDimension([], true)
  clearAllFilters()
  search.value = ''
}

/**
 * Ploché pořadí řádků napříč měsíčními skupinami — klávesnice se pohybuje po
 * seznamu tak, jak ho uživatel vidí, ne po skupinách.
 */
const flatRows = computed(() => groups.value.flatMap(g => g.invoices))
const rowIndexById = computed(() => {
  const map = new Map<number, number>()
  flatRows.value.forEach((inv, i) => map.set(inv.id, i))
  return map
})

const { activeIndex } = useListKeyboard({
  enabled: () => workTable.value,
  count: () => flatRows.value.length,
  open: (i) => { const inv = flatRows.value[i]; if (inv) openInvoice(inv) },
  toggle: (i) => { const inv = flatRows.value[i]; if (inv) toggleSelected(inv.id) },
  clear: () => { selectedIds.value = [] },
})

/**
 * Rozbalený náhled položek dokladu přímo v seznamu.
 *
 * Why: nejčastější důvod, proč uživatel klikne na fakturu, je „co na ní vlastně
 * je" — a pak se musí vracet zpátky do seznamu, který se mezitím překreslil a
 * odscrolloval. Rozbalení odpoví na tutéž otázku bez opuštění kontextu.
 * Položky se dotahují až na vyžádání, seznam sám je nenačítá.
 */
const { expandedId, expandedItems, expandedLoading, toggleItems, clearExpandedItems } = useExpandableItems<InvoiceItem>(
  id => invoicesApi.items(id).then(items => items.filter(item => item.item_kind !== 'discount')),
  () => supplierStore.currentSupplier?.id,
)
const previewEntryId = ref<number | null>(null)

/**
 * Šířka rozbaleného řádku = počet viditelných sloupců + zaškrtávátko + rozbalovací
 * tlačítko. Napevno zadaná hodnota by se rozešla s ColumnPickerem, kterým si
 * uživatel sloupce zapíná a vypíná.
 */
const expandedColspan = computed(() => COLUMNS.filter(c => tbl.isVisible(c.key)).length + 2)

/** Vnořená tabulka položek nemá dědit skin datových tabulek — je to náhled uvnitř řádku. */

function toggleExpand(inv: InvoiceListItem) {
  return toggleItems(inv.id)
}

const selectedIds = ref<number[]>([])
// Součet výběru v liště hromadných akcí: dobropis se odečítá stejně jako v součtu měsíce, storno se nesčítá.
const selectedRows = useSelectedRowSnapshots(selectedIds, () => groups.value.flatMap(group => group.invoices))
const selectedTotals = computed(() => selectionTotals(selectedRows.value, (inv: InvoiceListItem) => {
  if (inv.status === 'cancelled') return null
  const signed = (value: number) => inv.invoice_type === 'credit_note' ? -Math.abs(Number(value)) : Number(value)
  return { currency: inv.currency, without_vat: signed(inv.total_without_vat), with_vat: signed(inv.total_with_vat) }
}))
const bulkBusy = ref(false)
const bulkPdfOpen = ref(false)
const bulkPdfSign = ref(false)

const selectedPdfIds = computed(() => {
  const selected = new Set(selectedIds.value)
  const visible = groups.value.flatMap(group => group.invoices)
    .map(invoice => invoice.id)
    .filter(id => selected.has(id))
  const visibleSet = new Set(visible)
  return [...visible, ...selectedIds.value.filter(id => !visibleSet.has(id))]
})

let searchTimeout: ReturnType<typeof setTimeout> | null = null

function hasPositiveAmountToPay(inv: InvoiceListItem): boolean {
  if (!['invoice', 'proforma'].includes(inv.invoice_type)) return true
  return Number(inv.amount_to_pay ?? 0) > 0
}

// Zámek dokladu (F6) — jen z BE pole `locked`, FE nic neodvozuje.
function rowLockedForMe(inv: InvoiceListItem): boolean {
  return auth.isClientRole && !!inv.locked?.is_locked
}

function lockTitle(inv: InvoiceListItem): string {
  const reasons = (inv.locked?.reasons ?? []).map(r => t(`lock.reason.${r}`)).join(', ')
  return reasons ? `${t('lock.badge')}: ${reasons}` : (t('lock.badge') as string)
}

/**
 * Šířka mikro-baru za částkou = podíl na nejvyšší faktuře TÉŽE měny v měsíci.
 *
 * Why: seznam je zeď čísel, ve které se řádově velká faktura ztrácí stejně jako
 * drobná. Proužek pod textem (viz .amount-cell v styles/main.css) dá řádu velikosti
 * tvar, aniž by zabral jediný pixel navíc.
 *
 * Měny se nemíchají — 100 EUR a 100 CZK nejsou porovnatelné, takže každá měna má
 * ve skupině vlastní maximum. Minimum 4 % drží proužek viditelný i u drobných částek.
 */
function amountBarWidth(inv: InvoiceListItem, g: MonthGroup): string {
  const value = Math.abs(inv.amount_to_pay ?? inv.total_with_vat ?? 0)
  if (value === 0) return '0%'
  let max = 0
  for (const other of g.invoices) {
    if (other.currency !== inv.currency) continue
    const v = Math.abs(other.amount_to_pay ?? other.total_with_vat ?? 0)
    if (v > max) max = v
  }
  if (max === 0) return '0%'
  return `${Math.max(4, Math.round((value / max) * 100))}%`
}

function toggleSelected(id: number) {
  const i = selectedIds.value.indexOf(id)
  if (i === -1) selectedIds.value.push(id)
  else selectedIds.value.splice(i, 1)
}

function isGroupSelected(group: MonthGroup): boolean {
  return group.invoices.length > 0 && group.invoices.every(invoice => selectedIds.value.includes(invoice.id))
}

function isGroupSelectionPartial(group: MonthGroup): boolean {
  const count = group.invoices.filter(invoice => selectedIds.value.includes(invoice.id)).length
  return count > 0 && count < group.invoices.length
}

function toggleGroupSelected(group: MonthGroup) {
  const groupIds = group.invoices.map(invoice => invoice.id)
  const selected = new Set(selectedIds.value)
  if (groupIds.every(id => selected.has(id))) {
    selectedIds.value = selectedIds.value.filter(id => !groupIds.includes(id))
    return
  }
  for (const id of groupIds) selected.add(id)
  selectedIds.value = Array.from(selected)
}

function openBulkPdfExport() {
  if (selectedPdfIds.value.length === 0) return
  bulkPdfSign.value = false
  bulkPdfOpen.value = true
}

async function responseErrorMessage(error: any, fallback: string): Promise<string> {
  const data = error?.response?.data
  if (data instanceof Blob) {
    try {
      const parsed = JSON.parse(await data.text())
      return parsed?.error?.message || fallback
    } catch {
      return fallback
    }
  }
  return data?.error?.message || fallback
}

async function bulkExportPdf() {
  const ids = selectedPdfIds.value
  if (ids.length === 0 || ids.length > 100) return
  bulkBusy.value = true
  try {
    const response = await invoicesApi.exportSelectedPdf(ids, bulkPdfSign.value)
    const disposition = response.headers['content-disposition'] || ''
    const match = disposition.match(/filename="?([^";]+)"?/)
    const filename = match?.[1] || `myucto-vybrane-faktury-${appIsoDate()}.pdf`
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
    bulkPdfOpen.value = false
    toast.success(t('invoice.bulk_pdf_done', { n: ids.length }))
  } catch (error: any) {
    toast.error(await responseErrorMessage(error, t('invoice.bulk_pdf_failed') as string))
  } finally {
    bulkBusy.value = false
  }
}

async function bulkReissue() {
  if (selectedIds.value.length === 0) return
  if (!confirm(t('invoice.bulk_clone_confirm', { n: selectedIds.value.length }))) return
  bulkBusy.value = true
  try {
    const r = await invoicesApi.bulkReissue(selectedIds.value, { increment_month_in_descriptions: true })
    selectedIds.value = []
    if (r.errors.length) {
      toast.warning(t('invoice.bulk_reissue_partial', { ok: r.created.length, err: r.errors.length }))
    } else {
      toast.success(t('invoice.bulk_send_success', { n: r.created.length }))
    }
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.bulk_reissue_failed'))
  } finally {
    bulkBusy.value = false
  }
}

// ─── Hromadné nastavení OSS (OSS-7) ──────────────────────────────────────────
//
// Mění to daňové zařazení řádku (české přiznání vs. OSS podání), takže se nikdy
// nespouští naslepo: nejdřív se povinně načte náhled ze serveru, teprve potvrzený
// náhled se odesílá k provedení. Doklady, které backend odmítl (zaúčtované,
// v podaném období, stornované), zůstávají v seznamu i s důvodem — schovat je by
// budilo dojem, že se změnily.
const ossBulkOpen = ref(false)
const ossBulkPreview = ref<OssBulkResult | null>(null)
const ossBulkForm = reactive({
  scope: 'needs_review' as OssBulkScope,
  mode: 'on' as 'on' | 'off' | 'keep',
  country: '',
  rate_type: '' as '' | 'standard' | 'reduced' | 'second_reduced' | 'super_reduced' | 'parking',
  supply_type: '' as '' | 'goods' | 'services',
  clear_needs_review: true,
})
const euCountries = ref<Country[]>([])

/**
 * Rozpad zastavené dávky. Backend vrací, co stihl (`bulk_update_failed`, 500) — bez
 * vypsání by uživatel u 200 dokladů nevěděl, které jsou zapsané a které se ani
 * nezkusily, a musel by akci naslepo opakovat nad celým výběrem.
 */
const ossBulkFailure = ref<(OssBulkFailure & { message: string }) | null>(null)
/** Doklady, u kterých se po úspěšném zápisu nepovedlo zahodit cache PDF. */
const ossBulkStalePdf = ref<number[]>([])

function parseOssBulkFailure(e: any): (OssBulkFailure & { message: string }) | null {
  const err = e?.response?.data?.error
  if (!err || err.code !== 'bulk_update_failed' || !err.failed_invoice) return null
  return {
    message: typeof err.message === 'string' ? err.message : t('common.error'),
    completed_invoice_ids: Array.isArray(err.completed_invoice_ids) ? err.completed_invoice_ids : [],
    failed_invoice: err.failed_invoice,
    not_attempted_invoice_ids: Array.isArray(err.not_attempted_invoice_ids) ? err.not_attempted_invoice_ids : [],
    pdf_not_invalidated: Array.isArray(err.pdf_not_invalidated) ? err.pdf_not_invalidated : [],
  }
}

/** Doklad → varsymbol z načteného seznamu; když v něm není, aspoň `#id`. */
function invoiceLabel(id: number): string {
  const inv = groups.value.flatMap(g => g.invoices).find(i => i.id === id)
  return inv?.varsymbol ? String(inv.varsymbol) : `#${id}`
}

function ossBulkSet(): OssBulkSet {
  const set: OssBulkSet = { clear_needs_review: ossBulkForm.clear_needs_review }
  if (ossBulkForm.mode === 'on') set.oss_applicable = true
  if (ossBulkForm.mode === 'off') set.oss_applicable = false
  // Vypnutí OSS ostatní pole stejně vynuluje na serveru — posílat je by jen mátlo.
  if (ossBulkForm.mode !== 'off') {
    if (ossBulkForm.country) set.oss_consumer_country = ossBulkForm.country
    if (ossBulkForm.rate_type) set.oss_rate_type = ossBulkForm.rate_type
    if (ossBulkForm.supply_type) set.oss_supply_type = ossBulkForm.supply_type
  }
  return set
}

async function openBulkOss() {
  if (selectedIds.value.length === 0) return
  ossBulkPreview.value = null
  ossBulkFailure.value = null
  ossBulkStalePdf.value = []
  ossBulkOpen.value = true
  if (euCountries.value.length === 0) {
    try {
      euCountries.value = (await codebooksApi.countries()).filter(c => c.is_eu)
    } catch { /* výběr země zůstane prázdný, ISO2 jde napsat ručně */ }
  }
}

function closeBulkOss() {
  ossBulkOpen.value = false
  ossBulkFailure.value = null
  ossBulkStalePdf.value = []
}

async function runBulkOssPreview() {
  bulkBusy.value = true
  try {
    ossBulkPreview.value = await invoicesApi.bulkOssPreview(
      selectedIds.value, ossBulkForm.scope, ossBulkSet())
  } catch (e: any) {
    ossBulkPreview.value = null
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    bulkBusy.value = false
  }
}

async function applyBulkOss() {
  if (!ossBulkPreview.value) return
  bulkBusy.value = true
  ossBulkFailure.value = null
  ossBulkStalePdf.value = []
  try {
    const r = await invoicesApi.bulkOssApply(selectedIds.value, ossBulkForm.scope, ossBulkSet())
    markRowsTouched('invoice', r.documents.filter(d => d.action === 'update').map(d => d.invoice_id))
    const stalePdf = r.pdf_not_invalidated ?? []
    ossBulkStalePdf.value = stalePdf
    // Zůstat v dialogu jen kvůli varování o staré PDF cache — jinak zavřít jako dosud.
    ossBulkOpen.value = stalePdf.length > 0
    ossBulkPreview.value = null
    selectedIds.value = []
    if (r.summary.documents_skipped > 0) {
      toast.warning(t('invoice.bulk_oss_partial', {
        ok: r.summary.documents_to_change, err: r.summary.documents_skipped,
      }))
    } else {
      toast.success(t('invoice.bulk_oss_done', { n: r.summary.documents_to_change }))
    }
    await load()
  } catch (e: any) {
    const failure = parseOssBulkFailure(e)
    if (failure) {
      // Rozpad dávky se do toastu nevejde a zmizel by dřív, než si ho uživatel přečte —
      // zůstane v dialogu, dokud ho sám nezavře. Zapsané doklady jdou zvýraznit v seznamu.
      ossBulkFailure.value = failure
      ossBulkPreview.value = null
      markRowsTouched('invoice', failure.completed_invoice_ids)
      // Nezpracované doklady zůstávají vybrané, ať jde akce zopakovat jen nad nimi.
      selectedIds.value = [failure.failed_invoice.invoice_id, ...failure.not_attempted_invoice_ids]
      toast.error(failure.message)
      await load()
    } else {
      toast.error(e?.response?.data?.error?.message || t('common.error'))
    }
  } finally {
    bulkBusy.value = false
  }
}

// Hromadné odeslání klientům — pouze faktury se status issued/sent/reminded/paid + ne cancellation
function canSendRow(inv: InvoiceListItem): boolean {
  return ['issued', 'sent', 'reminded', 'paid'].includes(inv.status)
    && inv.invoice_type !== 'cancellation'
    && !inv.calendar_id
}

const sendableSelected = computed(() => {
  const ids = new Set(selectedIds.value)
  return groups.value
    .flatMap(g => g.invoices)
    .filter(inv => ids.has(inv.id) && canSendRow(inv))
})

// Hromadné vystavení — jen drafty. Řadíme podle issue_date asc, pak id asc, aby varsymboly šly sekvenčně.
const issuableSelected = computed(() => {
  const ids = new Set(selectedIds.value)
  return groups.value
    .flatMap(g => g.invoices)
    .filter(inv => ids.has(inv.id) && inv.status === 'draft' && !rowLockedForMe(inv))
    .sort((a, b) => (a.issue_date || '').localeCompare(b.issue_date || '') || (a.id - b.id))
})

// Hromadné označení za zaplacené — jen issued/sent/reminded (ne paid, ne cancelled, ne draft, ne cancellation)
function canMarkPaidRow(inv: InvoiceListItem): boolean {
  return ['issued', 'sent', 'reminded'].includes(inv.status)
    && inv.invoice_type !== 'cancellation'
    && !isCalendarType(inv.invoice_type)
    && hasPositiveAmountToPay(inv)
    && !rowLockedForMe(inv)
}

const markPayableSelected = computed(() => {
  const ids = new Set(selectedIds.value)
  return groups.value
    .flatMap(g => g.invoices)
    .filter(inv => ids.has(inv.id) && canMarkPaidRow(inv))
})

// Telefon: „…" na kartě dokladu se stejnými akcemi, jaké seznam umí hromadně
// (PDF, odeslat, označit zaplaceno), jen pro jeden doklad a bez zaškrtávání.
const isPhone = useIsPhone()
const rowBusyId = ref<number | null>(null)

function rowNumber(inv: InvoiceListItem): string {
  return inv.varsymbol || t(inv.invoice_type === 'cancellation' ? 'invoice.cancellation_id' : 'invoice.draft_id_short', { id: inv.id })
}

function rowStatus(inv: InvoiceListItem): string {
  if (inv.status === 'paid' && inv.nothing_to_pay) return 'no_payment'
  return displayStatus(inv.status, inv.payment_status, inv.invoice_type)
}

function rowMenuActions(inv: InvoiceListItem): RowAction[] {
  const busy = rowBusyId.value !== null || bulkBusy.value
  const hasPdf = inv.status !== 'draft'
  return [
    { key: 'view-pdf', label: t('invoice.view_pdf'), icon: 'eye', show: hasPdf, href: invoicesApi.pdfUrl(inv.id, false) },
    { key: 'download-pdf', label: t('invoice.download_pdf'), icon: 'download', show: hasPdf, href: invoicesApi.pdfUrl(inv.id, true), download: true },
    { key: 'send', label: t('invoice.phone.send'), icon: 'send', variant: 'primary', disabled: busy,
      show: auth.canWrite('invoices.send') && canSendRow(inv), run: () => void rowSend(inv) },
    { key: 'mark-paid', label: t('invoice.mark_paid'), icon: 'checkCircle', variant: 'success', disabled: busy,
      show: auth.canWrite('invoices.mark_paid') && canMarkPaidRow(inv), run: () => void rowMarkPaid(inv) },
  ]
}

async function rowSend(inv: InvoiceListItem) {
  if (!confirm(t('invoice.phone.send_confirm', { number: rowNumber(inv) }))) return
  rowBusyId.value = inv.id
  try {
    await invoicesApi.send(inv.id)
    markRowsTouched('invoice', [inv.id])
    toast.success(t('invoice.phone.send_done', { number: rowNumber(inv) }))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.phone.send_failed'))
  } finally {
    rowBusyId.value = null
  }
}

async function rowMarkPaid(inv: InvoiceListItem) {
  if (!confirm(t('invoice.phone.mark_paid_confirm', { number: rowNumber(inv) }))) return
  const sendThanks = thanksEnabled.value && confirm(t('invoice.phone.thanks_confirm'))
  rowBusyId.value = inv.id
  try {
    await invoicesApi.markPaid(inv.id, appIsoDate(), sendThanks ? { sendThanks: true, thanksTrigger: 'manual' } : undefined)
    markRowsTouched('invoice', [inv.id])
    toast.success(t('invoice.phone.mark_paid_done', { number: rowNumber(inv) }))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.phone.mark_paid_failed'))
  } finally {
    rowBusyId.value = null
  }
}

// Hromadná upomínka — jen běžné faktury (ne proforma/dobropis/storno) ve stavu issued/sent/reminded,
// po splatnosti a placené bankovním převodem (kartové/hotovostní úhrady se neupomínají).
const reminderSelected = computed(() => {
  const ids = new Set(selectedIds.value)
  return groups.value
    .flatMap(g => g.invoices)
    .filter(inv => {
      if (!ids.has(inv.id)) return false
      if (inv.invoice_type !== 'invoice') return false
      if (!['issued', 'sent', 'reminded'].includes(inv.status)) return false
      if (!hasPositiveAmountToPay(inv)) return false
      if ((inv.payment_method ?? 'bank_transfer') !== 'bank_transfer') return false
      return overdueDays(inv.due_date) > 0
    })
})

async function bulkSendReminders() {
  const list = reminderSelected.value
  if (list.length === 0) {
    toast.warning(t('invoice.bulk_reminder_no_eligible'))
    return
  }
  if (!confirm(t('invoice.bulk_reminder_confirm', { n: list.length }))) return
  bulkBusy.value = true
  try {
    const r = await invoicesApi.bulkSendReminders(list.map(i => i.id))
    selectedIds.value = []
    if (r.errors.length) {
      const detail = r.errors.map(e => `#${e.invoice_id}: ${e.error}`).join('\n')
      toast.warning(t('invoice.bulk_reminder_partial', { ok: r.sent.length, err: r.errors.length }) + '\n' + detail)
    } else {
      toast.success(t('invoice.bulk_reminder_success', { n: r.sent.length }))
    }
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.bulk_reminder_failed'))
  } finally {
    bulkBusy.value = false
  }
}

const bulkMarkPaidRows = ref<InvoiceListItem[] | null>(null)

watch(() => supplierStore.currentSupplier?.id, () => { bulkMarkPaidRows.value = null })

function bulkMarkPaid() {
  if (bulkBusy.value) return
  const list = markPayableSelected.value
  if (list.length === 0) {
    toast.warning(t('invoice.bulk_mark_paid_no_eligible'))
    return
  }
  bulkMarkPaidRows.value = list
}

async function runBulkMarkPaid({ paidAt, sendThanks, payments }: BulkMarkPaidPayload) {
  if (bulkBusy.value || !bulkMarkPaidRows.value) return
  const supplierId = supplierStore.currentSupplier?.id
  const numbers = new Map(bulkMarkPaidRows.value.map(inv => [inv.id, inv.varsymbol]))
  bulkMarkPaidRows.value = null
  bulkBusy.value = true
  let okCount = 0
  let thanksSent = 0
  let thanksFailed = 0
  let thanksQueued = 0
  const errors: string[] = []
  try {
    for (const { id, eet } of payments) {
      if (supplierStore.currentSupplier?.id !== supplierId) return
      try {
        const updated = await invoicesApi.markPaid(id, paidAt, {
          ...(sendThanks ? { sendThanks: true, thanksTrigger: 'bulk' as const } : {}),
          ...(eet ? { eet } : {}),
        })
        okCount++
        const pt = updated.payment_thanks
        if (pt?.status === 'sent') thanksSent++
        else if (pt?.status === 'failed') thanksFailed++
        else if (pt?.status === 'queued') thanksQueued++
      } catch (e: any) {
        errors.push(`${numbers.get(id) || `#${id}`}: ${e?.response?.data?.error?.message || 'chyba'}`)
      }
    }
    if (supplierStore.currentSupplier?.id !== supplierId) return
    markRowsTouched('invoice', payments.map(p => p.id))
    selectedIds.value = []
    let msg = errors.length
      ? t('invoice.bulk_mark_paid_partial', { ok: okCount, err: errors.length })
      : t('invoice.bulk_mark_paid_success', { n: okCount })
    if (sendThanks) {
      msg += '\n' + t('invoice.bulk_thanks_summary', { sent: thanksSent, failed: thanksFailed })
      if (thanksQueued > 0) msg += '\n' + t('invoice.bulk_thanks_queued', { n: thanksQueued })
    }
    if (errors.length) {
      toast.warning(msg + '\n' + errors.join('\n'))
    } else {
      toast.success(msg)
    }
    await load()
  } finally {
    bulkBusy.value = false
  }
}

async function bulkIssue() {
  const list = issuableSelected.value
  if (list.length === 0) {
    toast.warning(t('invoice.bulk_issue_no_eligible'))
    return
  }
  if (!confirm(bulkIssueConfirmMessage(list, t))) return
  const zeros = list.filter(inv => inv.is_zero_invoice)
  if (zeros.length && !confirm(t('zeroInvoice.confirm_bulk', { numbers: zeros.map(rowNumber).join(', ') })
    + '\n\n' + t('zeroInvoice.warning'))) return
  bulkBusy.value = true
  let okCount = 0
  const errors: string[] = []
  let numberingMissing = false
  try {
    for (const inv of list) {
      try {
        if (inv.is_zero_invoice) await invoicesApi.issue(inv.id, { confirm_zero_invoice: true })
        else await invoicesApi.issue(inv.id)
        okCount++
      } catch (e: any) {
        if (numberingSettingsTarget(e) !== null) numberingMissing = true
        errors.push(`#${inv.id}: ${e?.response?.data?.error?.message || 'chyba'}`)
      }
    }
    markRowsTouched('invoice', list.map(i => i.id))
    selectedIds.value = []
    if (errors.length) {
      toast.warning(
        t('invoice.bulk_issue_partial', { ok: okCount, err: errors.length }) + '\n' + errors.join('\n'),
        numberingMissing
          ? { label: t('invoice.numbering_template_missing_action'), handler: () => void router.push({ name: 'admin-settings', query: { tab: 'numbering' } }) }
          : undefined,
      )
    } else {
      toast.success(t('invoice.bulk_issue_success', { n: okCount }))
    }
    await load()
  } finally {
    bulkBusy.value = false
  }
}

// Hromadné dimenze — koncepty i vystavené a zaúčtované doklady, stejné právo jako panel
// Dimenze na detailu (účetnictví, zápis). Co server odmítne, vrátí v souhrnu s důvodem.
const bulkDimsOpen = ref(false)

async function onBulkDimensionsDone(r: BulkDocumentDimensionsResult) {
  bulkDimsOpen.value = false
  markRowsTouched('invoice', r.updated)
  const msg = bulkDimensionsSummary(r, t)
  if (r.skipped.length || r.needs_repost.length) toast.warning(msg)
  else toast.success(msg)
  if (r.skipped.length === 0) selectedIds.value = []
  else selectedIds.value = r.skipped.map(s => s.id)
  await load()
}

function onBulkDimensionsFailed(e: any) {
  toast.error(e?.response?.data?.error?.message || t('dimensions.bulk_failed'))
}

// Hromadné zaúčtování (A2) — jen podvojné účetnictví, jen nezaúčtované (booked_at NULL)
// vystavené doklady (drafty/storna nemají co účtovat). Report ok/fail řeší bulkPost.
const postableSelected = computed(() => {
  if (!isDoubleEntry.value) return []
  const ids = new Set(selectedIds.value)
  return groups.value
    .flatMap(g => g.invoices)
    .filter(inv =>
      ids.has(inv.id)
      && !inv.booked_at
      && !inv.nothing_to_post
      && ['issued', 'sent', 'reminded', 'paid'].includes(inv.status)
      && inv.invoice_type !== 'cancellation'
      && !isCalendarType(inv.invoice_type)
    )
})

async function bulkPost() {
  const list = postableSelected.value
  if (list.length === 0) {
    toast.warning(t('invoice.bulk_post_no_eligible'))
    return
  }
  if (!confirm(t('invoice.bulk_post_confirm', { n: list.length }))) return
  bulkBusy.value = true
  try {
    const r = await accountingApi.postInvoicesBulk(list.map(i => i.id))
    // `posted` vrací rovnou ID, ne objekty — probliknou jen doklady, které se
    // opravdu zaúčtovaly, ne celý výběr.
    markRowsTouched('invoice', r.posted.length ? r.posted : list.map(i => i.id))
    selectedIds.value = []
    if (r.failed.length) {
      const detail = r.failed.map(f => `#${f.id}: ${t(postingErrorI18nKey(f.error_code))}`).join('\n')
      // Propadlo-li to na chybějící účetní období, přidej proklik na Uzávěrku —
      // jinak uživatel ví, co se stalo, ale ne kam jít (nejčastěji import historie).
      const missingPeriod = r.failed.some(f =>
        (ACCOUNTING_PERIOD_MISSING_CODES as readonly string[]).includes(f.error_code))
      toast.warning(
        t('invoice.bulk_post_partial', { ok: r.posted.length, err: r.failed.length }) + '\n' + detail,
        missingPeriod
          ? {
              label: t('accounting.posting_errors.open_periods_action'),
              handler: () => void router.push(accountingPeriodRoute()),
            }
          : undefined,
      )
    } else {
      toast.success(t('invoice.bulk_post_success', { n: r.posted.length }))
    }
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.bulk_post_failed'))
  } finally {
    bulkBusy.value = false
  }
}

async function bulkSend() {
  const list = sendableSelected.value
  if (list.length === 0) {
    toast.warning(t('invoice.bulk_send_no_eligible'))
    return
  }
  if (!confirm(t('invoice.bulk_send_confirm', { n: list.length }))) return
  bulkBusy.value = true
  let okCount = 0
  const errors: string[] = []
  try {
    for (const inv of list) {
      try {
        await invoicesApi.send(inv.id)
        okCount++
      } catch (e: any) {
        errors.push(`${inv.varsymbol || `#${inv.id}`}: ${e?.response?.data?.error?.message || 'chyba'}`)
      }
    }
    selectedIds.value = []
    if (errors.length) {
      toast.warning(t('invoice.bulk_send_partial', { ok: okCount, err: errors.length }) + '\n' + errors.join('\n'))
    } else {
      toast.success(t('invoice.bulk_send_success', { n: okCount }))
    }
    await load()
  } finally {
    bulkBusy.value = false
  }
}

const mergeGroups = (existing: MonthGroup[], incoming: MonthGroup[]): MonthGroup[] => mergeMonthGroups(existing, incoming)

let loadSeq = 0
async function load(reset = true) {
  if (!reset && (loading.value || loadingMore.value || page.value >= pages.value)) return
  const seq = ++loadSeq
  if (reset) {
    clearExpandedItems()
    if (searchTimeout) clearTimeout(searchTimeout)
    searchTimeout = null
    loading.value = true
    loadingMore.value = false
    page.value = 1
  } else {
    loadingMore.value = true
    page.value++
  }
  try {
    const params = listParams()
    loadedParams = params
    const result = await invoicesApi.listGrouped({ ...params, page: page.value })
    if (seq !== loadSeq) return
    if (reset) {
      groups.value = result.data
    } else {
      groups.value = mergeGroups(groups.value, result.data)
    }
    total.value = result.meta.total
    pages.value = result.meta.pages ?? 1
  } catch (e) {
    if (seq === loadSeq) {
      if (!reset) page.value--
      toast.error(t('common.error'))
    }
  } finally {
    if (seq === loadSeq) {
      loading.value = false
      loadingMore.value = false
      flashedIds.value = consumeFlashedRows('invoice')
      // Po první dávce dat je stagger odbytý — další načtení (filtr, stránkování,
      // „načíst další") už musí být okamžité.
      if (staggerRows.value) {
        window.setTimeout(() => { staggerRows.value = false }, 600)
      }
    }
  }
}

// Obnova po změně dat jinde: skeleton a návrat na první stránku by uživateli vzaly
// pozici v seznamu, rozbalené řádky i dočtené stránky. Bez mazání se přepíše obsah.
const REFRESH_PAGE_LIMIT = 5
async function refreshLoadedPages() {
  const seq = loadSeq
  const count = Math.min(Math.max(page.value, 1), REFRESH_PAGE_LIMIT)
  const params = listParams()
  const results = await Promise.all(Array.from({ length: count }, (_, index) => invoicesApi.listGrouped({ ...params, page: index + 1 })))
  if (seq !== loadSeq) return
  groups.value = results.slice(1).reduce((merged, result) => mergeGroups(merged, result.data), results[0]!.data)
  page.value = count
  total.value = results[0]!.meta.total
  pages.value = results[0]!.meta.pages ?? 1
  flashedIds.value = consumeFlashedRows('invoice')
}

// Parametry dotazu seznamu bez čísla stránky. Stejné parametry použije detail
// při listování za hranici načtených řádků (useListNavigation).
type InvoiceListParams = NonNullable<Parameters<typeof invoicesApi.listGrouped>[0]>
let loadedParams: InvoiceListParams = {}
function listParams(): InvoiceListParams {
  return {
    ...documentFilters.queryParams(),
    q: search.value || undefined,
    status: statusFilter.value || undefined,
    type: typeFilter.value || undefined,
    client_id: clientFilter.value === '' ? undefined : Number(clientFilter.value),
    year: dateFrom.value || dateTo.value ? undefined : (yearFilter.value === '' ? undefined : Number(yearFilter.value)),
    month: dateFrom.value || dateTo.value || yearFilter.value === '' || monthFilter.value === '' ? undefined : Number(monthFilter.value),
    date_from: dateFrom.value || undefined,
    date_to:   dateTo.value || undefined,
    currency:  currencyFilter.value || undefined,
    cashflow_draft_unscheduled: cashflowDraftUnscheduled.value || undefined,
    overdue: overdueOnly.value || undefined,
    retention: retentionOpenOnly.value ? 'open' : undefined,
    unpaid_only: unpaidOnly.value || undefined,
    unpaid_as_of: unpaidAsOf.value || undefined,
    booked: bookedFilter.value || undefined,
    oss_review: ossReviewFilter.value || undefined,
    tag_ids: activeTagIds.value || undefined,
    include_tags: tagsEnabled.value && showsColumn('tags'),
    revenue_category_id: revenueCategoryMode.value === 'include' && revenueCategoryIds.value.length
      ? revenueCategoryIds.value : undefined,
    revenue_category_exclude: revenueCategoryMode.value === 'exclude' && revenueCategoryIds.value.length
      ? revenueCategoryIds.value : undefined,
    dimension_value_id: dimensionValueIdsParam(dimensionValueIds.value),
    dimension_descendants: dimensionValueIds.value.length ? dimensionDescendants.value : undefined,
    per_page: 50,
    sort_key: tbl.sort.value?.key,
    sort_dir: tbl.sort.value?.dir,
    group_by_month: groupByMonth.value,
    include_kh: showsColumn('kh'),
    include_vat_classification: showsColumn('vat_classification') || showsColumn('vat_return_lines'),
    include_journal_notes: auth.canRead('accounting') && showsColumn('journal_notes'),
    include_document_tags: auth.canRead('documents') && showsColumn('document_tags'),
    include_vat_breakdown: showsColumn('vat_breakdown'),
    include_posting_accounts: showsColumn('debit_accounts') || showsColumn('credit_accounts'),
    include_dimensions: showsColumn('dimensions'),
  }
}
const invoiceBookUrl = (format: 'pdf' | 'xlsx') => invoicesApi.bookUrl(listParams(), format)
const invoiceBook = useBookDownloadActions({
  labelKey: 'invoice.book_issued',
  urlFor: invoiceBookUrl,
  fallbackFilename: 'kniha-vystavenych-faktur',
  show: () => auth.canRead('invoices'),
  keyPrefix: 'invoice-book',
})
const bulk = useListBulkActions({
  target: 'invoice',
  selectedIds,
  listQuery: () => invoiceListFilterParams(listParams()),
  total,
})
// Hromadné nahrání originálů PDF (párování podle čísla dokladu v názvu souboru).
const originalPdfBulkOpen = ref(false)
/** Hromadné odečtení záloh podle VS: jen běžné faktury (koncepty i vystavené). */
const advanceVsBulkIds = ref<number[] | null>(null)
const advanceVsSelected = computed(() => {
  const ids = new Set(selectedIds.value)
  return groups.value.flatMap(g => g.invoices)
    .filter(inv => ids.has(inv.id) && inv.invoice_type === 'invoice' && inv.status !== 'cancelled')
    .map(inv => inv.id)
})
async function onAdvanceVsApplied(ids: number[]) {
  markRowsTouched('invoice', ids)
  selectedIds.value = selectedIds.value.filter(id => !ids.includes(id))
  await load()
}
const canUploadOriginals = computed(() => auth.canWrite('invoices'))
const headerActions = computed<ActionItem[]>(() => [
  {
    key: 'upload-originals',
    label: t('invoice.original_pdf_bulk.action'),
    icon: 'upload',
    tier: 'overflow',
    variant: 'neutral',
    show: canUploadOriginals.value,
    run: () => { originalPdfBulkOpen.value = true },
  },
  bulk.menuItem.value,
  ...invoiceBook.actions(),
])
const listNav = useListNavigationSource('invoices', () => ({
  ids: flatRows.value.map(inv => inv.id),
  page: page.value,
  pages: pages.value,
  params: loadedParams as Record<string, unknown>,
}), () => route.fullPath, () => supplierStore.currentSupplierId,
  { detailRoutes: ['invoice-detail', 'invoice-edit'] })

// Sync filtrů s URL query (stejný pattern jako PurchaseInvoiceList) — detekuje menu
// link click přes route.query change z !empty na empty → reset.
const DEFAULT_YEAR: number | '' = ''

const COLUMNS: ColumnDef[] = [
  { key: 'number', labelKey: 'invoice.varsymbol_label', required: true },
  { key: 'client', labelKey: 'invoice.client_project' },
  { key: 'client_ic', labelKey: 'common.ic', defaultHidden: true },
  { key: 'client_dic', labelKey: 'common.dic', defaultHidden: true },
  { key: 'type', labelKey: 'invoice.type' },
  { key: 'issue_date', labelKey: 'invoice.issue_date', defaultHidden: true },
  { key: 'issued', labelKey: 'invoice.tax_date' },
  { key: 'due', labelKey: 'invoice.due_date' },
  { key: 'amount', labelKey: 'invoice.amount_to_pay', required: true },
  { key: 'status', labelKey: 'invoice.status_label' },
  // Doplňkové sloupce — defaultně skryté, uživatel si je zapne přes ColumnPicker.
  { key: 'payment_vs', labelKey: 'invoice.varsymbol', defaultHidden: true },
  { key: 'order_number', labelKey: 'invoice.col_order_number', defaultHidden: true },
  { key: 'paid_at', labelKey: 'invoice.col_paid_at', defaultHidden: true },
  { key: 'payment_method', labelKey: 'payment_method.label', defaultHidden: true },
  { key: 'booked_at', labelKey: 'invoice.col_booked_at', defaultHidden: true },
  { key: 'exchange_rate', labelKey: 'invoice.col_exchange_rate', defaultHidden: true },
  { key: 'amount_czk', labelKey: 'invoice.col_amount_czk', defaultHidden: true },
  { key: 'base', labelKey: 'invoice.col_base', defaultHidden: true },
  { key: 'vat', labelKey: 'invoice.col_vat', defaultHidden: true },
  { key: 'total', labelKey: 'invoice.col_total', defaultHidden: true },
  { key: 'project', labelKey: 'invoice.col_project', defaultHidden: true },
  { key: 'sent_at', labelKey: 'invoice.col_sent_at', defaultHidden: true },
  { key: 'paid_total', labelKey: 'invoice.col_paid_total', defaultHidden: true },
  { key: 'remaining_amount', labelKey: 'invoice.col_remaining_amount', defaultHidden: true },
  { key: 'vat_breakdown', labelKey: 'invoice.col_vat_breakdown', defaultHidden: true },
  { key: 'debit_accounts', labelKey: 'invoice.col_debit_accounts', defaultHidden: true, available: () => auth.canRead('accounting') },
  { key: 'credit_accounts', labelKey: 'invoice.col_credit_accounts', defaultHidden: true, available: () => auth.canRead('accounting') },
  { key: 'country', labelKey: 'invoice.col_country', defaultHidden: true },
  { key: 'vat_classification', labelKey: 'invoice.col_vat_classification', defaultHidden: true },
  { key: 'vat_return_lines', labelKey: 'invoice.col_vat_return_lines', defaultHidden: true },
  { key: 'tags', labelKey: 'entity_tags.label', defaultHidden: true, available: () => tagsEnabled.value },
  { key: 'document_tags', labelKey: 'invoice.col_document_tags', defaultHidden: true, available: () => auth.canRead('documents') },
  { key: 'note', labelKey: 'invoice.col_note', defaultHidden: true },
  { key: 'internal_note', labelKey: 'invoice.internal_note.column', defaultHidden: true, available: () => internalNoteEnabled.value },
  { key: 'journal_notes', labelKey: 'invoice.col_journal_notes', defaultHidden: true, available: () => auth.canRead('accounting') },
  { key: 'kh', labelKey: 'invoice.col_kh', defaultHidden: true },
  { key: 'dimensions', labelKey: 'dimensions.title', defaultHidden: true, available: () => dimensions.enabled.value },
  { key: 'locked', labelKey: 'lock.column' },
]
const tbl = useTablePrefs('invoices', COLUMNS)
const workColumns = useDocumentWorkColumns('invoices', tbl, ['number', 'client', 'issued', 'amount'], 'client')
/** Údaj potřebuje tabulka nebo seznam vedle formuláře. */
const showsColumn = (key: string) => tbl.isVisible(key) || workColumns.isVisible(key)
const colors = useTableColors('invoices')
const columnDrag = useColumnDrag(tbl)
function rowClass(inv: InvoiceListItem): string {
  if (inv.status === 'cancelled' && colors.hasColors.value) return 'line-through'
  return invoiceRowClass(inv.due_date, inv.status)
}
const COLUMN_PRESETS = [
  { key: 'client', labelKey: 'common.columns_preset_client', visibleKeys: null },
  { key: 'accountant', labelKey: 'common.columns_preset_accountant', visibleKeys: [
    'number', 'client', 'type', 'issued', 'amount', 'status', 'base', 'vat_breakdown',
    'debit_accounts', 'credit_accounts', 'kh', 'locked',
  ] },
  { key: 'complete', labelKey: 'common.columns_preset_complete', visibleKeys: COLUMNS.map(c => c.key) },
]
function onListScroll(event: Event) {
  const el = event.currentTarget as HTMLElement
  if (!groupByMonth.value && el.scrollTop + el.clientHeight >= el.scrollHeight - 240
    && !loading.value && !loadingMore.value && page.value < pages.value) void load(false)
}
// Zbývá uhradit dává smysl jen u platného dokladu, koncept a storno nic nedluží.
function showsRemaining(inv: InvoiceListItem): boolean {
  return inv.status !== 'draft' && inv.status !== 'cancelled' && inv.remaining_amount !== undefined
}

function extraFieldValue(inv: InvoiceListItem, key: string): string {
  return extraValues(inv)[key] ?? '—'
}
function extraValues(inv: InvoiceListItem): Record<string, string> {
  return {
    client_ic: inv.client_ic || '—',
    client_dic: inv.client_dic || '—',
    country: inv.country || '—',
    vat_classification: inv.vat_classification_codes?.join(', ') || '—',
    vat_return_lines: inv.vat_return_lines?.join(', ') || '—',
    tags: inv.tags?.map(tag => tag.name).join(', ') || '—',
    document_tags: inv.document_tags?.join(', ') || '—',
    note: [inv.note_above_items, inv.note_below_items].filter(Boolean).join(' · ') || '—',
    internal_note: inv.internal_note || '—',
    journal_notes: inv.journal_notes?.join(' · ') || '—',

    issue_date: inv.issue_date ? formatDate(inv.issue_date) : '—',
    payment_vs: inv.payment_varsymbol || '—',
    order_number: inv.supplier_order_number || '—',
    paid_at: inv.paid_at && !inv.nothing_to_pay ? formatDate(inv.paid_at) : '—',
    payment_method: invoicePaymentMethodLabel(t, inv.payment_method, inv.payment_gateway_name),
    booked_at: inv.booked_at ? formatDate(inv.booked_at) : '—',
    exchange_rate: inv.currency !== 'CZK' && inv.exchange_rate ? formatRate(inv.exchange_rate) : '—',
    amount_czk: inv.currency === 'CZK' ? formatMoney(inv.total_with_vat, 'CZK') : inv.exchange_rate ? formatMoney(inv.total_with_vat * inv.exchange_rate, 'CZK') : '—',
    base: formatMoney(inv.total_without_vat, inv.currency),
    vat: formatMoney(inv.total_vat, inv.currency),
    total: formatMoney(inv.total_with_vat, inv.currency),
    project: inv.project_name || '—',
    sent_at: inv.sent_at ? formatDate(inv.sent_at) : '—',
    paid_total: formatMoney(inv.paid_total ?? 0, inv.currency),
    remaining_amount: showsRemaining(inv) ? formatMoney(inv.remaining_amount ?? 0, inv.currency) : '—',
    kh: inv.kh_sections?.join(', ') || '—',
    debit_accounts: inv.debit_accounts?.join(', ') || '—',
    credit_accounts: inv.credit_accounts?.join(', ') || '—',
    dimensions: inv.dimension_labels?.join(' · ') || '—',
  }
}
function mobileExtraFields(inv: InvoiceListItem): Array<{ key: string; label: string; value: string }> {
  const values = extraValues(inv)
  return tbl.orderedColumns.value.filter(c => c.defaultHidden && c.key !== 'vat_breakdown' && tbl.isVisible(c.key))
    .map(c => ({ key: c.key, label: t(c.labelKey), value: values[c.key] ?? '—' }))
}
watch(() => [showsColumn('kh'), showsColumn('vat_classification'), showsColumn('vat_return_lines'), showsColumn('tags'), showsColumn('document_tags'), showsColumn('journal_notes'), showsColumn('vat_breakdown'), showsColumn('debit_accounts'), showsColumn('credit_accounts'), showsColumn('dimensions')], () => { if (groups.value.length) load() })
const groupByMonth = computed(() => tbl.flag('group_by_month', true))
const listBoxes = ref<HTMLElement[]>([])
const adaptiveRowsEnabled = computed(() => COLUMNS.some(c => c.available?.() !== false
  && tbl.isVisible(c.key) !== (c.required === true || !c.defaultHidden)))
useAdaptiveTableRows(listBoxes, adaptiveRowsEnabled)
const listBox = computed(() => (groupByMonth.value ? null : listBoxes.value[0] ?? null))
useFillViewportHeight(listBox)
function toggleGrouping() {
  tbl.setFlag('group_by_month', !groupByMonth.value)
  load()
}
function onSortToggle(key: string) {
  tbl.toggleSort(key)
  load()
}
function clearSort() {
  tbl.clearSort()
  load()
}

// Kurz do tabulky — 3 desetinná místa (ČNB konvence), lokalizovaný zápis.
function formatRate(rate: number): string {
  return new Intl.NumberFormat('cs-CZ', { minimumFractionDigits: 2, maximumFractionDigits: 3 }).format(rate)
}
const saved = useSavedFilters('invoices', { getQuery: buildQuery, applyQuery: applyQueryToPage })

/**
 * Pohledy = uložené filtry vytažené z dropdownu do záložek nad seznamem.
 *
 * Why bez počtů: /invoices nemá agregační endpoint, který by vrátil počty pro víc
 * filtrů najednou — číslo u každého pohledu by znamenalo jeden dotaz navíc na
 * pohled při každém načtení seznamu. Radši žádné číslo než N dotazů (a odhad
 * z načtené stránky by lhal, protože seznam je stránkovaný).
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

onMounted(async () => {
  await ensurePrefsLoaded()
  // Načti seznam klientů + měn pro select (paralelně s prvním load)
  clientsApi.list({ archived: false, per_page: 200, role: 'customers' }).then(r => { clients.value = r.data }).catch(() => {})
  codebooksApi.currencies().then(r => {
    const seen = new Set<string>()
    currencies.value = r.filter(c => c.is_active && !seen.has(c.code) && seen.add(c.code))
  }).catch(() => {})
  // Včetně archivovaných — visí na starých fakturách (viz revenueCategoryOptions).
  revenueCategoriesApi.list(true).then(r => { revenueCategories.value = r }).catch(() => {})
  // Číselník dimenzí pro popisek chipu filtru; při vypnutých dimenzích nic nenačte.
  dimensions.load().catch(() => { /* chip ukáže #id */ })
  if (Object.keys(withoutDocumentWorkQuery(route.query)).length === 0 && await saved.applyDefaultIfAny()) return
  await hydrateFilters(route.query)
})

function loadFiltersFromQuery(q: typeof route.query) {
  documentFilters.setFromQuery(q.advanced_filter)
  restoreTags(q.tag_ids)
  statusFilter.value = typeof q.status === 'string' ? q.status : ''
  typeFilter.value   = typeof q.type === 'string' ? q.type : ''
  clientFilter.value = typeof q.client_id === 'string' && q.client_id !== '' ? Number(q.client_id) : ''
  cashflowDraftUnscheduled.value = q.cashflow_draft_unscheduled === '1' || q.cashflow_draft_unscheduled === 'true'
  overdueOnly.value  = q.overdue === '1' || q.overdue === 'true'
  retentionOpenOnly.value = q.retention === 'open'
  unpaidOnly.value   = q.unpaid === '1' || q.unpaid === 'true'
  unpaidAsOf.value   = typeof q.unpaid_as_of === 'string' ? q.unpaid_as_of : ''
  bookedFilter.value = q.booked === '1' ? '1' : (q.booked === '0' ? '0' : '')
  // `1` / `true` = uložené filtry a starší odkazy, kdy filtr rozsah neuměl. Mapují se
  // na „vše nejisté", tedy na ROZŠÍŘENÍ původního významu — nic se nesmí schovat.
  ossReviewFilter.value = q.oss_review === 'oss' || q.oss_review === 'domestic' || q.oss_review === 'any'
    ? q.oss_review
    : (q.oss_review === '1' || q.oss_review === 'true' ? 'any' : '')
  // Nejisté řádky jsou typicky staré (přišly importem nebo cronem kdykoli v minulosti),
  // takže výchozí rok by je schoval a filtr by vypadal, že žádné nejsou — stejný důvod
  // jako u „nezaúčtováno".
  yearFilter.value   = typeof q.year === 'string' && q.year !== ''
    ? (q.year === 'all' ? '' : Number(q.year))
    : ((cashflowDraftUnscheduled.value || overdueOnly.value || retentionOpenOnly.value || unpaidOnly.value || unpaidAsOf.value || bookedFilter.value === '0' || ossReviewFilter.value) ? '' : DEFAULT_YEAR)
  monthFilter.value  = typeof q.month === 'string' && q.month !== '' ? Number(q.month) : ''
  dateFrom.value     = typeof q.from === 'string' ? q.from : ''
  dateTo.value       = typeof q.to === 'string' ? q.to : ''
  currencyFilter.value = typeof q.currency === 'string' ? q.currency : ''
  // Režim se pozná podle toho, KTERÝ klíč v query je — uložený pohled je jen JSON
  // s query stringem, takže se tím obnoví i on. Přijdou-li (ručně sestavenou URL) oba,
  // vyhrává exclude: UI umí ukázat jen jeden režim a schovat něco navíc je menší zlo
  // než tvrdit, že se nefiltruje.
  const rcExclude = typeof q.revenue_category_exclude === 'string' ? q.revenue_category_exclude : ''
  const rcInclude = typeof q.revenue_category === 'string' ? q.revenue_category : ''
  revenueCategoryMode.value = rcExclude !== '' ? 'exclude' : 'include'
  const rcRaw = rcExclude !== '' ? rcExclude : rcInclude
  revenueCategoryIds.value = rcRaw ? rcRaw.split(',').map(v => v.trim()).filter(v => v !== '') : []
  dimensionValueIds.value = parseDimensionValueIds(q.dimension_value_id)
  dimensionDescendants.value = q.dimension_descendants !== '0'
  search.value       = typeof q.q === 'string' ? q.q : ''
}

function buildQuery(): Record<string, string> {
  const q: Record<string, string> = {}
  if (documentFilters.serialized.value) q.advanced_filter = documentFilters.serialized.value
  if (activeTagIds.value) q.tag_ids = activeTagIds.value
  if (statusFilter.value) q.status = statusFilter.value
  if (typeFilter.value) q.type = typeFilter.value
  if (clientFilter.value !== '') q.client_id = String(clientFilter.value)
  if (yearFilter.value !== DEFAULT_YEAR) q.year = String(yearFilter.value)
  if (monthFilter.value !== '') q.month = String(monthFilter.value)
  if (dateFrom.value) q.from = dateFrom.value
  if (dateTo.value) q.to = dateTo.value
  if (currencyFilter.value) q.currency = currencyFilter.value
  if (cashflowDraftUnscheduled.value) q.cashflow_draft_unscheduled = '1'
  if (overdueOnly.value) q.overdue = '1'
  if (retentionOpenOnly.value) q.retention = 'open'
  if (unpaidOnly.value) q.unpaid = '1'
  if (unpaidAsOf.value) q.unpaid_as_of = unpaidAsOf.value
  if (bookedFilter.value) q.booked = bookedFilter.value
  if (ossReviewFilter.value) q.oss_review = ossReviewFilter.value
  if (revenueCategoryIds.value.length) {
    const key = revenueCategoryMode.value === 'exclude' ? 'revenue_category_exclude' : 'revenue_category'
    q[key] = revenueCategoryIds.value.join(',')
  }
  if (dimensionValueIds.value.length) {
    q.dimension_value_id = dimensionValueIdsParam(dimensionValueIds.value) as string
    if (!dimensionDescendants.value) q.dimension_descendants = '0'
  }
  if (search.value) q.q = search.value
  return q
}

let suppressUrlSync = false
function syncFiltersToUrl() {
  if (suppressUrlSync) return
  router.replace({ query: { ...buildQuery(), ...documentWorkQuery(route.query) } })
}

async function hydrateFilters(q: typeof route.query, updateUrl = false) {
  if (searchTimeout) clearTimeout(searchTimeout)
  searchTimeout = null
  suppressUrlSync = true
  try {
    loadFiltersFromQuery(q)
    if (yearFilter.value === '' || dateFrom.value || dateTo.value) monthFilter.value = ''
    await nextTick()
    if (updateUrl) await router.replace({ query: { ...q, ...documentWorkQuery(route.query) } })
  } finally {
    suppressUrlSync = false
  }
  await load(true)
}

function applyQueryToPage(q: Record<string, string>) {
  void hydrateFilters(q, true)
}

watch([statusFilter, typeFilter, clientFilter, yearFilter, monthFilter, dateFrom, dateTo,
       cashflowDraftUnscheduled, overdueOnly, retentionOpenOnly, unpaidOnly, unpaidAsOf, bookedFilter, ossReviewFilter, currencyFilter,
       tagIds, revenueCategoryIds, revenueCategoryMode, dimensionValueIds, dimensionDescendants, documentFilters.requestKey], () => {
  if (suppressUrlSync) return
  syncFiltersToUrl()
  load(true)
})
watch(yearFilter, (y) => { if (!suppressUrlSync && y === '') monthFilter.value = '' }, { flush: 'sync' })
watch([dateFrom, dateTo], ([f, to]) => { if (!suppressUrlSync && (f || to)) monthFilter.value = '' }, { flush: 'sync' })
watch(search, () => {
  if (suppressUrlSync) return
  if (searchTimeout) clearTimeout(searchTimeout)
  searchTimeout = setTimeout(() => { syncFiltersToUrl(); load(true) }, 300)
})
onUnmounted(() => { if (searchTimeout) clearTimeout(searchTimeout) })

watch(() => route.query, (newQ) => {
  if (suppressUrlSync) return
  if (Object.keys(newQ).length === 0 && Object.keys(buildQuery()).length > 0) {
    void hydrateFilters(newQ)
  }
})
// Načtené řádky, ne `g.count`: ten nese počet za celý měsíc z databáze (#392),
// takže u rozdělaného měsíce by „načteno" ukazovalo víc, než je v seznamu.
const loadedCount = computed(() => flatRows.value.length)

const navigateRow = useRowLink()
function openInvoice(inv: InvoiceListItem, e?: MouseEvent) {
  listNav.markOpen(inv.id)
  navigateRow(`/invoices/${inv.id}`, e)
}

// Work Report modal: otevíráno z buttonu "Výkaz" v sloupci Stav.
const wrModalOpen = ref(false)
const wrModalInvoiceId = ref(0)
function openWorkReport(id: number) {
  wrModalInvoiceId.value = id
  wrModalOpen.value = true
}

// Year dropdown — distinct roky z `invoices` aktuálního supplier (issue #33).
// Composable doplňuje aktuální + minulý rok + aktuálně zvolený rok z URL.
const yearOptions = useYearOptions('invoices', yearFilter)

// `tm()` vrací raw translation message (pole), kdežto `t()` na poli vrátí stringified verzi.
// `rt()` zformátuje jednotlivé položky pole (pro případnou interpolaci).
const monthOptions = computed(() => (tm('common.months_short') as unknown as string[]).map(m => rt(m)))
useWindowRefresh(refreshLoadedPages,
  () => !loading.value && !loadingMore.value && !bulkBusy.value && !bulkPdfOpen.value && !ossBulkOpen.value && advanceVsBulkIds.value === null && !wrModalOpen.value && !originalPdfBulkOpen.value && selectedIds.value.length === 0)
const workTable = ref(true)
const workView = ref<InstanceType<typeof DocumentWorkView>>()
function workCell(inv: InvoiceListItem, key: string): string {
  switch (key) {
    case 'number': return rowNumber(inv)
    case 'client': return inv.client_company_name
    case 'type': return invoiceTypeLabel(inv.invoice_type, inv.is_simplified, inv.is_consumer_sale)
    case 'issued': return formatDate(inv.tax_date || inv.issue_date)
    case 'due': return formatDate(inv.due_date)
    case 'amount': return formatMoney(inv.amount_to_pay ?? inv.total_with_vat, inv.currency)
    case 'status': return statusLabel(rowStatus(inv))
    case 'vat_breakdown': return vatBreakdownText(inv.vat_breakdown, inv.currency)
    case 'locked': return inv.locked?.is_locked ? t('lock.badge') : ''
    default: return extraFieldValue(inv, key)
  }
}
const workRows = computed<DocumentWorkRow[]>(() => flatRows.value.map(inv => ({
  id: inv.id,
  cell: key => workCell(inv, key),
  to: { name: auth.canWrite('invoices') && inv.status === 'draft' && !inv.locked?.is_locked ? 'invoice-edit' : 'invoice-detail', params: { id: inv.id } },
})))
</script>

<template>
  <div>
    <div class="flex items-center justify-between mb-4 gap-3 flex-wrap">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('invoice.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">
          <span class="max-md:hidden">{{ t('invoice.subtitle_grouping') }}</span>
          <template v-if="!loading && total > 0">
            <span class="md:ml-2 whitespace-nowrap"><span class="max-md:hidden">· </span>{{ groupByMonth ? t('invoice.summary_count', { n: total, m: groups.length }) : t('invoice.summary_continuous', { n: total }) }}</span>
            <span v-if="total > loadedCount" class="ml-2 whitespace-nowrap">· {{ t('common.loaded_count', { loaded: loadedCount, total }) }}</span>
          </template>
        </p>
      </div>
      <div class="flex items-center gap-2 flex-wrap justify-end max-md:w-full">
        <template v-if="clientFilter !== '' && !auth.isClientRole && auth.canRead('clients')">
          <RouterLink :to="{ name: 'client-detail', params: { id: clientFilter } }" :class="btnOutline('neutral')" data-test="filter-client-detail">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
            {{ t('invoice.client_detail') }}
          </RouterLink>
          <RouterLink v-if="auth.canWrite('clients')" :to="{ name: 'client-edit', params: { id: clientFilter } }" :class="btnOutline('neutral')" data-test="filter-client-edit">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
            {{ t('invoice.client_edit') }}
          </RouterLink>
        </template>
        <ActionBar v-if="bulk.canUse.value || canUploadOriginals || auth.canRead('invoices')" :actions="headerActions" data-test="invoice-more-actions" />
        <RouterLink
          v-if="workTable && (auth.canWrite('invoices.create') || auth.isDemo)"
          to="/invoices/new"
          :class="[btnFilled('primary'), 'max-md:order-first max-md:flex-1 max-md:justify-center max-md:h-10']"
        >
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('invoice.new') }}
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

    <!-- Hromadné akce jedou v plovoucí liště u spodní hrany: uživatel zaškrtává
         řádky dole v tabulce, kdežto v hlavičce byly akce mimo zorné pole a
         navíc při každém výběru odsouvaly tlačítko „Nová faktura". -->
    <BulkActionBar v-if="workTable" :count="selectedIds.length" @clear="selectedIds = []">
        <template #summary><BulkSelectionTotals :totals="selectedTotals" /></template>
        <AiAssistantContextButton v-if="selectedIds.length" :context="{ kind: 'invoice', ids: [...selectedIds], intent: 'explain_document' }"
          :action-label="t('accounting.ai_assistant.context.batch')" :selection-count="selectedIds.length" />
        <button v-if="(issuableSelected.length > 0) && auth.canWrite('invoices.issue')"
          @click="bulkIssue"
          :disabled="bulkBusy"
          :class="btnFilled('success')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ bulkBusy ? '…' : t('invoice.bulk_issue', { n: issuableSelected.length }) }}
        </button>
        <button v-if="(markPayableSelected.length > 0) && auth.canWrite('invoices.mark_paid')"
          @click="bulkMarkPaid"
          :disabled="bulkBusy"
          :class="btnOutline('success')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.checkCircle" /></svg>
          {{ bulkBusy ? '…' : t('invoice.bulk_mark_paid', { n: markPayableSelected.length }) }}
        </button>
        <button v-if="(sendableSelected.length > 0) && auth.canWrite('invoices.send')"
          @click="bulkSend"
          :disabled="bulkBusy"
          :class="btnOutline('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.send" /></svg>
          {{ bulkBusy ? '…' : t('invoice.bulk_send', { n: sendableSelected.length }) }}
        </button>
        <button v-if="(reminderSelected.length > 0) && auth.canWrite('invoices.reminder') && !auth.isClientRole"
          @click="bulkSendReminders"
          :disabled="bulkBusy"
          :class="btnOutline('warning')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" /></svg>
          {{ bulkBusy ? '…' : t('invoice.bulk_reminder', { n: reminderSelected.length }) }}
        </button>
        <button v-if="(postableSelected.length > 0) && auth.canWrite('accounting.journal.post') && !auth.isClientRole"
          @click="bulkPost"
          :disabled="bulkBusy"
          :class="btnOutline('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
          {{ bulkBusy ? '…' : t('invoice.bulk_post', { n: postableSelected.length }) }}
        </button>
        <button v-if="bulk.canUse.value" type="button" :class="btnOutline('warning')" class="whitespace-nowrap"
          data-test="invoice-bulk-open" @click="bulk.open">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
          {{ t('bulk_actions.menu') }}
        </button>
        <template #more>
          <button v-if="selectedIds.length > 0 && auth.canRead('utilities.export')"
            @click="openBulkPdfExport"
            :disabled="bulkBusy"
            :class="btnOutline('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 12l-4-4m4 4l4-4M4 20h16" /></svg>
            {{ t('invoice.bulk_pdf', { n: selectedIds.length }) }}
          </button>
          <button v-if="(selectedIds.length > 0) && auth.canWrite('invoices.issue') && !auth.isClientRole"
            @click="bulkReissue"
            :disabled="bulkBusy"
            :class="btnOutline('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.copy" /></svg>
            {{ bulkBusy ? '…' : t('invoice.bulk_reissue', { n: selectedIds.length }) }}
          </button>
          <button v-if="(selectedIds.length > 0) && auth.canWrite('invoices.create') && !auth.isClientRole"
            @click="openBulkOss"
            :disabled="bulkBusy"
            :class="btnOutline('warning')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3.6 9h16.8M3.6 15h16.8M12 3a15 15 0 010 18M12 3a15 15 0 000 18M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            {{ t('invoice.bulk_oss', { n: selectedIds.length }) }}
          </button>
          <button v-if="(advanceVsSelected.length > 0) && auth.canWrite('invoices')"
            @click="advanceVsBulkIds = [...advanceVsSelected]"
            :disabled="bulkBusy"
            :class="btnOutline('warning')"
            class="whitespace-nowrap"
            data-test="invoice-bulk-advance-vs">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
            {{ t('invoice.advance_vs_bulk.button', { n: advanceVsSelected.length }) }}
          </button>
          <button v-if="(selectedIds.length > 0) && dimensions.canEdit.value && !auth.isClientRole"
            @click="bulkDimsOpen = true"
            :disabled="bulkBusy"
            :class="btnOutline('primary')"
            class="whitespace-nowrap"
            data-test="invoice-bulk-dimensions">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M7 7h.01M7 3h5a1.99 1.99 0 011.41.59l7 7a2 2 0 010 2.82l-7 7a2 2 0 01-2.82 0l-7-7A1.99 1.99 0 013 12V7a4 4 0 014-4z" /></svg>
            {{ t('dimensions.bulk_button', { n: selectedIds.length }) }}
          </button>
        </template>
    </BulkActionBar>

    <!-- Filtry -->
    <FilterBar
      :active-count="activeFilterCount + documentFilters.conditionCount.value + Number(Boolean(documentFilters.dimension.value?.ids.length))"
      collapsible
      inline-mobile-actions
      class="relative"
      :chips="filterChips"
      @clear="clearFilter"
      @clear-all="clearAllFilters"
    >
      <template #primary>
        <!-- Hledání je nejpoužívanější prvek lišty, takže dostává nejvíc místa
             a ikonu lupy uvnitř — dřív bylo nejmenší z deseti ovládacích prvků. -->
        <SearchInput v-model="search" class="flex-1 min-w-56 max-md:min-w-0 max-md:basis-full" :placeholder="t('invoice.search_placeholder')" />
      </template>
        <select v-model="statusFilter" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
          <option value="">{{ t('invoice.all_statuses') }}</option>
          <option value="draft">{{ t('status.draft') }}</option>
          <option value="issued">{{ t('status.issued') }}</option>
          <option value="sent">{{ t('status.sent') }}</option>
          <option value="reminded">{{ t('status.reminded') }}</option>
          <option value="paid">{{ t('status.paid') }}</option>
          <option value="cancelled">{{ t('status.cancelled') }}</option>
        </select>
        <select v-model="typeFilter" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
          <option value="">{{ t('invoice.all_types') }}</option>
          <option value="invoice">{{ t('type.invoice') }}</option>
          <option value="proforma">{{ t('type.proforma') }}</option>
          <option value="tax_document">{{ t('type.tax_document') }}</option>
          <option value="cancellation">{{ t('type.cancellation') }}</option>
          <option value="credit_note">{{ t('type.credit_note') }}</option>
          <option value="rent_calendar">{{ t('type.rent_calendar') }}</option>
          <option value="advance_calendar">{{ t('type.advance_calendar') }}</option>
        </select>
        <div class="min-w-48 flex-1 max-w-xs">
          <SearchableSelect
            :model-value="clientFilter === '' ? null : clientFilter"
            @update:model-value="(v) => clientFilter = v === null ? '' : v"
            :options="clients.map(c => ({ value: c.id, label: c.company_name, secondary: c.ic ?? undefined }))"
            :placeholder="t('project.all_clients')"
          />
        </div>
        <select v-model="currencyFilter" class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
          <option value="">{{ t('invoice.all_currencies') }}</option>
          <option v-for="c in currencies" :key="c.id" :value="c.code">{{ c.code }}</option>
        </select>
        <EntityTagFilter v-if="tagsEnabled" v-model="selectedTags" resource="invoices" />
        <!-- Kategorie tržby: výběr 1:N + přepínač, jestli se vybrané mají ukázat, nebo
             naopak schovat. Přepínač se objeví až s výběrem — bez něj nemá co přepínat
             a lišta by měla o jeden trvale zbytečný select víc. -->
        <MultiSelectFilter
          v-model="revenueCategoryIds"
          :options="revenueCategoryOptions"
          :label="t('invoice.revenue_category_filter_all')"
          :active-label="revenueCategoryMode === 'exclude'
            ? t('invoice.revenue_category_filter_excluded')
            : t('invoice.revenue_category_filter')"
          :title="t('invoice.revenue_category_filter_hint')"
          :tone="revenueCategoryMode === 'exclude' ? 'warning' : 'primary'"
        />
        <select v-if="revenueCategoryIds.length" v-model="revenueCategoryMode"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm"
          :title="t('invoice.revenue_category_filter_hint')">
          <option value="include">{{ t('invoice.revenue_category_filter_mode_include') }}</option>
          <option value="exclude">{{ t('invoice.revenue_category_filter_mode_exclude') }}</option>
        </select>
        <select v-model="yearFilter" :disabled="!!dateFrom || !!dateTo"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm disabled:opacity-50">
          <option value="">{{ t('invoice.all_years') }}</option>
          <option v-for="y in yearOptions" :key="y" :value="y">{{ y }}</option>
        </select>
        <select v-model="monthFilter" :disabled="!!dateFrom || !!dateTo || yearFilter === ''"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm disabled:opacity-50"
          :title="t('invoice.month_filter')">
          <option :value="''">{{ t('invoice.all_months') }}</option>
          <option v-for="(label, i) in monthOptions" :key="i + 1" :value="i + 1">{{ label }}</option>
        </select>
        <DateInput v-model="dateFrom" placeholder="Od"
          class="h-9 px-2 border border-neutral-300 rounded-md text-sm" title="Datum od" />
        <DateInput v-model="dateTo" placeholder="Do"
          class="h-9 px-2 border border-neutral-300 rounded-md text-sm" title="Datum do" />
        <button v-if="dateFrom || dateTo" @click="dateFrom = ''; dateTo = ''"
          class="cursor-pointer h-9 px-2 text-xs text-neutral-500 hover:text-neutral-700">{{ t('invoice.clear_date_filter') }}</button>
        <label class="flex items-center gap-1.5 text-sm text-neutral-700 px-2">
          <input v-model="overdueOnly" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
          {{ t('invoice.overdue_only') }}
        </label>
        <label class="flex items-center gap-1.5 text-sm text-neutral-700 px-2" data-test="filter-retention-open">
          <input v-model="retentionOpenOnly" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
          {{ t('invoice.retention.filter_open') }}
        </label>
        <label class="flex items-center gap-1.5 text-sm text-neutral-700 px-2">
          <input v-model="unpaidOnly" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
          {{ t('invoice.unpaid_only') }}
        </label>
        <!-- Neuhrazené K DATU X (task #4) — stav úhrady k historickému dni, ne dnešní
             status. Odlišné od "unpaidOnly" výše, proto vlastní datumové pole s popiskem,
             ne další zaškrtávátko vedle stejnojmenného filtru. -->
        <label class="flex items-center gap-1.5 text-sm text-neutral-700 px-2" :title="t('invoice.unpaid_as_of_hint')">
          {{ t('invoice.unpaid_as_of_label') }}
          <DateInput v-model="unpaidAsOf"
            class="h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </label>
        <button v-if="unpaidAsOf" @click="unpaidAsOf = ''"
          :title="t('invoice.unpaid_as_of_clear')"
          class="cursor-pointer h-9 px-2 text-xs text-neutral-500 hover:text-neutral-700">✕</button>
        <select v-if="isDoubleEntry" v-model="bookedFilter"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm"
          :title="t('common.booked_filter_all')">
          <option value="">{{ t('common.booked_filter_all') }}</option>
          <option value="1">{{ t('common.booked_badge') }}</option>
          <option value="0">{{ t('common.unbooked_badge') }}</option>
        </select>
        <select v-model="ossReviewFilter"
          class="h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm"
          :title="t('invoice.oss_review_only_hint')">
          <option value="">{{ t('invoice.oss_review_scope.off') }}</option>
          <option value="any">{{ t('invoice.oss_review_scope.any') }}</option>
          <option value="oss">{{ t('invoice.oss_review_scope.oss') }}</option>
          <option value="domestic">{{ t('invoice.oss_review_scope.domestic') }}</option>
        </select>
        <!-- Hodnota dimenze: stejný výběr jako v účetním deníku, jen u firmy se zapnutými dimenzemi. -->
        <div v-if="dimensions.enabled.value" class="basis-full flex flex-col gap-1" data-test="invoice-dimension-filter">
          <DimensionReportFilters :value-ids="dimensionValueIds" :descendants="dimensionDescendants"
            @update:value-ids="dimensionValueIds = $event" @update:descendants="dimensionDescendants = $event" />
          <p class="text-xs text-neutral-500">{{ t('dimensions.document_filter_hint') }}</p>
        </div>
        <DocumentListFilterActions :controller="documentFilters" v-model:company-open="companyFilterOpen" />
      <template #actions>
        <SavedFiltersMenu :ctrl="saved" compact-mobile />
        <DocumentListViewMenu page="invoices" :current-mode="workView?.mode" :table-mode="workTable" :ctrl="tbl" :colors="colors" :work-columns="workColumns"
          :presets="COLUMN_PRESETS" :group-by-month="groupByMonth" @change="workView?.changeMode($event)" @toggle-grouping="toggleGrouping" />
      </template>
      <template #below>
        <DocumentListFilterPanel :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
          :show-actions="false" v-model:company-open="companyFilterOpen" />
      </template>
    </FilterBar>

    <DocumentWorkView ref="workView" page="invoices" :columns="workColumns" :colors="colors" :loading="loading" :get-rows="() => workRows"
      :route-names="['invoice-new', 'invoice-edit', 'invoice-detail']"
      :new-to="auth.canWrite('invoices.create') || auth.isDemo ? { name: 'invoice-new' } : undefined"
      :next-page="page < pages ? () => load(false) : undefined" @saved="refreshLoadedPages().catch(() => undefined)"
      @table-mode="workTable = $event" />
    <div v-show="workTable" class="contents">
    <div v-if="loading" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
      <TableSkeleton :rows="8" :cols="7" />
    </div>

    <div v-else-if="!groups.length" class="bg-surface border border-neutral-200 rounded-lg shadow-sm">
      <EmptyState v-if="hasActiveFilters" variant="filtered"
        :cta="t('common.empty_state.clear_filters')" @action="clearFiltersAndSearch" />
      <EmptyState v-else icon="doc"
        :title="auth.isClientRole ? t('invoice.empty_client') : t('invoice.empty_title')"
        :message="auth.isClientRole ? undefined : t('invoice.empty_hint')"
        :cta="auth.canWrite('invoices.create') || auth.isDemo ? t('invoice.issue_first') : undefined"
        to="/invoices/new" />
    </div>

    <div v-else>

      <!-- Skupiny po měsících -->
      <section v-for="g in groups" :key="g.month" :class="groupByMonth ? 'mb-5' : ''">
        <!-- Měsíční rozdělovník ve stylu účetní knihy: název měsíce vlevo, součet
             v mono vpravo, mezi tím vzduch. Sticky, protože při dvaceti řádcích
             na obrazovce je „ve kterém měsíci jsem" ta nejčastější otázka. -->
        <header v-if="groupByMonth" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 bg-neutral-50/92 border border-neutral-200 rounded-t-lg px-3 py-2.5 mb-0">
          <div class="flex items-baseline gap-2.5 shrink-0">
            <h2 class="text-[13px] font-semibold uppercase tracking-[0.16em] text-neutral-800">{{ formatMonth(g.month) }}</h2>
            <span class="text-[11px] text-neutral-500 tabular-nums">{{ g.count }} {{ g.count === 1 ? t('invoice.doc_1') : (g.count < 5 ? t('invoice.doc_2_4') : t('invoice.doc_5plus')) }}</span>
          </div>
          <span class="hidden sm:block flex-1 h-px bg-gradient-to-r from-neutral-200 to-transparent" aria-hidden="true"></span>
          <!-- Na mobilu se součty musí umět zalomit — `shrink-0` by je vytlačilo
               za pravou hranu a vyrobilo vodorovný scroll celé stránky. -->
          <div class="flex flex-wrap items-center justify-end gap-x-3 gap-y-0.5 min-w-0 text-xs">
            <span v-for="tot in g.totals_per_currency" :key="tot.currency" class="font-mono">
              <span class="text-neutral-500">{{ tot.currency }}:</span>
              <span class="font-semibold text-neutral-900 ml-1">{{ formatMoneyWhole(tot.with_vat, tot.currency) }}</span>
              <span v-if="tot.draft_with_vat !== 0" class="ml-1 text-primary-600"
                :title="t('invoice.prediction_hint', { amount: formatMoneyWhole(tot.draft_with_vat, tot.currency) })">
                → {{ formatMoneyWhole(tot.with_vat + tot.draft_with_vat, tot.currency) }}
                <span class="text-[10px] uppercase tracking-wide text-primary-500">{{ t('invoice.prediction') }}</span>
              </span>
            </span>
          </div>
        </header>

        <!-- Desktop: tabulka -->
        <div class="hidden md:block bg-surface border border-neutral-200" :class="groupByMonth ? 'border-t-0 rounded-b-lg' : 'rounded-lg'">
          <div ref="listBoxes" class="overflow-auto scrollbar-slim" @scroll.passive="onListScroll">
          <table v-column-labels="tbl" class="w-max min-w-full text-sm table-sticky-first singleline-list-table list-stacked-controls" :class="tbl.densityClass.value">
            <thead class="bg-neutral-50 text-neutral-500 text-[11px] uppercase tracking-[0.11em] border-b border-neutral-200" :class="groupByMonth ? '' : 'sticky top-0 z-20 shadow-sm'">
              <tr>
                <th class="px-2 py-2 w-10 text-center">
                  <input
                    type="checkbox"
                    :checked="isGroupSelected(g)"
                    :indeterminate="isGroupSelectionPartial(g)"
                    @change="toggleGroupSelected(g)"
                    :aria-label="groupByMonth ? t('invoice.select_month', { month: formatMonth(g.month) }) : t('common.select_all')"
                    :title="groupByMonth ? t('invoice.select_month', { month: formatMonth(g.month) }) : t('common.select_all')"
                    class="w-5 h-5 cursor-pointer rounded border-neutral-300 text-primary-600 focus:ring-2 focus:ring-primary-500/30"
                  />
                </th>
                <template v-for="c in tbl.orderedColumns.value.filter(c => tbl.isVisible(c.key))" :key="c.key">
                  <th v-if="['kh', 'dimensions', 'vat_classification', 'vat_return_lines', 'document_tags', 'tags'].includes(c.key)" scope="col" class="py-2 px-3 text-xs uppercase tracking-wide font-medium text-neutral-500 text-left" v-bind="columnDrag.headerAttrs(c.key)"><ColumnDragHandle /> {{ t(c.labelKey) }}</th>
                  <SortableTh v-else v-bind="columnDrag.headerAttrs(c.key)" reorderable :label="t(c.labelKey)" :sort-key="c.key" :sort="tbl.sort.value"
                    :align="['amount', 'amount_czk', 'exchange_rate', 'base', 'vat', 'total', 'paid_total', 'remaining_amount'].includes(c.key) ? 'right' : 'left'"
                    @toggle="onSortToggle" >
                    <template #trailing><DocumentListColumnFilter :controller="documentFilters" :field="filterColumn[c.key] ?? c.key" /></template>
                  </SortableTh>
                </template>
                <th class="px-1 py-2 w-8">
                  <button v-if="tbl.sort.value" type="button" class="inline-flex h-6 w-6 items-center justify-center rounded text-neutral-500 hover:bg-neutral-200 hover:text-neutral-800"
                    :title="t('common.reset_sort')" :aria-label="t('common.reset_sort')" @click.stop="clearSort">×</button>
                  <span v-else class="sr-only">{{ t('common.expand_items') }}</span>
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100" :class="staggerRows ? 'stagger-in' : ''">
              <!-- <template v-for>, protože k jednomu dokladu patří dva řádky:
                   samotný doklad a jeho rozbalený náhled položek. -->
              <template v-for="(inv, ri) in g.invoices" :key="inv.id">
              <tr
                draggable="true"
                :data-workspace-route="`/invoices/${inv.id}`"
                @click="openInvoice(inv, $event)"
                @auxclick.prevent="openInvoice(inv, $event)"
                class="cursor-pointer hover:bg-neutral-50 transition"
                :class="[rowClass(inv), flashedIds.has(inv.id) ? 'row-flash' : '']"
                :data-row-active="rowIndexById.get(inv.id) === activeIndex"
                :style="staggerRows ? { '--i': ri } : undefined"
              >
                <td class="px-2 py-2.5 text-center" @click.stop>
                  <div class="flex items-center justify-center gap-1.5">
                    <WorkspaceDragHandle />
                    <input
                      type="checkbox"
                      :checked="selectedIds.includes(inv.id)"
                      @change="toggleSelected(inv.id)"
                      class="w-5 h-5 cursor-pointer rounded border-neutral-300 text-primary-600 focus:ring-2 focus:ring-primary-500/30"
                    />
                  </div>
                </td>
                <template v-for="c in tbl.orderedColumns.value.filter(c => tbl.isVisible(c.key))" :key="c.key">
                <td v-if="c.key === 'number'" :data-custom-color="!!colors.color('number')" :style="colors.cellStyle('number')" class="px-3 py-2.5 font-mono text-xs">
                  <RouterLink class="row-link" :to="`/invoices/${inv.id}`" @click.stop="listNav.markOpen(inv.id)" @auxclick.stop="listNav.markOpen(inv.id)">
                    <span v-if="inv.varsymbol">{{ inv.varsymbol }}</span>
                    <span v-else class="text-neutral-400">{{ rowNumber(inv) }}</span>
                  </RouterLink>
                  <!-- Štítek říká, KTERÝ konec nejistoty doklad nese. Bez něj by filtr
                       „vše nejisté" byl nerozlišený seznam dvou různých otázek. -->
                  <span v-if="inv.calendar_id" class="ml-1 px-1 py-0.5 rounded bg-neutral-100 text-neutral-600 text-[10px] font-sans font-semibold whitespace-nowrap">{{ t('invoice.calendar.instalment_badge') }}</span>
                  <span v-if="inv.oss_review_oss" class="ml-1 px-1 py-0.5 rounded bg-warning-50 text-warning-700 text-[10px] font-sans font-semibold whitespace-nowrap"
                    :title="t('invoice.oss_review_badge.oss_hint')">{{ t('invoice.oss_review_badge.oss') }}</span>
                  <span v-if="inv.oss_review_domestic" class="ml-1 px-1 py-0.5 rounded bg-warning-50 text-warning-700 text-[10px] font-sans font-semibold whitespace-nowrap"
                    :title="t('invoice.oss_review_badge.domestic_hint')">{{ t('invoice.oss_review_badge.domestic') }}</span>
                  <span v-if="inv.retention_state && !inv.retention_state.paid" data-test="retention-row-badge"
                    class="ml-1 px-1 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-sans font-semibold whitespace-nowrap"
                    :title="retentionRowTitle(inv)">{{ t('invoice.retention.title') }}</span>
                </td>
                <td v-else-if="c.key === 'client'" :data-custom-color="!!colors.color('client')" :style="colors.cellStyle('client')" class="px-3 py-2.5">
                  <DocumentListCellFilter :controller="documentFilters" field="partner" :value="inv.client_company_name">
                  <div class="font-medium text-neutral-900 truncate max-w-[15rem]" :title="inv.client_company_name">{{ inv.client_company_name }}</div>
                  <div v-if="invoiceListSubtitle(inv)" class="text-xs text-neutral-500 truncate max-w-md" :title="invoiceListSubtitle(inv)!.text"
                    :data-test="`invoice-row-${invoiceListSubtitle(inv)!.kind}`">{{ invoiceListSubtitle(inv)!.text }}</div>
                </DocumentListCellFilter>
                </td>
                <td v-else-if="c.key === 'client_ic'" :data-custom-color="!!colors.color('client_ic')" :style="colors.cellStyle('client_ic')" class="px-3 py-2.5 font-mono text-xs text-neutral-600 whitespace-nowrap">{{ inv.client_ic || '—' }}</td>
                <td v-else-if="c.key === 'client_dic'" :data-custom-color="!!colors.color('client_dic')" :style="colors.cellStyle('client_dic')" class="px-3 py-2.5 font-mono text-xs text-neutral-600 whitespace-nowrap">{{ inv.client_dic || '—' }}</td>
                <td v-else-if="c.key === 'type'" :data-custom-color="!!colors.color('type')" :style="colors.cellStyle('type')" class="px-3 py-2.5 text-center text-xs text-neutral-600">{{ invoiceTypeLabel(inv.invoice_type, inv.is_simplified, inv.is_consumer_sale) }}</td>
                <td v-else-if="c.key === 'issue_date'" :data-custom-color="!!colors.color('issue_date')" :style="colors.cellStyle('issue_date')" class="px-3 py-2.5 text-center text-xs text-neutral-600">{{ formatDate(inv.issue_date) }}</td>
                <td v-else-if="c.key === 'issued'" :data-custom-color="!!colors.color('issued')" :style="colors.cellStyle('issued')" class="px-3 py-2.5 text-center text-xs">
                  <span :class="taxDateClass(inv.tax_date, inv.issue_date)">{{ formatDate(inv.tax_date || inv.issue_date) }}</span>
                </td>
                <td v-else-if="c.key === 'due'" :data-custom-color="!!colors.color('due')" :style="colors.cellStyle('due')" class="px-3 py-2.5 text-center text-xs">
                  <span :class="isOverdue(inv.due_date, inv.status) && !isCalendarType(inv.invoice_type) ? 'text-danger-500 font-medium' : 'text-neutral-600'">
                    {{ formatDate(inv.due_date) }}
                  </span>
                </td>
                <td
                  v-else-if="c.key === 'amount'" :data-custom-color="!!colors.color('amount')"
                  class="amount-cell px-3 py-2.5 text-right font-mono font-semibold text-neutral-900"
                  :style="{ ...colors.cellStyle('amount'), '--bar': amountBarWidth(inv, g) }"
                >
                  {{ formatMoney(inv.amount_to_pay ?? inv.total_with_vat, inv.currency) }}
                </td>
                <td v-else-if="c.key === 'status'" :data-custom-color="!!colors.color('status')" :style="colors.cellStyle('status')" class="px-3 py-2.5 text-center" @click.stop>
                  <!-- Pro koncepty (s právem editace) zobraz tlačítko "Výkaz" místo "KONCEPT" badge — rychlý přístup k modalu. -->
                  <button v-if="inv.status === 'draft' && inv.invoice_type !== 'tax_document' && auth.canWrite('invoices')"
                    @click="openWorkReport(inv.id)"
                    class="cursor-pointer text-xs px-2 py-0.5 rounded border border-primary-500/40 text-primary-700 hover:bg-primary-50 inline-flex items-center gap-1"
                    :title="t('invoice.wr_btn')">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-6m3 6v-4m3 4v-2"/></svg>
                    {{ t('invoice.wr_btn') }}
                  </button>
                  <span v-else class="text-xs px-2 py-0.5 rounded" :class="statusBadgeClass(rowStatus(inv))">
                    {{ statusLabel(rowStatus(inv)) }}
                  </span>
                  <span v-if="inv.sent_at" class="ml-1 text-xs px-1 py-0.5 rounded bg-success-50 text-success-600"
                    :title="t('invoice.sent_at', { date: formatDate(inv.sent_at) })">✉</span>
                  <span v-if="inv.reminder_count > 0" class="ml-1 text-xs px-1 py-0.5 rounded bg-warning-50 text-warning-600 font-semibold"
                    :title="t('invoice.reminder_at', { count: inv.reminder_count, date: formatDate(inv.last_reminder_at) })">⚠ {{ inv.reminder_count }}</span>
                </td>
                <td v-else-if="c.key === 'payment_vs'" :data-custom-color="!!colors.color('payment_vs')" :style="colors.cellStyle('payment_vs')" class="px-3 py-2.5 font-mono text-xs text-neutral-600">
                  <span v-if="inv.payment_varsymbol">{{ inv.payment_varsymbol }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'order_number'" :data-custom-color="!!colors.color('order_number')" :style="colors.cellStyle('order_number')" class="px-3 py-2.5 font-mono text-xs text-neutral-600">
                  <span v-if="inv.supplier_order_number">{{ inv.supplier_order_number }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'paid_at'" :data-custom-color="!!colors.color('paid_at')" :style="colors.cellStyle('paid_at')" class="px-3 py-2.5 text-center text-xs text-neutral-600">
                  <span v-if="inv.paid_at && !inv.nothing_to_pay">{{ formatDate(inv.paid_at) }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'payment_method'" :data-custom-color="!!colors.color('payment_method')" :style="colors.cellStyle('payment_method')" class="px-3 py-2.5 text-center text-xs text-neutral-600">
                  {{ invoicePaymentMethodLabel(t, inv.payment_method, inv.payment_gateway_name) }}
                </td>
                <td v-else-if="c.key === 'booked_at'" :data-custom-color="!!colors.color('booked_at')" :style="colors.cellStyle('booked_at')" class="px-3 py-2.5 text-center text-xs text-neutral-600">
                  <span v-if="inv.booked_at">{{ formatDate(inv.booked_at) }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'exchange_rate'" :data-custom-color="!!colors.color('exchange_rate')" :style="colors.cellStyle('exchange_rate')" class="px-3 py-2.5 text-right font-mono text-xs text-neutral-600">
                  <span v-if="inv.currency !== 'CZK' && inv.exchange_rate">{{ formatRate(inv.exchange_rate) }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'amount_czk'" :data-custom-color="!!colors.color('amount_czk')" :style="colors.cellStyle('amount_czk')" class="px-3 py-2.5 text-right font-mono text-xs text-neutral-600">
                  <!-- BE konvence: CZK dokladům kurz vždy 1 (i kdyby byl v datech); bez kurzu nepočítat -->
                  <span v-if="inv.currency === 'CZK'">{{ formatMoney(inv.total_with_vat, 'CZK') }}</span>
                  <span v-else-if="inv.exchange_rate">{{ formatMoney(inv.total_with_vat * inv.exchange_rate, 'CZK') }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'base'" :data-custom-color="!!colors.color('base')" :style="colors.cellStyle('base')" class="px-3 py-2.5 text-right font-mono text-xs">{{ formatMoney(inv.total_without_vat, inv.currency) }}</td>
                <td v-else-if="c.key === 'vat'" :data-custom-color="!!colors.color('vat')" :style="colors.cellStyle('vat')" class="px-3 py-2.5 text-right font-mono text-xs">{{ formatMoney(inv.total_vat, inv.currency) }}</td>
                <td v-else-if="c.key === 'total'" :data-custom-color="!!colors.color('total')" :style="colors.cellStyle('total')" class="px-3 py-2.5 text-right font-mono text-xs">{{ formatMoney(inv.total_with_vat, inv.currency) }}</td>
                <td v-else-if="c.key === 'project'" :data-custom-color="!!colors.color('project')" :style="colors.cellStyle('project')" class="px-3 py-2.5 text-xs text-neutral-600">{{ inv.project_name || '—' }}</td>
                <td v-else-if="c.key === 'sent_at'" :data-custom-color="!!colors.color('sent_at')" :style="colors.cellStyle('sent_at')" class="px-3 py-2.5 text-center text-xs text-neutral-600">{{ inv.sent_at ? formatDate(inv.sent_at) : '—' }}</td>
                <td v-else-if="c.key === 'paid_total'" :data-custom-color="!!colors.color('paid_total')" :style="colors.cellStyle('paid_total')" class="px-3 py-2.5 text-right font-mono text-xs">{{ formatMoney(inv.paid_total ?? 0, inv.currency) }}</td>
                <td v-else-if="c.key === 'remaining_amount'" :data-custom-color="!!colors.color('remaining_amount')" :style="colors.cellStyle('remaining_amount')" class="px-3 py-2.5 text-right font-mono text-xs"
                  :class="showsRemaining(inv) && (inv.remaining_amount ?? 0) > 0.005 ? 'text-neutral-900' : 'text-neutral-400'">
                  <span v-if="showsRemaining(inv)">{{ formatMoney(inv.remaining_amount ?? 0, inv.currency) }}</span>
                  <span v-else class="text-neutral-300">—</span>
                </td>
                <td v-else-if="c.key === 'vat_breakdown'" :data-custom-color="!!colors.color('vat_breakdown')" :style="colors.cellStyle('vat_breakdown')" class="px-3 py-2.5"><VatBreakdownCell :rows="inv.vat_breakdown" :currency="inv.currency" /></td>
                <td v-else-if="c.key === 'debit_accounts'" :data-custom-color="!!colors.color('debit_accounts')" :style="colors.cellStyle('debit_accounts')" class="px-3 py-2.5 font-mono text-xs">{{ inv.debit_accounts?.join(', ') || '—' }}</td>
                <td v-else-if="c.key === 'credit_accounts'" :data-custom-color="!!colors.color('credit_accounts')" :style="colors.cellStyle('credit_accounts')" class="px-3 py-2.5 font-mono text-xs">{{ inv.credit_accounts?.join(', ') || '—' }}</td>
                <td v-else-if="c.key === 'country'" :data-custom-color="!!colors.color('country')" :style="colors.cellStyle('country')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'country')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'country') }}</span></td>
                <td v-else-if="c.key === 'vat_classification'" :data-custom-color="!!colors.color('vat_classification')" :style="colors.cellStyle('vat_classification')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'vat_classification')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'vat_classification') }}</span></td>
                <td v-else-if="c.key === 'vat_return_lines'" :data-custom-color="!!colors.color('vat_return_lines')" :style="colors.cellStyle('vat_return_lines')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'vat_return_lines')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'vat_return_lines') }}</span></td>
                <td v-else-if="c.key === 'tags'" :data-custom-color="!!colors.color('tags')" :style="colors.cellStyle('tags')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'tags')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'tags') }}</span></td>
                <td v-else-if="c.key === 'document_tags'" :data-custom-color="!!colors.color('document_tags')" :style="colors.cellStyle('document_tags')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'document_tags')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'document_tags') }}</span></td>
                <td v-else-if="c.key === 'note'" :data-custom-color="!!colors.color('note')" :style="colors.cellStyle('note')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'note')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'note') }}</span></td>
                <td v-else-if="c.key === 'internal_note'" :data-custom-color="!!colors.color('internal_note')" :style="colors.cellStyle('internal_note')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'internal_note')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'internal_note') }}</span></td>
                <td v-else-if="c.key === 'journal_notes'" :data-custom-color="!!colors.color('journal_notes')" :style="colors.cellStyle('journal_notes')" class="px-3 py-2.5 text-xs" :title="extraFieldValue(inv, 'journal_notes')"><span class="inline-block align-middle max-w-64 truncate">{{ extraFieldValue(inv, 'journal_notes') }}</span></td>
                <td v-else-if="c.key === 'kh'" :data-custom-color="!!colors.color('kh')" :style="colors.cellStyle('kh')" class="px-3 py-2.5 font-mono text-xs">{{ inv.kh_sections?.join(', ') || '—' }}</td>
                <td v-else-if="c.key === 'dimensions'" :data-custom-color="!!colors.color('dimensions')" :style="colors.cellStyle('dimensions')" class="px-3 py-2.5 text-xs max-w-64 truncate" :title="inv.dimension_labels?.join(' · ')">{{ inv.dimension_labels?.join(' · ') || '—' }}</td>
                <td v-else-if="c.key === 'locked'" :data-custom-color="!!colors.color('locked')" :style="colors.cellStyle('locked')" class="px-2 py-2.5 text-center">
                  <PostingBadge v-if="inv.locked?.journal_entry_id"
                    :booked-at="inv.booked_at" :journal-entry-id="inv.locked.journal_entry_id" />
                  <svg v-else-if="inv.locked?.is_locked" class="w-4 h-4 inline-block text-neutral-400"
                    fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"
                    role="img" :aria-label="lockTitle(inv)">
                    <title>{{ lockTitle(inv) }}</title>
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25z" />
                  </svg>
                </td>
                </template>
                <td class="px-1 py-2.5 w-8 text-center" @click.stop>
                  <button type="button"
                    class="cursor-pointer inline-flex h-6 w-6 items-center justify-center rounded text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-neutral-700"
                    :aria-expanded="expandedId === inv.id"
                    :title="t('common.expand_items')"
                    @click="toggleExpand(inv)">
                    <svg class="h-4 w-4 transition-transform" :class="expandedId === inv.id ? 'rotate-90' : ''"
                      fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                    </svg>
                  </button>
                </td>
              </tr>

              <!-- Náhled položek dokladu. Neklikatelný řádek (žádné @click), aby
                   klik do náhledu neotevřel fakturu — uživatel si tu chce jen číst. -->
              <tr v-if="expandedId === inv.id" class="table-detail-row bg-neutral-50/60">
                <td :colspan="expandedColspan" class="px-6 py-3">
                  <table class="w-full text-xs table-plain">
                    <thead>
                      <tr class="text-neutral-500">
                        <th class="py-1 text-left font-medium">
                          <div class="flex flex-wrap items-center gap-2">
                            <button v-if="inv.locked?.journal_entry_id && auth.canRead('accounting')" type="button" :class="btnOutlineSm('primary')" @click.stop="previewEntryId = inv.locked.journal_entry_id">
                              <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
                              {{ t('accounting.journal.related.preview') }}
                            </button>
                            <span>{{ t('invoice.items_table.description') }}</span>
                          </div>
                        </th>
                        <th class="py-1 text-right font-medium w-24">{{ t('invoice.items_table.qty') }}</th>
                        <th class="py-1 text-right font-medium w-32">{{ t('invoice.items_table.unit_price') }}</th>
                        <th class="py-1 text-right font-medium w-32">{{ t('invoice.items_table.total_incl_vat') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-if="expandedLoading"><td colspan="4" class="py-1 text-neutral-500">{{ t('common.loading') }}</td></tr>
                      <tr v-else-if="!expandedItems?.length"><td colspan="4" class="py-1 text-neutral-500">{{ t('common.no_data') }}</td></tr>
                      <tr v-for="(item, ii) in expandedItems" :key="item.id ?? ii" class="border-t border-neutral-200/70">
                        <td v-if="item.item_kind === 'text'" colspan="4" class="py-1 pr-3 font-medium text-neutral-700 whitespace-pre-wrap">{{ item.description }}</td>
                        <template v-else>
                        <td class="py-1 pr-3 text-neutral-700">{{ item.description }}</td>
                        <td class="py-1 text-right font-mono tabular-nums whitespace-nowrap">{{ formatNumber(item.quantity) }} {{ item.unit }}</td>
                        <td class="py-1 text-right font-mono tabular-nums whitespace-nowrap">{{ formatUnitPrice(item.unit_price_without_vat, inv.currency) }}</td>
                        <td class="py-1 text-right font-mono tabular-nums whitespace-nowrap font-semibold text-neutral-900">{{ formatMoney(item.total_with_vat ?? item.total_without_vat ?? 0, inv.currency) }}</td>
                        </template>
                      </tr>
                    </tbody>
                  </table>
                </td>
              </tr>
              </template>
            </tbody>
          </table>
          </div>
        </div>

        <!-- Mobile: karty -->
        <div class="md:hidden bg-surface border border-t-0 border-neutral-200 rounded-b-lg divide-y divide-neutral-100">
          <div
            v-for="inv in g.invoices"
            :key="`m-${inv.id}`"
            draggable="true"
            :data-workspace-route="`/invoices/${inv.id}`"
            @click="openInvoice(inv, $event)"
            @auxclick.prevent="openInvoice(inv, $event)"
            class="cursor-pointer hover:bg-neutral-50 transition px-3 py-3"
            :class="[rowClass(inv), flashedIds.has(inv.id) ? 'row-flash' : '']"
          >
            <div class="flex items-start gap-3">
              <!-- Telefon: dotyková plocha 44 px kolem zaškrtávátka (vizuálně beze změny). -->
              <label class="flex shrink-0 max-md:-m-3 max-md:p-3 max-md:cursor-pointer" data-test="invoice-card-select" @click.stop>
                <input
                  type="checkbox"
                  :checked="selectedIds.includes(inv.id)"
                  @change="toggleSelected(inv.id)"
                  @click.stop
                  class="mt-0.5 w-5 h-5 cursor-pointer rounded border-neutral-300 text-primary-600 focus:ring-2 focus:ring-primary-500/30"
                />
              </label>
              <div class="flex-1 min-w-0">
                <div class="flex items-baseline justify-between gap-2">
                  <div class="font-medium text-neutral-900 truncate" :data-custom-color="!!colors.color('client')" :style="colors.cellStyle('client')">{{ inv.client_company_name }}</div>
                  <div class="font-mono text-sm font-semibold whitespace-nowrap" :data-custom-color="!!colors.color('amount')" :style="colors.cellStyle('amount')">
                    {{ formatMoney(inv.amount_to_pay ?? inv.total_with_vat, inv.currency) }}
                  </div>
                </div>
                <div class="flex items-baseline justify-between gap-2 mt-0.5 text-xs text-neutral-500">
                  <div class="truncate">
                    <RouterLink class="row-link font-mono" :data-custom-color="!!colors.color('number')" :style="colors.cellStyle('number')" :to="`/invoices/${inv.id}`" @click.stop="listNav.markOpen(inv.id)" @auxclick.stop="listNav.markOpen(inv.id)">
                      <span v-if="inv.varsymbol">{{ inv.varsymbol }}</span>
                      <span v-else class="text-neutral-400">{{ rowNumber(inv) }}</span>
                    </RouterLink>
                    <span class="text-neutral-400"> · </span>
                    <span :data-custom-color="!!colors.color('type')" :style="colors.cellStyle('type')">{{ invoiceTypeLabel(inv.invoice_type, inv.is_simplified, inv.is_consumer_sale) }}</span>
                    <span v-if="inv.calendar_id" class="ml-1 px-1 py-0.5 rounded bg-neutral-100 text-neutral-600 text-[10px] font-semibold whitespace-nowrap">{{ t('invoice.calendar.instalment_badge') }}</span>
                    <template v-if="invoiceListSubtitle(inv)">
                      <span class="text-neutral-400"> · </span>
                      <span v-if="invoiceListSubtitle(inv)!.kind === 'project'" class="truncate" :data-custom-color="!!colors.color('project')" :style="colors.cellStyle('project')">{{ invoiceListSubtitle(inv)!.text }}</span>
                      <span v-else class="truncate" data-test="invoice-card-description">{{ invoiceListSubtitle(inv)!.text }}</span>
                    </template>
                    <span v-if="inv.oss_review_oss" class="ml-1 px-1 py-0.5 rounded bg-warning-50 text-warning-700 text-[10px] font-semibold whitespace-nowrap"
                      :title="t('invoice.oss_review_badge.oss_hint')">{{ t('invoice.oss_review_badge.oss') }}</span>
                    <span v-if="inv.oss_review_domestic" class="ml-1 px-1 py-0.5 rounded bg-warning-50 text-warning-700 text-[10px] font-semibold whitespace-nowrap"
                      :title="t('invoice.oss_review_badge.domestic_hint')">{{ t('invoice.oss_review_badge.domestic') }}</span>
                    <span v-if="inv.retention_state && !inv.retention_state.paid"
                      class="ml-1 px-1 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] font-semibold whitespace-nowrap"
                      :title="retentionRowTitle(inv)">{{ t('invoice.retention.title') }}</span>
                  </div>
                </div>
                <div class="flex items-center justify-between gap-2 mt-2">
                  <div class="text-xs text-neutral-600 whitespace-nowrap">
                    <span :class="taxDateClass(inv.tax_date, inv.issue_date)" :data-custom-color="!!colors.color('issued')" :style="colors.cellStyle('issued')">{{ formatDate(inv.tax_date || inv.issue_date) }}</span>
                    <span class="text-neutral-400"> → </span>
                    <span :class="isOverdue(inv.due_date, inv.status) && !isCalendarType(inv.invoice_type) ? 'text-danger-500 font-medium' : ''" :data-custom-color="!!colors.color('due')" :style="colors.cellStyle('due')">
                      {{ formatDate(inv.due_date) }}
                    </span>
                  </div>
                  <div class="flex items-center gap-1 flex-wrap justify-end" @click.stop :data-custom-color="!!colors.color('status')" :style="colors.cellStyle('status')">
                    <PostingBadge v-if="inv.locked?.journal_entry_id"
                      :booked-at="inv.booked_at" :journal-entry-id="inv.locked.journal_entry_id" />
                    <svg v-else-if="inv.locked?.is_locked" class="w-3.5 h-3.5 text-neutral-400"
                      fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"
                      role="img" :aria-label="lockTitle(inv)">
                      <title>{{ lockTitle(inv) }}</title>
                      <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25z" />
                    </svg>
                    <span v-if="inv.sent_at" class="text-xs px-1 py-0.5 rounded bg-success-50 text-success-600"
                      :title="t('invoice.sent_at', { date: formatDate(inv.sent_at) })">✉</span>
                    <span v-if="inv.reminder_count > 0" class="text-xs px-1 py-0.5 rounded bg-warning-50 text-warning-600 font-semibold"
                      :title="t('invoice.reminder_at', { count: inv.reminder_count, date: formatDate(inv.last_reminder_at) })">⚠ {{ inv.reminder_count }}</span>
                    <!-- Pro koncepty (s právem editace) zobraz tlačítko "Výkaz" místo "KONCEPT" badge — stejně jako v desktop tabulce. -->
                    <button v-if="inv.status === 'draft' && inv.invoice_type !== 'tax_document' && auth.canWrite('invoices')"
                      @click="openWorkReport(inv.id)"
                      class="cursor-pointer text-xs px-2 py-0.5 rounded border border-primary-500/40 text-primary-700 hover:bg-primary-50 inline-flex items-center gap-1 max-md:min-h-9 max-md:px-3"
                      :title="t('invoice.wr_btn')">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-6m3 6v-4m3 4v-2"/></svg>
                      {{ t('invoice.wr_btn') }}
                    </button>
                    <span v-else class="text-xs px-2 py-0.5 rounded" :class="statusBadgeClass(rowStatus(inv))">
                      {{ statusLabel(rowStatus(inv)) }}
                    </span>
                    <div v-if="isPhone && rowMenuActions(inv).some(a => a.show)" data-test="invoice-card-menu"
                      class="[&_[aria-haspopup=menu]]:w-10 [&_[aria-haspopup=menu]]:h-10">
                      <RowActionsMenu :inline-count="0" :actions="rowMenuActions(inv)" />
                    </div>
                  </div>
                </div>
              </div>
            </div>
            <div v-if="mobileExtraFields(inv).length || tbl.isVisible('vat_breakdown')" class="mt-3 ml-8 border-t border-neutral-200 pt-2 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
              <div v-for="field in mobileExtraFields(inv)" :key="field.key" :data-custom-color="!!colors.color(field.key)" :style="colors.cellStyle(field.key)" class="min-w-0">
                <div class="text-neutral-500">{{ field.label }}</div>
                <div class="font-medium text-neutral-800 break-words">{{ field.value }}</div>
              </div>
              <div v-if="tbl.isVisible('vat_breakdown')" class="col-span-2" :data-custom-color="!!colors.color('vat_breakdown')" :style="colors.cellStyle('vat_breakdown')">
                <div class="text-neutral-500 mb-1">{{ t('invoice.col_vat_breakdown') }}</div>
                <VatBreakdownCell :rows="inv.vat_breakdown" :currency="inv.currency" />
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- Po měsících nemá desktop vlastní scroll seznamu, další stránku spouští jen tento cíl. -->
      <div v-if="page < pages" ref="loadMoreTarget" class="text-center text-sm text-neutral-500" :class="groupByMonth ? '' : 'pointer-fine-hidden'">
      </div>
    </div>
    <ListLoadingSpinner :show="loading || loadingMore" />
    <DocumentListFilterFooter :controller="documentFilters" :fetch-insights="fetchDocumentInsights"
      :context-key="documentInsightContext" :selected-ids="selectedIds" />
    </div>

    <div v-if="bulkPdfOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" @click.self="bulkPdfOpen = false">
      <div class="bg-surface rounded-lg shadow-xl w-full max-w-md p-5 space-y-4">
        <div>
          <h2 class="text-lg font-semibold">{{ t('invoice.bulk_pdf_title') }}</h2>
          <p class="text-sm text-neutral-500 mt-1">{{ t('invoice.bulk_pdf_hint', { n: selectedPdfIds.length }) }}</p>
        </div>
        <label class="flex items-start gap-3 cursor-pointer rounded-md border border-neutral-200 bg-neutral-50 p-3">
          <input v-model="bulkPdfSign" type="checkbox"
            class="mt-0.5 w-4 h-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500" />
          <span>
            <span class="block text-sm font-medium text-neutral-800">{{ t('invoice.bulk_pdf_sign') }}</span>
            <span class="block text-xs text-neutral-500 mt-0.5">{{ t('invoice.bulk_pdf_sign_hint') }}</span>
          </span>
        </label>
        <p v-if="selectedPdfIds.length > 100" class="text-sm text-danger-500">
          {{ t('invoice.bulk_pdf_limit') }}
        </p>
        <div class="flex flex-wrap justify-end gap-2 pt-1">
          <button type="button" @click="bulkPdfOpen = false" :disabled="bulkBusy"
            :class="btnOutline('neutral')">
            {{ t('common.cancel') }}
          </button>
          <button type="button" @click="bulkExportPdf" :disabled="bulkBusy || selectedPdfIds.length > 100"
            :class="btnFilled('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 12l-4-4m4 4l4-4M4 20h16" /></svg>
            {{ bulkBusy ? t('common.loading') : t('invoice.bulk_pdf_download') }}
          </button>
        </div>
      </div>
    </div>

    <BulkActionsDialog v-if="bulk.dialog.value" target="invoice"
      :selection="bulk.dialog.value.selection" :selection-count="bulk.dialog.value.selectionCount"
      :filter-selection="bulk.dialog.value.filterSelection" :filter-count="bulk.dialog.value.filterCount"
      @close="bulk.close" @changed="load()" />
    <BulkDimensionsModal v-if="bulkDimsOpen" :ids="selectedIds"
      @close="bulkDimsOpen = false" @done="onBulkDimensionsDone" @failed="onBulkDimensionsFailed" />

    <!-- Hromadné nastavení OSS — dvoufázové: náhled, teprve pak provedení (OSS-7) -->
    <div v-if="ossBulkOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4"
      @click.self="closeBulkOss">
      <div class="bg-surface rounded-lg shadow-xl w-full max-w-3xl max-h-[90vh] overflow-y-auto p-5 space-y-4">
        <div>
          <h2 class="text-lg font-semibold">{{ t('invoice.bulk_oss_title') }}</h2>
          <p class="text-sm text-neutral-500 mt-1">{{ t('invoice.bulk_oss_hint', { n: selectedIds.length }) }}</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('invoice.bulk_oss_scope') }}</label>
            <select v-model="ossBulkForm.scope" @change="ossBulkPreview = null"
              class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="needs_review">{{ t('invoice.bulk_oss_scope_needs_review') }}</option>
              <option value="missing_rate_type">{{ t('invoice.bulk_oss_scope_missing_rate_type') }}</option>
              <option value="oss">{{ t('invoice.bulk_oss_scope_oss') }}</option>
              <option value="all">{{ t('invoice.bulk_oss_scope_all') }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('invoice.bulk_oss_mode') }}</label>
            <select v-model="ossBulkForm.mode" @change="ossBulkPreview = null"
              class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="on">{{ t('invoice.bulk_oss_mode_on') }}</option>
              <option value="off">{{ t('invoice.bulk_oss_mode_off') }}</option>
              <option value="keep">{{ t('invoice.bulk_oss_mode_keep') }}</option>
            </select>
          </div>
        </div>

        <div v-if="ossBulkForm.mode !== 'off'" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('invoice.bulk_oss_country') }}</label>
            <select v-model="ossBulkForm.country" @change="ossBulkPreview = null"
              class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="">{{ t('invoice.bulk_oss_keep_value') }}</option>
              <option v-for="c in euCountries" :key="c.id" :value="c.iso2">{{ c.iso2 }} - {{ c.name_cs }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('invoice.bulk_oss_rate_type') }}</label>
            <select v-model="ossBulkForm.rate_type" @change="ossBulkPreview = null"
              class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="">{{ t('invoice.bulk_oss_keep_value') }}</option>
              <option value="standard">{{ t('oss_rates.type_standard') }}</option>
              <option value="reduced">{{ t('oss_rates.type_reduced') }}</option>
              <option value="second_reduced">{{ t('oss_rates.type_second_reduced') }}</option>
              <option value="super_reduced">{{ t('oss_rates.type_super_reduced') }}</option>
              <option value="parking">{{ t('oss_rates.type_parking') }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('invoice.bulk_oss_supply_type') }}</label>
            <select v-model="ossBulkForm.supply_type" @change="ossBulkPreview = null"
              class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="">{{ t('invoice.bulk_oss_keep_value') }}</option>
              <option value="goods">{{ t('invoice.bulk_oss_supply_goods') }}</option>
              <option value="services">{{ t('invoice.bulk_oss_supply_services') }}</option>
            </select>
          </div>
        </div>

        <label class="flex items-start gap-3 cursor-pointer rounded-md border border-neutral-200 bg-neutral-50 p-3">
          <input v-model="ossBulkForm.clear_needs_review" type="checkbox" @change="ossBulkPreview = null"
            class="mt-0.5 w-4 h-4 rounded border-neutral-300 text-primary-600 focus:ring-primary-500" />
          <span>
            <span class="block text-sm font-medium text-neutral-800">{{ t('invoice.bulk_oss_clear_review') }}</span>
            <span class="block text-xs text-neutral-500 mt-0.5">{{ t('invoice.bulk_oss_clear_review_hint') }}</span>
          </span>
        </label>

        <!-- Rozpad dávky — backend se zastavil u prvního selhání a vrátil, co stihl. -->
        <div v-if="ossBulkFailure" class="rounded-md border border-danger-500/40 bg-danger-50 p-3 space-y-2 text-sm">
          <p class="font-medium text-danger-700">{{ t('invoice.bulk_oss_failure_title') }}</p>
          <p class="text-danger-700">{{ ossBulkFailure.message }}</p>
          <dl class="space-y-1.5 text-xs text-neutral-700">
            <div>
              <dt class="font-medium text-success-700">
                {{ t('invoice.bulk_oss_failure_completed', { n: ossBulkFailure.completed_invoice_ids.length }) }}
              </dt>
              <dd v-if="ossBulkFailure.completed_invoice_ids.length" class="font-mono break-words">
                {{ ossBulkFailure.completed_invoice_ids.map(invoiceLabel).join(', ') }}
              </dd>
            </div>
            <div>
              <dt class="font-medium text-danger-700">{{ t('invoice.bulk_oss_failure_failed_at') }}</dt>
              <dd class="font-mono">
                {{ ossBulkFailure.failed_invoice.varsymbol ?? ('#' + ossBulkFailure.failed_invoice.invoice_id) }}
              </dd>
            </div>
            <div>
              <dt class="font-medium text-warning-700">
                {{ t('invoice.bulk_oss_failure_not_attempted', { n: ossBulkFailure.not_attempted_invoice_ids.length }) }}
              </dt>
              <dd v-if="ossBulkFailure.not_attempted_invoice_ids.length" class="font-mono break-words">
                {{ ossBulkFailure.not_attempted_invoice_ids.map(invoiceLabel).join(', ') }}
              </dd>
            </div>
            <div v-if="ossBulkFailure.pdf_not_invalidated.length">
              <dt class="font-medium text-warning-700">
                {{ t('invoice.bulk_oss_failure_pdf_stale', { n: ossBulkFailure.pdf_not_invalidated.length }) }}
              </dt>
              <dd class="font-mono break-words">
                {{ ossBulkFailure.pdf_not_invalidated.map(invoiceLabel).join(', ') }}
              </dd>
            </div>
          </dl>
          <p class="text-xs text-neutral-600">{{ t('invoice.bulk_oss_failure_retry_hint') }}</p>
        </div>

        <!-- Zápis prošel, ale u části dokladů zůstala v cache stará PDF. -->
        <div v-if="ossBulkStalePdf.length" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 space-y-1 text-sm">
          <p class="font-medium text-warning-700">
            {{ t('invoice.bulk_oss_failure_pdf_stale', { n: ossBulkStalePdf.length }) }}
          </p>
          <p class="font-mono text-xs break-words">{{ ossBulkStalePdf.map(invoiceLabel).join(', ') }}</p>
          <p class="text-xs text-neutral-600">{{ t('invoice.bulk_oss_pdf_stale_hint') }}</p>
        </div>

        <!-- Náhled -->
        <div v-if="ossBulkPreview" class="space-y-3">
          <div class="flex flex-wrap gap-4 text-sm rounded-md border border-neutral-200 bg-neutral-50 p-3">
            <span><strong>{{ ossBulkPreview.summary.documents_to_change }}</strong> {{ t('invoice.bulk_oss_will_change') }}</span>
            <span><strong>{{ ossBulkPreview.summary.items_to_change }}</strong> {{ t('invoice.bulk_oss_items') }}</span>
            <span :class="ossBulkPreview.summary.documents_skipped > 0 ? 'text-warning-600' : ''">
              <strong>{{ ossBulkPreview.summary.documents_skipped }}</strong> {{ t('invoice.bulk_oss_skipped') }}
            </span>
            <span v-if="ossBulkPreview.summary.warnings > 0" class="text-warning-600">
              <strong>{{ ossBulkPreview.summary.warnings }}</strong> {{ t('invoice.bulk_oss_warnings') }}
            </span>
          </div>

          <div class="border border-neutral-200 rounded-md overflow-x-auto max-h-72 overflow-y-auto">
            <table class="w-full text-sm">
              <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide sticky top-0">
                <tr>
                  <th class="px-3 py-2 text-left font-medium">{{ t('invoice.varsymbol') }}</th>
                  <th class="px-3 py-2 text-left font-medium w-28">{{ t('invoice.tax_date') }}</th>
                  <th class="px-3 py-2 text-left font-medium">{{ t('invoice.bulk_oss_result') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <tr v-for="d in ossBulkPreview.documents" :key="d.invoice_id"
                  :class="d.action === 'skip' ? 'bg-warning-50/40' : ''">
                  <td class="px-3 py-2 font-mono text-xs">{{ d.varsymbol ?? ('#' + d.invoice_id) }}</td>
                  <td class="px-3 py-2 font-mono text-xs">{{ d.tax_date ?? '—' }}</td>
                  <td class="px-3 py-2 text-xs">
                    <template v-if="d.action === 'update'">
                      <span class="text-success-600">{{ t('invoice.bulk_oss_change_count', { n: d.changes.length }) }}</span>
                      <div v-for="(w, i) in d.warnings" :key="i" class="text-warning-600 mt-0.5">{{ w }}</div>
                    </template>
                    <span v-else class="text-warning-600">{{ d.skip_detail }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="flex flex-wrap justify-end gap-2 pt-1 border-t border-neutral-200">
          <button type="button" @click="closeBulkOss" :disabled="bulkBusy" :class="btnOutline('neutral')">
            {{ ossBulkFailure || ossBulkStalePdf.length ? t('common.close') : t('common.cancel') }}
          </button>
          <button type="button" @click="runBulkOssPreview" :disabled="bulkBusy" :class="btnOutline('primary')">
            {{ bulkBusy ? t('common.loading') : t('invoice.bulk_oss_preview') }}
          </button>
          <button type="button" @click="applyBulkOss"
            :disabled="bulkBusy || !ossBulkPreview || ossBulkPreview.summary.documents_to_change === 0"
            :class="btnFilled('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('invoice.bulk_oss_apply') }}
          </button>
        </div>
      </div>
    </div>

    <JournalSourceDrawer v-if="previewEntryId" :entry-id="previewEntryId" @close="previewEntryId = null"
      @focus-entry="id => router.push({ name: 'accounting-journal', query: { entry_id: String(id) } })" />

    <!-- Work report modal — otevřený z buttonu "Výkaz" v sloupci Stav. -->
    <WorkReportModal v-if="wrModalInvoiceId > 0"
      v-model="wrModalOpen"
      :invoice-id="wrModalInvoiceId"
      @saved="load(true)" />
    <OriginalPdfBulkUploadModal v-if="originalPdfBulkOpen" @close="originalPdfBulkOpen = false" />
    <BulkMarkPaidModal v-if="bulkMarkPaidRows" :invoices="bulkMarkPaidRows" :thanks-enabled="thanksEnabled"
      @close="bulkMarkPaidRows = null" @confirm="runBulkMarkPaid" />
    <AdvanceVsBulkModal v-if="advanceVsBulkIds" :invoice-ids="advanceVsBulkIds"
      @close="advanceVsBulkIds = null" @applied="onAdvanceVsApplied" />
  </div>
</template>
