<script setup lang="ts">
import { usePurchaseApprovalCount } from '@/composables/usePurchaseApprovalCount'
import { announceApprovalRequested, confirmApprovalPath } from '@/utils/purchaseApproval'
import VatClassificationSelect from '@/components/ui/VatClassificationSelect.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import DocumentFieldHint from '@/components/documents/DocumentFieldHint.vue'
import DocumentTipDismiss from '@/components/documents/DocumentTipDismiss.vue'
import { useDocumentWorkEditor } from '@/composables/useDocumentWorkEditor'
import { useWindowTitle } from '@/composables/useWindowTitle'
import { ref, reactive, computed, toRaw, onMounted, onBeforeUnmount, nextTick, watch, useId, defineAsyncComponent } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { useIsPhone } from '@/composables/useIsPhone'
// RouterLink se používá i v Add Currency modalu — import už pokrývá
import { documentCloneSource } from '@/utils/documentClone'
import { useI18n } from 'vue-i18n'
import {
  purchaseInvoicesApi,
  type PurchaseInvoice,
  type PurchaseInvoicePayload,
  type PurchaseInvoiceItem,
  type PurchaseInvoiceListItem,
  type PurchaseDocumentKind,
  type ExpenseKind,
  type ExpenseKindSuggestion,
  type VendorPostingHistory,
  type ExtractionExpenseKindProposal,
  type ExtractionReview,
  type ExchangeRateSource,
  type VatDeduction,
  type PurchaseVatAllocation,
  type AiPostingSuggestion,
  type PurchaseForceMode,
  type PurchaseInvoiceBrief,
  type PurchaseAdvanceDeduction,
} from '@/api/purchaseInvoices'
import { cachedLinesCover, deductionAmountValid, deductionExceedsInvoice, deductionExhausted, deductsByLines, defaultDeductionAmount, partialDeduction } from './purchaseAdvanceDeduction'
import AdvancePickerModal from '@/components/purchase/AdvancePickerModal.vue'
import {
  portalPurchaseInvoiceSubmissionsApi,
  purchaseInvoiceSubmissionsApi,
  type PurchaseInvoiceSubmission,
} from '@/api/purchaseInvoiceSubmissions'
import { PAYMENT_METHODS, type PaymentMethod } from '@/api/invoices'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import { listAccountsShared } from '@/api/accountsShared'
import { cashApi, type CashRegister } from '@/api/cash'
import type { CashSettlementResult } from '@/api/invoices'
import { codebooksApi, type VatRate, type Currency, type Unit } from '@/api/codebooks'
import { api as scopedApi } from '@/api/client'
import { stockApi, type StockItemSearchResult } from '@/api/stock'
import { expenseCategoriesApi, type ExpenseCategory } from '@/api/expenseCategories'
import { projectsApi, type Project } from '@/api/projects'
import { vatClassificationsApi, type VatClassification } from '@/api/vatClassifications'
import { allocationDeductionKey, allocationsHaveMixedDeduction, headerDeductionFromAllocations, headerDiffersFromAllocations, isClaimCode, itemConflictsWithHeader, itemVatState, type HeaderVat } from './purchaseVatTreatment'
import { settingsApi } from '@/api/settings'
import { usePaneDom } from '@/composables/usePaneDom'
import AutomationBadge from '@/components/automation/AutomationBadge.vue'
import ConfidenceLabel from '@/components/automation/ConfidenceLabel.vue'
import { formatDate, formatDateTime, formatMoney } from '@/composables/useFormat'
import { usePurchasePaymentRegistryCheck } from '@/composables/usePurchasePaymentRegistryCheck'
import { evalMath } from '@/directives/vMath'
import { focusLastRow } from '@/composables/useRowFocus'
import { useToast } from '@/composables/useToast'
import { useDemoMode } from '@/composables/useDemoMode'
import { apiErrorMessage } from '@/api/errors'
import StockDescriptionField from '@/components/ui/StockDescriptionField.vue'
import { rowKey } from '@/utils/rowKey'
import { purchaseExpenseAccountOptions } from '@/utils/chartAccountOptions'
import ExpenseKindSuggestionHint from '@/components/purchase/ExpenseKindSuggestionHint.vue'
import AccrualSuggestionHint from '@/components/accounting/AccrualSuggestionHint.vue'
import ItemPostingFields from '@/components/accounting/ItemPostingFields.vue'
import DraftPostingPreviewPanel from '@/components/accounting/DraftPostingPreviewPanel.vue'
import { partnerCounterAccount, useEditorPosting } from '@/composables/useEditorPosting'
import { useAccountingPeriodToast } from '@/composables/useAccountingPeriodToast'
import { useItemAccountingView } from '@/composables/useItemAccountingView'
import type { DraftPostingPreview, PostingRule } from '@/api/accounting'
import { detectAccrualPeriod, type AccrualPeriod } from '@/utils/accrualPeriod'
import { reverseChargeCodeForKind } from '@/utils/reverseChargeSupplyCode'
import ExtractionWarningText from '@/components/purchase/ExtractionWarningText.vue'
import VendorPicker from '@/components/purchase/VendorPicker.vue'
import ClientFormModal from '@/components/modals/ClientFormModal.vue'
import ClientRegistryCheck from '@/components/clients/ClientRegistryCheck.vue'
import InfoToggle from '@/components/ui/InfoToggle.vue'
import PartnerIdentityLine, { type PartnerIdentityPart } from '@/components/clients/PartnerIdentityLine.vue'
import PartnerFromCardDialog from '@/components/clients/PartnerFromCardDialog.vue'
import type { PartnerDocumentCheck } from '@/api/partnerIdentity'
import { paymentOrdersApi, type PaymentAccountVerified } from '@/api/paymentOrders'
import { clientsApi, type Client } from '@/api/clients'
import PdfDropzone from '@/components/purchase/PdfDropzone.vue'
import CapturePhotoButton from '@/components/upload/CapturePhotoButton.vue'
import PurchaseForceModeDialog from '@/components/purchase/PurchaseForceModeDialog.vue'
import DocumentPreviewSplit from '@/components/documents/DocumentPreviewSplit.vue'
import PaymentCurrencyBlock from '@/components/purchase/PaymentCurrencyBlock.vue'
import ExchangeRateInput from '@/components/purchase/ExchangeRateInput.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { btnFilled, btnFilledSm, btnIconSm, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formControl, formInput } from '@/components/ui/formStyles'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useSupplierSwitch } from '@/composables/useSupplierSwitch'
import { canSaveToCompanyFolder, pdfFileName, savePdfToCompanyFolder } from '@/composables/useCompanyPdfSave'
import { appIsoDate } from '@/utils/date'
import { useSidePreview } from '@/composables/useSidePreview'
import DateInput from '@/components/ui/DateInput.vue'
import DimensionFields from '@/components/dimensions/DimensionFields.vue'
import ItemDimensionsToggle from '@/components/dimensions/ItemDimensionsToggle.vue'
import NumberSeriesSelect from '@/components/numberSeries/NumberSeriesSelect.vue'
import { useDocumentDimensions } from '@/composables/useDocumentDimensions'
import { useDimensions } from '@/composables/useDimensions'
import DurationInput from '@/components/ui/DurationInput.vue'
import { useListNavigation } from '@/composables/useListNavigation'
import { isPreciseUnitPrice, isTimeItem, itemAmount, itemQuantity, timeItemTotals, unitPriceForAmount, validateDurationInputs } from '@/utils/timeBilling'
import ConvertToTextItem from '@/components/invoice/ConvertToTextItem.vue'
import { amountItems, blankTextItem, canConvertToTextItem, isTextItem, textItemPayload } from '@/utils/invoiceTextRow'

const route = useRoute()
const router = useRouter()
const { t, locale } = useI18n()
const toast = useToast()
const pageId = useId()
const paneDom = usePaneDom()
const { blockDemoMutation } = useDemoMode()
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const supplierSwitch = useSupplierSwitch()

// Chrome/Edge: dialog Uložit jako ve složce, kam se naposledy ukládalo PDF této firmy
// (#104). Jinde odkaz stáhne PDF jako dřív.
async function downloadPdfToCompanyFolder(event: MouseEvent, id: number, number: string | null | undefined) {
  if (!canSaveToCompanyFolder()) return
  event.preventDefault()
  try {
    const result = await savePdfToCompanyFolder(
      purchaseInvoicesApi.pdfUrl(id),
      pdfFileName(number, `doklad-${id}`),
      supplierStore.currentSupplierId,
    )
    if (result === 'saved') toast.success(t('common.pdf_saved_to_folder'))
    if (result === 'unsupported') window.open(purchaseInvoicesApi.pdfUrl(id), '_blank')
  } catch {
    toast.error(t('common.pdf_save_failed'))
  }
}

/** Volby formy úhrady — pořadí a doména ze sdíleného API typu (migrace 1128). */
const paymentMethodOptions = PAYMENT_METHODS

// Hotovostní vyrovnání (migrace 1327): u formy úhrady „Hotově" nabídneme pokladnu a
// backend z ní při přijetí dokladu vyrobí zaúčtovaný výdajový pokladní doklad.
// Jen KORUNOVÉ pokladny — úhradu faktury z valutové pokladny CashDocumentService
// odmítá, takže nabízet ji by znamenalo nabízet chybu. Klientská role do pokladny
// nevidí, tak se u ní volba vůbec nezobrazí.
const cashRegisters = ref<CashRegister[]>([])
const showCashSettlement = computed(() => form.value.payment_method === 'cash' && !auth.isClientRole)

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
 * nic k úhradě) — hlásí se jen s důvodem, ať uživatel nečeká doklad, který nevznikl.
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

// Sklad (Epic SKLAD) — na řádku přijaté faktury jen volitelná vazba na skladovou kartu.
// Na rozdíl od vydané faktury BEZ skladu (warehouse) a bez náhledu dostupnosti.
const stockEnabled = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.stock_enabled === true)
const directConsumptionCards = ref(new Set<number>())
function canSelectDirectConsumption(item: PurchaseInvoiceItem): boolean {
  return !!item.stock_direct_consumption || (form.value.document_kind === 'invoice' && item.stock_item_id != null
    && !item.purchase_order_line_id && !item.advance_purchase_invoice_id && directConsumptionCards.value.has(item.stock_item_id))
}

// Per-řádek stav dropdownu (remote hledání) — klíčováno indexem; efemérní.
// Vybraný LABEL držíme podle stock_item_id (stabilní přes removeItem), ne podle indexu.
const stockRowOptions = reactive<Record<number, { value: number; label: string; secondary?: string }[]>>({})
const stockRowLoading = reactive<Record<number, boolean>>({})
const stockOptionById = reactive<Record<number, { value: number; label: string; secondary?: string }>>({})
const stockItemsCache = new Map<number, StockItemSearchResult>()

/** Vybraná option pro daný řádek — dle stock_item_id (stabilní přes reorder/smazání). */
function stockSelectedFor(it: PurchaseInvoiceItem): { value: number; label: string; secondary?: string } | null {
  return it.stock_item_id != null ? (stockOptionById[it.stock_item_id] ?? null) : null
}

async function onStockSearch(rowIndex: number, q: string) {
  stockRowLoading[rowIndex] = true
  try {
    const res = await stockApi.searchItems(q, 30)
    for (const r of res) stockItemsCache.set(r.id, r)
    stockRowOptions[rowIndex] = res.map(r => ({ value: r.id, label: `${r.sku} - ${r.name}`, secondary: r.unit }))
  } catch {
    stockRowOptions[rowIndex] = []
  } finally {
    stockRowLoading[rowIndex] = false
  }
}

function onStockSelect(rowIndex: number, itemId: number | null) {
  const it = form.value.items[rowIndex]
  if (!it) return
  if (it.stock_item_id !== itemId) it.stock_direct_consumption = false
  it.stock_item_id = itemId
  onItemUnitChange(it)
  if (itemId === null) return
  const si = stockItemsCache.get(itemId)
  if (si) {
    stockOptionById[si.id] = { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit }
    // Sloučené pole (popis = combobox): výběr karty popis přepíše názvem — dosavadní text byl
    // vyhledávací dotaz. Řádek jde dál libovolně přepsat ručně (volný text zůstává první občan).
    it.description = si.name
    if (si.unit) it.unit = si.unit
  }
}

function onItemUnitChange(item: PurchaseInvoiceItem): void {
  if (!isTimeItem(item)) item.duration_minutes = null
}

/** Edit mode: naplní label (SKU — název) z joined polí načtené faktury (stock_sku/stock_name). */
function hydrateStockSelections() {
  if (!stockEnabled.value) return
  for (const it of form.value.items) {
    if (it.stock_item_id != null && it.stock_sku) {
      stockOptionById[it.stock_item_id] = {
        value: it.stock_item_id,
        label: `${it.stock_sku} - ${it.stock_name ?? ''}`.trim(),
      }
    }
  }
}

const isEdit = computed(() => route.params.id !== undefined && route.params.id !== 'new')
const invoiceId = computed(() => (isEdit.value ? Number(route.params.id) : null))
// Editor otevřený z detailu, na který se přišlo ze seznamu, drží jeho kontext: odkaz zpět
// vede na seznam se stejnými filtry a volba „Po uložení otevřít další doklad" pokračuje
// dalším dokladem seznamu. Šipky ani klávesy [ ] tu nejsou, odchod by zahodil neuložené změny.
const listNav = useListNavigation({
  kind: 'purchase-invoices',
  currentId: () => invoiceId.value ?? 0,
  detailRoute: id => ({ name: 'purchase-invoice-detail', params: { id } }),
  fetchPage: async (params, page) => {
    const result = await purchaseInvoicesApi.listGrouped({ ...(params as Parameters<typeof purchaseInvoicesApi.listGrouped>[0]), page })
    return { ids: result.data.flatMap(g => g.invoices.map(inv => inv.id)), pages: result.meta.pages ?? 1 }
  },
  scope: () => supplierStore.currentSupplierId,
  hotkeysEnabled: () => false,
})
const listPath = computed(() => listNav.listPath.value ?? '/purchase-invoices')
const openNextAvailable = computed(() => isEdit.value && listNav.active.value && listNav.hasNext.value)
const OPEN_NEXT_STORAGE_KEY = `myinvoice.purchase-invoice-editor.open-next.${auth.user?.id ?? 0}`
function readOpenNextPref(): boolean {
  try { return localStorage.getItem(OPEN_NEXT_STORAGE_KEY) === '1' } catch { return false }
}
const openNextAfterSave = ref(readOpenNextPref())
/** Stav načteného dokladu (null = nový koncept). */
const loadedStatus = ref<string | null>(null)
const approvalFlow = usePurchaseApprovalCount(true)
const saveForApproval = computed(() => approvalFlow.managedEnabled.value && (!loadedStatus.value || loadedStatus.value === 'draft'))
watch(openNextAfterSave, value => {
  try {
    if (value) localStorage.setItem(OPEN_NEXT_STORAGE_KEY, '1')
    else localStorage.removeItem(OPEN_NEXT_STORAGE_KEY)
  } catch { /* soukromý režim: volba platí jen do zavření */ }
})
/** Koncept, který smí uživatel upravit, pokračuje v editoru, ostatní doklady v detailu. */
async function nextDocumentRoute(id: number) {
  const next = await purchaseInvoicesApi.get(id)
  const editable = next.status === 'draft' && auth.canWrite('purchase_invoices')
    && !(auth.isClientRole && next.locked?.is_locked)
  return { name: editable ? 'purchase-invoice-edit' : 'purchase-invoice-detail', params: { id } }
}
/** Po uložení: další doklad seznamu, nebo false (pak zůstane detail uloženého dokladu). */
async function openNextAfterSaveIfWanted(): Promise<boolean> {
  if (!openNextAfterSave.value || !isEdit.value || !listNav.active.value) return false
  const hadNext = listNav.hasNext.value
  if (hadNext && await listNav.next(nextDocumentRoute)) return true
  if (!hadNext) toast.info(t('purchase_invoice.actions.open_next_last'))
  return false
}
const submissionId = computed(() => {
  if (isEdit.value) return null
  const value = Number(route.query.submission_id)
  return Number.isInteger(value) && value > 0 ? value : null
})
const submission = ref<PurchaseInvoiceSubmission | null>(null)
const submissionCanPreviewInline = computed(() =>
  submission.value?.doc_type === 'pdf' || submission.value?.doc_type === 'image',
)

const loaded = ref(false)
const submitting = ref(false)
const error = ref('')
const fieldErrors = ref<Record<string, string[]>>({})

const vatRates = ref<VatRate[]>([])
const currencies = ref<Currency[]>([])
const units = ref<Unit[]>([])
const expenseCategories = ref<ExpenseCategory[]>([])
// Zakázky (issue #29). Na přijaté straně se NEfiltrují dle protistrany — akce má víc
// dodavatelů i víc odběratelů, takže vazba na klienta zakázky by picker vyprázdnila.
const projects = ref<Project[]>([])
const aiPostingSuggestion = ref<AiPostingSuggestion | null>(null)
const aiSuggestionSaving = ref(false)

// §DM — návrhy druhu nákladu, klíčované id ULOŽENÉ položky (nové řádky návrh nemají,
// dokud se doklad neuloží; BE je počítá nad DB). Read-only: `expense_kind` zapisuje
// výhradně uživatel kliknutím na „Použít", nikdy se neaplikují samy.
const expenseSuggestions = ref<Record<number, ExpenseKindSuggestion>>({})
/** Ručně zavřené návrhy — jen pro tuhle relaci editoru, nic se neukládá. */
const dismissedSuggestions = ref<Set<number>>(new Set())
// „Účet jako minule": deterministický návrh z dříve zaúčtovaných dokladů dodavatele (bez AI).
const vendorHistory = ref<VendorPostingHistory | null>(null)
const vendorHistoryVendorId = ref<number | null>(null)
const vendorHistoryDismissed = ref(false)
const defaultExpenseAccount = ref('518')
const vatClassifications = ref<VatClassification[]>([])
// Plátcovství firmy k datu dokladu: u uloženého dokladu k nezměněnému datu ze serveru
// (vat_treatment.tenant_is_vat_payer), jinak dnešní stav firmy.
const loadedTenantVat = ref<{ date: string; isVatPayer: boolean } | null>(null)
const tenantIsVatPayer = computed(() => {
  const loaded = loadedTenantVat.value
  if (loaded && loaded.date === (form.value.tax_date || form.value.issue_date)) return loaded.isVatPayer
  return supplierStore.currentSupplier?.is_vat_payer ?? true
})
// Neplátce ani identifikovaná osoba tuzemskou daň neodpočítá: kódy odpočtu (40, 41 …)
// v nabídce Členění DPH skryjeme. Kód, který doklad už nese, zůstane, ať výběr nezmizí.
const vatClassificationOptions = computed(() => {
  if (tenantIsVatPayer.value) return vatClassifications.value
  const used = new Set([form.value.vat_classification_code, ...form.value.items.map(i => i.vat_classification_code)])
  return vatClassifications.value.filter(vc => used.has(vc.code) || !isClaimCode(vc.code, vatClassifications.value))
})
const accountingAccounts = ref<ChartAccount[]>([])
const expenseAccounts = computed(() => purchaseExpenseAccountOptions(accountingAccounts.value))
const assetAccounts = computed(() => purchaseExpenseAccountOptions(accountingAccounts.value, 'fixed_asset'))
const accountsForExpenseKind = (kind?: ExpenseKind | null) => kind === 'fixed_asset' ? assetAccounts.value : expenseAccounts.value

// Uložený stav data přijetí (issue #9). Backend překlápí `received_at_source` na 'manual'
// jen při SKUTEČNÉ změně pole — bez těchhle dvou hodnot by editor neuměl předpovědět,
// jestli datum přijetí po uložení do období odpočtu vstoupí, nebo zůstane jen otiskem importu.
const savedReceivedAt = ref<string | null>(null)
const savedReceivedAtSource = ref<'manual' | 'import' | null>(null)

// Firma → Dimenze — hlavička a položky; ukládají se až po uložení dokladu.
const docDims = useDocumentDimensions('purchase-invoices')
const dimensionCatalog = useDimensions()

const today = appIsoDate()
const copyFrom = computed(() => isEdit.value ? undefined : documentCloneSource(route.query.copy_from))
const cloneReady = ref(false)

const form = ref<{
  vendor_id: number | null
  vendor_invoice_number: string
  varsymbol: string
  document_kind: PurchaseDocumentKind
  issue_date: string
  tax_date: string
  /** Datum dodání z dokladu — evidenční vstup § 25 ZDPH, ne DUZP (migrace 1785). */
  delivery_date: string
  due_date: string
  received_at: string
  currency_id: number | null
  exchange_rate: number | null
  exchange_rate_date: string
  exchange_rate_source: ExchangeRateSource
  reverse_charge: boolean
  prices_include_vat: boolean
  vendor_is_vat_payer: boolean
  is_fixed_asset: boolean
  vat_deduction: VatDeduction
  vat_deduction_percent: number
  stock_vat_reduced?: boolean
  tax_deductible: boolean
  language: 'cs' | 'en'
  note_above_items: string
  note_below_items: string
  payment_account_number: string
  payment_bank_code: string
  payment_iban: string
  payment_bic: string
  payment_variable_symbol: string
  payment_method: PaymentMethod
  cash_register_id: number | null
  advance_paid_amount: number
  advance_overpayment: boolean
  rounding: number
  payment_currency_id: number | null
  payment_exchange_rate: number | null
  paid_amount_payment_ccy: number | null
  paid_amount_invoice_ccy: number | null
  exchange_diff_base: number | null
  expense_category_id: number | null
  project_id: number | null
  vat_classification_code: string | null
  parent_purchase_invoice_id: number | null
  items: PurchaseInvoiceItem[]
}>({
  vendor_id: null,
  vendor_invoice_number: '',
  varsymbol: '',
  document_kind: 'invoice',
  issue_date: today,
  tax_date: today,
  // Prázdné = neuvedeno; nedoplňuje se dnešek, aby § 25 nepočítal z odhadu.
  delivery_date: '',
  due_date: today,
  received_at: today,
  currency_id: null,
  exchange_rate: null,
  exchange_rate_date: today,
  exchange_rate_source: 'cnb',
  reverse_charge: false,
  prices_include_vat: false,
  vendor_is_vat_payer: true,
  is_fixed_asset: false,
  vat_deduction: 'full',
  vat_deduction_percent: 100,
  tax_deductible: true,
  language: 'cs',
  note_above_items: '',
  note_below_items: '',
  payment_account_number: '',
  payment_bank_code: '',
  payment_iban: '',
  payment_bic: '',
  payment_variable_symbol: '',
  payment_method: 'bank_transfer',
  cash_register_id: null,
  advance_paid_amount: 0,
  advance_overpayment: false,
  rounding: 0,
  payment_currency_id: null,
  payment_exchange_rate: null,
  paid_amount_payment_ccy: null,
  paid_amount_invoice_ccy: null,
  exchange_diff_base: null,
  expense_category_id: null,
  project_id: null,
  vat_classification_code: null,
  parent_purchase_invoice_id: null,
  items: [],
})
const canLoadDirectConsumption = computed(() => stockEnabled.value && !auth.isClientRole
  && auth.canRead('accounting') && auth.canRead('stock') && supplierStore.currentSupplier?.accounting_mode === 'double_entry'
  && form.value.items.some(item => item.stock_item_id != null))
const loadedAdvanceAmount = ref(0)
watch(() => [canLoadDirectConsumption.value, supplierStore.currentSupplierId, form.value.tax_date || form.value.issue_date] as const,
  async ([enabled, supplier, date], _old, onCleanup) => {
    directConsumptionCards.value = new Set()
    if (!enabled || !supplier || !/^\d{4}-\d{2}-\d{2}$/.test(date)) return
    const controller = new AbortController()
    onCleanup(() => controller.abort())
    try {
      const { data } = await scopedApi.get<{ rules: { stock_item_id: number }[] }>('/stock/direct-consumption', {
        headers: { 'X-Supplier-Id': String(supplier) }, params: { date }, signal: controller.signal,
      })
      if (!controller.signal.aborted) directConsumptionCards.value = new Set(data.rules.map(rule => Number(rule.stock_item_id)))
    } catch {}
  }, { immediate: true })


// Vazba na jiný přijatý doklad přes parent_purchase_invoice_id:
//  • dobropis (credit_note) → opravovaná běžná faktura téhož dodavatele (migrace 1096),
//  • DDKP (tax_document, daňový doklad k platbě §28 ZDPH) → uhrazená záloha téhož dodavatele.
// Vrací druh dokladu, mezi jehož kandidáty se vybírá (null = doklad se neváže).
const parentLinkKind = computed<'invoice' | 'advance' | null>(() => {
  if (form.value.document_kind === 'credit_note') return 'invoice'
  if (form.value.document_kind === 'tax_document') return 'advance'
  return null
})

const parentCandidates = ref<PurchaseInvoiceListItem[]>([])
const parentCandidatesLoading = ref(false)

async function loadParentCandidates() {
  const targetKind = parentLinkKind.value
  if (!targetKind || !form.value.vendor_id) {
    parentCandidates.value = []
    return
  }
  parentCandidatesLoading.value = true
  try {
    const res = await purchaseInvoicesApi.listGrouped({
      vendor_id: form.value.vendor_id,
      document_kind: targetKind,
      per_page: 200,
    })
    // Vlastní doklad (kdyby náhodou prošel filtrem) i storna vynech.
    parentCandidates.value = res.data
      .flatMap(g => g.invoices)
      .filter(inv => inv.id !== invoiceId.value && inv.status !== 'cancelled')
  } catch {
    parentCandidates.value = []
  } finally {
    parentCandidatesLoading.value = false
  }
}

// Přenačti kandidáty při změně druhu dokladu / dodavatele; při přepnutí na druh bez
// vazby ji vyčisti, a při přepnutí mezi dobropisem ⇄ DDKP taky (faktura vs. záloha nesedí).
watch(
  () => [form.value.document_kind, form.value.vendor_id] as const,
  ([kind], [prevKind]) => {
    if (kind !== 'credit_note' && kind !== 'tax_document') {
      form.value.parent_purchase_invoice_id = null
      parentCandidates.value = []
      return
    }
    if (prevKind !== kind && (prevKind === 'credit_note' || prevKind === 'tax_document')) {
      form.value.parent_purchase_invoice_id = null
    }
    void loadParentCandidates()
  },
)

// Vyúčtování poskytnuté zálohy konečnou fakturou. U uloženého dokladu se vazba zakládá
// a ruší hned (link-advance, stejně jako v detailu), u nového se pošle s uložením.
// Záloha s DDKP se odečítá označenými odpočtovými řádky se základem a daní DDKP
// („Doplnit odpočet zálohy z DDKP"), jinak by se DPH zálohy uplatnila podruhé.
// Konečná faktura může vyúčtovat víc záloh téhož dodavatele; odpočtové řádky se vkládají
// za každou zálohu zvlášť a nesou id své zálohy. Záloha bez DDKP se odečte v hlavičce.
// Zálohu s DDKP může odečítat víc konečných faktur postupně: faktura odečte zadanou část
// (výchozí zbytek zálohy, nejvýš částka faktury), řádky po sazbách spočítá server.
const linkedAdvances = ref<PurchaseInvoiceBrief[]>([])
const advancePickerOpen = ref(false)
const advanceBusy = ref(false)
const advanceDeductionInfo = ref<Record<number, PurchaseAdvanceDeduction>>({})
const advanceDeductionAmount = ref<Record<number, number | null>>({})
const advanceLinkDisabledReason = computed(() =>
  !form.value.vendor_id || !form.value.currency_id ? t('purchase_invoice.advance_deduction.pick_vendor') : null)
let autoAddAdvanceDeduction = route.query.advance_deduction === '1'

function advanceLabel(a: PurchaseInvoiceBrief): string {
  return a.varsymbol || a.vendor_invoice_number || ('#' + a.id)
}
function hasAdvanceDeductionLine(advanceId: number): boolean {
  return form.value.items.some(it => it.advance_purchase_invoice_id === advanceId)
}
function advanceHasDdkp(advanceId: number): boolean {
  return deductsByLines(advanceDeductionInfo.value[advanceId])
}
function advanceDeductionExhausted(advanceId: number): boolean {
  return deductionExhausted(advanceDeductionInfo.value[advanceId])
}
const advancesMissingDeduction = computed(() =>
  linkedAdvances.value.filter(a => advanceHasDdkp(a.id) && !hasAdvanceDeductionLine(a.id) && !advanceDeductionExhausted(a.id)))

// Odečítaná částka zálohy: zadaná uživatelem, jinak zbytek zálohy nejvýš do částky faktury
// (u vyúčtování s přeplatkem celý zbytek).
function deductionAmountFor(advanceId: number): number {
  const typed = advanceDeductionAmount.value[advanceId]
  return typed !== null && typed !== undefined
    ? Number(typed)
    : defaultDeductionAmount(advanceDeductionInfo.value[advanceId], totals.value.with_vat, form.value.advance_overpayment)
}
function advancePartial(advanceId: number): boolean {
  return partialDeduction(advanceDeductionInfo.value[advanceId])
}
// Volba „vyúčtování s přeplatkem" má smysl jen u záloh odečítaných řádky po částech.
const advanceOverpaymentAvailable = computed(() => linkedAdvances.value.some(a => advancePartial(a.id)))

