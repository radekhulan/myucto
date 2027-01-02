<script setup lang="ts">
import VatClassificationSelect from '@/components/ui/VatClassificationSelect.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import InfoToggle from '@/components/ui/InfoToggle.vue'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import DocumentFieldHint from '@/components/documents/DocumentFieldHint.vue'
import DocumentTipDismiss from '@/components/documents/DocumentTipDismiss.vue'
import { useDocumentWorkEditor } from '@/composables/useDocumentWorkEditor'
import TagInput from '@/components/documents/TagInput.vue'
import { billingSaveNeedsConfirmation } from '@/components/work-reports/billingSaveConfirmation'
import BillingRecap from '@/components/work-reports/BillingRecap.vue'
import ReportBillingEditor from '@/components/work-reports/ReportBillingEditor.vue'
import { workReportBillingApi, type WorkReportBillingSnapshot, type WorkReportBillingPreview } from '@/api/workReportBilling'
import WorkReportDisplaySettings from '@/components/invoices/WorkReportDisplaySettings.vue'
import type { WorkReportDisplayOptions } from '@/api/invoices'
import { useWindowTitle } from '@/composables/useWindowTitle'
import { ref, reactive, computed, onMounted, onBeforeUnmount, watch, nextTick, useId, toRaw } from 'vue'
import { useIsPhone } from '@/composables/useIsPhone'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { useItemDescriptionSuggestions } from '@/composables/useItemDescriptionSuggestions'
import { invoicesApi, type Invoice, type InvoicePayload, type InvoiceItem, type WorkReportItem, type WorkReportMaterial, type InvoiceAttachment, type PaymentMethod, type InvoiceRoundingMode, type PaymentScheduleRow, type CashSettlementResult } from '@/api/invoices'
import { useHotkey } from '@/composables/useHotkey'
import { usePaneDom } from '@/composables/usePaneDom'
import { focusLastRow, focusRowField } from '@/composables/useRowFocus'
import { useToast } from '@/composables/useToast'
import { useDemoMode } from '@/composables/useDemoMode'
import { useI18n } from 'vue-i18n'
import { eshopApi, type PriceLevel } from '@/api/eshop'
import { invoicePaymentMethodLabel } from '@/utils/invoicePaymentMethod'

const { t, locale } = useI18n()
const toast = useToast()
const pageId = useId()
const tagNames = ref<string[]>([])
const storedTagNames = ref<string[]>([])
const editorForm = ref<HTMLFormElement | null>(null)
const paneDom = usePaneDom()
const { blockDemoMutation } = useDemoMode()

// requestSubmit() místo submit(): projde nativní validací formuláře (required,
// DateInput.setCustomValidity) stejně jako klik na Uložit — přímé volání by
// s rozepsaným neplatným datem tiše uložilo poslední platnou hodnotu. Bez
// formuláře (ještě se načítá) zkratka nedělá nic — žádný obcházející fallback.
useHotkey('ctrl+s', (e) => { e.preventDefault(); editorForm.value?.requestSubmit() })
import { clientsApi, type Client, type ViesLookupResult } from '@/api/clients'
import { projectsApi, type Project } from '@/api/projects'
import { codebooksApi, type VatRate, type Currency, type Unit } from '@/api/codebooks'
import { vatClassificationsApi, type VatClassification } from '@/api/vatClassifications'
import { revenueCategoriesApi, type RevenueCategory } from '@/api/revenueCategories'
import { formatDate, formatMoney, formatNumber, formatPercent, formatUnitPrice } from '@/composables/useFormat'
import { hasSubCentPrice, roundUnitPrice, unitPriceDecimals, unitPriceText } from '@/utils/unitPrice'
import { enteredGrossPrice } from '@/utils/stockSalePrice'
import { formatAdjustment } from '@/pages/eshop/priceAdjustment'
import { evalMath } from '@/directives/vMath'
import { apiErrorMessage, numberingSettingsTarget } from '@/api/errors'
import { useEetCapabilities } from '@/composables/useEetCapabilities'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import CountrySelect from '@/components/ui/CountrySelect.vue'
import { rowKey } from '@/utils/rowKey'
import { varsymbolSeriesType } from '@/utils/varsymbol'
import { hasPaymentSchedule, isCalendarType } from '@/utils/invoiceCalendar'
import { defaultNoteFor, noteAfterLanguageChange } from '@/pages/invoices/invoiceDefaultNote'
import { emptyRetention, retentionAllowed, retentionAmount, retentionErrors, retentionFromInvoice, retentionPayload, retentionServerErrors, RETENTION_NOTE_MAX, type RetentionDraft, type RetentionField } from './invoiceRetention'
import StockDescriptionField from '@/components/ui/StockDescriptionField.vue'
import InvoiceTrackingPicker from './InvoiceTrackingPicker.vue'
import { isReturnRow, preselectFromSearch, takenByOtherRows, trackingChoices, trackingKey, type TrackingChoice, type TrackingMode, type TrackingUnit } from './invoiceTracking'
import { applyLineDiscount, canDiscountUnitPrice, legacyListPrice, lineDiscountInputValue, lineDiscountPct, parseLineDiscountInput, quotedListPrice } from './invoiceLineDiscount'
import EmptyState from '@/components/ui/EmptyState.vue'
import ClientFormModal from '@/components/modals/ClientFormModal.vue'
import ClientRegistryCheck from '@/components/clients/ClientRegistryCheck.vue'
import PartnerIdentityLine from '@/components/clients/PartnerIdentityLine.vue'
import PartnerFromCardDialog from '@/components/clients/PartnerFromCardDialog.vue'
import type { PartnerDocumentCheck } from '@/api/partnerIdentity'
import ProjectFormModal from '@/components/modals/ProjectFormModal.vue'
import { stockApi, type StockItemPackagingUnit, type StockItemSearchResult, type Warehouse } from '@/api/stock'
import { stockSearchMatchLabel } from '@/utils/stockSearchMatch'
import { smallAssetsApi, type SmallAsset } from '@/api/smallAssets'
import { assetsApi, type AssetListItem } from '@/api/assets'
import { priceListApi, type PriceListItem } from '@/api/priceList'
import { cashApi, type CashRegister } from '@/api/cash'
import { appIsoDate, addDaysIso } from '@/utils/date'
import DateInput from '@/components/ui/DateInput.vue'
import ItemAccrualFields from '@/components/invoice/ItemAccrualFields.vue'
import ChartAccountSelect from '@/components/accounting/ChartAccountSelect.vue'
import ItemPostingFields from '@/components/accounting/ItemPostingFields.vue'
import DraftPostingPreviewPanel from '@/components/accounting/DraftPostingPreviewPanel.vue'
import { partnerCounterAccount, useEditorPosting } from '@/composables/useEditorPosting'
import { useAccountingPeriodToast } from '@/composables/useAccountingPeriodToast'
import { useItemAccountingView } from '@/composables/useItemAccountingView'
import { useNumberingTemplateToast } from '@/composables/useNumberingTemplateToast'
import { accountingApi, type DraftPostingPreview, type PostingRule } from '@/api/accounting'
import { ICONS, btnFilled, btnIconSm, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { isFeeRow, useRecyclingFeeRows } from './invoiceRecyclingFees'
import { documentVatInputs, itemVatInputs, loadedItemVatCode, type LoadedItemVat } from './itemVatClassification'
import { useResultAccounts } from '@/composables/useResultAccounts'
import DurationInput from '@/components/ui/DurationInput.vue'
import DimensionFields from '@/components/dimensions/DimensionFields.vue'
import ItemDimensionsToggle from '@/components/dimensions/ItemDimensionsToggle.vue'
import RowActionsMenu, { type RowAction } from '@/components/ui/RowActionsMenu.vue'
import NumberSeriesSelect from '@/components/numberSeries/NumberSeriesSelect.vue'
import { useDocumentDimensions, applyPrefill } from '@/composables/useDocumentDimensions'
import { durationTotal, isPreciseUnitPrice, isTimeItem, itemAmount, itemQuantity, syncCreditNoteItemSign, timeItemTotals, unitPriceForAmount, validateDurationInputs, workHours, workRowTotal } from '@/utils/timeBilling'
import ConvertToTextItem from '@/components/invoice/ConvertToTextItem.vue'
import { hasAdvanceLink, zeroInvoice } from './invoiceZero'
import { amountItems, blankTextItem, canConvertToTextItem, isTextItem, textItemPayload } from '@/utils/invoiceTextRow'
import { groupInvoiceStockAvailability, invoiceStockAvailabilityKey, stockSearchBadge } from './invoiceStockAvailability'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import { unchangedRows, useUnitDecimals } from '@/composables/useUnitDecimals'
import { useUnitLabels } from '@/composables/useUnitLabels'
import { SIMPLIFIED_LIMIT_WITH_VAT, simplifiedOnlyClientProblem } from '@/utils/simplifiedOnlyClient'
import { invoiceVatStatusFromSnapshot, type InvoiceVatStatus } from '@/utils/invoiceVatStatus'
import {
  availabilityQuantity,
  availabilityUnit,
  quotedUnitPrice,
  shouldRequoteOnUnitChange,
  usesStockPricingFeatures,
  canApplyQuote,
  canRepriceStockPrice,
  convertUnitPrice,
  priceForMissingQuote,
  initialStockUnit,
  isPriceStillAuto,
  legacyStockSelection,
  packagingRatio,
  quoteFailureFallback,
  quoteQuantity,
  rowUnitOptions,
  planContextRepricing,
  unresolvedStockPrice,
  stockPriceBlocksSave,
  hadValidQuotedPrice,
  rowsToConfirmRepricing,
  clientHasPriceLevel,
  usesStockQuote,
  legacyRestorePrice,
  toBaseQuantity,
  unitAfterQuote,
  type PendingQuote,
  type QuoteMode,
  type StockQuoteState,
} from './invoiceStockPricing'

const supplierStore = useSupplierStore()
const auth = useAuthStore()
const tagsEnabled = computed(() => !auth.isClientRole && supplierStore.currentSupplier?.tags_enabled === true)
// Interní poznámka dokladu (#389): volba firmy, výchozí vypnuto. Bez ní pole není a neposílá se.
const internalNoteEnabled = computed(() => supplierStore.currentSupplier?.invoice_internal_note_enabled === true)
const descriptionSuggest = useItemDescriptionSuggestions()

const route = useRoute()
const router = useRouter()

const isEdit = computed(() => route.params.id !== undefined && route.params.id !== 'new')
const invoiceId = computed(() => (isEdit.value ? Number(route.params.id) : null))

const loaded = ref(false)
const submitting = ref(false)
const loadedRate = ref<{ rate: number; date: string; currency: string; referenceDate: string } | null>(null)
const loadedVatStatus = ref<{ date: string; status: InvoiceVatStatus } | null>(null)
const error = ref('')
const isForce = computed(() => route.query.force === '1')

// Předvolba typu dokladu z URL (`/invoices/new?type=proforma`). Whitelist — nesmí
// projít nic jiného než povolené typy, jinak fallback na běžnou vydanou fakturu.
const queryDocType = computed<'proforma' | 'credit_note' | null>(() => {
  const q = route.query.type
  return q === 'proforma' || q === 'credit_note' ? q : null
})
const editedStatus = ref<string>('draft')
const editedZero = ref(false)
const editedNothingToPay = ref(false)
const issuedPaymentGatewayName = ref<string | null>(null)
const paymentGatewayName = computed(() => editedStatus.value === 'draft'
  ? supplierStore.currentSupplier?.payment_gateway_name
  : issuedPaymentGatewayName.value)
const editedVarsymbol = ref<string | null>(null)
// Původní typ načtené faktury — pro detekci změny typu u vystavené (force-edit),
// která backend přečísluje (uvolní staré číslo z řady, přidělí nové v řadě cílového typu).
const editedType = ref<string>('invoice')
const editedSimplified = ref(false)
const editedTransfer = ref(false)
// True, když u VYSTAVENÉ faktury (force-edit) uživatel přepnul typ → backend přečísluje.
const typeWillRenumber = computed(() =>
  isForce.value && editedStatus.value !== 'draft' && form.value.invoice_type !== editedType.value)
// Náhled čísla, které dostane faktura při Vystavení (pokud user nezadá ruční override).
// Naplní se z API na změnu invoice_type / issue_date — per-supplier per-period live preview.
const varsymbolAutoPreview = ref<string>('')
const varsymbolAutoHasTemplate = ref<boolean>(true)

// Type-aware texty: titulek stránky + popisek pole čísla (proforma / dobropis / faktura).
const editorTitle = computed(() => {
  const suffix = form.value.invoice_type === 'proforma' ? '_proforma'
               : form.value.invoice_type === 'credit_note' ? '_credit_note'
               : ''
  const key = (isEdit.value ? 'invoice.edit_title' : 'invoice.new_title') + suffix
  return t(key)
})
// Platební VS odvozený z čísla dokladu (jen číslice, max 10) — ukazuje se jako placeholder,
// když uživatel vlastní platební VS nevyplní (#249).
const derivedPaymentVs = computed(() => {
  const source = form.value.varsymbol.trim() || editedVarsymbol.value || varsymbolAutoPreview.value || ''
  return source.replace(/\D+/g, '').slice(0, 10)
})
const paymentVsInvalid = computed(() => {
  const vs = form.value.payment_variable_symbol.replace(/\s+/g, '')
  return vs !== '' && !/^\d{1,10}$/.test(vs)
})
const varsymbolLabelKey = computed(() => {
  if (form.value.invoice_type === 'proforma') return 'invoice.varsymbol_label_proforma'
  if (form.value.invoice_type === 'credit_note') return 'invoice.varsymbol_label_credit_note'
  return 'invoice.varsymbol_label'
})

const clients = ref<Client[]>([])  // akumulovaná cache (výsledky hledání + vybraný) — čtou z ní defaults/VIES
// Server-side našeptávač klientů (zákazníků) — SearchableSelect v remote režimu.
const clientOptions = ref<{ value: number; label: string; secondary?: string }[]>([])
const clientsLoading = ref(false)
let clientSearchVersion = 0
const selectedClientOption = ref<{ value: number; label: string; secondary?: string } | null>(null)
function clientToOption(c: Client) {
  return { value: c.id, label: c.company_name, secondary: c.ic ?? undefined }
}
function mergeClients(list: Client[]) {
  const byId = new Map(clients.value.map(c => [c.id, c]))
  for (const c of list) byId.set(c.id, c)
  clients.value = Array.from(byId.values())
}
async function onClientSearch(q: string) {
  const version = ++clientSearchVersion
  clientsLoading.value = true
  try {
    const query = q.trim()
    const res = await clientsApi.list({ q: query || undefined, role: query ? 'all' : 'customers', archived: false, per_page: 50 })
    if (version !== clientSearchVersion) return
    mergeClients(res.data)
    clientOptions.value = res.data.map(clientToOption)
  } catch { /* ignore */ } finally {
    if (version === clientSearchVersion) clientsLoading.value = false
  }
}
// Edit / pre-select: dotáhni klienta podle id (do cache + label), fallback na denorm jméno z faktury.
async function ensureClientLoaded(id: number, fallbackName?: string | null, fallbackIc?: string | null) {
  const existing = clients.value.find(c => c.id === id)
  if (existing) { selectedClientOption.value = clientToOption(existing); return }
  try {
    const full = await clientsApi.get(id)
    mergeClients([full])
    selectedClientOption.value = clientToOption(full)
  } catch {
    selectedClientOption.value = { value: id, label: fallbackName ?? `#${id}`, secondary: fallbackIc ?? undefined }
  }
}
const projects = ref<Project[]>([])
const vatRates = ref<VatRate[]>([])
const vatClassifications = ref<VatClassification[]>([])
const revenueCategories = ref<RevenueCategory[]>([])
const currencies = ref<Currency[]>([])
const units = ref<Unit[]>([])
// Desetinná místa množství podle jednotky (2036): upozornění místo tichého zaokrouhlení.
const { decimalsFor: unitDecimalsFor, tooPrecise: quantityTooPrecise, stepFor: quantityStepFor, mathDecimalsFor: quantityMathDecimals } = useUnitDecimals(units)
const { unitLabel } = useUnitLabels(units, locale)
// Uložené řádky dokladu: řádek beze změny jednotky a množství se nekontroluje (vznikl
// dřív, než jednotka dostala nastavení), stejně jako na serveru.
const storedItemQuantities = ref<Array<{ quantity: unknown; unit?: string | null }>>([])
const storedMatQuantities = ref<Array<{ quantity: unknown; unit?: string | null }>>([])
/** Časový řádek se zadává jako doba (h:mm), množství z ní jen vychází, proto se nekontroluje. */
function itemQtyTooPrecise(item: Parameters<typeof isTimeItem>[0]): boolean {
  return !isTimeItem(item) && quantityTooPrecise(item.quantity, item.unit) && !unchangedItems.value.has(item)
}
function matQtyTooPrecise(m: { quantity: unknown; unit?: string | null }): boolean {
  return quantityTooPrecise(m.quantity, m.unit) && !unchangedMaterials.value.has(m)
}
const priceListItems = ref<PriceListItem[]>([])
const selectedPriceListItemId = ref<number | null>(null)
const resolvingPriceListItem = ref(false)
const hasPriceList = computed(() => !stockEnabled.value && priceListItems.value.length > 0)
const priceListOptions = computed(() => priceListItems.value.map(item => {
  const resolved = item.resolved_price
  return {
    value: item.id,
    label: `${item.code} · ${item.name}`,
    secondary: resolved
      ? `${t(`price_list.price_source.${resolved.catalog_price_source}`)} · ${unitPriceText(resolved.unit_price_without_vat)} ${resolved.target_currency_code}${resolved.catalog_exchange_rate_date ? ` · ${resolved.catalog_exchange_rate_date}` : ''}`
      : undefined,
  }
}))

async function loadPriceListItems() {
  if (stockEnabled.value) {
    priceListItems.value = []
    selectedPriceListItemId.value = null
    return
  }
  const currency = currencies.value.find(item => item.id === form.value.currency_id)?.code
  if (!currency) return
  try {
    const result = await priceListApi.list({
      currency,
      client_id: form.value.client_id ?? undefined,
      rate_date: form.value.invoice_type === 'proforma' ? form.value.issue_date : form.value.tax_date,
      prices_include_vat: form.value.prices_include_vat,
      per_page: 200,
    })
    priceListItems.value = result.data
  } catch {
    priceListItems.value = []
  }
}

// Default jednotka pro běžnou položku — z číselníku (is_default), fallback 'ks'.
function defaultItemUnit(): string {
  return units.value.find(u => u.is_default)?.code || units.value[0]?.code || 'ks'
}

const documentVatStatus = computed(() => {
  const loaded = loadedVatStatus.value
  if (!loaded || loaded.date !== (form.value.tax_date || form.value.issue_date)) return null
  return loaded.status
})
// U vystaveného dokladu k nezměněnému datu má údaj při vystavení přednost před dnešním stavem.
const supplierIsVatPayer = computed(() =>
  documentVatStatus.value?.is_vat_payer ?? supplierStore.currentSupplier?.is_vat_payer ?? true)
// Identifikovaná osoba (§ 6g–6l ZDPH, #94) — neplátce, který ale služby do EU
// fakturuje s přenesenou daňovou povinností (čl. 196 směrnice) a podává SHV.
const supplierIsIdentified = computed(() =>
  documentVatStatus.value?.is_identified ?? supplierStore.currentSupplier?.is_identified ?? false)

// ─── SKLAD (Epic SKLAD, B5) ─────────────────────────────────────────────
// Vše gated stock_enabled — bez modulu se editor nezmění ani o pixel.
const stockEnabled = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.stock_enabled === true)
const stockWarehouses = ref<Warehouse[]>([])
const defaultWarehouseId = computed<number | null>(() => stockWarehouses.value.find(w => w.is_default)?.id ?? stockWarehouses.value[0]?.id ?? null)
// Per-řádek stav dropdownu (remote hledání) — klíčováno indexem; efemérní (jen na
// fokusovaném řádku). Vybraný LABEL naopak držíme podle stock_item_id (M1), aby
// přežil removeItem/moveUp/moveDown (index-mapa by u přesunutého řádku ukázala prázdno).
const stockRowOptions = reactive<Record<number, { value: number; label: string; secondary?: string }[]>>({})
const stockRowLoading = reactive<Record<number, boolean>>({})
const stockOptionById = reactive<Record<number, { value: number; label: string; secondary?: string }>>({})
const stockItemsCache = new Map<number, StockItemSearchResult>()
// Balení karet (issue #17): kódy a poměry k základní jednotce, klíč = stock_item_id.
const stockPackagingById = reactive<Record<number, { base_unit: string; units: StockItemPackagingUnit[] }>>({})
// Karta s balením nebo individuálními cenami (usesStockPricingFeatures). Jen tyhle řádky
// dostanou novou logiku; ostatní jdou původní cestou beze změny.
const stockFeaturesById = reactive<Record<number, boolean>>({})
// Stav automatického nacenění per řádek; klíč je objekt řádku, takže přežije přesun i smazání.
const stockQuoteStates = reactive(new WeakMap<InvoiceItem, StockQuoteState>())
let stockQuoteSeq = 0
// Dostupnost (nezávazný náhled) — jeden batch dotaz na všechny stock_item_id v řádcích.
const availabilityMap = ref<Record<string, string>>({})
let availabilityGeneration = 0

/** Vybraná option pro daný řádek — dle stock_item_id (stabilní přes reorder/smazání). */
function stockSelectedFor(item: InvoiceItem): { value: number; label: string; secondary?: string } | null {
  return item.stock_item_id != null ? (stockOptionById[item.stock_item_id] ?? null) : null
}

async function loadStockWarehouses() {
  if (!stockEnabled.value) return
  try { stockWarehouses.value = await stockApi.listWarehouses(true) } catch { stockWarehouses.value = [] }
}

function rowWarehouseId(item: InvoiceItem): number | null {
  return item.warehouse_id ?? defaultWarehouseId.value
}

// ── Výběr sériových čísel a šarží (karty se sledováním) ──────────────────
// Nabídka kusů (GET /stock/items/{id}/tracking-choices) se drží podle karty a skladu:
// kusy skladem pro prodej, u dobropisu k faktuře kusy, které faktura vydala a dosud se
// nevrátily. Dřív vybrané kusy si řádek pamatuje, aby odškrtnutý kus z nabídky nezmizel.
interface TrackingSource { in_stock: TrackingUnit[]; returnable: TrackingUnit[] | null }
const trackingModeById = reactive<Record<number, TrackingMode>>({})
const trackingData = reactive<Record<string, TrackingSource>>({})
const trackingLoading = reactive<Record<string, boolean>>({})
const trackingFailed = reactive<Record<string, boolean>>({})
const trackingRemembered = new WeakMap<InvoiceItem, TrackingUnit[]>()
const stockRowQuery: Record<number, string> = {}

function trackingDataKey(item: InvoiceItem): string {
  return `${item.stock_item_id ?? 0}|${rowWarehouseId(item) ?? ''}`
}
async function ensureRowTracking(item: InvoiceItem, force = false): Promise<void> {
  if (!item.stock_item_id || (trackingModeById[item.stock_item_id] ?? 'none') === 'none') return
  const key = trackingDataKey(item)
  if (!force && (trackingData[key] || trackingLoading[key])) return
  trackingLoading[key] = true
  trackingFailed[key] = false
  try {
    const res = await stockApi.trackingChoices(item.stock_item_id, { warehouse_id: rowWarehouseId(item), invoice_id: invoiceId.value })
    trackingData[key] = { in_stock: res.in_stock, returnable: res.returnable }
  } catch {
    trackingFailed[key] = true
  } finally {
    trackingLoading[key] = false
  }
}
function rowTrackingMode(item: InvoiceItem): TrackingMode {
  if (!stockEnabled.value || !item.stock_item_id) return 'none'
  return trackingModeById[item.stock_item_id] ?? 'none'
}
function rowIsReturn(item: InvoiceItem): boolean {
  return isReturnRow(form.value.invoice_type, rowBaseQuantity(item))
}
function rowTrackingSource(item: InvoiceItem): TrackingSource | undefined {
  return trackingData[trackingDataKey(item)]
}
function rowTrackingChoices(item: InvoiceItem, rowIndex: number): TrackingChoice[] {
  const data = rowTrackingSource(item)
  const source = rowIsReturn(item) ? (data?.returnable ?? []) : (data?.in_stock ?? [])
  const taken = takenByOtherRows(
    form.value.items.map(it => ({ stock_item_id: it.stock_item_id, warehouse: rowWarehouseId(it), tracking_allocations: it.tracking_allocations })),
    rowIndex, item.stock_item_id!, rowWarehouseId(item),
  )
  return trackingChoices(source, item.tracking_allocations ?? [], trackingRemembered.get(item) ?? [], taken)
}
/** Vratka bez původní faktury (ruční dobropis, záporný řádek): nabídka neexistuje, kus se zadá ručně. */
function rowTrackingFreeText(item: InvoiceItem): boolean {
  return rowIsReturn(item) && !!rowTrackingSource(item) && rowTrackingSource(item)!.returnable === null
}
function rememberSelection(item: InvoiceItem): void {
  const known = trackingRemembered.get(item) ?? []
  const keys = new Set(known.map(u => trackingKey(u)))
  for (const a of item.tracking_allocations ?? []) {
    if (!keys.has(trackingKey(a))) {
      known.push({ ...a })
      keys.add(trackingKey(a))
    }
  }
  trackingRemembered.set(item, known)
}
function onTrackingChange(item: InvoiceItem, value: InvoiceItem['tracking_allocations']): void {
  rememberSelection(item)
  item.tracking_allocations = value ?? []
  rememberSelection(item)
}
function rememberTrackingMode(itemId: number, mode: TrackingMode | undefined): void {
  trackingModeById[itemId] = mode ?? 'none'
}
function onRowWarehouseChange(item: InvoiceItem): void {
  refreshAvailability()
  void ensureRowTracking(item)
}

// Hotovostní vyrovnání (migrace 1327): u formy úhrady „Hotově" nabídneme pokladnu a
// backend z ní při vystavení faktury vyrobí zaúčtovaný příjmový pokladní doklad.
// Jen KORUNOVÉ pokladny — inkaso faktury z valutové pokladny CashDocumentService
// odmítá. Zálohová faktura se takhle vyrovnat nedá (úhrada zálohy vystavuje finální
// doklad, což by odebrání volby neumělo vzít zpět) → volbu u ní vůbec nenabízíme.
const cashRegisters = ref<CashRegister[]>([])
const showCashSettlement = computed(() =>
  form.value.payment_method === 'cash'
  && !auth.isClientRole
  && form.value.invoice_type !== 'proforma'
  && !hasPaymentSchedule(form.value.invoice_type),
)

async function loadCashRegisters() {
  if (auth.isClientRole) return
  try {
    cashRegisters.value = (await cashApi.listRegisters()).filter(r => r.currency_code === 'CZK')
  } catch {
    // Pokladna nemusí být u tenanta vůbec zapnutá — select prostě zůstane prázdný.
    cashRegisters.value = []
  }
}

/**
 * Co backend s pokladním dokladem udělal. `skipped` je legitimní mezistav (koncept,
 * nic k inkasu) — hlásí se jen s důvodem, ať uživatel nečeká doklad, který nevznikl.
 */
function notifyCashSettlement(s?: CashSettlementResult): void {
  if (!s) return
  if (s.status === 'created') {
    toast.success(t('cash_settlement.created', { number: s.doc_number ?? '' }))
  } else if (s.status === 'removed') {
    toast.info(t('cash_settlement.removed'))
  } else if (s.status === 'skipped' && s.reason) {
    toast.info(t(`cash_settlement.reason.${s.reason}`))
  }
}

async function refreshAvailability() {
  if (!stockEnabled.value) return
  const generation = ++availabilityGeneration
  availabilityMap.value = {}
  const groups = groupInvoiceStockAvailability(form.value.items, defaultWarehouseId.value)
  if (groups.length === 0) {
    availabilityMap.value = {}
    return
  }

  try {
    const results = await Promise.all(groups.map(async ({ warehouseId, itemIds }) => ({
      warehouseId,
      values: await stockApi.availability(itemIds, warehouseId ?? undefined),
    })))
    if (generation !== availabilityGeneration) return
    const next: Record<string, string> = {}
    for (const { warehouseId, values } of results) {
      for (const [stockItemId, qty] of Object.entries(values)) {
        next[invoiceStockAvailabilityKey(Number(stockItemId), warehouseId)] = qty
      }
    }
    availabilityMap.value = next
  } catch {
    if (generation === availabilityGeneration) availabilityMap.value = {}
  }
}

async function onStockSearch(rowIndex: number, q: string) {
  stockRowQuery[rowIndex] = q
  stockRowLoading[rowIndex] = true
  try {
    // Stav v nabídce se počítá pro sklad řádku (nebo výchozí), stejně jako dostupnost po výběru.
    const row = form.value.items[rowIndex]
    const res = await stockApi.searchItems(q, 30, row ? rowWarehouseId(row) : defaultWarehouseId.value)
    for (const r of res) {
      stockItemsCache.set(r.id, r)
      rememberPackaging(r)
    }
    stockRowOptions[rowIndex] = res.map(r => {
      const badge = stockSearchBadge(r, n => formatNumber(n, { maximumFractionDigits: 3 }))
      return {
        value: r.id,
        label: `${r.sku} - ${r.name}`,
        secondary: [
          r.matched_unit ? `${r.unit} · ${r.matched_unit}` : r.unit,
          r.search_match ? `${stockSearchMatchLabel(r.search_match, t)}: ${r.search_match.value}` : null,
        ].filter(Boolean).join(' · '),
        badge: badge ? t('stock.availability.in_stock', { qty: badge.qty, unit: badge.unit }) : undefined,
        badgeTone: badge?.tone,
      }
    })
  } catch {
    stockRowOptions[rowIndex] = []
  } finally {
    stockRowLoading[rowIndex] = false
  }
}

function rememberPackaging(si: { id: number; unit: string; units?: StockItemPackagingUnit[] | null; has_customer_prices?: boolean }) {
  if (si.units) stockPackagingById[si.id] = { base_unit: si.unit, units: si.units }
  stockFeaturesById[si.id] = usesStockPricingFeatures(si)
}

/** Karta typu služba zásobu nevede: řádek nemá sklad ani dostupnost a nic se z něj nevydá. */
function rowIsService(item: InvoiceItem): boolean {
  return item.stock_item_id != null && stockItemsCache.get(item.stock_item_id)?.item_type === 'service'
}

/** Řádek karty s balením / individuálními cenami při zapnutém skladu. */
function rowHasStockFeatures(item: InvoiceItem): boolean {
  return stockEnabled.value && item.stock_item_id != null && stockFeaturesById[item.stock_item_id] === true
}

// Cenová hladina dokladu, jinak hladina vybraného odběratele (klient bez hladiny = „Default", nic se nemění).
const selectedClient = computed(() => clients.value.find(c => c.id === form.value.client_id))
// Vystavený doklad: údaje odběratele ve snapshotu (jdou do Knihy DPH a KH) proti kartě.
// Koncept snapshot nemá (bere kartu při vystavení), upozornění se u něj neukáže.
const clientDicCheck = ref<PartnerDocumentCheck | null>(null)
/** Párovací symbol záloh z importu (jen ke čtení), viz api/invoices.ts. */
const advancePairingSymbol = ref<string | null>(null)
const partnerFromCardOpen = ref(false)
const canTakeClientFromCard = computed(() => !!invoiceId.value && !auth.isClientRole && auth.canWrite('invoices'))
async function onClientTakenFromCard(): Promise<void> {
  if (!invoiceId.value) return
  try {
    clientDicCheck.value = (await invoicesApi.get(invoiceId.value)).client_dic_check ?? null
  } catch {
    clientDicCheck.value = null
  }
}
const pricingHasLevel = computed(() =>
  stockEnabled.value && (form.value.price_level_id != null || clientHasPriceLevel(selectedClient.value)))

// Hladiny pro výběr na dokladu. Nacenit jde jen aktivní hladinou (backend jinou odmítne),
// proto i název hladiny odběratele jen u aktivní; neaktivní backend ignoruje.
const priceLevels = ref<PriceLevel[]>([])
const priceLevelsLoaded = ref(false)
const priceLevelOptions = computed(() => priceLevels.value.filter(l => l.is_active))
const clientPriceLevelName = computed(() => {
  const id = (selectedClient.value as { price_level_id?: number | null } | undefined)?.price_level_id
  return id != null ? priceLevelOptions.value.find(l => l.id === id)?.name ?? null : null
})
// Koncept s hladinou, kterou mezitím někdo deaktivoval nebo smazal: zrušit ji (doklad
// se nacení podle odběratele) a říct proč, jinak by nacenění řádků tiše selhávalo.
const priceLevelStale = ref(false)
async function loadPriceLevels() {
  if (!stockEnabled.value || priceLevelsLoaded.value) return
  try {
    priceLevels.value = await eshopApi.listPriceLevels()
    priceLevelsLoaded.value = true
  } catch { priceLevels.value = [] }
}
watch(stockEnabled, (enabled) => { if (enabled) void loadPriceLevels() }, { immediate: true })
watch(() => [priceLevelsLoaded.value, loaded.value] as const, ([levelsReady, invoiceReady]) => {
  const id = form.value.price_level_id
  if (!levelsReady || !invoiceReady || id == null || priceLevelOptions.value.some(l => l.id === id)) return
  form.value.price_level_id = null
  priceLevelStale.value = true
})

/** Řádek se naceňuje backendem: karta s balením / individuálními cenami, nebo odběratel s hladinou. */
function rowUsesQuote(item: InvoiceItem): boolean {
  return usesStockQuote(item, {
    stockEnabled: stockEnabled.value,
    cardFeatures: item.stock_item_id != null && stockFeaturesById[item.stock_item_id] === true,
    clientHasLevel: pricingHasLevel.value,
  })
}

/**
 * Cena ze skladu (karta i nacenění ji vrací vždy bez DPH) v základu cen dokladu. V režimu
 * „ceny s DPH" nese pole ceny řádku brutto, proto se přičte DPH podle sazby řádku. Bez DPH
 * zůstává u neplátce a u přenesené daňové povinnosti, stejně jako v součtech dokladu.
 */
function stockPriceForRow(item: InvoiceItem, net: number): number
function stockPriceForRow(item: InvoiceItem, net: number | null): number | null
function stockPriceForRow(item: InvoiceItem, net: number | null): number | null {
  if (net === null || !form.value.prices_include_vat || !supplierIsVatPayer.value || form.value.reverse_charge) return net
  // Karta se zadanou cenou s DPH: standardní cena jde na řádek přesně, jak ji uživatel zadal
  // (přepočet z ceny bez DPH na šest míst by z 149,90 udělal 149,900001).
  const card = form.value.currency === 'CZK' && item.stock_item_id != null ? stockItemsCache.get(item.stock_item_id) : null
  const entered = enteredGrossPrice(card, net, item.vat_rate_id)
  if (entered !== null) return entered
  const rate = vatRates.value.find(v => v.id === item.vat_rate_id)?.rate_percent ?? 0
  const gross = net * (100 + rate) / 100
  return hasSubCentPrice(net) ? roundUnitPrice(gross) : round2(gross)
}

/** Odběratel bez hladiny u karty bez funkcí: řádek dostane zpět původní cenu karty, jednotka zůstává. */
function restoreLegacyStockPrice(item: InvoiceItem) {
  const si = item.stock_item_id != null ? stockItemsCache.get(item.stock_item_id) : null
  const net = legacyRestorePrice(si)
  if (net === null) return
  const price = stockPriceForRow(item, net)
  item.unit_price_without_vat = price
  item.list_unit_price = si ? stockPriceForRow(item, legacyListPrice(si)) : null
  stockQuoteStates.set(item, { seq: ++stockQuoteSeq, autoPrice: price, source: null, discountPct: null, priceLevel: null })
}

function onStockSelect(rowIndex: number, itemId: number | null) {
  const item = form.value.items[rowIndex]
  if (!item) return
  // Výběr kusů i ceníková cena patří kartě: jiná karta (nebo žádná) je ruší.
  if (item.stock_item_id !== itemId) {
    item.tracking_allocations = []
    item.list_unit_price = null
  }
  item.stock_item_id = itemId
  onItemUnitChange(item)
  if (itemId === null) {
    stockQuoteStates.delete(item)
    void prefillFromProduct(item, null)
    void recyclingFees.onGoodsSelected(item)
    return
  }
  const si = stockItemsCache.get(itemId)
  if (si) {
    stockOptionById[si.id] = { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit }
    rememberPackaging(si)
    rememberTrackingMode(si.id, si.tracking_mode)
    // Karta nalezená podle celého VIN / sériového čísla: kus se rovnou vybere.
    if (!(item.tracking_allocations?.length)) {
      item.tracking_allocations = preselectFromSearch(si.tracking_mode ?? 'none', si.search_match, stockRowQuery[rowIndex] ?? '')
    }
    void ensureRowTracking(item)
    // Sloučené pole (popis = combobox): výběr karty popis přepíše názvem — dosavadní text byl
    // vyhledávací dotaz. Řádek jde dál libovolně přepsat ručně (volný text zůstává první občan).
    item.description = si.name
    // Sazba karty před cenou: v režimu „ceny s DPH" se podle ní dopočte cena řádku.
    if (si.vat_rate_id != null && vatRates.value.some(v => v.id === si.vat_rate_id)) item.vat_rate_id = si.vat_rate_id
    if (form.value.currency !== 'CZK') {
      // Našeptávač vrací CZK. Ani po dobu čekání na nacenění je nevkládat jako cizí měnu.
      item.unit = initialStockUnit(si)
      item.unit_price_without_vat = 0
      item.list_unit_price = null
      stockQuoteStates.set(item, { seq: ++stockQuoteSeq, autoPrice: 0, source: null, discountPct: null })
      void quoteStockRows([item], 'select', item.unit)
    } else if (!usesStockPricingFeatures(si) && !pricingHasLevel.value) {
      // Karta bez balení a bez individuálních cen, odběratel bez hladiny: původní chování
      // beze změny. Doplněná cena se jen zapamatuje (bez requestu), aby šla přecenit,
      // když uživatel vybere odběratele s cenovou hladinou.
      stockQuoteStates.delete(item)
      item.unit = si.unit
      // Cena do řádku VŽDY přes effective_price (EffectivePriceResolver na backendu) —
      // zahrnuje platnou akční cenu. sale_price_without_vat je jen fallback pro starší
      // odpovědi bez toho pole; nikdy nesmí akci obejít.
      const price = si.effective_price ?? si.sale_price_without_vat
      if (price != null) {
        const rowPrice = stockPriceForRow(item, Number(price))
        item.unit_price_without_vat = rowPrice
        item.list_unit_price = stockPriceForRow(item, legacyListPrice(si))
        stockQuoteStates.set(item, { seq: ++stockQuoteSeq, autoPrice: rowPrice, source: null, discountPct: null, priceLevel: null })
      }
      if (si.promo_price != null) {
        toast.info(t('invoice.promo_price_applied', {
          price: formatUnitPrice(stockPriceForRow(item, Number(si.promo_price))),
          label: si.promo_label ?? t('invoice.promo_price_generic'),
        }))
      }
    } else {
      // Nejdřív dosavadní chování: základní jednotka a effective_price ?? sale_price_without_vat.
      // Úspěšné nacenění ho přepíše cenou podle zákazníka, měny a data, u balení i jednotkou
      // (shoda EAN balení → výchozí prodejní jednotka). Když nacenění selže, zůstane řádek
      // i toast o akci přesně jako dřív.
      const legacy = legacyStockSelection(si)
      item.unit = legacy.unit
      if (legacy.price != null) {
        const rowPrice = stockPriceForRow(item, legacy.price)
        item.unit_price_without_vat = rowPrice
        item.list_unit_price = stockPriceForRow(item, legacyListPrice(si))
        stockQuoteStates.set(item, { seq: ++stockQuoteSeq, autoPrice: rowPrice, source: null, discountPct: null, priceLevel: null })
      } else {
        stockQuoteStates.delete(item)
      }
      void quoteStockRows([item], 'select', initialStockUnit(si)).then((quoted) => {
        if (!quoted && quoteFailureFallback('select', si)?.promoToast) {
          toast.info(t('invoice.promo_price_applied', {
            price: formatUnitPrice(stockPriceForRow(item, Number(si.promo_price))),
            label: si.promo_label ?? t('invoice.promo_price_generic'),
          }))
        }
      })
    }
  }
  if (item.warehouse_id == null) item.warehouse_id = defaultWarehouseId.value
  void prefillFromProduct(item, itemId)
  void recyclingFees.onGoodsSelected(item)
  refreshAvailability()
  // Rychlé zadávání: po výběru karty rovnou množství (hodnota označená, číslo ji přepíše).
  void focusRowField('[data-row-qty="inv-item"]', amountRowPosition(rowIndex), paneDom.root())
}

function onItemUnitChange(item: InvoiceItem): void {
  if (!isTimeItem(item)) item.duration_minutes = null
}

/**
 * Nacení skladové řádky přes backend (POST /stock/items/quote): cena bez DPH za zvolenou
 * jednotku podle odběratele, měny a data dokladu (zákaznická cena, akce). Starší odpověď
 * i odpověď na řádek, kterému mezitím uživatel přepsal cenu, se zahodí. false = nacenění
 * selhalo a řádek si nechal dosavadní cenu.
 */
const STOCK_PRICE_FX_KEYS = {
  pending: 'invoice.stock_price_pending',
  missing: 'invoice.stock_price_missing',
  stale: 'invoice.stock_price_stale',
} as const

/** Varování k ceně skladového řádku v měně dokladu (čeká, chybí, nepodařilo se aktualizovat). */
function stockPriceFxKey(item: InvoiceItem): string | null {
  const fx = unresolvedStockPrice(stockQuoteStates.get(item), item.unit_price_without_vat)
  return fx ? STOCK_PRICE_FX_KEYS[fx] : null
}

/** Ruční zápis ceny skladového řádku: cena přestává být automatická, i kdyby byla stejná. */
function markStockPriceManual(item: InvoiceItem): void {
  const state = stockQuoteStates.get(item)
  if (state && !state.manual) stockQuoteStates.set(item, { ...state, manual: true })
}

async function quoteStockRows(rows: InvoiceItem[], mode: QuoteMode, requestUnit?: string, priceUnit?: string): Promise<boolean> {
  if (!stockEnabled.value) return true
  const targets = rows.filter(row => row.stock_item_id != null && (mode === 'select' || canRepriceStockPrice(row.unit_price_without_vat)))
  if (targets.length === 0) return true
  const currency = currencies.value.find(c => c.id === form.value.currency_id)?.code ?? form.value.currency ?? 'CZK'
  const date = (form.value.invoice_type === 'proforma' ? form.value.issue_date : form.value.tax_date) || form.value.issue_date || null
  const foreign = currency !== 'CZK'
  const pending = new Map<string, { item: InvoiceItem; quote: PendingQuote; priceUnit: string; keep: StockQuoteState | null }>()
  const lines = targets.map((item) => {
    const seq = ++stockQuoteSeq
    const previous = stockQuoteStates.get(item)
    // Platnou cenu v měně dokladu výpadek nacenění nesmaže, jen ji označí k ověření.
    const keep = hadValidQuotedPrice(previous, item.unit_price_without_vat, currency, mode)
      ? { ...(previous ?? { autoPrice: null, source: null, discountPct: null, priceLevel: null }), seq, fx: 'stale' as const, priceCurrency: currency, manual: false }
      : null
    stockQuoteStates.set(item, {
      seq,
      autoPrice: previous?.autoPrice ?? null,
      fx: foreign || previous?.fx || (previous?.priceCurrency != null && previous.priceCurrency !== currency) ? 'pending' : undefined,
      source: previous?.source ?? null,
      discountPct: previous?.discountPct ?? null,
      priceLevel: previous?.priceLevel ?? null,
    })
    const unit = requestUnit ?? item.unit
    const key = `q${seq}`
    pending.set(key, {
      item,
      quote: {
        seq,
        stockItemId: item.stock_item_id!,
        requestUnit: unit,
        unitAtRequest: item.unit,
        priceAtRequest: Number(item.unit_price_without_vat),
      },
      priceUnit: priceUnit ?? item.unit,
      keep,
    })
    return { key, stock_item_id: item.stock_item_id!, unit: unit || null, quantity: quoteQuantity(item.quantity) }
  })
  try {
    const res = await stockApi.quoteItems({
      client_id: form.value.client_id ?? null, price_level_id: form.value.price_level_id ?? null, currency, date, lines,
      ...(foreign ? { convert_from_czk: true, exchange_rate: userChangedExchangeRate() ? form.value.exchange_rate : null } : {}),
    })
    for (const line of res.lines ?? []) {
      const target = pending.get(line.key)
      if (!target) continue
      const { item, quote } = target
      if (!canApplyQuote(quote, item, stockQuoteStates.get(item))) continue
      const unit = unitAfterQuote(mode, quote.requestUnit, line)
      const quoted = quotedUnitPrice(line)
      if (quoted === null) {
        if (stockQuoteStates.get(item)?.fx) continue
        // Karta bez ceny v měně dokladu: jednotka (balení) se přepne i tak a dosavadní
        // cena se jen přepočte na novou jednotku. Změna zákazníka / měny řádek nemění.
        if (mode === 'context') continue
        const pack = stockPackagingById[quote.stockItemId]
        const targetUnit = unit ?? item.unit
        if (unit !== null) item.unit = unit
        if (pack && Number.isFinite(quote.priceAtRequest)) {
          const converted = priceForMissingQuote(stockQuoteStates.get(item), quote.priceAtRequest, target.priceUnit, targetUnit, pack.base_unit, pack.units)
          if (converted !== null) {
            item.unit_price_without_vat = converted
            // Ceník v měně dokladu karta nemá, sleva se nedá říct.
            item.list_unit_price = null
            stockQuoteStates.set(item, { seq: quote.seq, autoPrice: converted, source: null, discountPct: null, priceLevel: null })
          }
        }
        continue
      }
      if (unit !== null) item.unit = unit
      const price = stockPriceForRow(item, quoted)
      item.unit_price_without_vat = price
      // Ceníková cena ve stejném základu jako cena řádku (migrace 2035).
      item.list_unit_price = stockPriceForRow(item, quotedListPrice(line))
      stockQuoteStates.set(item, {
        seq: quote.seq,
        autoPrice: price,
        source: line.price_source ?? null,
        discountPct: line.discount_pct ?? null,
        priceLevel: line.price_level ?? null,
        priceCurrency: currency,
      })
      if (mode === 'select' && line.price_source === 'promo') {
        toast.info(t('invoice.promo_price_applied', {
          price: formatMoney(price, currency),
          label: line.promo?.label ?? t('invoice.promo_price_generic'),
        }))
      }
    }
    return true
  } catch {
    return false
  } finally {
    // I chybějící řádek odpovědi a výpadek sítě musí skončit bez falešné ceny. Řádek, který
    // už měl platnou cenu v měně dokladu, si ji nechá s varováním. Nula jen bez platné ceny.
    for (const { item, quote, keep } of pending.values()) {
      const state = stockQuoteStates.get(item)
      if (state?.fx !== 'pending' || !canApplyQuote(quote, item, state)) continue
      if (keep) {
        stockQuoteStates.set(item, { ...keep, autoPrice: Number(item.unit_price_without_vat) })
        continue
      }
      item.unit_price_without_vat = 0
      item.list_unit_price = null
      stockQuoteStates.set(item, { seq: quote.seq, autoPrice: 0, source: null, discountPct: null, fx: 'missing' })
    }
  }
}

/**
 * Explicitní změna jednotky uživatelem u karty s balením / individuálními cenami.
 * Přecení jen tento řádek, a to jen když je cena pořád automatická nebo se mění
 * poměr jednotky. Když nacenění selže, cena zůstane beze změny.
 */
function onStockUnitSelect(item: InvoiceItem, newUnit: string) {
  const oldUnit = item.unit
  item.unit = newUnit
  if (!rowHasStockFeatures(item)) return
  const pack = stockPackagingById[item.stock_item_id!]
  const baseUnit = pack?.base_unit ?? rowBaseUnit(item)
  if (Number(item.unit_price_without_vat) < 0 && oldUnit !== newUnit) {
    item.unit_price_without_vat = convertUnitPrice(Number(item.unit_price_without_vat), oldUnit, newUnit, baseUnit, pack?.units)
    const listPrice = quotedListPrice(item)
    if (listPrice !== null) item.list_unit_price = convertUnitPrice(listPrice, oldUnit, newUnit, baseUnit, pack?.units)
    stockQuoteStates.delete(item)
    return
  }
  if (!shouldRequoteOnUnitChange(stockQuoteStates.get(item), item.unit_price_without_vat, oldUnit, newUnit, baseUnit, pack?.units)) return
  void quoteStockRows([item], 'unit_change', undefined, oldUnit)
}

/** Jednotka v textu dostupnosti: základní jen u balení se známým poměrem, jinak jako dřív. */
function rowAvailabilityUnit(item: InvoiceItem): string {
  if (!rowHasStockFeatures(item)) return item.unit
  const pack = stockPackagingById[item.stock_item_id!]
  return availabilityUnit(item.unit, pack?.base_unit ?? item.unit, pack?.units)
}

function rowBaseUnit(item: InvoiceItem): string {
  if (!item.stock_item_id) return item.unit
  return stockPackagingById[item.stock_item_id]?.base_unit ?? stockItemsCache.get(item.stock_item_id)?.unit ?? item.unit
}

/** Volby jednotky skladového řádku (základní + balení karty); null = běžná položka s číselníkem. */
function rowUnitChoices(item: InvoiceItem): string[] | null {
  const pack = item.stock_item_id ? stockPackagingById[item.stock_item_id] : undefined
  return rowUnitOptions(
    item,
    { stockEnabled: stockEnabled.value, features: rowHasStockFeatures(item) },
    item.stock_item_id ? rowBaseUnit(item) : null,
    pack?.units,
    units.value.map(u => u.code),
  )
}

/** Množství řádku v základní jednotce karty, ve které se hlídá sklad. */
function rowBaseQuantity(item: InvoiceItem): number {
  if (!item.stock_item_id) return Number(item.quantity) || 0
  return toBaseQuantity(item.quantity, item.unit, rowBaseUnit(item), stockPackagingById[item.stock_item_id]?.units ?? [])
}

/** Drobný údaj pod řádkem „= 80 ks", jen u balení se známým poměrem. */
function stockRowBaseQtyText(item: InvoiceItem): string | null {
  if (!rowHasStockFeatures(item)) return null
  const pack = stockPackagingById[item.stock_item_id!]
  if (!pack || !packagingRatio(item.unit, pack.base_unit, pack.units)) return null
  return t('invoice.stock_pricing.base_qty', {
    qty: formatNumber(rowBaseQuantity(item), { maximumFractionDigits: 3 }),
    unit: pack.base_unit,
  })
}

/** Ceníková cena a sleva pod cenou řádku (migrace 2035); null bez ceníku nebo bez rozdílu. */
function lineDiscountHint(item: InvoiceItem): string | null {
  const pct = lineDiscountPct(item.list_unit_price, item.unit_price_without_vat)
  if (pct === null || item.list_unit_price == null) return null
  const params = {
    price: formatNumber(Number(item.list_unit_price), { minimumFractionDigits: 2, maximumFractionDigits: unitPriceDecimals(item.list_unit_price) }),
    pct: formatNumber(Math.abs(pct), { maximumFractionDigits: 2 }),
  }
  // Se slevou zadávanou u řádku je vidět, že se skladový řádek počítá z ceníku karty (ne z ceny hladiny).
  const card = showLineDiscountInput.value && item.stock_item_id != null ? '_card' : ''
  return pct > 0 ? t(`invoice.line_discount.hint_discount${card}`, params) : t(`invoice.line_discount.hint_markup${card}`, params)
}

// Sleva v % zadávaná u řádku. Jen s volbou firmy „rozepsat slevu na PDF", bez ní se editor nemění.
const showLineDiscountInput = computed(() => supplierStore.currentSupplier?.invoice_pdf_show_line_discount === true)
const lineDiscountCols = computed(() => (showLineDiscountInput.value ? 1 : 0))
const itemExtraCols = computed(() => lineDiscountCols.value)

function lineDiscountInput(item: InvoiceItem): string {
  const pct = lineDiscountInputValue(item.list_unit_price, item.unit_price_without_vat)
  return pct === null ? '' : formatNumber(pct, { maximumFractionDigits: 2 })
}

/** Zadaná sleva přecení řádek z ceníkové ceny; neplatný vstup řádek nemění. */
function setLineDiscount(item: InvoiceItem, raw: string): void {
  const pct = parseLineDiscountInput(raw)
  const next = pct === null ? null : applyLineDiscount(item, pct)
  if (!next) return
  item.list_unit_price = next.list_unit_price
  item.unit_price_without_vat = next.unit_price_without_vat
}

// Rozepsaná sleva: každé překreslení řádku (odpověď hledání karty, nacenění) by jinak
// přepsalo text v poli hodnotou spočtenou z ceny, než ho Tab stihne použít.
const lineDiscountDrafts = reactive(new WeakMap<InvoiceItem, string>())

function lineDiscountFieldValue(item: InvoiceItem): string {
  return lineDiscountDrafts.get(item) ?? lineDiscountInput(item)
}

function onLineDiscountInput(item: InvoiceItem, event: Event): void {
  lineDiscountDrafts.set(item, (event.target as HTMLInputElement).value)
}

function onLineDiscountChange(item: InvoiceItem, event: Event): void {
  const input = event.target as HTMLInputElement
  setLineDiscount(item, input.value)
  lineDiscountDrafts.delete(item)
  input.value = lineDiscountInput(item)
}

function onLineDiscountBlur(item: InvoiceItem): void {
  lineDiscountDrafts.delete(item)
}

function flushLineDiscountDrafts(): void {
  for (const item of form.value.items) {
    const raw = lineDiscountDrafts.get(item)
    if (raw === undefined) continue
    setLineDiscount(item, raw)
    lineDiscountDrafts.delete(item)
  }
}

/** Badge zdroje ceny, jen dokud je v řádku automaticky doplněná cena. */
function stockRowPriceBadge(item: InvoiceItem): { label: string; cls: string } | null {
  if (!rowUsesQuote(item)) return null
  const state = stockQuoteStates.get(item)
  if (!state || !isPriceStillAuto(state, item.unit_price_without_vat)) return null
  const customer = 'border-success-500/40 bg-success-50 text-success-600'
  const level = 'border-primary-500/40 bg-primary-50 text-primary-700'
  const levelName = state.priceLevel?.name ?? null
  switch (state.source) {
    case 'price_level_fixed':
      return {
        label: levelName ? t('invoice.stock_pricing.source_price_level', { name: levelName }) : t('invoice.stock_pricing.source_price_level_generic'),
        cls: level,
      }
    case 'price_level_discount':
      return {
        label: levelName && state.discountPct
          ? t('invoice.stock_pricing.source_price_level_discount_pct', { name: levelName, pct: formatAdjustment(state.discountPct, n => formatNumber(n, { maximumFractionDigits: 3 })) })
          : levelName ? t('invoice.stock_pricing.source_price_level', { name: levelName }) : t('invoice.stock_pricing.source_price_level_generic'),
        cls: level,
      }
    case 'customer_fixed':
      return { label: t('invoice.stock_pricing.source_customer_fixed'), cls: customer }
    case 'customer_discount':
      return {
        label: state.discountPct
          ? t('invoice.stock_pricing.source_customer_discount_pct', { pct: formatNumber(Number(state.discountPct), { maximumFractionDigits: 3 }) })
          : t('invoice.stock_pricing.source_customer_discount'),
        cls: customer,
      }
    case 'promo':
      return { label: t('invoice.stock_pricing.source_promo'), cls: 'border-warning-500/40 bg-warning-50 text-warning-600' }
    default:
      return null
  }
}

/** Dostupné množství (string, DECIMAL) pro řádek — undefined = žádný stav (bez karty na skladě). */
function rowAvailability(item: InvoiceItem): string | null {
  if (!item.stock_item_id || rowIsService(item)) return null
  return availabilityMap.value[invoiceStockAvailabilityKey(item.stock_item_id, rowWarehouseId(item))] ?? null
}
function rowAvailabilityInsufficient(item: InvoiceItem): boolean {
  const avail = rowAvailability(item)
  if (avail === null) return false
  // Dostupnost je v základní jednotce: balení se známým poměrem se porovnává přepočtené
  // (10 KT = 80 ks), vše ostatní přesně jako dřív.
  const pack = rowHasStockFeatures(item) ? stockPackagingById[item.stock_item_id!] : undefined
  return Number(avail) < availabilityQuantity(item.quantity, item.unit, pack?.base_unit ?? item.unit, pack?.units)
}

/** Neskladová karta (sada, zboží bez evidence) stav nemá, prázdné „skladem" by mátlo. */
function rowAvailabilityText(item: InvoiceItem): string | null {
  if (!item.stock_item_id || rowIsService(item)) return null
  if (stockItemsCache.get(item.stock_item_id)?.is_stocked === false) return t('stock.availability.not_stocked')
  return t('stock.availability.in_stock', { qty: rowAvailability(item), unit: rowAvailabilityUnit(item) })
}

// Karty otevřené z řádku v nové záložce. Po návratu se načtou znovu a automatická cena se
// podle nich přepočte. Ruční cena, popis i ceny načteného dokladu zůstávají.
const openedStockItems = new Set<number>()
const stockLoads = new Map<number, symbol>()
useReturnRefresh(async () => {
  if (!openedStockItems.size) return
  const opened = new Set(openedStockItems)
  openedStockItems.clear()
  const refreshed = await hydrateStockSelections(opened)
  repriceAutomaticRows(refreshed)
})

async function hydrateStockSelections(only?: Set<number>): Promise<InvoiceItem[]> {
  if (!stockEnabled.value) return []
  const groups = new Map<number, InvoiceItem[]>()
  for (const it of form.value.items) {
    const id = it.stock_item_id
    if (id == null || (only && !only.has(id))) continue
    if (it.warehouse_id == null) it.warehouse_id = defaultWarehouseId.value
    if (!groups.has(id)) groups.set(id, [])
    groups.get(id)!.push(it)
  }
  if (!groups.size) return []
  const request = Symbol()
  const refreshed: InvoiceItem[] = []
  await Promise.all([...groups].map(async ([id, rows]) => {
    stockLoads.set(id, request)
    try {
      const si = await stockApi.getItem(id)
      const units = si.units ?? (await stockApi.getItemPackaging(id)).units
      if (stockLoads.get(id) !== request || !units) return
      stockItemsCache.set(si.id, {
        id: si.id, sku: si.sku, name: si.name, unit: si.unit, vat_rate_id: si.vat_rate_id,
        sale_price_without_vat: si.sale_price_without_vat, sale_price_with_vat: si.sale_price_with_vat ?? null,
        effective_price: si.effective_price, promo_price: si.promo_price,
        promo_label: si.promo_label, promo_qty_available: si.promo_qty_available,
        units, default_sale_unit: si.default_sale_unit ?? null,
        has_customer_prices: si.has_customer_prices, tracking_mode: si.tracking_mode, item_type: si.item_type,
        is_stocked: si.is_stocked,
      })
      rememberTrackingMode(si.id, si.tracking_mode)
      rememberPackaging({ ...si, units })
      for (const it of rows) {
        if (it.stock_item_id !== id) continue
        rememberSelection(it)
        void ensureRowTracking(it)
        if (it.unit === si.unit || units.some(u => u.unit_code === it.unit)) refreshed.push(it)
      }
      stockOptionById[si.id] = { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit }
    } catch { /* karta smazána/nedostupná — necháme jen id, picker zůstane prázdný */ }
  }))
  await refreshAvailability()
  const current = new Set(form.value.items)
  return refreshed.filter(it => it.stock_item_id != null && stockLoads.get(it.stock_item_id) === request && current.has(it))
}

// ─── PRODEJ MAJETKU (1177) ──────────────────────────────────────────────
// Checkbox je čistě UI pomůcka: zapíná našeptávač karet u položek. Účetní obsah nese
// vazba NA ŘÁDKU (small_asset_id / asset_id), ze které backend odvodí výnosový účet
// (642 / 641) i to, že se má karta po vystavení uzavřít. Proto se checkbox nikam
// neukládá — po znovunačtení se sám zapne, když má aspoň jeden řádek vazbu.
const assetSaleMode = ref(false)
const doubleEntry = computed(() => supplierStore.currentSupplier?.accounting_mode === 'double_entry')
// Daňová evidence vede karty dlouhodobého majetku také, prodej kartu vyřadí bez zápisu do deníku.
const assetSaleAvailable = computed(() => doubleEntry.value || supplierStore.currentSupplier?.accounting_mode === 'tax_evidence')

type AssetOption = { value: string; label: string; secondary?: string }
const assetRowOptions = reactive<Record<number, AssetOption[]>>({})
const assetRowLoading = reactive<Record<number, boolean>>({})
// Klíč našeptávače musí nést i DRUH karty — id se mezi tabulkami small_assets a assets
// překrývají, takže samotné číslo by prodalo jinou věc, než uživatel vybral.
const assetOptionByKey = reactive<Record<string, AssetOption>>({})

function assetKeyOf(item: InvoiceItem): string | null {
  if (item.asset_id) return `dhm:${item.asset_id}`
  if (item.small_asset_id) return `dm:${item.small_asset_id}`
  return null
}

function assetSelectedFor(item: InvoiceItem): AssetOption | null {
  const key = assetKeyOf(item)
  if (!key) return null
  // Fallback na název z JOINu — po načtení faktury ještě nic nehledal.
  return assetOptionByKey[key] ?? {
    value: key,
    label: item.asset_name || item.small_asset_name || key,
    secondary: item.asset_id ? t('invoice.asset_sale.kind_long') : t('invoice.asset_sale.kind_small'),
  }
}

async function onAssetSearch(rowIndex: number, q: string) {
  assetRowLoading[rowIndex] = true
  try {
    const [small, long] = await Promise.all([
      smallAssetsApi.list({ status: 'in_use', q, per_page: 20 }).then(r => r.items).catch(() => [] as SmallAsset[]),
      assetsApi.list({ status: 'in_use', q, per_page: 20 }).then(r => r.items).catch(() => [] as AssetListItem[]),
    ])
    const opts: AssetOption[] = [
      ...small.map(c => ({
        value: `dm:${c.id}`,
        label: c.name,
        secondary: `${t('invoice.asset_sale.kind_small')} · ${formatMoney(c.price, 'CZK')}`,
      })),
      ...long.map(a => ({
        value: `dhm:${a.id}`,
        label: a.name,
        secondary: `${t('invoice.asset_sale.kind_long')} · ${a.inventory_number}`,
      })),
    ]
    for (const o of opts) assetOptionByKey[o.value] = o
    assetRowOptions[rowIndex] = opts
  } catch {
    assetRowOptions[rowIndex] = []
  } finally {
    assetRowLoading[rowIndex] = false
  }
}

function onAssetSelect(rowIndex: number, key: string | null) {
  const item = form.value.items[rowIndex]
  if (!item) return
  if (key === null) {
    item.small_asset_id = null
    item.asset_id = null
    return
  }
  const [kind, rawId] = key.split(':')
  const id = Number(rawId)
  item.small_asset_id = kind === 'dm' ? id : null
  item.asset_id = kind === 'dhm' ? id : null
  // Popis předvyplníme názvem karty (prázdný nebo ještě nedotčený řádek), cenu NE —
  // pořizovací cena z karty není prodejní cena a tiché předvyplnění by se lehko
  // přehlédlo. V nabídce ji uživatel vidí jako sekundární text.
  const opt = assetOptionByKey[key]
  if (opt && !item.description.trim()) item.description = opt.label
}