watch(() => linkedAdvances.value.map(a => a.id).join(','), async () => {
  const ids = linkedAdvances.value.map(a => a.id)
  const known = advanceDeductionInfo.value
  const next: Record<number, PurchaseAdvanceDeduction> = {}
  for (const id of ids) if (known[id]) next[id] = known[id]
  const missing = ids.filter(id => !next[id])
  try {
    const loaded = await Promise.all(missing.map(id => purchaseInvoicesApi.advanceDeduction(id, { final_id: invoiceId.value })))
    missing.forEach((id, i) => { next[id] = loaded[i] })
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
  advanceDeductionInfo.value = next
  if (autoAddAdvanceDeduction && ids.length > 0) await addAllAdvanceDeductionLines()
  if (ids.length > 0) autoAddAdvanceDeduction = false
})

// Nový doklad: jiný dodavatel, měna nebo druh dokladu vybrané zálohy ruší (vazba by neprošla).
watch(() => [form.value.vendor_id, form.value.currency_id, form.value.document_kind] as const, () => {
  if (invoiceId.value === null) linkedAdvances.value = []
})

async function loadAdvanceCandidates(): Promise<PurchaseInvoiceBrief[]> {
  if (invoiceId.value !== null) return purchaseInvoicesApi.advanceCandidates(invoiceId.value)
  if (!form.value.vendor_id || !form.value.currency_id) return []
  const candidates = await purchaseInvoicesApi.newInvoiceAdvanceCandidates({
    vendor_id: form.value.vendor_id,
    currency_id: form.value.currency_id,
    total: totals.value.with_vat,
  })
  const picked = new Set(linkedAdvances.value.map(a => a.id))
  return candidates.filter(c => !picked.has(c.id))
}

function applyLinkedAdvances(inv: PurchaseInvoice) {
  linkedAdvances.value = inv.linked_advances ?? (inv.linked_advance ? [inv.linked_advance] : [])
  form.value.advance_paid_amount = inv.advance_paid_amount
  loadedAdvanceAmount.value = inv.advance_paid_amount
}

async function pickAdvance(advanceId: number, candidate: PurchaseInvoiceBrief) {
  if (invoiceId.value === null) {
    if (!linkedAdvances.value.some(a => a.id === advanceId)) linkedAdvances.value = [...linkedAdvances.value, candidate]
    advancePickerOpen.value = false
    return
  }
  advanceBusy.value = true
  try {
    const append = linkedAdvances.value.length > 0
    const inv = await purchaseInvoicesApi.linkAdvance(invoiceId.value, advanceId, append ? { append: true } : undefined)
    applyLinkedAdvances(inv)
    advancePickerOpen.value = false
    toast.success(t('purchase_invoice.advance_link.linked'))
    if (inv._warnings?.includes('advance_settlement_stale')) toast.warning(t('purchase_invoice.warning.advance_settlement_stale'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    advanceBusy.value = false
  }
}

async function unlinkAdvanceInEditor(advance: PurchaseInvoiceBrief) {
  if (advanceBusy.value) return
  if (!confirm(t('purchase_invoice.advance_link.unlink_one_confirm', { advance: advanceLabel(advance) }))) return
  if (invoiceId.value === null) {
    linkedAdvances.value = linkedAdvances.value.filter(a => a.id !== advance.id)
    return
  }
  advanceBusy.value = true
  try {
    const inv = await purchaseInvoicesApi.unlinkAdvance(invoiceId.value, advance.id)
    applyLinkedAdvances(inv)
    toast.success(t('purchase_invoice.advance_link.unlinked_one'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    advanceBusy.value = false
  }
}

async function addAllAdvanceDeductionLines() {
  for (const advance of [...advancesMissingDeduction.value]) await addAdvanceDeductionLines(advance)
}

// Odpočtový řádek za každý DDKP (při postupném čerpání za sazbu): základ a daň se znaménkem
// minus. Hlavička tuto zálohu pak neodečítá (server Uhrazenou zálohu u odečtené zálohy
// nepočítá); zálohy bez DDKP v hlavičce zůstávají.
async function addAdvanceDeductionLines(advance: PurchaseInvoiceBrief) {
  const info = advanceDeductionInfo.value[advance.id]
  if (!info || hasAdvanceDeductionLine(advance.id) || deductionExhausted(info)) return
  const amount = deductionAmountFor(advance.id)
  if (!deductionAmountValid(info, amount)) {
    toast.error(t('purchase_invoice.advance_deduction.amount_invalid', { remaining: formatMoney(info.remaining, advance.currency) }))
    return
  }
  const invoiceTotal = totals.value.with_vat
  if (deductionExceedsInvoice(info, amount, invoiceTotal, form.value.advance_overpayment)) {
    toast.error(t('purchase_invoice.advance_deduction.amount_over_invoice', { total: formatMoney(invoiceTotal, advance.currency) }))
    return
  }
  let lines = info.lines
  if (!cachedLinesCover(info, amount)) {
    try {
      lines = (await purchaseInvoicesApi.advanceDeduction(advance.id, {
        final_id: invoiceId.value, amount, invoice_total: invoiceTotal, overpayment: form.value.advance_overpayment,
      })).lines
    } catch (e) {
      toast.error(apiErrorMessage(e))
      return
    }
  }
  if (lines.length === 0 || hasAdvanceDeductionLine(advance.id)) return
  const unit = units.value.find(u => u.is_default)?.code || 'ks'
  for (const line of lines) {
    form.value.items.push({
      description: line.opening_balance
        ? t('purchase_invoice.advance_deduction.line_description_opening', { number: advanceLabel(advance) })
        : t('purchase_invoice.advance_deduction.line_description', { number: line.tax_document_number }),
      quantity: 1,
      duration_minutes: null,
      unit,
      unit_price_without_vat: form.value.prices_include_vat ? line.gross : line.base,
      vat_rate_id: line.vat_rate_id,
      order_index: form.value.items.length,
      expense_kind: null,
      expense_account_code: null,
      vat_classification_code: line.vat_classification_code,
      counter_account_code: null,
      posting_rule_key: null,
      accrual_from: null,
      accrual_to: null,
      stock_item_id: null,
      advance_purchase_invoice_id: advance.id,
    })
  }
  const headerOnly = linkedAdvances.value.some(a => !hasAdvanceDeductionLine(a.id))
  const current = Number(form.value.advance_paid_amount) || 0
  form.value.advance_paid_amount = headerOnly
    ? Math.max(0, Math.round((current - Number(advance.total_with_vat)) * 100) / 100)
    : 0
}

// PDF state
const existingPdf = ref<{ path: string; hash: string; size: number; name: string; uploadedAt: string } | null>(null)
// Výchozí stav z Předvoleb zobrazení, sdílená volba s detailem dokladu. FR5 (audit 2026-08) — u konceptu
// z AI extrakce (source_format mimo isdoc/isdocx) ho `populate()` otevře, ať má uživatel
// originál rovnou na očích při kontrole vytěžených dat (viz komentář u `structuredSource`
// v populate()). Stejně tak předaný doklad z fronty; uloženou volbu to nemění.
const pdfPreview = useSidePreview('purchase_invoices')
const pdfPreviewOpen = pdfPreview.open
const pdfInlineUrl = computed(() => invoiceId.value
  ? `${purchaseInvoicesApi.pdfUrl(invoiceId.value, true)}#view=FitH`
  : '')
const pdfUploading = ref(false)
const handoffUploading = ref(false)
const dropzoneVisible = ref(true)
// Telefon: místo plochy „přetáhněte sem" dvě velká tlačítka; výběr souboru jde přes
// skrytý input dropzóny, aby zůstala stejná validace i ořez fotek.
const isPhone = useIsPhone()
const newPdfDropzone = ref<InstanceType<typeof PdfDropzone> | null>(null)
const replacePdfDropzone = ref<InstanceType<typeof PdfDropzone> | null>(null)
function pickDropzoneFile(dropzone: InstanceType<typeof PdfDropzone> | null) {
  if (pdfUploading.value) return
  const root = dropzone?.$el as HTMLElement | undefined
  root?.querySelector<HTMLInputElement>('input[type="file"]')?.click()
}

// Náhled PDF/obrázku připraveného k nahrání u NOVÉ faktury (ještě není na serveru).
// Soubor držíme jen v paměti prohlížeče (File), náhled tvoříme přes blob: URL —
// žádný server round-trip není potřeba. URL musíme po výměně/zrušení uvolnit (revoke),
// jinak by blob zůstal viset v paměti.
const pendingPdfUrl = ref<string | null>(null)
const pendingPdfFile = ref<File | null>(null)
// Předání účetní řídí právo `documents.submit` (klient i interní role). Superadmin ho má
// implicitně, ale doklady zakládá sám, nabídka předání by mu jen překážela.
const canSubmitDocuments = computed(() =>
  !auth.isSuperadmin && auth.canWrite('documents.submit'),
)
const canHandoffPendingDocument = computed(() =>
  canSubmitDocuments.value && pendingPdfFile.value !== null,
)
function setPendingPdfUrl(file: File | null) {
  if (pendingPdfUrl.value) {
    URL.revokeObjectURL(pendingPdfUrl.value)
    pendingPdfUrl.value = null
  }
  if (file) pendingPdfUrl.value = URL.createObjectURL(file)
}
const pendingPdfIsImage = computed(() => !!pendingPdfFile.value?.type.startsWith('image/'))
onBeforeUnmount(() => setPendingPdfUrl(null))

// Co náhled ukazuje: předaný doklad z fronty, uložený originál, nebo soubor v paměti.
const originalPreview = computed<{ src: string; name: string; docType: string } | null>(() => {
  const handedOver = submission.value
  if (handedOver && submissionCanPreviewInline.value) {
    return {
      src: purchaseInvoiceSubmissionsApi.previewUrl(handedOver.id),
      name: handedOver.original_name,
      docType: handedOver.doc_type ?? 'pdf',
    }
  }
  if (existingPdf.value && invoiceId.value) {
    return { src: pdfInlineUrl.value, name: existingPdf.value.name, docType: 'pdf' }
  }
  if (pendingPdfUrl.value && pendingPdfFile.value) {
    return { src: pendingPdfUrl.value, name: pendingPdfFile.value.name, docType: pendingPdfIsImage.value ? 'image' : 'pdf' }
  }
  return null
})

// Diagnostické varování z AI extrakce (např. mezisoučty čteny jako items).
// Backend sets via PurchaseInvoiceRepository::setExtractionWarning po sanity-check.
const extractionWarning = ref<string | null>(null)
const extractionReview = ref<ExtractionReview | null>(null)
const dismissingWarning = ref(false)

// Návrh druhu nákladu z AI extrakce pro řádek (klíčem je order_index z uloženého dokladu).
// Řádek s návrhem a bez zvoleného druhu je orámovaný červeně, dokud ho uživatel nevyřeší.
function aiProposalFor(it: { order_index?: number }): ExtractionExpenseKindProposal | undefined {
  if (!extractionWarning.value || it.order_index === undefined) return undefined
  return extractionReview.value?.expense_kinds?.find(p => p.order_index === it.order_index)
}
function needsKindAttention(it: { order_index?: number; expense_kind?: ExpenseKind | null }): boolean {
  return !!aiProposalFor(it) && !it.expense_kind
}

async function dismissWarning(section?: string) {
  const invId = Number(route.params.id)
  if (!invId || dismissingWarning.value) return
  dismissingWarning.value = true
  try {
    const inv = await purchaseInvoicesApi.dismissExtractionWarning(invId, section)
    extractionWarning.value = inv.extraction_warning ?? null
    extractionReview.value = inv.extraction_review ?? null
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    dismissingWarning.value = false
  }
}

// === Default vendor currency on selection ===
const windowVendor = ref<{ id: number; name: string } | null>(null)
function onVendorSelected(v: any) {
  windowVendor.value = v ? { id: Number(v.id), name: v.company_name } : null
  if (v && !isEdit.value) {
    // Pre-fill default currency from vendor.currency_default_id if available
    if (v.currency_default_id && form.value.currency_id === null) {
      form.value.currency_id = v.currency_default_id
    }
    if (v.language && !form.value.language) {
      form.value.language = v.language
    }
    // Pre-fill výchozí kategorie nákladu z dodavatele, pokud uživatel ještě nevybral jinou.
    if (v.default_expense_category_id && form.value.expense_category_id === null) {
      form.value.expense_category_id = v.default_expense_category_id
    }
  }
  // Změna dodavatele → online ověř plátcovství DPH (ARES/VIES) a u neplátce vynuť
  // vat_deduction='none'.
  if (v && v.id) fetchVendorVatStatus(Number(v.id), true)
}

// === Plátcovství DPH dodavatele (online ARES/VIES) ===
const vendorVatStatusLoading = ref(false)

/**
 * enforce=true (změna dodavatele / ruční přepnutí checkboxu) → u neplátce vynutí
 * vat_deduction='none'. enforce=false (načtení existující faktury) →
 * jen nastaví příznak pro checkbox, NEpřepisuje uloženou volbu.
 */
function applyVendorVatStatus(isVatPayer: boolean, enforce: boolean) {
  form.value.vendor_is_vat_payer = isVatPayer
  if (enforce && !isVatPayer) {
    form.value.vat_deduction = 'none'
  }
}

async function fetchVendorVatStatus(vendorId: number, enforce: boolean) {
  vendorVatStatusLoading.value = true
  try {
    const r = await clientsApi.getVatStatus(vendorId)
    applyVendorVatStatus(r.is_vat_payer, enforce)
  } catch {
    // ARES/VIES nedostupné — necháme dosavadní příznak beze změny.
  } finally {
    vendorVatStatusLoading.value = false
  }
}

// Ruční přepnutí checkboxu „Dodavatel je plátce DPH" → u neplátce zakázat odpočet.
function onVendorVatPayerToggle() {
  if (!form.value.vendor_is_vat_payer) {
    form.value.vat_deduction = 'none'
  }
}

// === Quick "New vendor" modal — vytvoří klienta s is_vendor=true, is_customer=false ===
const vendorModalOpen = ref(false)
const vendorPickerRef = ref<InstanceType<typeof VendorPicker> | null>(null)

// Karta dodavatele aktualizovaná z ARES/VIES: obnov popisek výběru a plátcovství
// na dokladu stejně jako při výběru dodavatele (neplátce ⇒ bez odpočtu).
function onVendorRegistryUpdated(client: Client, fields: string[]) {
  vendorPickerRef.value?.upsert(client)
  if (form.value.vendor_id !== client.id) return
  windowVendor.value = { id: client.id, name: client.company_name }
  if (fields.includes('is_vat_payer') && client.is_vat_payer !== undefined) {
    applyVendorVatStatus(client.is_vat_payer, true)
  }
}

async function onVendorCreated(client: Client) {
  form.value.vendor_id = client.id
  vendorModalOpen.value = false
  // Pre-fill defaults pokud má vendor currency/language
  onVendorSelected(client)
}

const currencyCode = computed(() => {
  if (!form.value.currency_id) return ''
  return currencies.value.find(c => c.id === form.value.currency_id)?.code ?? ''
})

const showExchangeRate = computed(() => currencyCode.value && currencyCode.value !== 'CZK')

/**
 * Dropdown options: pro purchase invoice nás zajímá jen ISO currency code, ne vendor's
 * bankovní účet. Currencies tabulka má v dropdown často redundantní entries
 * (CZK — Fio, CZK — KB, atd.) — pro výběr měny faktury vendora vyfiltrujeme
 * jen unikátní currency codes (preferujeme is_default=1 z každé skupiny).
 */
const currencyOptions = computed(() => {
  const byCode = new Map<string, Currency>()
  for (const c of currencies.value) {
    const existing = byCode.get(c.code)
    if (!existing || c.is_default) byCode.set(c.code, c)
  }
  return Array.from(byCode.values()).sort((a, b) => a.code.localeCompare(b.code))
})

// Quick add currency modal state
const showAddCurrency = ref(false)
const newCurrencyCode = ref('')
const addingCurrency = ref(false)
async function addCurrency() {
  const code = newCurrencyCode.value.trim().toUpperCase()
  if (!/^[A-Z]{3}$/.test(code)) {
    toast.error(t('purchase_invoice.validation.invalid_currency_iso'))
    return
  }
  if (currencies.value.some(c => c.code === code)) {
    toast.error(`Měna ${code} už existuje`)
    return
  }
  addingCurrency.value = true
  try {
    // Měna přidaná z editoru přijaté faktury slouží jen jako "měna dokladu" — nemáme v ní
    // bankovní účet, nepoužívá se pro vystavované faktury. Proto is_active=false
    // (skryje ji z dropdownů u vystavených). V editoru přijatých ji ukážeme s badgem.
    // Pokud user chce měnu aktivovat pro vystavené (mám v ní reálný bankovní účet),
    // přejde do Peníze → Bankovní účty (Měny + bankovní účty) a vyplní bankovní detaily + označí is_active=true.
    await settingsApi.createCurrency({
      code,
      label: `${code} — jen pro nákup`,
      symbol: code,
      name_cs: code,
      name_en: code,
      decimals: 2,
      is_active: false,
      is_default: false,
    })
    // Refresh list a vyber novou měnu — include_inactive=true protože nově přidaná
    // měna z editoru přijaté faktury má is_active=false (jen pro nákup).
    currencies.value = await codebooksApi.currencies(true)
    const newCcy = currencies.value.find(c => c.code === code)
    if (newCcy) form.value.currency_id = newCcy.id
    showAddCurrency.value = false
    newCurrencyCode.value = ''
    toast.success(`Měna ${code} přidána`)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    addingCurrency.value = false
  }
}

async function loadSubmissionOrigin(): Promise<void> {
  const requestedId = submissionId.value
  submission.value = null
  if (!requestedId) return
  try {
    const item = await purchaseInvoiceSubmissionsApi.get(requestedId)
    if (submissionId.value !== requestedId) return
    if (item.status !== 'submitted' || item.purchase_invoice_id !== null) {
      error.value = t('purchase_submissions.editor_origin_unavailable')
      return
    }
    submission.value = item
    if (submissionCanPreviewInline.value) pdfPreview.openTemporarily()
    if (item.document_kind_hint && item.document_kind_hint !== 'other') {
      form.value.document_kind = item.document_kind_hint
    }
    // Středisko zvolené při nahrání je ruční volba — výchozí dimenze dodavatele ho nepřebijí.
    // Hodnotu mezitím uzavřenou vynecháme (jako backend), uložení by ji odmítlo.
    if (item.dimensions && Object.keys(item.dimensions).length && dimensionCatalog.enabled.value) {
      await dimensionCatalog.load().catch(() => undefined)
      const active = Object.fromEntries(Object.entries(item.dimensions)
        .filter(([, valueId]) => dimensionCatalog.valueById.value.get(valueId)?.is_active === true))
      docDims.header.value = { ...docDims.header.value, ...active }
    }
  } catch (e) {
    if (submissionId.value === requestedId) error.value = apiErrorMessage(e)
  }
}

onMounted(async () => {
  // Doklad i číselníky se načítají souběžně; doklad mimo koncept přesměruje na detail,
  // jakmile dorazí, bez čekání na číselníky. Naplnění formuláře počká na číselníky.
  const editId = isEdit.value ? invoiceId.value : null
  const invoiceRequest = editId ? fetchInvoiceForEdit(editId) : null
  const codebooksRequest = loadCodebooks()
  void loadCashRegisters()
  if (editId && invoiceRequest) {
    const inv = await invoiceRequest
    if (inv === 'redirected') return
    await codebooksRequest
    if (inv) applyLoadedInvoice(editId, inv)
  } else {
    await codebooksRequest
    if (currencies.value.length > 0 && form.value.currency_id === null) {
      // Default na CZK měnu pokud existuje
      const czk = currencies.value.find(c => c.code === 'CZK')
      if (czk) form.value.currency_id = czk.id
    }
    if (copyFrom.value) {
      await loadClone(copyFrom.value)
      loaded.value = true
      return
    }
    await loadSubmissionOrigin()
    // Pre-fill vendor_id z ?vendor_id= (např. klik 'Nová přijatá faktura' v clientDetail)
    const qVendor = Number(route.query.vendor_id)
    if (!isNaN(qVendor) && qVendor > 0) {
      form.value.vendor_id = qVendor
      void fetchVendorVatStatus(qVendor, true)
    }
    // Default první prázdná položka pro nový draft (user feedback: UX, méně klikání).
    // Seed NEsmí schovat dropzone — jinak by upload PDF u nové faktury nikdy nebyl vidět.
    if (form.value.items.length === 0) {
      addItem(false)
    }
  }
  loaded.value = true
})

// Výchozí dimenze zakázky > dodavatele do prázdných typů hlavičky (i po vytěžení PDF/ISDOC).
docDims.watchDefaults(
  () => ({ client_id: form.value.vendor_id, project_id: form.value.project_id }),
  () => loaded.value,
  () => !isEdit.value,
)

watch(submissionId, (next, previous) => {
  if (!loaded.value || isEdit.value || next === previous) return
  void loadSubmissionOrigin()
})

async function loadClone(id: number) {
  try {
    const source = await purchaseInvoicesApi.clonePreview(id)
    windowVendor.value = { id: source.vendor_id, name: source.vendor_company_name ?? '' }
    Object.assign(form.value, {
      vendor_id: source.vendor_id,
      document_kind: source.document_kind ?? 'invoice',
      issue_date: source.issue_date,
      due_date: source.due_date,
      tax_date: '',
      received_at: '',
      currency_id: source.currency_id,
      exchange_rate_date: source.issue_date,
      reverse_charge: source.reverse_charge ?? false,
      prices_include_vat: source.prices_include_vat ?? false,
      vendor_is_vat_payer: source.vendor_is_vat_payer ?? true,
      is_fixed_asset: source.is_fixed_asset ?? false,
      vat_deduction: source.vat_deduction ?? 'full',
      vat_deduction_percent: source.vat_deduction_percent ?? 100,
      tax_deductible: source.tax_deductible ?? true,
      language: source.language ?? 'cs',
      note_above_items: source.note_above_items ?? '',
      note_below_items: source.note_below_items ?? '',
      payment_method: source.payment_method ?? 'bank_transfer',
      rounding: source.rounding ?? 0,
      expense_category_id: source.expense_category_id ?? null,
      project_id: source.project_id ?? null,
      vat_classification_code: source.vat_classification_code ?? null,
      items: source.items.map((item, index) => ({
        ...item,
        quantity: item.quantity ?? 0,
        unit: item.unit ?? '',
        unit_price_without_vat: item.unit_price_without_vat ?? 0,
        vat_rate_id: item.vat_rate_id ?? 0,
        order_index: index,
      })),
    })
    hydrateStockSelections()
    if (!form.value.items.length) addItem(false)
    cloneReady.value = true
  } catch (e) {
    error.value = apiErrorMessage(e)
  }
}

async function loadCodebooks() {
  // Zakázky a účtová osnova jsou nepovinné (klientská role je nevidí, chyba editor neshodí)
  // a nezávisí na ostatních číselnících, proto běží souběžně s nimi.
  const optional = auth.isClientRole ? Promise.resolve() : Promise.all([
    projectsApi.list({ status: 'active', per_page: 200 })
      .then(r => { projects.value = r.data }, () => { projects.value = [] }),
    listAccountsShared()
      .then(list => { accountingAccounts.value = list }, () => { accountingAccounts.value = [] }),
  ]).then(() => undefined)
  try {
    const [v, c, u, ec, vc] = await Promise.all([
      codebooksApi.vatRates(),
      // Pro přijaté faktury chceme vidět i neaktivní měny (vendor's currency
      // může být USD/GBP, ve které nemáme bankovní účet a v Codebooks je marked
      // is_active=0). Backend přes ?include_inactive=1.
      codebooksApi.currencies(true),
      codebooksApi.units(),
      expenseCategoriesApi.list(false),  // jen aktivní pro picker
      vatClassificationsApi.list('purchase'),
    ])
    vatRates.value = v
    currencies.value = c
    units.value = u
    expenseCategories.value = ec
    vatClassifications.value = vc
  } catch (e) {
    error.value = apiErrorMessage(e)
  }
  await optional
}

/**
 * Načte doklad k úpravě. Zamčený (klient) nebo nekoncept rovnou přesměruje na detail
 * a vrátí 'redirected'; při chybě ji ukáže a vrátí null.
 */
async function fetchInvoiceForEdit(id: number): Promise<PurchaseInvoice | null | 'redirected'> {
  try {
    const inv = await purchaseInvoicesApi.get(id)
    // Zamčený doklad (F6): klient editor vůbec neotevře — UX vrstva, BE by PUT stejně 403nul.
    if (auth.isClientRole && inv.locked?.is_locked) {
      toast.info(t('lock.client_hint'))
      router.replace(`/purchase-invoices/${inv.id}`)
      return 'redirected'
    }
    // Mimo koncept ukládá editor jen admin přes ?force=1, jinak by PUT skončil 409.
    // Typicky sem vede vytěžení dokladu „Uhrazeno, k úhradě 0", který vznikne rovnou jako paid.
    if (inv.status !== 'draft' && String(route.query.force ?? '') !== '1') {
      toast.info(t('purchase_invoice.opened_detail_not_draft', { status: t('purchase_invoice.status.' + inv.status) }))
      router.replace(`/purchase-invoices/${inv.id}`)
      return 'redirected'
    }
    loadedStatus.value = inv.status
    return inv
  } catch (e) {
    error.value = apiErrorMessage(e)
    return null
  }
}

async function loadInvoice(id: number) {
  const inv = await fetchInvoiceForEdit(id)
  if (inv && inv !== 'redirected') applyLoadedInvoice(id, inv)
}

function applyLoadedInvoice(id: number, inv: PurchaseInvoice) {
  try {
    aiPostingSuggestion.value = inv.ai_posting_suggestion ?? null
    vendorDicCheck.value = inv.vendor_dic_check ?? null
    populate(inv)
    paymentRegistry.applySaved(inv.payment_registry_check)
    accountVerification.value = null
    if (!inv.payment_registry_check) void verifyPaymentAccount()
    void docDims.load(id, form.value.items)
    void loadExpenseSuggestions(id).then(() => loadAutoAiSuggestion(id, inv))
  } catch (e) {
    error.value = apiErrorMessage(e)
  }
}

/**
 * §DM — dotáhne návrhy druhu nákladu. Záměrně MIMO try/catch nad `loadInvoice`: doklad se
 * musí otevřít i bez nich. Endpoint je jen pro podvojné účetnictví, takže u daňové evidence
 * vrací 4xx — to není chyba uživatele a nemá o ní vědět (návrh je bonus, ne funkce editoru).
 */
async function loadExpenseSuggestions(id: number) {
  try {
    const res = await purchaseInvoicesApi.expenseSuggestions(id)
    const next: Record<number, ExpenseKindSuggestion> = {}
    for (const [itemId, suggestion] of Object.entries(res.items ?? {})) {
      next[Number(itemId)] = suggestion
    }
    expenseSuggestions.value = next
    dismissedSuggestions.value = new Set()
    vendorHistory.value = res.vendor_history ?? null
    vendorHistoryVendorId.value = form.value.vendor_id ?? null
    vendorHistoryDismissed.value = false
    if (res.default_account_code) defaultExpenseAccount.value = res.default_account_code
  } catch {
    expenseSuggestions.value = {}
    vendorHistory.value = null
  }
}

/**
 * AI návrh v okamžiku rozhodnutí: jen u konceptu bez čekajícího návrhu, se zapnutou AI
 * a když deterministika (historie dodavatele) nic nenabízí. Server sám zkusí čekající
 * návrh a KNN, teprve potom model; nepotřebný návrh vrátí jen jako důvod.
 */
async function loadAutoAiSuggestion(id: number, inv: PurchaseInvoice) {
  if (inv.status !== 'draft' || aiPostingSuggestion.value || vendorHistory.value || !showItemAccount.value) return
  if (!inv.vendor_id || form.value.items.length === 0 || !auth.canWrite('accounting')) return
  try {
    if (!(await accountingApi.purchaseAiAvailability()).available) return
    const res = await accountingApi.purchaseAutoSuggest(id)
    if (res.suggestion_id === null || route.params.id === undefined || Number(route.params.id) !== id) return
    aiPostingSuggestion.value = {
      id: res.suggestion_id,
      source: res.source ?? 'llm',
      payload: { debit_account_code: res.debit_account_code },
      confidence: res.confidence,
      raw_confidence: res.raw_confidence ?? null,
      confidence_band: res.confidence_band ?? null,
      reasoning: res.reasoning || null,
    }
  } catch {
    // Návrh je doplněk editoru, chyba AI nesmí rušit práci s dokladem.
  }
}

/**
 * Návrh k zobrazení u řádku, nebo null. Skryjeme ho, jakmile na řádku už je to, co navrhuje —
 * jinak by u potvrzené položky svítil „Použít", který nic neudělá.
 */
function suggestionFor(it: PurchaseInvoiceItem): ExpenseKindSuggestion | null {
  if (it.id == null || dismissedSuggestions.value.has(it.id)) return null
  const s = expenseSuggestions.value[it.id]
  if (!s || (s.expense_kind === it.expense_kind
    && (!s.expense_account_code || s.expense_account_code === it.expense_account_code))) return null
  return s
}

/** Zápis návrhu na řádek. JEDINÁ cesta, jak se návrh promítne do dat — vždy na klik uživatele. */
function applySuggestion(it: PurchaseInvoiceItem) {
  const s = suggestionFor(it)
  if (!s) return
  it.expense_kind = s.expense_kind
  it.expense_account_code = s.expense_account_code ?? null
}

const synthetic = (code: string) => code.split('.')[0]
/** Účet, na který položka bez vlastního účtu spadne podle druhu výdaje. */
function fallbackAccountFor(it: PurchaseInvoiceItem): string {
  return it.expense_kind === 'material' || it.expense_kind === 'small_asset' ? '501' : defaultExpenseAccount.value
}
/**
 * Položky, kterým historie dodavatele může doplnit účet: bez vlastního účtu, mimo majetek
 * a bez návrhu z pravidla (pravidlo účetní má před historií přednost).
 */
const vendorHistoryTargets = computed(() => {
  if (!vendorHistory.value || !showItemAccount.value || hasVatAllocations.value) return []
  if ((form.value.vendor_id ?? null) !== vendorHistoryVendorId.value) return []
  return amountItems(form.value.items).filter(it => it.expense_kind !== 'fixed_asset' && !it.expense_account_code
    && !(it.id != null && expenseSuggestions.value[it.id]?.source === 'rule'))
})
const vendorHistoryVisible = computed(() => !vendorHistoryDismissed.value && vendorHistoryTargets.value.length > 0)
/** Bez zásahu by položky spadly na výchozí účet jiné skupiny, než kam dodavatel dosud patřil. */
const vendorHistoryWarns = computed(() => {
  const history = vendorHistory.value
  return !!history && vendorHistoryTargets.value.some(it => synthetic(fallbackAccountFor(it)) !== synthetic(history.account_code))
})
const vendorHistoryFallback = computed(() => {
  const first = vendorHistoryTargets.value[0]
  return first ? fallbackAccountFor(first) : defaultExpenseAccount.value
})
/** Zápis účtu z historie na položky. Jen na klik uživatele, nic se neukládá samo. */
function applyVendorHistory() {
  const history = vendorHistory.value
  if (!history) return
  for (const it of vendorHistoryTargets.value) it.expense_account_code = history.account_code
}

function dismissSuggestion(it: PurchaseInvoiceItem) {
  if (it.id != null) dismissedSuggestions.value = new Set(dismissedSuggestions.value).add(it.id)
}

async function acceptAiPostingSuggestion() {
  if (!aiPostingSuggestion.value || aiSuggestionSaving.value) return
  aiSuggestionSaving.value = true
  try {
    const result = await purchaseInvoicesApi.acceptAiPostingSuggestion(aiPostingSuggestion.value.id)
    if (result.applied.expense_category_id != null) {
      form.value.expense_category_id = result.applied.expense_category_id
    }
    aiPostingSuggestion.value = null
    toast.success(t('common.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    aiSuggestionSaving.value = false
  }
}

async function rejectAiPostingSuggestion() {
  if (!aiPostingSuggestion.value || aiSuggestionSaving.value) return
  aiSuggestionSaving.value = true
  try {
    await purchaseInvoicesApi.rejectAiPostingSuggestion(aiPostingSuggestion.value.id)
    aiPostingSuggestion.value = null
    toast.success(t('common.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    aiSuggestionSaving.value = false
  }
}

/**
 * Období odpočtu DPH (§ 73 odst. 1 písm. a ZDPH) — issue #9.
 *
 * Nárok na odpočet lze uplatnit NEJDŘÍVE za období, ve kterém má plátce doklad k dispozici,
 * takže o zařazení nerozhoduje samotné DUZP. Uživatel to ale z formuláře nevyčetl a doklad
 * s červnovým DUZP mu „záhadně" vyskočil v červenci. Zrcadlí `purchaseClaimDateExpr()`
 * (tuzemská větev) — je to VÝKLAD pro uživatele, výpočet výkazů zůstává na backendu.
 *
 * Reverse charge má vlastní pravidlo (§ 25 / § 24 — vždy podle DUZP) a vlastní hint pod
 * poli, proto ho tenhle výklad vůbec nekomentuje, ať uživateli neříká dvě různé věci.
 */
const vatClaim = computed<{ date: string; basis: 'tax_date' | 'issue_date' | 'received_at' } | null>(() => {
  if (form.value.reverse_charge) return null
  const issue = form.value.issue_date
  if (!issue) return null
  const tax = form.value.tax_date || issue
  const received = form.value.received_at || null
  // Po uložení bude 'manual', pokud jím doklad už je, nebo pokud uživatel datum právě mění
  // (viz Create/UpdatePurchaseInvoiceAction). Nový doklad zadává účetní vždy vědomě.
  const willBeManual = received !== null
    && (!isEdit.value || savedReceivedAtSource.value === 'manual' || received !== savedReceivedAt.value)

  const candidates = willBeManual && received ? [tax, issue, received] : [tax, issue]
  const date = candidates.reduce((a, b) => (b > a ? b : a))
  const basis = date === tax ? 'tax_date' : date === issue ? 'issue_date' : 'received_at'
  return { date, basis }
})

const vatClaimPeriodLabel = computed(() => {
  const d = vatClaim.value?.date
  if (!d) return ''
  const parsed = new Date(d)
  if (isNaN(parsed.getTime())) return ''
  return parsed.toLocaleDateString(locale.value === 'en' ? 'en-US' : 'cs-CZ', { month: 'long', year: 'numeric' })
})

// Řada z číselníku pro interní číslo (jen doklad bez čísla). undefined = beze změny,
// null = výchozí řada. Výběr se ukáže jen při víc řadách přijatých dokladů.
const numberSeriesId = ref<number | null | undefined>(undefined)

function populate(inv: PurchaseInvoice) {
  numberSeriesId.value = inv.varsymbol ? undefined : ((inv as { number_series_id?: number | null }).number_series_id ?? undefined)
  windowVendor.value = inv.vendor_id ? { id: inv.vendor_id, name: inv.vendor_company_name ?? '' } : null
  form.value.vendor_id = inv.vendor_id
  form.value.vendor_invoice_number = inv.vendor_invoice_number
  form.value.varsymbol = inv.varsymbol || ''
  form.value.document_kind = inv.document_kind
  form.value.issue_date = inv.issue_date
  form.value.tax_date = inv.tax_date || inv.issue_date
  form.value.delivery_date = inv.delivery_date || ''
  form.value.due_date = inv.due_date
  form.value.received_at = inv.received_at
  savedReceivedAt.value = inv.received_at ? inv.received_at.slice(0, 10) : null
  savedReceivedAtSource.value = inv.received_at_source ?? 'import'
  form.value.currency_id = inv.currency_id
  form.value.exchange_rate = inv.exchange_rate
  form.value.exchange_rate_date = inv.exchange_rate_date || inv.issue_date
  form.value.exchange_rate_source = inv.exchange_rate_source
  form.value.reverse_charge = inv.reverse_charge
  form.value.prices_include_vat = (inv as { prices_include_vat?: boolean }).prices_include_vat ?? false
  form.value.is_fixed_asset = (inv as { is_fixed_asset?: boolean }).is_fixed_asset ?? false
  form.value.vat_deduction = inv.vat_deduction ?? 'full'
  form.value.vat_deduction_percent = inv.vat_deduction_percent ?? 100
  form.value.stock_vat_reduced = inv.stock_vat_reduced ?? false
  form.value.tax_deductible = inv.tax_deductible ?? true
  form.value.language = inv.language
  form.value.note_above_items = inv.note_above_items || ''
  form.value.note_below_items = inv.note_below_items || ''
  form.value.payment_account_number = inv.payment_account_number || ''
  form.value.payment_bank_code = inv.payment_bank_code || ''
  form.value.payment_iban = inv.payment_iban || ''
  form.value.payment_bic = inv.payment_bic || ''
  form.value.payment_variable_symbol = inv.payment_variable_symbol || ''
  form.value.payment_method = inv.payment_method || 'bank_transfer'
  form.value.cash_register_id = inv.cash_register_id ?? null
  form.value.advance_paid_amount = inv.advance_paid_amount
  loadedAdvanceAmount.value = inv.advance_paid_amount
  form.value.advance_overpayment = !!inv.advance_overpayment
  form.value.rounding = Number(inv.rounding) || 0
  form.value.payment_currency_id = inv.payment_currency_id
  form.value.payment_exchange_rate = inv.payment_exchange_rate
  form.value.paid_amount_payment_ccy = inv.paid_amount_payment_ccy
  form.value.paid_amount_invoice_ccy = inv.paid_amount_invoice_ccy
  form.value.exchange_diff_base = inv.exchange_diff_base
  form.value.expense_category_id = inv.expense_category_id ?? null
  form.value.project_id = inv.project_id ?? null
  form.value.vat_classification_code = inv.vat_classification_code ?? null
  form.value.parent_purchase_invoice_id = inv.parent_purchase_invoice_id ?? null
  form.value.items = inv.items.map(it => ({
    ...it,
    expense_account_code: it.expense_account_code ?? null,
    vat_classification_code: it.vat_classification_code ?? null,
  }))
  linkedAdvances.value = inv.linked_advances ?? (inv.linked_advance ? [inv.linked_advance] : [])
  // §DM legacy: doklad označený hlavičkovým `is_fixed_asset` z doby před item-level
  // klasifikací. Bez přepisu do položek by ho odvozený příznak při uložení tiše shodil
  // na 0 — starý příznak platil pro celý doklad, tak ho tak i přeneseme (uživatel může
  // po řádcích upřesnit). Klasifikované položky nepřepisujeme.
  if (form.value.is_fixed_asset && !form.value.items.some(it => it.expense_kind)) {
    amountItems(form.value.items).forEach(it => { it.expense_kind = 'fixed_asset' })
  }
  hydrateStockSelections()
  extractionWarning.value = inv.extraction_warning ?? null
  extractionReview.value = inv.extraction_review ?? null
  // Ruční rekapitulace DPH dle dokladu (§ 73) → naplň override mapu.
  vatOverrides.value = {}
  for (const o of inv.vat_overrides ?? []) {
    vatOverrides.value[String(o.rate)] = { base: o.base, vat: o.vat }
  }
  vatAllocations.value = (inv.vat_allocations ?? []).map(a => ({ ...a }))
  allocationDeductionBaseline = allocationDeductionKey(vatAllocations.value)
  loadedTenantVat.value = typeof inv.vat_treatment?.tenant_is_vat_payer === 'boolean'
    ? { date: inv.tax_date || inv.issue_date, isVatPayer: inv.vat_treatment.tenant_is_vat_payer }
    : null
  // Existující faktura: plátcovství čteme ze SNAPSHOTU dokladu (migrace 0133), který si
  // fakturu drží k datu plnění. ZÁMĚRNĚ NEvoláme online ARES/VIES lookup — ten se ptá na
  // dnešní stav a persistoval by ho na klienta, čímž by u historické faktury příznak
  // „odškrtl" (dodavatel dnes nemusí být plátce, ačkoli v době plnění byl). Uživatel může
  // snapshot ručně upravit checkboxem; uloží se zpět na doklad.
  form.value.vendor_is_vat_payer = inv.vendor_is_vat_payer ?? true

  if (inv.pdf_path) {
    existingPdf.value = {
      path: inv.pdf_path,
      hash: inv.pdf_hash || '',
      size: inv.pdf_size_bytes || 0,
      name: inv.pdf_original_name || 'invoice.pdf',
      uploadedAt: inv.pdf_uploaded_at || '',
    }
    dropzoneVisible.value = false
    // FR5 (vendor audit 2026-08): u konceptu založeného z hodnot, které NEJSOU
    // ze strukturovaného ISDOC (tedy 'isdocx' — taky strojově parsované, beze ztráty —
    // nebo 'isdoc' samotné), otevři náhled originálu defaultně. Lidská kontrola má
    // probíhat proti originálu právě u AI-vytěžených dat (BUG 1: AI extrakce s chybnou
    // nulovou DPH a nepravdivým odůvodněním „dodavatel je neplátce"), ne u dat, která
    // strukturovaný formát dodal přesně. Jen na 'draft' — jakmile doklad postoupil dál,
    // uživatel ho už jednou zkontroloval, nemá smysl mu náhled vnucovat při každém otevření.
    const structuredSource = inv.source_format === 'isdoc' || inv.source_format === 'isdocx'
    if (inv.status === 'draft' && !structuredSource) {
      pdfPreview.openTemporarily()
    }
  }
}

const EXPENSE_KINDS: ExpenseKind[] = ['service', 'material', 'small_asset', 'small_intangible', 'fixed_asset']

// §DM: klasifikace je na položce (faktura běžně míchá majetek + službu), hlavičkový
// `is_fixed_asset` z ní jen odvozujeme — dva ručně editovatelné zdroje pravdy by se
// rozešly hned prvním uložením. Stejné pravidlo drží BE (PurchaseInvoiceRepository).
const derivedIsFixedAsset = computed(() =>
  form.value.items.some(it => it.expense_kind === 'fixed_asset'),
)

// §DČR — časové rozlišení nákladu (381). 99 % faktur ho nepoužije, proto je celý blok
// SKRYTÝ za jedním master přepínačem u rekapitulace DPH; teprve po jeho zapnutí se u
// položek ukáže per-řádek „časově rozlišit". Faktura s už zadaným rozlišením ho odkryje sama.
const accrualOpen = reactive(new Set<number>())
function accrualVisible(it: PurchaseInvoiceItem, i: number): boolean {
  return accrualOpen.has(i) || !!it.accrual_from || !!it.accrual_to
}
// Podrobnosti položky (účet, členění DPH) jsou zabalené za šipkou u druhu nákladu,
// aby se řádek vešel na jeden řádek; rozbalené zůstávají, dokud je uživatel nezavře.
const itemDetailsOpen = reactive(new Set<PurchaseInvoiceItem>())
/** Kód zboží dodavatele a EAN potřebuje jen zboží: skladová položka, materiál, nebo už vyplněné.
 *  U ostatních položek se pole ukážou až na vyžádání. */
const goodsCodesRevealed = reactive(new Set<PurchaseInvoiceItem>())
function itemGoodsCodesShown(it: PurchaseInvoiceItem): boolean {
  return !!it.stock_item_id || it.expense_kind === 'material'
    || !!it.seller_item_code?.trim() || !!it.item_ean?.trim() || goodsCodesRevealed.has(it)
}
const { accountingView, accountingViewAllowed, toggleAccountingView } = useItemAccountingView(() => form.value.items, itemDetailsOpen, it => !isTextItem(it))
/** Časové rozlišení se zadává v účetním pohledu, mimo něj má položka jen příznak. */
const showAccrual = computed(() => accountingView.value)
function hasAccrual(it: PurchaseInvoiceItem): boolean {
  return !!it.accrual_from || !!it.accrual_to
}
function accrualBadgeTitle(it: PurchaseInvoiceItem): string {
  return t('purchase_invoice.items.accrual_badge_title', {
    from: it.accrual_from ? formatDate(it.accrual_from) : '…',
    to: it.accrual_to ? formatDate(it.accrual_to) : '…',
  })
}
const showItemAccount = computed(() => !auth.isClientRole && supplierStore.currentSupplier?.accounting_mode === 'double_entry')
/** V účetním pohledu je účet v podřádku pod položkou, ne v detailu. */
const accountColumn = computed(() => accountingView.value && showItemAccount.value)
/** Účetní pohled nemá sloupec druhu nákladu, druh i účet jsou v podřádku. */
const itemColumns = computed(() => accountingView.value ? 7 : 8)
const ExpenseRuleTemplateModal = defineAsyncComponent(() => import('@/components/accounting/ExpenseRuleTemplateModal.vue'))
const expenseRuleTemplateOpen = ref(false)
// Stejné podmínky jako akce „Vytvořit nákladovou šablonu“ v detailu dokladu.
const canCreateExpenseTemplate = computed(() => auth.hasCommercialFeatures
  && supplierStore.currentSupplier?.accounting_mode === 'double_entry'
  && auth.canWrite('accounting') && (form.value.vendor_id ?? 0) > 0)
function itemClassDiffers(it: PurchaseInvoiceItem): boolean {
  const header = form.value.vat_classification_code
  return !!it.vat_classification_code && !!header && it.vat_classification_code !== header
}
// Skutečný stav položky v evidenci DPH (zrcadlo serverového PurchaseVatTreatment):
// hlavička „bez nároku" nebo rozpis DPH rozhodují i o položce s kódem odpočtu.
const headerVat = computed<HeaderVat>(() => ({
  vat_deduction: form.value.vat_deduction,
  vat_deduction_percent: Number(form.value.vat_deduction_percent ?? 100),
  vat_classification_code: form.value.vat_classification_code,
}))
function itemVat(it: PurchaseInvoiceItem) {
  return itemVatState(it.vat_classification_code, headerVat.value, vatAllocations.value.length > 0, vatClassifications.value, tenantIsVatPayer.value)
}
function itemVatConflict(it: PurchaseInvoiceItem): boolean {
  return !isTextItem(it) && itemConflictsWithHeader(it.vat_classification_code, headerVat.value, vatAllocations.value.length > 0, vatClassifications.value, tenantIsVatPayer.value)
}
const itemsConflictWithHeader = computed(() => form.value.items.some(itemVatConflict))
const headerDiffersFromRozpis = computed(() => headerDiffersFromAllocations(headerVat.value, vatAllocations.value))
function itemDetailsFilled(it: PurchaseInvoiceItem): boolean {
  return (showItemAccount.value && !!it.expense_account_code) || itemClassDiffers(it) || itemVatConflict(it)
    || (editorPosting.enabled.value && (!!it.counter_account_code || !!it.posting_rule_key))
    || !!it.seller_item_code?.trim() || !!it.item_ean?.trim()
}

// ─── ZAÚČTOVÁNÍ UŽ PŘI ZADÁNÍ (předkontace a protiúčet řádku, náhled, Uložit a zaúčtovat) ───
const editorPosting = useEditorPosting()
const postingErrorToast = useAccountingPeriodToast()
onMounted(() => { void editorPosting.load() })
/** Karta vybraného dodavatele (z VendorPickeru, bez dotazu navíc). */
const vendorCard = ref<Client | null>(null)
const vendorCardForForm = computed(() => (vendorCard.value?.id === form.value.vendor_id ? vendorCard.value : null))
// Uložený doklad: údaje dodavatele ve snapshotu (jdou do Knihy DPH a KH) proti kartě.
// Koncept snapshot při uložení obnoví z karty, převzetí jde i hned bez uložení.
const vendorDicCheck = ref<PartnerDocumentCheck | null>(null)
const partnerFromCardOpen = ref(false)
const canTakeVendorFromCard = computed(() => !!invoiceId.value && !auth.isClientRole && auth.canWrite('purchase_invoices'))
async function onVendorTakenFromCard(): Promise<void> {
  if (!invoiceId.value) return
  try {
    vendorDicCheck.value = (await purchaseInvoicesApi.get(invoiceId.value)).vendor_dic_check ?? null
  } catch {
    vendorDicCheck.value = null
  }
}
/**
 * Kontrolu v registru pustíme k dodavateli až po tom, co ho VendorPicker dotáhne: kartu jí
 * předá jako `client`, takže si ji nenačítá podruhé. Když picker kartu nezíská, dostane jen
 * id a dotáhne si ji sama jako dřív.
 */
const vendorResolvedFor = ref<number | null | undefined>(undefined)
const registryCheckClientId = computed(() => (vendorResolvedFor.value === form.value.vendor_id ? form.value.vendor_id : null))
const paymentRegistry = usePurchasePaymentRegistryCheck(() => ({
  vendor_id: form.value.vendor_id,
  invoice_id: invoiceId.value,
  account_number: form.value.payment_account_number,
  bank_code: form.value.payment_bank_code,
  iban: form.value.payment_iban,
}))
const accountVerification = ref<{ key: string; status: PaymentAccountVerified; checkedAt: string | null } | null>(null)
let accountVerifyVersion = 0
function paymentAccountKey(): string {
  const f = form.value
  return [f.vendor_id ?? '', f.payment_account_number.trim(), f.payment_bank_code.trim(), f.payment_iban.replace(/\s+/g, '').toUpperCase()].join('|')
}
async function verifyPaymentAccount() {
  const version = ++accountVerifyVersion
  const id = invoiceId.value
  const f = form.value
  if (!id || !f.vendor_id || (!f.payment_account_number.trim() && !f.payment_iban.trim())) {
    accountVerification.value = null
    return
  }
  const key = paymentAccountKey()
  try {
    const r = await paymentOrdersApi.verifyAccount(id)
    if (version === accountVerifyVersion) accountVerification.value = { key, status: r.account_verified, checkedAt: r.checked_at ?? null }
  } catch {
    if (version === accountVerifyVersion) accountVerification.value = null
  }
}
const vendorAccountParts = computed<PartnerIdentityPart[]>(() => {
  const saved = accountVerification.value
  const v = paymentRegistry.result.value ?? (saved?.key === paymentAccountKey() ? saved : null)
  if (!v || v.status === 'na') return []
  const status = `purchase_invoice.account_registry.${v.status}`
  const title = t(`${status}_title`) + (v.checkedAt ? ` ${t('purchase_invoice.account_registry.checked_at', { time: formatDateTime(v.checkedAt) })}` : '')
  return [{ key: 'account', text: t(status), warn: v.status !== 'verified', title }]
})
/**
 * Závazek, který platí bez volby na řádku — nápověda v poli protiúčtu: účet z karty
 * dodavatele, jinak účet firmy pro zahraniční dodavatele (server ho dává jako
 * `effective_payable_account_code`), jinak závazek z předkontace dokladu.
 */
const vendorCounterAccount = computed(() =>
  partnerCounterAccount('purchase', vendorCard.value?.id === form.value.vendor_id ? vendorCard.value : null))
const defaultCounterSource = computed(() => (vendorCounterAccount.value ? 'partner' : 'rule') as 'partner' | 'rule')
const defaultCounterAccount = computed(() => vendorCounterAccount.value
  || editorPosting.ruleAccount(derivedIsFixedAsset.value ? 'invoice.dhm.received' : 'invoice.services.received', 'credit') || '321')
/** Předkontace řádku doplní účet nákladu, který řádek ještě nemá (server pak totéž). */
function applyItemRule(it: PurchaseInvoiceItem, rule: PostingRule) {
  if (!it.expense_account_code && rule.debit_account_code) it.expense_account_code = rule.debit_account_code
}
/** EAN s chybnou kontrolní číslicí server neuloží, ať to uživatel vidí hned. Stejný výpočet jako PohodaStock::ean. */
function itemEanInvalid(it: PurchaseInvoiceItem): boolean {
  const ean = (it.item_ean ?? '').trim()
  if (ean === '') return false
  if (!/^(\d{8}|\d{12,14})$/.test(ean)) return true
  const parity = ean.length % 2
  let sum = 0
  for (let i = 0; i < ean.length - 1; i++) sum += Number(ean[i]) * (i % 2 === parity ? 3 : 1)
  return (10 - (sum % 10)) % 10 !== Number(ean[ean.length - 1])
}
function expenseAccountDefaultLabel(it: PurchaseInvoiceItem): string {
  const account = editorPosting.itemDefaultAccount(form.value.items.indexOf(it))
  return account ? t('purchase_invoice.items.expense_account_default_resolved', { account }) : t('purchase_invoice.items.expense_account_default')
}
function expenseAccountTitle(it: PurchaseInvoiceItem): string {
  const code = it.expense_account_code
  if (!code) return expenseAccountDefaultLabel(it)
  const account = accountsForExpenseKind(it.expense_kind).find(a => a.account_code === code)
  return account ? `${code} ${account.name}` : code
}
function toggleItemDetails(it: PurchaseInvoiceItem) {
  if (itemDetailsOpen.has(it)) itemDetailsOpen.delete(it)
  else itemDetailsOpen.add(it)
}
const vatClassHintOpen = ref(false)
const fieldHintId = useId()
const fieldHintOpen = reactive({ varsymbol: false, delivery: false, rc: false, vatClaim: false })
const itemsDifferFromHeader = computed(() => form.value.items.some(itemClassDiffers))
function applyHeaderClassificationToItems() {
  const code = form.value.vat_classification_code
  if (!code) return
  for (const it of amountItems(form.value.items)) it.vat_classification_code = code
}

// Změna druhu nákladu přepne u samovyměření kód zboží ↔ služba (23 ↔ 24e, 25 ↔ 24).
// Jen u položky, jejíž druh se opravdu změnil — načtení dokladu kódy nepřepisuje.
const lastExpenseKind = new WeakMap<PurchaseInvoiceItem, ExpenseKind | null>()
watch(() => form.value.items.map(it => it.expense_kind ?? null), () => {
  for (const it of form.value.items) {
    const kind = it.expense_kind ?? null
    const known = lastExpenseKind.has(it)
    const previous = lastExpenseKind.get(it)
    lastExpenseKind.set(it, kind)
    if (known && previous !== kind && form.value.reverse_charge) {
      const base = it.vat_classification_code ?? form.value.vat_classification_code ?? null
      const next = reverseChargeCodeForKind(base, kind)
      if (next !== base) it.vat_classification_code = next
    }
  }
}, { immediate: true })

function toggleAccrual(it: PurchaseInvoiceItem, i: number) {
  if (accrualVisible(it, i)) {
    accrualOpen.delete(i)
    it.accrual_from = null
    it.accrual_to = null
  } else {
    accrualOpen.add(i)
  }
}

// Období rozpoznané z textu položky se jen NABÍZÍ; zapíše se až na klik. Odmítnutí platí
// pro daný text, po změně popisu na jiné období se návrh ukáže znovu.
const dismissedAccrual = reactive(new WeakMap<PurchaseInvoiceItem, string>())
function accrualSuggestionFor(it: PurchaseInvoiceItem): AccrualPeriod | null {
  if (it.accrual_from || it.accrual_to) return null
  const text = it.description ?? ''
  if (dismissedAccrual.get(it) === text) return null
  return detectAccrualPeriod(text)
}
function applyAccrualSuggestion(it: PurchaseInvoiceItem) {
  const period = accrualSuggestionFor(it)
  if (!period) return
  it.accrual_from = period.from
  it.accrual_to = period.to
}
function dismissAccrualSuggestion(it: PurchaseInvoiceItem) {
  dismissedAccrual.set(it, it.description ?? '')
}

function addItem(hideDropzone = true) {
  form.value.items.push({
    description: '',
    quantity: 1,
    duration_minutes: null,
    unit: units.value.find(u => u.is_default)?.code || 'ks',
    unit_price_without_vat: 0,
    vat_rate_id: vatRates.value.find(v => v.is_default)?.id || vatRates.value[0]?.id || 1,
    order_index: form.value.items.length,
    expense_kind: null,
    // Výběry na řádku mají volbu s hodnotou null („Účet podle druhu nákladu", „Automaticky…");
    // bez explicitního null by select zůstal prázdný.
    expense_account_code: null,
    vat_classification_code: null,
    counter_account_code: null,
    posting_rule_key: null,
    accrual_from: null,
    accrual_to: null,
    stock_item_id: null,
  })
  // user začal editovat (klik na „přidat položku") → schovej dropzone, ať se nepřeplňuje.
  // Automatický seed první položky při mountu posílá hideDropzone=false (viz onMounted).
  if (hideDropzone) {
    dropzoneVisible.value = false
    focusLastRow('[data-row-input="pur-item"]', paneDom.root()) // jen u user kliku, ne u seedu při mountu
  }
}

function addTextItem() {
  const rate = vatRates.value.find(v => v.is_default)?.id || vatRates.value[0]?.id || 1
  form.value.items.push(blankTextItem(form.value.items.length, rate))
  dropzoneVisible.value = false
  focusLastRow('[data-row-input="pur-text"]', paneDom.root())
}

function convertToTextItem(index: number) {
  const item = form.value.items[index]
  if (!item || !canConvertToTextItem(item)) return
  form.value.items[index] = {
    ...blankTextItem(index, item.vat_rate_id),
    description: item.description,
    id: item.id,
  }
}

function removeItem(idx: number) {
  form.value.items.splice(idx, 1)
}

// Zrcadlí VatLedgerService::isSelfAssessedDocumentLine(): u smíšeného dokladu s přenesením
// nese tuzemský řádek (kód 40/41) daň dodavatele, samovyměřuje se jen zbytek.
function itemSelfAssessed(it: PurchaseInvoiceItem): boolean {
  if (!form.value.reverse_charge) return false
  const code = it.vat_classification_code ?? form.value.vat_classification_code
  const matches = code ? vatClassifications.value.filter(c => c.code === code) : []
  const vc = matches.find(c => c.supplier_id !== null) ?? matches[0]
  return !vc || vc.is_reverse_charge || vc.dphdp3_line === null
}
function itemVatRate(it: PurchaseInvoiceItem): number {
  return itemSelfAssessed(it) ? 0 : Number(vatRates.value.find(v => v.id === it.vat_rate_id)?.rate_percent ?? 0)
}

// Per-item live calc preview (read-only, server přepočte při save)
function itemTotal(it: PurchaseInvoiceItem) {
  const amt = itemAmount(it)
  const rate = itemVatRate(it)
  if (isPreciseUnitPrice(it)) return timeItemTotals(it, rate, form.value.prices_include_vat)
  // Režim "ceny s DPH": unit_price_without_vat nese cenu S DPH (gross) → DPH shora.
  if (form.value.prices_include_vat) {
    const vat = round2(amt * rate / (100 + rate))
    return { base: round2(amt - vat), vat, with: round2(amt) }
  }
  const vat = amt * rate / 100
  return { base: round2(amt), vat: round2(vat), with: round2(amt + vat) }
}
function round2(n: number) { return Math.round(n * 100) / 100 }
function round6(n: number) { return Math.round(n * 1_000_000) / 1_000_000 }

// Zadání částky s DPH na řádku „Celkem s DPH" → dopočet jednotkové ceny.
// Přepínač „ceny s DPH" záměrně NEpřepínáme — respektujeme aktuální režim faktury:
//  • režim „ceny s DPH" zapnutý → unit_price nese gross → ulož gross / množství,
//  • režim vypnutý (běžný) → z gross odečti DPH shora a ulož netto / množství.
// Podporuje i výrazy (evalMath: "1210", "1000*1.21", desetinná čárka). Server přepočítá přesně.
function setItemGross(it: PurchaseInvoiceItem, raw: string): void {
  const gross = evalMath(raw)
  if (gross === null) return
  const qty = itemQuantity(it)
  if (qty === 0) return
  if (form.value.prices_include_vat) {
    // unit_price_without_vat nese cenu S DPH → ulož gross jako jednotkovou cenu.
    it.unit_price_without_vat = isTimeItem(it) ? round6(gross / qty) : unitPriceForAmount(gross, qty)
    return
  }
  // Běžný režim: dopočti netto odečtením DPH shora (u reverse-charge je sazba 0).
  const rate = itemVatRate(it)
  const net = gross / (1 + rate / 100)
  it.unit_price_without_vat = isTimeItem(it) ? round6(net / qty) : unitPriceForAmount(net, qty)
}

// Záhlaví sloupce jednotkové ceny — v režimu „ceny s DPH" je to cena včetně DPH.
const unitPriceHeaderLabel = computed(() => form.value.prices_include_vat
  ? t('purchase_invoice.items.unit_price_gross')
  : t('purchase_invoice.items.unit_price'))

// Popisek sazby — odliš dvě 0% sazby (osvobozeno vs. přenesená DPH), jako u vydané faktury.
function vatRateLabel(r: VatRate): string {
  if (Number(r.rate_percent) > 0) return `${r.rate_percent} %`
  if (r.is_reverse_charge) return t('invoice.vat_rate_label.reverse_charge')
  return t('invoice.vat_rate_label.exempt')
}

// ── Rekapitulace DPH per sazba + ruční override dle dokladu (§ 73 ZDPH) ──
// Vypočtená rekapitulace (per sazba) ze součtu řádků — default hodnoty.
const computedRecap = computed(() => {
  const map = new Map<number, { rate: number; base: number; vat: number }>()
  for (const it of amountItems(form.value.items)) {
    const t = itemTotal(it)
    const rate = itemVatRate(it)
    const cur = map.get(rate) ?? { rate, base: 0, vat: 0 }
    cur.base = round2(cur.base + t.base)
    cur.vat = round2(cur.vat + t.vat)
    map.set(rate, cur)
  }
  return [...map.values()].sort((a, b) => b.rate - a.rate)
})

// Ruční overridy per sazba (klíč = sazba jako string). Prázdné = počítat standardně.
const vatOverrides = ref<Record<string, { base: number; vat: number }>>({})
const vatAllocations = ref<PurchaseVatAllocation[]>([])
const hasVatAllocations = computed(() => vatAllocations.value.length > 0)
const allowCombinedDeduction = ref(false)
watch(() => [canLoadDirectConsumption.value && !hasVatAllocations.value && form.value.vat_deduction === 'proportional',
  supplierStore.currentSupplierId, form.value.tax_date || form.value.issue_date] as const,
async ([enabled, supplier, date], _old, onCleanup) => {
  allowCombinedDeduction.value = false
  if (!enabled || !supplier || !date) return
  let stale = false
  onCleanup(() => { stale = true })
  try {
    const options = await stockApi.accountingOptions()
    if (stale || supplier !== options.supplier_id || !options.features?.tax) return
    const calendar = await stockApi.accountingCalendar()
    const active = calendar.filter(row => row.starts_on <= date).sort((a, b) => b.starts_on.localeCompare(a.starts_on))[0]
    if (!stale) allowCombinedDeduction.value = active?.method === 'A'
  } catch {
    if (!stale) allowCombinedDeduction.value = false
  }
}, { immediate: true })
const mixedAllocationDeduction = computed(() => allocationsHaveMixedDeduction(vatAllocations.value))
// Jednotný nárok rozpisu se po změně v rozpisu propíše do nároku v Klasifikaci. Načtení
// dokladu uloženou hlavičku nepřepisuje: výchozí stav je nárok rozpisu při načtení.
let allocationDeductionBaseline: string | null = null
watch(() => allocationDeductionKey(vatAllocations.value), () => {
  const next = headerDeductionFromAllocations(vatAllocations.value, allocationDeductionBaseline, form.value.vendor_is_vat_payer)
  allocationDeductionBaseline = allocationDeductionKey(vatAllocations.value)
  if (!next) return
  form.value.vat_deduction = next.vat_deduction
  form.value.vat_deduction_percent = next.vat_deduction_percent
})

function accountExists(code: string): boolean {
  return accountingAccounts.value.some(a => a.is_active && a.account_code === code)
}

function defaultAllocationAccount(usage: PurchaseVatAllocation['usage_type']): string {
  const candidates = usage === 'personal' ? ['355', '335'] : usage === 'non_deductible' ? ['513', '518'] : ['518']
  return candidates.find(accountExists) ?? candidates[0]
}

// Účet MD podnikatelské části: shodný nákladový účet všech položek dané sazby (po založení
// alokací se účty položek do zápisu nepromítají), jinak výchozí účet.
function businessAllocationAccount(rate: number): string {
  const accounts = new Set(amountItems(form.value.items).filter(it => itemVatRate(it) === Number(rate)).map(it => it.expense_account_code ?? null))
  const [only] = [...accounts]
  return accounts.size === 1 && only ? only : defaultAllocationAccount('business')
}

function startVatAllocations(): void {
  vatAllocations.value = recapRows.value.map((row, index) => ({
    description: t('purchase_invoice.vat_allocation.business'),
    usage_type: 'business',
    vat_rate: row.rate,
    base_amount: row.base,
    vat_amount: row.vat,
    total_amount: round2(row.base + row.vat),
    vat_deduction: 'full',
    vat_deduction_percent: 100,
    tax_treatment: 'deductible',
    account_code: businessAllocationAccount(row.rate),
    vat_classification_code: form.value.vat_classification_code,
    order_index: index,
  }))
}

// Řádek, který se v rámci sazby dopočítává jako zbytek rekapitulace. Jen stav
// obrazovky (neukládá se): bez volby je to první řádek sazby.
const residualAllocations = new WeakSet<object>()
const residualVersion = ref(0)

function allocationsForRate(rate: number): PurchaseVatAllocation[] {
  return vatAllocations.value.filter(a => Number(a.vat_rate) === Number(rate))
}

function residualFor(rate: number): PurchaseVatAllocation | undefined {
  void residualVersion.value
  const rows = allocationsForRate(rate)
  return rows.find(a => residualAllocations.has(toRaw(a))) ?? rows[0]
}

function isResidualAllocation(allocation: PurchaseVatAllocation): boolean {
  return residualFor(allocation.vat_rate) === allocation
}

function setResidualAllocation(allocation: PurchaseVatAllocation): void {
  for (const row of allocationsForRate(allocation.vat_rate)) residualAllocations.delete(toRaw(row))
  residualAllocations.add(toRaw(allocation))
  residualVersion.value++
  syncAllocationResidual(allocation.vat_rate)
}

function addVatAllocation(rate: number): void {
  vatAllocations.value.push({
    description: t('purchase_invoice.vat_allocation.personal'),
    usage_type: 'personal', vat_rate: rate,
    base_amount: 0, vat_amount: 0, total_amount: 0,
    vat_deduction: 'none', vat_deduction_percent: 0,
    tax_treatment: 'not_expense', account_code: defaultAllocationAccount('personal'),
    vat_classification_code: form.value.vat_classification_code,
    order_index: vatAllocations.value.length,
  })
  // Osobní část je typicky „celek minus podnikatelská": dopočítává se ona
  // a podnikatelské částky se zadávají.
  const added = vatAllocations.value[vatAllocations.value.length - 1]
  if (residualFor(rate)?.usage_type === 'business') setResidualAllocation(added)
}

// Další podnikatelská část téže sazby, třeba na jiný nákladový účet (512 vs. 518).
function addBusinessAllocation(rate: number): void {
  vatAllocations.value.push({
    description: t('purchase_invoice.vat_allocation.business'),
    usage_type: 'business', vat_rate: rate,
    base_amount: 0, vat_amount: 0, total_amount: 0,
    vat_deduction: 'full', vat_deduction_percent: 100,
    tax_treatment: 'deductible', account_code: defaultAllocationAccount('business'),
    vat_classification_code: form.value.vat_classification_code,
    order_index: vatAllocations.value.length,
  })
  syncAllocationResidual(rate)
}

function applyAllocationPreset(allocation: PurchaseVatAllocation): void {
  if (allocation.usage_type === 'personal') {
    allocation.vat_deduction = 'none'; allocation.vat_deduction_percent = 0
    allocation.tax_treatment = 'not_expense'; allocation.account_code = defaultAllocationAccount('personal')
  } else if (allocation.usage_type === 'non_deductible') {
    allocation.vat_deduction = 'none'; allocation.vat_deduction_percent = 0
    allocation.tax_treatment = 'non_deductible'; allocation.account_code = defaultAllocationAccount('non_deductible')
  } else if (allocation.usage_type === 'mixed') {
    allocation.vat_deduction = 'proportional'; allocation.vat_deduction_percent = 70
    allocation.tax_treatment = 'deductible'; allocation.account_code = defaultAllocationAccount('business')
  } else {
    allocation.vat_deduction = 'full'; allocation.vat_deduction_percent = 100
    allocation.tax_treatment = 'deductible'; allocation.account_code = defaultAllocationAccount('business')
  }
}

function syncAllocationResidual(rate: number): void {
  const recap = recapRows.value.find(r => Number(r.rate) === Number(rate))
  const rows = allocationsForRate(rate)
  const residual = residualFor(rate)
  if (!recap || !residual) return
  const others = rows.filter(a => a !== residual)
  residual.base_amount = round2(recap.base - others.reduce((s, a) => s + Number(a.base_amount || 0), 0))
  residual.vat_amount = round2(recap.vat - others.reduce((s, a) => s + Number(a.vat_amount || 0), 0))
  residual.total_amount = round2(residual.base_amount + residual.vat_amount)
}

function syncAllAllocationResiduals(): void {
  for (const row of recapRows.value) syncAllocationResidual(row.rate)
}

function setAllocationGross(allocation: PurchaseVatAllocation, raw: string): void {
  const total = evalMath(raw)
  if (total === null) return
  const recap = recapRows.value.find(r => Number(r.rate) === Number(allocation.vat_rate))
  const recapTotal = recap ? recap.base + recap.vat : 0
  const baseRatio = recapTotal !== 0 ? recap!.base / recapTotal : 1
  allocation.total_amount = round2(total)
  allocation.base_amount = round2(total * baseRatio)
  allocation.vat_amount = round2(allocation.total_amount - allocation.base_amount)
  syncAllocationResidual(allocation.vat_rate)
}

function removeVatAllocation(allocation: PurchaseVatAllocation): void {
  const rate = allocation.vat_rate
  if (allocationsForRate(rate).length <= 1) return
  residualAllocations.delete(toRaw(allocation))
  vatAllocations.value = vatAllocations.value.filter(a => a !== allocation)
  residualVersion.value++
  syncAllocationResidual(rate)
}

const allocationNeedsAccount = computed(() => supplierStore.currentSupplier?.accounting_mode === 'double_entry')
const allocationInvalid = computed(() => hasVatAllocations.value && vatAllocations.value.some(a =>
  !a.description.trim() || (allocationNeedsAccount.value && !a.account_code.trim()) || a.base_amount < -0.01 || a.vat_amount < -0.01 || a.total_amount < -0.01,
))

// Řádky pro UI: merge vypočtené rekapitulace s overridy (+ příznak „ručně upraveno").
const recapRows = computed(() => computedRecap.value.map(r => {
  const ov = vatOverrides.value[String(r.rate)]
  return {
    rate: r.rate,
    base: ov ? ov.base : r.base,
    vat: ov ? ov.vat : r.vat,
    computedBase: r.base,
    computedVat: r.vat,
    overridden: !!ov,
  }
}))

function setRecapBase(rate: number, raw: string): void {
  const v = evalMath(raw)
  if (v === null) return
  const key = String(rate)
  const row = computedRecap.value.find(r => r.rate === rate)
  const cur = vatOverrides.value[key] ?? { base: row?.base ?? 0, vat: row?.vat ?? 0 }
  vatOverrides.value = { ...vatOverrides.value, [key]: { ...cur, base: round2(v) } }
  nextTick(syncAllAllocationResiduals)
}
function setRecapVat(rate: number, raw: string): void {
  const v = evalMath(raw)
  if (v === null) return
  const key = String(rate)
  const row = computedRecap.value.find(r => r.rate === rate)
  const cur = vatOverrides.value[key] ?? { base: row?.base ?? 0, vat: row?.vat ?? 0 }
  vatOverrides.value = { ...vatOverrides.value, [key]: { ...cur, vat: round2(v) } }
  nextTick(syncAllAllocationResiduals)
}
function resetRecapRate(rate: number): void {
  const next = { ...vatOverrides.value }
  delete next[String(rate)]
  vatOverrides.value = next
  nextTick(syncAllAllocationResiduals)
}
const hasVatOverride = computed(() => Object.keys(vatOverrides.value).length > 0)

// Payload pro server — jen sazby, které na faktuře stále existují.
function buildVatOverridesPayload(): Array<{ rate: number; base: number; vat: number }> {
  return Object.entries(vatOverrides.value)
    .filter(([key]) => computedRecap.value.some(r => String(r.rate) === key))
    .map(([key, v]) => ({ rate: Number(key), base: v.base, vat: v.vat }))
}

// Součty z (případně přepsané) rekapitulace → všechny totály dole sedí na doklad.
const totals = computed(() => {
  let base = 0, vat = 0
  for (const r of recapRows.value) { base += r.base; vat += r.vat }
  return { without_vat: round2(base), vat: round2(vat), with_vat: round2(base + vat) }
})

// Dobropis s kladným součtem (typicky dvojí negace: záporné množství i cena). Rozhoduje
// druh dokladu, ne znaménko: kladný dobropis by se ve výkazech DPH přičetl a zápočet
// s fakturou ho odmítne (`credit_note_not_negative`).
const creditNotePositive = computed(() => form.value.document_kind === 'credit_note' && totals.value.without_vat > 0.005)
// Otočit znaménko jen u konceptu: vynucená úprava přijatého dokladu by změnila zaúčtování.
const canFlipCreditNoteSign = computed(() => loadedStatus.value === null || loadedStatus.value === 'draft')

/** Otočí znaménko řádků s kladným základem (cena × −1, množství zůstává). */
function flipCreditNoteSign() {
  for (const it of form.value.items) {
    const qty = Number(itemQuantity(it)) || 0
    const price = Number(it.unit_price_without_vat) || 0
    if (qty * price > 0) it.unit_price_without_vat = -price
  }
}

async function onPdfDropped(file: File) {
  // U existujícího dokladu je dropzone čistě archiv přílohy. Strukturovaný import
  // patří jen k nové faktuře, jinak by nečekaně založil druhý doklad.
  if (isEdit.value && invoiceId.value) {
    await uploadPdfToInvoice(invoiceId.value, file)
    return
  }

  const extension = file.name.split('.').pop()?.toLowerCase() ?? ''
  const structuredCandidate = extension === 'isdoc' || extension === 'isdocx' || extension === 'pdf'
  if (structuredCandidate) {
    if (blockDemoMutation()) return
    pdfUploading.value = true
    try {
      const imported = await purchaseInvoicesApi.importStructured(file)
      // Faktura patřila jiné firmě uživatele a vznikla v ní: přepni do ní a otevři ji.
      if (imported.target_supplier_id) {
        toast.success(t('purchase_invoice.extraction.isdoc_other_company', { company: imported.target_supplier_name ?? '' }))
        workEditor.allowLeave()
        await supplierSwitch.switchTo(imported.target_supplier_id, `/purchase-invoices/${imported.purchase_invoice_id}/edit`)
        return
      }
      toast.success(t(imported.duplicate
        ? 'purchase_invoice.extraction.isdoc_duplicate'
        : 'purchase_invoice.extraction.isdoc_found'))
      workEditor.markSaved()
      await router.replace(`/purchase-invoices/${imported.purchase_invoice_id}/edit`)
      // /new i /:id/edit používají tutéž komponentu, takže Vue ji při navigaci
      // nere-mountuje a onMounted() se znovu nespustí. Importovaný draft proto
      // načti explicitně; jinak se hodnoty objeví až po F5.
      await loadInvoice(imported.purchase_invoice_id)
      return
    } catch (e: any) {
      // Běžný PDF bez embedded ISDOC není vadný: zachovej dosavadní ruční flow
      // a nahraj ho jako přílohu až po uložení formuláře.
      if (extension === 'pdf' && e?.response?.data?.error?.code === 'no_embedded_isdoc') {
        queuePendingPdf(file)
        toast.info(t(canSubmitDocuments.value
          ? 'purchase_submissions.editor_handoff_available'
          : 'purchase_invoice.extraction.no_embedded_isdoc'))
        return
      }
      toast.error(apiErrorMessage(e))
      return
    } finally {
      pdfUploading.value = false
    }
  }

  queuePendingPdf(file)
  toast.success(t('purchase_invoice.pdf.pending_upload', { name: file.name }))
}

function queuePendingPdf(file: File) {
  pendingPdfFile.value = file
  setPendingPdfUrl(file)
  dropzoneVisible.value = false
}

// Odebrání souboru připraveného k nahrání (u nové faktury, před uložením).
function clearPendingPdf() {
  pendingPdfFile.value = null
  setPendingPdfUrl(null)
  dropzoneVisible.value = true
}

async function handoffPendingDocument() {
  const file = pendingPdfFile.value
  if (!file || !canHandoffPendingDocument.value || handoffUploading.value) return
  if (blockDemoMutation()) return
  handoffUploading.value = true
  try {
    const result = await portalPurchaseInvoiceSubmissionsApi.upload([file], '', 'invoice')
    clearPendingPdf()
    toast.success(t(result.duplicates > 0 && result.created === 0
      ? 'purchase_submissions.editor_handoff_duplicate'
      : 'purchase_submissions.editor_handoff_success'))
    workEditor.allowLeave()
    await router.push('/portal/purchase-invoice-submissions')
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    handoffUploading.value = false
  }
}

async function uploadPdfToInvoice(id: number, file: File) {
  pdfUploading.value = true
  try {
    const result = await purchaseInvoicesApi.uploadPdf(id, file)
    // Debug: pokud size přijde 0 nebo name null, log pro diagnózu (OPcache stale code?)
    if (!result || !result.pdf_original_name || !result.pdf_size_bytes) {
      // eslint-disable-next-line no-console
      console.warn('[uploadPdf] suspicious response:', result)
    }
    existingPdf.value = {
      path: result.pdf_path,
      hash: result.pdf_hash,
      // Fallback na lokální file.size, protože backend někdy vrací 0 (PSR-7 Slim 4)
      size: Number(result.pdf_size_bytes) || file.size || 0,
      // Fallback na file.name, protože backend někdy vrací prázdný string
      name: result.pdf_original_name || file.name,
      uploadedAt: new Date().toISOString(),
    }
    dropzoneVisible.value = false
    toast.success(t('purchase_invoice.pdf.uploaded'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    pdfUploading.value = false
  }
}

function onPdfError(_code: string, message: string) {
  toast.error(message)
}

/**
 * "Nahradit PDF" — smaže existing přílohy server-side a otevře dropzone pro nový upload.
 * Pokud user neuploadne nic, faktura zůstane bez PDF (lze pak nahrát kdykoli).
 */
async function onReplacePdf() {
  if (isEdit.value && invoiceId.value && existingPdf.value) {
    try {
      await purchaseInvoicesApi.deletePdf(invoiceId.value)
    } catch (e) {
      toast.error(apiErrorMessage(e))
      return
    }
  }
  existingPdf.value = null
  pendingPdfFile.value = null
  setPendingPdfUrl(null)
  dropzoneVisible.value = true
}

// Vědomě potvrzená shoda čísla dokladu u dodavatele (např. platby platebního kalendáře).
let allowDuplicateNumber = false

// Režim vynucené úpravy v uzavřeném období — z detailu přes `?force_mode=`, nebo zvolený
// v dialogu, když ho server vyžádá (422 force_mode_required).
const forceMode = ref<PurchaseForceMode | null>(
  ['reconcile', 'notes_only'].includes(String(route.query.force_mode ?? '')) ? route.query.force_mode as PurchaseForceMode : null,
)
const forceModeDialogOpen = ref(false)
const duplicateCancelledId = ref<number | null>(null)
async function onForceModeChosen(mode: PurchaseForceMode) {
  forceMode.value = mode
  forceModeDialogOpen.value = false
  await submit()
}

async function submit() {
  if (blockDemoMutation()) return
  if (submitting.value || (copyFrom.value && !cloneReady.value)) return
  if (!validateDurationInputs(paneDom.root())) return
  if (submissionId.value && !submission.value) {
    error.value = t('purchase_submissions.editor_origin_unavailable')
    return
  }
  submitting.value = true
  error.value = ''
  duplicateCancelledId.value = null
  fieldErrors.value = {}
  syncAllAllocationResiduals()
  if (allocationInvalid.value) {
    error.value = t('purchase_invoice.vat_allocation.invalid')
    submitting.value = false
    return
  }
  try {
    const payload = buildPayload()
    const itemDimsSnapshot = docDims.snapshot(form.value.items)
    let inv: PurchaseInvoice
    if (isEdit.value && invoiceId.value) {
      // Force flag z URL query (?force=1) — pro admin edit received/booked faktur
      const force = String(route.query.force ?? '') === '1'
      inv = await purchaseInvoicesApi.update(invoiceId.value, payload, force, forceMode.value ?? undefined)
    } else {
      inv = await purchaseInvoicesApi.create({ ...payload, ...(copyFrom.value ? { cloned_from_id: copyFrom.value } : {}) })
    }
    await docDims.save(inv.id, itemDimsSnapshot)
    // Upload pending PDF pokud byl drop před save
    if (pendingPdfFile.value && !submissionId.value) {
      await uploadPdfToInvoice(inv.id, pendingPdfFile.value)
      pendingPdfFile.value = null
      setPendingPdfUrl(null)
    }
    const posted = postAfterSave ? await postSavedInvoice(inv) : false
    if (!posted) toast.success(isEdit.value ? t('common.saved') : t('common.created'))
    afterSaveWarnings(inv)
    // Nezdařené zaúčtování nechá uživatele u uloženého dokladu, ať chybu vyřeší.
    if (workEditor.saved(inv.id, !(postAfterSave && !posted))) return
    if (!workEditor.active && !(postAfterSave && !posted) && await openNextAfterSaveIfWanted()) return
    router.push(`/purchase-invoices/${inv.id}`)
  } catch (e: any) {
    await handleSubmitError(e)
  } finally {
    submitting.value = false
  }
}

/** Tělo dokladu pro uložení i pro náhled zápisu (náhled ho uloží v odvolané transakci). */
function buildPayload(includeUnchangedAdvance = false): PurchaseInvoicePayload {
  return {
      ...(submission.value ? { submission_id: submission.value.id } : {}),
      ...(allowDuplicateNumber ? { allow_duplicate_number: true } : {}),
      vendor_id: form.value.vendor_id!,
      vendor_invoice_number: form.value.vendor_invoice_number,
      varsymbol: form.value.varsymbol || null,
      number_series_id: form.value.varsymbol ? undefined : numberSeriesId.value,
      document_kind: form.value.document_kind,
      issue_date: form.value.issue_date,
      tax_date: form.value.tax_date || null,
      delivery_date: form.value.delivery_date || null,
      due_date: form.value.due_date,
      received_at: form.value.received_at,
      currency_id: form.value.currency_id!,
      exchange_rate: form.value.exchange_rate,
      exchange_rate_date: form.value.exchange_rate_date || null,
      exchange_rate_source: form.value.exchange_rate_source,
      reverse_charge: form.value.reverse_charge,
      prices_include_vat: form.value.prices_include_vat,
      is_fixed_asset: derivedIsFixedAsset.value,
      // Snapshot plátcovství dodavatele k datu plnění (migrace 0133) — zmrazí se na doklad,
      // aby historickou fakturu šlo označit za plátce i když dodavatel dnes plátce není.
      vendor_is_vat_payer: form.value.vendor_is_vat_payer,
      vat_deduction: form.value.vat_deduction,
      vat_deduction_percent: form.value.vat_deduction_percent,
      ...(form.value.stock_vat_reduced !== undefined && { stock_vat_reduced: form.value.vat_deduction === 'proportional' && form.value.stock_vat_reduced }),
      tax_deductible: form.value.tax_deductible,
      language: form.value.language,
      note_above_items: form.value.note_above_items || null,
      note_below_items: form.value.note_below_items || null,
      // Platební účet dodavatele pro QR platbu (ruční úprava v editoru = source 'manual';
      // backend nastaví source/checked_at jen pokud je účet skutečně vyplněný).
      payment: {
        account_number: form.value.payment_account_number.trim() || null,
        bank_code: form.value.payment_bank_code.trim() || null,
        iban: form.value.payment_iban.trim().replace(/\s+/g, '').toUpperCase() || null,
        bic: form.value.payment_bic.trim().toUpperCase() || null,
        variable_symbol: form.value.payment_variable_symbol.trim() || null,
        source: 'manual',
      },
      // Forma úhrady — volba v editoru je vědomý úkon účetní, backend jí proto vždy
      // přiřadí source 'manual' a už ji nepřepíše AI ani předvolba dodavatele.
      payment_method: form.value.payment_method,
      // Hotovostní vyrovnání (migrace 1327): pokladna se posílá JEN u formy úhrady
      // „Hotově" — jinak natvrdo null, ať přepnutí na převod zruší i dřív založený VPD.
      cash_register_id: form.value.payment_method === 'cash' ? form.value.cash_register_id : null,
      ...(includeUnchangedAdvance || form.value.advance_paid_amount !== loadedAdvanceAmount.value
        ? { advance_paid_amount: form.value.advance_paid_amount }
        : {}),
      // Vyúčtování s přeplatkem: odpočty záloh smí převýšit částku faktury (jen konečná faktura).
      advance_overpayment: form.value.document_kind === 'invoice' && form.value.advance_overpayment,
      rounding: form.value.rounding,
      payment_currency_id: form.value.payment_currency_id,
      payment_exchange_rate: form.value.payment_exchange_rate,
      paid_amount_payment_ccy: form.value.paid_amount_payment_ccy,
      paid_amount_invoice_ccy: form.value.paid_amount_invoice_ccy,
      exchange_diff_base: form.value.exchange_diff_base,
      expense_category_id: form.value.expense_category_id,
      project_id: form.value.project_id,
      vat_classification_code: form.value.vat_classification_code,
      // Vazba přes parent_purchase_invoice_id — dobropis → opravovaná faktura (migrace 1096),
      // DDKP (tax_document) → uhrazená záloha. BE ji stejně provaliduje (tenant/druh/self)
      // a u jiného druhu vynuluje.
      parent_purchase_invoice_id:
        form.value.document_kind === 'credit_note' || form.value.document_kind === 'tax_document'
          ? form.value.parent_purchase_invoice_id
          : null,
      // Zálohy vybrané u nového dokladu; uložený doklad má vazby už založené (link-advance).
      ...(invoiceId.value === null && form.value.document_kind === 'invoice' && linkedAdvances.value.length > 0
        ? (linkedAdvances.value.length === 1
            ? { advance_purchase_invoice_id: linkedAdvances.value[0].id }
            : { advance_purchase_invoice_ids: linkedAdvances.value.map(a => a.id) })
        : {}),
      // Ruční rekapitulace DPH dle dokladu (§ 73) — [] vyčistí případný starý override.
      vat_overrides: buildVatOverridesPayload(),
      vat_allocations: vatAllocations.value.map((a, i) => ({ ...a, order_index: i })),
      items: form.value.items.map((it, i) => isTextItem(it) ? ({
        ...textItemPayload(it, i),
        ...(it.id !== undefined ? { id: it.id } : {}),
        quantity: 0,
        unit: '',
        unit_price_without_vat: 0,
        vat_rate_id: it.vat_rate_id,
      }) : ({
        ...(isEdit.value && it.id != null ? { id: it.id } : {}),
        description: it.description,
        quantity: itemQuantity(it),
        duration_minutes: isTimeItem(it) ? (it.duration_minutes ?? null) : null,
        unit: it.unit,
        unit_price_without_vat: Number(it.unit_price_without_vat || 0),
        vat_rate_id: it.vat_rate_id,
        order_index: i,
        vat_classification_code: it.vat_classification_code,
        expense_kind: it.expense_kind ?? null,
        expense_account_code: it.expense_account_code?.trim() || null,
        counter_account_code: it.counter_account_code?.trim() || null,
        posting_rule_key: it.posting_rule_key || null,
        accrual_from: it.accrual_from ?? null,
        accrual_to: it.accrual_to ?? null,
        stock_item_id: it.stock_item_id ?? null,
        stock_direct_consumption: !!it.stock_direct_consumption,
        seller_item_code: it.seller_item_code ?? null,
        item_ean: it.item_ean ?? null,
        intrastat_cn8_code: it.intrastat_cn8_code ?? null,
        intrastat_country_of_origin: it.intrastat_country_of_origin ?? null,
        advance_purchase_invoice_id: it.advance_purchase_invoice_id ?? null,
        purchase_order_line_id: it.purchase_order_line_id ?? null,
      })),
    }
}

/**
 * Náhled zápisu pod položkami: jen když doklad jde uložit (dodavatel, číslo dokladu, měna,
 * vyplněné položky). Úplně prázdný řádek (např. založený editorem) se přeskočí jako u vydané faktury.
 */
const previewMissing = computed<string[]>(() => {
  const missing: string[] = []
  if (!form.value.vendor_id) missing.push('partner')
  if (form.value.vendor_invoice_number.trim() === '') missing.push('number')
  if (!form.value.currency_id) missing.push('currency')
  const filled = amountItems(form.value.items).filter(it =>
    (it.description || '').trim() !== '' || (Number(it.unit_price_without_vat) || 0) !== 0)
  if (filled.length === 0) missing.push('items')
  else if (!filled.every(it => (it.description || '').trim() !== '' && (Number(it.unit_price_without_vat) || 0) !== 0)) missing.push('item_detail')
  return missing
})
const previewPayload = computed<PurchaseInvoicePayload | null>(() => {
  if (!editorPosting.enabled.value || previewMissing.value.length > 0) return null
  const payload = buildPayload(true)
  // Prázdné řádky do náhledu neposíláme, uložení by je odmítlo.
  return { ...payload, items: amountItems(payload.items).filter(it =>
    (it.description || '').trim() !== '' || (Number(it.unit_price_without_vat) || 0) !== 0) }
})

let postAfterSave = false
/** Uložit a zaúčtovat: uloží doklad stejnou cestou jako Uložit a pak ho zaúčtuje. */
async function saveAndPost() {
  if (!editorPosting.canPost.value || copyFrom.value) return
  postAfterSave = true
  try {
    await submit()
  } finally {
    postAfterSave = false
  }
}

/**
 * Zaúčtuje právě uložený doklad. Koncept se neúčtuje, proto ho nejdřív přijme (stejná
 * akce jako tlačítko Přijmout v detailu). Chyba zaúčtování uložení nevrací: doklad je
 * uložený a uživatel to vidí v hlášce.
 */
async function postSavedInvoice(inv: PurchaseInvoice): Promise<boolean> {
  try {
    if (saveForApproval.value && inv.status === 'draft' && !await confirmApprovalPath(inv.id, t)) return false
    const target = inv.status === 'draft' ? await purchaseInvoicesApi.transition(inv.id, 'received') : inv
    if (announceApprovalRequested(target, toast, t)) return true
    if (saveForApproval.value) {
      toast.success(t('common.saved'))
      return true
    }
    await accountingApi.postPurchase(target.id)
    toast.success(t('accounting.editor_posting.posted_toast'))
    return true
  } catch (e: any) {
    postingErrorToast(e)
    return false
  }
}

function afterSaveWarnings(inv: PurchaseInvoice) {
    // Non-blocking varování ze serveru (např. dobropis s kladným součtem — issue #35).
    for (const code of inv._warnings ?? []) {
      if (code === 'exchange_rate_cnb_deviation') {
        const m = inv._warning_meta?.exchange_rate_cnb_deviation
        toast.warning(t('purchase_invoice.warning.exchange_rate_cnb_deviation', {
          used: m ? m.used_rate.toFixed(3) : '',
          cnb: m ? m.cnb_rate.toFixed(3) : '',
          diff: m ? m.diff_percent.toFixed(2) : '',
        }))
      } else if (code === 'exchange_rate_not_reloaded') {
        // Rozhodné datum / měna se změnily, ale kurz drží silnější zdroj (uživatel, import,
        // historický zápis) nebo se nepodařilo sáhnout na ČNB — důvod je v meta.
        const m = inv._warning_meta?.exchange_rate_not_reloaded
        toast.warning(t('purchase_invoice.warning.exchange_rate_not_reloaded', {
          rate: m?.rate != null ? Number(m.rate).toFixed(3) : '—',
          date: m?.rate_date ?? '—',
          reason: t(`purchase_invoice.warning.exchange_rate_not_reloaded_${m?.reason ?? 'source_locked'}`),
        }))
      } else if (code === 'vendor_invoice_likely_duplicate') {
        // Možná duplicita s jiným datem vystavení: proklik na existující doklad.
        for (const m of inv._warning_meta?.vendor_invoice_likely_duplicate?.matches ?? []) {
          toast.warning(t('purchase_invoice.warning.vendor_invoice_likely_duplicate', {
            number: m.vendor_invoice_number,
            date: formatDate(m.issue_date),
            amount: formatMoney(m.total_with_vat, m.currency),
          }), {
            label: t('purchase_invoice.warning.vendor_invoice_likely_duplicate_open'),
            handler: () => { router.push(`/purchase-invoices/${m.id}`) },
          })
        }
      } else if (code === 'cash_settlement_failed') {
        // Vlastní hláška — kód pokladny nese `_cash_settlement.reason`, ne
        // `purchase_invoice.warning.*` (tam by chyběl překlad).
        const s = inv._cash_settlement
        toast.warning(t('cash_settlement.failed') + (s?.message ? ` (${s.message})` : ''))
      } else {
        toast.warning(t(`purchase_invoice.warning.${code}`))
      }
    }
    notifyCashSettlement(inv._cash_settlement)
}

async function handleSubmitError(e: any) {
    const data = e?.response?.data?.error
    // Zaúčtovaný doklad v uzavřeném období: server chce zvolený režim úpravy (B11).
    if (data?.code === 'force_mode_required' && String(route.query.force ?? '') === '1') {
      forceModeDialogOpen.value = true
      return
    }
    // Shoda jen se stornovaným dokladem: jiný text a v chybě odkaz na „Vrátit ze storna".
    duplicateCancelledId.value = data?.code === 'vendor_invoice_duplicate' && data?.cancelled_duplicate_id
      ? Number(data.cancelled_duplicate_id) : null
    if (data?.code === 'vendor_invoice_duplicate' && data?.can_confirm && !allowDuplicateNumber
      && window.confirm(t(duplicateCancelledId.value
        ? 'purchase_invoice.duplicate_number_confirm_cancelled'
        : 'purchase_invoice.duplicate_number_confirm', { message: apiErrorMessage(e) }))) {
      allowDuplicateNumber = true
      submitting.value = false
      try {
        await submit()
      } finally {
        allowDuplicateNumber = false
      }
      return
    }
    if (data?.fields) {
      fieldErrors.value = data.fields
    }
    if (data?.code === 'purchase_item_already_received') {
      error.value = t('purchase_invoice.purchase_item_already_received')
    } else if (data?.code === 'purchase_item_on_draft_receipt') {
      error.value = t('purchase_invoice.purchase_item_on_draft_receipt')
    } else {
      error.value = apiErrorMessage(e)
    }
    // Toast + scroll k bannéru — uživatel může být odscrollovaný dole u tlačítka Uložit
    // a jinak by validační chybu vůbec neviděl (jen tichý 422).
    toast.error(error.value)
    await nextTick()
    paneDom.querySelector('[data-error-banner]')?.scrollIntoView({ behavior: 'smooth', block: 'center' })
}

function fieldErr(key: string): string | null {
  const errs = fieldErrors.value[key]
  return errs?.length ? errs[0] : null
}
useWindowTitle(
  () => [t(isEdit.value ? 'purchase_invoice.title_edit' : 'purchase_invoice.title_new'), form.value.varsymbol.trim() || form.value.vendor_invoice_number.trim()].filter(Boolean).join(' '),
  () => windowVendor.value?.id === form.value.vendor_id ? windowVendor.value?.name ?? null : null,
)

const workEditor = useDocumentWorkEditor({
  ready: () => loaded.value,
  state: () => ({
    form: form.value, overrides: vatOverrides.value, allocations: vatAllocations.value, series: numberSeriesId.value,
    header: docDims.header.value, dimensions: docDims.snapshot(form.value.items),
    pdf: pendingPdfFile.value && [pendingPdfFile.value.name, pendingPdfFile.value.size, pendingPdfFile.value.lastModified],
  }),
  busy: () => submitting.value,
  saveAndNew: submit,
})
const { control: densityControl, density: documentDensity, compact: compactDensity } = useDocumentDensity('purchase-editor')
const tipDismissed = ref(false)
</script>

<template>
  <DocumentPreviewSplit :ctrl="pdfPreview" :show="!!originalPreview && pdfPreviewOpen" :src="originalPreview?.src ?? null"
    :file-name="originalPreview?.name" :doc-type="originalPreview?.docType" form-class="space-y-4" narrow-class="max-w-5xl" :form-density="documentDensity">
    <header class="flex flex-wrap items-center justify-between gap-2">
      <h1 class="text-xl font-semibold">
        {{ isEdit ? t('purchase_invoice.title_edit') : t('purchase_invoice.title_new') }}
      </h1>
      <div class="flex flex-wrap items-center gap-2">
        <DensityToggle :ctrl="densityControl" document-appearance data-test="document-density-toggle" />
      <RouterLink :to="listPath" data-test="purchase-editor-back-to-list" class="text-sm text-neutral-600 hover:text-primary-700">
        {{ t('purchase_invoice.back_to_list') }}
      </RouterLink>
      </div>
    </header>

    <div v-if="error" data-error-banner class="p-3 bg-danger-50 border border-danger-500/40 text-danger-600 rounded-md text-sm">
      {{ error }}
      <RouterLink v-if="duplicateCancelledId" :to="`/purchase-invoices/${duplicateCancelledId}`"
        class="block mt-1 font-medium underline" data-test="duplicate-cancelled-link">
        {{ t('purchase_invoice.duplicate_cancelled_open') }}
      </RouterLink>
    </div>
    <div v-if="forceMode" class="p-3 bg-warning-50 border border-warning-500/40 text-warning-700 rounded-md text-sm" data-test="force-mode-banner">
      {{ t(`purchase_invoice.force_mode.banner_${forceMode}`) }}
    </div>
    <PurchaseForceModeDialog v-if="forceModeDialogOpen" @close="forceModeDialogOpen = false" @choose="onForceModeChosen" />

    <!-- AI extraction warning — žluté upozornění, pokud backend zaznamenal podezřelou neshodu
         mezi sumou řádků a AI-vráceným totalem (typicky: subtotal čten jako item). -->
    <div v-if="extractionWarning" class="p-3 bg-warning-50 border border-warning-500/40 rounded-md flex gap-3 items-start">
      <svg class="w-5 h-5 shrink-0 text-warning-600 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
      </svg>
      <div class="text-sm flex-1 min-w-0">
        <div class="font-medium text-warning-700">{{ t('purchase_invoice.extraction.warning_title') }}</div>
        <ExtractionWarningText :warning="extractionWarning" class="text-warning-700/90 mt-1"
          dismissible :busy="dismissingWarning" @dismiss="dismissWarning" />
      </div>
      <button
        type="button"
        @click="dismissWarning()"
        :disabled="dismissingWarning"
        class="cursor-pointer text-xs px-2 py-1 border border-warning-500/50 rounded text-warning-700 hover:bg-warning-100 disabled:opacity-50 shrink-0"
      >
        {{ t('purchase_invoice.extraction.dismiss') }}
      </button>
    </div>

    <div v-if="!loaded" class="text-center py-12 text-neutral-500">…</div>

    <form v-else @submit.prevent="submit" class="space-y-5">
      <section v-if="submission" class="bg-surface border border-primary-500/30 rounded-lg shadow-sm overflow-hidden">
        <div class="p-4 flex flex-wrap items-start justify-between gap-3 border-b border-neutral-200">
          <div class="min-w-0">
            <h2 class="font-semibold text-sm">{{ t('purchase_submissions.editor_origin_title') }}</h2>
            <p class="text-sm text-neutral-700 mt-1 truncate">{{ submission.original_name }}</p>
            <p class="text-xs text-neutral-500 mt-1">{{ t('purchase_submissions.editor_origin_hint') }}</p>
            <p v-if="submission.note" class="text-sm text-neutral-600 mt-2">{{ submission.note }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button
              v-if="submissionCanPreviewInline"
              type="button"
              class="cursor-pointer whitespace-nowrap px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5"
              @click="pdfPreview.toggle()"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="pdfPreviewOpen ? ICONS.eyeOff : ICONS.eye" /></svg>
              {{ pdfPreviewOpen ? t('common.preview_side_hide') : t('common.preview_side_show') }}
            </button>
            <a
              :href="purchaseInvoiceSubmissionsApi.downloadUrl(submission.id)"
              target="_blank"
              rel="noopener"
              class="cursor-pointer whitespace-nowrap px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-4-4m4 4 4-4M5 20h14" /></svg>
              {{ t('purchase_submissions.download') }}
            </a>
          </div>
        </div>
        <div v-if="!submissionCanPreviewInline" class="bg-neutral-50 px-4 py-8 text-sm text-neutral-500 text-center">
          {{ t('purchase_submissions.no_inline_preview') }}
        </div>
      </section>

      <!-- DRAG & DROP PDF (jen nahoře u nové faktury, schovaný po prvním interaction) -->
      <div v-if="!isEdit && !submissionId && dropzoneVisible" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm max-md:p-4">
        <PdfDropzone ref="newPdfDropzone" accept-structured crop-photos :uploading="pdfUploading" :class="isPhone ? 'hidden' : ''" @file-dropped="onPdfDropped" @error="onPdfError" />
        <div v-if="isPhone" data-test="phone-upload-buttons" class="grid grid-cols-2 gap-2 [&_button]:h-12 [&_button]:w-full [&_button]:justify-center">
          <CapturePhotoButton filled :disabled="pdfUploading" @captured="onPdfDropped" />
          <button type="button" data-test="phone-pick-file" :class="btnOutline('neutral')" :disabled="pdfUploading" @click="pickDropzoneFile(newPdfDropzone)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
            {{ t('purchase_invoice.pdf.pick_file') }}
          </button>
        </div>
        <p v-if="isPhone && pdfUploading" class="text-sm text-primary-700 mt-2">{{ t('purchase_invoice.pdf.uploading') }}</p>
        <div v-else-if="!isPhone" class="mt-2 flex flex-wrap gap-2"><CapturePhotoButton :disabled="pdfUploading" @captured="onPdfDropped" /></div>
        <p class="text-xs text-neutral-500 mt-2">
          {{ t('purchase_invoice.extraction.ai_pending') }}
        </p>
      </div>

      <!-- Soubor připravený k nahrání u nové faktury (nahraje se po prvním uložení) -->
      <div v-if="!isEdit && !submissionId && pendingPdfFile" class="bg-success-50 border border-success-500/40 rounded-lg shadow-sm overflow-hidden">
        <!-- Zalomení jako u originálu na detailu: na telefonu se trojice tlačítek
             vedle názvu souboru nevejde, bez `flex-wrap` přelezla přes text i přes
             pravý okraj obrazovky (nahlášeno z mobilu 06.11.2026). -->
        <div class="flex flex-wrap items-center justify-between px-4 py-3 gap-3">
          <div class="flex items-center gap-3 min-w-0">
            <svg class="w-7 h-8 shrink-0" viewBox="0 0 32 36" xmlns="http://www.w3.org/2000/svg">
              <path fill="#dc2626" d="M4 2h16l8 8v22a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/>
              <path fill="#ffffff" opacity="0.35" d="M20 2v8h8z"/>
              <text x="16" y="26" fill="#ffffff" font-family="Arial,Helvetica,sans-serif" font-size="8" font-weight="700" text-anchor="middle" letter-spacing="0.3">PDF</text>
            </svg>
            <div class="min-w-0">
              <div class="font-medium text-sm truncate">{{ pendingPdfFile.name }}</div>
              <div class="text-xs text-success-700 flex items-center gap-1 whitespace-nowrap">
                <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                {{ t('purchase_invoice.pdf.pending_badge') }}
              </div>
            </div>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <button
              v-if="pendingPdfUrl"
              type="button"
              @click="pdfPreview.toggle()"
              class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
              {{ pdfPreviewOpen ? t('purchase_invoice.pdf.hide') : t('purchase_invoice.pdf.show') }}
            </button>
            <a
              v-if="pendingPdfUrl"
              :href="pendingPdfUrl"
              target="_blank"
              rel="noopener"
              class="cursor-pointer px-3 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap"
            >
              <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
              {{ t('purchase_invoice.pdf.open') }}
            </a>
            <button
              type="button"
              @click="clearPendingPdf"
              class="cursor-pointer px-3 h-9 text-sm border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
              {{ t('common.remove') }}
            </button>
          </div>
        </div>
        <div v-if="canHandoffPendingDocument" class="px-4 py-3 border-t border-success-500/30 bg-surface/70 flex flex-wrap items-center justify-between gap-3">
          <p class="text-sm text-neutral-700 max-w-2xl">
            {{ t('purchase_submissions.editor_handoff_hint') }}
          </p>
          <button
            type="button"
            data-testid="handoff-pending-document"
            :disabled="handoffUploading"
            :class="btnFilled('primary')"
            @click="handoffPendingDocument"
          >
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0L7 9m5-5 5 5M5 14v5a1 1 0 001 1h12a1 1 0 001-1v-5" />
            </svg>
            {{ handoffUploading
              ? t('purchase_submissions.uploading')
              : t('purchase_submissions.editor_handoff_action') }}
          </button>
        </div>
      </div>

      <!-- Existující PDF na detail/edit, náhled kreslí DocumentPreviewSplit -->

      <div v-if="existingPdf" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-b border-neutral-100">
          <div class="flex items-center gap-3 min-w-0">
            <svg class="w-7 h-8 shrink-0" viewBox="0 0 32 36" xmlns="http://www.w3.org/2000/svg">
              <path fill="#dc2626" d="M4 2h16l8 8v22a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/>
              <path fill="#ffffff" opacity="0.35" d="M20 2v8h8z"/>
              <text x="16" y="26" fill="#ffffff" font-family="Arial,Helvetica,sans-serif" font-size="8" font-weight="700" text-anchor="middle" letter-spacing="0.3">PDF</text>
            </svg>
            <div class="min-w-0">
              <div class="font-medium text-sm truncate">{{ existingPdf.name }}</div>
              <div v-if="existingPdf.size > 0" class="text-xs text-neutral-500">{{ Math.round(existingPdf.size / 1024) }} KiB</div>
              <div v-else class="text-xs text-neutral-400 font-mono">{{ existingPdf.hash?.slice(0, 12) }}…</div>
            </div>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <button
              v-if="invoiceId"
              type="button"
              @click="pdfPreviewOpen = !pdfPreviewOpen"
              class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
              {{ pdfPreviewOpen ? t('purchase_invoice.pdf.hide') : t('purchase_invoice.pdf.show') }}
            </button>
            <a
              v-if="invoiceId"
              :href="purchaseInvoicesApi.pdfUrl(invoiceId)"
              target="_blank"
              @click="downloadPdfToCompanyFolder($event, invoiceId, form.vendor_invoice_number)"
              class="cursor-pointer px-3 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap"
            >
              <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
              {{ t('purchase_invoice.pdf.open') }}
            </a>
            <button
              type="button"
              @click="onReplacePdf"
              class="cursor-pointer px-3 h-9 text-sm border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0 1 16.138 21H7.862a2 2 0 0 1-1.995-1.858L5 7m5 4v6m4-6v6M1 7h22M9 7V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"/></svg>
              {{ t('common.delete') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Replace dropzone když user vybere replace -->
      <div v-else-if="isEdit && dropzoneVisible" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm max-md:p-4">
        <PdfDropzone ref="replacePdfDropzone" crop-photos :uploading="pdfUploading" :class="isPhone ? 'hidden' : ''" @file-dropped="onPdfDropped" @error="onPdfError" />
        <div v-if="isPhone" data-test="phone-upload-buttons" class="grid grid-cols-2 gap-2 [&_button]:h-12 [&_button]:w-full [&_button]:justify-center">
          <CapturePhotoButton filled :disabled="pdfUploading" @captured="onPdfDropped" />
          <button type="button" data-test="phone-pick-file" :class="btnOutline('neutral')" :disabled="pdfUploading" @click="pickDropzoneFile(replacePdfDropzone)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
            {{ t('purchase_invoice.pdf.pick_file') }}
          </button>
        </div>
        <p v-if="isPhone && pdfUploading" class="text-sm text-primary-700 mt-2">{{ t('purchase_invoice.pdf.uploading') }}</p>
        <div v-else-if="!isPhone" class="mt-2 flex flex-wrap gap-2"><CapturePhotoButton :disabled="pdfUploading" @captured="onPdfDropped" /></div>
      </div>

      <!-- Box 1: Hlavička — vendor + typ + čísla + datumy + měna -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm"
        :class="compactDensity ? 'space-y-3' : 'space-y-4'">
        <h2 class="text-sm font-medium text-neutral-700 pb-2 border-b border-neutral-100">
          {{ t('purchase_invoice.fields.vendor') }} & {{ t('purchase_invoice.fields.document_kind') }}
        </h2>

        <!-- Vendor + document kind -->
        <div class="grid grid-cols-1 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)] gap-4">
          <div data-test="vendor-header" class="min-w-0">
            <div class="flex gap-2">
              <div class="flex-1 min-w-0">
                <VendorPicker
                  ref="vendorPickerRef"
                  v-model="form.vendor_id"
                  @selected="onVendorSelected"
                  @resolved="(v: Client | null) => { vendorCard = v; vendorResolvedFor = form.vendor_id }"
                />
              </div>
              <ClientRegistryCheck :client-id="registryCheckClientId" :client="vendorCardForForm" icon-only button-class="mt-[26px]" @updated="onVendorRegistryUpdated" />
              <button type="button" data-test="new-vendor" @click="vendorModalOpen = true"
                class="cursor-pointer shrink-0 h-9 px-3 mt-[26px] inline-flex items-center gap-1.5 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md text-sm font-medium"
                :title="t('purchase_invoice.new_vendor')" :aria-label="t('purchase_invoice.new_vendor')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
                </svg>
                <span class="hidden sm:inline">{{ t('client.partner_info.new_short') }}</span>
              </button>
            </div>
            <PartnerIdentityLine :client="vendorCardForForm" :document-has-vat="totals.vat !== 0" :extra-parts="vendorAccountParts"
              :document-check="vendorDicCheck" :can-take-from-card="canTakeVendorFromCard" @take-from-card="partnerFromCardOpen = true" />
            <PartnerFromCardDialog v-if="partnerFromCardOpen && invoiceId" kind="purchase" :invoice-id="invoiceId"
              @close="partnerFromCardOpen = false" @applied="onVendorTakenFromCard" />
          </div>
          <div>
            <label class="block text-sm text-neutral-700 mb-1">{{ t('purchase_invoice.fields.document_kind') }}</label>
            <select v-model="form.document_kind" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option value="invoice">{{ t('purchase_invoice.document_kind.invoice') }}</option>
              <option value="receipt">{{ t('purchase_invoice.document_kind.receipt') }}</option>
              <option value="credit_note">{{ t('purchase_invoice.document_kind.credit_note') }}</option>
              <option value="advance">{{ t('purchase_invoice.document_kind.advance') }}</option>
              <option value="tax_document">{{ t('purchase_invoice.document_kind.tax_document') }}</option>
            </select>
          </div>
        </div>

        <!-- Dobropis: vazba na opravovanou přijatou fakturu (migrace 1096) -->
        <div v-if="form.document_kind === 'credit_note'"
             class="rounded-md border border-amber-200 bg-amber-50/60 px-3 py-2.5">
          <label class="block text-sm font-medium text-neutral-700 mb-1">
            {{ t('purchase_invoice.credit_note_link.label') }}
          </label>
          <select v-model="form.parent_purchase_invoice_id"
                  :disabled="!form.vendor_id || parentCandidatesLoading"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm disabled:opacity-60">
            <option :value="null">{{ t('purchase_invoice.credit_note_link.none') }}</option>
            <option v-for="c in parentCandidates" :key="c.id" :value="c.id">
              {{ c.vendor_invoice_number }} · {{ c.issue_date }} · {{ formatMoney(c.total_with_vat, c.currency) }}
            </option>
          </select>
          <p class="text-xs text-neutral-500 mt-1">
            <span v-if="parentCandidatesLoading">{{ t('common.loading') }}</span>
            <span v-else-if="!form.vendor_id">{{ t('purchase_invoice.credit_note_link.pick_vendor') }}</span>
            <span v-else-if="parentCandidates.length === 0">{{ t('purchase_invoice.credit_note_link.no_candidates') }}</span>
            <span v-else>{{ t('purchase_invoice.credit_note_link.hint') }}</span>
          </p>
          <!-- Kladný dobropis: ve výkazech DPH by se plnění přičetlo, v deníku obrátilo a zápočet
               ho odmítne. Otočení znaménka mění jen formulář; uloží se běžným uložením. -->
          <div v-if="creditNotePositive" data-test="credit-note-positive"
               class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-300 bg-amber-100/70 px-3 py-2 text-sm text-amber-900">
            <span class="min-w-0">⚠ {{ t('purchase_invoice.credit_note_link.positive_total') }}</span>
            <button v-if="canFlipCreditNoteSign" type="button" :class="btnOutlineSm('warning')" class="whitespace-nowrap" data-test="credit-note-flip-sign" @click="flipCreditNoteSign">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
              {{ t('purchase_invoice.credit_note_link.flip_sign') }}
            </button>
          </div>
        </div>

        <!-- DDKP (daňový doklad k platbě §28 ZDPH): vazba na uhrazenou zálohu -->
        <div v-if="form.document_kind === 'tax_document'"
             class="rounded-md border border-primary-200 bg-primary-50/60 px-3 py-2.5">
          <label class="block text-sm font-medium text-neutral-700 mb-1">
            {{ t('purchase_invoice.tax_document_link.label') }}
          </label>
          <select v-model="form.parent_purchase_invoice_id"
                  :disabled="!form.vendor_id || parentCandidatesLoading"
                  class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm disabled:opacity-60">
            <option :value="null">{{ t('purchase_invoice.tax_document_link.none') }}</option>
            <option v-for="c in parentCandidates" :key="c.id" :value="c.id">
              {{ c.vendor_invoice_number }} · {{ c.issue_date }} · {{ formatMoney(c.total_with_vat, c.currency) }}
            </option>
          </select>
          <p class="text-xs text-neutral-500 mt-1">
            <span v-if="parentCandidatesLoading">{{ t('common.loading') }}</span>
            <span v-else-if="!form.vendor_id">{{ t('purchase_invoice.tax_document_link.pick_vendor') }}</span>
            <span v-else-if="parentCandidates.length === 0">{{ t('purchase_invoice.tax_document_link.no_candidates') }}</span>
            <span v-else>{{ t('purchase_invoice.tax_document_link.hint') }}</span>
          </p>
        </div>

        <!-- Konečná faktura: vyúčtování poskytnuté zálohy (a odpočet zálohy s DDKP) -->
        <div v-if="form.document_kind === 'invoice' && auth.canWrite('purchase_invoices')"
             class="rounded-md border border-primary-200 bg-primary-50/60 px-3 py-2.5 space-y-2" data-test="editor-advance">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm text-neutral-700 min-w-0">
              {{ linkedAdvances.length > 0
                ? (linkedAdvances.length === 1 ? t('purchase_invoice.advance_link.linked_to') : t('purchase_invoice.advance_link.linked_to_many'))
                : t('purchase_invoice.advance_link.none') }}
            </span>
            <div class="flex flex-wrap gap-2">
              <button type="button" :class="btnOutline('primary')" data-test="editor-advance-add"
                :disabled="advanceBusy || advanceLinkDisabledReason !== null"
                :title="advanceLinkDisabledReason ?? undefined" @click="advancePickerOpen = true">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="linkedAdvances.length > 0 ? ICONS.plus : ICONS.link" /></svg>
                {{ linkedAdvances.length > 0 ? t('purchase_invoice.advance_link.add_more') : t('purchase_invoice.advance_link.pair') }}
              </button>
              <button v-if="advancesMissingDeduction.length > 1" type="button" :class="btnFilled('warning')"
                @click="addAllAdvanceDeductionLines" data-test="add-advance-deduction-all">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                {{ t('purchase_invoice.advance_deduction.add_all') }}
              </button>
            </div>
          </div>
          <p v-if="linkedAdvances.length === 0 && advanceLinkDisabledReason" class="text-xs text-neutral-500">{{ advanceLinkDisabledReason }}</p>
          <ul v-if="linkedAdvances.length > 0" class="space-y-2">
            <li v-for="adv in linkedAdvances" :key="adv.id" data-test="editor-advance-row"
                class="rounded-md border border-primary-200 bg-surface px-3 py-2 space-y-1.5">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-sm min-w-0">
                  <span class="font-mono font-medium">{{ advanceLabel(adv) }}</span>
                  <span class="text-neutral-500 font-mono ml-1">({{ formatMoney(adv.total_with_vat, adv.currency) }})</span>
                </span>
                <div class="flex flex-wrap items-center gap-2">
                  <label v-if="advancePartial(adv.id) && !hasAdvanceDeductionLine(adv.id) && !advanceDeductionExhausted(adv.id)"
                    class="flex items-center gap-1.5 text-xs text-neutral-600 whitespace-nowrap">
                    {{ t('purchase_invoice.advance_deduction.amount') }}
                    <input type="number" step="0.01" min="0.01" :max="advanceDeductionInfo[adv.id]?.remaining"
                      class="w-32 h-8 px-2 border border-neutral-300 rounded-md text-sm font-mono text-right"
                      :value="deductionAmountFor(adv.id)" data-test="advance-deduction-amount"
                      @input="advanceDeductionAmount[adv.id] = ($event.target as HTMLInputElement).value === '' ? null : Number(($event.target as HTMLInputElement).value)" />
                  </label>
                  <button v-if="advanceHasDdkp(adv.id) && !hasAdvanceDeductionLine(adv.id) && !advanceDeductionExhausted(adv.id)" type="button" :class="btnFilledSm('warning')"
                    @click="addAdvanceDeductionLines(adv)" data-test="add-advance-deduction">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                    {{ t(advanceDeductionInfo[adv.id]?.tax_document ? 'purchase_invoice.advance_deduction.add' : 'purchase_invoice.advance_deduction.add_opening') }}
                  </button>
                  <button type="button" :class="btnOutlineSm('neutral')" :disabled="advanceBusy"
                    @click="unlinkAdvanceInEditor(adv)" data-test="editor-advance-unlink">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                    {{ t('purchase_invoice.advance_link.unlink_one') }}
                  </button>
                </div>
              </div>
              <p v-if="advanceDeductionExhausted(adv.id) && !hasAdvanceDeductionLine(adv.id)" class="text-xs text-warning-700"
                data-test="advance-deduction-exhausted">{{ t('purchase_invoice.advance_deduction.exhausted') }}</p>
              <p v-else-if="advanceHasDdkp(adv.id) && !hasAdvanceDeductionLine(adv.id)" class="text-xs text-warning-700">
                {{ t(advanceDeductionInfo[adv.id]?.tax_document ? 'purchase_invoice.advance_deduction.missing' : 'purchase_invoice.advance_deduction.missing_opening') }}
              </p>
              <p v-else-if="hasAdvanceDeductionLine(adv.id)" class="text-xs text-neutral-600">{{ t('purchase_invoice.advance_deduction.present') }}</p>
              <p v-else-if="advanceDeductionInfo[adv.id]" class="text-xs text-neutral-600">{{ t('purchase_invoice.advance_deduction.no_ddkp') }}</p>
              <p v-if="advancePartial(adv.id) && !hasAdvanceDeductionLine(adv.id) && Number(advanceDeductionInfo[adv.id]?.drawn) > 0.005"
                class="text-xs text-neutral-600" data-test="advance-deduction-remaining">
                {{ t(advanceDeductionInfo[adv.id]?.tax_document ? 'purchase_invoice.advance_deduction.remaining' : 'purchase_invoice.advance_deduction.remaining_opening', {
                  total: formatMoney(advanceDeductionInfo[adv.id]?.total ?? 0, adv.currency),
                  drawn: formatMoney(advanceDeductionInfo[adv.id]?.drawn ?? 0, adv.currency),
                  remaining: formatMoney(advanceDeductionInfo[adv.id]?.remaining ?? 0, adv.currency),
                }) }}
              </p>
              <p v-if="advancePartial(adv.id) && !hasAdvanceDeductionLine(adv.id) && !advanceDeductionExhausted(adv.id)"
                class="text-xs text-neutral-500">{{ t('purchase_invoice.advance_deduction.amount_hint') }}</p>
              <p v-if="advanceDeductionInfo[adv.id]?.opening_reason === 'before_accounting_start'" class="text-xs text-warning-700"
                data-test="advance-opening-before-start">{{ t('purchase_invoice.advance_deduction.opening_before_start_hint') }}</p>
              <p v-else-if="advanceDeductionInfo[adv.id]?.opening_balance" class="text-xs text-neutral-600"
                data-test="advance-opening-hint">{{ t('purchase_invoice.advance_deduction.opening_hint') }}</p>
            </li>
          </ul>
          <label v-if="advanceOverpaymentAvailable" class="flex items-start gap-2 text-sm text-neutral-700" data-test="advance-overpayment">
            <input v-model="form.advance_overpayment" type="checkbox" class="mt-0.5 rounded border-neutral-300" />
            <span>
              {{ t('purchase_invoice.advance_deduction.overpayment') }}
              <span class="block text-xs text-neutral-500">{{ t('purchase_invoice.advance_deduction.overpayment_hint') }}</span>
              <span v-if="form.advance_overpayment && totals.with_vat < -0.005" class="block text-xs text-primary-700" data-test="advance-overpayment-amount">
                {{ t('purchase_invoice.advance_deduction.overpayment_amount', { amount: formatMoney(-totals.with_vat, linkedAdvances[0]?.currency ?? '') }) }}
              </span>
            </span>
          </label>
        </div>
        <AdvancePickerModal :open="advancePickerOpen"
          :title="t('purchase_invoice.advance_link.modal_title')"
          :empty-text="t('purchase_invoice.advance_link.no_candidates')"
          :load="loadAdvanceCandidates" :busy="advanceBusy"
          @pick="pickAdvance" @close="advancePickerOpen = false" />

        <!-- Vendor invoice number + our varsymbol -->
        <div data-invoice-compact-numbers class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div data-density-field>
            <label :for="`${fieldHintId}-vendor-number`" class="block text-sm text-neutral-700 mb-1">
              {{ t(compactDensity ? 'purchase_invoice.fields.vendor_invoice_number_short' : 'purchase_invoice.fields.vendor_invoice_number') }}
              <span class="text-danger-500">*</span>
            </label>
            <input :id="`${fieldHintId}-vendor-number`" v-model="form.vendor_invoice_number" type="text" maxlength="50" required
                   class="w-full h-10 px-3 border rounded-md text-sm font-mono"
                   :class="fieldErr('vendor_invoice_number') ? 'border-danger-500/40' : 'border-neutral-300'" />
            <DocumentFieldHint class="text-xs text-neutral-500 mt-1 max-md:hidden">{{ t('purchase_invoice.fields.vendor_invoice_number_hint') }}</DocumentFieldHint>
            <p v-if="fieldErr('vendor_invoice_number')" class="text-xs text-danger-600 mt-1">{{ fieldErr('vendor_invoice_number') }}</p>
          </div>
          <div data-density-field>
            <div data-density-label class="flex items-center gap-1 mb-1">
              <label :for="`${fieldHintId}-varsymbol-input`" class="text-sm text-neutral-700">{{ t('purchase_invoice.fields.varsymbol') }}</label>
              <InfoToggle v-model="fieldHintOpen.varsymbol" :controls="`${fieldHintId}-varsymbol`" />
            </div>
            <input :id="`${fieldHintId}-varsymbol-input`" v-model="form.varsymbol" type="text" maxlength="20"
                   class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono"
                   :placeholder="t('purchase_invoice.fields.varsymbol_placeholder')" />
            <p v-show="fieldHintOpen.varsymbol" :id="`${fieldHintId}-varsymbol`" data-test="hint-varsymbol" class="text-xs text-neutral-500 mt-1">{{ t('purchase_invoice.fields.varsymbol_hint') }}</p>
          </div>
          <NumberSeriesSelect v-if="!form.varsymbol" class="sm:col-span-2" data-invoice-compact-number-series
            :scope="{ module: 'purchase-invoices' }" v-model="numberSeriesId" />
        </div>

        <!-- Dates -->
        <div data-invoice-compact-dates class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-3">
          <div data-density-field data-invoice-compact-date>
            <label :for="`${fieldHintId}-issue-date`" class="block text-sm text-neutral-700 mb-1">
              {{ t(compactDensity ? 'common.document_dates.issue' : 'purchase_invoice.fields.issue_date') }}
              <span class="text-danger-500">*</span>
            </label>
            <DateInput :input-id="`${fieldHintId}-issue-date`" data-density-control v-model="form.issue_date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <div data-density-field data-invoice-compact-date>
            <label :for="`${fieldHintId}-tax-date`" class="block text-sm text-neutral-700 mb-1">
              {{ t(compactDensity ? 'common.document_dates.tax' : 'purchase_invoice.fields.tax_date') }}
            </label>
            <DateInput :input-id="`${fieldHintId}-tax-date`" data-density-control v-model="form.tax_date" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <div data-density-field data-invoice-compact-date>
            <label :for="`${fieldHintId}-due-date`" class="block text-sm text-neutral-700 mb-1">
              {{ t(compactDensity ? 'common.document_dates.due' : 'purchase_invoice.fields.due_date') }}
              <span class="text-danger-500">*</span>
            </label>
            <DateInput :input-id="`${fieldHintId}-due-date`" data-density-control v-model="form.due_date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <div data-density-field data-invoice-compact-date>
            <label :for="`${fieldHintId}-received-at`" class="block text-sm text-neutral-700 mb-1">
              {{ t(compactDensity ? 'common.document_dates.receipt' : 'purchase_invoice.fields.received_at') }}
            </label>
            <DateInput :input-id="`${fieldHintId}-received-at`" data-density-control v-model="form.received_at" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <!-- Datum dodání je EVIDENČNÍ vstup § 25 (DUZP zůstává v tax_date), proto až
               za povinnými daty a jen s vysvětlením, k čemu slouží. -->
          <div data-density-field data-invoice-compact-date>
            <div data-density-label class="flex items-center gap-1 mb-1">
              <label :for="`${fieldHintId}-delivery-date`" class="text-sm text-neutral-700">
                {{ t(compactDensity ? 'common.document_dates.delivery' : 'purchase_invoice.fields.delivery_date') }}
              </label>
              <InfoToggle v-model="fieldHintOpen.delivery" :controls="`${fieldHintId}-delivery`" />
            </div>
            <DateInput :input-id="`${fieldHintId}-delivery-date`" data-density-control v-model="form.delivery_date" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
        </div>
        <p v-show="fieldHintOpen.delivery" :id="`${fieldHintId}-delivery`" data-test="hint-delivery-date" class="text-xs text-neutral-500 -mt-2">{{ t('purchase_invoice.fields.delivery_date_hint') }}</p>
        <!-- RC: DPH období se řídí DUZP (§ 25 / § 24), ne datem vystavení — issue #117 -->
        <div v-if="form.reverse_charge" data-test="hint-tax-date-rc" class="text-xs text-neutral-500 -mt-2">
          <p>
            {{ t('purchase_invoice.fields.tax_date_rc_hint') }}
            <InfoToggle v-model="fieldHintOpen.rc" variant="link" :controls="`${fieldHintId}-rc`" />
          </p>
          <p v-show="fieldHintOpen.rc" :id="`${fieldHintId}-rc`" class="mt-1">{{ t('purchase_invoice.fields.tax_date_rc_hint_more') }}</p>
        </div>
        <!-- Období odpočtu (§ 73/1/a) — issue #9: uživatel musí z formuláře poznat, do
             kterého období DPH doklad půjde a proč, ne to zjišťovat až z Knihy DPH. -->
        <div v-else-if="vatClaim && (vatClaim.basis === 'received_at' || !compactDensity || !tipDismissed)" class="-mt-2 text-xs rounded-md px-3 py-2"
             :class="vatClaim.basis === 'received_at'
               ? 'bg-warning-50 text-warning-700 border border-warning-500/30'
               : 'bg-neutral-50 text-neutral-600 border border-neutral-200 max-md:hidden'">
          <p data-test="hint-vat-claim">
            {{ t('purchase_invoice.fields.vat_claim_hint', {
              period: vatClaimPeriodLabel,
              basis: t('purchase_invoice.fields.vat_claim_basis.' + vatClaim.basis),
            }) }}
            <InfoToggle v-model="fieldHintOpen.vatClaim" variant="link" :controls="`${fieldHintId}-vat-claim`" />
          </p>
          <DocumentTipDismiss v-if="compactDensity && vatClaim.basis !== 'received_at'" @dismiss="tipDismissed = true" />
          <p v-show="fieldHintOpen.vatClaim" :id="`${fieldHintId}-vat-claim`" class="mt-1">{{ t('purchase_invoice.fields.vat_claim_hint_more') }}</p>
          <p v-if="vatClaim.basis === 'received_at'" class="mt-1">
            {{ t('purchase_invoice.fields.vat_claim_received_note') }}
          </p>
        </div>

        <!-- Currency + exchange rate -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <div data-test="currency-language-row" class="flex flex-wrap items-end gap-x-2 gap-y-3">
              <div class="flex-1 min-w-[12rem]">
                <label class="block text-sm text-neutral-700 mb-1">{{ t('purchase_invoice.fields.currency') }} <span class="text-danger-500">*</span></label>
                <div class="flex items-center gap-2">
                  <select v-model="form.currency_id" required class="flex-1 min-w-0 h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                    <option :value="null">—</option>
                    <option v-for="c in currencyOptions" :key="c.id" :value="c.id">
                      {{ c.code }}{{ !c.is_active ? ' · ' + t('purchase_invoice.fields.currency_purchase_only') : '' }}
                    </option>
                  </select>
                  <button
                    type="button"
                    @click="showAddCurrency = true"
                    class="cursor-pointer h-10 px-3 text-sm border border-neutral-300 rounded-md hover:bg-neutral-50 whitespace-nowrap"
                    :title="t('purchase_invoice.fields.currency_add_hint')"
                  >+ měna</button>
                </div>
              </div>
              <div data-test="document-language" class="w-28 shrink-0">
                <label :for="`${fieldHintId}-language`" class="block text-sm text-neutral-700 mb-1 whitespace-nowrap">{{ t('purchase_invoice.fields.language') }}</label>
                <select :id="`${fieldHintId}-language`" v-model="form.language" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                  <option value="cs">CS</option>
                  <option value="en">EN</option>
                </select>
              </div>
            </div>
            <p v-if="form.currency_id && !currencyOptions.find(c => c.id === form.currency_id)?.is_active"
               class="text-xs text-neutral-500 mt-1">
              {{ t('purchase_invoice.fields.currency_inactive_hint') }}
            </p>
          </div>
          <ExchangeRateInput
            v-if="showExchangeRate"
            v-model="form.exchange_rate"
            :currency="currencyCode"
            :rate-date="form.tax_date || form.issue_date"
            @cnb-loaded="(v) => { form.exchange_rate_date = v.rate_date; form.exchange_rate_source = 'cnb' }"
            @source-change="(s) => form.exchange_rate_source = s"
          />
        </div>

        <!-- Reverse charge + fixed asset -->
        <div class="flex flex-wrap items-center gap-6 pt-2 border-t border-neutral-100">
          <label class="inline-flex items-center gap-2 text-sm">
            <input type="checkbox" v-model="form.reverse_charge" class="rounded" />
            {{ t('purchase_invoice.fields.reverse_charge') }}
          </label>
          <label class="inline-flex items-center gap-2 text-sm" :title="t('purchase_invoice.fields.vendor_is_vat_payer_hint')">
            <input type="checkbox" v-model="form.vendor_is_vat_payer" @change="onVendorVatPayerToggle" class="rounded" />
            <span :class="!form.vendor_is_vat_payer ? 'text-warning-700' : ''">{{ t('purchase_invoice.fields.vendor_is_vat_payer') }}</span>
            <span v-if="vendorVatStatusLoading" class="text-xs text-neutral-400">…</span>
          </label>
          <!-- Odvozeno z položek (§DM) — read-only, aby nevznikl druhý zdroj pravdy. -->
          <span
            class="inline-flex items-center gap-2 text-sm text-neutral-500"
            :title="t('purchase_invoice.fields.is_fixed_asset_derived_hint')"
          >
            <input type="checkbox" :checked="derivedIsFixedAsset" disabled class="rounded opacity-60" />
            {{ t('purchase_invoice.fields.is_fixed_asset') }}
          </span>
          <label class="inline-flex items-center gap-2 text-sm" :title="t('purchase_invoice.fields.prices_include_vat_hint')">
            <input type="checkbox" v-model="form.prices_include_vat" class="rounded" />
            {{ t('purchase_invoice.fields.prices_include_vat') }}
          </label>
        </div>
      </div>

      <!-- Box 2: Položky -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm">
        <header class="flex items-center justify-between px-5 py-3 border-b border-neutral-100">
          <h2 class="text-sm font-medium text-neutral-700">{{ t('purchase_invoice.items.title') }}</h2>
          <div class="flex flex-wrap items-center justify-end gap-3">
            <button v-if="accountingViewAllowed && form.items.length > 0" type="button" data-test="accounting-view-toggle"
              :aria-pressed="accountingView" :title="t('accounting_view.hint')"
              :class="[btnOutline(accountingView ? 'primary' : 'neutral'), 'h-8!', accountingView ? 'bg-primary-50' : '']"
              @click="toggleAccountingView">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.book" /></svg>
              {{ accountingView ? t('accounting_view.hide') : t('accounting_view.show') }}
            </button>
            <button type="button" @click="addTextItem" data-test="purchase-add-text-row" :title="t('invoice.text_row_hint')"
              :class="[btnOutline('neutral'), 'h-8 whitespace-nowrap']">
              {{ t('invoice.add_text_row') }}
            </button>
            <button type="button" @click="addItem()" class="cursor-pointer px-3 h-8 text-sm bg-primary-600 hover:bg-primary-700 text-white rounded-md font-medium inline-flex items-center gap-1.5 whitespace-nowrap">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
              {{ t('purchase_invoice.items.add') }}
            </button>
          </div>
        </header>
        <div v-if="vendorHistoryVisible && vendorHistory" data-test="vendor-history"
          class="mx-5 mt-3 flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-sm"
          :class="vendorHistoryWarns ? 'border-warning-300 bg-warning-50' : 'border-primary-200 bg-primary-50'">
          <span v-if="vendorHistoryWarns" class="text-neutral-800" data-test="vendor-history-warning">
            {{ t(`purchase_invoice.vendor_history.warning_${vendorHistory.basis ?? 'vendor'}`, { fallback: vendorHistoryFallback, account: vendorHistory.account_code, hits: vendorHistory.hits, total: vendorHistory.total }) }}
          </span>
          <span v-else class="inline-flex items-center rounded-full bg-surface px-2 py-0.5 font-medium text-primary-700"
            :title="t(`purchase_invoice.vendor_history.hint_${vendorHistory.basis ?? 'vendor'}`)">
            {{ t('purchase_invoice.vendor_history.chip', { account: vendorHistory.account_code, hits: vendorHistory.hits, total: vendorHistory.total }) }}
          </span>
          <span v-if="vendorHistory.account_name" class="text-xs text-neutral-600">{{ vendorHistory.account_name }}</span>
          <button type="button" data-test="vendor-history-apply"
            :class="[btnOutline(vendorHistoryWarns ? 'warning' : 'primary'), 'h-8!']" @click="applyVendorHistory">
            {{ vendorHistoryWarns ? t('purchase_invoice.vendor_history.fix', { account: vendorHistory.account_code }) : t('purchase_invoice.vendor_history.apply') }}
          </button>
          <button type="button" class="cursor-pointer text-xs text-neutral-500 hover:underline" @click="vendorHistoryDismissed = true">
            {{ t('purchase_invoice.vendor_history.dismiss') }}
          </button>
        </div>
        <EmptyState v-if="form.items.length === 0" dense icon="doc"
          :title="t('purchase_invoice.items.empty')" :cta="t('purchase_invoice.items.add')" @action="addItem()" />
        <!-- Desktop: tabulka -->
        <div v-else class="hidden md:block overflow-x-auto">
        <table class="w-full text-sm border-collapse">
          <thead>
            <tr class="text-xs text-neutral-500 bg-neutral-50">
              <th class="text-left py-2 pl-5 pr-2 font-normal min-w-48" data-test="item-description-header">{{ t('purchase_invoice.items.description') }}</th>
              <th class="text-right py-2 px-1 font-normal w-20">{{ t('purchase_invoice.items.quantity') }}</th>
              <th class="text-left py-2 px-1 font-normal w-20">{{ t('purchase_invoice.items.unit') }}</th>
              <th class="text-right py-2 px-1 font-normal w-28">{{ unitPriceHeaderLabel }}</th>
              <th class="text-left py-2 px-1 font-normal w-24">{{ t('purchase_invoice.items.vat_rate') }}</th>
              <th v-if="!accountingView" class="text-left py-2 px-1 font-normal w-36">{{ t('purchase_invoice.items.expense_kind') }}</th>
              <th class="text-right py-2 px-1 font-normal w-28">{{ t('purchase_invoice.items.total_with_vat') }}</th>
              <th class="pr-3" :class="accountingView ? 'w-20' : 'w-10'"></th>
            </tr>
          </thead>
          <tbody>
            <template v-for="(it, i) in form.items" :key="rowKey(it)">
            <tr v-if="isTextItem(it)" class="border-t border-neutral-200 bg-neutral-50/60" data-test="purchase-text-row">
              <td :colspan="itemColumns - 1" class="py-2 pl-5 pr-2">
                <textarea v-model="it.description" rows="2" data-row-input="pur-text"
                  :aria-label="t('invoice.text_row')" :placeholder="t('invoice.text_row_placeholder')"
                  class="block w-full min-h-9 max-h-40 px-2 py-1.5 border border-neutral-300 rounded text-sm bg-surface resize-y [field-sizing:content]" />
                <p v-if="fieldErr(`items.${i}.description`)" class="mt-1 text-xs text-danger-600">{{ fieldErr(`items.${i}.description`) }}</p>
              </td>
              <td class="py-2 pr-3 text-right">
                <button type="button" @click="removeItem(i)" :title="t('common.delete')" :aria-label="t('common.delete')" :class="btnIconSm('danger')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                </button>
              </td>
            </tr>
            <template v-else>
            <tr class="border-t border-neutral-200 align-top" :class="needsKindAttention(it) ? (accountingView ? 'bg-danger-50/40' : 'bg-danger-50/40 outline outline-2 -outline-offset-2 outline-danger-500/60') : ''">
              <td class="py-2 pl-5 pr-2">
                <div class="flex items-start gap-1">
                <StockDescriptionField
                  class="min-w-0 flex-1"
                  v-model:description="it.description"
                  :stock-item-id="it.stock_item_id ?? null"
                  :stock-enabled="stockEnabled"
                  :options="stockRowOptions[i] ?? []"
                  :loading="stockRowLoading[i]"
                  :selected-option="stockSelectedFor(it)"
                  :placeholder="t('purchase_invoice.items.description')"
                  :invalid="!!fieldErr(`items.${i}.description`)"
                  row-input-marker="pur-item"
                  :no-results-label="t('common.no_results')"
                  :keep-free-text-label="t('common.keep_free_text')"
                  :unlink-label="t('common.unlink_stock')"
                  @search="(q: string) => onStockSearch(i, q)"
                  @select="(v: number | null) => onStockSelect(i, v)"
                />
                <ItemDimensionsToggle v-if="docDims.enabled.value" class="mt-1"
                  :open="docDims.isItemOpen(it)" :filled="docDims.itemHasDims(it)" :disabled="!docDims.canEdit.value"
                  @toggle="docDims.toggleItem(it)" />
                </div>
                <label v-if="canSelectDirectConsumption(it)" class="mt-1 flex items-center gap-2 text-xs">
                  <input v-model="it.stock_direct_consumption" type="checkbox" class="form-checkbox" />
                  {{ t('stock.direct_consumption.mark') }}
                </label>
                <p v-if="fieldErr(`items.${i}.description`)" class="text-xs text-danger-600 mt-1">{{ fieldErr(`items.${i}.description`) }}</p>
                <span v-if="it.advance_purchase_invoice_id" class="inline-flex mt-1 px-1.5 py-0.5 rounded text-xs bg-primary-50 text-primary-700 border border-primary-200"
                  :title="t('purchase_invoice.advance_deduction.badge_hint')">{{ t('purchase_invoice.advance_deduction.badge') }}</span>
                <AccrualSuggestionHint v-if="!accountingView && accrualSuggestionFor(it)"
                  :from="accrualSuggestionFor(it)!.from" :to="accrualSuggestionFor(it)!.to"
                  @apply="applyAccrualSuggestion(it)" @dismiss="dismissAccrualSuggestion(it)" />
              </td>
              <td class="py-2 px-1">
                <DurationInput v-if="isTimeItem(it)" v-model="it.quantity" v-model:duration-minutes="it.duration_minutes" :allow-negative="true" />
                <input v-else v-model="it.quantity" v-math="2" type="text" inputmode="decimal" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono" />
                <ConvertToTextItem v-if="canConvertToTextItem(it)" @convert="convertToTextItem(i)" />
              </td>
              <td class="py-2 px-1">
                <select v-model="it.unit" data-item-unit @change="onItemUnitChange(it)" class="w-full h-9 px-1 border border-neutral-300 rounded bg-surface text-sm">
                  <option v-for="u in units" :key="u.code" :value="u.code">{{ u.code }}</option>
                </select>
              </td>
              <td class="py-2 px-1">
                <input v-model="it.unit_price_without_vat" v-math="6" type="text" inputmode="decimal" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono" />
              </td>
              <td class="py-2 px-1">
                <select v-model.number="it.vat_rate_id" class="w-full h-9 px-1 border border-neutral-300 rounded bg-surface text-sm">
                  <option v-for="v in vatRates" :key="v.id" :value="v.id">{{ vatRateLabel(v) }}</option>
                </select>
              </td>
              <td v-if="!accountingView" class="py-2 px-1">
                <div class="flex items-center gap-1">
                  <select
                    v-model="it.expense_kind"
                    :title="t('purchase_invoice.items.expense_kind_hint')"
                    class="min-w-0 flex-1 h-9 px-1 border rounded bg-surface text-sm"
                    :class="needsKindAttention(it) ? 'border-danger-500' : 'border-neutral-300'"
                  >
                    <option :value="null">{{ t('purchase_invoice.items.expense_kind_unset') }}</option>
                    <option v-for="k in EXPENSE_KINDS" :key="k" :value="k">{{ t(`purchase_invoice.expense_kind.${k}`) }}</option>
                  </select>
                  <button type="button" data-test="item-details-toggle"
                    :title="itemDetailsOpen.has(it) ? t('purchase_invoice.items.details_close') : t('purchase_invoice.items.details_open')"
                    :aria-expanded="itemDetailsOpen.has(it)"
                    class="shrink-0 w-7 h-7 inline-flex items-center justify-center rounded border"
                    :class="itemDetailsFilled(it)
                      ? 'border-primary-300 bg-primary-50 text-primary-700'
                      : itemDetailsOpen.has(it) ? 'border-neutral-300 bg-neutral-100 text-neutral-700' : 'border-transparent text-neutral-400 hover:text-neutral-700 hover:border-neutral-300'"
                    @click="toggleItemDetails(it)">
                    <svg class="w-4 h-4 transition-transform" :class="itemDetailsOpen.has(it) ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
                  </button>
                </div>
                <div v-if="aiProposalFor(it) && it.expense_kind !== aiProposalFor(it)!.kind" class="mt-1 flex flex-wrap items-center gap-1 text-xs text-neutral-600">
                  <span :title="aiProposalFor(it)!.reason">{{ t('purchase_invoice.extraction_review.proposal', { kind: t(`purchase_invoice.expense_kind.${aiProposalFor(it)!.kind}`), pct: Math.round(aiProposalFor(it)!.confidence * 100) }) }}</span>
                  <button type="button" class="text-primary-600 hover:underline" @click="it.expense_kind = aiProposalFor(it)!.kind">{{ t('purchase_invoice.extraction_review.apply') }}</button>
                </div>
                <ExpenseKindSuggestionHint
                  v-if="suggestionFor(it)"
                  :suggestion="suggestionFor(it)!"
                  @apply="applySuggestion(it)"
                  @dismiss="dismissSuggestion(it)"
                />
                <button v-if="hasAccrual(it)" type="button" data-test="item-accrual-badge" :disabled="!accountingViewAllowed"
                  :title="accrualBadgeTitle(it)" @click="toggleAccountingView"
                  class="mt-1 inline-flex items-center px-1.5 py-0.5 rounded text-xs bg-primary-50 text-primary-700 border border-primary-200 whitespace-nowrap">{{ t('purchase_invoice.items.accrual_badge') }}</button>
              </td>
              <td class="py-2 px-1">
                <input :value="itemTotal(it).with" @change="setItemGross(it, ($event.target as HTMLInputElement).value)"
                  type="text" inputmode="decimal" :title="t('purchase_invoice.items.gross_edit_hint')"
                  class="w-full h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono" />
              </td>
              <td class="py-2 px-1 pr-3">
                <div class="flex items-center justify-end gap-1">
                  <button v-if="accountingView" type="button" data-test="item-details-toggle"
                    :title="itemDetailsOpen.has(it) ? t('purchase_invoice.items.details_close') : t('purchase_invoice.items.details_open')"
                    :aria-expanded="itemDetailsOpen.has(it)"
                    class="shrink-0 w-8 h-8 inline-flex items-center justify-center rounded border"
                    :class="itemDetailsFilled(it)
                      ? 'border-primary-300 bg-primary-50 text-primary-700'
                      : itemDetailsOpen.has(it) ? 'border-neutral-300 bg-neutral-100 text-neutral-700' : 'border-transparent text-neutral-400 hover:text-neutral-700 hover:border-neutral-300'"
                    @click="toggleItemDetails(it)">
                    <svg class="w-4 h-4 transition-transform" :class="itemDetailsOpen.has(it) ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
                  </button>
                  <button type="button" @click="removeItem(i)" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center text-neutral-400 hover:text-danger-600 hover:bg-danger-50 rounded" :title="t('purchase_invoice.items.remove')">✕</button>
                </div>
              </td>
            </tr>
            <!-- Účetní pohled: účet, druh a časové rozlišení v jedné lince pod cenou položky. -->
            <tr v-if="accountingView" data-test="item-accounting-row"
              :class="needsKindAttention(it) ? 'bg-danger-50/40' : ''">
              <td :colspan="itemColumns" class="pb-2 pl-5 pr-3">
                <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-1.5 text-xs text-neutral-500">
                  <span v-if="showItemAccount && hasVatAllocations" class="text-neutral-500" data-test="item-account-allocations">
                    {{ t('purchase_invoice.items.expense_account_allocations') }}
                  </span>
                  <label v-if="showItemAccount" class="flex min-w-0 items-center gap-1.5"
                    :title="hasVatAllocations ? t('purchase_invoice.items.expense_account_allocations') : expenseAccountTitle(it)">
                    <span class="shrink-0">{{ t('purchase_invoice.items.account_column') }}</span>
                    <select v-model="it.expense_account_code" :aria-label="t('purchase_invoice.items.expense_account')"
                      :title="hasVatAllocations ? t('purchase_invoice.items.expense_account_allocations') : expenseAccountTitle(it)"
                      :disabled="hasVatAllocations" data-test="item-account-column"
                      class="w-64 max-w-full h-8 px-1 border border-neutral-300 rounded bg-surface text-xs text-neutral-900 text-ellipsis disabled:bg-neutral-100 disabled:text-neutral-500">
                      <option :value="null">{{ expenseAccountDefaultLabel(it) }}</option>
                      <option v-if="it.expense_account_code && !accountsForExpenseKind(it.expense_kind).some(a => a.account_code === it.expense_account_code)"
                        :value="it.expense_account_code">{{ it.expense_account_code }}</option>
                      <option v-for="a in accountsForExpenseKind(it.expense_kind)" :key="a.id" :value="a.account_code">{{ a.account_code }} {{ a.name }}</option>
                    </select>
                  </label>
                  <label class="flex items-center gap-1.5" :title="t('purchase_invoice.items.expense_kind_hint')">
                    <span class="shrink-0">{{ t('purchase_invoice.items.kind_short') }}</span>
                    <select v-model="it.expense_kind" data-test="item-kind-compact"
                      :aria-label="t('purchase_invoice.items.expense_kind')"
                      class="w-36 h-8 px-1 border rounded bg-surface text-xs text-neutral-900"
                      :class="needsKindAttention(it) ? 'border-danger-500' : 'border-neutral-300'">
                      <option :value="null">{{ t('purchase_invoice.items.expense_kind_unset') }}</option>
                      <option v-for="k in EXPENSE_KINDS" :key="k" :value="k">{{ t(`purchase_invoice.expense_kind.${k}`) }}</option>
                    </select>
                  </label>
                  <div v-if="accrualVisible(it, i)" data-test="item-accrual-row" class="flex items-center gap-1.5">
                    <span class="whitespace-nowrap" :title="t('purchase_invoice.items.accrual_hint')">{{ t('purchase_invoice.items.accrual_period') }}</span>
                    <DateInput v-model="it.accrual_from" :title="t('purchase_invoice.items.accrual_from')" :aria-label="t('purchase_invoice.items.accrual_from')"
                      class="w-32 h-8 px-1 border border-neutral-300 rounded bg-surface text-xs text-neutral-900" />
                    <span aria-hidden="true">–</span>
                    <DateInput v-model="it.accrual_to" :title="t('purchase_invoice.items.accrual_to')" :aria-label="t('purchase_invoice.items.accrual_to')"
                      class="w-32 h-8 px-1 border border-neutral-300 rounded bg-surface text-xs text-neutral-900" />
                    <button type="button" data-test="item-accrual-remove" @click="toggleAccrual(it, i)"
                      :title="t('purchase_invoice.items.accrual_remove')" :aria-label="t('purchase_invoice.items.accrual_remove')"
                      :class="btnIconSm('neutral')">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                    </button>
                  </div>
                  <button v-else type="button" data-test="item-accrual-add" @click="toggleAccrual(it, i)"
                    :title="t('purchase_invoice.items.accrual_hint')" :class="btnOutlineSm('neutral')">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.calendar" /></svg>
                    {{ t('purchase_invoice.items.accrual_add') }}
                  </button>
                  <div v-if="aiProposalFor(it) && it.expense_kind !== aiProposalFor(it)!.kind" class="basis-full flex flex-wrap items-center justify-end gap-1 text-neutral-600">
                    <span :title="aiProposalFor(it)!.reason">{{ t('purchase_invoice.extraction_review.proposal', { kind: t(`purchase_invoice.expense_kind.${aiProposalFor(it)!.kind}`), pct: Math.round(aiProposalFor(it)!.confidence * 100) }) }}</span>
                    <button type="button" class="text-primary-600 hover:underline" @click="it.expense_kind = aiProposalFor(it)!.kind">{{ t('purchase_invoice.extraction_review.apply') }}</button>
                  </div>
                  <div v-if="suggestionFor(it)" class="basis-full flex justify-end">
                    <ExpenseKindSuggestionHint class="max-w-2xl"
                      :suggestion="suggestionFor(it)!"
                      @apply="applySuggestion(it)"
                      @dismiss="dismissSuggestion(it)"
                    />
                  </div>
                  <div v-if="accrualSuggestionFor(it)" class="basis-full flex justify-end">
                    <AccrualSuggestionHint
                      :from="accrualSuggestionFor(it)!.from" :to="accrualSuggestionFor(it)!.to"
                      @apply="applyAccrualSuggestion(it)" @dismiss="dismissAccrualSuggestion(it)" />
                  </div>
                </div>
              </td>
            </tr>
            <tr v-if="itemDetailsOpen.has(it)" data-test="item-details-row">
              <td :colspan="itemColumns" class="pb-2 pl-5 pr-3" :class="accountingView ? '' : 'pt-2'">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-neutral-500" :class="accountingView ? 'justify-end' : ''">
                  <label v-if="showItemAccount && !accountColumn" class="flex items-center gap-2"
                    :title="hasVatAllocations ? t('purchase_invoice.items.expense_account_allocations') : undefined">
                    <span class="shrink-0">{{ t('purchase_invoice.items.expense_account') }}</span>
                    <select v-model="it.expense_account_code" :aria-label="t('purchase_invoice.items.expense_account')"
                      :disabled="hasVatAllocations" data-test="item-expense-account"
                      class="w-64 h-8 px-1 border border-neutral-300 rounded bg-surface text-sm text-neutral-900 disabled:bg-neutral-100 disabled:text-neutral-500">
                      <option :value="null">{{ expenseAccountDefaultLabel(it) }}</option>
                      <option v-if="it.expense_account_code && !accountsForExpenseKind(it.expense_kind).some(a => a.account_code === it.expense_account_code)"
                        :value="it.expense_account_code">{{ it.expense_account_code }}</option>
                      <option v-for="a in accountsForExpenseKind(it.expense_kind)" :key="a.id" :value="a.account_code">{{ a.account_code }} {{ a.name }}</option>
                    </select>
                  </label>
                  <span v-if="showItemAccount && !accountColumn && hasVatAllocations" data-test="item-account-allocations">
                    {{ t('purchase_invoice.items.expense_account_allocations') }}
                  </span>
                  <ItemPostingFields v-if="editorPosting.enabled.value" direction="purchase" dense
                    v-model:rule-key="it.posting_rule_key" v-model:counter-account="it.counter_account_code"
                    :rules="editorPosting.rules.value" :accounts="editorPosting.accounts.value"
                    :default-counter="defaultCounterAccount" :default-counter-source="defaultCounterSource"
                    @rule-applied="(r: PostingRule) => applyItemRule(it, r)" />
                  <label class="flex items-center gap-2">
                    <span class="shrink-0">{{ t('purchase_invoice.items.vat_classification') }}</span>
                    <VatClassificationSelect v-model="it.vat_classification_code"
                      :aria-label="t('purchase_invoice.items.vat_classification')" data-test="item-vat-classification"
                      class="w-40 max-w-full"
                      :input-class="itemClassDiffers(it) || itemVatConflict(it) ? '!h-8 !border-warning-500' : '!h-8'"
                      :classifications="vatClassificationOptions"
                      :placeholder="t('purchase_invoice.items.vat_classification_auto')" />
                  </label>
                  <span v-if="itemVatConflict(it)" class="basis-full text-warning-700" :class="accountingView ? 'text-right' : ''" data-test="item-vat-conflict">
                    {{ t('purchase_invoice.items.vat_state_conflict', { code: itemVat(it).effectiveCode ?? '' }) }}
                  </span>
                  <span v-else-if="itemVat(it).state === 'allocations'" class="basis-full" :class="accountingView ? 'text-right' : ''" data-test="item-vat-state">
                    {{ t('purchase_invoice.items.vat_state_allocations') }}
                  </span>
                  <span v-else-if="itemVat(it).state === 'rc_no_claim'" class="basis-full" :class="accountingView ? 'text-right' : ''" data-test="item-vat-state">
                    {{ t('purchase_invoice.items.vat_state_rc_no_claim', { code: itemVat(it).effectiveCode ?? '—' }) }}
                  </span>
                  <span v-else-if="itemVat(it).state === 'no_claim_header'" class="basis-full" :class="accountingView ? 'text-right' : ''" data-test="item-vat-state">
                    {{ t('purchase_invoice.items.vat_state_no_claim_header', { code: itemVat(it).effectiveCode ?? '—' }) }}
                  </span>
                  <span v-else-if="itemClassDiffers(it)" class="basis-full text-warning-700" :class="accountingView ? 'text-right' : ''">
                    {{ t('purchase_invoice.items.vat_classification_differs', { code: form.vat_classification_code }) }}
                  </span>
                  <span v-else-if="it.vat_classification_code && it.vat_classification_code === form.vat_classification_code">
                    {{ t('purchase_invoice.items.vat_classification_same') }}
                  </span>
                  <template v-if="itemGoodsCodesShown(it)">
                    <label class="flex items-center gap-2">
                      <span class="shrink-0">{{ t('purchase_invoice.items.seller_item_code') }}</span>
                      <input v-model="it.seller_item_code" type="text" maxlength="80" data-test="item-seller-code"
                        :class="[formControl, 'w-36 h-8! text-neutral-900 font-mono']" />
                    </label>
                    <label class="flex items-center gap-2">
                      <span class="shrink-0">{{ t('purchase_invoice.items.item_ean') }}</span>
                      <input v-model="it.item_ean" type="text" inputmode="numeric" maxlength="14" data-test="item-ean"
                        :class="[formControl, 'w-36 h-8! text-neutral-900 font-mono', { 'border-warning-500!': itemEanInvalid(it) }]" />
                    </label>
                    <span v-if="itemEanInvalid(it)" class="text-warning-700" data-test="item-ean-invalid">{{ t('purchase_invoice.items.item_ean_invalid') }}</span>
                  </template>
                  <button v-else type="button" data-test="item-goods-codes-add" class="text-primary-600 hover:underline whitespace-nowrap"
                    :title="t('purchase_invoice.items.goods_codes_hint')" @click="goodsCodesRevealed.add(it)">
                    + {{ t('purchase_invoice.items.goods_codes_add') }}
                  </button>
                </div>
              </td>
            </tr>
            <tr v-if="docDims.enabled.value && docDims.isItemOpen(it)">
              <td :colspan="itemColumns" class="pb-2 pl-5 pr-3">
                <div class="flex items-center gap-2">
                  <span class="shrink-0 text-xs text-neutral-500">{{ t('dimensions.items_title') }}</span>
                  <DimensionFields class="flex-1 flex-nowrap!" compact teleport
                    :model-value="docDims.itemDimsOf(it)" :disabled="!docDims.canEdit.value"
                    data-test="purchase-item-dimensions"
                    @update:model-value="docDims.setItemDims(it, $event)" />
                </div>
              </td>
            </tr>
            </template>
            </template>
          </tbody>
        </table>
        </div>

        <!-- Mobile: stack karet (každé pole na vlastním řádku, čitelné inputy) -->
        <div v-if="form.items.length > 0" class="md:hidden divide-y divide-neutral-200 border-t border-neutral-200">
          <div v-for="(it, i) in form.items" :key="`m-${rowKey(it)}`" class="p-3 space-y-2"
            :class="needsKindAttention(it) ? 'bg-danger-50/40 outline outline-2 -outline-offset-2 outline-danger-500/60' : ''">
            <div class="flex items-center justify-between text-xs text-neutral-500">
              <span class="font-mono">#{{ i + 1 }}</span>
              <span class="flex-1"></span>
              <ItemDimensionsToggle v-if="!isTextItem(it) && docDims.enabled.value" class="mr-2"
                :open="docDims.isItemOpen(it)" :filled="docDims.itemHasDims(it)" :disabled="!docDims.canEdit.value"
                @toggle="docDims.toggleItem(it)" />
              <button type="button" @click="removeItem(i)" class="cursor-pointer w-8 h-8 inline-flex items-center justify-center border border-danger-500/40 text-danger-500 hover:bg-danger-50 rounded text-lg leading-none" :title="t('purchase_invoice.items.remove')">✕</button>
            </div>
            <div v-if="isTextItem(it)" data-test="purchase-text-row-mobile">
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.text_row') }}</label>
              <textarea v-model="it.description" rows="2" data-row-input="pur-text" :placeholder="t('invoice.text_row_placeholder')"
                class="block w-full min-h-11 max-h-40 px-3 py-2 border border-neutral-300 rounded text-sm bg-surface resize-y [field-sizing:content]" />
              <p v-if="fieldErr(`items.${i}.description`)" class="mt-1 text-xs text-danger-600">{{ fieldErr(`items.${i}.description`) }}</p>
            </div>
            <template v-else>
            <div>
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('purchase_invoice.items.description') }}</label>
              <StockDescriptionField
                v-model:description="it.description"
                :stock-item-id="it.stock_item_id ?? null"
                :stock-enabled="stockEnabled"
                :options="stockRowOptions[i] ?? []"
                :loading="stockRowLoading[i]"
                :selected-option="stockSelectedFor(it)"
                :placeholder="t('purchase_invoice.items.description')"
                :invalid="!!fieldErr(`items.${i}.description`)"
                row-input-marker="pur-item"
                :no-results-label="t('common.no_results')"
                :keep-free-text-label="t('common.keep_free_text')"
                :unlink-label="t('common.unlink_stock')"
                @search="(q: string) => onStockSearch(i, q)"
                @select="(v: number | null) => onStockSelect(i, v)"
              />
              <label v-if="canSelectDirectConsumption(it)" class="mt-1 flex items-center gap-2 text-xs">
                  <input v-model="it.stock_direct_consumption" type="checkbox" class="form-checkbox" />
                  {{ t('stock.direct_consumption.mark') }}
                </label>
              <p v-if="fieldErr(`items.${i}.description`)" class="text-xs text-danger-600 mt-1">{{ fieldErr(`items.${i}.description`) }}</p>
              <span v-if="it.advance_purchase_invoice_id" class="inline-flex mt-1 px-1.5 py-0.5 rounded text-xs bg-primary-50 text-primary-700 border border-primary-200"
                :title="t('purchase_invoice.advance_deduction.badge_hint')">{{ t('purchase_invoice.advance_deduction.badge') }}</span>
              <AccrualSuggestionHint v-if="accrualSuggestionFor(it)"
                :from="accrualSuggestionFor(it)!.from" :to="accrualSuggestionFor(it)!.to"
                @apply="applyAccrualSuggestion(it)" @dismiss="dismissAccrualSuggestion(it)" />
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('purchase_invoice.items.quantity') }}</label>
                <DurationInput v-if="isTimeItem(it)" v-model="it.quantity" v-model:duration-minutes="it.duration_minutes" :allow-negative="true" />
                <input v-else v-model="it.quantity" v-math="2" type="text" inputmode="decimal" class="w-full h-10 px-3 border border-neutral-300 rounded text-sm text-right font-mono" />
                <ConvertToTextItem v-if="canConvertToTextItem(it)" @convert="convertToTextItem(i)" />
              </div>
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('purchase_invoice.items.unit') }}</label>
                <select v-model="it.unit" data-item-unit @change="onItemUnitChange(it)" class="w-full h-10 px-2 border border-neutral-300 rounded bg-surface text-sm">
                  <option v-for="u in units" :key="u.code" :value="u.code">{{ u.code }}</option>
                </select>
              </div>
            </div>
            <div class="grid grid-cols-2 gap-2">
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ unitPriceHeaderLabel }}</label>
                <input v-model="it.unit_price_without_vat" v-math="6" type="text" inputmode="decimal" class="w-full h-10 px-3 border border-neutral-300 rounded text-sm text-right font-mono" />
              </div>
              <div>
                <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('purchase_invoice.items.vat_rate') }}</label>
                <select v-model.number="it.vat_rate_id" class="w-full h-10 px-2 border border-neutral-300 rounded bg-surface text-sm">
                  <option v-for="v in vatRates" :key="v.id" :value="v.id">{{ vatRateLabel(v) }}</option>
                </select>
              </div>
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('purchase_invoice.items.expense_kind') }}</label>
              <div class="flex items-center gap-2">
                <select
                  v-model="it.expense_kind"
                  :title="t('purchase_invoice.items.expense_kind_hint')"
                  class="min-w-0 flex-1 h-10 px-2 border rounded bg-surface text-sm"
                  :class="needsKindAttention(it) ? 'border-danger-500' : 'border-neutral-300'"
                >
                  <option :value="null">{{ t('purchase_invoice.items.expense_kind_unset') }}</option>
                  <option v-for="k in EXPENSE_KINDS" :key="k" :value="k">{{ t(`purchase_invoice.expense_kind.${k}`) }}</option>
                </select>
                <button type="button" data-test="item-details-toggle-mobile"
                  :title="itemDetailsOpen.has(it) ? t('purchase_invoice.items.details_close') : t('purchase_invoice.items.details_open')"
                  :aria-expanded="itemDetailsOpen.has(it)"
                  class="shrink-0 w-10 h-10 inline-flex items-center justify-center rounded border"
                  :class="itemDetailsFilled(it)
                    ? 'border-primary-300 bg-primary-50 text-primary-700'
                    : itemDetailsOpen.has(it) ? 'border-neutral-300 bg-neutral-100 text-neutral-700' : 'border-neutral-300 text-neutral-500'"
                  @click="toggleItemDetails(it)">
                  <svg class="w-4 h-4 transition-transform" :class="itemDetailsOpen.has(it) ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
                </button>
              </div>
              <div v-if="aiProposalFor(it) && it.expense_kind !== aiProposalFor(it)!.kind" class="mt-1 flex flex-wrap items-center gap-1 text-xs text-neutral-600">
                <span>{{ t('purchase_invoice.extraction_review.proposal', { kind: t(`purchase_invoice.expense_kind.${aiProposalFor(it)!.kind}`), pct: Math.round(aiProposalFor(it)!.confidence * 100) }) }}</span>
                <button type="button" class="text-primary-600 hover:underline" @click="it.expense_kind = aiProposalFor(it)!.kind">{{ t('purchase_invoice.extraction_review.apply') }}</button>
              </div>
              <ExpenseKindSuggestionHint
                v-if="suggestionFor(it)"
                :suggestion="suggestionFor(it)!"
                @apply="applySuggestion(it)"
                @dismiss="dismissSuggestion(it)"
              />
              <template v-if="itemDetailsOpen.has(it)">
                <label v-if="showItemAccount" class="mt-2 block text-xs text-neutral-600">
                  {{ t('purchase_invoice.items.expense_account') }}
                  <select v-model="it.expense_account_code" :aria-label="t('purchase_invoice.items.expense_account')"
                    :disabled="hasVatAllocations"
                    class="mt-1 w-full h-10 px-2 border border-neutral-300 rounded bg-surface text-sm disabled:bg-neutral-100 disabled:text-neutral-500">
                    <option :value="null">{{ expenseAccountDefaultLabel(it) }}</option>
                    <option v-if="it.expense_account_code && !accountsForExpenseKind(it.expense_kind).some(a => a.account_code === it.expense_account_code)"
                      :value="it.expense_account_code">{{ it.expense_account_code }}</option>
                    <option v-for="a in accountsForExpenseKind(it.expense_kind)" :key="a.id" :value="a.account_code">{{ a.account_code }} {{ a.name }}</option>
                  </select>
                  <span v-if="hasVatAllocations" class="mt-1 block text-xs text-neutral-500">{{ t('purchase_invoice.items.expense_account_allocations') }}</span>
                </label>
                <ItemPostingFields v-if="editorPosting.enabled.value" class="mt-2" direction="purchase" stacked
                  v-model:rule-key="it.posting_rule_key" v-model:counter-account="it.counter_account_code"
                  :rules="editorPosting.rules.value" :accounts="editorPosting.accounts.value"
                  :default-counter="defaultCounterAccount" :default-counter-source="defaultCounterSource"
                  @rule-applied="(r: PostingRule) => applyItemRule(it, r)" />
                <label class="mt-2 block text-xs text-neutral-600">
                  {{ t('purchase_invoice.items.vat_classification') }}
                  <VatClassificationSelect v-model="it.vat_classification_code"
                    :aria-label="t('purchase_invoice.items.vat_classification')" class="mt-1 w-full"
                    :input-class="itemClassDiffers(it) || itemVatConflict(it) ? '!border-warning-500' : ''"
                    :classifications="vatClassificationOptions"
                    :placeholder="t('purchase_invoice.items.vat_classification_auto')" />
                </label>
                <p v-if="itemVatConflict(it)" class="mt-1 text-xs text-warning-700">
                  {{ t('purchase_invoice.items.vat_state_conflict', { code: itemVat(it).effectiveCode ?? '' }) }}
                </p>
                <p v-else-if="itemVat(it).state === 'allocations'" class="mt-1 text-xs text-neutral-500">
                  {{ t('purchase_invoice.items.vat_state_allocations') }}
                </p>
                <p v-else-if="itemVat(it).state === 'rc_no_claim'" class="mt-1 text-xs text-neutral-500">
                  {{ t('purchase_invoice.items.vat_state_rc_no_claim', { code: itemVat(it).effectiveCode ?? '—' }) }}
                </p>
                <p v-else-if="itemVat(it).state === 'no_claim_header'" class="mt-1 text-xs text-neutral-500">
                  {{ t('purchase_invoice.items.vat_state_no_claim_header', { code: itemVat(it).effectiveCode ?? '—' }) }}
                </p>
                <p v-else-if="itemClassDiffers(it)" class="mt-1 text-xs text-warning-700">
                  {{ t('purchase_invoice.items.vat_classification_differs', { code: form.vat_classification_code }) }}
                </p>
                <p v-else-if="it.vat_classification_code && it.vat_classification_code === form.vat_classification_code" class="mt-1 text-xs text-neutral-500">
                  {{ t('purchase_invoice.items.vat_classification_same') }}
                </p>
                <template v-if="itemGoodsCodesShown(it)">
                  <label class="mt-2 block text-xs text-neutral-600">
                    {{ t('purchase_invoice.items.seller_item_code') }}
                    <input v-model="it.seller_item_code" type="text" maxlength="80"
                      :class="[formInput, 'mt-1 h-10! font-mono']" />
                  </label>
                  <label class="mt-2 block text-xs text-neutral-600">
                    {{ t('purchase_invoice.items.item_ean') }}
                    <input v-model="it.item_ean" type="text" inputmode="numeric" maxlength="14"
                      :class="[formInput, 'mt-1 h-10! font-mono', { 'border-warning-500!': itemEanInvalid(it) }]" />
                  </label>
                  <p v-if="itemEanInvalid(it)" class="mt-1 text-xs text-warning-700">{{ t('purchase_invoice.items.item_ean_invalid') }}</p>
                </template>
                <button v-else type="button" class="mt-2 min-h-11 text-xs text-primary-600 hover:underline"
                  :title="t('purchase_invoice.items.goods_codes_hint')" @click="goodsCodesRevealed.add(it)">
                  + {{ t('purchase_invoice.items.goods_codes_add') }}
                </button>
              </template>
              <button v-if="!showAccrual && hasAccrual(it)" type="button" data-test="item-accrual-badge" :disabled="!accountingViewAllowed"
                :title="accrualBadgeTitle(it)" @click="toggleAccountingView"
                class="mt-1 inline-flex items-center px-1.5 py-0.5 rounded text-xs bg-primary-50 text-primary-700 border border-primary-200 whitespace-nowrap">{{ t('purchase_invoice.items.accrual_badge') }}</button>
              <template v-if="showAccrual">
                <button
                  type="button"
                  @click="toggleAccrual(it, i)"
                  class="mt-1 text-xs text-primary-600 hover:underline"
                >
                  {{ accrualVisible(it, i) ? t('purchase_invoice.items.accrual_remove') : t('purchase_invoice.items.accrual_add') }}
                </button>
                <div v-if="accrualVisible(it, i)" class="mt-1 grid grid-cols-2 gap-2">
                  <div>
                    <label class="block text-xs text-neutral-600 mb-1">{{ t('purchase_invoice.items.accrual_from') }}</label>
                    <DateInput v-model="it.accrual_from" class="w-full h-10 px-2 border border-neutral-300 rounded bg-surface text-sm" />
                  </div>
                  <div>
                    <label class="block text-xs text-neutral-600 mb-1">{{ t('purchase_invoice.items.accrual_to') }}</label>
                    <DateInput v-model="it.accrual_to" class="w-full h-10 px-2 border border-neutral-300 rounded bg-surface text-sm" />
                  </div>
                </div>
              </template>
            </div>
            <div v-if="docDims.enabled.value && docDims.isItemOpen(it)">
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('dimensions.items_title') }}</label>
              <DimensionFields compact :model-value="docDims.itemDimsOf(it)" :disabled="!docDims.canEdit.value"
                @update:model-value="docDims.setItemDims(it, $event)" />
            </div>
            <div class="flex items-baseline justify-between pt-1 border-t border-neutral-200">
              <span class="text-xs font-medium text-neutral-500 uppercase tracking-wide">{{ t('purchase_invoice.items.total_with_vat') }}</span>
              <input :value="itemTotal(it).with" @change="setItemGross(it, ($event.target as HTMLInputElement).value)"
                type="text" inputmode="decimal" :title="t('purchase_invoice.items.gross_edit_hint')"
                class="w-32 h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono font-semibold" />
            </div>
            </template>
          </div>
        </div>

        <!-- Totals preview uvnitř Box 2 + editovatelné zaokrouhlení -->
        <div v-if="form.items.length > 0" class="px-5 py-3 border-t border-neutral-100 bg-neutral-50/50 flex justify-end">
          <table class="text-sm">
            <tr><td class="pr-4 py-0.5 text-neutral-600">{{ t('purchase_invoice.totals.without_vat') }}:</td><td class="text-right font-mono py-0.5">{{ formatMoney(totals.without_vat, currencyCode) }}</td></tr>
            <tr><td class="pr-4 py-0.5 text-neutral-600">{{ t('purchase_invoice.totals.vat') }}:</td><td class="text-right font-mono py-0.5">{{ formatMoney(totals.vat, currencyCode) }}</td></tr>
            <tr class="font-semibold border-t border-neutral-200"><td class="pr-4 pt-1.5">{{ t('purchase_invoice.totals.with_vat') }}:</td><td class="text-right font-mono pt-1.5">{{ formatMoney(totals.with_vat, currencyCode) }}</td></tr>
            <tr>
              <td class="pr-4 pt-2 pb-1 text-neutral-600">{{ t('purchase_invoice.totals.rounding') }}:</td>
              <td class="text-right pt-2 pb-1">
                <input v-model.number="form.rounding" type="number" step="0.01"
                  class="w-28 h-8 px-2 text-right border border-neutral-300 rounded text-sm font-mono"
                  :title="t('purchase_invoice.totals.rounding_hint')" />
              </td>
            </tr>
            <tr v-if="form.rounding !== 0" class="font-semibold border-t border-neutral-100">
              <td class="pr-4 pt-1.5">{{ t('purchase_invoice.totals.with_vat_rounded') }}:</td>
              <td class="text-right font-mono pt-1.5">{{ formatMoney(totals.with_vat + form.rounding, currencyCode) }}</td>
            </tr>
            <!-- Uhrazená záloha — ručně editovatelná (propojení zálohy v detailu ji nastaví automaticky).
                 amount_to_pay je v DB generated column (total_with_vat − advance_paid_amount), přepočítá se po uložení. -->
            <tr class="border-t border-neutral-200">
              <td class="pr-4 pt-2 pb-1 text-neutral-600">{{ t('purchase_invoice.totals.advance_paid') }}:</td>
              <td class="text-right pt-2 pb-1">
                <input v-model.number="form.advance_paid_amount" type="number" step="0.01" min="0"
                  class="w-28 h-8 px-2 text-right border border-neutral-300 rounded text-sm font-mono" />
              </td>
            </tr>
            <tr v-if="form.advance_paid_amount > 0" class="font-semibold border-t border-neutral-100">
              <td class="pr-4 pt-1.5">{{ t('purchase_invoice.totals.to_pay') }}:</td>
              <td class="text-right font-mono pt-1.5">{{ formatMoney(totals.with_vat + (form.rounding || 0) - (form.advance_paid_amount || 0), currencyCode) }}</td>
            </tr>
          </table>
        </div>
      </div>

      <!-- Náhled zápisu (zaúčtování už při zadání): tentýž výpočet jako Zaúčtovat. -->
      <DraftPostingPreviewPanel v-if="editorPosting.enabled.value && accountingView" source="purchase-invoices"
        :doc-id="invoiceId" :payload="previewPayload" :missing="previewMissing"
        @loaded="(p: DraftPostingPreview | null) => editorPosting.setItemDefaults(p)" />

      <!-- Box 2b: Rekapitulace DPH — editovatelná dle dokladu dodavatele (§ 73 ZDPH).
           Pod reverse-charge se skrývá (na dokladu zahr. dodavatele není česká DPH). -->
      <div v-if="form.items.length > 0 && !form.reverse_charge" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <div class="px-5 py-3 border-b border-neutral-100 flex items-center justify-between gap-3 max-md:flex-wrap max-md:px-4">
          <h2 class="text-sm font-medium text-neutral-700">{{ t('purchase_invoice.vat_recap.title') }}</h2>
          <div class="flex flex-wrap items-center justify-end gap-3">
            <button v-if="canCreateExpenseTemplate" type="button" @click="expenseRuleTemplateOpen = true"
              class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap">
              {{ t('accounting.template.create_expense') }}
            </button>
            <button v-if="!hasVatAllocations" type="button" @click="startVatAllocations"
              class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap">
              {{ t('purchase_invoice.vat_allocation.enable') }}
            </button>
            <button v-else type="button" @click="vatAllocations = []"
              class="cursor-pointer text-xs text-danger-600 hover:underline whitespace-nowrap">
              {{ t('purchase_invoice.vat_allocation.disable') }}
            </button>
            <button v-if="hasVatOverride" type="button" @click="vatOverrides = {}"
              class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap">
              {{ t('purchase_invoice.vat_recap.reset_all') }}
            </button>
          </div>
        </div>
        <div class="px-5 py-3 max-md:px-4">
          <p class="text-xs text-neutral-500 mb-3 max-md:hidden">{{ t('purchase_invoice.vat_recap.hint') }}</p>
          <!-- Telefon: tabulka sazba/základ/DPH se nevejde (ořezávala se vpravo), proto karty. -->
          <div v-if="isPhone" data-test="vat-recap-cards" class="space-y-2">
            <div v-for="r in recapRows" :key="r.rate" class="rounded-md border border-neutral-200 p-3">
              <div class="flex items-center justify-between gap-2 mb-2">
                <span class="text-sm font-medium text-neutral-700">{{ r.rate }} %</span>
                <button v-if="r.overridden" type="button" @click="resetRecapRate(r.rate)"
                  :title="t('purchase_invoice.vat_recap.reset')" :aria-label="t('purchase_invoice.vat_recap.reset')"
                  class="cursor-pointer h-9 w-9 inline-flex items-center justify-center rounded-md text-neutral-500 hover:text-primary-700 text-lg leading-none">↺</button>
              </div>
              <div class="grid grid-cols-2 gap-2">
                <label class="block">
                  <span class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_recap.base') }}</span>
                  <input :value="r.base" @change="setRecapBase(r.rate, ($event.target as HTMLInputElement).value)"
                    type="text" inputmode="decimal"
                    class="w-full h-10 px-2 border rounded text-sm text-right font-mono"
                    :class="r.overridden ? 'border-warning-500/60 bg-warning-50' : 'border-neutral-300'" />
                </label>
                <label class="block">
                  <span class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_recap.vat') }}</span>
                  <input :value="r.vat" @change="setRecapVat(r.rate, ($event.target as HTMLInputElement).value)"
                    type="text" inputmode="decimal"
                    class="w-full h-10 px-2 border rounded text-sm text-right font-mono"
                    :class="r.overridden ? 'border-warning-500/60 bg-warning-50' : 'border-neutral-300'" />
                </label>
              </div>
            </div>
          </div>
          <table v-else class="w-full sm:w-auto text-sm">
            <thead>
              <tr class="text-xs text-neutral-500">
                <th class="text-left font-normal py-1 pr-6">{{ t('purchase_invoice.vat_recap.rate') }}</th>
                <th class="text-right font-normal py-1 px-2">{{ t('purchase_invoice.vat_recap.base') }}</th>
                <th class="text-right font-normal py-1 px-2">{{ t('purchase_invoice.vat_recap.vat') }}</th>
                <th class="w-8"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in recapRows" :key="r.rate" class="border-t border-neutral-100">
                <td class="py-1.5 pr-6 text-neutral-700 font-medium">{{ r.rate }} %</td>
                <td class="py-1.5 px-2">
                  <input :value="r.base" @change="setRecapBase(r.rate, ($event.target as HTMLInputElement).value)"
                    type="text" inputmode="decimal"
                    class="w-32 h-8 px-2 border rounded text-sm text-right font-mono"
                    :class="r.overridden ? 'border-warning-500/60 bg-warning-50' : 'border-neutral-300'" />
                </td>
                <td class="py-1.5 px-2">
                  <input :value="r.vat" @change="setRecapVat(r.rate, ($event.target as HTMLInputElement).value)"
                    type="text" inputmode="decimal"
                    class="w-32 h-8 px-2 border rounded text-sm text-right font-mono"
                    :class="r.overridden ? 'border-warning-500/60 bg-warning-50' : 'border-neutral-300'" />
                </td>
                <td class="py-1.5 pl-1 text-right">
                  <button v-if="r.overridden" type="button" @click="resetRecapRate(r.rate)"
                    :title="t('purchase_invoice.vat_recap.reset')"
                    class="cursor-pointer text-neutral-400 hover:text-primary-700 text-base leading-none">↺</button>
                </td>
              </tr>
            </tbody>
          </table>
          <p v-if="hasVatOverride" class="text-xs text-warning-700 mt-3 flex items-center gap-1.5">
            <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/></svg>
            {{ t('purchase_invoice.vat_recap.overridden_note') }}
          </p>
          <div v-if="hasVatAllocations" class="mt-4 pt-4 border-t border-neutral-200 space-y-4">
            <p class="text-xs text-neutral-500">{{ t('purchase_invoice.vat_allocation.hint') }}</p>
            <section v-for="r in recapRows" :key="'alloc-' + r.rate" class="rounded-md border border-neutral-200 p-3">
              <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <h3 class="text-sm font-medium text-neutral-700">{{ r.rate }} %</h3>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                  <button type="button" data-test="allocation-add-business" @click="addBusinessAllocation(r.rate)"
                    class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap">
                    + {{ t('purchase_invoice.vat_allocation.add_business') }}
                  </button>
                  <button type="button" data-test="allocation-add" @click="addVatAllocation(r.rate)"
                    class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap">
                    + {{ t('purchase_invoice.vat_allocation.add') }}
                  </button>
                </div>
              </div>
              <div class="space-y-2">
                <div v-for="(a, ai) in allocationsForRate(r.rate)" :key="a.id ?? ai"
                  class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end rounded-md bg-neutral-50 p-3">
                  <div :class="allocationNeedsAccount ? 'sm:col-span-3' : 'sm:col-span-5'">
                    <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_allocation.description') }}</label>
                    <input v-model="a.description" type="text" class="w-full h-9 px-2 border border-neutral-300 rounded text-sm" />
                  </div>
                  <div class="sm:col-span-2">
                    <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_allocation.usage') }}</label>
                    <select v-model="a.usage_type" @change="applyAllocationPreset(a); syncAllocationResidual(r.rate)"
                      class="w-full h-9 px-2 border border-neutral-300 rounded text-sm bg-surface disabled:bg-neutral-100">
                      <option value="business">{{ t('purchase_invoice.vat_allocation.usage_business') }}</option>
                      <option value="personal">{{ t('purchase_invoice.vat_allocation.usage_personal') }}</option>
                      <option value="mixed">{{ t('purchase_invoice.vat_allocation.usage_mixed') }}</option>
                      <option value="non_deductible">{{ t('purchase_invoice.vat_allocation.usage_non_deductible') }}</option>
                    </select>
                  </div>
                  <div class="sm:col-span-2">
                    <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_allocation.total') }}</label>
                    <div class="flex items-center gap-1">
                      <input :value="a.total_amount" :disabled="isResidualAllocation(a)" data-test="allocation-total"
                        @change="setAllocationGross(a, ($event.target as HTMLInputElement).value)"
                        type="text" inputmode="decimal"
                        class="w-full h-9 px-2 border border-neutral-300 rounded text-sm text-right font-mono disabled:bg-neutral-100" />
                      <button v-if="!isResidualAllocation(a)" type="button" data-test="allocation-make-residual" @click="setResidualAllocation(a)"
                        class="cursor-pointer h-9 px-1.5 text-xs text-neutral-500 hover:text-primary-700 whitespace-nowrap"
                        :title="t('purchase_invoice.vat_allocation.make_residual')">=</button>
                    </div>
                    <p v-if="isResidualAllocation(a) && allocationsForRate(r.rate).length > 1" class="mt-0.5 text-[11px] text-neutral-500">
                      {{ t('purchase_invoice.vat_allocation.residual') }}
                    </p>
                  </div>
                  <div class="sm:col-span-2">
                    <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_allocation.deduction') }}</label>
                    <select v-model="a.vat_deduction" :disabled="a.usage_type === 'personal' || a.usage_type === 'mixed'" data-test="allocation-vat-deduction"
                      class="w-full h-9 px-2 border border-neutral-300 rounded text-sm bg-surface disabled:bg-neutral-100">
                      <option value="full">{{ t('purchase_invoice.vat_deduction.full') }}</option>
                      <option value="none">{{ t('purchase_invoice.vat_deduction.none') }}</option>
                      <option value="proportional">{{ t('purchase_invoice.vat_deduction.proportional') }}</option>
                      <option value="reduced">{{ t('purchase_invoice.vat_deduction.reduced') }}</option>
                    </select>
                    <input v-if="a.vat_deduction === 'proportional'" v-model.number="a.vat_deduction_percent"
                      type="number" min="0" max="100" step="0.01" class="w-full h-8 mt-1 px-2 border border-neutral-300 rounded text-xs text-right" />
                  </div>
                  <div v-if="allocationNeedsAccount" class="sm:col-span-2" data-test="allocation-account">
                    <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.vat_allocation.account') }}</label>
                    <input v-model="a.account_code" :list="`${pageId}-purchase-allocation-accounts`" type="text"
                      class="w-full h-9 px-2 border border-neutral-300 rounded text-sm font-mono" />
                  </div>
                  <div class="sm:col-span-1 text-right">
                    <button v-if="allocationsForRate(r.rate).length > 1" type="button" @click="removeVatAllocation(a)"
                      class="cursor-pointer h-9 px-2 text-danger-600 hover:text-danger-700" :title="t('common.delete')">×</button>
                  </div>
                  <div class="sm:col-span-12 flex flex-wrap justify-end gap-x-4 gap-y-1 text-[11px] text-neutral-500 border-t border-neutral-200 pt-2">
                    <span>{{ t('purchase_invoice.vat_recap.base') }} <strong class="font-mono font-normal text-neutral-600">{{ formatMoney(a.base_amount, currencyCode) }}</strong></span>
                    <span>{{ t('purchase_invoice.vat_recap.vat') }} <strong class="font-mono font-normal text-neutral-600">{{ formatMoney(a.vat_amount, currencyCode) }}</strong></span>
                  </div>
                </div>
              </div>
            </section>
            <datalist :id="`${pageId}-purchase-allocation-accounts`">
              <option v-for="a in accountingAccounts.filter(a => a.is_active)" :key="a.id" :value="a.account_code">{{ a.name }}</option>
            </datalist>
            <p v-if="allocationInvalid" class="text-xs text-danger-600">{{ t('purchase_invoice.vat_allocation.invalid') }}</p>
          </div>
        </div>
      </div>

      <!-- Box 3: Multi-currency platba (collapsible — komponenta má vlastní wrapper) -->
      <div v-if="form.currency_id" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <PaymentCurrencyBlock
          :invoice-currency-id="form.currency_id"
          :invoice-currency="currencyCode"
          :total-with-vat="totals.with_vat"
          :currencies="currencies"
          :invoice-exchange-rate="form.exchange_rate"
          :payment-currency-id="form.payment_currency_id"
          :payment-exchange-rate="form.payment_exchange_rate"
          :paid-amount-payment-ccy="form.paid_amount_payment_ccy"
          :paid-amount-invoice-ccy="form.paid_amount_invoice_ccy"
          :exchange-diff-base="form.exchange_diff_base"
          @update:payment-currency-id="(v) => form.payment_currency_id = v"
          @update:payment-exchange-rate="(v) => form.payment_exchange_rate = v"
          @update:paid-amount-payment-ccy="(v) => form.paid_amount_payment_ccy = v"
          @update:paid-amount-invoice-ccy="(v) => form.paid_amount_invoice_ccy = v"
          @update:exchange-diff-base="(v) => form.exchange_diff_base = v"
        />
      </div>

      <!-- Box: Klasifikace (kategorie nákladů + VAT klasifikace pro DPHDP3) -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.classification.title') }}</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.classification.expense_category') }}</label>
            <div v-if="aiPostingSuggestion" class="mb-3 rounded-md border border-warning-200 bg-warning-50 p-3">
              <div class="flex flex-wrap items-center gap-2">
                <AutomationBadge variant="ai" />
                <ConfidenceLabel :confidence="aiPostingSuggestion.confidence" :raw="aiPostingSuggestion.raw_confidence" :band="aiPostingSuggestion.confidence_band ?? 'review'" />
              </div>
              <p class="mt-2 text-sm text-neutral-700">{{ t('automation.ai.pf_suggestion', { md: aiPostingSuggestion.payload.debit_account_code }) }}</p>
              <p v-if="aiPostingSuggestion.reasoning" class="mt-1 text-xs text-neutral-600">{{ aiPostingSuggestion.reasoning }}</p>
              <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" :disabled="aiSuggestionSaving" class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-md bg-success-600 px-3 text-sm font-medium text-white hover:bg-success-700 disabled:opacity-50" @click="acceptAiPostingSuggestion">
                  <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.704 5.29a1 1 0 0 1 .006 1.414l-7.25 7.31a1 1 0 0 1-1.42.002l-3.75-3.75a1 1 0 1 1 1.414-1.414l3.04 3.04 6.542-6.596a1 1 0 0 1 1.418-.006Z" clip-rule="evenodd" /></svg>
                  {{ t('automation.ai.apply') }}
                </button>
                <button type="button" :disabled="aiSuggestionSaving" class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-md border border-danger-500 px-3 text-sm font-medium text-danger-600 hover:bg-danger-50 disabled:opacity-50" @click="rejectAiPostingSuggestion">
                  <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M4.293 4.293a1 1 0 0 1 1.414 0L10 8.586l4.293-4.293a1 1 0 1 1 1.414 1.414L11.414 10l4.293 4.293a1 1 0 0 1-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 0 1-1.414-1.414L8.586 10 4.293 5.707a1 1 0 0 1 0-1.414Z" /></svg>
                  {{ t('automation.ai.reject') }}
                </button>
              </div>
            </div>
            <select v-model="form.expense_category_id" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option :value="null">— {{ t('purchase_invoice.classification.no_category') }} —</option>
              <option v-for="c in expenseCategories" :key="c.id" :value="c.id">
                {{ c.label }} <span class="text-neutral-400">({{ c.code }})</span>
              </option>
            </select>
            <p class="text-xs text-neutral-500 mt-1">
              <RouterLink to="/admin/codebooks?scope=company&tab=expense_categories" class="text-primary-600 hover:underline">
                {{ t('purchase_invoice.classification.manage_categories') }}
              </RouterLink>
            </p>
          </div>
          <div v-if="!auth.isClientRole">
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.classification.project') }}</label>
            <select v-model="form.project_id" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
              <option :value="null">— {{ t('purchase_invoice.classification.no_project') }} —</option>
              <option v-for="p in projects" :key="p.id" :value="p.id">
                {{ p.name }}<span v-if="p.project_number" class="text-neutral-400"> ({{ p.project_number }})</span>
              </option>
            </select>
            <p class="text-xs text-neutral-500 mt-1">{{ t('purchase_invoice.classification.project_hint') }}</p>
          </div>
          <div v-if="docDims.enabled.value" class="sm:col-span-2" data-test="purchase-header-dimensions">
            <p class="text-xs text-neutral-500 mb-1">{{ t('dimensions.header_title') }}</p>
            <DimensionFields v-model="docDims.header.value" :disabled="!docDims.canEdit.value" />
            <p v-if="docDims.hasAutoFilled.value" class="text-xs text-neutral-500 mt-1" data-test="dimension-autofilled">{{ t('dimensions.defaults.autofilled') }}</p>
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.classification.vat_classification') }}</label>
            <VatClassificationSelect v-model="form.vat_classification_code" class="w-full"
              :classifications="vatClassificationOptions" :placeholder="t('purchase_invoice.classification.no_vat_class')" />
            <div v-if="itemsDifferFromHeader" class="mt-1 flex flex-wrap items-center gap-2 text-xs text-warning-700" data-test="items-differ-from-header">
              <span>{{ t('purchase_invoice.classification.items_differ') }}</span>
              <button type="button" class="cursor-pointer px-2 h-7 inline-flex items-center gap-1 whitespace-nowrap rounded border border-warning-500 text-warning-700 hover:bg-warning-50"
                @click="applyHeaderClassificationToItems()">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('purchase_invoice.classification.apply_to_items') }}
              </button>
            </div>
            <p v-if="itemsConflictWithHeader" class="mt-1 text-xs text-warning-700" data-test="items-conflict-with-header">
              {{ t('purchase_invoice.classification.items_conflict_with_header') }}
            </p>
            <button type="button" class="mt-1 text-xs text-primary-600 hover:underline" :aria-expanded="vatClassHintOpen"
              data-test="vat-classification-hint-toggle" @click="vatClassHintOpen = !vatClassHintOpen">
              {{ vatClassHintOpen ? t('purchase_invoice.classification.vat_classification_less') : t('purchase_invoice.classification.vat_classification_more') }}
            </button>
            <p v-if="vatClassHintOpen" class="text-xs text-neutral-500 mt-1">{{ t('purchase_invoice.classification.vat_classification_hint') }}</p>
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.classification.vat_deduction') }}</label>
            <select v-model="form.vat_deduction" :disabled="mixedAllocationDeduction" data-test="header-vat-deduction"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm disabled:bg-neutral-100 disabled:text-neutral-500">
              <option value="full">{{ t('purchase_invoice.vat_deduction.full') }}</option>
              <option value="none">{{ t('purchase_invoice.vat_deduction.none') }}</option>
              <option value="proportional">{{ t('purchase_invoice.vat_deduction.proportional') }}</option>
              <option value="reduced">{{ t('purchase_invoice.vat_deduction.reduced') }}</option>
            </select>
            <p v-if="mixedAllocationDeduction" class="text-xs text-neutral-500 mt-1" data-test="header-vat-deduction-allocations">
              {{ t('purchase_invoice.items.vat_deduction_allocations') }}
            </p>
            <template v-else-if="form.vat_deduction === 'proportional'">
              <div class="mt-2 flex items-center gap-2">
                <input v-model.number="form.vat_deduction_percent" type="number" min="0" max="100" step="0.01"
                  class="w-24 h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm text-right" />
                <span class="text-sm text-neutral-600">% {{ t('purchase_invoice.vat_deduction_percent') }}</span>
              </div>
              <p class="text-xs text-neutral-500 mt-1">{{ t('purchase_invoice.vat_deduction_percent_hint') }}</p>
              <label v-if="allowCombinedDeduction || form.stock_vat_reduced" class="mt-2 flex items-start gap-2 text-sm">
                <input v-model="form.stock_vat_reduced" type="checkbox" class="mt-1 accent-primary-600" data-test="stock-vat-reduced" />
                <span>{{ t('purchase_invoice.stock_vat_reduced') }}</span>
              </label>
            </template>
            <p v-else-if="form.vat_deduction === 'reduced'" class="text-xs text-neutral-500 mt-1">
              {{ t('purchase_invoice.vat_deduction_reduced_hint') }}
            </p>
            <p v-else-if="!tenantIsVatPayer" class="text-xs text-neutral-500 mt-1" data-test="header-vat-deduction-non-payer">
              {{ t('purchase_invoice.classification.vat_deduction_non_payer_hint') }}
            </p>
            <p v-else class="text-xs text-neutral-500 mt-1">{{ t('purchase_invoice.classification.vat_deduction_hint') }}</p>
            <p v-if="headerDiffersFromRozpis && !mixedAllocationDeduction" class="text-xs text-warning-700 mt-1" data-test="header-differs-from-allocations">
              {{ t('purchase_invoice.vat_treatment.header_differs_editor') }}
            </p>
          </div>
          <div>
            <label class="inline-flex items-center gap-2 text-sm mt-6" :title="t('purchase_invoice.classification.tax_deductible_hint')">
              <input type="checkbox" v-model="form.tax_deductible" class="rounded" />
              {{ t('purchase_invoice.classification.tax_deductible') }}
            </label>
            <p class="text-xs text-neutral-500 mt-1">{{ t('purchase_invoice.classification.tax_deductible_hint') }}</p>
          </div>
        </div>
      </div>

      <!-- Box 4: Poznámky -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.fields.note_above_items') }} / {{ t('purchase_invoice.fields.note_below_items') }}</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div data-density-field>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.fields.note_above_items') }}</label>
            <textarea v-model="form.note_above_items" rows="3" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm resize-y"></textarea>
          </div>
          <div data-density-field>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.fields.note_below_items') }}</label>
            <textarea v-model="form.note_below_items" rows="3" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm resize-y"></textarea>
          </div>
        </div>
      </div>

      <!-- Box 5: Platební účet dodavatele (pro „Zaplatit pomocí QR") -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h2 class="text-sm font-medium text-neutral-700 mb-1">{{ t('purchase_invoice.qr.account_section') }}</h2>
        <DocumentFieldHint class="text-xs text-neutral-500 mb-3">{{ t('purchase_invoice.qr.account_section_hint') }}</DocumentFieldHint>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div data-density-field>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.qr.account') }}</label>
            <input v-model="form.payment_account_number" type="text" :placeholder="t('common.format_placeholder.account_number')"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm font-mono" />
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.qr.bank_code') }}</label>
            <input v-model="form.payment_bank_code" type="text" :placeholder="t('common.format_placeholder.bank_code')"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm font-mono" />
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.qr.iban') }}</label>
            <input v-model="form.payment_iban" type="text" :placeholder="t('common.format_placeholder.iban')"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm font-mono" />
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.qr.bic') }}</label>
            <input v-model="form.payment_bic" type="text" :placeholder="t('common.format_placeholder.bic')"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm font-mono" />
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.qr.variable_symbol') }}</label>
            <input v-model="form.payment_variable_symbol" type="text"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm font-mono" />
          </div>
          <div>
            <label class="block text-xs text-neutral-500 mb-1">{{ t('payment_method.label') }}</label>
            <select v-model="form.payment_method"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm bg-surface">
              <option v-for="m in paymentMethodOptions" :key="m" :value="m">{{ t(`payment_method.${m}`) }}</option>
            </select>
            <!-- Hláška o platebním příkazu platí pro každou formu úhrady mimo převod,
                 ale důvod má jen inkaso svůj: tam částku strhne dodavatel sám. -->
            <p v-if="form.payment_method !== 'bank_transfer'" class="text-xs text-warning-600 mt-1">
              {{ t(form.payment_method === 'direct_debit'
                ? 'payment_method.purchase_hint'
                : 'payment_method.purchase_hint_other') }}
            </p>
          </div>
          <!-- Hotovostní vyrovnání (migrace 1327): pokladna k formě úhrady „Hotově".
               Nepovinné — bez pokladny se nic nezaúčtuje a faktura zůstane závazkem. -->
          <div v-if="showCashSettlement">
            <label class="block text-xs text-neutral-500 mb-1">{{ t('cash_settlement.register_label') }}</label>
            <select v-model="form.cash_register_id"
              class="w-full px-3 h-9 border border-neutral-300 rounded-md text-sm bg-surface">
              <option :value="null">{{ t('cash_settlement.none') }}</option>
              <option v-for="r in cashRegisters" :key="r.id" :value="r.id">
                {{ r.name }} ({{ r.account_code }})
              </option>
            </select>
            <p v-if="cashRegisters.length === 0" class="text-xs text-neutral-500 mt-1">
              {{ t('cash_settlement.no_registers') }}
            </p>
            <p v-else-if="form.cash_register_id" class="text-xs text-neutral-500 mt-1">
              {{ t('cash_settlement.purchase_hint') }}
            </p>
          </div>
        </div>
      </div>

      <!-- Submit bar — sticky bottom -->
      <div data-test="purchase-editor-submit-bar" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm flex flex-wrap items-center justify-between gap-2 max-md:sticky max-md:bottom-[calc(var(--app-footer-height,0px)+0.5rem)] max-md:z-10 max-md:p-2 max-md:shadow-lg">
        <RouterLink :to="listPath" data-test="purchase-editor-back" class="px-4 h-10 inline-flex items-center text-sm text-neutral-600 hover:text-neutral-900 hover:bg-neutral-100 rounded-lg transition-colors max-md:hidden">
          ← {{ t('purchase_invoice.actions.back') }}
        </RouterLink>
        <label v-if="openNextAvailable" data-test="purchase-editor-open-next"
          :title="t('purchase_invoice.actions.open_next_hint')"
          class="ml-auto inline-flex items-center gap-1.5 text-xs text-neutral-500 hover:text-neutral-700 cursor-pointer select-none whitespace-nowrap max-md:order-last max-md:ml-0 max-md:w-full max-md:justify-center">
          <input v-model="openNextAfterSave" type="checkbox" class="h-3.5 w-3.5 rounded border-neutral-300 text-primary-600 cursor-pointer" />
          {{ t('purchase_invoice.actions.open_next') }}
        </label>
        <div class="flex flex-wrap items-center gap-2 max-md:w-full max-md:flex-nowrap">
          <button v-if="editorPosting.canPost.value && !copyFrom" type="button" :disabled="submitting" data-test="save-and-post"
            :title="t(saveForApproval ? 'flow_detail.request_hint' : 'accounting.editor_posting.save_and_post_hint_purchase')"
            :class="btnFilled('success')" class="whitespace-nowrap max-md:h-11 max-md:shrink-0 max-md:px-3 max-md:text-xs" @click="saveAndPost">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t(saveForApproval ? 'flow_detail.save_request' : 'accounting.editor_posting.save_and_post') }}
          </button>
          <button type="submit" :disabled="submitting || (!!copyFrom && !cloneReady)" data-test="purchase-editor-save" class="cursor-pointer px-5 h-10 inline-flex items-center text-sm font-medium bg-primary-600 hover:bg-primary-700 text-white rounded-md disabled:opacity-50 whitespace-nowrap max-md:order-first max-md:h-11 max-md:flex-1 max-md:justify-center max-md:text-base">
            {{ submitting ? '…' : t('purchase_invoice.actions.save') }}
          </button>
        </div>
      </div>
    </form>

    <!-- Quick-add currency modal -->
    <div v-if="showAddCurrency" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="showAddCurrency = false">
      <div data-density-card class="bg-surface rounded-lg shadow-xl max-w-sm w-full p-5 space-y-3">
        <h3 class="font-medium">{{ t('purchase_invoice.fields.currency_add_title') }}</h3>
        <p class="text-xs text-neutral-500">{{ t('purchase_invoice.fields.currency_add_iso_hint') }}</p>
        <input
          v-model="newCurrencyCode"
          type="text"
          maxlength="3"
          @keydown.enter="addCurrency"
          class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono uppercase"
          placeholder="USD"
          autofocus
        />
        <div class="rounded-md bg-warning-50 border border-warning-500/40 px-3 py-2 text-xs text-warning-600">
          {{ t('purchase_invoice.fields.currency_add_inactive_note') }}
        </div>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button type="button" @click="showAddCurrency = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md hover:bg-neutral-50">{{ t('common.cancel') }}</button>
          <button type="button" @click="addCurrency" :disabled="addingCurrency" class="cursor-pointer px-4 h-9 text-sm bg-primary-600 hover:bg-primary-700 text-white rounded-md disabled:opacity-50">
            {{ addingCurrency ? '…' : t('common.add') }}
          </button>
        </div>
        <p class="text-xs text-neutral-500 pt-1 border-t border-neutral-100">
          {{ t('purchase_invoice.fields.currency_add_advanced_hint') }}
          <RouterLink to="/admin/codebooks?scope=global" class="text-primary-700 hover:underline">{{ t('nav.codebooks_global') }}</RouterLink>.
        </p>
      </div>
    </div>

    <!-- Quick "New vendor" modal — pre-fills is_vendor=true, is_customer=false -->
    <ClientFormModal v-if="vendorModalOpen"
      :defaults="{ is_vendor: true, is_customer: false }"
      @created="onVendorCreated"
      @close="vendorModalOpen = false" />
    <ExpenseRuleTemplateModal v-if="expenseRuleTemplateOpen && form.vendor_id"
      :vendor-id="form.vendor_id"
      :vendor-name="windowVendor?.id === form.vendor_id ? windowVendor.name : null"
      :description-options="form.items.map(it => it.description)"
      @close="expenseRuleTemplateOpen = false"
      @saved="expenseRuleTemplateOpen = false" />
  </DocumentPreviewSplit>
</template>