/** Prodej z karty majetku (`?asset_id=`): první řádek nese kartu, cenu a odběratele doplní uživatel. */
async function applyAssetSalePreset() {
  const id = Number(route.query.asset_id)
  if (!Number.isInteger(id) || id <= 0 || !assetSaleAvailable.value) return
  try {
    const asset = await assetsApi.get(id)
    if (asset.status !== 'in_use') {
      toast.warning(t('invoice.asset_sale.not_in_use', { name: asset.name }))
      return
    }
    const key = `dhm:${asset.id}`
    assetOptionByKey[key] = { value: key, label: asset.name, secondary: `${t('invoice.asset_sale.kind_long')} · ${asset.inventory_number}` }
    assetSaleMode.value = true
    onAssetSelect(0, key)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

/** Po načtení faktury: zapni režim, když už nějaký řádek kartu nese. */
function hydrateAssetSelections() {
  if (form.value.items.some(it => it.small_asset_id || it.asset_id)) {
    assetSaleMode.value = true
  }
  const document = documentVatInputs(form.value)
  for (const it of form.value.items) {
    if (it.revenue_account_code) itemDetailsOpen.add(it)
    itemVatLoaded.set(it, { code: it.vat_classification_code ?? null, item: itemVatInputs(it), document })
  }
}

// ─── ÚČET, ČLENĚNÍ DPH A DIMENZE POLOŽKY (F1) ───────────────────────────
// Účet a členění DPH položky jsou „pokročilé" volby: otevře je šipka u řádku stejně jako
// u přijaté faktury (sama, když už položka účet má). Prázdný účet = účet produktu, jeho
// kategorie, pravidlo výnosů, jinak předkontace dokladu — totéž rozhodne zaúčtování.
const resultAccounts = useResultAccounts()
const itemDetailsOpen = reactive(new Set<InvoiceItem>())
const itemAccountsAvailable = computed(() => doubleEntry.value && resultAccounts.available.value)
onMounted(() => { void resultAccounts.load() })

function itemAccountEditable(item: InvoiceItem): boolean {
  return itemAccountsAvailable.value && !item.asset_id && !item.small_asset_id
}
function itemVatEditable(item: InvoiceItem): boolean {
  return supplierIsVatPayer.value && !item.oss_applicable
}
function itemDetailsAvailable(item: InvoiceItem): boolean {
  return itemAccountEditable(item) || itemVatEditable(item)
}
/** V účetním pohledu je účet položky v podřádku pod položkou, ne v detailu. */
const accountColumn = computed(() => accountingView.value && itemAccountsAvailable.value)
/** Účetní pohled nese účet, členění DPH i časové rozlišení položky. */
const accountingViewAvailable = computed(() => form.value.items.some(it => !isTextItem(it)
  && (itemDetailsAvailable(it) || doubleEntry.value || hasAccrual(it))))

// ─── ZAÚČTOVÁNÍ UŽ PŘI ZADÁNÍ (předkontace a protiúčet řádku, náhled, Uložit a zaúčtovat) ───
const editorPosting = useEditorPosting()
const postingErrorToast = useAccountingPeriodToast()
const numberingErrorToast = useNumberingTemplateToast()
onMounted(() => { void editorPosting.load() })
/** Druhy dokladu, které se účtují do deníku (PostingService::POSTABLE_ISSUED_INVOICE_TYPES). */
const POSTABLE_TYPES = ['invoice', 'credit_note', 'tax_document', 'penalty']
const editorPostable = computed(() => editorPosting.enabled.value && POSTABLE_TYPES.includes(form.value.invoice_type))
const canSaveAndPost = computed(() => editorPostable.value && editorPosting.canPost.value && !onlyFreeItems.value
  && (editedStatus.value !== 'draft' || auth.canWrite('invoices.issue')))
/**
 * Pohledávka, která platí bez volby na řádku — nápověda v poli protiúčtu: účet pohledávky
 * z karty odběratele (je v cache klientů editoru), jinak pohledávka z předkontace.
 */
const clientCounterAccount = computed(() => partnerCounterAccount('sale', selectedClient.value))
const defaultCounterSource = computed(() => (clientCounterAccount.value ? 'partner' : 'rule') as 'partner' | 'rule')
const defaultCounterAccount = computed(() => clientCounterAccount.value
  || editorPosting.ruleAccount('invoice.services.issued', 'debit') || '311')
/** Předkontace řádku doplní výnosový účet, který řádek ještě nemá (server pak totéž). */
function applyItemRule(item: InvoiceItem, rule: PostingRule) {
  if (!item.revenue_account_code && rule.credit_account_code) item.revenue_account_code = rule.credit_account_code
}
function itemAccountPlaceholder(item: InvoiceItem): string {
  const account = editorPosting.itemDefaultAccount(previewItems.value.indexOf(item))
  return account ? t('invoice.item_account.placeholder_resolved', { account }) : t('invoice.item_account.placeholder')
}
function itemDetailsRowShown(item: InvoiceItem): boolean {
  return !isTextItem(item) && itemDetailsOpen.has(item) && (itemAccountEditable(item) || itemVatEditable(item))
}
function toggleItemDetails(item: InvoiceItem) {
  if (itemDetailsOpen.has(item)) itemDetailsOpen.delete(item)
  else itemDetailsOpen.add(item)
}

const itemVatLoaded = new WeakMap<object, LoadedItemVat>()
const itemVatChoice = reactive(new Map<InvoiceItem, string | null>())

function itemVatCode(item: InvoiceItem): string | null {
  if (item.oss_applicable) return null
  if (itemVatChoice.has(item)) return itemVatChoice.get(item) ?? null
  return loadedItemVatCode(itemVatLoaded.get(item), item, form.value)
}
function setItemVatCode(item: InvoiceItem, value: string) {
  itemVatChoice.set(item, value === '' ? null : value)
}
// Účet nebo kód odlišný od hlavičky se pozná i na zavřené šipce, stejně jako u přijaté faktury.
function itemDetailsFilled(item: InvoiceItem): boolean {
  const code = itemVatCode(item)
  const header = form.value.vat_classification_code
  return !!item.revenue_account_code || (!!code && !!header && code !== header)
}
// Vynechaný kód server odvodí jako dřív. Výslovný null posílá jen volba „Automaticky",
// aby ji server u podaného období vyhodnotil jako změnu řádku přiznání.
function itemVatPayload(item: InvoiceItem): { vat_classification_code?: string | null } {
  const code = itemVatCode(item)
  return code !== null || (itemVatChoice.has(item) && !item.oss_applicable) ? { vat_classification_code: code } : {}
}

/**
 * Výběr karty předvyplní prázdný účet a prázdné dimenze položky z produktu (produkt >
 * kategorie). Volba uživatele se nepřepisuje; selhání dotazu řádek nijak neblokuje.
 */
// Co položce předvyplnil produkt (a uživatel to nezměnil) — při změně karty se to
// nahradí hodnotami nové karty, ruční volba uživatele zůstává.
const productPrefilledAccount = new WeakMap<object, string>()
const productPrefilledDims = new WeakMap<object, Record<number, number>>()

function applyProductDefaults(item: InvoiceItem, account: string | null, dims: Record<number, number>) {
  const previous = productPrefilledAccount.get(item)
  productPrefilledAccount.delete(item)
  if (previous !== undefined && item.revenue_account_code === previous) item.revenue_account_code = null
  if (!item.revenue_account_code && account && itemAccountsAvailable.value) {
    item.revenue_account_code = account
    productPrefilledAccount.set(item, account)
    itemDetailsOpen.add(item)
  }
  if (docDims.enabled.value && docDims.canEdit.value) {
    const result = applyPrefill(docDims.itemDimsOf(item), productPrefilledDims.get(item) ?? {}, dims)
    docDims.setItemDims(item, result.header)
    productPrefilledDims.set(item, result.autoFilled)
  }
}

async function prefillFromProduct(item: InvoiceItem, productId: number | null) {
  if (productId === null) {
    applyProductDefaults(item, null, {})
    return
  }
  try {
    const d = await stockApi.getPostingDefaults(productId)
    if (item.stock_item_id !== productId) return
    applyProductDefaults(item, d.revenue_account_code, d.dimensions)
  } catch {
    // bez práva na sklad nebo bez nastavení — položka zůstane jak je
  }
}

// ─── ČASOVÉ ROZLIŠENÍ VÝNOSU (384) ──────────────────────────────────────
// Stejně jako u přijatých faktur: období od–do se zadává v účetním pohledu, mimo něj
// má položka jen příznak. Období čte až uzávěrka, faktura se zaúčtuje celá do výnosu
// dne plnění.
function hasAccrual(item: InvoiceItem): boolean {
  return !!item.accrual_from || !!item.accrual_to
}
function accrualFlagTitle(item: InvoiceItem): string {
  return t('accrual_period.flag_title', {
    from: item.accrual_from ? formatDate(item.accrual_from) : '…',
    to: item.accrual_to ? formatDate(item.accrual_to) : '…',
  })
}

// Vypnutí přepínače je zároveň zrušení vazeb — jinak by řádky dál mířily na 641/642,
// aniž by to bylo v UI vidět, a automat by po vystavení kartu prodal „bez příčiny".
watch(assetSaleMode, (on) => {
  if (on) return
  for (const it of form.value.items) {
    it.small_asset_id = null
    it.asset_id = null
  }
})

// „Osvobozeno od daně z příjmů" má smysl jen pro OSVČ (FO): osvobození dle § 4 ZDP
// platí výhradně pro fyzické osoby, u s.r.o. (PO) žádný § 4 není a prodej majetku je
// vždy zdanitelný výnos. U PO proto checkbox skryjeme. Ponecháme ho ale, pokud už je
// příznak zaškrtnutý (legacy/import), aby šel zrušit.
const showIncomeTaxExemptUI = computed(
  () => supplierStore.currentSupplier?.taxpayer_type === 'fo' || form.value.income_tax_exempt,
)

// RC je volba na konkrétním plnění (přenesení daň. povinnosti), ne natvrdo vlastnost
// odběratele → checkbox zobrazíme vždy, když je dodavatel plátce DPH (čistý neplátce
// RC vystavit nemůže) NEBO identifikovaná osoba (#94 — RC u služeb do EU je její
// hlavní use-case). Příznak `reverse_charge` v profilu klienta slouží jen jako default
// předvyplnění při výběru klienta (viz applyClientDefaults), uživatel ho může přepnout.
const showReverseChargeUI = computed(() => supplierIsVatPayer.value || supplierIsIdentified.value)

// Neplátce/IO s RC: částky na dokladu JSOU základ daně (ceny bez DPH) — DPH si
// samovyměří odběratel sazbou své země, česká sazba se neuvádí. Sloupec proto
// místo neutrálního „Celkem" pojmenujeme „Bez DPH", ať je to z dokladu zřejmé.
const nonPayerTotalLabel = computed(() =>
  form.value.reverse_charge ? t('invoice.totals.without_vat') : t('invoice.totals.total'))

// Firma → Dimenze — hlavička a položky; ukládají se až po uložení dokladu.
const docDims = useDocumentDimensions('invoices')

const form = ref<{
  invoice_type: 'invoice' | 'proforma' | 'credit_note' | 'payment_calendar' | 'rent_calendar' | 'advance_calendar'
  parent_invoice_id: number | null
  client_id: number | null
  project_id: number | null
  issue_date: string
  tax_date: string
  due_date: string
  currency_id: number
  currency: string
  reverse_charge: boolean
  /** Zjednodušený daňový doklad plátce nebo doklad neplátce s volitelným odběratelem. */
  is_simplified: boolean
  /** Netisknout odběratele na zjednodušeném dokladu (migrace 2037). */
  hide_customer_on_pdf: boolean
  price_level_id: number | null
  prices_include_vat: boolean
  income_tax_exempt: boolean
  income_tax_exempt_reason: string
  language: 'cs' | 'en'
  supplier_order_number: string
  invoice_description: string
  internal_note: string
  payment_variable_symbol: string
  note_above_items: string
  note_below_items: string
  advance_paid_amount: number
  discount_percent: number
  payment_method: PaymentMethod
  rounding_mode: InvoiceRoundingMode
  cash_register_id: number | null
  auto_send_reminders: boolean
  exchange_rate: number | null
  varsymbol: string  // Ruční override čísla faktury (prázdný = generuje se při issue)
  vat_classification_code: string | null
  revenue_category: string | null
  revenue_category_id: number | null
  items: InvoiceItem[]
  /** § 31/31a ZDPH — rozpis plateb kalendáře. Prázdné u ostatních typů dokladu. */
  payment_schedule: PaymentScheduleRow[]
  /** § 31 ZDPH — nájemní smlouva splátkového kalendáře. */
  calendar_contract_ref: string
}>({
  invoice_type: 'invoice',
  parent_invoice_id: null,
  client_id: null,
  project_id: null,
  issue_date: today(),
  tax_date: today(),
  due_date: supplierDueDate(today()),
  currency_id: 0,
  currency: 'CZK',
  reverse_charge: false,
  is_simplified: false,
  hide_customer_on_pdf: false,
  price_level_id: null,
  prices_include_vat: false,
  income_tax_exempt: false,
  income_tax_exempt_reason: '',
  language: 'cs',
  supplier_order_number: '',
  invoice_description: '',
  internal_note: '',
  payment_variable_symbol: '',
  note_above_items: '',
  note_below_items: '',
  advance_paid_amount: 0,
  discount_percent: 0,
  payment_method: 'bank_transfer',
  // Výchozí zaokrouhlení firmy (migrace 2031); úprava existující faktury ho přepíše uloženým režimem.
  rounding_mode: supplierStore.currentSupplier?.default_rounding_mode ?? 'auto',
  cash_register_id: null,
  auto_send_reminders: true,
  exchange_rate: null,
  varsymbol: '',
  vat_classification_code: null,
  revenue_category: null,
  revenue_category_id: null,
  items: [],
  payment_schedule: [],
  calendar_contract_ref: '',
})

// Pozastávka (zádržné): výjimečná volba v dalších volbách dokladu, jen u faktury.
const retention = ref<RetentionDraft>(emptyRetention())
const retentionServerErr = ref<Partial<Record<RetentionField, string>>>({})
const retentionAvailable = computed(() => retentionAllowed(form.value.invoice_type))
const retentionVisible = computed(() => retentionAvailable.value && retention.value.enabled)
const retentionOptionRevealed = ref(false)
const retentionToggle = ref<HTMLInputElement | null>(null)
const retentionOptionShown = computed(() => retentionAvailable.value && (retention.value.enabled || retentionOptionRevealed.value))
const retentionPreview = computed(() => retentionAmount(retention.value, computed_totals.value.with_vat))
const retentionAmountNow = computed(() => Math.round((computed_totals.value.amount_to_pay - retentionPreview.value) * 100) / 100)
const retentionClientErr = computed(() => retentionVisible.value
  ? retentionErrors(retention.value, computed_totals.value, form.value.due_date)
  : {})
function retentionFieldError(field: RetentionField): string {
  const key = retentionClientErr.value[field]
  return key ? t(key, { max: RETENTION_NOTE_MAX }) : (retentionServerErr.value[field] ?? '')
}
function setRetentionMode(mode: RetentionDraft['mode']) {
  if (retention.value.mode === mode) return
  // Přepnutí zachová vypočtenou částku: z % na Kč ji předvyplní, z Kč na % dopočte procento.
  const total = computed_totals.value.with_vat
  if (mode === 'amount') {
    retention.value.amount = retentionPreview.value > 0 ? retentionPreview.value : null
  } else if (total > 0 && Number(retention.value.amount) > 0) {
    retention.value.percent = Math.round(Number(retention.value.amount) / total * 10000) / 100
  }
  retention.value.mode = mode
  retentionServerErr.value = {}
}
function toggleRetention(on: boolean) {
  retentionOptionRevealed.value = true
  retention.value.enabled = on
  retentionServerErr.value = {}
}

const { accountingView, accountingViewAllowed, toggleAccountingView } = useItemAccountingView(() => form.value.items, itemDetailsOpen, it => !isTextItem(it))

// Recyklační příspěvek (§ 73 z. 542/2020 Sb.): řádek pod zbožím s recyklační kartou.
const recyclingFees = useRecyclingFeeRows({
  items: () => form.value.items,
  context: () => ({
    currency_id: form.value.currency_id,
    exchange_rate: form.value.currency !== 'CZK' ? form.value.exchange_rate : null,
    issue_date: form.value.issue_date || null,
    tax_date: form.value.tax_date || null,
    language: form.value.language,
    prices_include_vat: form.value.prices_include_vat,
    reverse_charge: form.value.reverse_charge,
    vat_payer: supplierIsVatPayer.value,
  }),
  vatPercent: id => vatRates.value.find(v => v.id === id)?.rate_percent ?? 0,
  baseQuantity: item => rowBaseQuantity(item),
  editable: () => !isEdit.value || editedStatus.value === 'draft',
  onWarnings: (warnings) => {
    const names = [...new Set(warnings.map(w => stockItemsCache.get(w.stock_item_id)?.name ?? `#${w.stock_item_id}`))].join(', ')
    if (warnings.some(w => w.code === 'recycling_fee_weight_missing')) toast.warning(t('invoice.recycling_fee.weight_missing', { items: names }))
    if (warnings.some(w => w.code === 'recycling_fee_rate_missing')) toast.warning(t('invoice.recycling_fee.rate_missing', { items: names }))
  },
})
const recyclingFeeMissing = recyclingFees.missing

watch(
  () => [form.value.currency_id, form.value.exchange_rate, form.value.language, form.value.prices_include_vat,
    form.value.reverse_charge, form.value.issue_date, form.value.tax_date] as const,
  () => { if (loaded.value) void recyclingFees.refresh() },
)

/** Sazba řádku příspěvku pro popisek pod popisem („2,5 kg × 8,00 CZK/kg"). */
function recyclingFeeRateText(item: InvoiceItem): string {
  if (item.fee_rate == null) return ''
  const currency = item.fee_rate_currency || 'CZK'
  const rate = formatNumber(Number(item.fee_rate), { minimumFractionDigits: 2, maximumFractionDigits: 4 })
  let text = item.fee_rate_basis === 'kg' && item.fee_weight_kg != null
    ? `${formatNumber(Number(item.fee_weight_kg), { maximumFractionDigits: 4 })} kg × ${rate} ${currency}/kg`
    : t('invoice.recycling_fee.rate_piece', { rate, currency })
  if (item.fee_exchange_rate != null && currency !== form.value.currency) {
    text += ' · ' + t('invoice.recycling_fee.exchange_rate', {
      rate: formatNumber(Number(item.fee_exchange_rate), { minimumFractionDigits: 3, maximumFractionDigits: 6 }),
      pair: currency === 'CZK' ? `CZK/${form.value.currency}` : `CZK/${currency}`,
    })
  }
  return text
}

watch(() => form.value.currency, currency => {
  const stored = loadedRate.value
  form.value.exchange_rate = stored?.currency === currency ? stored.rate : null
  // Ceníková cena platí v původní měně, proti ceně v nové by dala nesmyslnou slevu
  // (500 000 Kč a 25 000 EUR = 95 %). Automaticky naceněné řádky ji dostanou znovu z karty.
  if (loaded.value) for (const item of form.value.items) item.list_unit_price = null
}, { flush: 'sync' })

// Per-faktura přepínač automatických upomínek má smysl jen když je posílá dodavatel
// i klient (cron je AND přes všechny tři úrovně, viz cron-send-reminders.php). Jakmile
// je kterákoli z těch dvou vypnutá, faktuře se auto-upomínky stejně neodešlou → přepínač
// by nic nedělal, proto ho v takovém případě skryjeme. Ruční odeslání funguje vždy.
const remindersAvailable = computed(() =>
  (supplierStore.currentSupplier?.auto_send_reminders ?? true)
  && !!form.value.client_id
  && (clients.value.find(c => c.id === form.value.client_id)?.auto_send_reminders ?? true),
)

function today(): string {
  return appIsoDate()
}

function addDays(date: string, days: number): string {
  return addDaysIso(date, days)
}

// +N kalendářních měsíců se zachováním dne; pokud cílový měsíc nemá takový den
// (31.1. + 1 měsíc → "31.2."), vrátí poslední den cílového měsíce (28./29.2.).
// Datumy parsujeme jako YYYY-MM-DD bez TZ posunu (new Date('2026-01-31') by v záporných
// TZ skočilo na 30.1., pak +1 měsíc = 28.2. místo 1.3.).
function addMonths(date: string, months: number): string {
  const [y, m, d] = date.split('-').map(Number)
  const targetMonthIdx = (m - 1) + months
  const targetYear = y + Math.floor(targetMonthIdx / 12)
  const normalizedMonth = ((targetMonthIdx % 12) + 12) % 12
  const lastDay = new Date(targetYear, normalizedMonth + 1, 0).getDate()
  const day = Math.min(d, lastDay)
  return `${String(targetYear).padStart(4, '0')}-${String(normalizedMonth + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`
}

type DueUnit = 'days' | 'month'

function computeDueDate(issueDate: string, value: number, unit: DueUnit): string {
  return unit === 'month' ? addMonths(issueDate, value) : addDays(issueDate, value)
}

// Splatnost z výchozího nastavení dodavatele (hodnota + jednotka). Fallback 7 dnů,
// dokud supplier store není načtený (např. hard-reload přímo na /invoices/new) —
// onMounted ji pak přepočítá na skutečný supplier default.
function supplierDueDate(issueDate: string): string {
  const sup = supplierStore.currentSupplier
  const value = sup?.default_payment_due_days ?? 7
  const unit: DueUnit = (sup?.default_payment_due_unit ?? 'days') as DueUnit
  return computeDueDate(issueDate, value, unit)
}

// Zrcadlo backendového PaymentDueResolver — jediné místo, kde se ve formuláři
// rozhoduje o splatnosti. Hodnota: zakázka → klient → dodavatel → 7.
// Jednotka: NULL na kterékoli úrovni znamená „zděď z nadřazené", takže se dědí
// od úrovně, ze které pochází hodnota, směrem nahoru (zakázka → klient → dodavatel).
function resolveDueDate(issueDate: string, projectId?: number | null, clientId?: number | null): string {
  const sup = supplierStore.currentSupplier
  const c = clientId ? clients.value.find(x => x.id === clientId) : null
  const p = projectId ? projects.value.find(x => x.id === projectId) : null
  const clientUnit = c?.payment_due_unit ?? sup?.default_payment_due_unit ?? null

  if (p && typeof p.payment_due_days === 'number') {
    return computeDueDate(issueDate, p.payment_due_days, (p.payment_due_unit ?? clientUnit ?? 'days') as DueUnit)
  }
  if (c && typeof c.payment_due_default === 'number') {
    return computeDueDate(issueDate, c.payment_due_default, (clientUnit ?? 'days') as DueUnit)
  }
  return supplierDueDate(issueDate)
}

// RC (přenesená daň. povinnost) je teď jen hlavičkový příznak `reverse_charge` — položky si
// drží nominální sazbu (21 %), daň vynuluje backend (InvoiceMath). Default sazby RC neřeší,
// proto se položky při zaškrtnutí RC už nepřepisují na 0% „CZ-RC".
function defaultVatRateId(): number {
  // Neplátce DPH → vždy 0% Osvobozeno (rate_percent=0, !is_reverse_charge).
  if (!supplierIsVatPayer.value) {
    const zero = vatRates.value.find(v => v.country === 'CZ' && Number(v.rate_percent) === 0 && !v.is_reverse_charge)
      || vatRates.value.find(v => Number(v.rate_percent) === 0 && !v.is_reverse_charge)
    if (zero) return zero.id
  }
  const def = vatRates.value.find(v => v.country === 'CZ' && v.is_default)
    || vatRates.value.find(v => v.is_default)
  return def?.id ?? vatRates.value[0]?.id ?? 0
}

function vatRateLabel(r: VatRate): string {
  const prefix = r.country !== 'CZ' ? `${r.country} ` : ''
  if (Number(r.rate_percent) > 0) return `${prefix}${r.rate_percent} %`
  if (r.is_reverse_charge) return `${prefix}${t('invoice.vat_rate_label.reverse_charge')}`
  return `${prefix}${t('invoice.vat_rate_label.exempt')}`
}

// Řádkový výběr už nenabízí „Reverse charge" (0% CZ-RC) — RC se řeší hlavičkovým checkboxem,
// který nechá nominální sazbu (21 %) a vynuluje daň. Volba RC na řádku by jinak dala 0 %
// bez automatické poznámky „Daň odvede zákazník".
const selectableVatRates = computed(() => vatRates.value.filter(r => !r.is_reverse_charge))
const domesticVatRates = computed(() => selectableVatRates.value.filter(r => r.country === 'CZ'))
const ossAvailable = computed(() => supplierStore.currentSupplier?.oss_enabled === true)
const showOssItemControls = computed(() => ossAvailable.value || form.value.items.some(item => item.oss_applicable))

function vatRatesForItem(item: InvoiceItem): VatRate[] {
  return item.oss_applicable ? selectableVatRates.value : domesticVatRates.value
}

function onOssApplicableChange(item: InvoiceItem): void {
  if (item.oss_applicable) return
  const current = vatRates.value.find(r => r.id === item.vat_rate_id)
  if (current && current.country !== 'CZ') item.vat_rate_id = defaultVatRateId()
}

const ossOriginalPeriodOptions = computed(() => {
  const date = form.value.tax_date || form.value.issue_date
  const match = /^(\d{4})-(\d{2})-\d{2}$/.exec(date || '')
  if (!match) return [] as Array<{ value: string; label: string }>

  const currentIndex = Number(match[1]) * 4 + Math.ceil(Number(match[2]) / 3) - 1
  const firstOssIndex = 2021 * 4 + 2
  const options: Array<{ value: string; label: string }> = []
  for (let index = currentIndex - 1; index >= firstOssIndex; index--) {
    const year = Math.floor(index / 4)
    const quarter = (index % 4) + 1
    options.push({ value: `${year}Q${quarter}`, label: `Q${quarter} ${year}` })
  }
  return options
})

async function loadInvoiceVatRates(): Promise<VatRate[]> {
  const country = supplierStore.currentSupplier?.oss_enabled ? 'ALL' : 'CZ'
  return codebooksApi.vatRates(country, form.value.issue_date).catch(() => [])
}

// Pozná jen nezměněné řádky vytvořené editorem; ruční ani načtené položky se nezahazují.
const automaticItemBaselines = new WeakMap<InvoiceItem, string>()
function automaticItemSignature(item: InvoiceItem): string {
  return JSON.stringify({ ...toRaw(item), order_index: 0 })
}
function rememberAutomaticItem(item: InvoiceItem): void {
  automaticItemBaselines.set(toRaw(item), automaticItemSignature(item))
}
function isUntouchedAutomaticItem(item: InvoiceItem): boolean {
  return !item.id && !item.stock_item_id && !item.small_asset_id && !item.asset_id
    && automaticItemBaselines.get(toRaw(item)) === automaticItemSignature(item)
}

function blankItem(): InvoiceItem {
  // Dobropis = záporné množství (sleva/refundace), default -1
  const qty = form.value.invoice_type === 'credit_note' ? -1 : 1
  const projectRate = projects.value.find(p => p.id === form.value.project_id)?.hourly_rate
  const clientRate = clients.value.find(c => c.id === form.value.client_id)?.hourly_rate
  // Project sazba má přednost; client.hourly_rate je fallback pro faktury bez zakázky.
  const rate = (projectRate && projectRate > 0) ? projectRate
    : (clientRate && clientRate > 0) ? clientRate
    : 0
  const item: InvoiceItem = {
    description: '',
    quantity: qty,
    duration_minutes: null,
    unit: defaultItemUnit(),
    unit_price_without_vat: rate,
    vat_rate_id: defaultVatRateId(),
    order_index: form.value.items.length,
    stock_item_id: null,
    warehouse_id: null,
    small_asset_id: null,
    asset_id: null,
    revenue_account_code: null,
    oss_applicable: false,
    oss_consumer_country: null,
    // Typ sazby se NEpředvyplňuje: do OSS podání jde typ, ne procento, a „základní"
    // dosazené za uživatele je tichá záměna sazby ve státě spotřeby. Prázdno znamená
    // „zatím nezjištěno" a UI na něj upozorní.
    oss_rate_type: null,
    oss_supply_type: 'goods',
    oss_original_period: null,
  }
  rememberAutomaticItem(item)
  return item
}

// Řada z číselníku zvolená v hlavičce konceptu. undefined = beze změny (do payloadu
// nejde), null = výchozí řada druhu. Výběr se ukáže jen u druhu s víc řadami.
const numberSeriesId = ref<number | null | undefined>(undefined)
const numberSeriesType = computed<'invoice' | 'proforma' | 'credit_note'>(() =>
  form.value.invoice_type === 'proforma' || form.value.invoice_type === 'credit_note' ? form.value.invoice_type : 'invoice')
// Synchronně: načtení dokladu mění typ dřív, než se z něj nastaví řada, a ta se nesmí smazat.
watch(numberSeriesType, () => {
  if (numberSeriesId.value != null) numberSeriesId.value = null
}, { flush: 'sync' })

// Náhled čísla faktury — backend zná aktuální counter pro per-supplier templ.
// Volá se při mount + při změně typu / data; cancellation nemá číslo.
async function loadVarsymbolPreview() {
  if (form.value.invoice_type === ('cancellation' as never)) {
    varsymbolAutoPreview.value = ''
    varsymbolAutoHasTemplate.value = true
    return
  }
  try {
    const r = await invoicesApi.previewVarsymbol(
      form.value.invoice_type,
      form.value.issue_date,
      form.value.client_id ?? undefined,
      form.value.revenue_category_id ?? undefined,
      varsymbolSeriesType(form.value.invoice_type, form.value.is_simplified) === 'simplified',
      numberSeriesId.value,
    )
    varsymbolAutoPreview.value = r.varsymbol
    varsymbolAutoHasTemplate.value = r.has_template
  } catch {
    varsymbolAutoPreview.value = ''
    varsymbolAutoHasTemplate.value = false
  }
}
watch(() => [form.value.invoice_type, form.value.issue_date, form.value.client_id, form.value.revenue_category_id, form.value.is_simplified, numberSeriesId.value], () => {
  if (loaded.value && editedStatus.value === 'draft') loadVarsymbolPreview()
})

// Zaškrtnutí zjednodušeného dokladu předvyplní „netisknout odběratele" podle nastavení
// firmy. Jen při změně uživatelem: načtený doklad si volbu nese sám.
function onSimplifiedToggle() {
  if (form.value.is_simplified) {
    form.value.hide_customer_on_pdf = supplierStore.currentSupplier?.simplified_hide_customer_default ?? false
  }
}

const simplifiedTransferBlocked = computed(() => supplierIsVatPayer.value && form.value.invoice_type === 'invoice'
  && form.value.is_simplified && !!supplierStore.currentSupplier?.simplified_no_bank_transfer
  && !(editedStatus.value !== 'draft' && editedType.value === 'invoice' && editedSimplified.value && editedTransfer.value))

// Při změně Vystaveno přepočti Splatnost — priorita zakázka → klient → dodavatel
// řeší resolveDueDate. Jen pro draft / nový (po `loaded`), abys nepřepsal uloženou
// hodnotu při hydrataci nebo u vystavených dokladů.
watch(() => form.value.issue_date, (newIssue) => {
  if (!loaded.value || editedStatus.value !== 'draft' || !newIssue) return
  form.value.due_date = resolveDueDate(newIssue, form.value.project_id, form.value.client_id)
})

// Přepnutí „Vydaná faktura" (/invoices/new) ⇄ „Zálohová faktura" (?type=proforma) z menu je
// stejná route → komponenta se recykluje, onMounted už neproběhne. Bez tohoto watcheru by typ
// zůstal z prvního otevření. Jen v režimu nového dokladu (edit netknutý). Promítne se i do
// titulku, čísla dokladu (loadVarsymbolPreview) a skrytí DUZP u proformy.
watch(() => route.query.type, () => {
  if (isEdit.value) return
  form.value.invoice_type = queryDocType.value ?? 'invoice'
})

// Výchozí poznámka pod položkami z nastavení firmy (#79). Jen pro NOVÝ doklad:
// u existujícího by hydratace jazyka z faktury předvyplnila text do dokladu, který
// ho nikdy neměl — a ten se pak uloží při nejbližším přepočtu.
watch(() => form.value.language, (to, from) => {
  if (isEdit.value || !from || to === from) return
  form.value.note_below_items = noteAfterLanguageChange(
    form.value.note_below_items,
    supplierStore.currentSupplier,
    from,
    to,
  )
})

watch(
  () => [form.value.client_id, form.value.currency_id, form.value.prices_include_vat, form.value.issue_date, form.value.tax_date] as const,
  () => { if (loaded.value) void loadPriceListItems() },
)

// Zákaznické ceny a cenové hladiny: po změně odběratele, měny nebo hladiny dokladu přeceň skladové řádky,
// jejichž cena je pořád ta automaticky doplněná. Karta s funkcemi nebo odběratel s hladinou
// → nacenění; karta bez funkcí u odběratele bez hladiny → zpět původní cena karty.
// Ruční přepis ani ceny načteného dokladu se tu nemění (uložený doklad se zeptá, viz níže).
watch(
  () => [form.value.client_id, form.value.currency_id, form.value.price_level_id,
    form.value.currency === 'CZK' ? null : form.value.exchange_rate,
    form.value.currency === 'CZK' ? null : (form.value.invoice_type === 'proforma' ? form.value.issue_date : form.value.tax_date || form.value.issue_date),
  ] as const,
  () => repriceAutomaticRows(form.value.items),
)
function repriceAutomaticRows(rows: InvoiceItem[]): void {
  const plan = planContextRepricing(rows, row => stockQuoteStates.get(row), {
    stockEnabled: stockEnabled.value,
    loaded: loaded.value,
    clientHasLevel: pricingHasLevel.value,
  }, row => row.stock_item_id != null && stockFeaturesById[row.stock_item_id] === true)
  if (form.value.currency !== 'CZK') plan.quote.push(...plan.legacy)
  else for (const row of plan.legacy) restoreLegacyStockPrice(row)
  if (plan.quote.length > 0) void quoteStockRows(plan.quote, 'context')
}

// Ceny skladových řádků načtené s dokladem, ať dotaz na přecenění pozná jejich ruční přepis.
const loadedStockPrices = new WeakMap<InvoiceItem, number>()
function rememberLoadedStockPrices(): void {
  for (const row of form.value.items) {
    if (row.stock_item_id != null) loadedStockPrices.set(row, Number(row.unit_price_without_vat))
  }
}

// Uložený doklad (koncept nebo úprava vystaveného) ceny řádků sám nemění. Po změně hladiny,
// podle které se doklad naceňuje (hladina dokladu, jinak odběratele), se editor zeptá, jestli
// přecenit i ostatní skladové řádky, včetně ručně přepsaných. Nový doklad se neptá.
const effectivePriceLevelId = computed(() => {
  const active = (id: number | null | undefined) => (id != null && priceLevelOptions.value.some(l => l.id === id) ? id : null)
  return active(form.value.price_level_id) ?? active(selectedClient.value?.price_level_id)
})
watch(
  () => [effectivePriceLevelId.value, priceLevelsLoaded.value] as const,
  ([level, ready], [previous, wasReady]) => {
    // Načtení číselníku hladin není změna hladiny.
    if (!ready || !wasReady || level === previous) return
    const rows = rowsToConfirmRepricing(form.value.items, row => stockQuoteStates.get(row), {
      stockEnabled: stockEnabled.value,
      loaded: loaded.value,
      storedDocument: isEdit.value && (editedStatus.value === 'draft' || isForce.value),
    })
    if (rows.length === 0) return
    // Ruční cena: přepis automatické ceny (řádek má stav z této relace) nebo přepis ceny
    // načtené s dokladem. Nezměněná uložená cena ruční není.
    const hasManual = rows.some(row => stockQuoteStates.get(row) != null
      || (loadedStockPrices.has(row) && Number(row.unit_price_without_vat) !== loadedStockPrices.get(row)))
    const levelName = priceLevelOptions.value.find(l => l.id === level)?.name ?? t('invoice.price_level.no_level')
    const question = hasManual ? 'invoice.price_level.reprice_confirm_manual' : 'invoice.price_level.reprice_confirm'
    if (!confirm(t(question, { level: levelName, count: rows.length }))) return
    // Potvrzené řádky jsou odteď automatické: další změna odběratele, měny nebo hladiny
    // je přecení novým požadavkem a starší odpověď zahodí canApplyQuote.
    const before = rows.map(row => stockQuoteStates.get(row))
    for (const row of rows) {
      const state = stockQuoteStates.get(row)
      stockQuoteStates.set(row, {
        seq: state?.seq ?? 0,
        autoPrice: Number(row.unit_price_without_vat),
        source: state?.source ?? null,
        discountPct: state?.discountPct ?? null,
        priceLevel: state?.priceLevel ?? null,
      })
    }
    const request = quoteStockRows(rows, 'context')
    const sent = rows.map(row => stockQuoteStates.get(row))
    void request.then((ok) => {
      // Řádek, do kterého se cena nezapsala (selhání, karta bez ceny v měně dokladu),
      // se vrátí do stavu před potvrzením: cena zůstala a příště se zase zeptá.
      // Stav, který mezitím přepsal novější požadavek nebo zapsaná cena, zůstává.
      let unpriced = 0
      rows.forEach((row, i) => {
        if (stockQuoteStates.get(row) !== sent[i]) return
        unpriced++
        const previous = before[i]
        if (previous) stockQuoteStates.set(row, previous)
        else stockQuoteStates.delete(row)
      })
      if (!ok) toast.error(t('invoice.price_level.reprice_failed'))
      else if (unpriced > 0) toast.warning(t('invoice.price_level.reprice_missing_price', { count: unpriced }))
    })
  },
)

// Při přepnutí typu na credit_note převrať množství všech existujících položek na záporná.
watch(() => form.value.invoice_type, (newType, oldType) => {
  if (newType === 'credit_note' && oldType !== 'credit_note') {
    for (const it of form.value.items) syncCreditNoteItemSign(it, true)
  }
  if (oldType === 'credit_note' && newType !== 'credit_note') {
    for (const it of form.value.items) syncCreditNoteItemSign(it, false)
  }
})

onMounted(async () => {
  // Doklad se načítá souběžně s číselníky a sklady; do formuláře se ale propíše až po nich.
  const invoiceRequest = isEdit.value && invoiceId.value ? invoicesApi.get(invoiceId.value) : null
  invoiceRequest?.catch(() => {})
  const [[vr, cur, un, vc, rcat]] = await Promise.all([
    Promise.all([
      loadInvoiceVatRates(),
      codebooksApi.currencies(),
      codebooksApi.units(),
      vatClassificationsApi.list('sale'),
      revenueCategoriesApi.list(false),
    ]),
    loadStockWarehouses(),
  ])
  vatRates.value = vr
  currencies.value = cur
  units.value = un
  vatClassifications.value = vc
  revenueCategories.value = rcat
  void loadCashRegisters()
  if (form.value.currency_id === 0) {
    const def = cur.find(c => c.is_default && c.code === 'CZK') || cur[0]
    if (def) {
      form.value.currency_id = def.id
      form.value.currency = def.code
    }
  }

  // Klienti se hledají server-side (onClientSearch); cache `clients` se plní výsledky + vybraným.
  // Ceník se načte jednou až na konci, s odběratelem, měnou a daty hotového formuláře.

  if (invoiceRequest) {
    const inv = await invoiceRequest
    advancePairingSymbol.value = inv.advance_pairing_symbol ?? null
    clientDicCheck.value = inv.client_dic_check ?? null
    storedTagNames.value = (inv.tags ?? []).map(tag => tag.name)
    tagNames.value = [...storedTagNames.value]
    // Zamčený doklad (F6): klient editor vůbec neotevře — UX vrstva, BE by PUT stejně 403nul.
    if (auth.isClientRole && inv.locked?.is_locked) {
      toast.info(t('lock.client_hint'))
      router.replace(`/invoices/${inv.id}`)
      return
    }
    setLoadedProjectBillingContext(inv)
    editedStatus.value = inv.status
    editedZero.value = zeroInvoice(inv, inv.amount_to_pay)
    editedNothingToPay.value = !!inv.nothing_to_pay
    issuedPaymentGatewayName.value = inv.payment_gateway_name ?? null
    editedVarsymbol.value = inv.varsymbol
    storedItemQuantities.value = inv.items.filter(i => i.item_kind !== 'discount').map(i => ({ quantity: i.quantity, unit: i.unit }))
    editedType.value = inv.invoice_type
    editedSimplified.value = inv.is_simplified === true
    editedTransfer.value = (inv.payment_method ?? 'bank_transfer') === 'bank_transfer'
    clientSimplifiedOnly.value = inv.client_simplified_only === true
    Object.assign(form.value, {
      invoice_type: (inv.invoice_type === 'proforma' || inv.invoice_type === 'credit_note'
        || hasPaymentSchedule(inv.invoice_type))
        ? inv.invoice_type
        : 'invoice',
      parent_invoice_id: inv.parent_invoice_id,
      // Koncový zákazník zjednodušeného dokladu se v editoru ukazuje jako „bez odběratele“.
      client_id: inv.client_is_walk_in ? null : inv.client_id,
      project_id: inv.project_id,
      issue_date: inv.issue_date.slice(0, 10),
      tax_date: (inv.tax_date ?? inv.issue_date).slice(0, 10),
      due_date: inv.due_date.slice(0, 10),
      currency_id: inv.currency_id,
      currency: inv.currency,
      reverse_charge: inv.reverse_charge,
      is_simplified: inv.is_simplified === true,
      hide_customer_on_pdf: inv.hide_customer_on_pdf === true,
      price_level_id: inv.price_level_id ?? null,
      prices_include_vat: (inv as { prices_include_vat?: boolean }).prices_include_vat ?? false,
      income_tax_exempt: (inv as { income_tax_exempt?: boolean }).income_tax_exempt ?? false,
      income_tax_exempt_reason: (inv as { income_tax_exempt_reason?: string | null }).income_tax_exempt_reason ?? '',
      language: inv.language,
      supplier_order_number: inv.supplier_order_number ?? '',
      invoice_description: inv.invoice_description ?? '',
      internal_note: inv.internal_note ?? '',
      payment_variable_symbol: inv.payment_variable_symbol ?? '',
      note_above_items: inv.note_above_items ?? '',
      note_below_items: inv.note_below_items ?? '',
      advance_paid_amount: inv.advance_paid_amount,
      discount_percent: inv.discount_percent ?? 0,
      payment_method: inv.payment_method ?? 'bank_transfer',
      rounding_mode: inv.rounding_mode ?? 'none',
      cash_register_id: inv.cash_register_id ?? null,
      auto_send_reminders: (inv as { auto_send_reminders?: boolean }).auto_send_reminders ?? true,
      // Slevové položky (item_kind='discount') jsou generované z discount_percent —
      // do editovatelného seznamu nepatří (jinak by se editovaly / zdvojily při uložení).
      items: inv.items.filter(i => i.item_kind !== 'discount').map(i => ({ ...i })),
      exchange_rate: inv.exchange_rate ?? null,
      varsymbol: inv.varsymbol ?? '',
      vat_classification_code: (inv as any).vat_classification_code ?? null,
      revenue_category: (inv as any).revenue_category ?? null,
      revenue_category_id: (inv as any).revenue_category_id ?? null,
      payment_schedule: (inv.payment_schedule ?? []).map(r => ({ ...r })),
      calendar_contract_ref: inv.calendar_contract_ref ?? '',
    })
    retention.value = retentionFromInvoice(inv)
    loadedRoundingMode.value = form.value.rounding_mode
    const status = inv.status === 'draft' ? null : invoiceVatStatusFromSnapshot(inv.supplier_snapshot)
    loadedVatStatus.value = status ? { date: form.value.tax_date || form.value.issue_date, status } : null
    numberSeriesId.value = inv.status === 'draft' ? (inv.number_series_id ?? undefined) : undefined
    rememberLoadedStockPrices()
    // Pořadí položek bez slevových řádků = pořadí na serveru (sleva se generuje na konec).
    void docDims.load(inv.id, form.value.items)
    loadedRate.value = (inv.exchange_rate && inv.currency !== 'CZK')
      ? {
          rate: inv.exchange_rate,
          date: (inv.exchange_rate_date ?? inv.issue_date).slice(0, 10),
          currency: inv.currency,
          referenceDate: form.value.tax_date || form.value.issue_date,
        }
      : null
    const clientId = inv.client_id && !inv.client_is_walk_in ? inv.client_id : null
    await Promise.all([
      // VIES čte odběratele z cache, proto až po ensureClientLoaded (a dál na pozadí).
      clientId ? ensureClientLoaded(clientId, (inv as any).client_company_name, (inv as any).client_ic)
        .then(() => { void verifyClientVies(clientId) }) : null,
      clientId ? loadProjects(clientId) : null,
      loadWorkReport(),
      loadAttachments(),
      // Varování recyklačních příspěvků pojmenují kartu z cache, kterou plní hydrateStockSelections.
      hydrateStockSelections().then(() => recyclingFees.hydrate()),
      editedStatus.value === 'draft' ? loadVarsymbolPreview() : null,
      loadPriceListItems(),
    ])
    hydrateAssetSelections()
  } else {
    // New invoice — pre-select from query
    // Typ dokladu z URL (?type=proforma → zálohová faktura), jinak zůstává 'invoice'.
    if (queryDocType.value) form.value.invoice_type = queryDocType.value
    // Výchozí režim cen z nastavení dodavatele (0 = bez DPH; 1 = ceny s DPH).
    form.value.prices_include_vat = supplierStore.currentSupplier?.default_prices_include_vat ?? false
    // Výchozí zaokrouhlení firmy (migrace 2031) znovu tady: při tvrdém načtení stránky
    // je supplier store v init form refu ještě prázdný.
    form.value.rounding_mode = supplierStore.currentSupplier?.default_rounding_mode ?? 'auto'
    if (route.query.client_id) {
      form.value.client_id = Number(route.query.client_id)
      // applyClientDefaults čte odběratele z cache, takže čeká na ensureClientLoaded.
      await Promise.all([ensureClientLoaded(form.value.client_id!), loadProjects(form.value.client_id!)])
      await applyClientDefaults(form.value.client_id!)
    }
    if (route.query.project_id) {
      form.value.project_id = Number(route.query.project_id)
      await applyProjectDefaults(form.value.project_id!)
    } else if (projects.value.length === 1) {
      // Pokud klient má jen jeden projekt, předvyplň ho.
      form.value.project_id = projects.value[0].id
      await applyProjectDefaults(form.value.project_id)
    }
    if (form.value.items.length === 0) {
      form.value.items = [blankItem()]
    }
    applyReceiptPreset()
    await applyAssetSalePreset()
    // Bez klienta i zakázky: splatnost z výchozího nastavení dodavatele
    // (supplier store je teď spolehlivě načtený, na rozdíl od init form refu).
    if (!form.value.client_id && !form.value.project_id) {
      form.value.due_date = supplierDueDate(form.value.issue_date)
    }
    // Výchozí poznámka pod položkami z nastavení firmy (#79) — až tady, kdy je jazyk
    // dokladu finální (vybraný klient ho mohl přepnout). Je to jen předvyplněná
    // hodnota: uživatel ji smí v dokladu libovolně přepsat i smazat.
    if (form.value.note_below_items.trim() === '') {
      form.value.note_below_items = defaultNoteFor(supplierStore.currentSupplier, form.value.language)
    }
    await Promise.all([loadVarsymbolPreview(), loadPriceListItems()])
  }

  loaded.value = true
})

// Výchozí dimenze zakázky > klienta do prázdných typů hlavičky (nový doklad i změna klienta/zakázky).
docDims.watchDefaults(
  () => ({ client_id: form.value.client_id, project_id: form.value.project_id }),
  () => loaded.value,
  () => !isEdit.value,
)

onBeforeUnmount(() => {
  availabilityGeneration++
})

async function loadProjects(clientId: number) {
  // Role client (F6): GET /clients/{id}/projects je pro klienta zakázaný (403) — zakázky nenačítat.
  if (auth.isClientRole) { projects.value = []; return }
  try {
    projects.value = await projectsApi.listForClient(clientId)
  } catch {
    projects.value = []
  }
}

// Inline client/project creation přes modal — UX zlepšení, žádné opouštění editoru.
const clientModalOpen = ref(false)
const projectModalOpen = ref(false)

async function onClientCreatedInModal(client: Client) {
  // Čerstvě přidaný klient → do cache + rovnou vybrat (defaults/projects/VIES v onClientChange).
  mergeClients([client])
  selectedClientOption.value = clientToOption(client)
  form.value.client_id = client.id
  clientModalOpen.value = false
  await onClientChange()
}

// Karta aktualizovaná z ARES/VIES: rozpracovaný doklad čte odběratele z cache, takže
// stačí ji nahradit, obnovit popisek výběru a znovu ověřit DIČ.
async function onClientRegistryUpdated(client: Client) {
  mergeClients([client])
  clientOptions.value = clientOptions.value.map(o => o.value === client.id ? clientToOption(client) : o)
  if (form.value.client_id !== client.id) return
  selectedClientOption.value = clientToOption(client)
  void verifyClientVies(client.id)
}

async function onProjectCreatedInModal(project: Project) {
  projects.value = [project, ...projects.value.filter(p => p.id !== project.id)]
  form.value.project_id = project.id
  projectModalOpen.value = false
  await onProjectChange()
}

async function onClientChange() {
  form.value.project_id = null
  if (form.value.client_id) {
    const c = clients.value.find(cc => cc.id === form.value.client_id)
    if (c) selectedClientOption.value = clientToOption(c)
    void verifyClientVies(form.value.client_id)
    await loadProjects(form.value.client_id)
    await applyClientDefaults(form.value.client_id)
    if (projects.value.length === 1) {
      form.value.project_id = projects.value[0].id
      await applyProjectDefaults(form.value.project_id)
    }
  } else {
    selectedClientOption.value = null
    viesRequest++
    viesResult.value = null
    clientSimplifiedOnly.value = false
  }
}

async function applyClientDefaults(clientId: number) {
  const c = clients.value.find(c => c.id === clientId)
  if (!c) return
  clientSimplifiedOnly.value = c.simplified_only === true
  // Drobnému zákazníkovi bez adresy (#310) jde jen zjednodušený doklad, předvol ho.
  if (clientSimplifiedOnly.value && supplierIsVatPayer.value && form.value.invoice_type === 'invoice' && !form.value.is_simplified) {
    form.value.is_simplified = true
    onSimplifiedToggle()
  }
  form.value.currency_id = c.currency_default_id
  form.value.currency = c.currency_default
  form.value.language = c.language
  // Čistý neplátce DPH nikdy nevystavuje RC fakturu — ignorujeme klientský flag.
  // RC jen přepne hlavičkový příznak; sazby položek (nominální) se nemění.
  // Identifikovaná osoba (#94): u EU klienta s DIČ je RC její hlavní use-case
  // (služby § 9/1, čl. 196 směrnice) → zapnout automaticky a předvyplnit
  // klasifikaci 22 (EU služby → souhrnné hlášení). Klient ze 3. země RC nemá —
  // plnění je mimo předmět DPH, žádná klauzule ani SHV.
  if (supplierIsVatPayer.value) {
    form.value.reverse_charge = c.reverse_charge
  } else if (supplierIsIdentified.value && c.country_is_eu && c.country_iso2 !== 'CZ' && (c.dic || '').trim() !== '') {
    form.value.reverse_charge = true
    if (!form.value.vat_classification_code) form.value.vat_classification_code = '22'
  } else {
    form.value.reverse_charge = false
  }
  // Výchozí kategorie tržby klienta — předvyplň, jen pokud uživatel ještě nevybral
  // (project default má přednost a aplikuje se až v applyProjectDefaults).
  if (form.value.revenue_category_id == null && c.default_revenue_category_id != null) {
    form.value.revenue_category_id = c.default_revenue_category_id
  }
  // Splatnost podle nově vybraného klienta (zakázka se aplikuje až po ní,
  // v applyProjectDefaults, a případně ji přepíše).
  form.value.due_date = resolveDueDate(form.value.issue_date, null, c.id)
  // Klientská sazba — fallback pro faktury bez zakázky (project rate přepíše později).
  // „Prázdná položka" = prázdný popis; rate mohl naplnit předchozí klient/projekt, přesto chceme refresh.
  if (!form.value.project_id && c.hourly_rate && c.hourly_rate > 0) {
    if (form.value.items.length === 1 && !isTextItem(form.value.items[0]) && (form.value.items[0].description || '').trim() === '') {
      const wasAutomatic = isUntouchedAutomaticItem(form.value.items[0])
      form.value.items[0].unit_price_without_vat = c.hourly_rate
      form.value.items[0].unit = defaultItemUnit()
      onItemUnitChange(form.value.items[0])
      if (wasAutomatic) rememberAutomaticItem(form.value.items[0])
    }
    if (wrItems.value.length === 1 && (wrItems.value[0].description || '').trim() === '') {
      wrItems.value[0].rate = c.hourly_rate
    }
  }
}

// VIES ověření DIČ vybraného klienta (jen pokud má DIČ)
const viesResult = ref<{ status: 'checking' | 'valid' | 'invalid' | 'no_dic' | 'error'; dic?: string; name?: string; message?: string } | null>(null)

let viesRequest = 0

async function verifyClientVies(clientId: number) {
  const request = ++viesRequest
  const c = clients.value.find(cc => cc.id === clientId)
  if (!c) { viesResult.value = null; return }
  const dic = (c.dic || '').trim()
  if (!dic) { viesResult.value = { status: 'no_dic' }; return }
  viesResult.value = { status: 'checking', dic }
  try {
    const r: ViesLookupResult = await clientsApi.lookupVies(dic)
    if (request !== viesRequest) return
    if (r.valid) {
      viesResult.value = { status: 'valid', dic, name: r.name }
    } else {
      viesResult.value = { status: 'invalid', dic, message: r.source === 'error' ? t('invoice.vies.service_unavailable') : t('invoice.vies.not_valid') }
    }
  } catch (e: any) {
    if (request !== viesRequest) return
    viesResult.value = { status: 'error', dic, message: e?.response?.data?.error?.message || t('invoice.vies.verify_error') }
  }
}

async function onProjectChange() {
  if (form.value.project_id) await applyProjectDefaults(form.value.project_id)
}

function onCurrencyChange() {
  const c = currencies.value.find(x => x.id === form.value.currency_id)
  if (c) form.value.currency = c.code
}

async function applyProjectDefaults(projectId: number) {
  const p = projects.value.find(p => p.id === projectId)
  if (!p) return
  form.value.currency_id = p.currency_id
  form.value.currency = p.currency
  form.value.due_date = resolveDueDate(form.value.issue_date, p.id, form.value.client_id)
  // Výchozí kategorie tržby zakázky — PŘEDNOST před klientem. Aplikuje se při výběru
  // zakázky (konzistentní s tím, že zakázka přepisuje měnu/splatnost). Když zakázka
  // default nemá, ponecháme hodnotu z klienta.
  if (p.default_revenue_category_id != null) {
    form.value.revenue_category_id = p.default_revenue_category_id
  }
  // Pokud má jen jednu prázdnou položku (bez popisu), refresh sazby z projektu.
  if (form.value.items.length === 1 && !isTextItem(form.value.items[0]) && (form.value.items[0].description || '').trim() === '') {
    const wasAutomatic = isUntouchedAutomaticItem(form.value.items[0])
    form.value.items[0].unit_price_without_vat = p.hourly_rate
    form.value.items[0].unit = defaultItemUnit()
    onItemUnitChange(form.value.items[0])
    if (wasAutomatic) rememberAutomaticItem(form.value.items[0])
  }
  if (wrItems.value.length === 1 && (wrItems.value[0].description || '').trim() === '') {
    wrItems.value[0].rate = p.hourly_rate
  }
}

// (žádné watch hooky pro typ ani datumy — proforma nemá DUZP, viz template)

function addItem() {
  form.value.items.push(blankItem())
  focusLastRow('[data-row-input="inv-item"]', paneDom.root())
}

// Pořadí řádku mezi poli popisu a množství: textové řádky je nemají.
function amountRowPosition(rowIndex: number): number {
  return form.value.items.slice(0, rowIndex).filter(it => !isTextItem(it)).length
}

// Textový řádek mezi položkami: jen popis, sazbu si server vezme z první položky.
function addTextItem() {
  form.value.items.push(blankTextItem(form.value.items.length, defaultVatRateId()) as InvoiceItem)
  focusLastRow('[data-row-input="inv-text"]', paneDom.root())
}

function convertToTextItem(index: number) {
  const item = form.value.items[index]
  if (!item || !canConvertToTextItem(item)) return
  form.value.items[index] = {
    ...blankTextItem(index, defaultVatRateId()),
    description: item.description,
  } as InvoiceItem
}

/**
 * Enter v množství, ceně, slevě i částce celkem: popis dalšího řádku, za posledním
 * řádkem nový řádek. Formulář se Enterem z položky neukládá (dřív implicitní submit);
 * uložení zůstává na Ctrl+S a tlačítku. Prázdný řádek navíc uložení stejně tiše vynechá.
 */
function onItemEnter(e: KeyboardEvent, rowIndex: number) {
  if (e.isComposing) return
  e.preventDefault()
  // Neplatná doba (DurationInput): stejné upozornění jako při uložení, fokus zůstává.
  const target = e.target
  if (target instanceof HTMLInputElement && !target.checkValidity()) {
    target.reportValidity()
    return
  }
  const items = form.value.items
  const next = items.findIndex((it, idx) => idx > rowIndex && !isTextItem(it))
  if (next !== -1) {
    void focusRowField('[data-row-input="inv-item"]', amountRowPosition(next), paneDom.root())
    return
  }
  // Za prázdným posledním řádkem (bez popisu i bez karty) další prázdný nepřidávat.
  const last = form.value.items[rowIndex]
  if (last && (last.description || '').trim() === '' && last.stock_item_id == null) return
  addItem()
}

async function addPriceListItem() {
  if (!selectedPriceListItemId.value) return
  // Zjednodušený doklad bez odběratele vezme obecnou cenu ceníku (individuální ceny zákazníka
  // se bez zákazníka nepoužijí), stejně jako náhled dokladu (previewPayload).
  if (!form.value.currency_id || (!form.value.client_id && !form.value.is_simplified)) {
    toast.warning(t('invoice.price_list_requires_context'))
    return
  }
  resolvingPriceListItem.value = true
  try {
    const resolved = await priceListApi.resolve(selectedPriceListItemId.value, {
      client_id: form.value.client_id ?? 0,
      currency_id: form.value.currency_id,
      rate_date: form.value.invoice_type === 'proforma' ? form.value.issue_date : form.value.tax_date,
      prices_include_vat: form.value.prices_include_vat,
    })
    const target = form.value.items.length === 1
      && !isTextItem(form.value.items[0])
      && !form.value.items[0].description.trim()
      && Number(form.value.items[0].unit_price_without_vat) === 0
      ? form.value.items[0]
      : blankItem()
    Object.assign(target, {
      description: resolved.description,
      quantity: form.value.invoice_type === 'credit_note' ? -1 : 1,
      duration_minutes: null,
      unit: resolved.unit,
      unit_price_without_vat: resolved.unit_price_without_vat,
      vat_rate_id: resolved.vat_rate_id,
    })
    if (!form.value.items.includes(target)) form.value.items.push(target)
    form.value.items.forEach((item, index) => { item.order_index = index })
    selectedPriceListItemId.value = null
    toast.success(t('invoice.price_list_added'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    resolvingPriceListItem.value = false
  }
}

function removeItem(index: number) {
  // Zboží bere s sebou své řádky recyklačního příspěvku.
  recyclingFees.removeItemAt(index)
  form.value.items.forEach((it, i) => (it.order_index = i))
}

function moveUp(index: number) {
  if (index === 0) return
  const [m] = form.value.items.splice(index, 1)
  form.value.items.splice(index - 1, 0, m)
  form.value.items.forEach((it, i) => (it.order_index = i))
}

function moveDown(index: number) {
  if (index >= form.value.items.length - 1) return
  const [m] = form.value.items.splice(index, 1)
  form.value.items.splice(index + 1, 0, m)
  form.value.items.forEach((it, i) => (it.order_index = i))
}

/** Telefon: nabídka „…" na kartě položky místo malých tlačítek ▲ ▼ ×. */
function itemRowMenuActions(index: number): RowAction[] {
  return [
    { key: 'move-up', label: t('invoice.phone.move_up'), disabled: index === 0, run: () => moveUp(index) },
    { key: 'move-down', label: t('invoice.phone.move_down'), disabled: index >= form.value.items.length - 1, run: () => moveDown(index) },
    { key: 'remove', label: t('common.delete'), icon: 'trash', variant: 'danger', run: () => removeItem(index) },
  ]
}

const roundingAvailable = computed(() =>
  ['invoice', 'credit_note', 'proforma'].includes(form.value.invoice_type)
  && form.value.currency === 'CZK')

// Režim `whole_czk_advance` se volí jen ve výchozím nastavení firmy. Editor ho nabídne,
// jen když ho doklad už má (z výchozího nastavení firmy nebo z převzatého dokladu),
// aby select nezůstal prázdný a uložení režim nezměnilo.
const loadedRoundingMode = ref<InvoiceRoundingMode | null>(null)
const roundingAdvanceOptionVisible = computed(() =>
  form.value.rounding_mode === 'whole_czk_advance'
  || loadedRoundingMode.value === 'whole_czk_advance'
  || supplierStore.currentSupplier?.default_rounding_mode === 'whole_czk_advance')

// Stejné podmínky jako v InvoiceRounding::adjustment().
const paidByCard = computed(() => form.value.payment_method === 'card' || form.value.payment_method === 'card_online')
const cardNotRounded = computed(() =>
  paidByCard.value && ['auto', 'whole_czk'].includes(form.value.rounding_mode))

// Live výpočet sumace na frontendu (server přepočítá při uložení)
const computed_totals = computed(() => {
  const pricesIncl = form.value.prices_include_vat && supplierIsVatPayer.value
  const breakdown = new Map<number, { rate: number; base: number; vat: number }>()

  // Textový řádek nemá částku a nezakládá řádek rekapitulace (server ho vynuluje).
  for (const item of amountItems(form.value.items)) {
    const vatRate = (form.value.reverse_charge || !supplierIsVatPayer.value)
      ? 0
      : vatRates.value.find(v => v.id === item.vat_rate_id)?.rate_percent ?? 0
    // amount = cena bez DPH (zdola) / cena s DPH (shora, „ceny položek včetně DPH")
    const amount = round2(itemAmount(item))
    let base: number
    let vat: number
    if (isPreciseUnitPrice(item)) {
      const totals = timeItemTotals(item, vatRate, pricesIncl)
      base = totals.base
      vat = totals.vat
    } else if (pricesIncl) {
      vat = round2(amount * vatRate / (100 + vatRate))
      base = round2(amount - vat)
    } else {
      base = amount
      // base*rate/100 (dělit až nakonec), shodně s backendem InvoiceMath — viz issue #82.
      vat = round2(base * vatRate / 100)
    }

    if (!breakdown.has(vatRate)) {
      breakdown.set(vatRate, { rate: vatRate, base: 0, vat: 0 })
    }
    const b = breakdown.get(vatRate)!
    b.base += base
    b.vat += vat
  }

  // Sleva na úrovni dokladu — odečte se na každé sazbě zvlášť (zrcadlí backend
  // materializaci záporné položky „Sleva X %" na každou sazbu). Server přepočítá
  // autoritativně při uložení; tohle je jen live náhled. discountAmount = úbytek
  // základu (bez DPH) v obou režimech.
  const pct = Math.min(100, Math.max(0, form.value.discount_percent || 0))
  let discountAmount = 0
  if (pct > 0) {
    for (const b of breakdown.values()) {
      if (pricesIncl) {
        // V režimu „ceny s DPH" je sleva procento z hrubé částky; daň se dopočte
        // shora z hrubé částky po slevě (koeficient), konzistentně s backendem.
        const gross = round2(b.base + b.vat)
        const discGross = round2(gross * pct / 100)
        if (discGross === 0) continue
        const newGross = round2(gross - discGross)
        const newVat = round2(newGross * b.rate / (100 + b.rate))
        const newBase = round2(newGross - newVat)
        discountAmount = round2(discountAmount + round2(b.base - newBase))
        b.base = newBase
        b.vat = newVat
      } else {
        const disc = round2(b.base * pct / 100)
        if (disc === 0) continue
        b.base = round2(b.base - disc)
        b.vat = round2(b.vat - round2(disc * b.rate / 100))
        discountAmount = round2(discountAmount + disc)
      }
    }
  }

  let totalBase = 0
  let totalVat = 0
  for (const b of breakdown.values()) {
    totalBase = round2(totalBase + b.base)
    totalVat = round2(totalVat + b.vat)
  }

  const unroundedPayable = round2(totalBase + totalVat - form.value.advance_paid_amount)
  const shouldRound = roundingAvailable.value
    && (form.value.invoice_type !== 'proforma' || form.value.rounding_mode === 'whole_czk_advance')
    && (form.value.rounding_mode === 'whole_czk_advance'
      || form.value.rounding_mode === 'whole_czk_card'
      || (form.value.rounding_mode === 'whole_czk' && !paidByCard.value)
      || (form.value.rounding_mode === 'auto' && form.value.payment_method === 'cash'))
  const roundedPayable = shouldRound
    ? (Math.sign(unroundedPayable) * Math.round(Math.abs(unroundedPayable)) || 0)
    : unroundedPayable
  const rounding = round2(roundedPayable - unroundedPayable)

  return {
    without_vat: totalBase,
    vat: totalVat,
    with_vat: round2(totalBase + totalVat + rounding),
    rounding,
    discount_percent: pct,
    discount_amount: discountAmount,
    amount_to_pay: roundedPayable,
    breakdown: Array.from(breakdown.values())
      .map(b => ({ rate: b.rate, base: round2(b.base), vat: round2(b.vat) }))
      .sort((a, b) => b.rate - a.rate),
  }
})

/**
 * § 30 odst. 1 a 2 ZDPH — proč zjednodušený daňový doklad vystavit NELZE; `null` = lze.
 *
 * Zrcadlí serverovou `SimplifiedDocumentPolicy`, která je závazná — tohle je jen živá
 * nápověda, aby se uživatel o zákazu nedozvěděl až při vystavení, kdy už doklad považuje
 * za hotový. Server si rozhodnutí dělá znovu a sám.
 *
 * Limit se posuzuje z částky VČETNĚ daně: doklad se základem 9 000 Kč je s 21 % na
 * 10 890 Kč, tedy nad limitem, přestože na základ se pohodlně vejde.
 *
 * U běžné faktury neplátce se částkový limit neuplatní. Zákaz zjednodušeného
 * dokladu u přenesené daňové povinnosti platí i pro identifikovanou osobu.
 */
const SIMPLIFIED_FORBIDDEN_LINES: Record<string, string> = {
  '20': 'invoice.simplified_blocked_eu',
  '25': 'invoice.simplified_blocked_reverse_charge',
}
const simplifiedLimitLabel = computed(() => formatMoney(SIMPLIFIED_LIMIT_WITH_VAT, 'CZK', 0, locale.value))
const simplifiedTotalCzk = computed<number | null>(() => {
  const total = Math.abs(computed_totals.value.with_vat)
  if (form.value.currency === 'CZK') return total
  const rate = form.value.exchange_rate
  if (rate == null || !Number.isFinite(rate) || rate <= 0) return null
  const loaded = loadedRate.value
  if (loaded && Math.abs(loaded.rate - rate) <= 1e-9) {
    const referenceDate = form.value.tax_date || form.value.issue_date
    if (loaded.currency !== form.value.currency
      || (editedStatus.value === 'draft' && loaded.referenceDate !== referenceDate)) return null
  }
  return round2(total * rate)
})
const simplifiedBlockedReason = computed<string | null>(() => {
  if (form.value.reverse_charge) {
    return t('invoice.simplified_blocked_reverse_charge')
  }
  const code = form.value.vat_classification_code
  const line = code === null ? null : vatClassifications.value.find(c => c.code === code)?.dphdp3_line ?? null
  const key = line === null ? undefined : SIMPLIFIED_FORBIDDEN_LINES[String(line)]
  if (key !== undefined) return t(key)

  const total = simplifiedTotalCzk.value
  if ((supplierIsVatPayer.value || form.value.invoice_type !== 'invoice') && total != null && total > SIMPLIFIED_LIMIT_WITH_VAT) {
    return t('invoice.simplified_blocked_limit', {
      limit: simplifiedLimitLabel.value,
      total: formatMoney(total, 'CZK'),
    })
  }
  return null
})

// Drobný zákazník bez adresy (#310): z karty odběratele, u uloženého dokladu z detailu.
const clientSimplifiedOnly = ref(false)
const simplifiedOnlyClientWarning = computed<string | null>(() => {
  const total = simplifiedTotalCzk.value
  const problem = simplifiedOnlyClientProblem({
    simplifiedOnly: clientSimplifiedOnly.value,
    supplierIsVatPayer: supplierIsVatPayer.value,
    invoiceType: form.value.invoice_type,
    isSimplified: form.value.is_simplified,
    totalWithVatCzk: total,
    hasOriginal: !!form.value.parent_invoice_id,
  })
  if (problem === 'credit_note_requires_original') return t('invoice.simplified_only_client_credit_note_requires_original')
  if (problem === 'requires_simplified') {
    return t(form.value.invoice_type === 'credit_note'
      ? 'invoice.simplified_only_client_credit_note_requires'
      : 'invoice.simplified_only_client_requires')
  }
  if (problem === 'over_limit') {
    return t('invoice.simplified_only_client_over_limit', {
      limit: simplifiedLimitLabel.value,
      total: formatMoney(total, 'CZK'),
    })
  }
  return null
})

/**
 * § 31 a § 31a ZDPH — rozpis plateb splátkového a platebního kalendáře.
 *
 * Kalendář je SÁM O SOBĚ daňovým dokladem právě proto, že rozpis obsahuje, odběratel
 * jiný doklad nedostane. Bez rozpisu ho server odmítne vystavit (`payment_schedule_missing`)
 * a základ, DPH i celková částka rozpisu musí sedět na doklad (`payment_schedule_mismatch`).
 */
const isPaymentCalendar = computed(() => hasPaymentSchedule(form.value.invoice_type))
/** Kalendář, který se vystavuje po splátkách a nemá DUZP v hlavičce. */
const isInstalmentCalendar = computed(() => isCalendarType(form.value.invoice_type))
const isRentCalendar = computed(() => form.value.invoice_type === 'rent_calendar')

function scheduleCents(column: 'base_amount' | 'vat_amount' | 'total_amount'): number {
  return form.value.payment_schedule.reduce((sum, r) => sum + Math.round((Number(r[column]) || 0) * 100), 0)
}

const scheduleTotal = computed(() => scheduleCents('total_amount') / 100)
const scheduleBase = computed(() => scheduleCents('base_amount') / 100)
const scheduleVat = computed(() => scheduleCents('vat_amount') / 100)

/** Nenulový rozdíl proti dokladu blokuje vystavení na serveru. */
const scheduleDiff = computed(() =>
  Math.round((scheduleTotal.value - computed_totals.value.with_vat) * 100) / 100)
const scheduleBaseDiff = computed(() =>
  Math.round((scheduleBase.value - computed_totals.value.without_vat) * 100) / 100)
const scheduleVatDiff = computed(() =>
  Math.round((scheduleVat.value - computed_totals.value.vat) * 100) / 100)

function addScheduleRow(): void {
  const last = form.value.payment_schedule[form.value.payment_schedule.length - 1]
  const dueOn = last ? nextMonth(last.due_on) : form.value.due_date
  form.value.payment_schedule.push({
    due_on: dueOn,
    tax_date: isRentCalendar.value ? dueOn : null,
    base_amount: 0,
    vat_amount: 0,
    total_amount: 0,
    note: null,
  })
}

function removeScheduleRow(index: number): void {
  form.value.payment_schedule.splice(index, 1)
}

/**
 * Rozpustí celkovou částku dokladu do N stejných měsíčních splátek.
 *
 * Zbytek po dělení jde do POSLEDNÍ splátky, ne rovnoměrně — jinak by se součet rozpisu
 * rozešel s dokladem o haléře a server by vystavení odmítl. Platí pro základ, DPH i celek;
 * zaokrouhlení dokladu tak zůstává v rozdílu celku a základu s DPH poslední splátky.
 */
function generateMonthlySchedule(count: number): void {
  const totalCents = Math.round(computed_totals.value.with_vat * 100)
  const baseCents = Math.round(computed_totals.value.without_vat * 100)
  const vatCents = Math.round(computed_totals.value.vat * 100)
  const perBase = Math.round(baseCents / count)
  const perVat = Math.round(vatCents / count)
  const rows: PaymentScheduleRow[] = []
  let due = form.value.due_date
  for (let i = 0; i < count; i++) {
    const isLast = i === count - 1
    rows.push({
      due_on: due,
      tax_date: isRentCalendar.value ? due : null,
      base_amount: (isLast ? baseCents - perBase * (count - 1) : perBase) / 100,
      vat_amount: (isLast ? vatCents - perVat * (count - 1) : perVat) / 100,
      total_amount: (isLast ? totalCents - (perBase + perVat) * (count - 1) : perBase + perVat) / 100,
      note: null,
    })
    due = nextMonth(due)
  }
  form.value.payment_schedule = rows
}

/**
 * Stejný den následujícího měsíce; u kratšího měsíce poslední den (31. 1. → 28. 2.).
 *
 * Počítá se řetězcově přes addMonths(). Dřív se tu stavěla lokální půlnoc a vracelo
 * se přes toISOString(), tedy v UTC — v Praze to dávalo vždy o den dřív, a protože
 * generateMonthlySchedule() volá tuhle funkci nad jejím vlastním výstupem, chyba se
 * sčítala: 1. 3. → 31. 3. → 29. 4. → 28. 5. Datum splátky je přitom podle § 31 ZDPH
 * DUZP, takže posun přesouval splátky do jiného zdaňovacího období.
 */
function nextMonth(date: string): string {
  return addMonths(date, 1)
}

const requiresPositiveAmountToPay = computed(() => {
  if (form.value.invoice_type === 'proforma') return true
  if (form.value.invoice_type !== 'invoice') return false
  return !hasAdvanceLink(form.value)
})

// Vyúčtování s výsledkem k vyplacení (supplier.allow_refund_invoices): faktura, ve které
// odpočty převážily plnění, smí skončit zápornou částkou. Zrcadlo serverové
// InvoiceAmountPolicy — aspoň jeden kladný řádek, jinak jde o dobropis.
const refundInvoiceAllowed = computed(() =>
  supplierStore.currentSupplier?.allow_refund_invoices === true
  && form.value.invoice_type === 'invoice'
  && !form.value.parent_invoice_id
)
const isRefundInvoice = computed(() =>
  refundInvoiceAllowed.value
  && computed_totals.value.amount_to_pay < 0
  && form.value.items.some(it => round2((Number(it.quantity) || 0) * (Number(it.unit_price_without_vat) || 0)) > 0)
)

const isZeroInvoice = computed(() => zeroInvoice(form.value, computed_totals.value.amount_to_pay))
const onlyFreeItems = computed(() => isZeroInvoice.value
  && amountItems(form.value.items).every(item => Number(item.unit_price_without_vat) === 0))

const negativeItemHint = computed(() => {
  if (refundInvoiceAllowed.value) return 'refundInvoice.negative_item_hint'
  return form.value.invoice_type === 'invoice' ? 'zeroInvoice.negative_item_hint' : 'invoice.negative_item_hint'
})

const hasNonPositiveAmountToPay = computed(() =>
  requiresPositiveAmountToPay.value && computed_totals.value.amount_to_pay <= 0 && !isRefundInvoice.value && !isZeroInvoice.value
  // Prázdný koncept smí zůstat uložený; připravený přenos ale položky doplní, proto ho posuzuje níž.
  && !(editedStatus.value === 'draft' && amountItems(form.value.items).length === 0 && !wrBillingPending.value)
  // Připravený kladný přenos doplní položky až po uložení konceptu.
  && !(editedStatus.value === 'draft' && wrBillingPending.value
    && Number(wrBillingPendingPreview.value?.totals?.with_vat ?? wrBillingPendingPreview.value?.total_amount) > 0)
  // Koncept jen z řádků „cenu zadá člověk" bez ceny smí být nulový, hlídá ho až vystavení (jako backend).
  && !(amountItems(form.value.items).length > 0
    && amountItems(form.value.items).every(it => it.manual_price && Number(it.unit_price_without_vat) === 0))
)

// Per-row check: záporné množství a záporná cena současně backend odmítne;
// chceme to uživateli ukázat live, ne až při submitu.
function itemHasBothNegative(item: InvoiceItem): boolean {
  return Number(item.quantity) < 0 && Number(item.unit_price_without_vat) < 0
}

function round2(n: number): number {
  return Math.round(n * 100) / 100
}

function round6(n: number): number {
  return Math.round(n * 1_000_000) / 1_000_000
}

/**
 * Řádkové „Celkem" — u plátce DPH včetně DPH (aby bylo vidět, že sazba DPH má efekt;
 * net základ + DPH je v souhrnu níže). U neplátce / reverse-charge je sazba 0 → = základ.
 */
function itemTotal(item: InvoiceItem): number {
  if (isPreciseUnitPrice(item)) {
    const rate = (form.value.reverse_charge || !supplierIsVatPayer.value)
      ? 0 : (vatRates.value.find(v => v.id === item.vat_rate_id)?.rate_percent ?? 0)
    return timeItemTotals(item, rate, !!form.value.prices_include_vat && supplierIsVatPayer.value).with
  }
  const amount = round2(itemAmount(item))
  // Režim „ceny s DPH": unit_price_without_vat nese cenu S DPH → řádkové „Celkem s DPH" = amount.
  if (form.value.prices_include_vat && supplierIsVatPayer.value) return amount
  const vatRate = (form.value.reverse_charge || !supplierIsVatPayer.value)
    ? 0
    : (vatRates.value.find(v => v.id === item.vat_rate_id)?.rate_percent ?? 0)
  // base*rate/100 (dělit až nakonec), shodně s backendem InvoiceMath — viz issue #82.
  return round2(amount + round2(amount * vatRate / 100))
}

/**
 * Zadání částky s DPH na řádku „Celkem s DPH" → dopočte jednotkovou cenu.
 * Přepínač „ceny s DPH" záměrně NEpřepínáme — respektujeme aktuální režim faktury:
 *  • režim „ceny s DPH" zapnutý → unit_price nese gross → uložíme gross / množství,
 *  • režim vypnutý (běžný) → z gross odečteme DPH shora a uložíme netto / množství.
 * Server přepočítá autoritativně. Podporuje výrazy přes evalMath.
 */
function setItemGross(item: InvoiceItem, raw: string): void {
  const gross = evalMath(raw)
  if (gross === null) return
  const qty = itemQuantity(item)
  if (qty === 0) return
  markStockPriceManual(item)
  if (form.value.prices_include_vat && supplierIsVatPayer.value) {
    // unit_price_without_vat nese cenu S DPH → ulož gross jako jednotkovou cenu.
    item.unit_price_without_vat = isTimeItem(item) ? round6(gross / qty) : unitPriceForAmount(gross, qty)
    return
  }
  // Běžný režim: dopočti netto odečtením DPH shora (u neplátce / RC je sazba 0).
  const vatRate = (form.value.reverse_charge || !supplierIsVatPayer.value)
    ? 0
    : (vatRates.value.find(v => v.id === item.vat_rate_id)?.rate_percent ?? 0)
  const net = gross / (1 + vatRate / 100)
  item.unit_price_without_vat = isTimeItem(item) ? round6(net / qty) : unitPriceForAmount(net, qty)
}

// Přepínač „ceny s DPH" má smysl jen pro plátce DPH (u neplátce/RC je sazba 0 → gross = net).
const showPricesIncludeVatUI = computed(() => supplierIsVatPayer.value)

// ── Telefon ──
// Editor má na telefonu přes pět obrazovek. Méně častá pole (čísla a reference,
// příznaky dokladu) se sbalí, dokud nic neobsahují, šedé nápovědy se skryjí.
// Varování a vyplněné hodnoty zůstávají vidět vždy, nic se neschová potichu.
const isPhone = useIsPhone()
const refsOpen = ref(false)
const hasRefs = computed(() => paymentVsInvalid.value
  || [form.value.varsymbol, form.value.payment_variable_symbol, form.value.supplier_order_number].some(v => v.trim() !== ''))
const showRefs = computed(() => !isPhone.value || refsOpen.value || hasRefs.value)
const docOptionsOpen = ref(false)
const documentOptionActions = computed<RowAction[]>(() => [{
  key: 'retention',
  label: t('invoice.retention.title'),
  icon: 'clock',
  run: () => {
    retentionOptionRevealed.value = true
    docOptionsOpen.value = true
    void nextTick(() => retentionToggle.value?.focus())
  },
}])
const nonVatWalkInOption = computed(() =>
  !supplierIsVatPayer.value && !auth.isClientRole && form.value.invoice_type === 'invoice')
const activeDocFlags = computed(() => [
  showReverseChargeUI.value && form.value.reverse_charge ? t('invoice.reverse_charge') : null,
  supplierIsVatPayer.value && form.value.is_simplified ? t('invoice.simplified_document_short') : null,
  nonVatWalkInOption.value && form.value.is_simplified && !form.value.client_id ? t('invoice.without_customer') : null,
  showPricesIncludeVatUI.value && form.value.prices_include_vat ? t('invoice.prices_include_vat') : null,
  showIncomeTaxExemptUI.value && form.value.income_tax_exempt ? t('invoice.income_tax_exempt') : null,
  retentionVisible.value ? t('invoice.retention.title') : null,
].filter((flag): flag is string => flag !== null))
const docOptionsNeedAttention = computed(() => !!simplifiedOnlyClientWarning.value
  || (form.value.is_simplified && !!simplifiedBlockedReason.value)
  || (form.value.income_tax_exempt && showIncomeTaxExemptUI.value)
  || Object.keys(retentionServerErr.value).length > 0)
const showDocOptions = computed(() => !isPhone.value || docOptionsOpen.value || docOptionsNeedAttention.value)
// Klasifikace, dimenze, poznámky, výkazy a přílohy: na telefonu za jedním řádkem
// pod položkami. Rozepsaný výkaz nebo poznámka zůstávají vidět i sbalené.
const secondaryOpen = ref(false)
const showSecondary = computed(() => !isPhone.value || secondaryOpen.value)

/**
 * Účtenka (`?simplified=1`, dlaždice v mobilní nabídce Prodej) pro koncového zákazníka
 * placená na místě. Předvyplní jen to, co
 * by uživatel jinak přepínal ručně; vše zůstává běžným editorem a jde změnit.
 */
const receiptPreset = ref(false)

function applyReceiptPreset(): void {
  if (route.query.simplified !== '1' || form.value.invoice_type !== 'invoice'
    || (!supplierIsVatPayer.value && !nonVatWalkInOption.value)) return
  receiptPreset.value = true
  form.value.is_simplified = true
  if (supplierIsVatPayer.value) onSimplifiedToggle()
  form.value.payment_method = 'cash'
  form.value.prices_include_vat = supplierIsVatPayer.value
  pickDefaultCashRegister()
}

function pickDefaultCashRegister(): void {
  if (!receiptPreset.value || form.value.cash_register_id !== null || !showCashSettlement.value) return
  const registers = cashRegisters.value
  const preferred = registers.find(r => r.is_default) ?? (registers.length === 1 ? registers[0] : undefined)
  if (preferred) form.value.cash_register_id = preferred.id
}

watch(cashRegisters, pickDefaultCashRegister)

function switchReceiptToInvoice(): void {
  receiptPreset.value = false
  form.value.is_simplified = false
}
// Záhlaví sloupce jednotkové ceny — v režimu „ceny s DPH" je to cena včetně DPH.
const unitPriceHeaderLabel = computed(() => form.value.prices_include_vat && supplierIsVatPayer.value
  ? t('invoice.items_table.unit_price_gross')
  : t('invoice.items_table.unit_price'))

// ─── WORK REPORT ────────────────────────────────────────────────
const wrBillingSnapshot = ref<WorkReportBillingSnapshot | null>(null)
const wrBillingTemplateId = ref<number | null>(null)
const wrBillingModeChosen = ref(false)
const loadedProjectBillingContext = ref<Pick<Invoice, 'project_id' | 'project_name' | 'project_billing_template_id'> | null>(null)
function setLoadedProjectBillingContext(invoice: Pick<Invoice, 'project_id' | 'project_name' | 'project_billing_template_id'>): void {
  loadedProjectBillingContext.value = { project_id: invoice.project_id, project_name: invoice.project_name, project_billing_template_id: invoice.project_billing_template_id }
}
const wrBillingProjectName = computed(() => projects.value.find(project => project.id === form.value.project_id)?.name
  ?? (loadedProjectBillingContext.value?.project_id === form.value.project_id ? loadedProjectBillingContext.value?.project_name ?? '' : ''))
const wrBillingPeriod = ref('')
const wrBillingStale = ref(false)
const wrBillingReportId = ref<number | null>(null)
const wrBillingCurrentPreview = ref<WorkReportBillingPreview | null>(null)
const wrBillingPending = ref(false)
const wrBillingPendingPreview = ref<WorkReportBillingPreview | null>(null)
const billingDraftId = ref<number | null>(null)
const wrBillingLegacyItemId = ref<number | null>(null)
function queueWrBilling(preview: WorkReportBillingPreview) {
  wrBillingPendingPreview.value = preview
  wrBillingPending.value = true
}
// Po částečném uložení držíme serverové ID i nové řádky. Ruční řádky si ponechají
// identitu objektu kvůli lokálním dimenzím a skladovým volbám pro případ opakování.
function syncBillingInvoiceItems(items: InvoiceItem[], transferred = false, removedLegacyId?: number): void {
  const rows = items.filter(item => item.item_kind !== 'discount')
  const oldBilling = new Map(form.value.items.filter(item => item.work_report_billing_key != null).map(item => [item.work_report_billing_key, item]))
  const oldManual = form.value.items.filter(item => item.work_report_billing_key == null && (removedLegacyId == null || item.id !== removedLegacyId))
  form.value.items = rows.map((row, index) => {
    const previous = transferred
      ? (row.work_report_billing_key != null ? oldBilling.get(row.work_report_billing_key) : oldManual.shift())
      : form.value.items[index]
    return previous ? Object.assign(previous, row) : { ...row }
  })
  storedItemQuantities.value = form.value.items.map(item => ({ quantity: item.quantity, unit: item.unit }))
  rememberLoadedStockPrices()
}
const wrOpen = ref(false)
const wrTitle = ref('')
const wrDisplayOptions = ref<Partial<WorkReportDisplayOptions> | null>(null)
const wrItems = ref<WorkReportItem[]>([])
const wrVatRateId = ref<number | null>(null)

// ─── MATERIAL REPORT ────────────────────────────────────────────
const matOpen = ref(false)
const matTitle = ref('')
const matItems = ref<WorkReportMaterial[]>([])
const matVatRateId = ref<number | null>(null)

function vatRateIdByPercent(p: number): number | null {
  const r = vatRates.value.find(x => Math.round(Number(x.rate_percent)) === p && !x.is_reverse_charge)
  return r ? r.id : null
}

async function loadWorkReport() {
  if (!invoiceId.value) return
  const wr = await invoicesApi.getWorkReport(invoiceId.value)
  if (wr) {
    wrBillingModeChosen.value = true
    wrBillingReportId.value = wr.id
    wrBillingCurrentPreview.value = wr.billing_preview ?? null
    wrBillingSnapshot.value = wr.billing_snapshot ?? null
    wrBillingTemplateId.value = wr.billing_template_id ?? null
    wrBillingPeriod.value = wr.billing_period ?? (form.value.tax_date || form.value.issue_date || '').slice(0, 7)
    wrBillingStale.value = !!wr.billing_stale
    wrDisplayOptions.value = wr.display_options ?? null
    wrTitle.value = wr.title
    wrItems.value = wr.items.map(i => ({ ...i }))
    // Neplátce DPH: vždy 0% „Osvobozeno" (defaultVatRateId()), ať se do položek faktury
    // nepropíše DPH — sazba je pro něj skrytá. Plátce: uložená → 21 % → fallback.
    wrVatRateId.value = supplierIsVatPayer.value
      ? (wr.vat_rate_id ?? vatRateIdByPercent(21) ?? defaultVatRateId())
      : defaultVatRateId()
    if (wr.items.length > 0 || wr.billing_snapshot) wrOpen.value = true
    // Materiál
    if (wr.material_title) matTitle.value = wr.material_title
    matItems.value = (wr.materials ?? []).map(m => ({ ...m }))
    storedMatQuantities.value = (wr.materials ?? []).map(m => ({ quantity: m.quantity, unit: m.unit }))
    matVatRateId.value = supplierIsVatPayer.value
      ? (wr.material_vat_rate_id ?? vatRateIdByPercent(12) ?? defaultVatRateId())
      : defaultVatRateId()
    if (matItems.value.length > 0) matOpen.value = true
  }
}

// Pro výpočty + uložení: jen řádky s vyplněným popisem. Prázdné řádky uživatel
// typicky nevyplní (přidal Přidat řádek a zapomněl), automaticky je ignorujeme,
// aby totals v položce faktury seděly s tím, co se opravdu uloží.
const wrItemsValid = computed(() => wrItems.value.filter(i => (i.description || '').trim() !== ''))
const wrTotalHours = computed(() => wrItemsValid.value.reduce((s, i) => s + workHours(i), 0))
const wrTotalAmount = computed(() => wrItemsValid.value.reduce((s, i) => s + workRowTotal(i), 0))
const wrDurationTotal = computed(() => durationTotal(wrItemsValid.value))

function addWrItem() {
  // 1. project hourly rate, 2. client hourly rate, 3. existing WR row rate, 4. default 1500
  const projectRate = projects.value.find(p => p.id === form.value.project_id)?.hourly_rate
  const clientRate = clients.value.find(c => c.id === form.value.client_id)?.hourly_rate
  const previousRate = wrItems.value[wrItems.value.length - 1]?.rate
  const defaultRate = (projectRate && projectRate > 0) ? projectRate
    : (clientRate && clientRate > 0) ? clientRate
    : (previousRate && previousRate > 0) ? previousRate
    : 1500
  wrItems.value.push({ description: '', hours: 1, duration_minutes: 60, rate: defaultRate, order_index: wrItems.value.length })
  focusLastRow('[data-row-input="inv-wr"]', paneDom.root())
}
function removeWrItem(idx: number) {
  wrItems.value.splice(idx, 1)
}

function moveWrItem(idx: number, dir: -1 | 1) {
  const newIdx = idx + dir
  if (newIdx < 0 || newIdx >= wrItems.value.length) return
  const [item] = wrItems.value.splice(idx, 1)
  wrItems.value.splice(newIdx, 0, item)
}
async function openWorkReport() {
  wrBillingPeriod.value ||= (form.value.tax_date || form.value.issue_date || '').slice(0, 7)
  const project = projects.value.find(p => p.id === form.value.project_id)
  const defaultTemplate = project ? project.billing_template_id
    : (loadedProjectBillingContext.value?.project_id === form.value.project_id ? loadedProjectBillingContext.value?.project_billing_template_id : null)
  if (!wrBillingModeChosen.value && wrBillingReportId.value == null && !wrBillingSnapshot.value && defaultTemplate) {
    try {
      const template = (await workReportBillingApi.list()).find(item => item.id === defaultTemplate)
      if (template && template.currency === form.value.currency) { wrBillingTemplateId.value = template.id; wrBillingSnapshot.value = JSON.parse(JSON.stringify(template)) }
    } catch (e) {
      error.value = apiErrorMessage(e, t('common.error'))
      return
    }
  }
  if (wrVatRateId.value == null) wrVatRateId.value = supplierIsVatPayer.value ? (vatRateIdByPercent(21) ?? defaultVatRateId()) : defaultVatRateId()
  if (wrItems.value.length === 0) {
    const date = (form.value.tax_date || form.value.issue_date || '').slice(0, 7) // YYYY-MM
    wrTitle.value = date ? t('invoice.wr_title_with_date', { date }) : t('invoice.work_report')
    addWrItem()
  }
  wrOpen.value = true
}

// Přenese sumu výkazu jako jednu položku faktury (popis = title výkazu, qty = 1, cena = celková suma výkazu).
// Pokud už existuje položka se stejným popisem (= title výkazu), AKTUALIZUJE ji
// (množství / cena / DPH zůstává); jinak přidá novou. Tím se opětovné kliknutí
// "Přenést jako položku faktury" po editaci výkazu chová jako sync, ne jako duplicate.
function pushWrToInvoiceItem() {
  if (wrItemsValid.value.length === 0) return
  const totalAmount = wrTotalAmount.value
  const defaultVatId = defaultVatRateId()
  const description = wrTitle.value || t('invoice.work_report')
  // Cíleně "ks" (kus) — výkaz se přenáší jako 1 × celková suma.
  // Když uživatel "ks" v číselníku nemá, fallback na literál (přidá free-text).
  const unit = units.value.find(u => u.code === 'ks')?.code || 'ks'

  // 1. Položka se shodným popisem → sync (aktualizace ceny).
  // 2. Jinak prázdná položka (z blankItem na nové faktuře) → naplň ji, ne push.
  //    Cena se ignoruje — blankItem default cenu předvyplňuje z project.hourly_rate
  //    (nebo client.hourly_rate fallback), takže placeholder typicky cenu má.
  // 3. Jinak nová položka.
  // Textový řádek se stejným textem není položka výkazu (nemá cenu), přeskočí se.
  const existing = amountItems(form.value.items).find(it => (it.description || '').trim() === description.trim())
  const empty = !existing
    ? amountItems(form.value.items).find(it => (it.description || '').trim() === '')
    : undefined
  const target = existing || empty

  if (target) {
    target.description = description
    target.quantity = 1
    target.duration_minutes = null
    target.unit = unit
    target.unit_price_without_vat = totalAmount
    // Sazba DPH práce dle volby výkazu (uživatel ji explicitně nastavuje selectorem).
    if (wrVatRateId.value != null) target.vat_rate_id = wrVatRateId.value
  } else {
    form.value.items.push({
      description,
      quantity: 1,
      duration_minutes: null,
      unit,
      unit_price_without_vat: totalAmount,
      vat_rate_id: wrVatRateId.value ?? defaultVatId,
      order_index: form.value.items.length,
    })
  }
}

async function deleteWorkReport() {
  if (!confirm(t('invoice.wr_delete_confirm'))) return
  // Pokud je faktura už uložená, smaž i z DB; jinak jen lokálně.
  if (invoiceId.value) {
    try {
      await invoicesApi.deleteWorkReport(invoiceId.value, isForce.value)
    } catch (e: any) {
      // 404 = výkaz v DB neexistuje (nový), pokračuj s lokálním clear
      if (e?.response?.status !== 404) {
        error.value = apiErrorMessage(e, t('invoice.wr_delete_failed'))
        return
      }
    }
  }
  wrItems.value = []
  wrTitle.value = ''
  wrBillingSnapshot.value = null
  wrBillingTemplateId.value = null
  wrBillingPending.value = false
  wrOpen.value = false
}

/**
 * Pokud uživatel má otevřený výkaz s položkami, ověř jestli odpovídá faktuře.
 * Vrací null = OK, jinak warning string pro confirm().
 */
function checkWorkReportSync(): string | null {
  if (wrBillingSnapshot.value) {
    return billingSaveNeedsConfirmation({ snapshot: wrBillingSnapshot.value, stale: wrBillingStale.value, pending: wrBillingPending.value,
      reportId: wrBillingReportId.value, preview: wrBillingCurrentPreview.value, invoiceItems: form.value.items })
      ? t('work_report_billing.save_unsynced_confirm', { description: wrTitle.value || t('invoice.work_report') }) : null
  }
  if (!wrOpen.value || wrItemsValid.value.length === 0) return null
  const totalHours = Math.round(wrTotalHours.value * 100) / 100
  const totalAmount = Math.round(wrTotalAmount.value * 100) / 100
  const description = (wrTitle.value || t('invoice.work_report')).trim()
  if (description === '') return null

  const ccy = currencies.value.find(c => c.id === form.value.currency_id)?.code || ''
  const loc = locale.value === 'cs' ? 'cs' : 'en-US'
  const item = amountItems(form.value.items).find(it => (it.description || '').trim() === description)

  if (!item) {
    return t('invoice.wr_not_in_items_confirm', {
      description,
      hours: totalHours,
      amount: totalAmount.toLocaleString(loc),
      ccy,
    })
  }

  const invoiceItemAmount = Math.round(itemAmount(item) * 100) / 100
  const amountDiff = Math.abs(invoiceItemAmount - totalAmount) > 0.01

  if (amountDiff) {
    return t('invoice.wr_diff_confirm', {
      hours: totalHours,
      amount: totalAmount.toLocaleString(loc),
      itemAmount: invoiceItemAmount.toLocaleString(loc),
      ccy,
    })
  }
  return null
}

// ── Materiál: řádky + přenos ───────────────────────────────────────────
const unchangedItems = computed(() => unchangedRows(form.value.items, storedItemQuantities.value))
const unchangedMaterials = computed(() => unchangedRows(matItems.value, storedMatQuantities.value))
const matItemsValid = computed(() => matItems.value.filter(m => (m.description || '').trim() !== '' && (Number(m.quantity) || 0) > 0))
const matTotal = computed(() => matItemsValid.value.reduce((s, m) => s + Math.round((Number(m.quantity) || 0) * (Number(m.unit_price) || 0) * 100) / 100, 0))

/**
 * Obdoba checkWorkReportSync pro materiál: pokud má uživatel otevřený výkaz materiálu
 * s řádky, ověř že odpovídá položce faktury. Vrací null = OK, jinak warning pro confirm().
 */
function checkMaterialReportSync(): string | null {
  if (!matOpen.value || matItemsValid.value.length === 0) return null
  const total = Math.round(matTotal.value * 100) / 100
  const description = (matTitle.value || t('invoice.wr_material_title')).trim()
  if (description === '') return null

  const ccy = currencies.value.find(c => c.id === form.value.currency_id)?.code || ''
  const loc = locale.value === 'cs' ? 'cs' : 'en-US'
  const item = amountItems(form.value.items).find(it => (it.description || '').trim() === description)

  if (!item) {
    return t('invoice.wr_material_not_in_items_confirm', {
      description,
      amount: total.toLocaleString(loc),
      ccy,
    })
  }

  const invoiceItemAmount = Math.round(itemAmount(item) * 100) / 100
  if (Math.abs(invoiceItemAmount - total) > 0.01) {
    return t('invoice.wr_material_diff_confirm', {
      amount: total.toLocaleString(loc),
      itemAmount: invoiceItemAmount.toLocaleString(loc),
      ccy,
    })
  }
  return null
}

function addMatItem() {
  matItems.value.push({
    description: '',
    quantity: 1,
    unit: units.value.find(u => u.code === 'ks')?.code || 'ks',
    unit_price: 0,
    order_index: matItems.value.length,
  })
  focusLastRow('[data-row-input="inv-mat"]', paneDom.root())
}
function removeMatItem(idx: number) { matItems.value.splice(idx, 1) }
function moveMatItem(idx: number, dir: -1 | 1) {
  const newIdx = idx + dir
  if (newIdx < 0 || newIdx >= matItems.value.length) return
  const [item] = matItems.value.splice(idx, 1)
  matItems.value.splice(newIdx, 0, item)
}
function openMaterial() {
  if (matVatRateId.value == null) matVatRateId.value = supplierIsVatPayer.value ? (vatRateIdByPercent(12) ?? defaultVatRateId()) : defaultVatRateId()
  if (!matTitle.value) matTitle.value = t('invoice.wr_material_title')
  if (matItems.value.length === 0) addMatItem()
  matOpen.value = true
}

// Přenese sumu materiálu jako jednu položku faktury (popis = material_title, qty=1, cena = celkem).
function pushMatToInvoiceItem() {
  if (matItemsValid.value.length === 0) return
  const total = matTotal.value
  const description = (matTitle.value || t('invoice.wr_material_title')).trim()
  const unit = units.value.find(u => u.code === 'ks')?.code || 'ks'
  const existing = amountItems(form.value.items).find(it => (it.description || '').trim() === description)
  const empty = !existing ? amountItems(form.value.items).find(it => (it.description || '').trim() === '') : undefined
  const target = existing || empty
  if (target) {
    target.description = description
    target.quantity = 1
    target.duration_minutes = null
    target.unit = unit
    target.unit_price_without_vat = total
    if (matVatRateId.value != null) target.vat_rate_id = matVatRateId.value
  } else {
    form.value.items.push({
      description,
      quantity: 1,
      duration_minutes: null,
      unit,
      unit_price_without_vat: total,
      vat_rate_id: matVatRateId.value ?? defaultVatRateId(),
      order_index: form.value.items.length,
    })
  }
}

async function deleteMaterial() {
  if (!confirm(t('invoice.wr_delete_confirm'))) return
  // Vyprázdnění materiálu se uloží přes saveWorkReportMaterials([]) při submitu;
  // tady jen lokální clear (řádka work_reports zůstává kvůli práci).
  if (invoiceId.value) {
    try {
      await invoicesApi.saveWorkReportMaterials(invoiceId.value, {
        project_id: form.value.project_id,
        material_title: matTitle.value || t('invoice.wr_material_title'),
        material_vat_rate_id: matVatRateId.value,
        materials: [],
      }, isForce.value)
    } catch (e: any) {
      if (e?.response?.status !== 404) {
        error.value = apiErrorMessage(e, t('invoice.wr_delete_failed'))
        return
      }
    }
  }
  matItems.value = []
  matOpen.value = false
}

// ── Přílohy faktury ────────────────────────────────────────────────────
// Nová faktura: upload potřebuje id, které vznikne až po create → soubory
//   držíme v prohlížeči (pendingAttachments) a nahrajeme je v submit() po create.
// Editace: id už existuje → načteme existující a přidání/mazání řešíme hned (jako detail).
// Limity musí sedět s api UploadAttachmentAction.
const ATTACH_MAX_FILE = 10 * 1024 * 1024   // 10 MiB / soubor
const ATTACH_MAX_TOTAL = 20 * 1024 * 1024  // 20 MiB celkem
const pendingAttachments = ref<File[]>([])          // staging u nové faktury
const attachments = ref<InvoiceAttachment[]>([])     // existující (edit mód)
const attachmentsBusy = ref(false)
const attachmentDragOver = ref(false)
const attachmentsAllowed = computed(() =>
  ['invoice', 'proforma', 'credit_note'].includes(form.value.invoice_type))

function formatBytes(n: number): string {
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${Math.round(n / 1024)} kB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}
async function loadAttachments() {
  if (!invoiceId.value) return
  try { attachments.value = await invoicesApi.listAttachments(invoiceId.value) } catch { /* ignore */ }
}
// Editace: id existuje → nahraj rovnou (server validuje mime/velikost).
async function uploadNow(files: File[]) {
  if (!invoiceId.value || files.length === 0) return
  attachmentsBusy.value = true
  try {
    const r = await invoicesApi.uploadAttachments(invoiceId.value, files)
    attachments.value = r.items
    toast.success(t('invoice.attachments.upload_done', { n: r.created.length }))
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.attachments.upload_failed')))
  } finally {
    attachmentsBusy.value = false
  }
}
// Nová faktura: ulož do prohlížeče (klientská kontrola limitů), nahraje se po create.
function stagePending(files: File[]) {
  let total = pendingAttachments.value.reduce((s, f) => s + f.size, 0)
  for (const f of files) {
    if (f.size > ATTACH_MAX_FILE) { toast.warning(t('invoice.attachments.too_large', { name: f.name })); continue }
    if (total + f.size > ATTACH_MAX_TOTAL) { toast.warning(t('invoice.attachments.total_too_large')); break }
    pendingAttachments.value.push(f)
    total += f.size
  }
}
function addAttachmentFiles(files: File[]) {
  if (files.length === 0) return
  if (isEdit.value) void uploadNow(files)
  else stagePending(files)
}
function removePendingAttachment(i: number) { pendingAttachments.value.splice(i, 1) }
async function deleteAttachment(att: InvoiceAttachment) {
  if (!invoiceId.value) return
  if (!window.confirm(t('invoice.attachments.confirm_delete', { name: att.original_name }))) return
  try {
    await invoicesApi.deleteAttachment(invoiceId.value, att.id)
    attachments.value = attachments.value.filter(a => a.id !== att.id)
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.attachments.delete_failed')))
  }
}
function onAttachmentInputChange(e: Event) {
  const input = e.target as HTMLInputElement
  if (input.files) addAttachmentFiles(Array.from(input.files))
  input.value = ''
}
function onAttachmentDrop(e: DragEvent) {
  e.preventDefault()
  attachmentDragOver.value = false
  if (e.dataTransfer?.files) addAttachmentFiles(Array.from(e.dataTransfer.files))
}

/**
 * Změnil uživatel kurz proti hodnotě, kterou jsme z faktury načetli? Jen tehdy ho smíme
 * poslat — backend poslaný kurz chápe jako vědomý manuální override a přeskočí přepočet
 * z ČNB. `loadedRate` drží hodnotu z načtené faktury (u nové faktury je null).
 */
function userChangedExchangeRate(): boolean {
  const rate = form.value.exchange_rate
  if (form.value.currency === 'CZK' || !rate || rate <= 0) return false
  const loaded = loadedRate.value
  if (!loaded || loaded.currency !== form.value.currency) return true
  return Math.abs(loaded.rate - rate) > 1e-9
}

async function submit() {
  if (blockDemoMutation()) return
  // Tlačítko Uložit je při odesílání disabled, ale requestSubmit() z Ctrl+S
  // submit event vyvolá i tak — bez této pojistky by druhý stisk během
  // rozběhnutého requestu založil doklad dvakrát (stejně jako v editoru přijatých).
  if (submitting.value) return
  for (const item of form.value.items) {
    const fx = unresolvedStockPrice(stockQuoteStates.get(item), item.unit_price_without_vat)
    if (stockPriceBlocksSave(fx)) {
      toast.warning(t(fx === 'pending' ? 'invoice.stock_price_pending' : 'invoice.stock_price_missing', { currency: form.value.currency }))
      return
    }
  }
  flushLineDiscountDrafts()
  if (!validateDurationInputs(paneDom.root())) return
  // Tiše vyhoď prázdné řádky (bez popisu i bez ceny) — uživatel přidal řádek a nezapsal ho.
  // Zároveň smaž z form.value.items, ať checkWorkReportSync vidí stejnou množinu jako payload.
  // Částku dodá až ručně vyžádaný přenos výkazu. Nedokončený automatický řádek
  // s předvyplněnou sazbou není plnění; upravený řádek dál musí projít validací popisu.
  if (wrBillingPending.value) form.value.items = form.value.items.filter(item => !isUntouchedAutomaticItem(item))
  form.value.items = form.value.items.filter(it =>
    (it.description || '').trim() !== '' || (Number(it.unit_price_without_vat) || 0) !== 0
  )
  form.value.items.forEach((it, i) => (it.order_index = i))

  // Detekce nesouladu mezi výkazem a položkou faktury — uživatel má šanci se vrátit
  const wrWarning = checkWorkReportSync()
  if (wrWarning && !confirm(wrWarning)) return
  const matWarning = checkMaterialReportSync()
  if (matWarning && !confirm(matWarning)) return

  if (hasNonPositiveAmountToPay.value) {
    error.value = t('invoice.amount_positive_required')
    return
  }
  retentionServerErr.value = {}
  const retentionErrorKey = Object.values(retentionClientErr.value)[0]
  if (retentionErrorKey) {
    error.value = t(retentionErrorKey, { max: RETENTION_NOTE_MAX })
    return
  }
  // Množství s víc desetinnými místy, než jednotka dovoluje (2036). Nezaokrouhluje se,
  // uživatel opraví vstup sám; server by stejný doklad odmítl 400.
  if (form.value.items.some(itemQtyTooPrecise)
    || (matOpen.value && matItemsValid.value.some(m => matQtyTooPrecise(m)))) {
    error.value = t('invoice.quantity_decimals_blocked')
    return
  }

  submitting.value = true
  error.value = ''
  try {
    const payload = buildPayload(form.value.items)
    if (editedStatus.value !== 'draft' && !editedZero.value && isZeroInvoice.value) {
      if (!confirm(t('zeroInvoice.confirm_edit', { amount: formatMoney(0, form.value.currency) }) + '\n\n' + t('zeroInvoice.warning'))) return
      payload.confirm_zero_invoice = true
    }
    await saveDocument(payload)
  } catch (e: any) {
    error.value = apiErrorMessage(e, t('common.save_failed'))
    retentionServerErr.value = retentionServerErrors(e)
    // Toast + scroll k bannéru — uživatel může být odscrollovaný dole u tlačítka Uložit.
    toast.error(error.value)
    await nextTick()
    paneDom.querySelector('[data-error-banner]')?.scrollIntoView({ behavior: 'smooth', block: 'center' })
  } finally {
    submitting.value = false
  }
}

/** Tělo dokladu pro uložení i pro náhled zápisu (náhled ho uloží v odvolané transakci). */
function buildPayload(items: InvoiceItem[]): InvoicePayload {
  return {
      invoice_type: form.value.invoice_type,
      // Zjednodušený doklad bez odběratele: backend doplní koncového zákazníka firmy.
      client_id: form.value.client_id ?? null,
      project_id: form.value.project_id,
      issue_date: form.value.issue_date,
      tax_date: form.value.invoice_type === 'proforma' || isInstalmentCalendar.value ? null : form.value.tax_date,
      due_date: form.value.due_date,
      currency_id: form.value.currency_id,
      reverse_charge: form.value.reverse_charge,
      is_simplified: form.value.is_simplified,
      hide_customer_on_pdf: form.value.is_simplified && form.value.hide_customer_on_pdf,
      price_level_id: form.value.price_level_id,
      // Rozpis se posílá JEN u kalendáře. U ostatních typů by prázdné pole smazalo
      // rozpis dokladu, který se na kalendář teprve překlápí zpátky.
      payment_schedule: isPaymentCalendar.value
        ? form.value.payment_schedule.filter(r => r.due_on)
          .map(r => ({ ...r, tax_date: isRentCalendar.value ? (r.tax_date || null) : null }))
        : undefined,
      calendar_contract_ref: isInstalmentCalendar.value
        ? (isRentCalendar.value ? form.value.calendar_contract_ref.trim() || null : null)
        : undefined,
      prices_include_vat: form.value.prices_include_vat,
      income_tax_exempt: form.value.income_tax_exempt,
      income_tax_exempt_reason: form.value.income_tax_exempt ? (form.value.income_tax_exempt_reason || null) : null,
      language: form.value.language,
      supplier_order_number: form.value.supplier_order_number.trim() || null,
      invoice_description: form.value.invoice_description.trim() || null,
      ...(internalNoteEnabled.value ? { internal_note: form.value.internal_note.trim() || null } : {}),
      payment_variable_symbol: form.value.payment_variable_symbol.replace(/\s+/g, '') || null,
      note_above_items: form.value.note_above_items || null,
      note_below_items: form.value.note_below_items || null,
      advance_paid_amount: form.value.advance_paid_amount,
      discount_percent: form.value.discount_percent || 0,
      payment_method: form.value.payment_method,
      rounding_mode: form.value.rounding_mode,
      ...retentionPayload(retention.value, form.value.invoice_type, computed_totals.value.with_vat),
      // Hotovostní vyrovnání (migrace 1327): pokladna se posílá JEN u formy úhrady
      // „Hotově" — jinak natvrdo null, ať přepnutí na převod zruší i dřív založený PPD.
      cash_register_id: form.value.payment_method === 'cash' ? form.value.cash_register_id : null,
      auto_send_reminders: form.value.auto_send_reminders,
      // Kurz posíláme JEN když ho uživatel opravdu změnil proti načtené hodnotě. Backend
      // bere jakoukoli poslanou hodnotu jako manuální override a přeskočí přepočet z ČNB —
      // takže hydratovaný kurz odeslaný zpátky beze změny zablokoval přenačtení po změně
      // DUZP a doklad si nechal starý kurz. Nová faktura kurz nemá načtený, tam je každá
      // vyplněná hodnota uživatelská.
      exchange_rate: userChangedExchangeRate() ? form.value.exchange_rate : undefined,
      // Volitelný ruční varsymbol — backend ho akceptuje jen u draftu;
      // prázdný řetězec → backend uloží NULL a vygeneruje při issue automaticky.
      varsymbol: form.value.varsymbol.trim(),
      number_series_id: numberSeriesId.value,
      vat_classification_code: form.value.vat_classification_code,
      revenue_category: form.value.revenue_category,
      ...(tagsEnabled.value && (tagNames.value.length !== storedTagNames.value.length
        || tagNames.value.some((name, index) => name !== storedTagNames.value[index])) ? { tags: tagNames.value } : {}),
      revenue_category_id: form.value.revenue_category_id,
      // Textový řádek jde jen jako druh + text + pořadí; zbytek si server vynuluje.
      items: items.map((it, i) => isTextItem(it) ? textItemPayload(it, i) : ({
        id: it.id ?? null,
        description: it.description,
        quantity: itemQuantity(it),
        duration_minutes: isTimeItem(it) ? (it.duration_minutes ?? null) : null,
        unit: it.unit,
        unit_price_without_vat: it.unit_price_without_vat,
        // Ceníková cena (2035): round-trip, procento slevy dopočítá server.
        list_unit_price: it.list_unit_price ?? null,
        vat_rate_id: it.vat_rate_id,
        ...itemVatPayload(it),
        order_index: i,
        linked_work_report_id: it.linked_work_report_id ?? null,
        work_report_billing_key: it.work_report_billing_key ?? null,
        // B5: MUSÍ se posílat zpět, jinak je InvoiceRepository::replaceItems (DELETE+INSERT) tiše smaže.
        stock_item_id: it.stock_item_id ?? null,
        warehouse_id: it.warehouse_id ?? null,
        // Vybraná sériová čísla / šarže — round-trip ze stejného důvodu jako karta.
        tracking_allocations: it.stock_item_id != null ? (it.tracking_allocations ?? []) : [],
        manual_price: it.manual_price ?? false,
        // Totéž pro vazbu na kartu majetku (1177) — bez round-tripu by prodej zmizel.
        small_asset_id: it.small_asset_id ?? null,
        asset_id: it.asset_id ?? null,
        accrual_from: it.accrual_from || null,
        accrual_to: it.accrual_to || null,
        // Výnosový účet položky (F1) — round-trip jako ostatní pole položky.
        revenue_account_code: (it.revenue_account_code ?? '').trim() || null,
        counter_account_code: (it.counter_account_code ?? '').trim() || null,
        posting_rule_key: it.posting_rule_key || null,
        seller_item_code: it.seller_item_code ?? null,
        // Záloha odpočtového řádku (čerpání záloh): round-trip, jinak ji replaceItems zahodí.
        advance_invoice_id: it.advance_invoice_id ?? null,
        oss_applicable: it.oss_applicable ?? false,
        oss_consumer_country: it.oss_applicable ? (it.oss_consumer_country || null) : null,
        // Prázdný typ sazby se posílá jako null, ne jako „standard" — dosazení základní
        // sazby za uživatele by naimportovaný řádek s nezjištěným typem tiše vykázalo
        // v základní sazbě státu spotřeby. Backend null bere jako „zatím nezjištěno“
        // a do OSS podání takový řádek stejně nepustí.
        oss_rate_type: it.oss_applicable ? (it.oss_rate_type || null) : null,
        oss_supply_type: it.oss_applicable ? (it.oss_supply_type || 'goods') : null,
        oss_exchange_rate: it.oss_applicable ? (it.oss_exchange_rate ?? null) : null,
        oss_exchange_rate_date: it.oss_applicable ? (it.oss_exchange_rate_date ?? null) : null,
        oss_taxable_amount_return: it.oss_applicable ? (it.oss_taxable_amount_return ?? null) : null,
        oss_vat_amount_return: it.oss_applicable ? (it.oss_vat_amount_return ?? null) : null,
        oss_original_period: it.oss_applicable ? (it.oss_original_period ?? null) : null,
        // Skrytý round-trip, ne pole k odškrtnutí: příznak je ZÁZNAM O ODVOZENÍ („místo
        // plnění nešlo z čeho určit"), ne uživatelské rozhodnutí, takže dokud řádek
        // zůstává OSS, je pořád pravdivý. Zhasnout ho jde tím, co už systém umí — vypnutím
        // OSS na položce, které backend bere jako rozhodnutí člověka a zapíše 0
        // (InvoiceRepository::ossItemParams). Bez tohohle řádku by ho ale první uložení
        // faktury z UI ztratilo úplně: replaceItems je DELETE + INSERT, takže co editor
        // nepošle, to v databázi není — a kategorie „k ručnímu posouzení" z importu
        // 1 670 dokladů by zanikla, aniž by se na ni kdokoli podíval.
        oss_needs_manual_review: it.oss_applicable ? (it.oss_needs_manual_review ?? false) : false,
        // Řádek recyklačního příspěvku: typ, vazba indexem na zboží a snímek sazby.
        ...recyclingFees.payloadFields(it, items),
      })),
      // Řádky příspěvků spravuje editor sám, server je jen uloží.
      recycling_fees_auto: false,
    }
}

/** Uloží doklad a jeho navázané části (dimenze, výkazy, přílohy) a přejde na detail. */
async function saveDocument(payload: InvoicePayload): Promise<void> {
    const legacyItemIndex = wrBillingLegacyItemId.value == null ? -1 : form.value.items.findIndex(item => item.id === wrBillingLegacyItemId.value)
    const itemDimsSnapshot = docDims.snapshot(form.value.items)
    let saved: Invoice
    if ((isEdit.value && invoiceId.value) || billingDraftId.value) {
      saved = await invoicesApi.update(billingDraftId.value ?? invoiceId.value!, payload, isForce.value)
    } else {
      saved = await invoicesApi.create(payload)
      if (wrBillingSnapshot.value) billingDraftId.value = saved.id
    }
    // Editor může po uložení zůstat otevřený (selže výkaz), další uložení porovnává s tímto stavem.
    if (saved.status !== 'draft') {
      editedZero.value = zeroInvoice(saved, saved.amount_to_pay)
      editedNothingToPay.value = !!saved.nothing_to_pay
    }
    if (saved.tags) storedTagNames.value = saved.tags.map(tag => tag.name)
    if (wrBillingSnapshot.value) {
      if (legacyItemIndex >= 0) wrBillingLegacyItemId.value = saved.items[legacyItemIndex]?.id ?? null
      syncBillingInvoiceItems(saved.items)
    }
    await docDims.save(saved.id, itemDimsSnapshot)

    // EUR / cizí měna: backend stáhl kurz ČNB. Pokud byl použit fallback
    // (víkend, svátek nebo last-known kurz), upozorni uživatele.
    const rateMeta = saved._meta?.exchange_rate
    if (rateMeta?.fixed_missing) {
      // Firma je v pevném kurzovém režimu (§24/7), ale pro tohle období/měnu
      // pevný kurz chybí — doklad se uložil s denním kurzem ČNB (nezablokováno),
      // účetní by měl pevný kurz doplnit v nastavení.
      toast.warning(t('invoice.exchange_rate_fixed_missing', { currency: rateMeta.currency }))
    } else if (rateMeta?.fallback_used) {
      const rateStr = rateMeta.rate.toLocaleString(locale.value === 'cs' ? 'cs-CZ' : 'en-US', {
        minimumFractionDigits: 3, maximumFractionDigits: 4,
      })
      const dateStr = new Date(rateMeta.rate_date).toLocaleDateString(locale.value === 'cs' ? 'cs-CZ' : 'en-US')
      const key = rateMeta.source === 'last_known'
        ? 'invoice.czk_recap.warning_last_known'
        : 'invoice.czk_recap.warning_fallback'
      toast.warning(t(key, { rate: rateStr, currency: rateMeta.currency, date: dateStr }))
    }
    // §C/K4: účetní kurz na dokladu odchýlen od denního ČNB kurzu k DUZP (neblokující).
    for (const code of saved._warnings ?? []) {
      if (code === 'exchange_rate_cnb_deviation') {
        const m = saved._warning_meta?.exchange_rate_cnb_deviation
        toast.warning(t('invoice.warning.exchange_rate_cnb_deviation', {
          used: m ? m.used_rate.toFixed(3) : '',
          cnb: m ? m.cnb_rate.toFixed(3) : '',
          diff: m ? m.diff_percent.toFixed(2) : '',
        }))
      } else if (code === 'cash_settlement_failed') {
        // Vlastní hláška — důvod nese `_cash_settlement`, ne `invoice.warning.*`.
        toast.warning(t('cash_settlement.failed')
          + (saved._cash_settlement?.message ? ` (${saved._cash_settlement.message})` : ''))
      } else {
        // Ostatní kódy nemají parametry — stačí přeložit (issue #35: credit_note_positive_total).
        toast.warning(t(`invoice.warning.${code}`))
      }
    }
    notifyCashSettlement(saved._cash_settlement)
    // Po uložení faktury — pokud uživatel otevřel work report, ulož ho
    // (jen řádky s vyplněným popisem; prázdné řádky tiše ignorujeme — viz wrItemsValid)
    if (wrOpen.value && (wrItemsValid.value.length > 0 || wrBillingSnapshot.value || wrBillingReportId.value != null)) {
      try {
        await invoicesApi.saveWorkReport(saved.id, {
          project_id: saved.project_id,
          title: wrTitle.value,
          billing_template_id: wrBillingTemplateId.value,
          billing_snapshot: wrBillingSnapshot.value,
          ...(wrBillingSnapshot.value ? { billing_period: wrBillingPeriod.value || null } : {}),
          display_options: wrDisplayOptions.value,
          vat_rate_id: wrVatRateId.value,
          items: wrItemsValid.value.map((it, i) => ({
            description: it.description,
            work_date: it.work_date || null,
            hours: workHours(it),
            duration_minutes: it.duration_minutes ?? null,
            rate: Number(it.rate) || 0,
            order_index: i,
          })),
        }, isForce.value)
      } catch (e: any) {
        // Faktura je uložená, výkaz ne — nepokračuj v redirectu, ať uživatel nepřijde o data ve formuláři
        error.value = apiErrorMessage(e, t('invoice.wr_save_failed'))
        return
      }
    }
    // Výkaz materiálu — uloží se nezávisle (vlastní endpoint, sdílí work_reports řádku).
    if (matOpen.value && matItemsValid.value.length > 0) {
      try {
        await invoicesApi.saveWorkReportMaterials(saved.id, {
          project_id: saved.project_id,
          material_title: matTitle.value || t('invoice.wr_material_title'),
          material_vat_rate_id: matVatRateId.value,
          materials: matItemsValid.value.map((m, i) => ({
            description: m.description,
            quantity: Number(m.quantity) || 0,
            unit: (m.unit || 'ks').trim(),
            unit_price: Number(m.unit_price) || 0,
            order_index: i,
          })),
        }, isForce.value)
      } catch (e: any) {
        error.value = apiErrorMessage(e, t('invoice.wr_save_failed'))
        return
      }
    }
    // Přenos až po obou částech výkazu: chyba materiálu nesmí při dalším Save
    // přepsat už přenesené řádky starým obsahem formuláře.
    if (wrBillingSnapshot.value && wrBillingPending.value) {
      try {
        const preview = await workReportBillingApi.preview(saved.id)
        const legacyItemId = legacyItemIndex < 0 ? undefined : saved.items[legacyItemIndex]?.id
        const result = await workReportBillingApi.transfer(saved.id, preview.fingerprint, isForce.value, legacyItemId)
        syncBillingInvoiceItems(result.items, true, legacyItemId)
        wrBillingReportId.value = result.work_report.id
        wrBillingCurrentPreview.value = result.preview
        wrBillingStale.value = false
        wrBillingPending.value = false
        wrBillingLegacyItemId.value = null
      } catch (e: any) {
        error.value = apiErrorMessage(e, t('invoice.wr_save_failed'))
        return
      }
    }
    // Přílohy nasbírané u nové faktury (držené v prohlížeči) — nahraj teď, když známe id.
    // Selhání uploadu nesmí shodit už vytvořenou fakturu → jen upozorni, pokračuj na detail.
    if (pendingAttachments.value.length > 0) {
      try {
        await invoicesApi.uploadAttachments(saved.id, pendingAttachments.value)
        pendingAttachments.value = []
      } catch (e: any) {
        toast.warning(apiErrorMessage(e, t('invoice.attachments.post_save_failed')))
      }
    }
    if (postAfterSave) await postSavedInvoice(saved)
    const eetContinuation = eetChoiceVisible.value && eetOnSave.value !== 'none'
    if (workEditor.saved(saved.id, !eetContinuation)) return
    if (eetContinuation) {
      router.push({ path: `/invoices/${saved.id}`, query: { eet: eetOnSave.value } })
    } else {
      router.push(`/invoices/${saved.id}`)
    }
}

function previewItemReady(item: InvoiceItem): boolean {
  return !!item.description?.trim() && (Number(item.unit_price_without_vat) !== 0
    || (form.value.invoice_type === 'invoice' && !item.manual_price && item.unit_price_without_vat != null
      && String(item.unit_price_without_vat).trim() !== ''))
}
/** Co chybí, aby šel doklad pro náhled zápisu uložit (klíče `accounting.editor_posting.missing_*`). */
const previewMissing = computed<string[]>(() => {
  const missing: string[] = []
  if (!form.value.client_id && !form.value.is_simplified) missing.push('partner')
  if (!form.value.currency_id) missing.push('currency')
  const filled = form.value.items.filter(it => !isTextItem(it)
    && ((it.description || '').trim() !== '' || (Number(it.unit_price_without_vat) || 0) !== 0))
  if (filled.length === 0) missing.push('items')
  else if (!filled.every(previewItemReady)) missing.push('item_detail')
  return missing
})
const previewItems = computed(() => form.value.items.filter(it =>
  (it.description || '').trim() !== '' || (Number(it.unit_price_without_vat) || 0) !== 0))
const previewPayload = computed<InvoicePayload | null>(() => {
  if (!editorPostable.value || !form.value.currency_id || (!form.value.client_id && !form.value.is_simplified)) return null
  const items = previewItems.value
  const amounts = items.filter(it => !isTextItem(it))
  const complete = amounts.every(previewItemReady)
  return amounts.length > 0 && complete ? buildPayload(items) : null
})

let postAfterSave = false
/** Uložit a zaúčtovat: uloží doklad stejnou cestou jako Uložit, koncept vystaví a zaúčtuje. */
async function saveAndPost() {
  if (!canSaveAndPost.value) return
  postAfterSave = true
  try {
    await submit()
  } finally {
    postAfterSave = false
  }
}

/**
 * Zaúčtuje právě uložený doklad. Koncept se neúčtuje, proto ho nejdřív vystaví (stejná
 * akce jako Vystavit v detailu). Chyba zaúčtování uložení nevrací: doklad zůstane uložený.
 */
async function postSavedInvoice(saved: Invoice): Promise<void> {
  try {
    let issued = saved
    if (saved.status === 'draft') {
      if (zeroInvoice(saved, saved.amount_to_pay)) {
        if (!confirm(t('zeroInvoice.confirm_issue', { amount: formatMoney(0, saved.currency) }) + '\n\n' + t('zeroInvoice.warning'))) return
        issued = await invoicesApi.issue(saved.id, { confirm_zero_invoice: true })
      } else {
        issued = await invoicesApi.issue(saved.id)
      }
    }
    if (issued.nothing_to_post) {
      toast.info(t('zeroInvoice.nothing_to_post'))
      return
    }
    await accountingApi.postInvoice(issued.id)
    toast.success(t('accounting.editor_posting.posted_toast'))
  } catch (e: any) {
    if (numberingSettingsTarget(e) !== null) numberingErrorToast(e, t('invoice.issue_failed'))
    else postingErrorToast(e)
  }
}

// ─── EET: platba hned po vystavení (žádné „Reportovat do EET", politiku řeší server) ───
const eetCaps = useEetCapabilities()
const eetOnSave = ref<'none' | 'accept' | 'qr'>('none')
const eetChoiceVisible = computed(() =>
  eetCaps.canAccept.value && form.value.invoice_type === 'invoice' && !isZeroInvoice.value && (!isEdit.value || editedStatus.value === 'draft'))

async function deleteDraft() {
  if (!invoiceId.value) return
  if (!confirm(t('invoice.delete_draft_confirm'))) return
  try {
    await invoicesApi.delete(invoiceId.value)
    workEditor.allowLeave()
    router.push('/invoices')
  } catch (e: any) {
    error.value = apiErrorMessage(e, t('common.delete_failed'))
  }
}
useWindowTitle(
  () => [editorTitle.value, form.value.varsymbol.trim() || editedVarsymbol.value].filter(Boolean).join(' '),
  () => selectedClient.value?.company_name ?? selectedClientOption.value?.label ?? null,
)
const workEditor = useDocumentWorkEditor({
  ready: () => loaded.value,
  state: () => ({
    form: form.value, tags: tagNames.value, numberSeries: numberSeriesId.value, retention: retention.value,
    work: wrItems.value, materials: matItems.value, header: docDims.header.value,
    dimensions: docDims.snapshot(form.value.items),
    discounts: form.value.items.map(item => lineDiscountDrafts.get(item)),
    attachments: pendingAttachments.value.map(file => [file.name, file.size, file.lastModified]),
  }),
  busy: () => submitting.value,
  saveAndNew: submit,
})
const { control: densityControl, density: documentDensity, compact: compactDensity } = useDocumentDensity('sales-editor')
const compactPaymentMethod = ref<HTMLElement | null>(null)
const compactRounding = ref<HTMLElement | null>(null)
const pricesIncludeVatHintOpen = ref(false)
const tipDismissed = ref(false)
</script>

<template>
  <div v-if="!loaded" class="text-center text-neutral-500 py-12">{{ t('common.loading') }}</div>

  <div v-else class="max-w-5xl" :data-document-density="documentDensity">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
      <div>
        <RouterLink to="/invoices" class="text-sm text-neutral-600 hover:text-neutral-900">{{ t('invoice.back_to_list') }}</RouterLink>
        <h1 class="text-2xl font-semibold mt-1">
          {{ editorTitle }}
          <span class="text-sm font-normal text-neutral-500 ml-2">
            <span v-if="form.invoice_type === 'proforma'" class="px-2 py-0.5 bg-accent-100 text-accent-600 rounded">{{ t('type.proforma') }}</span>
            <span v-else-if="form.invoice_type === 'credit_note'" class="px-2 py-0.5 bg-danger-50 text-danger-500 rounded">{{ t('type.credit_note') }}</span>
            <span v-else-if="editedStatus !== 'draft'" class="px-2 py-0.5 bg-warning-50 text-warning-600 rounded">{{ t(editedStatus === 'paid' && editedNothingToPay ? 'status.no_payment' : `status.${editedStatus}`) }}</span>
            <span v-else class="px-2 py-0.5 bg-neutral-100 text-neutral-600 rounded">{{ t('status.draft') }}</span>
          </span>
        </h1>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <DensityToggle :ctrl="densityControl" document-appearance data-test="document-density-toggle" />
        <button v-if="isEdit && editedStatus === 'draft' && auth.canWrite('invoices.delete')" @click="deleteDraft" class="text-sm text-danger-500 hover:text-danger-600 cursor-pointer">
          {{ t('invoice.delete_draft_btn') }}
        </button>
      </div>
    </div>

    <!-- Banner pro úpravu vystavené faktury (force=1, správce nebo právo invoices.edit_issued) -->
    <div v-if="isForce && editedStatus !== 'draft'" class="mb-4 rounded-md border border-warning-500/50 bg-warning-50 p-4">
      <div class="flex items-start gap-3">
        <svg class="w-5 h-5 text-warning-500 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M5.07 19h13.86c1.54 0 2.5-1.67 1.73-3L13.73 4a2 2 0 0 0-3.46 0L3.34 16c-.77 1.33.19 3 1.73 3z"/></svg>
        <div class="text-sm text-warning-600">
          <div class="font-semibold mb-1">{{ t('invoice.edit_issued_warning') }}</div>
          <p>{{ t('invoice.edit_issued_body', { varsymbol: editedVarsymbol, status: editedStatus }) }}</p>
          <p v-if="editedType === 'invoice' && form.invoice_type === 'invoice' && form.is_simplified !== editedSimplified" class="mt-1 font-medium">
            {{ t('invoice.simplified_series_change') }}
          </p>
        </div>
      </div>
    </div>

    <div v-if="form.is_simplified && (supplierIsVatPayer || nonVatWalkInOption) && (receiptPreset || isPhone) && (!compactDensity || !tipDismissed)"
      class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-primary-200 bg-primary-50 px-4 py-2.5 text-sm text-primary-800"
      data-test="receipt-banner">
      <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M9 14l2 2 4-4M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16l-3-2-2 2-2-2-2 2-2-2-3 2z" />
      </svg>
      <span class="min-w-0 flex-1 basis-56">
        <span class="font-semibold">{{ t('invoice.receipt_banner_title') }}</span>
        <span class="text-primary-700"> · {{ supplierIsVatPayer
          ? t('invoice.receipt_banner_text', { limit: simplifiedLimitLabel })
          : t('invoice.receipt_banner_non_payer') }}</span>
      </span>
      <button v-if="editedStatus === 'draft'" type="button" class="cursor-pointer whitespace-nowrap font-medium underline" @click="switchReceiptToInvoice">
        {{ t('invoice.receipt_switch') }}
      </button>
      <DocumentTipDismiss v-if="compactDensity" @dismiss="tipDismissed = true" />
    </div>

    <form ref="editorForm" @submit.prevent="submit" class="space-y-4">
      <!-- Klient + zakázka + datumy -->
      <div data-density-grid class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
          <div class="flex flex-wrap items-center justify-between gap-2" :class="compactDensity ? 'mb-2' : 'mb-3'">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.client') }} &amp; {{ t('invoice.project') }}</h3>
            <RowActionsMenu v-if="retentionAvailable" :actions="documentOptionActions" :inline-count="0"
              :menu-label="t('invoice.doc_options_more')" data-test="doc-options-more" />
          </div>
          <div data-density-flow :class="compactDensity ? 'flex flex-col' : 'space-y-3'">
            <div data-density-field>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.doc_type') }} *</label>
              <select v-model="form.invoice_type" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
                <option value="invoice">{{ t('invoice.doc_invoice') }}</option>
                <option value="proforma">{{ t('invoice.doc_proforma') }}</option>
                <option value="credit_note">{{ t('invoice.doc_credit_note') }}</option>
                <!-- § 31/31a — kalendář má vlastní typ, ne příznak: jiné náležitosti
                     (rozpis plateb místo plnění) i jiná pravidla pro DUZP. -->
                <option value="rent_calendar">{{ t('invoice.doc_rent_calendar') }}</option>
                <option value="advance_calendar">{{ t('invoice.doc_advance_calendar') }}</option>
                <option v-if="editedType === 'payment_calendar'" value="payment_calendar">{{ t('invoice.doc_payment_calendar') }}</option>
              </select>
              <p v-if="isRentCalendar" class="text-xs text-neutral-500 mt-1">
                {{ t('invoice.rent_calendar_hint') }}
              </p>
              <p v-else-if="form.invoice_type === 'advance_calendar'" class="text-xs text-neutral-500 mt-1">
                {{ t('invoice.advance_calendar_hint') }}
              </p>
              <p v-else-if="form.invoice_type === 'payment_calendar' && editedStatus === 'draft'" class="text-xs text-warning-600 mt-1">
                {{ t('invoice.payment_calendar_legacy_hint') }}
              </p>
              <p v-if="form.invoice_type === 'credit_note'" class="text-xs text-warning-600 mt-1">
                {{ t('invoice.credit_note_warning') }}
              </p>
              <p v-if="typeWillRenumber" class="text-xs text-warning-600 mt-1">
                {{ t('invoice.type_change_renumber', { varsymbol: editedVarsymbol ?? '' }) }}
              </p>
            </div>
            <div data-density-field v-if="isRentCalendar">
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.calendar_contract_ref') }} *</label>
              <input v-model="form.calendar_contract_ref" type="text" maxlength="190"
                :placeholder="t('invoice.calendar_contract_ref_placeholder')"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
              <DocumentFieldHint class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t('invoice.calendar_contract_ref_hint') }}</DocumentFieldHint>
            </div>
            <div data-density-field data-density-wide-control>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.client') }}{{ form.is_simplified ? '' : ' *' }}</label>
              <div data-density-control class="flex gap-2">
                <div class="flex-1 min-w-0">
                  <SearchableSelect
                    :model-value="form.client_id"
                    @update:model-value="(v) => { form.client_id = v; onClientChange() }"
                    remote
                    :loading="clientsLoading"
                    :options="clientOptions"
                    :selected-option="selectedClientOption"
                    @search="onClientSearch"
                    :placeholder="form.is_simplified ? t('invoice.walk_in_customer_placeholder') : t('invoice.select_client')"
                    :clearable="form.is_simplified"
                  />
                </div>
                <ClientRegistryCheck :client-id="form.client_id" :client="selectedClient" icon-only @updated="onClientRegistryUpdated" />
                <button type="button" data-test="new-client" @click="clientModalOpen = true"
                  class="cursor-pointer shrink-0 h-9 px-3 inline-flex items-center gap-1.5 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md text-sm font-medium"
                  :title="t('client.new_title')" :aria-label="t('client.new_title')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                  </svg>
                  <span class="hidden sm:inline">{{ t('client.partner_info.new_short') }}</span>
                </button>
              </div>
              <PartnerIdentityLine :client="selectedClient ?? null" :document-has-vat="computed_totals.vat !== 0"
                :document-check="clientDicCheck" :can-take-from-card="canTakeClientFromCard" @take-from-card="partnerFromCardOpen = true">
                <span v-if="viesResult && viesResult.status !== 'no_dic'" data-test="client-vies" class="inline-flex items-center gap-1 align-bottom" :title="viesResult.name || undefined">
                  <template v-if="viesResult.status === 'checking'">
                    <span class="text-neutral-400">{{ t('invoice.vies.checking_short') }}</span>
                  </template>
                  <template v-else-if="viesResult.status === 'valid'">
                    <svg class="w-3.5 h-3.5 text-success-600 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <span class="text-success-600">{{ t('invoice.vies.valid_short') }}</span>
                  </template>
                  <template v-else-if="viesResult.status === 'invalid'">
                    <svg class="w-3.5 h-3.5 text-danger-500 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    <span class="text-danger-500">{{ viesResult.message }}</span>
                  </template>
                  <span v-else class="text-warning-600">⚠ {{ viesResult.message }}</span>
                </span>
              </PartnerIdentityLine>
              <PartnerFromCardDialog v-if="partnerFromCardOpen && invoiceId" kind="sale" :invoice-id="invoiceId"
                @close="partnerFromCardOpen = false" @applied="onClientTakenFromCard" />
            </div>
            <!-- Cenová hladina dokladu: přepíše hladinu odběratele pro nacenění skladových řádků
                 (např. expresní vs. standardní objednávka). Ruční ceny řádků se nemění. -->
            <div v-if="stockEnabled && priceLevelOptions.length > 0 && !auth.isClientRole">
              <label for="invoice-price-level" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.price_level.label') }}</label>
              <select id="invoice-price-level" v-model="form.price_level_id"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
                <option :value="null">{{ clientPriceLevelName ? t('invoice.price_level.from_client', { name: clientPriceLevelName }) : t('invoice.price_level.from_client_none') }}</option>
                <option v-for="l in priceLevelOptions" :key="l.id" :value="l.id">{{ l.name }}</option>
              </select>
              <p v-if="priceLevelStale" class="text-xs text-warning-600 mt-1">{{ t('invoice.price_level.stale') }}</p>
              <p v-else class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t('invoice.price_level.hint') }}</p>
            </div>
            <!-- Firma mezitím deaktivovala všechny hladiny: výběr zmizí, zrušení hladiny konceptu ale nesmí být tiché. -->
            <p v-else-if="stockEnabled && priceLevelStale && !auth.isClientRole" class="text-xs text-warning-600">{{ t('invoice.price_level.stale') }}</p>
            <div v-if="!auth.isClientRole">
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.project') }}</label>
              <div class="flex gap-2">
                <div class="flex-1 min-w-0">
                  <SearchableSelect
                    :model-value="form.project_id"
                    @update:model-value="(v) => { form.project_id = v; onProjectChange() }"
                    :options="projects.map(p => ({ value: p.id, label: p.name + (p.status !== 'active' ? ` (${p.status})` : ''), secondary: p.project_number ?? undefined }))"
                    :placeholder="t('invoice.no_project')"
                    :disabled="!form.client_id"
                  />
                </div>
                <button type="button" @click="projectModalOpen = true" :disabled="!form.client_id"
                  class="cursor-pointer shrink-0 h-9 px-3 inline-flex items-center gap-1.5 border border-primary-500/40 text-primary-700 hover:bg-primary-50 disabled:opacity-50 disabled:cursor-not-allowed rounded-md text-sm font-medium"
                  :title="t('project.new_title')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                  </svg>
                  <span class="hidden sm:inline">{{ t('invoice.new_project_short') }}</span>
                </button>
              </div>
            </div>
            <div>
              <label :for="`${pageId}-invoice-description`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.description.label') }}</label>
              <input :id="`${pageId}-invoice-description`" v-model="form.invoice_description" type="text" maxlength="255"
                :placeholder="t('invoice.description.placeholder')" data-test="invoice-description"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
              <DocumentFieldHint class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t('invoice.description.hint') }}</DocumentFieldHint>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.currency') }}</label>
                <select v-model.number="form.currency_id" @change="onCurrencyChange"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
                  <option v-for="c in currencies" :key="c.id" :value="c.id">{{ c.label }}</option>
                </select>
              </div>
              <div>
                <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.language') }}</label>
                <select v-model="form.language" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
                  <option value="cs">CZ</option>
                  <option value="en">EN</option>
                </select>
              </div>
            </div>
            <Teleport :to="compactPaymentMethod" :disabled="!compactDensity || !compactPaymentMethod">
            <div data-density-field data-density-wide-control>
              <label :for="`${pageId}-payment-method`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('payment_method.label') }}</label>
              <select :id="`${pageId}-payment-method`" v-model="form.payment_method" data-density-control
                class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
                <!-- Stejná sada jako ENUM v DB (přijaté faktury nemají jen `card_online`). Kdyby tu chyběly,
                     doklad s nově povolenou hodnotou by vykreslil PRÁZDNÝ select. -->
                <option value="bank_transfer" :disabled="simplifiedTransferBlocked">{{ t('payment_method.bank_transfer') }}</option>
                <option value="direct_debit">{{ t('payment_method.direct_debit') }}</option>
                <option value="card">{{ t('payment_method.card') }}</option>
                <option value="card_online">{{ invoicePaymentMethodLabel(t, 'card_online', paymentGatewayName) }}</option>
                <option value="cash">{{ t('payment_method.cash') }}</option>
                <option value="cash_on_delivery">{{ t('payment_method.cash_on_delivery') }}</option>
                <option value="offset">{{ t('payment_method.offset') }}</option>
                <option value="other">{{ t('payment_method.other') }}</option>
              </select>
              <p v-if="form.payment_method !== 'bank_transfer'" class="text-xs text-warning-600 mt-1">
                {{ t('payment_method.hint') }}
              </p>
              <p v-else-if="simplifiedTransferBlocked" class="text-xs text-danger-600 mt-1" data-test="simplified-transfer-blocked">
                {{ t('invoice.simplified_transfer_blocked') }}
              </p>
            </div>
            <!-- Hotovostní vyrovnání (migrace 1327): pokladna k formě úhrady „Hotově".
                 Nepovinné — bez pokladny se nic nezaúčtuje a faktura zůstane pohledávkou. -->
            <div v-if="showCashSettlement" data-density-field data-density-wide-control>
              <label :for="`${pageId}-cash-register`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('cash_settlement.register_label') }}</label>
              <select :id="`${pageId}-cash-register`" v-model="form.cash_register_id" data-density-control
                class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface">
                <option :value="null">{{ t('cash_settlement.none') }}</option>
                <option v-for="r in cashRegisters" :key="r.id" :value="r.id">
                  {{ r.name }} ({{ r.account_code }})
                </option>
              </select>
              <p v-if="cashRegisters.length === 0" class="text-xs text-neutral-500 mt-1">
                {{ t('cash_settlement.no_registers') }}
              </p>
              <p v-else-if="form.cash_register_id" class="text-xs text-neutral-500 mt-1">
                {{ t('cash_settlement.invoice_hint') }}
              </p>
            </div>
            </Teleport>
            <!-- Telefon: příznaky dokladu pod jedním řádkem. Zapnuté
                 příznaky jsou vidět jako štítky i sbalené, varování sekci otevře. -->
            <button v-if="isPhone" type="button"
              class="flex min-h-11 w-full cursor-pointer items-center gap-2 rounded-md border border-neutral-300 px-3 py-2 text-left text-sm text-neutral-700"
              :aria-expanded="showDocOptions" data-test="doc-options-toggle"
              @click="docOptionsOpen = !docOptionsOpen">
              <span class="font-medium">{{ t('invoice.doc_options') }}</span>
              <span class="flex min-w-0 flex-1 flex-wrap justify-end gap-1">
                <span v-for="flag in activeDocFlags" :key="flag" class="truncate rounded bg-primary-50 px-1.5 py-0.5 text-xs text-primary-700">{{ flag }}</span>
              </span>
              <svg class="h-4 w-4 shrink-0 text-neutral-400 transition-transform" :class="showDocOptions ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
              </svg>
            </button>
            <div v-show="showDocOptions" data-density-flow :class="compactDensity ? 'flex flex-col' : 'space-y-3'">
            <Teleport :to="compactRounding" :disabled="!compactDensity || !compactRounding">
            <div v-if="form.invoice_type !== 'proforma'" data-density-field data-density-wide-control>
              <label :for="`${pageId}-rounding`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.rounding.label') }}</label>
              <select :id="`${pageId}-rounding`" v-model="form.rounding_mode" :disabled="!roundingAvailable" data-density-control
                class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface disabled:opacity-50">
                <option value="auto">{{ t('invoice.rounding.auto') }}</option>
                <option value="none">{{ t('invoice.rounding.none') }}</option>
                <option value="whole_czk">{{ t('invoice.rounding.whole_czk') }}</option>
                <option value="whole_czk_card">{{ t('invoice.rounding.whole_czk_card') }}</option>
                <option v-if="roundingAdvanceOptionVisible" value="whole_czk_advance">{{ t('invoice.rounding.whole_czk_advance_company') }}</option>
              </select>
              <p class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t(!roundingAvailable ? 'invoice.rounding.unavailable' : cardNotRounded ? 'invoice.rounding.card_not_rounded' : 'invoice.rounding.hint') }}</p>
            </div>
            </Teleport>
            <div v-if="showReverseChargeUI">
              <label class="flex items-center gap-2 text-sm text-neutral-700">
                <input v-model="form.reverse_charge" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                <span>{{ t('invoice.reverse_charge') }} ({{ t('invoice.totals.vat') }} 0 %)</span>
              </label>
              <!-- IO (#94): vysvětlení, proč na RC dokladu není sazba DPH — částky jsou
                   základ daně, samovyměřuje odběratel sazbou své země. -->
              <p v-if="!supplierIsVatPayer && form.reverse_charge" class="text-xs text-neutral-500 mt-1 ml-6">
                {{ t('invoice.reverse_charge_io_hint') }}
              </p>
            </div>
            <!-- § 30 ZDPH — zjednodušený daňový doklad. Důvod, proč ho nelze použít, se
                 ukazuje ŽIVĚ: jinak by se uživatel o zákazu dozvěděl až při vystavení,
                 kdy už doklad považuje za hotový. -->
            <div v-if="supplierIsVatPayer || nonVatWalkInOption">
              <label class="flex items-center gap-2 text-sm text-neutral-700">
                <input v-model="form.is_simplified" type="checkbox" class="rounded border-neutral-300 text-primary-600"
                  @change="onSimplifiedToggle" />
                <span>{{ nonVatWalkInOption ? t('invoice.allow_without_customer')
                  : isPhone ? t('invoice.simplified_document_short') : t('invoice.simplified_document') }}</span>
              </label>
              <!-- Zjednodušený doklad údaje odběratele nevyžaduje (§ 30a), klient zůstává
                   na dokladu kvůli statistikám a cenové hladině. Bez klienta se netiskne nic. -->
              <label v-if="supplierIsVatPayer && form.is_simplified && form.client_id" class="flex items-center gap-2 text-sm text-neutral-700 mt-1 ml-6"
                data-test="hide-customer-on-pdf">
                <input v-model="form.hide_customer_on_pdf" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                <span>{{ t('invoice.hide_customer_on_pdf') }}</span>
              </label>
              <p v-if="simplifiedOnlyClientWarning" data-test="simplified-only-client-warning"
                 class="text-xs text-warning-600 mt-1 ml-6">{{ simplifiedOnlyClientWarning }}</p>
              <p v-else-if="form.is_simplified && simplifiedBlockedReason"
                 class="text-xs text-warning-600 mt-1 ml-6">{{ simplifiedBlockedReason }}</p>
              <p v-else-if="supplierIsVatPayer && clientSimplifiedOnly && form.client_id" data-test="simplified-only-client-hint"
                 class="text-xs text-neutral-500 mt-1 ml-6">
                {{ form.invoice_type === 'credit_note'
                  ? t('invoice.simplified_only_client_credit_note_hint')
                  : t('invoice.simplified_only_client_hint', { limit: simplifiedLimitLabel }) }}
              </p>
              <p v-else-if="form.is_simplified && !form.client_id" class="text-xs text-neutral-500 mt-1 ml-6">
                {{ t('invoice.simplified_document_walk_in_hint') }}
              </p>
              <p v-else-if="supplierIsVatPayer" class="max-md:hidden text-xs text-neutral-500 mt-1 ml-6">
                {{ t('invoice.simplified_document_hint') }}
              </p>
            </div>
            <div v-if="showPricesIncludeVatUI">
              <div class="flex items-center gap-1">
                <label class="flex min-w-0 items-center gap-2 text-sm text-neutral-700">
                  <input v-model="form.prices_include_vat" type="checkbox" class="shrink-0 rounded border-neutral-300 text-primary-600" />
                  <span>{{ t('invoice.prices_include_vat') }}</span>
                </label>
                <InfoToggle v-if="compactDensity" v-model="pricesIncludeVatHintOpen" :controls="`${pageId}-prices-include-vat-hint`" class="shrink-0" />
              </div>
              <p v-show="!compactDensity || pricesIncludeVatHintOpen" :id="`${pageId}-prices-include-vat-hint`"
                class="mt-1 ml-6 text-xs text-neutral-500" :class="{ 'max-md:hidden': !compactDensity }">{{ t('invoice.prices_include_vat_hint') }}</p>
            </div>
            <div v-if="showIncomeTaxExemptUI">
              <label class="flex items-center gap-2 text-sm text-neutral-700">
                <input v-model="form.income_tax_exempt" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                <span>{{ t('invoice.income_tax_exempt') }}</span>
              </label>
              <p class="max-md:hidden text-xs text-neutral-500 mt-1 ml-6">{{ t('invoice.income_tax_exempt_hint') }}</p>
              <div v-if="form.income_tax_exempt" class="ml-6 mt-2">
                <input
                  v-model="form.income_tax_exempt_reason"
                  type="text"
                  maxlength="190"
                  :placeholder="t('invoice.income_tax_exempt_reason_placeholder')"
                  class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm"
                />
              </div>
            </div>
            <!-- Pozastávka (zádržné): výjimečná volba, bez zapnutí editor vypadá jako dřív. -->
            <div v-if="retentionOptionShown" data-test="retention-option">
              <label class="flex items-center gap-2 text-sm text-neutral-700">
                <input ref="retentionToggle" :checked="retention.enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600"
                  data-test="retention-toggle" @change="toggleRetention(($event.target as HTMLInputElement).checked)" />
                <span>{{ t('invoice.retention.title') }}</span>
              </label>
              <p v-if="!retention.enabled" class="max-md:hidden text-xs text-neutral-500 mt-1 ml-6">{{ t('invoice.retention.option_hint') }}</p>
              <div v-if="retentionVisible" class="ml-6 mt-2 space-y-2" data-test="retention-section">
                <div class="flex flex-wrap items-center gap-2">
                  <div role="tablist" :aria-label="t('invoice.retention.mode_label')" class="inline-flex gap-1 rounded-lg bg-neutral-100 p-1">
                    <button type="button" role="tab" :aria-selected="retention.mode === 'percent'" data-test="retention-mode-percent"
                      class="cursor-pointer min-h-8 rounded-md px-3 text-sm transition whitespace-nowrap"
                      :class="retention.mode === 'percent' ? 'bg-surface text-primary-700 font-medium shadow-sm' : 'text-neutral-600'"
                      @click="setRetentionMode('percent')">%</button>
                    <button type="button" role="tab" :aria-selected="retention.mode === 'amount'" data-test="retention-mode-amount"
                      class="cursor-pointer min-h-8 rounded-md px-3 text-sm transition whitespace-nowrap"
                      :class="retention.mode === 'amount' ? 'bg-surface text-primary-700 font-medium shadow-sm' : 'text-neutral-600'"
                      @click="setRetentionMode('amount')">{{ form.currency }}</button>
                  </div>
                  <div class="relative w-32">
                    <input v-if="retention.mode === 'percent'" v-model.number="retention.percent" type="number" min="0" max="100" step="0.01"
                      :aria-label="t('invoice.retention.percent')" data-test="retention-percent"
                      class="w-full h-9 pl-2 pr-7 border border-neutral-300 rounded text-right font-mono text-sm" />
                    <input v-else v-model.number="retention.amount" type="number" min="0" step="0.01"
                      :aria-label="t('invoice.retention.amount')" data-test="retention-amount"
                      class="w-full h-9 pl-2 pr-10 border border-neutral-300 rounded text-right font-mono text-sm" />
                    <span class="absolute right-2 top-1/2 -translate-y-1/2 text-neutral-400 text-sm pointer-events-none">{{ retention.mode === 'percent' ? '%' : form.currency }}</span>
                  </div>
                  <span v-if="retention.mode === 'percent'" class="text-sm font-mono text-neutral-700" data-test="retention-preview">
                    {{ formatMoney(retentionPreview, form.currency) }}
                  </span>
                </div>
                <p v-if="retentionFieldError('retention_percent') || retentionFieldError('retention_amount')" class="text-xs text-danger-600" data-test="retention-amount-error">
                  {{ retentionFieldError('retention_percent') || retentionFieldError('retention_amount') }}
                </p>
                <div>
                  <label :for="`${pageId}-retention-due`" class="block text-xs text-neutral-500 mb-1">{{ t('invoice.retention.due_date') }}</label>
                  <DateInput :id="`${pageId}-retention-due`" v-model="retention.due_date" data-test="retention-due-date"
                    class="w-full h-9 px-3 border border-neutral-300 rounded-md" />
                  <p v-if="retentionFieldError('retention_due_date')" class="text-xs text-danger-600 mt-1">{{ retentionFieldError('retention_due_date') }}</p>
                  <p v-else-if="!retention.due_date" class="text-xs text-neutral-500 mt-1">{{ t('invoice.retention.until_completion') }}</p>
                </div>
                <div>
                  <input v-model="retention.note" type="text" :maxlength="RETENTION_NOTE_MAX" data-test="retention-note"
                    :placeholder="t('invoice.retention.note_placeholder')" :aria-label="t('invoice.retention.note')"
                    class="w-full h-9 px-3 border border-neutral-300 rounded-md bg-surface text-sm" />
                  <p v-if="retentionFieldError('retention_note')" class="text-xs text-danger-600 mt-1">{{ retentionFieldError('retention_note') }}</p>
                </div>
                <div class="flex justify-between text-sm font-semibold" data-test="retention-amount-now">
                  <span>{{ t('invoice.retention.amount_now') }}</span>
                  <span class="font-mono">{{ formatMoney(retentionAmountNow, form.currency) }}</span>
                </div>
              </div>
            </div>
            </div>
          </div>
        </div>

        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500" :class="compactDensity ? 'mb-2' : 'mb-3'">
            {{ t(compactDensity ? 'invoice.dates_and_payment_section' : 'invoice.dates_section') }}
          </h3>
          <div data-density-flow class="flex flex-col gap-3">
            <!-- Telefon: data dokladu jdou první, čísla a reference až za nimi a sbalené,
                 dokud nic neobsahují (číslo i VS se jinak doplní samy). -->
            <div data-density-flow class="flex flex-col gap-3 max-md:order-last">
            <button v-if="isPhone && !hasRefs" type="button"
              class="flex min-h-11 w-full cursor-pointer items-center gap-2 rounded-md border border-neutral-300 px-3 py-2 text-left text-sm text-neutral-700"
              :aria-expanded="showRefs" data-test="refs-toggle"
              @click="refsOpen = !refsOpen">
              <span class="flex-1 font-medium">{{ t('invoice.refs_section') }}</span>
              <span class="truncate font-mono text-xs text-neutral-500">{{ varsymbolAutoPreview }}</span>
              <svg class="h-4 w-4 shrink-0 text-neutral-400 transition-transform" :class="showRefs ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
              </svg>
            </button>
            <div v-show="showRefs" data-density-flow class="flex flex-col gap-3">
            <!-- Ruční override čísla faktury — jen u draftu; prázdné = vygeneruje se při Vystavení.
                 Placeholder ukazuje, jaké číslo dostane fakturu při Issue (z preview API).
                 Když není žádný template (ani per-supplier ani v cfg), ukáže warning. -->
            <NumberSeriesSelect v-if="editedStatus === 'draft' && !form.varsymbol.trim()"
              :scope="{ module: 'invoices', type: numberSeriesType }" :apply-user-default="!form.is_simplified"
              v-model="numberSeriesId" />
            <div v-if="editedStatus === 'draft'" data-density-field>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t(varsymbolLabelKey) }}</label>
              <input v-model="form.varsymbol" type="text" maxlength="20"
                :placeholder="varsymbolAutoPreview || t('invoice.varsymbol_placeholder')"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono" />
              <p v-if="!form.varsymbol && !varsymbolAutoHasTemplate" class="text-xs text-warning-600 mt-1">
                {{ t('invoice.varsymbol_no_template') }}
              </p>
              <p v-else-if="form.varsymbol.trim()" class="text-xs text-warning-600 mt-1">
                {{ t('invoice.varsymbol_manual_warning') }}
              </p>
              <DocumentFieldHint v-else class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t('invoice.varsymbol_hint') }}</DocumentFieldHint>
            </div>
            <div v-else-if="editedVarsymbol" class="rounded-md bg-neutral-50 border border-neutral-200 p-3 text-sm">
              <span class="text-neutral-500">{{ t(varsymbolLabelKey) }}:</span>
              <code class="ml-2 font-mono font-semibold">{{ editedVarsymbol }}</code>
            </div>
            <!-- Platební VS (#249) — prázdné = odvodí se z čísla dokladu; nemusí být unikátní. -->
            <div data-density-field>
              <label :for="`${pageId}-payment-vs`" class="block text-sm font-medium text-neutral-700 mb-1">
                {{ t(compactDensity ? 'invoice.payment_variable_symbol_short' : 'invoice.payment_variable_symbol') }}
              </label>
              <input :id="`${pageId}-payment-vs`" v-model="form.payment_variable_symbol" type="text" inputmode="numeric" maxlength="10"
                :placeholder="derivedPaymentVs || t('invoice.payment_variable_symbol_placeholder')"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono" />
              <p v-if="paymentVsInvalid" class="text-xs text-danger-600 mt-1">{{ t('invoice.payment_variable_symbol_invalid') }}</p>
              <DocumentFieldHint v-else class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t('invoice.payment_variable_symbol_hint') }}</DocumentFieldHint>
              <p v-if="advancePairingSymbol" class="text-xs text-neutral-600 mt-1" data-test="advance-pairing-symbol"
                :title="t('invoice.advance_pairing_symbol_hint')">
                {{ t('invoice.advance_pairing_symbol') }}: <code class="font-mono">{{ advancePairingSymbol }}</code>
              </p>
            </div>
            <div data-density-field>
              <label :for="`${pageId}-order-reference`" class="block text-sm font-medium text-neutral-700 mb-1">
                {{ t(compactDensity ? 'invoice.supplier_order_number_short' : 'invoice.supplier_order_number') }}
              </label>
              <input :id="`${pageId}-order-reference`" v-model="form.supplier_order_number" type="text" maxlength="80"
                :placeholder="t('invoice.supplier_order_number_placeholder')"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono" />
              <DocumentFieldHint class="max-md:hidden text-xs text-neutral-500 mt-1">{{ t('invoice.supplier_order_number_hint') }}</DocumentFieldHint>
            </div>
            </div>
            </div>
            <div data-invoice-compact-dates class="grid grid-cols-1 gap-3 max-md:grid-cols-2">
            <div data-density-field data-invoice-compact-date>
              <label :for="`${pageId}-issue-date`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t(compactDensity ? 'common.document_dates.issue' : 'invoice.issue_date') }} *</label>
              <DateInput data-density-control :input-id="`${pageId}-issue-date`" v-model="form.issue_date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
            </div>
            <div v-if="isInstalmentCalendar" data-invoice-compact-date-note class="max-md:col-span-2 rounded-md bg-accent-50 border border-accent-100 p-3 text-sm text-accent-600">
              {{ isRentCalendar ? t('invoice.calendar_tax_date_rent') : t('invoice.calendar_tax_date_advance') }}
            </div>
            <div v-else-if="form.invoice_type !== 'proforma'" data-density-field data-invoice-compact-date>
              <label :for="`${pageId}-tax-date`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t(compactDensity ? 'common.document_dates.tax' : 'invoice.tax_date') }} *</label>
              <DateInput data-density-control :input-id="`${pageId}-tax-date`" v-model="form.tax_date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
            </div>
            <div v-else data-invoice-compact-date-note class="max-md:col-span-2 rounded-md bg-accent-50 border border-accent-100 p-3 text-sm text-accent-600">
              {{ t('invoice.proforma_no_tax_point') }}
            </div>
            <div data-density-field data-invoice-compact-date>
              <label :for="`${pageId}-due-date`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t(compactDensity ? 'common.document_dates.due' : 'invoice.due_date') }} *</label>
              <DateInput data-density-control :input-id="`${pageId}-due-date`" v-model="form.due_date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
            </div>
            </div>
            <div v-if="form.invoice_type !== 'credit_note' && remindersAvailable">
              <label class="flex items-center gap-2 text-sm text-neutral-700">
                <input v-model="form.auto_send_reminders" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                <span>{{ t('invoice.auto_send_reminders') }}</span>
              </label>
              <p class="max-md:hidden text-xs text-neutral-500 mt-1 ml-6">{{ t('invoice.auto_send_reminders_hint') }}</p>
            </div>
            <div v-if="form.currency !== 'CZK' && (form.is_simplified || (form.exchange_rate !== null && form.exchange_rate > 0))">
              <label class="block text-sm font-medium text-neutral-700 mb-1">
                {{ t('invoice.exchange_rate_label', { currency: form.currency }) }}
              </label>
              <input v-model.number="form.exchange_rate" type="number" step="any" min="0"
                class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono"
                @keydown.up.prevent @keydown.down.prevent
                @wheel="($event.target as HTMLInputElement).blur()" />
              <p class="max-md:hidden text-xs text-neutral-500 mt-1">
                {{ t('invoice.exchange_rate_hint') }}
              </p>
            </div>
            <div v-show="compactDensity" data-density-flow data-test="invoice-payment-settings"
              class="flex flex-col gap-3 border-t border-neutral-200 pt-2">
              <div ref="compactPaymentMethod" class="contents"></div>
              <div ref="compactRounding" class="contents"></div>
            </div>
          </div>
        </div>
      </div>

      <!-- Položky -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm">
        <div class="px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.items') }}</h3>
          <div class="flex flex-wrap items-center justify-end gap-2">
            <button v-if="accountingViewAllowed && accountingViewAvailable" type="button"
              :class="[btnOutline(accountingView ? 'primary' : 'neutral'), 'h-8! max-md:h-11!', accountingView ? 'bg-primary-50' : '']"
              :title="t('accounting_view.hint')" :aria-pressed="accountingView" data-test="accounting-view-toggle"
              @click="toggleAccountingView">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.book" /></svg>
              {{ accountingView ? t('accounting_view.hide') : t('accounting_view.show') }}
            </button>
            <label v-if="assetSaleAvailable" class="inline-flex items-center gap-1.5 text-sm text-neutral-700 mr-1"
              :title="t('invoice.asset_sale.hint')">
              <input v-model="assetSaleMode" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              <span>{{ t('invoice.asset_sale.toggle') }}</span>
            </label>
            <template v-if="hasPriceList">
              <div class="w-80 max-w-full">
                <SearchableSelect
                  v-model="selectedPriceListItemId"
                  :options="priceListOptions"
                  :placeholder="t('invoice.price_list_select')"
                  :no-results-label="t('price_list.empty')"
                />
              </div>
              <button type="button" class="cursor-pointer inline-flex items-center justify-center h-8 px-3 border border-neutral-300 bg-surface hover:bg-neutral-50 disabled:opacity-50 disabled:cursor-not-allowed text-sm font-medium rounded-md" :disabled="!selectedPriceListItemId || resolvingPriceListItem" @click="addPriceListItem">
                {{ resolvingPriceListItem ? t('common.loading') : t('invoice.price_list_add') }}
              </button>
            </template>
            <button type="button" @click="addTextItem" data-test="invoice-add-text-row" :title="t('invoice.text_row_hint')"
              class="cursor-pointer inline-flex items-center justify-center h-8 max-md:h-11 px-3 border border-neutral-300 bg-surface hover:bg-neutral-50 text-neutral-700 text-sm font-medium rounded-md whitespace-nowrap">
              {{ t('invoice.add_text_row') }}
            </button>
            <button type="button" @click="addItem" data-test="invoice-add-item" class="px-3 h-8 max-md:h-11 max-md:w-full text-sm bg-primary-600 hover:bg-primary-700 text-white rounded-md">
              {{ t('invoice.add_item') }}
            </button>
          </div>
        </div>
        <div v-if="requiresPositiveAmountToPay" class="px-5 py-3 border-b border-neutral-100 text-xs text-neutral-500">
          {{ t(negativeItemHint) }}
          <template v-if="showLineDiscountInput">{{ t('invoice.line_discount.table_hint') }}</template>
        </div>
        <div v-if="recyclingFeeMissing.length > 0" data-test="recycling-fee-missing"
          class="px-5 py-2.5 border-b border-neutral-100 flex flex-wrap items-center gap-2 text-xs text-neutral-600">
          <span>{{ t('invoice.recycling_fee.missing', { count: recyclingFeeMissing.length }) }}</span>
          <button type="button" @click="recyclingFees.addMissing()" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14M5 12h14" /></svg>
            {{ t('invoice.recycling_fee.add_missing') }}
          </button>
        </div>
        <div v-if="wrBillingPending && wrBillingPendingPreview" class="m-4 rounded-md border border-success-500/40 bg-success-50/30 p-3 space-y-3" data-test="pending-billing-items">
          <p role="status" class="text-sm font-medium text-success-700">{{ t('work_report_billing.pending', { count: wrBillingPendingPreview.items.length }) }}</p>
          <BillingRecap :preview="wrBillingPendingPreview" :currency="form.currency" :prices-include-vat="form.prices_include_vat" />
        </div>
        <!-- Desktop: tabulka -->
        <div class="hidden md:block overflow-x-auto">
        <table class="invoice-items-table w-full table-fixed text-sm table-sticky-first"
          :class="{ 'invoice-items-table-vat': supplierIsVatPayer, 'invoice-items-table-discount': showLineDiscountInput, 'invoice-items-table-oss': showOssItemControls }">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-2 py-2 w-9"></th>
              <th class="px-2 py-2 text-left font-medium" data-test="item-description-header">{{ t('invoice.items_table.description') }}</th>
              <th class="px-2 py-2 text-right font-medium w-22">{{ t('invoice.items_table.qty') }}</th>
              <th class="px-2 py-2 text-left font-medium w-22">{{ t('invoice.items_table.unit') }}</th>
              <th class="px-2 py-2 text-right font-medium w-32">{{ unitPriceHeaderLabel }}</th>
              <th v-if="showLineDiscountInput" class="px-2 py-2 text-right font-medium w-(--invoice-item-discount-width)">{{ t('invoice.line_discount.column') }}</th>
              <th v-if="supplierIsVatPayer" class="px-2 py-2 text-center font-medium w-(--invoice-item-vat-width)">{{ t('invoice.totals.vat') }}</th>
              <th class="px-2 py-2 text-right font-medium w-34">{{ supplierIsVatPayer ? t('invoice.items_table.total_incl_vat') : nonPayerTotalLabel }}</th>
              <th class="sticky right-0 bg-neutral-50 px-2 py-2 w-(--invoice-item-actions-width)"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-200">
            <template v-for="(item, i) in form.items" :key="i">
            <!-- Textový řádek: jen text přes celou šířku, bez množství, ceny a sazby. -->
            <tr v-if="isTextItem(item)" class="bg-neutral-50/60" data-test="invoice-text-row">
              <td class="px-2 py-2 text-center text-xs text-neutral-400">
                <button type="button" @click="moveUp(i)" :disabled="i === 0" class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▲</button>
                <button type="button" @click="moveDown(i)" :disabled="i === form.items.length - 1" class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▼</button>
              </td>
              <td :colspan="(supplierIsVatPayer ? 6 : 5) + itemExtraCols" class="px-2 py-2">
                <textarea v-model="item.description" rows="2" data-row-input="inv-text"
                  :placeholder="t('invoice.text_row_placeholder')" :title="t('invoice.text_row_hint')" :aria-label="t('invoice.text_row')"
                  class="block w-full min-h-9 max-h-40 px-2 py-1.5 border border-neutral-300 rounded text-sm font-medium bg-surface resize-y [field-sizing:content]" />
              </td>
              <td class="sticky right-0 bg-[color-mix(in_srgb,var(--color-neutral-50)_60%,var(--color-surface))] px-2 py-2 border-l border-neutral-200">
                <div class="flex items-center justify-end gap-2">
                  <button type="button" @click="removeItem(i)" :title="t('common.delete')" :aria-label="t('common.delete')"
                    :class="btnIconSm('danger')" data-test="item-remove">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                  </button>
                </div>
              </td>
            </tr>
            <tr v-else class="align-top" :class="[itemHasBothNegative(item) ? 'bg-danger-50' : '', accountingView ? 'border-b-0!' : '']">
              <td class="px-2 py-2 text-center text-xs text-neutral-400">
                <button type="button" @click="moveUp(i)" :disabled="i === 0" class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▲</button>
                <button type="button" @click="moveDown(i)" :disabled="i === form.items.length - 1" class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▼</button>
              </td>
              <td class="px-2 py-2">
                <div class="flex items-start gap-1">
                <StockDescriptionField
                  class="min-w-0 flex-1"
                  v-model:description="item.description"
                  :stock-item-id="item.stock_item_id ?? null"
                  :stock-enabled="stockEnabled"
                  :options="stockRowOptions[i] ?? []"
                  :loading="stockRowLoading[i]"
                  :selected-option="stockSelectedFor(item)"
                  :availability-text="rowAvailabilityText(item)"
                  :availability-insufficient="rowAvailabilityInsufficient(item)"
                  :placeholder="t('invoice.items_table.description')"
                  multiline
                  :rows="2"
                  auto-grow
                  row-input-marker="inv-item"
                  :no-results-label="t('common.no_results')"
                  :keep-free-text-label="t('common.keep_free_text')"
                  :unlink-label="t('common.unlink_stock')"
                  :text-suggest="descriptionSuggest.enabled.value"
                  :text-suggestions="descriptionSuggest.suggestions[i] ?? []"
                  :text-suggestions-label="t('invoice.description_suggestions')"
                  @search="(q: string) => onStockSearch(i, q)"
                  @suggest="(q: string) => descriptionSuggest.suggest(i, q)"
                  @select="(v: number | null) => onStockSelect(i, v)"
                  @open-item="openedStockItems.add(item.stock_item_id!)"
                />
                <ItemDimensionsToggle v-if="docDims.enabled.value" class="mt-1"
                  :open="docDims.isItemOpen(item)" :filled="docDims.itemHasDims(item)" :disabled="!docDims.canEdit.value"
                  @toggle="docDims.toggleItem(item)" />
                </div>
                <label v-if="stockEnabled && item.stock_item_id && !rowIsService(item) && stockWarehouses.length > 0"
                  class="mt-1.5 flex items-center gap-2 text-xs text-neutral-500">
                  <span class="whitespace-nowrap">{{ t('stock.receipt.field_warehouse') }}</span>
                  <select v-model.number="item.warehouse_id" @change="onRowWarehouseChange(item)"
                    class="h-8 min-w-0 max-w-56 rounded-md border border-neutral-300 bg-surface px-2 text-xs text-neutral-700">
                    <option v-for="warehouse in stockWarehouses" :key="warehouse.id" :value="warehouse.id">
                      {{ warehouse.name }}
                    </option>
                  </select>
                </label>
                <InvoiceTrackingPicker v-if="rowTrackingMode(item) !== 'none'"
                  :mode="rowTrackingMode(item) as 'lot' | 'serial'"
                  :kind="rowIsReturn(item) ? 'return' : 'sale'"
                  :choices="rowTrackingChoices(item, i)"
                  :model-value="item.tracking_allocations ?? []"
                  :required-base="rowBaseQuantity(item)"
                  :base-unit="rowBaseUnit(item)"
                  :loading="trackingLoading[trackingDataKey(item)]"
                  :error="trackingFailed[trackingDataKey(item)]"
                  :readonly="isEdit && editedStatus !== 'draft'"
                  :allow-free-text="rowTrackingFreeText(item)"
                  :required-on-issue="form.invoice_type === 'invoice' || form.invoice_type === 'credit_note'"
                  @retry="ensureRowTracking(item, true)"
                  @update:model-value="(v) => onTrackingChange(item, v)" />
                <button v-if="!accountingView && hasAccrual(item)" type="button" data-test="item-accrual-badge" :disabled="!accountingViewAllowed"
                  :title="accrualFlagTitle(item)" @click="toggleAccountingView"
                  class="mt-1 inline-flex items-center px-1.5 py-0.5 rounded text-xs bg-primary-50 text-primary-700 border border-primary-200 whitespace-nowrap">{{ t('accrual_period.flag') }}</button>
                <div v-if="isFeeRow(item)" data-test="recycling-fee-row" class="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                  <span class="px-1.5 py-0.5 rounded-full border border-success-500/40 bg-success-50 text-success-700 whitespace-nowrap"
                    :title="t('invoice.recycling_fee.badge_hint')">{{ t('invoice.recycling_fee.badge') }}</span>
                  <span v-if="recyclingFeeRateText(item)" class="font-mono text-neutral-500">{{ recyclingFeeRateText(item) }}</span>
                </div>
                <div v-if="stockRowBaseQtyText(item) || stockRowPriceBadge(item)" data-test="stock-row-meta"
                  class="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                  <span v-if="stockRowBaseQtyText(item)" class="font-mono text-neutral-500 whitespace-nowrap">{{ stockRowBaseQtyText(item) }}</span>
                  <span v-if="stockRowPriceBadge(item)" :title="t('invoice.stock_pricing.source_hint')"
                    class="px-1.5 py-0.5 rounded-full border whitespace-nowrap" :class="stockRowPriceBadge(item)!.cls">{{ stockRowPriceBadge(item)!.label }}</span>
                </div>
              </td>
              <td class="px-2 py-2">
                <DurationInput v-if="isTimeItem(item)" v-model="item.quantity" v-model:duration-minutes="item.duration_minutes" :allow-negative="true"
                  data-row-qty="inv-item" @keydown.enter="onItemEnter($event, i)" />
                <input v-else v-model="item.quantity" v-math="quantityMathDecimals(item.unit)" type="text" inputmode="decimal" enterkeyhint="next"
                  data-row-qty="inv-item" :aria-label="t('invoice.items_table.qty')" @keydown.enter="onItemEnter($event, i)"
                  :class="['w-full h-9 px-2 border rounded text-right font-mono text-sm', itemHasBothNegative(item) || itemQtyTooPrecise(item) ? 'border-danger-400' : 'border-neutral-300']" />
                <ConvertToTextItem v-if="canConvertToTextItem(item)" @convert="convertToTextItem(i)" />
                <p v-if="itemQtyTooPrecise(item)" data-test="qty-decimals-warning" class="mt-1 text-xs text-danger-600">
                  {{ t('invoice.quantity_decimals_warning', { unit: item.unit, n: unitDecimalsFor(item.unit) }) }}
                </p>
              </td>
              <td class="px-2 py-2">
                <select v-if="rowUnitChoices(item)" :value="item.unit" @change="onStockUnitSelect(item, ($event.target as HTMLSelectElement).value)"
                  class="w-full h-9 px-1 border border-neutral-300 rounded text-sm bg-surface">
                  <option v-for="code in rowUnitChoices(item) ?? []" :key="code" :value="code">{{ unitLabel(code) }}</option>
                </select>
                <select v-else v-model="item.unit" @change="onItemUnitChange(item)" class="w-full h-9 px-1 border border-neutral-300 rounded text-sm bg-surface">
                  <option v-for="u in units" :key="u.id" :value="u.code">{{ unitLabel(u.code) }}</option>
                  <option v-if="item.unit && !units.some(u => u.code === item.unit)" :value="item.unit">{{ unitLabel(item.unit) }}</option>
                </select>
              </td>
              <td class="px-2 py-2">
                <input v-model="item.unit_price_without_vat" v-math="6" type="text" inputmode="decimal" data-test="item-unit-price" @input="markStockPriceManual(item)" @keydown.enter="onItemEnter($event, i)"
                  :class="['w-full h-9 px-2 border rounded text-right font-mono text-sm', itemHasBothNegative(item) ? 'border-danger-400' : 'border-neutral-300']" />
                <p v-if="stockPriceFxKey(item)" data-test="stock-price-fx" class="mt-1 text-xs text-warning-600 text-right">
                  {{ t(stockPriceFxKey(item)!, { currency: form.currency }) }}
                </p>
                <p v-else-if="item.manual_price && !Number(item.unit_price_without_vat)" data-test="manual-price" class="mt-1 text-xs font-medium text-warning-600 text-right">{{ t('invoice.manual_price') }}</p>
                <p v-if="lineDiscountHint(item)" data-test="line-discount-hint" :title="t('invoice.line_discount.title')"
                  class="mt-1 text-xs text-neutral-500 text-right">{{ lineDiscountHint(item) }}</p>
              </td>
              <td v-if="showLineDiscountInput" class="px-2 py-2">
                <input :value="lineDiscountFieldValue(item)" @input="onLineDiscountInput(item, $event)" @change="onLineDiscountChange(item, $event)"
                  @blur="onLineDiscountBlur(item)" @keydown.enter="onItemEnter($event, i)" :disabled="!canDiscountUnitPrice(item.unit_price_without_vat)" type="text" inputmode="decimal"
                  placeholder="0" data-test="line-discount-input" :aria-label="t('invoice.line_discount.column')" :title="t('invoice.line_discount.input_hint')"
                  class="w-full h-9 px-2 border border-neutral-300 rounded text-right font-mono text-sm disabled:opacity-50" />
              </td>
              <td v-if="supplierIsVatPayer" class="px-2 py-2">
                <select v-model.number="item.vat_rate_id" class="w-full h-9 px-1 border border-neutral-300 rounded text-sm bg-surface">
                  <option v-for="r in vatRatesForItem(item)" :key="r.id" :value="r.id">{{ vatRateLabel(r) }}</option>
                </select>
              </td>
              <td class="px-2 py-2">
                <input :value="itemTotal(item)" @change="setItemGross(item, ($event.target as HTMLInputElement).value)" @keydown.enter="onItemEnter($event, i)"
                  type="text" inputmode="decimal" :title="t('invoice.items_table.gross_edit_hint')"
                  class="w-full h-9 px-2 border border-neutral-300 rounded text-right font-mono text-sm" />
              </td>
              <td class="sticky right-0 px-2 py-2 border-l border-neutral-200" :class="itemHasBothNegative(item) ? 'bg-danger-50' : 'bg-surface'" data-test="item-actions-cell">
                <div class="flex items-center justify-end gap-2">
                  <label v-if="ossAvailable || item.oss_applicable"
                    class="inline-flex shrink-0 items-center gap-1 text-xs text-neutral-600" :title="t('invoice.oss.enabled')">
                    <input v-model="item.oss_applicable" type="checkbox" class="rounded border-neutral-300 text-primary-600"
                      @change="onOssApplicableChange(item)" />
                    <span>{{ t('invoice.oss.enabled') }}</span>
                  </label>
                  <button v-if="itemDetailsAvailable(item)" type="button" data-test="item-details-toggle"
                    :title="itemDetailsOpen.has(item) ? t('invoice.item_details.close') : t('invoice.item_details.open')"
                    :aria-label="itemDetailsOpen.has(item) ? t('invoice.item_details.close') : t('invoice.item_details.open')"
                    :aria-expanded="itemDetailsOpen.has(item)"
                    class="shrink-0 w-7 h-7 inline-flex items-center justify-center rounded border"
                    :class="itemDetailsFilled(item)
                      ? 'border-primary-300 bg-primary-50 text-primary-700'
                      : itemDetailsOpen.has(item) ? 'border-neutral-300 bg-neutral-100 text-neutral-700' : 'border-transparent text-neutral-400 hover:text-neutral-700 hover:border-neutral-300'"
                    @click="toggleItemDetails(item)">
                    <svg class="w-4 h-4 transition-transform" :class="itemDetailsOpen.has(item) ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
                  </button>
                  <button type="button" @click="removeItem(i)" :title="t('common.delete')" :aria-label="t('common.delete')"
                    :class="btnIconSm('danger')" data-test="item-remove">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                  </button>
                </div>
              </td>
            </tr>
            <!-- Podřádek položky: v účetním pohledu účet výnosu, předkontace, členění DPH a časové
                 rozlišení v jedné lince zarovnané doprava (zalomí se jen při nedostatku místa),
                 mimo něj rozbalené podrobnosti položky. -->
            <tr v-if="(accountingView && !isTextItem(item)) || itemDetailsRowShown(item)"
              :data-test="accountingView ? 'invoice-item-accounting-row' : undefined"
              :class="['border-t-0!', itemHasBothNegative(item) ? 'bg-danger-50' : '']">
              <td></td>
              <td :colspan="(supplierIsVatPayer ? 7 : 6) + itemExtraCols" class="px-3 pb-2">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-neutral-500" :class="accountingView ? 'justify-end' : ''">
                  <label v-if="accountingView && accountColumn" class="flex min-w-0 items-center gap-1.5" :title="t('invoice.item_account.hint')"
                    data-test="item-account-column">
                    <span class="shrink-0">{{ t('invoice.items_table.account') }}</span>
                    <ChartAccountSelect v-if="itemAccountEditable(item)" v-model="item.revenue_account_code" :accounts="resultAccounts.issuedItemAccounts.value"
                      :aria-label="t('invoice.item_account.label')" class="w-72 max-w-full"
                      compact :placeholder="itemAccountPlaceholder(item)" />
                    <span v-else class="text-neutral-400">—</span>
                  </label>
                  <div v-if="itemDetailsRowShown(item)" class="contents" data-test="invoice-item-details-row">
                    <label v-if="itemAccountEditable(item) && !accountColumn" :title="t('invoice.item_account.hint')"
                      class="flex items-center gap-2" data-test="invoice-item-account">
                      <span class="whitespace-nowrap">{{ t('invoice.item_account.label') }}</span>
                      <ChartAccountSelect v-model="item.revenue_account_code" :accounts="resultAccounts.issuedItemAccounts.value"
                        class="w-56 max-w-full" compact :placeholder="itemAccountPlaceholder(item)" />
                    </label>
                    <ItemPostingFields v-if="editorPostable && itemAccountEditable(item)" direction="sale" dense
                      v-model:rule-key="item.posting_rule_key" v-model:counter-account="item.counter_account_code"
                      :rules="editorPosting.rules.value" :accounts="editorPosting.accounts.value"
                      :default-counter="defaultCounterAccount" :default-counter-source="defaultCounterSource"
                      @rule-applied="(r: PostingRule) => applyItemRule(item, r)" />
                    <label v-if="itemVatEditable(item)" :title="t('invoice.item_details.vat_classification_hint')"
                      class="flex items-center gap-2">
                      <span class="whitespace-nowrap">{{ t('invoice.item_details.vat_classification') }}</span>
                      <VatClassificationSelect :model-value="itemVatCode(item)" data-test="invoice-item-vat-classification"
                        class="w-40 max-w-full" input-class="!h-8" @update:model-value="setItemVatCode(item, $event ?? '')"
                        :classifications="vatClassifications"
                        :placeholder="t('invoice.item_details.vat_classification_auto')" />
                    </label>
                  </div>
                  <ItemAccrualFields v-if="accountingView" inline :description="item.description"
                    v-model:from="item.accrual_from" v-model:to="item.accrual_to" />
                </div>
              </td>
            </tr>
            <tr v-if="assetSaleMode && assetSaleAvailable && !isTextItem(item)" :class="['border-t-0!', itemHasBothNegative(item) ? 'bg-danger-50' : '']">
              <td></td>
              <td :colspan="(supplierIsVatPayer ? 7 : 6) + itemExtraCols" class="px-3 pb-2">
                <div class="flex items-center gap-2">
                  <span class="shrink-0 text-xs text-neutral-500">{{ t('invoice.asset_sale.card') }}</span>
                  <div class="w-96 max-w-full">
                    <SearchableSelect
                      :model-value="assetKeyOf(item)"
                      :options="assetRowOptions[i] ?? []"
                      :selected-option="assetSelectedFor(item)"
                      :loading="assetRowLoading[i]"
                      remote
                      teleport
                      :placeholder="t('invoice.asset_sale.search_placeholder')"
                      :no-results-label="t('common.no_results')"
                      @search="(q: string) => onAssetSearch(i, q)"
                      @update:modelValue="(v: string | null) => onAssetSelect(i, v)"
                    />
                  </div>
                  <span v-if="doubleEntry && assetKeyOf(item)" class="text-xs text-neutral-400">
                    {{ item.asset_id ? t('invoice.asset_sale.posts_641') : t('invoice.asset_sale.posts_642') }}
                  </span>
                </div>
              </td>
            </tr>
            <tr v-if="docDims.enabled.value && !isTextItem(item) && docDims.isItemOpen(item)" :class="['border-t-0!', itemHasBothNegative(item) ? 'bg-danger-50' : '']">
              <td></td>
              <td :colspan="(supplierIsVatPayer ? 7 : 6) + itemExtraCols" class="px-3 pb-2">
                <div class="flex items-center gap-2">
                  <span class="shrink-0 text-xs text-neutral-500">{{ t('dimensions.items_title') }}</span>
                  <DimensionFields class="flex-1 flex-nowrap!" compact teleport
                    :model-value="docDims.itemDimsOf(item)" :disabled="!docDims.canEdit.value"
                    data-test="invoice-item-dimensions"
                    @update:model-value="docDims.setItemDims(item, $event)" />
                </div>
              </td>
            </tr>
            <tr v-if="item.oss_applicable && !isTextItem(item)" :class="['border-t-0!', itemHasBothNegative(item) ? 'bg-danger-50' : '']">
              <td></td>
              <td :colspan="(supplierIsVatPayer ? 7 : 6) + itemExtraCols" class="px-3 pb-2">
                <div class="flex flex-nowrap items-center gap-1.5 overflow-x-auto text-xs">
                  <!-- teleport: nabídka by se v `overflow-x-auto` řádku ořízla (stejný důvod jako u prodeje majetku výše) -->
                  <div class="w-44 shrink-0" :title="t('invoice.oss.country')">
                    <CountrySelect
                      :model-value="item.oss_consumer_country ?? ''"
                      eu-only
                      teleport
                      input-class="h-7! text-xs! pl-2!"
                      @update:model-value="(v: string) => item.oss_consumer_country = v || null"
                    />
                  </div>
                  <select v-model="item.oss_rate_type"
                    :title="item.oss_rate_type ? t('invoice.oss.rate_type') : t('invoice.oss.rate_type_missing_hint')"
                    :class="['h-7 shrink-0 px-1 border rounded text-xs bg-surface',
                             item.oss_rate_type ? 'border-neutral-300' : 'border-warning-500 text-warning-700']">
                    <option :value="null">{{ t('invoice.oss.rate_unknown') }}</option>
                    <option value="standard">{{ t('invoice.oss.rate_standard') }}</option>
                    <option value="reduced">{{ t('invoice.oss.rate_reduced') }}</option>
                    <option value="second_reduced">{{ t('invoice.oss.rate_second_reduced') }}</option>
                    <option value="super_reduced">{{ t('invoice.oss.rate_super_reduced') }}</option>
                    <option value="parking">{{ t('invoice.oss.rate_parking') }}</option>
                  </select>
                  <!-- Prázdný typ sazby není kosmetika: řádek se do OSS podání nedostane.
                       Proto vedle pole i důvod, ne jen prázdný select. -->
                  <span v-if="!item.oss_rate_type" :title="t('invoice.oss.rate_type_missing_hint')"
                    class="shrink-0 px-1.5 py-0.5 rounded border bg-warning-50 text-warning-700 border-warning-500/40 whitespace-nowrap">
                    {{ t('invoice.oss.rate_type_missing') }}
                  </span>
                  <select v-model="item.oss_supply_type" :title="t('invoice.oss.supply_type')"
                    class="h-7 shrink-0 px-1 border border-neutral-300 rounded text-xs bg-surface">
                    <option value="goods">{{ t('invoice.oss.goods') }}</option>
                    <option value="services">{{ t('invoice.oss.services') }}</option>
                  </select>
                  <select v-model="item.oss_original_period" :title="t('invoice.oss.original_period')"
                    class="h-7 shrink-0 px-1 border border-neutral-300 rounded text-xs bg-surface">
                    <option :value="null">{{ t('invoice.oss.current_period') }}</option>
                    <option v-if="item.oss_original_period && !ossOriginalPeriodOptions.some(o => o.value === item.oss_original_period)"
                      :value="item.oss_original_period">{{ item.oss_original_period }}</option>
                    <option v-for="period in ossOriginalPeriodOptions" :key="period.value" :value="period.value">{{ period.label }}</option>
                  </select>
                  <!-- Příznak je per položka. V seznamu svítí jen na úrovni dokladu, takže bez
                       tohohle odznaku se uživatel v editoru nedozví, KTERÝ řádek posoudit. -->
                  <span v-if="item.oss_needs_manual_review" :title="t('invoice.oss.needs_review_hint')"
                    class="shrink-0 inline-flex items-center gap-1 px-1.5 py-0.5 rounded border bg-warning-50 text-warning-700 border-warning-500/40 whitespace-nowrap">
                    {{ t('invoice.oss.needs_review') }}
                    <button type="button" @click="item.oss_needs_manual_review = false"
                      :title="t('invoice.oss.needs_review_clear')" :aria-label="t('invoice.oss.needs_review_clear')"
                      class="cursor-pointer leading-none text-warning-700 hover:text-warning-900">×</button>
                  </span>
                </div>
              </td>
            </tr>
            </template>
            <EmptyState v-if="form.items.length === 0" :colspan="(supplierIsVatPayer ? 8 : 7) + itemExtraCols" dense icon="doc"
              :title="t('invoice.no_items')" :cta="t('invoice.add_first')" @action="addItem" />
          </tbody>
        </table>
        </div>

        <!-- Mobile: stack karet (každé pole na vlastním řádku, čitelné inputy) -->
        <div class="md:hidden divide-y divide-neutral-200">
          <EmptyState v-if="form.items.length === 0" dense icon="doc"
            :title="t('invoice.no_items')" :cta="t('invoice.add_first')" @action="addItem" />
          <div v-for="(item, i) in form.items" :key="`m-${i}`" :class="['p-3 space-y-2', itemHasBothNegative(item) ? 'bg-danger-50' : '']">
            <div class="flex items-center justify-between text-xs text-neutral-500">
              <span class="font-mono">#{{ i + 1 }}</span>
              <div class="flex items-center gap-2">
                <ItemDimensionsToggle v-if="docDims.enabled.value && !isTextItem(item)" class="max-md:w-11 max-md:h-11"
                  :open="docDims.isItemOpen(item)" :filled="docDims.itemHasDims(item)" :disabled="!docDims.canEdit.value"
                  @toggle="docDims.toggleItem(item)" />
                <button v-if="!isTextItem(item) && itemDetailsAvailable(item)" type="button" data-test="item-details-toggle-mobile"
                  :title="itemDetailsOpen.has(item) ? t('invoice.item_details.close') : t('invoice.item_details.open')"
                  :aria-label="itemDetailsOpen.has(item) ? t('invoice.item_details.close') : t('invoice.item_details.open')"
                  :aria-expanded="itemDetailsOpen.has(item)"
                  class="cursor-pointer w-8 h-8 max-md:w-11 max-md:h-11 inline-flex items-center justify-center border rounded"
                  :class="itemDetailsFilled(item) ? 'border-primary-300 bg-primary-50 text-primary-700' : 'border-neutral-300 hover:bg-neutral-50'"
                  @click="toggleItemDetails(item)">
                  <svg class="w-4 h-4 transition-transform" :class="itemDetailsOpen.has(item) ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
                </button>
                <!-- Telefon: ▲ ▼ × v jedné nabídce „…" se spouštěčem 44 px. -->
                <div v-if="isPhone" class="[&_[aria-haspopup=menu]]:w-11 [&_[aria-haspopup=menu]]:h-11" data-test="item-row-menu-phone">
                  <RowActionsMenu :inline-count="0" :actions="itemRowMenuActions(i)" />
                </div>
                <template v-else>
                <button type="button" @click="moveUp(i)" :disabled="i === 0" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-neutral-300 rounded hover:bg-neutral-50 disabled:opacity-30 disabled:cursor-not-allowed">▲</button>
                <button type="button" @click="moveDown(i)" :disabled="i === form.items.length - 1" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-neutral-300 rounded hover:bg-neutral-50 disabled:opacity-30 disabled:cursor-not-allowed">▼</button>
                <button type="button" @click="removeItem(i)" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-danger-500/40 text-danger-500 hover:bg-danger-50 rounded text-lg leading-none">×</button>
                </template>
              </div>
            </div>
            <div v-if="isTextItem(item)" data-test="invoice-text-row-mobile">
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.text_row') }}</label>
              <textarea v-model="item.description" rows="2" data-row-input="inv-text"
                :placeholder="t('invoice.text_row_placeholder')" :title="t('invoice.text_row_hint')"
                class="block w-full min-h-11 max-h-40 px-3 py-2 border border-neutral-300 rounded text-sm font-medium bg-surface resize-y [field-sizing:content]" />
            </div>
            <template v-else>
            <div v-if="docDims.enabled.value && docDims.isItemOpen(item)">
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('dimensions.items_title') }}</label>
              <DimensionFields compact :model-value="docDims.itemDimsOf(item)" :disabled="!docDims.canEdit.value"
                @update:model-value="docDims.setItemDims(item, $event)" />
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.items_table.description') }}</label>
              <StockDescriptionField
                v-model:description="item.description"
                :stock-item-id="item.stock_item_id ?? null"
                :stock-enabled="stockEnabled"
                :options="stockRowOptions[i] ?? []"
                :loading="stockRowLoading[i]"
                :selected-option="stockSelectedFor(item)"
                :availability-text="rowAvailabilityText(item)"
                :availability-insufficient="rowAvailabilityInsufficient(item)"
                :placeholder="t('invoice.items_table.description')"
                multiline
                :rows="2"
                auto-grow
                row-input-marker="inv-item"
                :no-results-label="t('common.no_results')"
                :keep-free-text-label="t('common.keep_free_text')"
                :unlink-label="t('common.unlink_stock')"
                :text-suggest="descriptionSuggest.enabled.value"
                :text-suggestions="descriptionSuggest.suggestions[i] ?? []"
                :text-suggestions-label="t('invoice.description_suggestions')"
                @search="(q: string) => onStockSearch(i, q)"
                @suggest="(q: string) => descriptionSuggest.suggest(i, q)"
                @select="(v: number | null) => onStockSelect(i, v)"
                @open-item="openedStockItems.add(item.stock_item_id!)"
              />
              <div v-if="isFeeRow(item)" data-test="recycling-fee-row" class="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                <span class="px-1.5 py-0.5 rounded-full border border-success-500/40 bg-success-50 text-success-700 whitespace-nowrap">{{ t('invoice.recycling_fee.badge') }}</span>
                <span v-if="recyclingFeeRateText(item)" class="font-mono text-neutral-500">{{ recyclingFeeRateText(item) }}</span>
              </div>
              <label v-if="stockEnabled && item.stock_item_id && !rowIsService(item) && stockWarehouses.length > 0"
                class="mt-1.5 block text-xs font-medium text-neutral-600">
                <span class="mb-1 block">{{ t('stock.receipt.field_warehouse') }}</span>
                <select v-model.number="item.warehouse_id" @change="onRowWarehouseChange(item)"
                  class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm text-neutral-700">
                  <option v-for="warehouse in stockWarehouses" :key="warehouse.id" :value="warehouse.id">
                    {{ warehouse.name }}
                  </option>
                </select>
              </label>
              <InvoiceTrackingPicker v-if="rowTrackingMode(item) !== 'none'"
                :mode="rowTrackingMode(item) as 'lot' | 'serial'"
                :kind="rowIsReturn(item) ? 'return' : 'sale'"
                :choices="rowTrackingChoices(item, i)"
                :model-value="item.tracking_allocations ?? []"
                :required-base="rowBaseQuantity(item)"
                :base-unit="rowBaseUnit(item)"
                :loading="trackingLoading[trackingDataKey(item)]"
                :error="trackingFailed[trackingDataKey(item)]"
                :readonly="isEdit && editedStatus !== 'draft'"
                :allow-free-text="rowTrackingFreeText(item)"
                :required-on-issue="form.invoice_type === 'invoice' || form.invoice_type === 'credit_note'"
                @retry="ensureRowTracking(item, true)"
                @update:model-value="(v) => onTrackingChange(item, v)" />
              <ItemAccrualFields v-if="accountingView" stacked :description="item.description"
                v-model:from="item.accrual_from" v-model:to="item.accrual_to" />
              <button v-else-if="hasAccrual(item)" type="button" data-test="item-accrual-badge-mobile" :disabled="!accountingViewAllowed"
                :title="accrualFlagTitle(item)" @click="toggleAccountingView"
                class="mt-1 inline-flex items-center px-1.5 py-0.5 rounded text-xs bg-primary-50 text-primary-700 border border-primary-200 whitespace-nowrap">{{ t('accrual_period.flag') }}</button>
              <label v-if="itemAccountEditable(item) && itemDetailsOpen.has(item)" :title="t('invoice.item_account.hint')"
                class="mt-1.5 block text-xs font-medium text-neutral-600">
                <span class="mb-1 block">{{ t('invoice.item_account.label') }}</span>
                <ChartAccountSelect v-model="item.revenue_account_code" :accounts="resultAccounts.issuedItemAccounts.value"
                  compact :placeholder="itemAccountPlaceholder(item)" />
              </label>
              <ItemPostingFields v-if="editorPostable && itemAccountEditable(item) && itemDetailsOpen.has(item)"
                class="mt-1.5" direction="sale" stacked
                v-model:rule-key="item.posting_rule_key" v-model:counter-account="item.counter_account_code"
                :rules="editorPosting.rules.value" :accounts="editorPosting.accounts.value"
                :default-counter="defaultCounterAccount" :default-counter-source="defaultCounterSource"
                @rule-applied="(r: PostingRule) => applyItemRule(item, r)" />
              <label v-if="itemVatEditable(item) && itemDetailsOpen.has(item)" class="mt-1.5 block text-xs font-medium text-neutral-600">
                <span class="mb-1 block">{{ t('invoice.item_details.vat_classification') }}</span>
                <VatClassificationSelect :model-value="itemVatCode(item)" class="w-full"
                  @update:model-value="setItemVatCode(item, $event ?? '')" :classifications="vatClassifications"
                  :placeholder="t('invoice.item_details.vat_classification_auto')" />
                <span class="mt-1 block font-normal text-neutral-500">{{ t('invoice.item_details.vat_classification_hint') }}</span>
              </label>
              <div v-if="stockRowBaseQtyText(item) || stockRowPriceBadge(item)" class="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                <span v-if="stockRowBaseQtyText(item)" class="font-mono text-neutral-500 whitespace-nowrap">{{ stockRowBaseQtyText(item) }}</span>
                <span v-if="stockRowPriceBadge(item)" :title="t('invoice.stock_pricing.source_hint')"
                  class="px-1.5 py-0.5 rounded-full border whitespace-nowrap" :class="stockRowPriceBadge(item)!.cls">{{ stockRowPriceBadge(item)!.label }}</span>
              </div>
            </div>
            <div v-if="assetSaleMode && assetSaleAvailable">
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.asset_sale.card') }}</label>
              <SearchableSelect
                :model-value="assetKeyOf(item)"
                :options="assetRowOptions[i] ?? []"
                :selected-option="assetSelectedFor(item)"
                :loading="assetRowLoading[i]"
                remote
                :placeholder="t('invoice.asset_sale.search_placeholder')"
                :no-results-label="t('common.no_results')"
                @search="(q: string) => onAssetSearch(i, q)"
                @update:modelValue="(v: string | null) => onAssetSelect(i, v)"
              />
            </div>
            <div v-if="ossAvailable || item.oss_applicable" class="border border-neutral-200 rounded-md p-2">
              <label class="inline-flex items-center gap-2 text-sm">
                <input v-model="item.oss_applicable" type="checkbox" class="rounded border-neutral-300 text-primary-600"
                  @change="onOssApplicableChange(item)" />
                <span>{{ t('invoice.oss.enabled') }}</span>
              </label>
              <div v-if="item.oss_applicable" class="grid grid-cols-2 gap-2 mt-2">
                <div v-if="item.oss_needs_manual_review" class="col-span-2">
                  <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded border bg-warning-50 text-warning-700 border-warning-500/40 text-xs">
                    {{ t('invoice.oss.needs_review') }}
                    <button type="button" @click="item.oss_needs_manual_review = false"
                      :title="t('invoice.oss.needs_review_clear')" :aria-label="t('invoice.oss.needs_review_clear')"
                      class="cursor-pointer leading-none text-warning-700 hover:text-warning-900">×</button>
                  </span>
                  <p class="mt-1 text-xs text-warning-700">{{ t('invoice.oss.needs_review_hint') }}</p>
                </div>
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.oss.country') }}</label>
                  <CountrySelect
                    :model-value="item.oss_consumer_country ?? ''"
                    eu-only
                    @update:model-value="(v: string) => item.oss_consumer_country = v || null"
                  />
                </div>
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.oss.supply_type') }}</label>
                  <select v-model="item.oss_supply_type" class="w-full h-10 px-2 border border-neutral-300 rounded text-sm bg-surface">
                    <option value="goods">{{ t('invoice.oss.goods') }}</option>
                    <option value="services">{{ t('invoice.oss.services') }}</option>
                  </select>
                </div>
                <div class="col-span-2">
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.oss.rate_type') }}</label>
                  <select v-model="item.oss_rate_type"
                    :class="['w-full h-10 px-2 border rounded text-sm bg-surface',
                             item.oss_rate_type ? 'border-neutral-300' : 'border-warning-500 text-warning-700']">
                    <option :value="null">{{ t('invoice.oss.rate_unknown') }}</option>
                    <option value="standard">{{ t('invoice.oss.rate_standard') }}</option>
                    <option value="reduced">{{ t('invoice.oss.rate_reduced') }}</option>
                    <option value="second_reduced">{{ t('invoice.oss.rate_second_reduced') }}</option>
                    <option value="super_reduced">{{ t('invoice.oss.rate_super_reduced') }}</option>
                    <option value="parking">{{ t('invoice.oss.rate_parking') }}</option>
                  </select>
                  <p v-if="!item.oss_rate_type" class="mt-1 text-xs text-warning-700">
                    {{ t('invoice.oss.rate_type_missing_hint') }}
                  </p>
                </div>
                <div class="col-span-2">
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.oss.original_period') }}</label>
                  <select v-model="item.oss_original_period" class="w-full h-10 px-2 border border-neutral-300 rounded text-sm bg-surface">
                    <option :value="null">{{ t('invoice.oss.current_period') }}</option>
                    <option v-if="item.oss_original_period && !ossOriginalPeriodOptions.some(o => o.value === item.oss_original_period)"
                      :value="item.oss_original_period">{{ item.oss_original_period }}</option>
                    <option v-for="period in ossOriginalPeriodOptions" :key="period.value" :value="period.value">{{ period.label }}</option>
                  </select>
                </div>
              </div>
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.items_table.qty') }}</label>
                <DurationInput v-if="isTimeItem(item)" v-model="item.quantity" v-model:duration-minutes="item.duration_minutes" :allow-negative="true"
                  data-row-qty="inv-item" @keydown.enter="onItemEnter($event, i)" />
                <input v-else v-model="item.quantity" v-math="quantityMathDecimals(item.unit)" type="text" inputmode="decimal" enterkeyhint="next"
                  data-row-qty="inv-item" :aria-label="t('invoice.items_table.qty')" @keydown.enter="onItemEnter($event, i)"
                  :class="['w-full h-10 px-3 border rounded text-right font-mono text-sm', itemHasBothNegative(item) || itemQtyTooPrecise(item) ? 'border-danger-400' : 'border-neutral-300']" />
                <ConvertToTextItem v-if="canConvertToTextItem(item)" @convert="convertToTextItem(i)" />
                <p v-if="itemQtyTooPrecise(item)" class="mt-1 text-xs text-danger-600">
                  {{ t('invoice.quantity_decimals_warning', { unit: item.unit, n: unitDecimalsFor(item.unit) }) }}
                </p>
              </div>
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.items_table.unit') }}</label>
                <select v-if="rowUnitChoices(item)" :value="item.unit" @change="onStockUnitSelect(item, ($event.target as HTMLSelectElement).value)"
                  class="w-full h-10 px-2 border border-neutral-300 rounded text-sm bg-surface">
                  <option v-for="code in rowUnitChoices(item) ?? []" :key="code" :value="code">{{ unitLabel(code) }}</option>
                </select>
                <select v-else v-model="item.unit" @change="onItemUnitChange(item)" class="w-full h-10 px-2 border border-neutral-300 rounded text-sm bg-surface">
                  <option v-for="u in units" :key="u.id" :value="u.code">{{ unitLabel(u.code) }}</option>
                  <option v-if="item.unit && !units.some(u => u.code === item.unit)" :value="item.unit">{{ unitLabel(item.unit) }}</option>
                </select>
              </div>
            </div>
            <div :class="supplierIsVatPayer || showLineDiscountInput ? 'grid grid-cols-2 gap-2' : ''">
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ unitPriceHeaderLabel }}</label>
                <input v-model="item.unit_price_without_vat" v-math="6" type="text" inputmode="decimal" data-test="item-unit-price" @input="markStockPriceManual(item)" @keydown.enter="onItemEnter($event, i)"
                  :class="['w-full h-10 px-3 border rounded text-right font-mono text-sm', itemHasBothNegative(item) ? 'border-danger-400' : 'border-neutral-300']" />
                <p v-if="stockPriceFxKey(item)" data-test="stock-price-fx" class="mt-1 text-xs text-warning-600 text-right">
                  {{ t(stockPriceFxKey(item)!, { currency: form.currency }) }}
                </p>
                <p v-else-if="item.manual_price && !Number(item.unit_price_without_vat)" data-test="manual-price" class="mt-1 text-xs font-medium text-warning-600 text-right">{{ t('invoice.manual_price') }}</p>
                <p v-if="lineDiscountHint(item)" data-test="line-discount-hint" :title="t('invoice.line_discount.title')"
                  class="mt-1 text-xs text-neutral-500 text-right">{{ lineDiscountHint(item) }}</p>
              </div>
              <div v-if="showLineDiscountInput">
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.line_discount.column') }}</label>
                <input :value="lineDiscountFieldValue(item)" @input="onLineDiscountInput(item, $event)" @change="onLineDiscountChange(item, $event)"
                  @blur="onLineDiscountBlur(item)" @keydown.enter="onItemEnter($event, i)" :disabled="!canDiscountUnitPrice(item.unit_price_without_vat)" type="text" inputmode="decimal"
                  placeholder="0" data-test="line-discount-input" :aria-label="t('invoice.line_discount.column')" :title="t('invoice.line_discount.input_hint')"
                  class="w-full h-10 px-3 border border-neutral-300 rounded text-right font-mono text-sm disabled:opacity-50" />
              </div>
              <div v-if="supplierIsVatPayer">
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.totals.vat') }}</label>
                <select v-model.number="item.vat_rate_id" class="w-full h-10 px-2 border border-neutral-300 rounded text-sm bg-surface">
                  <option v-for="r in vatRatesForItem(item)" :key="r.id" :value="r.id">{{ vatRateLabel(r) }}</option>
                </select>
              </div>
            </div>
            <div class="flex items-baseline justify-between pt-1 border-t border-neutral-200">
              <span class="text-xs font-medium text-neutral-500 uppercase tracking-wide">{{ supplierIsVatPayer ? t('invoice.items_table.total_incl_vat') : nonPayerTotalLabel }}</span>
              <input :value="itemTotal(item)" @change="setItemGross(item, ($event.target as HTMLInputElement).value)" @keydown.enter="onItemEnter($event, i)"
                type="text" inputmode="decimal" :title="t('invoice.items_table.gross_edit_hint')"
                class="w-32 h-9 px-2 border border-neutral-300 rounded text-right font-mono text-sm font-semibold" />
            </div>
            </template>
          </div>
        </div>
      </div>

      <!-- Náhled zápisu (zaúčtování už při zadání): tentýž výpočet jako Zaúčtovat. -->
      <p v-if="editorPostable && accountingView && onlyFreeItems" class="text-sm text-neutral-500">
        {{ t('zeroInvoice.nothing_to_post') }}
      </p>
      <DraftPostingPreviewPanel v-else-if="editorPostable && accountingView" source="invoices"
        :doc-id="invoiceId ?? null" :payload="previewPayload" :missing="previewMissing"
        @loaded="(p: DraftPostingPreview | null) => editorPosting.setItemDefaults(p)" />

      <button v-if="isPhone" type="button"
        class="flex min-h-12 w-full cursor-pointer items-center gap-2 rounded-lg border border-neutral-200 bg-surface px-4 py-2.5 text-left shadow-sm"
        :aria-expanded="showSecondary" data-test="secondary-toggle"
        @click="secondaryOpen = !secondaryOpen">
        <span class="min-w-0 flex-1">
          <span class="block text-sm font-medium text-neutral-800">{{ t('invoice.secondary_section') }}</span>
          <span class="block truncate text-xs text-neutral-500">{{ t('invoice.secondary_section_hint') }}</span>
        </span>
        <svg class="h-4 w-4 shrink-0 text-neutral-400 transition-transform" :class="showSecondary ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
        </svg>
      </button>

      <!-- Klasifikace (VAT pro DPH přiznání + volitelný revenue tag) -->
      <div v-show="showSecondary" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-3">{{ t('invoice.classification.title') }}</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('invoice.classification.vat_classification') }}</label>
            <VatClassificationSelect v-model="form.vat_classification_code" class="w-full"
              :classifications="vatClassifications" :placeholder="t('invoice.classification.no_vat_class')" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('invoice.classification.vat_classification_hint') }}</p>
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('invoice.classification.revenue_category') }}</label>
            <select v-model="form.revenue_category_id" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option :value="null">— {{ t('invoice.classification.revenue_category_none') }} —</option>
              <option v-for="rc in revenueCategories" :key="rc.id" :value="rc.id">
                {{ rc.label }} ({{ rc.code }})
              </option>
            </select>
            <p class="text-xs text-neutral-500 mt-1">{{ t('invoice.classification.revenue_category_hint') }}</p>
          </div>
          <div v-if="tagsEnabled" class="sm:col-span-2">
            <label :for="`${pageId}-tags`" class="block text-xs text-neutral-500 mb-1">{{ t('entity_tags.label') }}</label>
            <TagInput v-model="tagNames" resource="invoices" :input-id="`${pageId}-tags`" />
          </div>
          <div v-if="docDims.enabled.value" class="sm:col-span-2" data-test="invoice-header-dimensions">
            <p class="text-xs text-neutral-500 mb-1">{{ t('dimensions.header_title') }}</p>
            <DimensionFields v-model="docDims.header.value" :disabled="!docDims.canEdit.value" />
            <p v-if="docDims.hasAutoFilled.value" class="text-xs text-neutral-500 mt-1" data-test="dimension-autofilled">{{ t('dimensions.defaults.autofilled') }}</p>
          </div>
        </div>
      </div>

      <!-- Sumace + poznámky -->
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="md:col-span-2 space-y-4">
          <div data-density-field v-show="showSecondary || form.note_above_items.trim() !== ''" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.note_above') }}</label>
            <textarea v-model="form.note_above_items" rows="2" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
          </div>
          <div data-density-field v-show="showSecondary || form.note_below_items.trim() !== ''" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.note_below') }}</label>
            <textarea v-model="form.note_below_items" rows="2" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
          </div>
          <div v-if="internalNoteEnabled" data-density-field v-show="showSecondary || form.internal_note.trim() !== ''" data-density-card
            class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
            <label :for="`${pageId}-internal-note`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.internal_note.label') }}</label>
            <textarea :id="`${pageId}-internal-note`" v-model="form.internal_note" rows="2" maxlength="5000" data-test="invoice-internal-note"
              class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
            <p class="text-xs text-neutral-500 mt-1">{{ t('invoice.internal_note.hint') }}</p>
          </div>
        </div>

        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 max-md:p-4 shadow-sm">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">{{ t('invoice.summary') }}</h3>
          <div class="flex items-center justify-between gap-3 mb-3 pb-3 border-b border-neutral-100">
            <label :for="`${pageId}-discount-percent`" class="text-sm text-neutral-700">{{ t('invoice.discount.label') }}</label>
            <div class="relative w-28">
              <input :id="`${pageId}-discount-percent`" v-model.number="form.discount_percent" type="number" min="0" max="100" step="0.01"
                class="w-full h-9 pl-2 pr-7 border border-neutral-300 rounded text-right font-mono text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none" />
              <span class="absolute right-2 top-1/2 -translate-y-1/2 text-neutral-400 text-sm pointer-events-none">%</span>
            </div>
          </div>
          <dl class="space-y-1.5 text-sm">
            <div v-if="computed_totals.discount_amount > 0" class="flex justify-between text-warning-700 pb-1">
              <dt>{{ t('invoice.discount.applied') }} {{ formatPercent(computed_totals.discount_percent) }}</dt>
              <dd class="font-mono">−{{ formatMoney(computed_totals.discount_amount, form.currency) }}</dd>
            </div>
            <template v-if="supplierIsVatPayer">
              <div v-for="b in computed_totals.breakdown" :key="b.rate" class="flex justify-between text-neutral-600">
                <dt>{{ t('invoice.totals.base') }} {{ formatPercent(b.rate) }}</dt>
                <dd class="font-mono">{{ formatMoney(b.base, form.currency) }}</dd>
              </div>
              <div v-for="b in computed_totals.breakdown" :key="'v'+b.rate" v-show="b.vat !== 0" class="flex justify-between text-neutral-600">
                <dt>{{ t('invoice.totals.vat') }} {{ formatPercent(b.rate) }}</dt>
                <dd class="font-mono">{{ formatMoney(b.vat, form.currency) }}</dd>
              </div>
              <div class="flex justify-between border-t border-neutral-200 pt-2 mt-2 font-semibold">
                <dt>{{ t('invoice.totals.without_vat') }}</dt>
                <dd class="font-mono">{{ formatMoney(computed_totals.without_vat, form.currency) }}</dd>
              </div>
              <div class="flex justify-between font-semibold">
                <dt>{{ t('invoice.totals.vat_total') }}</dt>
                <dd class="font-mono">{{ formatMoney(computed_totals.vat, form.currency) }}</dd>
              </div>
            </template>
            <div v-if="computed_totals.rounding" class="flex justify-between text-neutral-600">
              <dt>{{ t('invoice.rounding.label') }}</dt>
              <dd class="font-mono">{{ formatMoney(computed_totals.rounding, form.currency) }}</dd>
            </div>
            <div class="flex justify-between border-t border-neutral-300 pt-2 mt-2 text-lg font-semibold text-primary-700">
              <dt>{{ t('invoice.totals.total') }}</dt>
              <dd class="font-mono">{{ formatMoney(computed_totals.with_vat, form.currency) }}</dd>
            </div>
            <div v-if="form.advance_paid_amount > 0" class="flex justify-between text-sm text-neutral-600 pt-2">
              <dt>{{ t('invoice.totals.advance_deduction') }}</dt>
              <dd class="font-mono">−{{ formatMoney(form.advance_paid_amount, form.currency) }}</dd>
            </div>
            <div v-if="form.advance_paid_amount > 0 && !isRefundInvoice" class="flex justify-between text-base font-semibold pt-1">
              <dt>{{ t('invoice.totals.amount_due') }}</dt>
              <dd class="font-mono">{{ formatMoney(computed_totals.amount_to_pay, form.currency) }}</dd>
            </div>
            <template v-if="retentionVisible && retentionPreview > 0">
              <div class="flex justify-between text-sm text-neutral-600 pt-2" data-test="summary-retention">
                <dt>{{ retention.mode === 'percent' && retention.percent ? t('invoice.retention.summary_percent', { percent: formatPercent(retention.percent) }) : t('invoice.retention.title') }}</dt>
                <dd class="font-mono">−{{ formatMoney(retentionPreview, form.currency) }}</dd>
              </div>
              <div class="flex justify-between text-base font-semibold pt-1">
                <dt>{{ t('invoice.retention.amount_now') }}</dt>
                <dd class="font-mono">{{ formatMoney(retentionAmountNow, form.currency) }}</dd>
              </div>
            </template>
            <div v-if="isRefundInvoice" class="flex justify-between text-base font-semibold pt-1" data-test="refund-total">
              <dt>{{ t('refundInvoice.amount_to_refund') }}</dt>
              <dd class="font-mono">{{ formatMoney(-computed_totals.amount_to_pay, form.currency) }}</dd>
            </div>
            <div v-if="isRefundInvoice" class="rounded-md bg-primary-50 border border-primary-200 px-3 py-2 text-xs text-primary-700 mt-3" data-test="refund-info">
              {{ t('refundInvoice.editor_info', { amount: formatMoney(-computed_totals.amount_to_pay, form.currency) }) }}
            </div>
            <div v-if="isZeroInvoice" class="rounded-md bg-primary-50 border border-primary-200 px-3 py-2 text-xs text-primary-700 mt-3" data-test="zero-info">
              {{ t('zeroInvoice.editor_info') }}
            </div>
            <div v-if="hasNonPositiveAmountToPay" class="rounded-md bg-warning-50 border border-warning-200 px-3 py-2 text-xs text-warning-700 mt-3">
              {{ t('invoice.amount_positive_required') }}
            </div>
            <div v-if="loadedRate" class="text-xs text-neutral-500 pt-3 border-t border-neutral-200 mt-2">
              {{ t('invoice.czk_recap.rate_info', {
                rate: loadedRate.rate.toLocaleString(locale === 'cs' ? 'cs-CZ' : 'en-US', { minimumFractionDigits: 3, maximumFractionDigits: 4 }),
                currency: loadedRate.currency,
                date: new Date(loadedRate.date).toLocaleDateString(locale === 'cs' ? 'cs-CZ' : 'en-US'),
              }) }}
            </div>
          </dl>
        </div>
      </div>

      <!-- § 31 / § 31a ZDPH — rozpis plateb kalendáře. Kalendář je daňovým dokladem jen
           tehdy, obsahuje-li rozpis plateb na předem stanovené období; bez něj ho server
           odmítne vystavit a odběratel by z něj nemohl uplatnit odpočet. -->
      <div v-if="isPaymentCalendar" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 flex items-center justify-between flex-wrap gap-2">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.payment_schedule') }}</h3>
          <div class="flex items-center gap-2 flex-wrap">
            <button type="button" @click="generateMonthlySchedule(12)"
              class="cursor-pointer px-4 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 font-medium rounded-md whitespace-nowrap">
              {{ t('invoice.payment_schedule_generate_12') }}
            </button>
            <button type="button" @click="addScheduleRow"
              class="cursor-pointer px-4 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 font-medium rounded-md inline-flex items-center gap-1.5 whitespace-nowrap">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
              {{ t('invoice.payment_schedule_add') }}
            </button>
          </div>
        </header>
        <div class="p-5 space-y-3">
          <p v-if="isInstalmentCalendar && form.currency !== 'CZK'" class="text-sm text-warning-700 bg-warning-50 border border-warning-200 rounded-md px-3 py-2">
            {{ t('invoice.calendar_foreign_currency') }}
          </p>
          <p v-if="form.payment_schedule.length === 0" class="text-sm text-warning-700 bg-warning-50 border border-warning-200 rounded-md px-3 py-2">
            {{ t('invoice.payment_schedule_required') }}
          </p>
          <div v-else class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead>
                <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                  <th class="py-2 pr-3 font-medium">{{ t('invoice.payment_schedule_due_on') }}</th>
                  <th v-if="isRentCalendar" class="py-2 pr-3 font-medium">{{ t('invoice.tax_date') }}</th>
                  <th class="py-2 pr-3 font-medium text-right">{{ t('invoice.totals.without_vat') }}</th>
                  <th class="py-2 pr-3 font-medium text-right">{{ t('invoice.totals.vat') }}</th>
                  <th class="py-2 pr-3 font-medium text-right">{{ t('invoice.totals.total') }}</th>
                  <th class="py-2 pr-3 font-medium">{{ t('invoice.payment_schedule_note') }}</th>
                  <th class="py-2 w-10"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, i) in form.payment_schedule" :key="rowKey(row)" class="border-t border-neutral-200">
                  <td class="py-2 pr-3">
                    <DateInput v-model="row.due_on" class="w-36 h-9 px-2 border border-neutral-300 rounded-md bg-surface" />
                  </td>
                  <td v-if="isRentCalendar" class="py-2 pr-3">
                    <DateInput v-model="row.tax_date" class="w-36 h-9 px-2 border border-neutral-300 rounded-md bg-surface" />
                  </td>
                  <td class="py-2 pr-3">
                    <input v-model.number="row.base_amount" type="number" step="0.01"
                           class="w-28 h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono" />
                  </td>
                  <td class="py-2 pr-3">
                    <input v-model.number="row.vat_amount" type="number" step="0.01"
                           class="w-24 h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono" />
                  </td>
                  <td class="py-2 pr-3">
                    <input v-model.number="row.total_amount" type="number" step="0.01"
                           class="w-28 h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono" />
                  </td>
                  <td class="py-2 pr-3">
                    <input v-model="row.note" type="text" maxlength="255"
                           class="w-full h-9 px-2 border border-neutral-300 rounded-md bg-surface" />
                  </td>
                  <td class="py-2 text-right">
                    <button type="button" @click="removeScheduleRow(i)"
                      class="cursor-pointer text-neutral-400 hover:text-danger-500" :title="t('common.delete')">
                      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-if="isRentCalendar && form.payment_schedule.length > 0" class="text-xs text-neutral-500">
            {{ t('invoice.payment_schedule_tax_date_hint') }}
          </p>
          <!-- Základ, DPH i celek rozpisu musí sedět na doklad, zrcadlo serverového
               `payment_schedule_mismatch`: rozdělené splátky nesou daň do evidence. -->
          <div class="flex justify-between text-sm border-t border-neutral-200 pt-3">
            <span class="text-neutral-600">{{ t('invoice.payment_schedule_total') }}</span>
            <span class="font-mono font-semibold">{{ formatMoney(scheduleTotal, form.currency) }}</span>
          </div>
          <p v-if="form.payment_schedule.length > 0 && scheduleDiff !== 0"
             class="text-xs text-warning-700 bg-warning-50 border border-warning-200 rounded-md px-3 py-2">
            {{ t('invoice.payment_schedule_mismatch', {
              total: formatMoney(scheduleTotal, form.currency),
              invoice: formatMoney(computed_totals.with_vat, form.currency),
            }) }}
          </p>
          <p v-if="form.payment_schedule.length > 0 && scheduleBaseDiff !== 0"
             class="text-xs text-warning-700 bg-warning-50 border border-warning-200 rounded-md px-3 py-2">
            {{ t('invoice.payment_schedule_mismatch_base', {
              total: formatMoney(scheduleBase, form.currency),
              invoice: formatMoney(computed_totals.without_vat, form.currency),
            }) }}
          </p>
          <p v-if="form.payment_schedule.length > 0 && scheduleVatDiff !== 0"
             class="text-xs text-warning-700 bg-warning-50 border border-warning-200 rounded-md px-3 py-2">
            {{ t('invoice.payment_schedule_mismatch_vat', {
              total: formatMoney(scheduleVat, form.currency),
              invoice: formatMoney(computed_totals.vat, form.currency),
            }) }}
          </p>
        </div>
      </div>

      <!-- Výkaz víceprací -->
      <div v-show="showSecondary || wrOpen" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 flex flex-wrap gap-3 items-center justify-between">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.work_report') }}</h3>
          <div class="flex flex-wrap items-center gap-2">
            <button v-if="!wrOpen" type="button" @click="openWorkReport"
              class="cursor-pointer px-4 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 font-medium rounded-md inline-flex items-center gap-1.5">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
              {{ t('invoice.wr_add') }}
            </button>
            <button v-if="wrOpen && wrItems.length > 0 && !wrBillingSnapshot" type="button" @click="pushWrToInvoiceItem"
              class="cursor-pointer px-4 h-9 text-sm bg-success-600 hover:bg-success-600 text-white font-semibold rounded-md inline-flex items-center gap-1.5 shadow-sm">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4"/></svg>
              {{ t('invoice.wr_push_to_item') }}
            </button>
            <button v-if="wrOpen && wrItems.length > 0" type="button" @click="deleteWorkReport"
              class="cursor-pointer px-3 h-8 text-xs border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md">
              {{ t('invoice.wr_delete') }}
            </button>
          </div>
        </header>
        <div v-if="wrOpen" class="p-5 space-y-3">
          <div class="flex flex-col sm:flex-row gap-2">
            <input v-model="wrTitle" type="text" :placeholder="t('invoice.wr_title')"
              class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            <select v-if="supplierIsVatPayer" v-model.number="wrVatRateId"
              :title="t('invoice.wr_vat_rate')"
              class="h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface sm:w-48">
              <option v-for="r in domesticVatRates" :key="r.id" :value="r.id">{{ vatRateLabel(r) }}</option>
            </select>
          </div>
          <ReportBillingEditor v-model:snapshot="wrBillingSnapshot" v-model:template-id="wrBillingTemplateId" v-model:period="wrBillingPeriod" v-model:legacy-item-id="wrBillingLegacyItemId" :invoice-items="form.items"
            :currency="form.currency" :title="wrTitle" :items="wrItems" :project-name="wrBillingProjectName"
            :vat-rate-id="wrVatRateId" :prices-include-vat="form.prices_include_vat" :reverse-charge="form.reverse_charge"
            :stale="wrBillingStale" :pending="wrBillingPending" @transfer="queueWrBilling" @mode-selected="wrBillingModeChosen = true" @changed="wrBillingPending = false; wrBillingStale = true" />
          <!-- Desktop: tabulka -->
          <div class="hidden md:block overflow-x-auto">
          <table class="w-full text-sm table-sticky-first">
            <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-2 py-2 w-12"></th>
                <th class="px-3 py-2 text-left font-medium">{{ t('invoice.wr_description') }}</th>
                <th class="px-3 py-2 text-left font-medium w-36">{{ t('invoice.wr_date') }}</th>
                <th class="px-3 py-2 text-right font-medium w-24">{{ t('invoice.wr_hours') }}</th>
                <th v-if="!wrBillingSnapshot" class="px-3 py-2 text-right font-medium w-28">{{ t('invoice.wr_rate') }}</th>
                <th v-if="!wrBillingSnapshot" class="px-3 py-2 text-right font-medium w-32">{{ t('invoice.wr_total') }}</th>
                <th class="px-2 py-2 w-10"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200">
              <tr v-for="(it, i) in wrItems" :key="rowKey(it)">
                <td class="px-2 py-2 text-center text-xs text-neutral-400">
                  <button type="button" @click="moveWrItem(i, -1)" :disabled="i === 0"
                          :title="t('invoice.wr_move_up')"
                          class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▲</button>
                  <button type="button" @click="moveWrItem(i, 1)" :disabled="i === wrItems.length - 1"
                          :title="t('invoice.wr_move_down')"
                          class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▼</button>
                </td>
                <td class="px-2 py-1.5">
                  <input v-model="it.description" type="text" data-row-input="inv-wr" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm" />
                </td>
                <td class="px-2 py-1.5">
                  <DateInput v-model="it.work_date" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm font-mono" />
                </td>
                <td class="px-2 py-1.5">
                  <DurationInput :legacy-decimals="2" v-model="it.hours" v-model:duration-minutes="it.duration_minutes" />
                </td>
                <td v-if="!wrBillingSnapshot" class="px-2 py-1.5">
                  <input v-model.number="it.rate" v-math="6" type="text" inputmode="decimal" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono" />
                </td>
                <td v-if="!wrBillingSnapshot" class="px-3 py-1.5 text-right font-mono text-neutral-700">
                  {{ formatMoney(workRowTotal(it), form.currency) }}
                </td>
                <td class="px-2 py-1.5 text-center">
                  <button type="button" @click="removeWrItem(i)" :title="t('common.delete')"
                          class="cursor-pointer text-danger-500 hover:text-danger-600 text-lg leading-none">×</button>
                </td>
              </tr>
            </tbody>
            <tfoot class="bg-neutral-50 font-semibold">
              <tr>
                <td colspan="3" class="p-2">
                  <button type="button" @click="addWrItem"
                    class="cursor-pointer px-3 h-8 text-sm bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md inline-flex items-center gap-1">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
                    {{ t('invoice.wr_add_row') }}
                  </button>
                </td>
                <td v-if="wrItems.length > 0" class="px-3 py-2 text-right font-mono">
                  <span class="text-neutral-400 font-normal mr-2">Σ</span>{{ wrDurationTotal ?? `${wrTotalHours.toFixed(2)} h` }}
                </td>
                <td v-else></td>
                <td v-if="!wrBillingSnapshot"></td>
                <td v-if="!wrBillingSnapshot && wrItems.length > 0" class="px-3 py-2 text-right font-mono whitespace-nowrap" colspan="2">
                  {{ formatMoney(wrTotalAmount, form.currency) }}
                </td>
                <td v-else-if="!wrBillingSnapshot" colspan="2"></td>
              </tr>
            </tfoot>
          </table>
          </div>

          <!-- Mobile: stack karet -->
          <div class="md:hidden space-y-2">
            <div v-for="(it, i) in wrItems" :key="`m-${rowKey(it)}`"
              class="border border-neutral-200 rounded-md p-3 space-y-2 bg-neutral-50/30">
              <div class="flex items-center justify-between text-xs text-neutral-500">
                <span class="font-mono">#{{ i + 1 }}</span>
                <div class="flex items-center gap-1">
                  <button type="button" @click="moveWrItem(i, -1)" :disabled="i === 0"
                          :title="t('invoice.wr_move_up')"
                          class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-neutral-300 text-neutral-600 hover:bg-neutral-50 rounded disabled:opacity-30 disabled:cursor-not-allowed">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7"/></svg>
                  </button>
                  <button type="button" @click="moveWrItem(i, 1)" :disabled="i === wrItems.length - 1"
                          :title="t('invoice.wr_move_down')"
                          class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-neutral-300 text-neutral-600 hover:bg-neutral-50 rounded disabled:opacity-30 disabled:cursor-not-allowed">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                  </button>
                  <button type="button" @click="removeWrItem(i)" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-danger-500/40 text-danger-500 hover:bg-danger-50 rounded text-lg leading-none">×</button>
                </div>
              </div>
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_description') }}</label>
                <input v-model="it.description" type="text" data-row-input="inv-wr" class="w-full h-10 px-3 border border-neutral-300 rounded text-sm bg-surface" />
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_date') }}</label>
                  <DateInput v-model="it.work_date" class="w-full h-10 px-3 border border-neutral-300 rounded text-sm font-mono bg-surface" />
                </div>
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_hours') }}</label>
                  <DurationInput :legacy-decimals="2" v-model="it.hours" v-model:duration-minutes="it.duration_minutes" />
                </div>
              </div>
              <div v-if="!wrBillingSnapshot" class="grid grid-cols-2 gap-2 items-end">
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_rate') }}</label>
                  <input v-model.number="it.rate" v-math="6" type="text" inputmode="decimal" class="w-full h-10 px-3 border border-neutral-300 rounded text-right font-mono text-sm bg-surface" />
                </div>
                <div class="text-right pb-2">
                  <div class="text-xs font-medium text-neutral-500 uppercase tracking-wide">{{ t('invoice.wr_total') }}</div>
                  <div class="font-mono text-sm font-semibold">
                    {{ formatMoney(workRowTotal(it), form.currency) }}
                  </div>
                </div>
              </div>
            </div>
            <button type="button" @click="addWrItem"
              class="cursor-pointer w-full h-10 text-sm bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md inline-flex items-center justify-center gap-1.5">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
              {{ t('invoice.wr_add_row') }}
            </button>
            <div v-if="wrItems.length > 0" class="bg-neutral-50 rounded-md px-3 py-2 flex items-center justify-between font-semibold text-sm">
              <span class="font-mono">Σ {{ wrDurationTotal ?? `${wrTotalHours.toFixed(2)} h` }}</span>
              <span v-if="!wrBillingSnapshot" class="font-mono">{{ formatMoney(wrTotalAmount, form.currency) }}</span>
            </div>
          </div>

          <!-- Nejdřív data výkazu, nastavení jeho zobrazení až pod nimi (stejně jako v dialogu Výkaz). -->
          <WorkReportDisplaySettings v-model="wrDisplayOptions" inheritable
            :defaults="supplierStore.currentSupplier?.work_report_display_options" />

          <p v-if="!wrBillingSnapshot" class="text-xs text-neutral-500">
            {{ t('invoice.wr_hint', { title: wrTitle, hours: wrTotalHours.toFixed(2), rate: wrItems[0]?.rate || 0, currency: form.currency }) }}
          </p>
        </div>
      </div>

      <!-- Výkaz materiálu -->
      <div v-show="showSecondary || matOpen" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 flex flex-wrap gap-3 items-center justify-between">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.work_report_material') }}</h3>
          <div class="flex items-center gap-2">
            <button v-if="!matOpen" type="button" @click="openMaterial"
              class="cursor-pointer px-4 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 font-medium rounded-md inline-flex items-center gap-1.5">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
              {{ t('invoice.wr_material_add') }}
            </button>
            <button v-if="matOpen && matItems.length > 0" type="button" @click="pushMatToInvoiceItem"
              class="cursor-pointer px-4 h-9 text-sm bg-success-600 hover:bg-success-600 text-white font-semibold rounded-md inline-flex items-center gap-1.5 shadow-sm">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4"/></svg>
              {{ t('invoice.wr_push_to_item') }}
            </button>
            <button v-if="matOpen && matItems.length > 0" type="button" @click="deleteMaterial"
              class="cursor-pointer px-3 h-8 text-xs border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md">
              {{ t('invoice.wr_delete') }}
            </button>
          </div>
        </header>
        <div v-if="matOpen" class="p-5 space-y-3">
          <div class="flex flex-col sm:flex-row gap-2">
            <input v-model="matTitle" type="text" :placeholder="t('invoice.wr_material_title')"
              class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            <select v-if="supplierIsVatPayer" v-model.number="matVatRateId"
              :title="t('invoice.wr_vat_rate')"
              class="h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface sm:w-48">
              <option v-for="r in domesticVatRates" :key="r.id" :value="r.id">{{ vatRateLabel(r) }}</option>
            </select>
          </div>
          <p class="text-xs text-neutral-500">
            {{ (form.prices_include_vat && supplierIsVatPayer) ? t('invoice.wr_material_price_incl') : t('invoice.wr_material_price_excl') }}
          </p>
          <!-- Desktop: tabulka -->
          <div class="hidden md:block overflow-x-auto">
          <table class="w-full text-sm table-sticky-first">
            <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-2 py-2 w-12"></th>
                <th class="px-3 py-2 text-left font-medium">{{ t('invoice.wr_description') }}</th>
                <th class="px-3 py-2 text-right font-medium w-24">{{ t('invoice.wr_material_qty') }}</th>
                <th class="px-3 py-2 text-left font-medium w-24">{{ t('invoice.wr_material_unit') }}</th>
                <th class="px-3 py-2 text-right font-medium w-32">{{ unitPriceHeaderLabel }}</th>
                <th class="px-3 py-2 text-right font-medium w-32">{{ t('invoice.wr_total') }}</th>
                <th class="px-2 py-2 w-10"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-200">
              <tr v-for="(m, i) in matItems" :key="i">
                <td class="px-2 py-2 text-center text-xs text-neutral-400">
                  <button type="button" @click="moveMatItem(i, -1)" :disabled="i === 0"
                          :title="t('invoice.wr_move_up')"
                          class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▲</button>
                  <button type="button" @click="moveMatItem(i, 1)" :disabled="i === matItems.length - 1"
                          :title="t('invoice.wr_move_down')"
                          class="block w-5 h-4 hover:text-neutral-700 disabled:opacity-30">▼</button>
                </td>
                <td class="px-2 py-1.5">
                  <input v-model="m.description" type="text" data-row-input="inv-mat" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm" />
                </td>
                <td class="px-2 py-1.5">
                  <input v-model.number="m.quantity" type="number" :step="quantityStepFor(m.unit)" min="0"
                    :class="['w-full h-9 px-2 border rounded text-sm text-right font-mono', matQtyTooPrecise(m) ? 'border-danger-400' : 'border-neutral-300']" />
                  <p v-if="matQtyTooPrecise(m)" class="mt-1 text-xs text-danger-600">
                    {{ t('invoice.quantity_decimals_warning', { unit: m.unit, n: unitDecimalsFor(m.unit) }) }}
                  </p>
                </td>
                <td class="px-2 py-1.5">
                  <select v-model="m.unit" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm bg-surface">
                    <option v-for="u in units" :key="u.id" :value="u.code">{{ unitLabel(u.code) }}</option>
                    <option v-if="m.unit && !units.some(u => u.code === m.unit)" :value="m.unit">{{ unitLabel(m.unit) }}</option>
                  </select>
                </td>
                <td class="px-2 py-1.5">
                  <input v-model.number="m.unit_price" type="number" step="any" min="0" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono" />
                </td>
                <td class="px-3 py-1.5 text-right font-mono text-neutral-700">
                  {{ formatMoney((Number(m.quantity) || 0) * (Number(m.unit_price) || 0), form.currency) }}
                </td>
                <td class="px-2 py-1.5 text-center">
                  <button type="button" @click="removeMatItem(i)" :title="t('common.delete')"
                          class="cursor-pointer text-danger-500 hover:text-danger-600 text-lg leading-none">×</button>
                </td>
              </tr>
            </tbody>
            <tfoot class="bg-neutral-50 font-semibold">
              <tr>
                <td colspan="4" class="p-2">
                  <button type="button" @click="addMatItem"
                    class="cursor-pointer px-3 h-8 text-sm bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md inline-flex items-center gap-1">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
                    {{ t('invoice.wr_material_add_item') }}
                  </button>
                </td>
                <td v-if="matItems.length > 0" class="px-3 py-2 text-right font-mono whitespace-nowrap" colspan="2">
                  {{ formatMoney(matTotal, form.currency) }}
                </td>
                <td v-else colspan="2"></td>
              </tr>
            </tfoot>
          </table>
          </div>

          <!-- Mobile: stack karet -->
          <div class="md:hidden space-y-2">
            <div v-for="(m, i) in matItems" :key="`mm-${i}`"
              class="border border-neutral-200 rounded-md p-3 space-y-2 bg-neutral-50/30">
              <div class="flex items-center justify-between text-xs text-neutral-500">
                <span class="font-mono">#{{ i + 1 }}</span>
                <div class="flex items-center gap-1">
                  <button type="button" @click="moveMatItem(i, -1)" :disabled="i === 0"
                          class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-neutral-300 text-neutral-600 hover:bg-neutral-50 rounded disabled:opacity-30 disabled:cursor-not-allowed">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 15l7-7 7 7"/></svg>
                  </button>
                  <button type="button" @click="moveMatItem(i, 1)" :disabled="i === matItems.length - 1"
                          class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-neutral-300 text-neutral-600 hover:bg-neutral-50 rounded disabled:opacity-30 disabled:cursor-not-allowed">
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                  </button>
                  <button type="button" @click="removeMatItem(i)" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-danger-500/40 text-danger-500 hover:bg-danger-50 rounded text-lg leading-none">×</button>
                </div>
              </div>
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_description') }}</label>
                <input v-model="m.description" type="text" data-row-input="inv-mat" class="w-full h-10 px-3 border border-neutral-300 rounded text-sm bg-surface" />
              </div>
              <div class="grid grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_material_qty') }}</label>
                  <input v-model.number="m.quantity" type="number" inputmode="decimal" :step="quantityStepFor(m.unit)" min="0"
                    :class="['w-full h-10 px-3 border rounded text-right font-mono text-sm bg-surface', matQtyTooPrecise(m) ? 'border-danger-400' : 'border-neutral-300']" />
                  <p v-if="matQtyTooPrecise(m)" class="mt-1 text-xs text-danger-600">
                    {{ t('invoice.quantity_decimals_warning', { unit: m.unit, n: unitDecimalsFor(m.unit) }) }}
                  </p>
                </div>
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.wr_material_unit') }}</label>
                  <select v-model="m.unit" class="w-full h-10 px-3 border border-neutral-300 rounded text-sm bg-surface">
                    <option v-for="u in units" :key="u.id" :value="u.code">{{ unitLabel(u.code) }}</option>
                    <option v-if="m.unit && !units.some(u => u.code === m.unit)" :value="m.unit">{{ unitLabel(m.unit) }}</option>
                  </select>
                </div>
              </div>
              <div class="grid grid-cols-2 gap-2 items-end">
                <div>
                  <label class="block text-xs font-medium text-neutral-600 mb-1">{{ unitPriceHeaderLabel }}</label>
                  <input v-model.number="m.unit_price" type="number" inputmode="decimal" step="any" min="0" class="w-full h-10 px-3 border border-neutral-300 rounded text-right font-mono text-sm bg-surface" />
                </div>
                <div class="text-right pb-2">
                  <div class="text-xs font-medium text-neutral-500 uppercase tracking-wide">{{ t('invoice.wr_total') }}</div>
                  <div class="font-mono text-sm font-semibold">
                    {{ formatMoney((Number(m.quantity) || 0) * (Number(m.unit_price) || 0), form.currency) }}
                  </div>
                </div>
              </div>
            </div>
            <button type="button" @click="addMatItem"
              class="cursor-pointer w-full h-10 text-sm bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md inline-flex items-center justify-center gap-1.5">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
              {{ t('invoice.wr_material_add_item') }}
            </button>
            <div v-if="matItems.length > 0" class="bg-neutral-50 rounded-md px-3 py-2 flex items-center justify-end font-semibold text-sm">
              <span class="font-mono">{{ formatMoney(matTotal, form.currency) }}</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Přílohy — u nové faktury držené v prohlížeči (nahrají se po vytvoření),
           u existující faktury rovnou nahrávané / mazané -->
      <div v-if="attachmentsAllowed" v-show="showSecondary || attachments.length + pendingAttachments.length > 0"
           class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 flex items-center justify-between">
          <div>
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.attachments.title') }}</h3>
            <p class="text-xs text-neutral-500 mt-0.5">{{ isEdit ? t('invoice.attachments.hint') : t('invoice.attachments.pending_hint') }}</p>
          </div>
          <span class="text-xs text-neutral-400">{{ attachments.length + pendingAttachments.length }}</span>
        </header>

        <!-- Existující přílohy (editace) -->
        <ul v-if="attachments.length > 0" class="divide-y divide-neutral-100">
          <li v-for="a in attachments" :key="a.id" class="px-5 py-2.5 text-sm flex items-center gap-3">
            <svg class="w-4 h-4 text-neutral-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15.172 7l-6.586 6.586a2 2 0 1 0 2.828 2.828l6.414-6.414a4 4 0 1 0-5.656-5.656L5.05 11.05a6 6 0 1 0 8.486 8.486L20 13"/>
            </svg>
            <span class="text-neutral-700 text-xs flex-1 truncate" :title="a.original_name">{{ a.original_name }}</span>
            <span class="text-neutral-400 text-xs whitespace-nowrap">{{ formatBytes(a.size_bytes) }}</span>
            <a :href="invoicesApi.attachmentUrl(invoiceId!, a.id, false)" target="_blank"
               class="text-xs text-primary-600 hover:text-primary-700 font-medium">{{ t('common.view') }}</a>
            <a :href="invoicesApi.attachmentUrl(invoiceId!, a.id, true)"
               class="text-xs text-primary-600 hover:text-primary-700 font-medium">{{ t('common.download') }}</a>
            <button @click="deleteAttachment(a)" type="button"
                    class="text-xs text-danger-500 hover:text-danger-600 cursor-pointer">{{ t('common.delete') }}</button>
          </li>
        </ul>

        <!-- Nové soubory (čekají na vytvoření faktury) -->
        <ul v-if="pendingAttachments.length > 0" class="divide-y divide-neutral-100">
          <li v-for="(f, i) in pendingAttachments" :key="`p-${f.name}-${i}`" class="px-5 py-2.5 text-sm flex items-center gap-3">
            <svg class="w-4 h-4 text-neutral-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15.172 7l-6.586 6.586a2 2 0 1 0 2.828 2.828l6.414-6.414a4 4 0 1 0-5.656-5.656L5.05 11.05a6 6 0 1 0 8.486 8.486L20 13"/>
            </svg>
            <span class="text-neutral-700 text-xs flex-1 truncate" :title="f.name">{{ f.name }}</span>
            <span class="text-neutral-400 text-xs whitespace-nowrap">{{ formatBytes(f.size) }}</span>
            <button @click="removePendingAttachment(i)" type="button"
                    class="text-xs text-danger-500 hover:text-danger-600 cursor-pointer">{{ t('common.delete') }}</button>
          </li>
        </ul>

        <div class="px-5 py-3"
             :class="attachmentDragOver ? 'bg-primary-50' : 'bg-neutral-50/50'"
             @dragover.prevent="attachmentDragOver = true"
             @dragleave.prevent="attachmentDragOver = false"
             @drop="onAttachmentDrop">
          <label class="flex flex-col md:flex-row items-stretch md:items-center gap-2 md:gap-3 cursor-pointer">
            <input type="file" multiple class="hidden" @change="onAttachmentInputChange" />
            <span class="inline-flex items-center justify-center px-3 h-9 text-sm border border-primary-300 rounded-md text-primary-600 hover:bg-primary-50">
              <svg class="w-4 h-4 mr-1.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/>
              </svg>
              {{ attachmentsBusy ? t('invoice.attachments.uploading') : t('invoice.attachments.add') }}
            </span>
            <span class="text-xs text-neutral-500">{{ t('invoice.attachments.drop_here') }}</span>
          </label>
        </div>
      </div>

      <div v-if="error" data-error-banner class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
        {{ error }}
      </div>

      <fieldset v-if="eetChoiceVisible" class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm space-y-2" data-test="eet-on-save">
        <legend class="px-1 text-sm font-semibold text-neutral-700">{{ t('eet.editor.title') }}</legend>
        <label class="flex items-start gap-2 text-sm cursor-pointer">
          <input v-model="eetOnSave" type="radio" value="none" class="mt-1" />
          <span>{{ t('eet.editor.none') }}</span>
        </label>
        <label class="flex items-start gap-2 text-sm cursor-pointer">
          <input v-model="eetOnSave" type="radio" value="accept" class="mt-1" />
          <span>{{ t('eet.editor.accept') }}</span>
        </label>
        <label class="flex items-start gap-2 text-sm cursor-pointer">
          <input v-model="eetOnSave" type="radio" value="qr" class="mt-1" />
          <span>{{ t('eet.editor.qr') }}</span>
        </label>
        <p v-if="eetOnSave !== 'none'" class="text-xs text-neutral-500">{{ t('eet.editor.hint') }}</p>
      </fieldset>

      <!-- Action bar -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 flex flex-wrap justify-between items-center gap-2 shadow-sm max-md:sticky max-md:bottom-[calc(var(--app-footer-height,0px)+0.5rem)] max-md:z-10 max-md:p-3 max-md:shadow-lg">
        <RouterLink to="/invoices" data-test="editor-bar-back" class="px-4 py-2 text-sm text-neutral-600 hover:text-neutral-900 hover:bg-neutral-100 rounded-lg transition-colors max-md:hidden">{{ t('common.back') }}</RouterLink>
        <div class="flex flex-wrap items-center gap-2 max-md:w-full">
          <button v-if="canSaveAndPost" type="button" :disabled="submitting" data-test="save-and-post"
            :title="t('accounting.editor_posting.save_and_post_hint_sale')"
            :class="btnFilled('success')" class="whitespace-nowrap max-md:flex-1 max-md:justify-center max-md:h-11" @click="saveAndPost">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('accounting.editor_posting.save_and_post') }}
          </button>
          <button type="submit" :disabled="submitting" data-test="editor-bar-submit"
            class="px-5 h-10 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white text-sm font-medium rounded-md whitespace-nowrap max-md:flex-1 max-md:h-11">
            {{ submitting ? t('common.saving') : (isEdit ? t('common.save') : t('common.create')) }}
          </button>
        </div>
      </div>
    </form>

    <!-- Inline create modaly — neopouštějí editor, po save se entita auto-vybere -->
    <ClientFormModal v-if="clientModalOpen"
      @created="onClientCreatedInModal"
      @close="clientModalOpen = false" />
    <ProjectFormModal v-if="projectModalOpen && form.client_id"
      :client-id="form.client_id"
      @created="onProjectCreatedInModal"
      @close="projectModalOpen = false" />
  </div>
</template>

<style scoped>
.invoice-items-table {
  --invoice-item-discount-width: 0rem;
  --invoice-item-vat-width: 0rem;
  --invoice-item-oss-extra-width: 0rem;
  --invoice-item-actions-width: calc(5rem + var(--invoice-item-oss-extra-width));
  min-width: calc(46rem + var(--invoice-item-discount-width) + var(--invoice-item-vat-width) + var(--invoice-item-oss-extra-width));
}

.invoice-items-table-discount {
  --invoice-item-discount-width: 5rem;
}

.invoice-items-table-vat {
  --invoice-item-vat-width: 5.5rem;
}

.invoice-items-table-oss {
  --invoice-item-oss-extra-width: 3.75rem;
}
</style>
