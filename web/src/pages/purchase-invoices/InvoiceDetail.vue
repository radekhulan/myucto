<script setup lang="ts">
import AiAssistantContextModal from '@/components/ai/AiAssistantContextModal.vue'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { useWindowTitle } from '@/composables/useWindowTitle'
import ClientQuickLinks from '@/components/clients/ClientQuickLinks.vue'
import PartnerIdentityLine from '@/components/clients/PartnerIdentityLine.vue'
import PartnerFromCardDialog from '@/components/clients/PartnerFromCardDialog.vue'
import { partnerChangeBlockedText } from '@/components/clients/partnerIdentity'
import LinkedDocumentsPanel from '@/components/documents/LinkedDocumentsPanel.vue'
import AccrualSourcePanel from '@/components/accounting/AccrualSourcePanel.vue'
import AttachmentCheckBadge from '@/components/documents/AttachmentCheckBadge.vue'
import DocumentPreviewSplit from '@/components/documents/DocumentPreviewSplit.vue'
import PdfDropzone from '@/components/purchase/PdfDropzone.vue'
import ExtractionWarningText from '@/components/purchase/ExtractionWarningText.vue'
import PurchaseItemMeta from '@/components/purchase/PurchaseItemMeta.vue'
import StockItemLink from '@/components/stock/StockItemLink.vue'
import AdvancePickerModal from '@/components/purchase/AdvancePickerModal.vue'
import TaxDocumentAdvanceModal from '@/components/purchase/TaxDocumentAdvanceModal.vue'
import CreditNoteOffsetNotice from '@/components/invoices/CreditNoteOffsetNotice.vue'
import { ref, reactive, computed, onMounted, onBeforeUnmount, watch, defineAsyncComponent } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { createReusableTemplate } from '@vueuse/core'
import { useIsPhone } from '@/composables/useIsPhone'
import PdfCanvasViewer from '@/components/documents/PdfCanvasViewer.vue'
import { documentCloneRoute } from '@/utils/documentClone'
import { useI18n } from 'vue-i18n'
import { purchaseInvoicesApi, type PurchaseInvoice, type PurchaseInvoiceStatus, type PurchaseInvoiceBrief, type PaymentQrResponse, type VatDeduction, type PurchaseForceMode } from '@/api/purchaseInvoices'
import { formatMoney, formatUnitPrice, formatDate } from '@/composables/useFormat'
import { isTextItem } from '@/utils/invoiceTextRow'
import { formatDuration, isPreciseUnitPrice, isTimeItem, itemQuantity } from '@/utils/timeBilling'
import { useToast } from '@/composables/useToast'
import { accountingApi } from '@/api/accounting'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { canSaveToCompanyFolder, pdfFileName, savePdfToCompanyFolder } from '@/composables/useCompanyPdfSave'
import { apiErrorMessage } from '@/api/errors'
import { draftDeletionLockedForClient } from '@/api/locks'
import { useCompanyMessageContextActions } from '@/composables/useCompanyMessageContextActions'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { documentActionGroups, prioritizeAfterPayment } from '@/components/ui/actionGroups'
import { offsetRoute } from '@/components/accounting/offsetLink'
import { ICONS, btnFilledSm, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import LockedBadge from '@/components/ui/LockedBadge.vue'
import PostingBadge from '@/components/ui/PostingBadge.vue'
import PostingPreviewModal from '@/components/accounting/PostingPreviewModal.vue'
import DocumentPostingPanel from '@/components/accounting/DocumentPostingPanel.vue'
import DocumentDimensionsPanel from '@/components/dimensions/DocumentDimensionsPanel.vue'
import { stockApi, type StockDocument, type StockReceiptProposal } from '@/api/stock'
import { vatClassificationsApi, type VatClassification } from '@/api/vatClassifications'
import { isClaimCode } from './purchaseVatTreatment'
import WhyChip from '@/components/automation/WhyChip.vue'
import { useSidePreview } from '@/composables/useSidePreview'
import { appIsoDate } from '@/utils/date'
import { missingDimensions } from '@/utils/purchaseReview'
import ApprovalStatusBadge from '@/components/purchase/ApprovalStatusBadge.vue'
import { usePurchaseApprovalCount } from '@/composables/usePurchaseApprovalCount'
import RecurringPurchaseReview from '@/components/purchase/RecurringPurchaseReview.vue'
import ProcurementReviewPanel from '@/components/purchase/ProcurementReviewPanel.vue'
import ProcurementMatchingPanel from '@/components/purchase/ProcurementMatchingPanel.vue'
import PurchaseIntakeEvidence from '@/components/purchase/PurchaseIntakeEvidence.vue'
import PurchaseApprovalDiscussion from '@/components/purchase/PurchaseApprovalDiscussion.vue'
import PurchaseApprovalPanel from '@/components/purchase/PurchaseApprovalPanel.vue'
import { purchaseApprovalsApi, approvalErrorMessage } from '@/api/purchaseApprovals'
import { announceApprovalRequested } from '@/utils/purchaseApproval'
import WorkspaceTeleport from '@/components/workspace/WorkspaceTeleport.vue'
import ListNavArrows from '@/components/ui/ListNavArrows.vue'
import { useListNavigation } from '@/composables/useListNavigation'
import { useOpeningBalanceDocument } from '@/composables/useOpeningBalanceDocument'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import VatQrReview from '@/components/bank/VatQrReview.vue'

const ExtractionReviewModal = defineAsyncComponent(() => import('@/components/purchase/ExtractionReviewModal.vue'))
const PaymentCalendarModal = defineAsyncComponent(() => import('@/components/purchase/PaymentCalendarModal.vue'))
const PurchaseVatTreatmentModal = defineAsyncComponent(() => import('@/components/purchase/PurchaseVatTreatmentModal.vue'))
const PurchaseForceModeDialog = defineAsyncComponent(() => import('@/components/purchase/PurchaseForceModeDialog.vue'))
const PaymentMethodModal = defineAsyncComponent(() => import('@/components/invoices/PaymentMethodModal.vue'))
const ExpenseRuleTemplateModal = defineAsyncComponent(() => import('@/components/accounting/ExpenseRuleTemplateModal.vue'))
const RuleFormModal = defineAsyncComponent(() => import('@/components/bank/RuleFormModal.vue'))
const InvoiceBankMatchModal = defineAsyncComponent(() => import('@/components/bank/InvoiceBankMatchModal.vue'))
const StockReceiptModal = defineAsyncComponent(() => import('@/components/stock/StockReceiptModal.vue'))
const StockReturnMatchingPanel = defineAsyncComponent(() => import('./StockReturnMatchingPanel.vue'))
const StockPurchaseMatchingPanel = defineAsyncComponent(() => import('./StockPurchaseMatchingPanel.vue'))

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const listNav = useListNavigation({
  kind: 'purchase-invoices',
  currentId: () => Number(route.params.id) || 0,
  detailRoute: id => ({ name: 'purchase-invoice-detail', params: { id } }),
  fetchPage: async (params, page) => {
    const result = await purchaseInvoicesApi.listGrouped({ ...(params as Parameters<typeof purchaseInvoicesApi.listGrouped>[0]), page })
    return { ids: result.data.flatMap(g => g.invoices.map(inv => inv.id)), pages: result.meta.pages ?? 1 }
  },
  scope: () => supplierStore.currentSupplierId,
})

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
// Podvojné účetnictví zpřístupňuje účtování a související akce deníku.
const isDoubleEntry = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.accounting_mode === 'double_entry')
const stockEnabled = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.stock_enabled === true)

const invoice = ref<PurchaseInvoice | null>(null)
const messageActions = useCompanyMessageContextActions('purchase_invoice', () => invoice.value?.id,
  { group: () => t('common.action_groups.communication') })
const postingPanelRef = ref<InstanceType<typeof DocumentPostingPanel> | null>(null)
// Zámek dokladu (F6) — čte se VÝHRADNĚ z BE pole `locked`, FE ze status/booked_at
// nic neodvozuje. Blokuje mutace jen roli client; staff UI zůstává (autorita je BE).
const lockedForMe = computed(() => !!invoice.value?.locked?.is_locked && auth.isClientRole)
const bankMatchTarget = ref<{ id: number; ref: string | null; batchAvailable: boolean } | null>(null)
const canMatchBankPayment = computed(() => !!invoice.value && !lockedForMe.value
  && !auth.isClientRole && auth.canRead('bank') && auth.canWrite('bank.match')
  && Number(invoice.value.amount_to_pay) !== 0
  && ['received', 'booked', 'paid'].includes(invoice.value.status)
  // Úhrady už pokrývají celý doklad: není co párovat.
  && !((invoice.value.paid_amount ?? 0) > 0.005 && invoice.value.remaining_amount !== undefined
    && Math.abs(invoice.value.remaining_amount) <= 0.005))
function openBankMatch() {
  const doc = invoice.value
  if (doc && canMatchBankPayment.value) {
    bankMatchTarget.value = {
      id: doc.id, ref: doc.vendor_invoice_number || doc.varsymbol,
      batchAvailable: doc.status !== 'paid' && (doc.remaining_amount ?? doc.amount_to_pay - (doc.paid_amount ?? 0)) > 0.005,
    }
  }
}
watch(() => [route.params.id, supplierStore.currentSupplierId], () => { bankMatchTarget.value = null })
const loading = ref(true)
const error = ref('')
const acting = ref(false)
let loadGeneration = 0

// V režimu „ceny s DPH" nese unit_price_without_vat brutto (kvůli haléřově přesnému
// výpočtu DPH koeficientem). Pro zobrazení proto ukazujeme skutečné NETTO dopočtené
// z uloženého řádkového základu (total_without_vat / množství). V běžném režimu je
// unit_price_without_vat už netto → vracíme ho beze změny.
function displayUnitPriceNet(it: { quantity: number; unit_price_without_vat: number; total_without_vat?: number; unit?: string; duration_minutes?: number | null; stock_item_id?: number | null }): number {
  if (invoice.value?.prices_include_vat && Number(it.quantity)) {
    if (isPreciseUnitPrice(it)) {
      return Math.round(((it.total_without_vat ?? 0) / itemQuantity(it)) * 1e6) / 1e6
    }
    return Math.round(((it.total_without_vat ?? 0) / Number(it.quantity)) * 100) / 100
  }
  return it.unit_price_without_vat
}
// Default collapsed — user explicitně otevře (Edge blokuje attachment inline). Volba je
// lepkavá (user_preferences), aby při procházení dokladů nemusel klikat u každého znovu.
const pdfPreview = useSidePreview('purchase_invoices')
const pdfPreviewOpen = pdfPreview.open
const pdfInlineUrl = computed(() => (invoice.value ? `${purchaseInvoicesApi.pdfUrl(invoice.value.id, true)}#view=FitH` : ''))
const dismissingWarning = ref(false)
const reviewOpen = ref(false)

// Telefon: souhrn pod číslem dokladu, doklad přes celou obrazovku, karty s údaji
// sbalené a sekce originálu výš. Mimo telefon se šablona vykreslí beze změny.
const isPhone = useIsPhone()
const phoneDetailsOpen = ref(false)
const phonePdfOpen = ref(false)
const [DefinePdfSection, ReusePdfSection] = createReusableTemplate()
const phonePdfIsImage = computed(() => /\.(jpe?g|png|webp|gif|bmp|heic|heif)$/i.test(invoice.value?.pdf_original_name ?? ''))
const phoneToPay = computed(() => invoice.value
  ? (invoice.value.amount_to_pay ?? invoice.value.total_with_vat) + (invoice.value.rounding || 0)
  : 0)
type PhonePaymentState = 'paid' | 'partial' | 'overdue' | 'unpaid' | 'draft' | 'cancelled'
const phonePaymentState = computed<PhonePaymentState>(() => {
  const inv = invoice.value
  if (!inv) return 'unpaid'
  if (inv.status === 'draft' || inv.status === 'cancelled') return inv.status
  if (inv.status === 'paid') return 'paid'
  if (inv.due_date && inv.due_date < appIsoDate()) return 'overdue'
  if ((inv.paid_amount ?? 0) > 0.005 && (inv.remaining_amount ?? 0) > 0.005) return 'partial'
  return 'unpaid'
})
const phonePaymentStateClass = computed(() => ({
  paid: 'bg-success-50 text-success-700 border-success-500/40',
  partial: 'bg-warning-50 text-warning-700 border-warning-500/40',
  overdue: 'bg-danger-50 text-danger-600 border-danger-500/40',
  unpaid: 'bg-primary-50 text-primary-700 border-primary-500/40',
  draft: 'bg-neutral-100 text-neutral-600 border-neutral-200',
  cancelled: 'bg-danger-50 text-danger-500 border-danger-500/40',
}[phonePaymentState.value]))

function onReviewUpdated(inv: PurchaseInvoice) {
  invoice.value = inv
}
/** Okno kontroly mohlo doplnit dimenze — `review` (a tím upozornění) přepočítá jen backend. */
async function onReviewClose() {
  reviewOpen.value = false
  const current = invoice.value
  if (!current) return
  try {
    const fresh = await purchaseInvoicesApi.get(current.id)
    if (invoice.value?.id === fresh.id) invoice.value = fresh
  } catch {
    // Upozornění zmizí při příštím načtení dokladu.
  }
}

async function dismissWarning(section?: string) {
  if (!invoice.value || dismissingWarning.value) return
  dismissingWarning.value = true
  try {
    invoice.value = await purchaseInvoicesApi.dismissExtractionWarning(invoice.value.id, section)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    dismissingWarning.value = false
  }
}

// ── Propojení se zálohovou fakturou (advance) — proti dvojímu započtení nákladu ──
// Párování jde z obou stran. 'advance' = jsem na vyúčtovací faktuře, vybírám zálohu;
// 'final' = jsem na záloze, vybírám vyúčtovací fakturu. Vazba se vždy ukládá na
// vyúčtovací fakturu (advance_purchase_invoice_id).
const advanceModalOpen = ref(false)
const pairMode = ref<'advance' | 'final'>('advance')
const linkingAdvance = ref(false)

function openPairModal(mode: 'advance' | 'final') {
  if (!invoice.value) return
  pairMode.value = mode
  advanceModalOpen.value = true
}

function loadPairCandidates(): Promise<PurchaseInvoiceBrief[]> {
  const current = invoice.value
  if (!current) return Promise.resolve([])
  return pairMode.value === 'advance'
    ? purchaseInvoicesApi.advanceCandidates(current.id)
    : purchaseInvoicesApi.settlementCandidates(current.id)
}

// Konečná faktura k záloze s DDKP bez odpočtu zálohy: odpočtové řádky vloží editor.
function addAdvanceDeduction() {
  if (!invoice.value) return
  router.push({ name: 'purchase-invoice-edit', params: { id: invoice.value.id }, query: { advance_deduction: '1' } })
}

// Zálohy, které konečná faktura vyúčtovává (víc záloh téhož dodavatele).
const linkedAdvances = computed<PurchaseInvoiceBrief[]>(() => {
  const inv = invoice.value
  if (!inv) return []
  return inv.linked_advances ?? (inv.linked_advance ? [inv.linked_advance] : [])
})

// Záloha čerpaná konečnými fakturami: všechny faktury a možnost čerpat zbytek další.
const settledByAll = computed<PurchaseInvoiceBrief[]>(() => {
  const inv = invoice.value
  if (!inv?.settled_by) return []
  return inv.settled_by_all?.length ? inv.settled_by_all : [inv.settled_by]
})

const canDrawAdvanceAgain = computed(() => {
  const inv = invoice.value
  return !!inv && auth.canWrite('purchase_invoices') && !lockedForMe.value && inv.status !== 'cancelled'
    && !!inv.has_settlement_candidates && !!inv.advance_balance?.shareable && inv.advance_balance.remaining > 0.005
})

function advanceLabel(a: PurchaseInvoiceBrief): string {
  return a.varsymbol || a.vendor_invoice_number || ('#' + a.id)
}

function warnStaleAdvanceSettlement(inv: PurchaseInvoice) {
  if (inv._warnings?.includes('advance_settlement_stale')) toast.warning(t('purchase_invoice.warning.advance_settlement_stale'))
}

// Jsem na vyúčtovací faktuře, advanceId = záloha → vazba na current (i AI návrh).
// Má-li faktura už navázanou zálohu, další se přidává (append), stávající zůstávají.
async function linkAdvance(advanceId: number) {
  if (!invoice.value || linkingAdvance.value) return
  linkingAdvance.value = true
  try {
    const append = linkedAdvances.value.length > 0
    invoice.value = await purchaseInvoicesApi.linkAdvance(invoice.value.id, advanceId, append ? { append: true } : undefined)
    advanceModalOpen.value = false
    toast.success(t('purchase_invoice.advance_link.linked'))
    warnStaleAdvanceSettlement(invoice.value)
    purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

// Z modalu — význam candId závisí na pairMode.
async function pickCandidate(candId: number) {
  if (!invoice.value || linkingAdvance.value) return
  if (pairMode.value === 'advance') { await linkAdvance(candId); return }
  // 'final': jsem na záloze, candId = vyúčtovací faktura → vazba na ni, pak reload zálohy.
  linkingAdvance.value = true
  try {
    const linked = await purchaseInvoicesApi.linkAdvance(candId, invoice.value.id)
    advanceModalOpen.value = false
    toast.success(t('purchase_invoice.advance_link.linked'))
    warnStaleAdvanceSettlement(linked)
    await load()
    purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

// targetId = id vyúčtovací faktury, jejíž vazbu rušíme. Default = aktuální doklad
// (jsem na vyúčtovací, advance = odpojovaná záloha). Z detailu zálohy předáme id
// navázané faktury a odpojí se jen tato záloha → reload.
async function unlinkAdvance(targetId?: number, advance?: PurchaseInvoiceBrief) {
  if (!invoice.value || linkingAdvance.value) return
  const message = advance
    ? t('purchase_invoice.advance_link.unlink_one_confirm', { advance: advanceLabel(advance) })
    : t('purchase_invoice.advance_link.unlink_confirm')
  if (!confirm(message)) return
  linkingAdvance.value = true
  try {
    if (targetId && targetId !== invoice.value.id) {
      await purchaseInvoicesApi.unlinkAdvance(targetId, invoice.value.id)
      await load()
    } else {
      invoice.value = await purchaseInvoicesApi.unlinkAdvance(invoice.value.id, advance?.id)
    }
    toast.success(advance ? t('purchase_invoice.advance_link.unlinked_one') : t('purchase_invoice.advance_link.unlinked'))
    purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

// Samostatný DDKP → uhrazená záloha. Vazba se ukládá hned (bez úpravy dokladu), zaúčtování
// ani DPH DDKP nemění; zkontroluje ji server (dodavatel, měna, částka zálohy). Koncept
// vybírá zálohu v editoru.
const taxDocumentAdvanceOpen = ref(false)
const canChangeTaxDocumentAdvance = computed(() => {
  const inv = invoice.value
  return !!inv && inv.document_kind === 'tax_document' && inv.status !== 'cancelled' && inv.status !== 'draft'
    && auth.canWrite('purchase_invoices') && !lockedForMe.value
})

async function linkTaxDocumentAdvance(advanceId: number) {
  if (!invoice.value || linkingAdvance.value) return
  linkingAdvance.value = true
  try {
    invoice.value = await purchaseInvoicesApi.linkTaxDocumentAdvance(invoice.value.id, advanceId)
    taxDocumentAdvanceOpen.value = false
    toast.success(t('purchase_invoice.tax_document_link.linked'))
    purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

async function unlinkTaxDocumentAdvance() {
  if (!invoice.value || linkingAdvance.value) return
  if (!confirm(t('purchase_invoice.tax_document_link.unlink_confirm'))) return
  linkingAdvance.value = true
  try {
    invoice.value = await purchaseInvoicesApi.unlinkTaxDocumentAdvance(invoice.value.id)
    toast.success(t('purchase_invoice.tax_document_link.unlinked'))
    purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

async function dismissAdvanceSuggestion() {
  if (!invoice.value || linkingAdvance.value) return
  linkingAdvance.value = true
  try {
    invoice.value = await purchaseInvoicesApi.dismissAdvanceSuggestion(invoice.value.id)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

// Activity log — paralel s /invoices/{id}/activity
const activity = ref<Array<{
  id: number
  user_id: number | null
  user_name: string | null
  action: string
  payload: Record<string, unknown> | null
  created_at: string
}>>([])
const activityOpen = ref(false)

const id = computed(() => Number(route.params.id))

// Doklad nese jen KÓD klasifikace plnění; popis („§ 92e stavební práce…") žije
// v číselníku. Bez něj je v detailu vidět holý kód, ze kterého uživatel nepozná,
// co je vlastně na dokladu nastavené. Číselník je malý a stejný pro celou firmu,
// takže ho detail dotáhne jednou vedle dokladu; selhání načtení není fatální —
// zůstane samotný kód.
const vatClassifications = ref<VatClassification[]>([])
// Neplátce / identifikovaná osoba k datu dokladu: oprava zařazení nenabízí kódy tuzemského
// odpočtu (40, 41 …). Kód, který doklad už nese, zůstává, ať výběr nezmizí.
const treatmentClassifications = computed(() => {
  const inv = invoice.value
  if (!inv || inv.vat_treatment?.tenant_is_vat_payer !== false) return vatClassifications.value
  const used = new Set([inv.vat_classification_code ?? null, ...(inv.items ?? []).map(i => i.vat_classification_code ?? null)])
  return vatClassifications.value.filter(vc => used.has(vc.code) || !isClaimCode(vc.code, vatClassifications.value))
})
const vatClassificationLabel = computed(() => {
  const code = invoice.value?.vat_classification_code
  if (!code) return null
  return vatClassifications.value.find(vc => vc.code === code)?.label ?? null
})

// Skutečný nárok na odpočet (rozpis DPH má přednost před hlavičkou) — počítá server.
const vatTreatment = computed(() => invoice.value?.vat_treatment ?? null)
const itemVatStates = computed(() => new Map((vatTreatment.value?.items ?? []).map(i => [i.id, i])))
const effectiveDeduction = computed<VatDeduction | 'mixed'>(() =>
  vatTreatment.value?.effective ?? invoice.value?.vat_deduction ?? 'full')
const effectivePercent = computed(() => vatTreatment.value?.source === 'allocations'
  ? (vatTreatment.value.parts[0]?.vat_deduction_percent ?? 100)
  : (invoice.value?.vat_deduction_percent ?? 100))
function deductionLabel(mode: VatDeduction | string, percent: number | null | undefined): string {
  const label = t('purchase_invoice.vat_deduction.' + mode)
  return mode === 'proportional' ? `${label} (${Number(percent ?? 0)} %)` : label
}
function deductionClass(mode: VatDeduction | 'mixed'): string {
  if (mode === 'none') return 'text-danger-600'
  if (mode === 'proportional' || mode === 'mixed') return 'text-warning-600'
  return 'text-neutral-700'
}

async function loadVatClassifications() {
  try {
    vatClassifications.value = await vatClassificationsApi.list('purchase', true)
  } catch {
    vatClassifications.value = []
  }
}

onMounted(() => {
  void load()
  void loadVatClassifications()
})
// Detail se recykluje při navigaci /purchase-invoices/:id → :id (např. proklik na zálohu/vyúčtování),
// onMounted se znovu nespustí → bez tohoto watch by se obsah nepřenačetl (vypadalo to jako „self / nic se neděje").
watch(id, load)
onBeforeUnmount(() => { loadGeneration++ })

async function load() {
  const generation = ++loadGeneration
  const purchaseInvoiceId = id.value
  loading.value = true
  error.value = ''
  invoice.value = null
  activity.value = []
  stockProposal.value = null
  stockReceipts.value = []
  stockError.value = ''
  stockLoading.value = stockIntegrationVisible.value
  openingBalance.reset()
  const current = () => generation === loadGeneration
  // Historie a sklad potřebují jen id z URL: startují spolu s dokladem, výsledek se
  // použije až po jeho úspěšném načtení.
  const invoiceRequest = purchaseInvoicesApi.get(purchaseInvoiceId)
  const invoiceReady = invoiceRequest.then(() => current(), () => false)
  Promise.all([invoiceReady, purchaseInvoicesApi.activity(purchaseInvoiceId)])
    .then(([ok, a]) => { if (ok && current()) activity.value = a })
    .catch(() => {})
  if (stockIntegrationVisible.value) void loadStockIntegration(purchaseInvoiceId, generation, invoiceReady)
  try {
    const loadedInvoice = await invoiceRequest
    if (!current()) return
    invoice.value = loadedInvoice
    void openingBalance.load(purchaseInvoiceId)
  } catch (e) {
    if (!current()) return
    error.value = apiErrorMessage(e)
  } finally {
    if (current()) loading.value = false
  }
}

// ───── Sklad (Epic SKLAD) — příjem na sklad z PF ───────────────────────
const stockProposal = ref<StockReceiptProposal | null>(null)
const stockReceipts = ref<StockDocument[]>([])
const stockLoading = ref(false)
const stockError = ref('')
const stockIntegrationVisible = computed(() => stockEnabled.value && auth.canRead('stock'))
const stockReceiptOpen = ref(false)
const stockReceivedTotal = computed(() => (stockProposal.value?.lines ?? []).reduce((s, l) => s + Number(l.already_received), 0))
const stockRequestedTotal = computed(() => (stockProposal.value?.lines ?? []).reduce((s, l) => s + Number(l.quantity), 0))
const stockFullyReceived = computed(() => !!stockProposal.value && stockRequestedTotal.value > 0 && stockReceivedTotal.value >= stockRequestedTotal.value)
const hasStockReceiptLines = computed(() => stockProposal.value?.has_lines_to_receive === true)
async function loadStockIntegration(purchaseInvoiceId = id.value, generation = loadGeneration, invoiceReady: Promise<boolean> = Promise.resolve(true)) {
  stockLoading.value = true
  stockError.value = ''
  try {
    const request = Promise.all([
      stockApi.receiptPropose(purchaseInvoiceId),
      stockApi.receiptList(purchaseInvoiceId),
    ])
    request.catch(() => {})
    if (!await invoiceReady || generation !== loadGeneration) return
    const [proposal, receipts] = await request
    if (generation !== loadGeneration) return
    stockProposal.value = proposal
    stockReceipts.value = receipts
  } catch (e) {
    if (generation !== loadGeneration) return
    stockProposal.value = null
    stockReceipts.value = []
    stockError.value = apiErrorMessage(e)
  } finally {
    if (generation === loadGeneration) stockLoading.value = false
  }
}

function onStockReceiptCreated(document: StockDocument) {
  stockReceiptOpen.value = false
  router.push(`/stock/documents/${document.id}`)
}

async function deletePdf() {
  if (!invoice.value || !invoice.value.pdf_path) return
  if (!confirm(t('purchase_invoice.pdf.delete_confirm'))) return
  try {
    await purchaseInvoicesApi.deletePdf(invoice.value.id)
    toast.success(t('purchase_invoice.pdf.delete_success'))
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

// Nahrání PDF přímo z detailu, když u faktury žádné archivované není.
// Faktura už má ID → upload jde rovnou (na rozdíl od editoru u nové faktury).
const pdfUploading = ref(false)

async function onPdfDropped(file: File) {
  if (!invoice.value || pdfUploading.value) return
  pdfUploading.value = true
  try {
    await purchaseInvoicesApi.uploadPdf(invoice.value.id, file)
    toast.success(t('purchase_invoice.pdf.uploaded'))
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    pdfUploading.value = false
  }
}

function onPdfError(_code: string, message: string) {
  toast.error(message)
}

const paidAtInput = ref<string>(appIsoDate())
const markPaidOpen = ref(false)

function openMarkPaid() {
  paidAtInput.value = appIsoDate()
  markPaidOpen.value = true
}

// Pokladna/zápočet proběhly v modalu — jen dotáhnout aktuální stav faktury.
async function onAltPayDone() {
  markPaidOpen.value = false
  invoice.value = await purchaseInvoicesApi.get(id.value)
  purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
}

// Úhrada dokladu: kolik je uhrazeno a kolik zbývá (v měně dokladu, SSOT na BE).
const showPaymentSummary = computed(() =>
  !!invoice.value && invoice.value.status !== 'draft' && invoice.value.status !== 'cancelled'
  && invoice.value.remaining_amount !== undefined)
// Haléřové zaokrouhlení dokladu se vyrovná až při úhradě (548/648), evidovaná úhrada je proto
// v nominálu závazku. Plně uhrazený doklad ukáže zaplacenou částku po zaokrouhlení; jen zobrazení.
const paidAmountDisplay = computed(() => {
  const inv = invoice.value
  const paid = inv?.paid_amount ?? 0
  const rounding = inv?.rounding ?? 0
  if (!inv || Math.abs(rounding) < 0.001 || (inv.remaining_amount ?? 0) > 0.005) return paid
  return Math.abs(paid - (inv.amount_to_pay ?? inv.total_with_vat)) < 0.005 ? Math.round((paid + rounding) * 100) / 100 : paid
})
// Uhrazený doklad, který evidované úhrady nepokrývají, zbytek visí na saldokontě.
const hasPaidShortfall = computed(() => !!invoice.value?.paid_shortfall)
// „Vyrovnat zbytek": existuje úhrada a po ní zbytek. Zápočet proti účtu je účetní
// operace (podvojné účetnictví, právo na účetnictví); bez jakékoli úhrady jde o běžné
// „Označit jako uhrazené".
const canSettleRest = computed(() =>
  !!invoice.value && isDoubleEntry.value && auth.canWrite('accounting')
  && invoice.value.document_kind !== 'credit_note'
  && ['received', 'booked', 'paid'].includes(invoice.value.status)
  && (invoice.value.paid_amount ?? 0) > 0.005 && (invoice.value.remaining_amount ?? 0) > 0.005)
const settleRestOpen = ref(false)
async function onSettleRestDone() {
  settleRestOpen.value = false
  await load()
}

// ── Schvalování manažerem střediska (F6) ──────────────────────────────────────
const approvalFlow = usePurchaseApprovalCount(true)
const managedFlow = computed(() => !auth.isClientRole && approvalFlow.managedEnabled.value)
const approvalRequired = ref(false)
const approvalQrAllowed = ref(true)
const approvalRefreshKey = ref(0)
const procurementRefreshKey = ref(0)
const approvalStatus = computed(() => invoice.value?.approval_status ?? 'none')
const approvalDisplayStatus = ref<string | null>(null)
const approvalWorkflowBlocked = ref(false)
watch(() => invoice.value?.id, () => {
  approvalRequired.value = false
  approvalQrAllowed.value = true
  approvalDisplayStatus.value = null
  approvalWorkflowBlocked.value = false
})
const showApprovalPanel = computed(() => !!invoice.value && !auth.isClientRole
  && (approvalStatus.value !== 'none' || invoice.value.status === 'draft'))
const canRequestApproval = computed(() => showApprovalPanel.value && invoice.value?.status === 'draft'
  && (approvalStatus.value === 'rejected' || approvalWorkflowBlocked.value)
  && auth.canWrite('purchase_invoices') && !lockedForMe.value)
const canCancelApproval = computed(() => showApprovalPanel.value && invoice.value?.status === 'draft'
  && (approvalStatus.value === 'pending' || approvalStatus.value === 'rejected')
  && auth.canWrite('purchase_invoices') && !lockedForMe.value)

async function refreshInvoiceAfterApproval() {
  if (!invoice.value) return
  const fresh = await purchaseInvoicesApi.get(invoice.value.id)
  if (invoice.value?.id === fresh.id) invoice.value = fresh
  approvalRefreshKey.value++
  purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
}

async function refreshAfterProcurementSave() {
  procurementRefreshKey.value++
  await refreshInvoiceAfterApproval()
  postingPanelRef.value?.reload()
  if (stockIntegrationVisible.value) void loadStockIntegration()
}

async function requestApprovalAgain() {
  if (!invoice.value || !canRequestApproval.value) return
  const recoveringWorkflow = approvalWorkflowBlocked.value
  acting.value = true
  try {
    await purchaseApprovalsApi.request(invoice.value.id)
    toast.info(t(recoveringWorkflow ? 'purchase_approval.workflow.retry_done' : 'purchase_approval.toast.requested_again'))
    await refreshInvoiceAfterApproval()
  } catch (e) {
    toast.error(approvalErrorMessage(e, t))
    if (recoveringWorkflow) await refreshInvoiceAfterApproval().catch(() => {})
  } finally {
    acting.value = false
  }
}

async function cancelApproval() {
  if (!invoice.value || !canCancelApproval.value) return
  if (!confirm(t('purchase_approval.action.cancel_confirm'))) return
  acting.value = true
  try {
    await purchaseApprovalsApi.cancel(invoice.value.id)
    toast.success(t('purchase_approval.toast.cancelled'))
    await refreshInvoiceAfterApproval()
  } catch (e) {
    toast.error(approvalErrorMessage(e, t))
  } finally {
    acting.value = false
  }
}

async function transition(target: PurchaseInvoiceStatus, paidDate?: string) {
  if (!invoice.value) return
  if (target === 'paid' && !paidDate) { openMarkPaid(); return }
  if (target === 'cancelled' && !confirm(t('purchase_invoice.confirm.cancel'))) return
  acting.value = true
  try {
    invoice.value = await purchaseInvoicesApi.transition(invoice.value.id, target, paidDate)
    markPaidOpen.value = false
    approvalRefreshKey.value++
    // Doklad vyžaduje schválení: zůstal konceptem a čeká na schvalovatele, nic se nepřijalo.
    if (announceApprovalRequested(invoice.value, toast, t)) {
      purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
      return
    }
    toast.success(t(`purchase_invoice.transition.success_${target}`))
    // Hotovostní vyrovnání (migrace 1327): přijetí dokladu s formou úhrady „Hotově"
    // a zvolenou pokladnou z ní udělá zaúčtovaný VPD a fakturu rovnou uhradí.
    const settlement = invoice.value._cash_settlement
    if (settlement?.status === 'created') {
      toast.success(t('cash_settlement.created', { number: settlement.doc_number ?? '' }))
    } else if (settlement?.status === 'failed') {
      toast.warning(t('cash_settlement.failed') + (settlement.message ? ` (${settlement.message})` : ''))
    } else if (settlement?.status === 'skipped' && settlement.reason) {
      toast.info(t(`cash_settlement.reason.${settlement.reason}`))
    }
    purchaseInvoicesApi.activity(id.value).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(approvalErrorMessage(e, t))
  } finally {
    acting.value = false
  }
}

async function remove() {
  if (!invoice.value) return
  if (!confirm(t('purchase_invoice.confirm.delete_draft'))) return
  try {
    await purchaseInvoicesApi.delete(invoice.value.id)
    toast.success(t('common.deleted'))
    router.push('/purchase-invoices')
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

/**
 * Force delete — admin only, pro received/booked (NE paid/cancelled, ty jsou audit trail).
 * Vyžaduje dvojí potvrzení (velké varování).
 */
async function forceDelete() {
  if (!invoice.value) return
  if (!auth.user || !auth.isCompanyAdminRole) return
  if (!confirm(t('purchase_invoice.confirm.force_delete_warning'))) return
  if (!confirm(t('purchase_invoice.confirm.force_delete_confirm'))) return
  try {
    await purchaseInvoicesApi.delete(invoice.value.id, true)
    toast.success(t('common.deleted'))
    router.push('/purchase-invoices')
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

const canForceDelete = computed(() =>
  invoice.value && auth.isCompanyAdminRole
  && ['received', 'booked'].includes(invoice.value.status),
)

// Konzistentní s `statusBadgeClass` z useFormat (vystavené faktury) — používáme
// stejné `bg-X-50 text-X-600 border border-X-500/40` tokeny.
const statusBadgeClass = (s: PurchaseInvoiceStatus): string => ({
  draft:     'bg-neutral-100 text-neutral-600 border border-neutral-200',
  received:  'bg-primary-50 text-primary-700 border border-primary-500/40',
  booked:    'bg-warning-50 text-warning-600 border border-warning-500/40',
  paid:      'bg-success-50 text-success-600 border border-success-500/40',
  cancelled: 'bg-danger-50 text-danger-500 border border-danger-500/40',
}[s])

// Allowed transitions per status — sync s backend (TransitionPurchaseInvoiceStatusAction)
const allowedTransitions = computed<PurchaseInvoiceStatus[]>(() => {
  if (!invoice.value) return []
  let targets: PurchaseInvoiceStatus[]
  switch (invoice.value.status) {
    case 'draft':     targets = ['received', 'cancelled']; break
    case 'received':  targets = ['booked', 'paid', 'cancelled']; break
    case 'booked':    targets = ['paid', 'cancelled']; break
    case 'paid':      targets = ['received', 'cancelled']; break   // unmark paid / storno už uhrazené
    case 'cancelled': targets = ['received']; break                  // un-cancel
    default:          targets = []
  }
  // DDKP (§ 28 ZDPH) se neplatí, úhrada patří na zálohu (BE 409 tax_document_not_payable).
  if (invoice.value.document_kind === 'tax_document') targets = targets.filter(s => s !== 'paid')
  // Client (F6): whitelist cílů received ⇄ paid — booked/cancelled jsou pro klienta
  // VŽDY 403 forbidden_transition; na zamčeném dokladu žádné přechody.
  if (auth.isClientRole) {
    if (lockedForMe.value) return []
    targets = targets.filter(s => s === 'received' || s === 'paid')
  }
  return targets
})

const canEdit = computed(() => invoice.value?.status === 'draft')
// Force-edit pro received/booked/paid — admin only (cancelled je immutable = audit trail)
const canForceEdit = computed(() =>
  auth.isCompanyAdminRole &&
  invoice.value &&
  ['received', 'booked', 'paid'].includes(invoice.value.status)
)

// Oprava DPH zařazení bez storna: správce nebo role s právem purchase_invoices.vat_treatment,
// stejně jako RequestAuthorization::canChangePurchaseVatTreatment na serveru.
const canChangeVatTreatment = computed(() => !!invoice.value && !auth.isClientRole
  && invoice.value.status !== 'cancelled'
  && (auth.isCompanyAdminRole || auth.canWrite('purchase_invoices.vat_treatment')))
const vatTreatmentOpen = ref(false)
// Údaje dodavatele na dokladu (snapshot, jde do Knihy DPH a KH) proti aktuální kartě.
const partnerFromCardOpen = ref(false)
const canTakeVendorFromCard = computed(() => !!invoice.value && invoice.value.vendor_id > 0 && !auth.isClientRole
  && auth.canWrite('purchase_invoices') && !lockedForMe.value)
const vendorFromCardBlocked = computed(() => partnerChangeBlockedText(t, invoice.value?.vendor_dic_check?.blocked))
const vendorCard = computed(() => {
  const inv = invoice.value
  if (!inv) return null
  const vat = inv.vendor_current_is_vat_payer
  return { id: inv.vendor_id, ic: inv.vendor_ic ?? null, dic: inv.vendor_card_dic ?? null, is_vat_payer: vat == null ? null : Boolean(Number(vat)) }
})
function onVatTreatmentSaved() {
  vatTreatmentOpen.value = false
  void load()
  postingPanelRef.value?.reload()
}

// Zaúčtovaný doklad v uzavřeném období: server chce zvolený režim (reconcile / notes_only),
// jinak by uložení skončilo 422 force_mode_required.
const forceModeOpen = ref(false)
function confirmForceEdit() {
  if (!invoice.value) return
  const reasons = invoice.value.locked?.reasons ?? []
  if (reasons.includes('posted') && reasons.includes('period_closed')) {
    forceModeOpen.value = true
    return
  }
  const status = t('purchase_invoice.status.' + invoice.value.status)
  if (!confirm(t('purchase_invoice.force_edit_confirm', { status }))) return
  router.push(`/purchase-invoices/${invoice.value.id}/edit?force=1`)
}
function onForceModeChosen(mode: PurchaseForceMode) {
  forceModeOpen.value = false
  if (!invoice.value) return
  router.push(`/purchase-invoices/${invoice.value.id}/edit?force=1&force_mode=${mode}`)
}
const canDelete = computed(() => invoice.value?.status === 'draft')

// ── „Zaplatit pomocí QR" ──────────────────────────────────────────────────────
// Tlačítko se zobrazí u nezaplacené faktury s kladnou částkou k úhradě (readonly
// smí QR zobrazit z uloženého účtu; doplnění/editace účtu jen pro auth.canWrite('purchase_invoices')).
const canPayWithQr = computed(() => {
  const inv = invoice.value
  if (!inv || !approvalQrAllowed.value || inv.status === 'paid' || inv.status === 'cancelled') return false
  const toPay = inv.amount_to_pay > 0 ? inv.amount_to_pay : inv.total_with_vat
  return toPay > 0
})

// Účet uložený u faktury (CZ účet+kód nebo IBAN) → zobrazíme box v detailu.
const hasStoredAccount = computed(() => {
  const inv = invoice.value
  if (!inv) return false
  return (!!inv.payment_account_number && !!inv.payment_bank_code) || !!inv.payment_iban
})

// Jiný způsob úhrady než převod (inkaso, karta, zápočet…) — informace, kterou účetní
// potřebuje vidět i tehdy, když u faktury žádný účet uložený není. Právě u inkasa je
// bankovní spojení na dokladu často uvedené, ale nepodstatné (peníze si strhne dodavatel).
const isNonTransferPayment = computed(() =>
  !!invoice.value?.payment_method && invoice.value.payment_method !== 'bank_transfer')

const qrOpen = ref(false)
const qrLoading = ref(false)
const qrSaving = ref(false)
const qrEditing = ref(false)
const qrData = ref<PaymentQrResponse | null>(null)
const qrForm = reactive({ account_number: '', bank_code: '', iban: '', bic: '', variable_symbol: '' })

function syncQrForm(res: PaymentQrResponse): void {
  qrForm.account_number = res.account.account_number || ''
  qrForm.bank_code = res.account.bank_code || ''
  qrForm.iban = res.account.iban || ''
  qrForm.bic = res.account.bic || ''
  qrForm.variable_symbol = res.account.variable_symbol || ''
}

async function openQr(confirmation?: string): Promise<void> {
  const id = invoice.value?.id
  if (!id) return
  qrOpen.value = true
  qrEditing.value = false
  qrData.value = null
  qrLoading.value = true
  try {
    const res = await purchaseInvoicesApi.paymentQr(id, confirmation)
    if (!qrOpen.value || invoice.value?.id !== id) return
    qrData.value = res
    syncQrForm(res)
    // Jednorázová lazy extrakce účtu (ISDOC → AI) — jen pokud ji endpoint nabídl
    // a uživatel smí zapisovat (readonly POST stejně neprojde PermissionMiddlewarem).
    if (res.needs_account && res.can_extract && auth.canWrite('purchase_invoices')) {
      await runExtract()
    }
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    qrLoading.value = false
  }
}

async function runExtract(): Promise<void> {
  const id = invoice.value?.id
  if (!id) return
  qrLoading.value = true
  try {
    const res = await purchaseInvoicesApi.extractPaymentAccount(id)
    qrData.value = res
    syncQrForm(res)
    // Účet se doplnil → obnov fakturu, ať se box „Platební účet" v detailu ukáže hned.
    if (!res.needs_account && res.source !== 'qr_image') {
      invoice.value = await purchaseInvoicesApi.get(id)
    }
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    qrLoading.value = false
  }
}

async function saveQrAccount(): Promise<void> {
  if (!invoice.value || qrSaving.value) return
  qrSaving.value = true
  try {
    const res = await purchaseInvoicesApi.updatePaymentAccount(invoice.value.id, { ...qrForm })
    qrData.value = res
    syncQrForm(res)
    qrEditing.value = false
    invoice.value = await purchaseInvoicesApi.get(invoice.value.id)
    toast.success(t('purchase_invoice.qr.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    qrSaving.value = false
  }
}

/**
 * Action log helpers — strip "purchase_invoice." prefix, color-code badge per action group.
 */
function actionShortLabel(action: string): string {
  // purchase_invoice.created → created, purchase_invoice.pdf_uploaded → pdf_uploaded
  return action.replace(/^purchase_invoice\./, '')
}
function actionBadgeClass(action: string): string {
  const short = actionShortLabel(action)
  if (short === 'created')              return 'bg-success-50 text-success-600 border border-success-500/40'
  if (short.startsWith('transitioned')) return 'bg-primary-50 text-primary-700 border border-primary-500/40'
  if (short.includes('pdf'))            return 'bg-neutral-100 text-neutral-600 border border-neutral-200'
  if (short.includes('deleted') || short.includes('cancelled')) return 'bg-danger-50 text-danger-500 border border-danger-500/40'
  if (short.includes('updated'))        return 'bg-warning-50 text-warning-600 border border-warning-500/40'
  return 'bg-neutral-100 text-neutral-600 border border-neutral-200'
}

function payloadText(payload: Record<string, unknown> | null): string {
  if (!payload) return ''
  return Object.entries(payload)
    .map(([k, v]) => k + '=' + (typeof v === 'object' ? JSON.stringify(v) : String(v)))
    .join(' · ')
}

/**
 * Context-aware label pro transition tlačítko.
 * Pro reverse transitions (paid→received, cancelled→received) labelovat výmluvněji
 * než generic "Označit jako přijaté".
 */
function transitionLabel(target: PurchaseInvoiceStatus): string {
  const from = invoice.value?.status
  if (target === 'received' && from === 'draft') {
    if (approvalStatus.value === 'approved' && managedFlow.value) return t('flow_detail.receive')
    if (approvalRequired.value) return t('flow_detail.request')
  }
  if (target === 'received' && from === 'paid')      return t('purchase_invoice.actions.unmark_paid')
  if (target === 'received' && from === 'cancelled') return t('purchase_invoice.actions.uncancel')
  return t(`purchase_invoice.actions.mark_${target}`)
}

// Doklad převzatý z počátečních stavů: částku nese otevírací zápis, vlastní zápis nemá.
const openingBalance = useOpeningBalanceDocument({
  api: { get: purchaseInvoicesApi.openingBalance, mark: purchaseInvoicesApi.markOpeningBalance, unmark: purchaseInvoicesApi.unmarkOpeningBalance },
  agenda: 'purchase_invoices',
  enabled: () => isDoubleEntry.value && !!invoice.value && invoice.value.status !== 'draft',
  onChanged: () => load(),
})
const canMarkOpeningBalance = computed(() => !!invoice.value && openingBalance.canManage.value
  && !openingBalance.inOpening.value && invoice.value.status !== 'cancelled'
  && !invoice.value.locked?.journal_entry_id)
const canUnmarkOpeningBalance = computed(() => openingBalance.canManage.value && openingBalance.inOpening.value)

// Zaúčtování do deníku (podvojné účetnictví). BE je idempotentní (source_type+source_id),
// po úspěchu přenačteme detail (booked_at → badge „Zaúčtováno" + proklik do deníku).
const canPostToJournal = computed(() =>
  !!invoice.value
  && isDoubleEntry.value
  && !openingBalance.inOpening.value
  && !invoice.value.locked?.journal_entry_id
  && invoice.value.document_kind !== 'advance'
  && invoice.value.status !== 'draft'
  && invoice.value.status !== 'cancelled'
  && auth.canWrite('purchase_invoices'))

// Doklad označený jako zaúčtovaný (booked_at), ke kterému v deníku zápis není - typicky
// po převodu z jiného programu, kde doklad zaúčtovaný nebyl. Zaúčtování zůstává dostupné.
const bookedWithoutEntry = computed(() => canPostToJournal.value && !!invoice.value?.booked_at)

// Místo slepého confirm() se otevře náhled kontace — u dokladu v cizí měně nebo
// v přenesené daňové povinnosti má zápis víc než dva řádky a odklepnout ho neviděný
// znamená hledat případnou chybu až zpětně v deníku.
const postingPreviewOpen = ref(false)
const expenseRuleTemplateOpen = ref(false)
const postingRuleOpen = ref(false)

/**
 * Nákladové pravidlo, podle kterého se doklad zaúčtoval. `null` znamená, že za
 * klasifikací žádné firemní pravidlo nestojí (katalog frází, klíčová slova, práh
 * §26/2, AI nebo ruční volba) — a to se v UI musí říct, ne mlčet: uživatel by jinak
 * hledal pravidlo, které neexistuje.
 */
const expenseRule = computed(() => {
  const c = invoice.value?.expense_classification
  return c && c.rule_id ? c : null
})

/** Editace se otevírá jen u pravidla, které pořád existuje — smazané nemá co editovat. */
const canEditExpenseRule = computed(() =>
  !!expenseRule.value?.rule_exists && auth.canWrite('accounting'))

const editingExpenseRuleId = ref<number | null>(null)

function openExpenseRuleEdit() {
  if (!canEditExpenseRule.value || !expenseRule.value) return
  // TÝŽ formulář jako na /templates (ExpenseRuleTemplateModal → ExpenseRules),
  // jen předvyplněný na konkrétní pravidlo — druhý formulář by se s ním rozešel.
  editingExpenseRuleId.value = expenseRule.value.rule_id
  expenseRuleTemplateOpen.value = true
}

function postToJournal() {
  if (!invoice.value || !canPostToJournal.value) return
  postingPreviewOpen.value = true
}

function openExpenseRuleTemplate() {
  if (!invoice.value || !auth.canWrite('accounting') || invoice.value.vendor_id <= 0) return
  editingExpenseRuleId.value = null
  expenseRuleTemplateOpen.value = true
}

// Přeúčtovat = oprava kontace, která v deníku UŽ JE. Tlačítko proto NENÍ mezi akcemi
// dokladu, ale uvnitř sekce Zaúčtování u toho zápisu, kterého se týká
// ({@see DocumentPostingPanel}); tady se jen přenačte doklad, protože přeúčtování
// mění i „kdo/kdy zaúčtoval".
async function onReposted() {
  await load()
  toast.success(t('accounting.repost.done'))
}

async function onPosted() {
  await load()
  toast.success(t('common.post_document_success'))
}

// ─── Lišta akcí (sdílená ActionBar) ───
// Primární = hlavní dopředný stavový přechod (typicky „Uhrazeno"); zaúčtování je sekundární,
// reverzní přechody sekundární/neutrální, storno + exporty + smazání v „…" overflow.
const postingSettlementId = ref<number | null>(null)

/** Doúčtuje zápočet, kterému chybí účetní zápis, a načte doklad znovu. */
async function postSettlement(settlementId: number) {
  postingSettlementId.value = settlementId
  try {
    await accountingApi.postSettlement(settlementId)
    toast.success(t('purchase_invoice.payment_provenance.settlement_posted'))
    await load()
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    postingSettlementId.value = null
  }
}

const paymentCalendarOpen = ref(false)

const { entry: assistantEntry, canAsk: canAskAssistant, open: openAssistant, close: closeAssistant } = useAssistantEntry()

const purchaseActions = computed<ActionItem[]>(() => {
  const inv = invoice.value
  if (!inv) return []
  const w = auth.canWrite('purchase_invoices')
  const canTransition = auth.canWrite('purchase_invoices.transition')
  const canDeletePermission = auth.canWrite('purchase_invoices.delete')
  const items: ActionItem[] = []
  const groups = documentActionGroups(t)
  items.push({
    key: 'ask-assistant', label: t('accounting.ai_assistant.context.document'), icon: 'help', tier: 'overflow', group: groups.accounting, variant: 'primary',
      show: canAskAssistant.value, run: () => openAssistant({ kind: 'purchase_invoice', id: inv.id, as_of: inv.tax_date || inv.issue_date,
        currency: inv.currency || undefined, intent: 'explain_document' }, inv.varsymbol || inv.vendor_invoice_number || undefined)
  })

  // Upravit (koncept) i Upravit (force) jako první sekundární akce: v hlavičce hned vedle hlavního kroku.
  items.push({ key: 'clone', label: t('common.clone_document'), icon: 'copy', tier: 'overflow', group: groups.documents, variant: 'neutral',
    show: auth.canWrite('purchase_invoices.create'), to: documentCloneRoute('purchase', inv.id) })
  items.push({ key: 'edit', label: t('common.edit'), icon: 'edit', tier: 'secondary', variant: 'success',
    show: canEdit.value && w && !lockedForMe.value, to: `/purchase-invoices/${inv.id}/edit` })
  items.push({ key: 'force-edit', label: t('purchase_invoice.force_edit'), icon: 'edit', tier: 'secondary', variant: 'warning',
    show: canForceEdit.value, title: t('purchase_invoice.force_edit_hint') as string, run: confirmForceEdit })

  // Skupina určuje, kam sekundární akce spadne v „…“, když se do hlavičky nevejde.
  items.push({ key: 'bank-match', label: t('bank.invoice_match.action'), icon: 'link', tier: 'secondary', group: groups.payments, variant: 'success',
    show: canMatchBankPayment.value, disabled: acting.value, run: openBankMatch })
  // Vzájemný zápočet s partnerem: stránka Zápočty předvyplněná dodavatelem a touto fakturou.
  items.push({ key: 'mutual-offset', label: t('accounting.offsets.mutual_offset_action'), icon: 'swap', tier: 'secondary', group: groups.payments, variant: 'primary',
    show: isDoubleEntry.value && auth.canWrite('accounting.offsets') && ['invoice', 'receipt'].includes(inv.document_kind)
      && ['received', 'booked'].includes(inv.status) && (inv.currency ?? 'CZK') === 'CZK' && Number(inv.remaining_amount ?? 0) > 0.005,
    to: offsetRoute(Number(inv.vendor_id), [{ doc_type: 'purchase_invoice', doc_id: inv.id, amount: null }]) })

  if (canTransition) {
    for (const target of allowedTransitions.value) {
      // Ruční „Označit jako zaúčtované" (received→booked) je vestigiální (dědictví z MyInvoice
      // bez účetnictví) — z UI odstraněno v obou režimech. BE přechod + testy zůstávají.
      if (target === 'booked') continue
      // Doklad čeká na schválení / byl zamítnut: přijetí řídí schvalování (odeslat znovu), ne ruční přechod.
      if (target === 'received' && inv.status === 'draft'
        && (approvalStatus.value === 'pending' || approvalStatus.value === 'rejected' || approvalWorkflowBlocked.value)) continue
      if (target === 'received' && (inv.status === 'paid' || inv.status === 'cancelled')) {
        items.push({ key: `t-${target}`, label: transitionLabel(target), icon: 'uturn', tier: 'secondary', variant: 'neutral',
          disabled: acting.value, run: () => transition('received') })
      } else if (target === 'cancelled') {
        items.push({ key: `t-${target}`, label: t('purchase_invoice.actions.mark_cancelled'), icon: 'x', tier: 'destructive', variant: 'danger',
          disabled: acting.value, run: () => transition('cancelled') })
      } else {
        const icon: ActionItem['icon'] = target === 'paid' ? 'checkCircle' : target === 'received' ? 'check' : 'inbox'
        items.push({ key: `t-${target}`, label: transitionLabel(target), icon,
          tier: 'primary', variant: target === 'paid' ? 'success' : 'primary',
          disabled: acting.value,
          run: () => transition(target) })
      }
    }
  }

  items.push({ key: 'approval-request',
    label: t(approvalWorkflowBlocked.value ? 'purchase_approval.workflow.retry' : 'purchase_approval.action.request_again'),
    icon: approvalWorkflowBlocked.value ? 'cycle' : 'send', tier: 'primary', variant: 'primary',
    show: canRequestApproval.value, disabled: acting.value, run: requestApprovalAgain })

  items.push({ key: 'settle-rest', label: t('purchase_invoice.payment_summary.settle_rest'), icon: 'coin', tier: 'secondary', group: groups.payments, variant: 'warning',
    show: canSettleRest.value, run: () => { settleRestOpen.value = true } })
  items.push({ key: 'qr', label: t('purchase_invoice.qr.button'), icon: 'qr', tier: 'secondary', group: groups.payments, variant: 'primary',
    show: canPayWithQr.value, run: openQr })

  items.push({ key: 'vendor', label: t('purchase_invoice.vendor_detail'), icon: 'user', tier: 'secondary', group: groups.communication, variant: 'neutral',
    show: !!inv.vendor_id, to: `/clients/${inv.vendor_id}` })

  items.push({ key: 'post', label: t('common.post_document'), icon: 'clipboardCheck', tier: 'secondary', group: groups.accounting, variant: 'primary',
    show: canPostToJournal.value, disabled: acting.value, loading: acting.value, run: postToJournal })
  items.push({ key: 'vat-treatment', label: t('purchase_invoice.vat_treatment.change.action'), icon: 'tag', tier: 'secondary', group: groups.accounting, variant: 'warning',
    show: canChangeVatTreatment.value, title: t('purchase_invoice.vat_treatment.change.action_hint') as string,
    disabled: acting.value, run: () => { vatTreatmentOpen.value = true } })
  items.push({ key: 'vendor-from-card', label: t('client.partner_identity.take_vendor_menu'), icon: 'user', tier: 'secondary', group: groups.accounting, variant: 'warning',
    show: canTakeVendorFromCard.value, disabled: acting.value || !!vendorFromCardBlocked.value,
    disabledReason: vendorFromCardBlocked.value ?? undefined, run: () => { partnerFromCardOpen.value = true } })
  items.push({ key: 'journal', label: t('common.view_in_journal'), icon: 'chart', tier: 'secondary', group: groups.accounting, variant: 'neutral',
    show: isDoubleEntry.value && auth.canRead('accounting') && !!inv.locked?.journal_entry_id,
    to: { name: 'accounting-journal', query: { source_type: 'purchase_invoice', source_id: String(inv.id) } } })

  items.push({ key: 'stock-receipt', label: t('stock.receipt.action'), icon: 'box', tier: 'secondary', variant: 'success',
    show: stockEnabled.value && hasStockReceiptLines.value
      && auth.canWrite('stock') && inv.status !== 'draft' && inv.status !== 'cancelled',
    run: () => { stockReceiptOpen.value = true } })

  // Platební kalendář (issue #140): další platby se stejným číslem dokladu podle tohoto vzoru.
  // Týká se jen dokladů pro opakované platby (nájem, energie), proto v „…“, ne v hlavní liště.
  items.push({ key: 'payment-calendar', label: t('purchase_invoice.payment_calendar.action'), icon: 'cycle', tier: 'overflow', group: groups.payments, variant: 'primary',
    show: ['invoice', 'receipt', 'advance'].includes(inv.document_kind) && inv.status !== 'cancelled'
      && Number(inv.total_with_vat) > 0 && auth.canWrite('purchase_invoices.create'),
    disabled: acting.value, run: () => { paymentCalendarOpen.value = true } })

  items.push({ key: 'expense-template', label: t('accounting.template.create_expense'), icon: 'doc', tier: 'overflow', group: groups.accounting, variant: 'neutral',
    show: isDoubleEntry.value && auth.canWrite('accounting') && inv.vendor_id > 0,
    run: openExpenseRuleTemplate })
  items.push({ key: 'posting-rule', label: t('accounting.template.create_posting_rule'), icon: 'doc', tier: 'overflow', group: groups.accounting, variant: 'neutral',
    show: isDoubleEntry.value && auth.canWrite('bank.rules'), run: () => { postingRuleOpen.value = true } })

  items.push({ key: 'orig', label: t('purchase_invoice.pdf.download_original'), icon: 'doc', tier: 'overflow', group: groups.documents, variant: 'neutral',
    show: !!inv.pdf_path, href: purchaseInvoicesApi.pdfUrl(inv.id) })
  items.push({ key: 'source', label: t('purchase_invoice.source.download'), icon: 'inbox', tier: 'overflow', group: groups.documents, variant: 'neutral',
    show: !!inv.source_format, href: purchaseInvoicesApi.sourceUrl(inv.id) })
  items.push({ key: 'exp-pdf', label: t('purchase_invoice.export.our_pdf'), icon: 'doc', tier: 'overflow', group: groups.documents, variant: 'neutral',
    href: purchaseInvoicesApi.ourPdfUrl(inv.id) })
  items.push({ key: 'accounting-document', label: t('accounting.accounting_document.print'), icon: 'doc', tier: 'overflow', group: groups.documents, variant: 'neutral',
    show: isDoubleEntry.value && auth.canRead('accounting') && inv.status !== 'draft',
    href: accountingApi.accountingDocumentPdfUrl('purchase-invoices', inv.id) })
  items.push({ key: 'exp-isdoc', label: t('purchase_invoice.export.isdoc'), icon: 'inbox', tier: 'overflow', group: groups.documents, variant: 'primary',
    href: purchaseInvoicesApi.isdocUrl(inv.id) })
  items.push({ key: 'exp-pohoda', label: t('purchase_invoice.export.pohoda'), icon: 'doc', tier: 'overflow', group: groups.documents, variant: 'warning',
    href: purchaseInvoicesApi.pohodaUrl(inv.id) })

  items.push({ key: 'opening-balance-mark', label: t('accounting.opening_balance_document.mark'), icon: 'archive', tier: 'advanced', variant: 'warning',
    show: canMarkOpeningBalance.value, disabled: acting.value || openingBalance.busy.value,
    title: t('accounting.opening_balance_document.mark_tooltip') as string, run: () => { openingBalance.confirming.value = 'mark' } })
  items.push({ key: 'opening-balance-unmark', label: t('accounting.opening_balance_document.unmark'), icon: 'uturn', tier: 'advanced', variant: 'neutral',
    show: canUnmarkOpeningBalance.value, disabled: acting.value || openingBalance.busy.value,
    run: () => { openingBalance.confirming.value = 'unmark' } })

  // storno, mazání a admin „force" smazání: v „…“ vždy úplně dole, červeně
  items.push({ key: 'approval-cancel', label: t('purchase_approval.action.cancel'), icon: 'x', tier: 'destructive', variant: 'danger',
    show: canCancelApproval.value, disabled: acting.value, run: cancelApproval })
  items.push({ key: 'delete', label: t('common.delete'), icon: 'trash', tier: 'destructive', variant: 'danger',
    show: canDelete.value && canDeletePermission && !(auth.isClientRole && draftDeletionLockedForClient(inv.locked,
      !!inv.bank_payments?.length || !!inv.cash_payments?.length || !!inv.settlement_payments?.length,
      Array.isArray(inv.bank_payments) && Array.isArray(inv.cash_payments) && Array.isArray(inv.settlement_payments))), disabled: acting.value, run: remove })
  items.push({ key: 'force-delete', label: t('purchase_invoice.force_delete'), icon: 'trash', tier: 'destructive', variant: 'danger',
    show: canForceDelete.value, title: t('purchase_invoice.confirm.force_delete_warning') as string, run: forceDelete })

  const ordered = inv.status !== 'paid' ? prioritizeAfterPayment(items, [], 'bank-match') : items
  return [...ordered, ...messageActions.value]
})
useWindowTitle(
  () => invoice.value ? [t(`purchase_invoice.document_kind.${invoice.value.document_kind}`), invoice.value.varsymbol || invoice.value.vendor_invoice_number].filter(Boolean).join(' ') : null,
  () => invoice.value?.vendor_company_name ?? null,
)
useWindowRefresh(async () => {
  const generation = loadGeneration
  const invoiceId = id.value
  const [updated, events] = await Promise.all([purchaseInvoicesApi.get(invoiceId), purchaseInvoicesApi.activity(invoiceId)])
  if (generation !== loadGeneration || invoiceId !== id.value) return
  invoice.value = updated
  activity.value = events
  void openingBalance.load(invoiceId)
  if (stockIntegrationVisible.value) void loadStockIntegration(invoiceId, generation)
}, () => !loading.value && !acting.value && !qrEditing.value && !qrSaving.value && !reviewOpen.value
  && !markPaidOpen.value && !settleRestOpen.value && !advanceModalOpen.value
  && !stockReceiptOpen.value && !paymentCalendarOpen.value && !bankMatchTarget.value
  && !openingBalance.confirming.value && !openingBalance.busy.value)
const { control: densityControl, density: documentDensity } = useDocumentDensity('purchase-detail')
</script>

<template>
  <div v-if="loading" class="text-center text-neutral-500 py-12">{{ t('common.loading') }}</div>
  <div v-else-if="error" class="max-w-5xl">
    <div class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">{{ error }}</div>
  </div>

  <div v-else-if="invoice">
    <DocumentPreviewSplit :ctrl="pdfPreview" :show="!!invoice.pdf_path && pdfPreviewOpen" :src="pdfInlineUrl"
      :file-name="invoice.pdf_original_name" form-class="space-y-4" narrow-class="max-w-5xl" :form-density="documentDensity">
      <DefinePdfSection>
        <div v-if="invoice.pdf_path" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
          <!-- Na mobilu se trojice tlačítek vedle názvu souboru nevejde — bez zalomení
               se zmáčkla do úzkého sloupce a každý popisek se lámal na dva řádky.
               Zalomí se tedy celý blok: nejdřív soubor, pod ním řada tlačítek. -->
          <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 border-b border-neutral-100">
            <div class="flex items-center gap-3 min-w-0">
              <svg class="w-7 h-8 shrink-0" viewBox="0 0 32 36" xmlns="http://www.w3.org/2000/svg">
                <path fill="#dc2626" d="M4 2h16l8 8v22a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/>
                <path fill="#ffffff" opacity="0.35" d="M20 2v8h8z"/>
                <text x="16" y="26" fill="#ffffff" font-family="Arial,Helvetica,sans-serif" font-size="8" font-weight="700" text-anchor="middle" letter-spacing="0.3">PDF</text>
              </svg>
              <div class="min-w-0">
                <div class="font-medium text-sm truncate">{{ invoice.pdf_original_name || 'invoice.pdf' }}</div>
                <div class="text-xs text-neutral-500">{{ Math.round((Number(invoice.pdf_size_bytes) || 0) / 1024) }} KiB · {{ invoice.pdf_uploaded_at ? formatDate(invoice.pdf_uploaded_at.slice(0,10)) : '' }}</div>
              </div>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <button type="button" @click="pdfPreview.toggle()"
                class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>
                  <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                </svg>
                {{ pdfPreviewOpen ? t('purchase_invoice.pdf.hide') : t('purchase_invoice.pdf.show') }}
              </button>
              <a :href="purchaseInvoicesApi.pdfUrl(invoice.id)" target="_blank"
                 @click="downloadPdfToCompanyFolder($event, invoice.id, invoice.vendor_invoice_number)"
                 class="cursor-pointer px-3 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap">
                <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                {{ t('purchase_invoice.pdf.download') }}
              </a>
              <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe" type="button" @click="deletePdf"
                class="cursor-pointer px-3 h-9 text-sm border border-danger-500/50 text-danger-500 hover:bg-danger-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0 1 16.138 21H7.862a2 2 0 0 1-1.995-1.858L5 7m5 4v6m4-6v6M1 7h22M9 7V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"/></svg>
                {{ t('purchase_invoice.pdf.delete') }}
              </button>
            </div>
          </div>
        </div>
        <div v-else data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.pdf.title') }}</h3>
          <PdfDropzone v-if="auth.canWrite('purchase_invoices') && !lockedForMe" crop-photos :uploading="pdfUploading" @file-dropped="onPdfDropped" @error="onPdfError" />
          <p v-else class="text-sm text-neutral-500">{{ t('purchase_invoice.pdf.no_pdf') }}</p>
        </div>
      </DefinePdfSection>
      <div class="flex flex-wrap items-center gap-2" data-test="document-detail-navigation">
        <RouterLink :to="listNav.listPath.value ?? '/purchase-invoices'" :aria-label="t('purchase_invoice.back_to_list')" :title="t('purchase_invoice.back_to_list')"
          class="document-detail-back whitespace-nowrap text-sm text-neutral-600 hover:text-neutral-900">
          <span>{{ t('purchase_invoice.back_to_list') }}</span>
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </RouterLink>
        <div class="ml-auto flex flex-wrap items-center justify-end gap-2">
          <ListNavArrows v-if="listNav.active.value" :has-previous="listNav.hasPrevious.value" :has-next="listNav.hasNext.value"
            :busy="listNav.busy.value" @previous="listNav.previous" @next="listNav.next" />
          <DensityToggle :ctrl="densityControl" document-appearance compact-trigger data-test="document-density-toggle" />
        </div>
      </div>

      <!-- AI extraction warning — uživatel by měl řádky ověřit proti PDF před zaúčtováním. -->
      <div v-if="invoice.extraction_warning" class="p-3 bg-warning-50 border border-warning-500/40 rounded-md flex gap-3 items-start">
        <svg class="w-5 h-5 shrink-0 text-warning-600 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
        </svg>
        <div class="text-sm flex-1 min-w-0">
          <div class="font-medium text-warning-700">{{ t('purchase_invoice.extraction.warning_title') }}</div>
          <ExtractionWarningText :warning="invoice.extraction_warning" class="text-warning-700/90 mt-1"
            dismissible :busy="dismissingWarning" @dismiss="dismissWarning" />
        </div>
        <div class="flex flex-col gap-1.5 shrink-0">
          <button type="button" :class="btnFilledSm('warning')" @click="reviewOpen = true">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            {{ t('purchase_invoice.extraction_review.open') }}
          </button>
          <button
            type="button"
            @click="dismissWarning()"
            :disabled="dismissingWarning"
            class="cursor-pointer text-xs px-2 py-1 border border-warning-500/50 rounded text-warning-700 hover:bg-warning-100 disabled:opacity-50"
          >
            {{ t('purchase_invoice.extraction.dismiss') }}
          </button>
        </div>
      </div>
      <!-- Bez hlášení vytěžení, ale s chybějící povinnou dimenzí: totéž okno kontroly. -->
      <div v-else-if="missingDimensions(invoice).length" class="p-3 bg-danger-50 border border-danger-500/40 rounded-md flex flex-wrap gap-3 items-center justify-between" data-test="missing-dimension-notice">
        <span class="text-sm text-danger-600">
          {{ t('purchase_invoice.extraction_review.dimensions.detail_notice', { types: missingDimensions(invoice).map(m => m.type_name).join(', ') }) }}
        </span>
        <button type="button" :class="btnFilledSm('warning')" class="whitespace-nowrap" @click="reviewOpen = true">
          <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
          {{ t('purchase_invoice.extraction_review.open') }}
        </button>
      </div>
      <ExtractionReviewModal v-if="reviewOpen" :invoice-ids="[invoice.id]" :only-flagged="false" @updated="onReviewUpdated" @close="onReviewClose" />

      <!-- ═══ Hlavička: varsymbol + status + akce ═══ -->
      <!-- Hlavička se zalamuje podle místa, ne podle breakpointu: ve sloupci vedle náhledu PDF
           by štítky vedle akcí dostaly tak úzký pruh, že by šel každý na vlastní řádek. -->
      <div class="flex flex-wrap items-start justify-between gap-3 md:gap-4" data-test="detail-header">
        <h1 data-density-title class="text-2xl font-semibold flex items-center gap-x-3 gap-y-2 flex-wrap min-w-0 flex-[1_1_20rem] *:whitespace-nowrap *:max-w-full">
          <span v-if="invoice.varsymbol" class="font-mono">{{ invoice.varsymbol }}</span>
          <span v-else class="text-neutral-400 font-mono">#{{ invoice.id }}</span>
          <span class="text-xs px-2 py-0.5 rounded font-normal" :class="statusBadgeClass(invoice.status)">
            {{ t(`purchase_invoice.status.${invoice.status}`) }}
          </span>
          <span v-if="invoice.overpaid" class="text-xs px-2 py-0.5 rounded font-normal bg-purple-50 text-purple-700 border border-purple-500/30" data-test="pi-overpaid">{{ t('purchase_invoice.overpaid_badge') }}</span>
          <ApprovalStatusBadge :status="approvalDisplayStatus ?? invoice.approval_status" />
          <span class="text-xs px-2 py-0.5 rounded font-normal bg-neutral-100 text-neutral-600">
            {{ t(`purchase_invoice.document_kind.${invoice.document_kind}`) }}
          </span>
          <PostingBadge v-if="invoice.locked?.journal_entry_id"
            :booked-at="invoice.booked_at" :journal-entry-id="invoice.locked.journal_entry_id" with-label />
          <LockedBadge v-else-if="invoice.locked" :lock="invoice.locked" />
          <span v-if="openingBalance.inOpening.value" data-test="opening-balance-badge"
            class="text-xs px-2 py-0.5 rounded font-normal bg-neutral-100 text-neutral-600 border border-neutral-200"
            :title="t('accounting.opening_balance_document.badge_tooltip', { date: formatDate(openingBalance.state.value?.entry_date ?? null) })">
            {{ t('accounting.opening_balance_document.badge') }}
          </span>
          <WhyChip v-if="!invoice.locked?.journal_entry_id && invoice.ai_posting_suggestion" :provenance="{
            source: 'ai',
            mode: 'approved',
            confidence: invoice.ai_posting_suggestion.confidence,
            detector: null,
            rule_id: null,
            rule_name: null,
            suggestion_id: invoice.ai_posting_suggestion.id,
            decided_at: '',
            decided_by: null,
          }" />
          <span v-if="stockProposal && stockRequestedTotal > 0" class="text-xs px-2 py-0.5 rounded font-normal"
            :class="stockFullyReceived ? 'bg-success-50 text-success-600' : 'bg-neutral-100 text-neutral-600'">
            {{ t('stock.receipt.received_badge', { received: stockReceivedTotal, total: stockRequestedTotal }) }}
          </span>
          <span v-if="stockProposal?.pf_changed_after_receipt" class="text-xs px-2 py-0.5 rounded font-normal bg-warning-50 text-warning-600 truncate"
            :title="t('stock.receipt.pf_changed_warning')">
            ⚠ {{ t('stock.receipt.pf_changed_warning') }}
          </span>
          <a
            v-if="invoice.source_format"
            :href="purchaseInvoicesApi.sourceUrl(invoice.id)"
            class="text-xs px-2 py-0.5 rounded font-normal bg-emerald-100 text-emerald-700 hover:bg-emerald-200 transition-colors"
            :title="t('purchase_invoice.source.badge_title')"
          >{{ invoice.source_format.toUpperCase() }}</a>
          <!-- Doklad proti vytěžené příloze (skenu nebo PDF z importu); bez vytěžení se nezobrazí. -->
          <AttachmentCheckBadge entity-type="purchase_invoice" :entity-id="invoice.id"
            :can-acknowledge="auth.canWrite('purchase_invoices')" />
        </h1>
        <ActionBar :actions="purchaseActions" :desktop-inline="2" />
        <AiAssistantContextModal v-if="assistantEntry" :entry="assistantEntry" @close="closeAssistant" />
        <button v-if="isPhone && invoice.pdf_path" type="button" data-test="phone-open-pdf"
          :class="btnOutline('primary')" class="h-11 w-full justify-center" @click="phonePdfOpen = true">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
          {{ t('purchase_invoice.pdf.open_fullscreen') }}
        </button>
      </div>

      <!-- Příznak zaúčtování bez zápisu v deníku (např. převzato z jiného programu nezaúčtované). -->
      <div v-if="bookedWithoutEntry" class="p-3 bg-warning-50 border border-warning-500/40 rounded-md text-sm text-warning-700" data-test="booked-without-entry">
        <div class="font-medium">{{ t('common.booked_without_entry_title') }}</div>
        <div class="mt-1 text-warning-700/90">{{ t('common.booked_without_entry_hint') }}</div>
      </div>

      <div v-if="invoice.document_kind === 'advance' && isDoubleEntry"
        class="mt-3 rounded-md border border-primary-200 bg-primary-50 px-4 py-2.5 text-sm text-primary-700">
        {{ t('purchase_invoice.advance_posting_hint') }}
      </div>

      <!-- ═══ Vendor + číslo dokladu (řádek pod headerem, paralel s vystavenou InvoiceDetail) ═══ -->
      <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
        <div class="flex-1 min-w-0 space-y-1">
          <div class="text-lg font-semibold text-neutral-900">
            <RouterLink v-if="invoice.vendor_id" :to="`/purchase-invoices?vendor=${invoice.vendor_id}`"
              class="text-primary-700 hover:text-primary-800 hover:underline"
              :title="t('purchase_invoice.show_invoices_for_vendor')">
              {{ invoice.vendor_company_name }}
            </RouterLink>
            <template v-else>{{ invoice.vendor_company_name }}</template>
            <ClientQuickLinks v-if="invoice.vendor_id" :client-id="invoice.vendor_id" vendor />
          </div>
          <PartnerIdentityLine v-if="invoice.vendor_id" :client="vendorCard" :document-has-vat="Number(invoice.total_vat) !== 0"
            :document-check="invoice.vendor_dic_check" :can-take-from-card="canTakeVendorFromCard" @take-from-card="partnerFromCardOpen = true" />
          <div class="text-sm text-neutral-600 font-mono">
            {{ t('purchase_invoice.fields.vendor_invoice_number') }}: {{ invoice.vendor_invoice_number }}
          </div>
        </div>
      </div>

      <template v-if="isPhone">
        <div data-test="phone-summary" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm space-y-3">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="text-xs text-neutral-500">{{ t('purchase_invoice.totals.to_pay') }}</div>
              <div class="text-2xl font-semibold font-mono text-neutral-900 break-words">{{ formatMoney(phoneToPay, invoice.currency) }}</div>
              <div class="text-xs text-neutral-500 mt-0.5">
                {{ t('purchase_invoice.totals.with_vat') }}: <span class="font-mono">{{ formatMoney(invoice.total_with_vat, invoice.currency) }}</span>
              </div>
            </div>
            <span data-test="phone-payment-state" class="shrink-0 inline-flex items-center min-h-9 px-3 rounded-full border text-sm font-medium" :class="phonePaymentStateClass">
              {{ t('purchase_invoice.phone_summary.state.' + phonePaymentState) }}
            </span>
          </div>
          <dl data-density-values class="grid grid-cols-2 gap-3 text-sm border-t border-neutral-100 pt-3">
            <div>
              <dt class="text-xs text-neutral-500">{{ t('purchase_invoice.fields.due_date') }}</dt>
              <dd class="font-mono" :class="phonePaymentState === 'overdue' ? 'text-danger-600 font-semibold' : ''">{{ formatDate(invoice.due_date) }}</dd>
            </div>
            <div v-if="showPaymentSummary && phonePaymentState === 'partial'">
              <dt class="text-xs text-neutral-500">{{ t('purchase_invoice.payment_summary.remaining') }}</dt>
              <dd class="font-mono font-semibold">{{ formatMoney(invoice.remaining_amount ?? 0, invoice.currency) }}</dd>
            </div>
            <div v-else>
              <dt class="text-xs text-neutral-500">{{ t('purchase_invoice.fields.issue_date') }}</dt>
              <dd class="font-mono">{{ formatDate(invoice.issue_date) }}</dd>
            </div>
          </dl>
        </div>
        <ReusePdfSection />
        <button type="button" data-test="phone-details-toggle" :aria-expanded="phoneDetailsOpen"
          class="cursor-pointer w-full min-h-11 px-4 inline-flex items-center justify-between gap-2 rounded-lg border border-neutral-200 bg-surface text-sm font-medium text-neutral-700 shadow-sm"
          @click="phoneDetailsOpen = !phoneDetailsOpen">
          <span>{{ t('purchase_invoice.phone_summary.details') }}</span>
          <svg class="w-4 h-4 transition-transform" :class="phoneDetailsOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" /></svg>
        </button>
      </template>

      <!-- ═══ Propojení se zálohou — banner pod headerem (sjednoceno s vydanou fakturou) ═══ -->
      <!-- Tento doklad JE záloha → odkaz na vyúčtovací fakturu (+ odpojení) -->
      <div v-if="invoice.settled_by"
        class="bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm space-y-2" data-test="advance-settled-by">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-primary-700 font-medium min-w-0">{{ t('purchase_invoice.advance_link.settled_by') }}</span>
          <button v-if="canDrawAdvanceAgain" type="button" @click="openPairModal('final')" :disabled="linkingAdvance"
            :class="btnOutlineSm('primary')" data-test="advance-draw-more">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
            {{ t('purchase_invoice.advance_link.draw_more') }}
          </button>
        </div>
        <ul class="divide-y divide-primary-200/60">
          <li v-for="fin in settledByAll" :key="fin.id" data-test="advance-settled-by-row"
            class="flex flex-wrap items-center justify-between gap-2 py-1.5 first:pt-0 last:pb-0">
            <RouterLink :to="`/purchase-invoices/${fin.id}`" class="font-mono font-medium text-primary-700 hover:underline">
              {{ advanceLabel(fin) }}
            </RouterLink>
            <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe" type="button" @click="unlinkAdvance(fin.id)" :disabled="linkingAdvance"
              :class="btnOutlineSm('neutral')">
              <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('purchase_invoice.advance_link.unlink') }}
            </button>
          </li>
        </ul>
        <p v-if="invoice.advance_balance" class="text-primary-700/80 text-xs" data-test="advance-balance">
          {{ t('purchase_invoice.advance_link.balance', {
            paid: formatMoney(invoice.advance_balance.paid, invoice.currency),
            drawn: formatMoney(invoice.advance_balance.drawn, invoice.currency),
            remaining: formatMoney(invoice.advance_balance.remaining, invoice.currency),
          }) }}
        </p>
        <p v-if="invoice.advance_balance?.source_draw_unverified" class="text-warning-700 text-xs" data-test="advance-draw-unverified">
          {{ t('purchase_invoice.advance_link.source_draw_unverified') }}
        </p>
      </div>
      <!-- Vyúčtovací faktura → odkazy na započtené zálohy (+ odpojení jednotlivé, přidání další) -->
      <div v-else-if="linkedAdvances.length > 0"
        class="bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm space-y-2" data-test="linked-advances">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-primary-700 font-medium min-w-0">
            {{ linkedAdvances.length === 1 ? t('purchase_invoice.advance_link.linked_to') : t('purchase_invoice.advance_link.linked_to_many') }}
          </span>
          <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe && invoice.status !== 'cancelled'" type="button"
            @click="openPairModal('advance')" :disabled="linkingAdvance" :class="btnOutlineSm('primary')" data-test="linked-advance-add">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
            {{ t('purchase_invoice.advance_link.add_more') }}
          </button>
        </div>
        <ul class="divide-y divide-primary-200/60">
          <li v-for="adv in linkedAdvances" :key="adv.id" data-test="linked-advance-row"
            class="flex flex-wrap items-center justify-between gap-2 py-1.5 first:pt-0 last:pb-0">
            <span class="text-primary-700 min-w-0">
              <RouterLink :to="`/purchase-invoices/${adv.id}`" class="font-mono font-medium hover:underline">{{ advanceLabel(adv) }}</RouterLink>
              <span class="text-primary-700/70 font-mono ml-1">(−{{ formatMoney(adv.total_with_vat, adv.currency) }})</span>
            </span>
            <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe" type="button" @click="unlinkAdvance(undefined, adv)" :disabled="linkingAdvance"
              :class="btnOutlineSm('neutral')" data-test="linked-advance-unlink">
              <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('purchase_invoice.advance_link.unlink_one') }}
            </button>
          </li>
        </ul>
        <p v-if="invoice.source_deduction_unverified" class="text-warning-700 text-xs" data-test="source-deduction-unverified">
          {{ t('purchase_invoice.advance_link.source_draw_unverified') }}
        </p>
      </div>
      <!-- Záloha s DDKP, ale faktura zálohu neodečítá → dvojí odpočet DPH, doklad nejde zaúčtovat -->
      <div v-if="linkedAdvances.length > 0 && invoice.advance_deduction_missing"
        class="flex flex-wrap items-center justify-between gap-3 bg-warning-50 border border-warning-200 rounded-lg px-4 py-2.5 text-sm"
        data-test="advance-deduction-missing">
        <span class="text-warning-700 min-w-0">{{ t('purchase_invoice.advance_deduction.missing') }}</span>
        <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe && invoice.status !== 'cancelled'" type="button"
          @click="addAdvanceDeduction" :class="btnFilledSm('warning')">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('purchase_invoice.advance_deduction.add') }}
        </button>
      </div>

      <!-- ═══ Vazba dobropisu ↔ opravovaná faktura (migrace 1096) — čti-only banner ═══ -->
      <!-- Tento doklad JE dobropis → odkaz na opravovanou fakturu -->
      <div v-if="invoice.document_kind === 'credit_note' && invoice.linked_parent"
        class="flex items-center justify-between gap-3 bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm">
        <span class="text-amber-800 min-w-0">
          {{ t('purchase_invoice.credit_note_link.corrects') }}
          <RouterLink :to="`/purchase-invoices/${invoice.linked_parent.id}`" class="font-mono font-medium hover:underline">
            {{ invoice.linked_parent.varsymbol || invoice.linked_parent.vendor_invoice_number || ('#' + invoice.linked_parent.id) }}
          </RouterLink>
          <span class="text-amber-800/70 font-mono">({{ formatMoney(invoice.linked_parent.total_with_vat, invoice.linked_parent.currency) }})</span>
        </span>
        <RouterLink :to="`/purchase-invoices/${invoice.id}/edit`" v-if="auth.canWrite('purchase_invoices') && !lockedForMe"
          class="cursor-pointer text-xs px-2 py-1 border border-neutral-300 rounded text-neutral-600 hover:bg-neutral-50 shrink-0 bg-surface">
          {{ t('common.edit') }}
        </RouterLink>
      </div>
      <!-- Tento doklad je opravovaná faktura → odkaz na dobropis(y) -->
      <div v-if="(invoice.corrected_by?.length ?? 0) > 0"
        class="flex items-start justify-between gap-3 bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm">
        <span class="text-amber-800 min-w-0">
          {{ t('purchase_invoice.credit_note_link.corrected_by') }}
          <template v-for="(cn, i) in invoice.corrected_by" :key="cn.id">
            <span v-if="i > 0">, </span>
            <RouterLink :to="`/purchase-invoices/${cn.id}`" class="font-mono font-medium hover:underline">
              {{ cn.varsymbol || cn.vendor_invoice_number || ('#' + cn.id) }}
            </RouterLink>
            <span class="text-amber-800/70 font-mono">({{ formatMoney(cn.total_with_vat, cn.currency) }})</span>
          </template>
        </span>
      </div>

      <!-- ═══ DDKP (daňový doklad k platbě §28 ZDPH) → vazba na uhrazenou zálohu ═══ -->
      <div v-if="invoice.document_kind === 'tax_document' && invoice.linked_parent"
        class="flex flex-wrap items-center justify-between gap-3 bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm" data-test="tax-document-linked">
        <span class="text-primary-700 min-w-0">
          {{ t('purchase_invoice.tax_document_link.for_advance') }}
          <RouterLink :to="`/purchase-invoices/${invoice.linked_parent.id}`" class="font-mono font-medium hover:underline">
            {{ invoice.linked_parent.varsymbol || invoice.linked_parent.vendor_invoice_number || ('#' + invoice.linked_parent.id) }}
          </RouterLink>
          <span class="text-primary-700/70 font-mono">({{ formatMoney(invoice.linked_parent.total_with_vat, invoice.linked_parent.currency) }})</span>
        </span>
        <button v-if="canChangeTaxDocumentAdvance" type="button" @click="unlinkTaxDocumentAdvance" :disabled="linkingAdvance"
          :class="btnOutlineSm('neutral')" class="whitespace-nowrap" data-test="tax-document-unlink">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('purchase_invoice.tax_document_link.unlink') }}
        </button>
      </div>
      <!-- DDKP bez navázané zálohy i finální faktury → upozorni, že vazba chybí, a nabídni ji -->
      <div v-else-if="invoice.document_kind === 'tax_document' && !invoice.settled_by"
        class="flex flex-wrap items-center justify-between gap-3 bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm" data-test="tax-document-missing">
        <span class="text-amber-800 min-w-0">{{ t('purchase_invoice.tax_document_link.missing') }}</span>
        <button v-if="canChangeTaxDocumentAdvance" type="button" @click="taxDocumentAdvanceOpen = true" :disabled="linkingAdvance"
          :class="btnOutlineSm('primary')" class="whitespace-nowrap" data-test="tax-document-link">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
          {{ t('purchase_invoice.tax_document_link.link') }}
        </button>
      </div>

      <!-- ═══ Záloha/DDKP nespárovaná, ale zůstatek na 314 + pravděpodobná faktura existuje (task #17) ═══ -->
      <div v-if="invoice.unsettled_notice"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm flex gap-3 items-start">
        <svg class="w-5 h-5 shrink-0 text-amber-600 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
        </svg>
        <div class="text-amber-800 min-w-0">
          <div class="font-medium">{{ t('purchase_invoice.unsettled_notice.title') }}</div>
          <div class="mt-1">{{ invoice.unsettled_notice.message }}</div>
          <RouterLink :to="`/purchase-invoices/${invoice.unsettled_notice.candidate.id}`" class="inline-block mt-1 font-medium hover:underline">
            {{ t('purchase_invoice.unsettled_notice.open_candidate') }} →
          </RouterLink>
        </div>
      </div>

      <!-- ═══ Varování: vyúčtovací faktura na zálohu s DDKP → hrozí dvojí odpočet DPH ═══ -->
      <div v-if="invoice._warnings?.includes('advance_has_tax_document')"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.advance_has_tax_document') }}
      </div>

      <!-- ═══ Varování: účtenka vypadá jako doklad k přijaté záloze → nejspíš má být DDKP ═══ -->
      <div v-if="invoice._warnings?.includes('receipt_looks_like_prepayment')"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.receipt_looks_like_prepayment') }}
      </div>

      <!-- ═══ Info: poplatek orgánu veřejné moci → plnění mimo předmět daně (§ 5/4 ZDPH) ═══ -->
      <div v-if="invoice._warnings?.includes('public_authority_fee_out_of_scope')"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.public_authority_fee_out_of_scope') }}
      </div>

      <!-- ═══ Varování: doklad s daní bez klasifikace → tiše mimo přiznání i KH ═══ -->
      <div v-if="invoice._warnings?.includes('missing_vat_classification')"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.missing_vat_classification') }}
      </div>

      <!-- ═══ Varování: pořízení zboží z EU bez data dodání → § 25 nelze dopočítat ═══ -->
      <div v-if="invoice._warnings?.includes('eu_acquisition_delivery_date_missing')"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.eu_acquisition_delivery_date_missing') }}
      </div>

      <!-- ═══ Varování: DUZP neodpovídá § 25 dopočtu z data dodání ═══ -->
      <div v-if="invoice._warnings?.includes('eu_acquisition_tax_date_mismatch')"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.eu_acquisition_tax_date_mismatch') }}
      </div>

      <!-- ═══ Zápočet dobropisu s opravovanou fakturou (issue #140) ═══ -->
      <CreditNoteOffsetNotice
        v-if="invoice.status !== 'draft' && (invoice.document_kind === 'credit_note' || (invoice.corrected_by?.length ?? 0) > 0 || invoice.has_credit_note_offset)"
        doc-type="purchase_invoice" :doc-id="invoice.id" :is-credit-note="invoice.document_kind === 'credit_note'"
        :currency="invoice.currency" :can-write="auth.canWrite('purchase_invoices.transition')" @changed="load" />

      <PaymentCalendarModal v-if="paymentCalendarOpen" :invoice-id="invoice.id" :due-date="invoice.due_date"
        :amount="Number(invoice.total_with_vat)" :currency="invoice.currency" @close="paymentCalendarOpen = false" />
      <PartnerFromCardDialog v-if="partnerFromCardOpen" kind="purchase" :invoice-id="invoice.id"
        @close="partnerFromCardOpen = false" @applied="load" />
      <PurchaseVatTreatmentModal v-if="vatTreatmentOpen" :invoice="invoice" :vat-classifications="treatmentClassifications"
        :is-admin="auth.isCompanyAdminRole" @close="vatTreatmentOpen = false" @saved="onVatTreatmentSaved" />
      <PurchaseForceModeDialog v-if="forceModeOpen" @close="forceModeOpen = false" @choose="onForceModeChosen" />

      <!-- ═══ Úhrady dokladu → provenience (banka + pokladna + zaúčtování úhrady) ═══ -->
      <div v-if="(invoice.bank_payments && invoice.bank_payments.length) || (invoice.cash_payments && invoice.cash_payments.length) || (invoice.settlement_payments && invoice.settlement_payments.length)"
        class="bg-success-50 dark:bg-success-500/[0.06] border border-success-200 dark:border-success-500/20 rounded-lg px-4 py-2.5 text-sm">
        <div class="text-success-700 dark:text-success-400/90 font-medium mb-1.5">{{ t('purchase_invoice.payment_provenance.title') }}</div>
        <ul class="space-y-1.5">
          <!-- Bankovní úhrady → proklik na výpis + na zaúčtování úhrady (deník) -->
          <li v-for="pay in (invoice.bank_payments || [])" :key="`b-${pay.bank_transaction_id}`"
            class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
            <span class="text-success-700/90 dark:text-success-300/85 min-w-0 sm:truncate">
              <span class="inline-block text-[10px] font-medium px-1.5 py-0.5 rounded bg-success-500/15 text-success-700 dark:text-success-300 mr-1">{{ t('purchase_invoice.payment_provenance.source_bank') }}</span>
              <span class="font-mono">{{ formatDate(pay.posted_at) }}</span>
              <span class="font-mono ml-2">{{ formatMoney(pay.amount, pay.currency) }}</span>
              <span v-if="pay.original_amount && pay.original_currency && pay.original_currency !== pay.currency"
                class="font-mono text-success-700/70 ml-1">({{ formatMoney(pay.original_amount, pay.original_currency) }})</span>
              <span v-if="pay.counterparty" class="text-success-700/70 ml-2">{{ pay.counterparty }}</span>
              <span v-if="pay.posted === false" data-testid="pi-bank-payment-unposted"
                class="inline-block text-[10px] font-medium px-1.5 py-0.5 rounded bg-warning-500/15 text-warning-700 dark:text-warning-300 ml-2">{{ t('purchase_invoice.payment_provenance.bank_unposted') }}</span>
            </span>
            <span class="flex flex-wrap items-center gap-x-3 gap-y-1 whitespace-nowrap shrink-0">
              <RouterLink v-if="pay.journal_entry_id && auth.canRead('accounting')" :to="{ name: 'accounting-journal', query: { entry_id: String(pay.journal_entry_id) } }"
                class="text-primary-600 hover:underline">
                {{ t('purchase_invoice.payment_provenance.open_journal') }} →
              </RouterLink>
              <RouterLink :to="{ name: 'bank-detail', params: { id: pay.statement_id } }"
                class="text-primary-600 hover:underline">
                {{ t('purchase_invoice.bank_payment.open_statement') }} →
              </RouterLink>
            </span>
          </li>
          <!-- Hotovostní úhrady → proklik na pokladnu + na zaúčtování úhrady (deník) -->
          <li v-for="pay in (invoice.cash_payments || [])" :key="`c-${pay.cash_document_id}`"
            class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
            <span class="text-success-700/90 dark:text-success-300/85 min-w-0 sm:truncate">
              <span class="inline-block text-[10px] font-medium px-1.5 py-0.5 rounded bg-success-500/15 text-success-700 dark:text-success-300 mr-1">{{ t('purchase_invoice.payment_provenance.source_cash') }}</span>
              <span class="font-mono">{{ formatDate(pay.date) }}</span>
              <span class="font-mono ml-2">{{ formatMoney(pay.amount, pay.currency) }}</span>
              <span v-if="pay.doc_number" class="text-success-700/70 ml-2 font-mono">{{ pay.doc_number }}</span>
              <span v-if="pay.register_name" class="text-success-700/70 ml-2">{{ pay.register_name }}</span>
            </span>
            <span class="flex flex-wrap items-center gap-x-3 gap-y-1 whitespace-nowrap shrink-0">
              <RouterLink v-if="pay.journal_entry_id && auth.canRead('accounting')" :to="{ name: 'accounting-journal', query: { entry_id: String(pay.journal_entry_id) } }"
                class="text-primary-600 hover:underline">
                {{ t('purchase_invoice.payment_provenance.open_journal') }} →
              </RouterLink>
              <RouterLink :to="{ name: 'accounting-cash', query: { register_id: String(pay.register_id), q: pay.doc_number || '' } }"
                class="text-primary-600 hover:underline">
                {{ t('purchase_invoice.payment_provenance.open_cash') }} →
              </RouterLink>
            </span>
          </li>
          <!-- Úhrady zápočtem → proklik na zaúčtování zápočtu (deník) -->
          <li v-for="pay in (invoice.settlement_payments || [])" :key="`s-${pay.settlement_id}`"
            class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
            <span class="text-success-700/90 dark:text-success-300/85 min-w-0 sm:truncate">
              <span class="inline-block text-[10px] font-medium px-1.5 py-0.5 rounded bg-success-500/15 text-success-700 dark:text-success-300 mr-1">{{ t('purchase_invoice.payment_provenance.source_settlement') }}</span>
              <span class="font-mono">{{ formatDate(pay.date) }}</span>
              <span class="font-mono ml-2">{{ formatMoney(pay.amount) }}</span>
              <span class="text-success-700/70 ml-2 font-mono">{{ pay.account_code }}</span>
              <span class="text-success-700/70 ml-1">{{ pay.account_name }}</span>
              <span v-if="pay.note" class="text-success-700/70 ml-2">{{ pay.note }}</span>
            </span>
            <span class="flex flex-wrap items-center gap-x-3 gap-y-1 whitespace-nowrap shrink-0">
              <RouterLink v-if="pay.journal_entry_id && auth.canRead('accounting')" :to="{ name: 'accounting-journal', query: { entry_id: String(pay.journal_entry_id) } }"
                class="text-primary-600 hover:underline">
                {{ t('purchase_invoice.payment_provenance.open_journal') }} →
              </RouterLink>
              <!--
                Zápočet bez zápisu: úhrada je evidovaná, ale deník o ní neví — 321 zůstává
                otevřený a uzávěrková kontrola to hlásí. Vzniká přeúčtováním deníku
                (FK ON DELETE SET NULL) nebo zápočtem pořízeným v daňové evidenci. Doúčtovat
                to musí jít odsud: účetní má doklad před sebou a nemá důvod hledat opravu
                v aktivaci účetnictví.
              -->
              <template v-else>
                <span class="text-warning-700 bg-warning-50 rounded px-1.5 py-0.5 text-xs font-medium">
                  {{ t('purchase_invoice.payment_provenance.settlement_unposted') }}
                </span>
                <button v-if="auth.canWrite('accounting')" type="button"
                  :disabled="postingSettlementId === pay.settlement_id"
                  @click="postSettlement(pay.settlement_id)"
                  class="cursor-pointer text-primary-600 hover:underline disabled:opacity-50">
                  {{ t('purchase_invoice.payment_provenance.post_settlement') }} →
                </button>
              </template>
            </span>
          </li>
        </ul>
      </div>

      <!-- ═══ Spárovaná, ale nezaúčtovaná bankovní platba → 321 zůstává otevřený ═══ -->
      <div v-if="invoice.bank_payments_unposted" data-testid="pi-bank-payments-unposted"
        class="bg-warning-50 border border-warning-500/30 rounded-lg px-4 py-2.5 text-sm flex gap-3 items-start">
        <svg class="w-5 h-5 shrink-0 text-warning-600 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
        </svg>
        <div class="text-warning-700 min-w-0">
          {{ t('purchase_invoice.payment_provenance.bank_unposted_warning') }}
          <template v-if="(invoice.bank_payments || []).some(p => p.posted === false && p.posting_note === 'cross_currency')">
            {{ t('purchase_invoice.payment_provenance.bank_unposted_cross_currency') }}
          </template>
        </div>
      </div>

      <!-- ═══ Ručně/legacy uhrazeno BEZ zaúčtované úhrady → 321 zůstává otevřený ═══ -->
      <div v-if="invoice.mark_paid_unposted"
        class="bg-danger-50 border border-danger-500/40 rounded-lg px-4 py-2.5 text-sm flex gap-3 items-start">
        <svg class="w-5 h-5 shrink-0 text-danger-500 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
        </svg>
        <div class="text-danger-600 min-w-0">
          {{ invoice.document_kind === 'advance'
            ? t('purchase_invoice.payment_provenance.mark_paid_unposted_advance', { date: invoice.paid_at ? formatDate(invoice.paid_at) : '—' })
            : t('purchase_invoice.payment_provenance.mark_paid_unposted', { date: invoice.paid_at ? formatDate(invoice.paid_at) : '—' }) }}
        </div>
      </div>

      <!-- ═══ Konečná faktura zálohy, jejíž úhrada není zaúčtovaná → zúčtování 321/314 chybí ═══ -->
      <div v-if="invoice.linked_advance_unpaid && invoice.linked_advance"
        class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-2.5 text-sm text-amber-800">
        ⚠ {{ t('purchase_invoice.warning.linked_advance_unpaid', {
          advance: invoice.linked_advance.varsymbol || invoice.linked_advance.vendor_invoice_number || ('#' + invoice.linked_advance.id),
        }) }}
      </div>

      <!-- ═══ Datumy & metadata (3 sloupce ala vystavená InvoiceDetail) ═══ -->
      <div v-show="!isPhone || phoneDetailsOpen" data-test="detail-cards" class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,19rem),1fr))] gap-4">
        <!-- Datumy -->
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.fields.issue_date') }} / {{ t('purchase_invoice.fields.tax_date') }} / {{ t('purchase_invoice.fields.due_date') }}</h3>
          <dl data-density-values class="space-y-2 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.fields.issue_date') }}</dt><dd class="font-mono">{{ formatDate(invoice.issue_date) }}</dd></div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.fields.tax_date') }}</dt><dd class="font-mono">{{ invoice.tax_date ? formatDate(invoice.tax_date) : '—' }}</dd></div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.fields.due_date') }}</dt><dd class="font-mono">{{ formatDate(invoice.due_date) }}</dd></div>
            <!-- Zdroj data přijetí rozhoduje o období odpočtu podle § 73 odst. 1 písm. a):
                 otisk dne importu není totéž co datum, které účetní vědomě zadala. -->
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('purchase_invoice.fields.received_at') }}</dt>
              <dd class="text-right">
                <span class="font-mono">{{ formatDate(invoice.received_at) }}</span>
                <span v-if="invoice.received_at_source === 'import'" class="ml-1 text-xs text-warning-600">{{ t('purchase_invoice.fields.received_at_source_import') }}</span>
              </dd>
            </div>
            <div v-if="invoice.paid_at" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right pt-2 border-t border-neutral-100"><dt class="text-neutral-500">{{ t('purchase_invoice.status.paid') }}</dt><dd class="font-mono text-success-600">{{ formatDate(invoice.paid_at) }}</dd></div>
          </dl>
        </div>

        <!-- Měna & úhrada — platební účet je tady s měnou v jedné kartě schválně:
             samostatně byl skoro prázdný a grid se lámal do druhé řady. -->
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.currency_payment_section') }}</h3>
          <dl data-density-values class="space-y-2 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.fields.currency') }}</dt><dd class="font-mono">{{ invoice.currency }}</dd></div>
            <div v-if="invoice.exchange_rate" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.fields.exchange_rate') }}</dt><dd class="font-mono">{{ invoice.exchange_rate }}</dd></div>
            <div v-if="invoice.exchange_rate_date" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.fields.exchange_rate') }} ({{ t('purchase_invoice.fields.exchange_rate_source') }})</dt><dd class="font-mono text-xs">{{ formatDate(invoice.exchange_rate_date) }} / {{ t(`purchase_invoice.exchange_rate_source.${invoice.exchange_rate_source}`) }}</dd></div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('purchase_invoice.fields.prices_include_vat') }}</dt>
              <dd class="font-medium">{{ invoice.prices_include_vat ? t('common.yes') : t('common.no') }}</dd>
            </div>
            <template v-if="hasStoredAccount">
              <div v-if="invoice.payment_iban" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right pt-2 border-t border-neutral-100"><dt class="text-neutral-500">{{ t('purchase_invoice.qr.iban') }}</dt><dd class="font-mono text-xs">{{ invoice.payment_iban }}</dd></div>
              <div v-else class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right pt-2 border-t border-neutral-100"><dt class="text-neutral-500">{{ t('purchase_invoice.qr.account') }}</dt><dd class="font-mono text-xs">{{ invoice.payment_account_number }}/{{ invoice.payment_bank_code }}</dd></div>
              <div v-if="invoice.payment_bic" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.qr.bic') }}</dt><dd class="font-mono">{{ invoice.payment_bic }}</dd></div>
              <div v-if="invoice.payment_variable_symbol" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.qr.variable_symbol') }}</dt><dd class="font-mono">{{ invoice.payment_variable_symbol }}</dd></div>
              <div v-if="invoice.payment_account_source" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.qr.source_label') }}</dt><dd>{{ t('purchase_invoice.qr.source.' + invoice.payment_account_source) }}</dd></div>
            </template>
            <!-- Způsob úhrady. U jiného než převodu zvýrazněný — je to důvod, proč se
                 faktura neobjeví v platebních příkazech, a to musí být na první pohled vidět. -->
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right pt-2 border-t border-neutral-100">
              <dt class="text-neutral-500">{{ t('payment_method.label') }}</dt>
              <dd>
                <span v-if="isNonTransferPayment"
                  class="inline-block text-xs font-medium px-2 py-0.5 rounded bg-warning-50 text-warning-600">
                  {{ t('payment_method.' + (invoice.payment_method || 'bank_transfer')) }}
                </span>
                <span v-else>{{ t('payment_method.bank_transfer') }}</span>
              </dd>
            </div>
          </dl>
          <button v-if="canPayWithQr" type="button" @click="openQr()"
            class="mt-3 cursor-pointer text-sm text-primary-700 hover:underline inline-flex items-center gap-1.5">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4h6v6H4V4zm0 10h6v6H4v-6zM14 4h6v6h-6V4zm2 10h2m2 0v2m-4 2v2m4 0h2m-2-6h.01M14 18h.01"/></svg>
            {{ t('purchase_invoice.qr.button') }}
          </button>
        </div>

        <!-- Daňové zařazení — rychlý přehled údajů, které přímo rozhodují o DPH.
             Účetní klasifikace dokladu je ve sbalené sekci Zaúčtování níže. -->
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.classification.section') }}</h3>
          <dl data-density-values class="space-y-2 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('purchase_invoice.fields.reverse_charge') }}</dt>
              <dd class="font-medium text-right" :class="invoice.reverse_charge ? 'text-warning-600' : 'text-neutral-700'">
                {{ invoice.reverse_charge ? t('common.yes') : t('common.no') }}
              </dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('purchase_invoice.fields.vendor_is_vat_payer') }}</dt>
              <dd class="font-medium text-right" :class="invoice.vendor_is_vat_payer === false ? 'text-warning-600' : 'text-neutral-700'">
                {{ invoice.vendor_is_vat_payer === false ? t('common.no') : t('common.yes') }}
              </dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('purchase_invoice.classification.vat_deduction') }}</dt>
              <dd class="font-medium text-right" :class="deductionClass(effectiveDeduction)" data-test="effective-vat-deduction">
                <template v-if="effectiveDeduction === 'mixed'">{{ t('purchase_invoice.vat_treatment.mixed') }}</template>
                <template v-else>{{ deductionLabel(effectiveDeduction, effectivePercent) }}</template>
                <span v-if="invoice.stock_vat_reduced" class="block text-xs font-normal text-neutral-500">{{ t('purchase_invoice.stock_vat_reduced_label') }}</span>
                <span v-if="vatTreatment?.source === 'allocations'" class="block text-xs font-normal text-neutral-500">
                  {{ t('purchase_invoice.vat_treatment.by_allocations') }}
                </span>
              </dd>
            </div>
            <ul v-if="effectiveDeduction === 'mixed'" class="space-y-1 text-xs text-neutral-600" data-test="vat-treatment-parts">
              <li v-for="(p, i) in vatTreatment?.parts ?? []" :key="i" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
                <span>{{ deductionLabel(p.vat_deduction, p.vat_deduction_percent) }}</span>
                <span class="font-mono whitespace-nowrap">{{ t('purchase_invoice.vat_treatment.part_amounts', { base: formatMoney(p.base_amount, invoice.currency), vat: formatMoney(p.vat_amount, invoice.currency) }) }}</span>
              </li>
            </ul>
          </dl>
          <ul v-if="vatTreatment?.warnings?.length" class="mt-3 space-y-1 p-2 rounded-md bg-warning-50 border border-warning-500/40 text-xs text-warning-700" data-test="vat-treatment-warnings">
            <li v-for="w in vatTreatment.warnings" :key="w">⚠ {{ t(`purchase_invoice.vat_treatment.warning.${w}`, { header: deductionLabel(invoice.vat_deduction || 'full', invoice.vat_deduction_percent) }) }}</li>
          </ul>
        </div>

        <!-- Platba v jiné měně -->
        <div v-if="invoice.payment_currency_id" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.payment_currency.toggle') }}</h3>
          <dl data-density-values class="space-y-2 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.payment_currency.currency') }}</dt><dd class="font-mono">{{ invoice.payment_currency || '—' }}</dd></div>
            <div v-if="invoice.payment_exchange_rate" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.payment_currency.rate') }}</dt><dd class="font-mono">{{ invoice.payment_exchange_rate }}</dd></div>
            <div v-if="invoice.paid_amount_payment_ccy" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('purchase_invoice.payment_currency.paid_payment_ccy') }}</dt><dd class="font-mono">{{ formatMoney(invoice.paid_amount_payment_ccy, invoice.payment_currency || '') }}</dd></div>
            <div v-if="invoice.exchange_diff_base !== null" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right pt-2 border-t border-neutral-100"><dt class="text-neutral-500">{{ t('purchase_invoice.payment_currency.exchange_diff') }}</dt><dd class="font-mono" :class="(invoice.exchange_diff_base ?? 0) < 0 ? 'text-danger-500' : 'text-success-600'">{{ formatMoney(invoice.exchange_diff_base, 'CZK') }}</dd></div>
          </dl>
        </div>
      </div>

      <!-- Schvalování manažerem střediska (F6): kola, stavy a komentáře schvalovatelů. -->
      <PurchaseApprovalPanel v-if="showApprovalPanel" :invoice-id="invoice.id"
        :approval-status="invoice.approval_status ?? 'none'" :refresh-key="approvalRefreshKey"
        :draft="invoice.status === 'draft'" @requires-approval="approvalRequired = $event" @qr-allowed="approvalQrAllowed = $event"
        @review-updated="refreshInvoiceAfterApproval" @display-status="approvalDisplayStatus = $event" @workflow-blocked="approvalWorkflowBlocked = $event" />
      <ProcurementMatchingPanel v-if="managedFlow && approvalFlow.procurementEnabled?.value && auth.canRead('purchase_invoices')" :key="invoice.id" :invoice-id="invoice.id"
        :refresh-key="approvalRefreshKey" :locked="lockedForMe" @saved="refreshAfterProcurementSave" />
      <ProcurementReviewPanel v-if="managedFlow && stockIntegrationVisible" :key="`${invoice.id}:${procurementRefreshKey}`" :invoice-id="invoice.id" />
      <PurchaseIntakeEvidence v-if="managedFlow && auth.canRead('documents.inbox')" :invoice-id="invoice.id" />
      <RecurringPurchaseReview v-if="managedFlow && auth.canWrite('purchase_invoices')" :key="'repeat-' + invoice.id" :invoice-id="invoice.id" />
      <PurchaseApprovalDiscussion v-if="managedFlow && auth.canWrite('purchase_invoices')" :key="invoice.id" :invoice-id="invoice.id" />

      <!-- Zaúčtování — účetní klasifikace je dostupná i před vznikem zápisu,
           samotná kontace se dál načítá na pozadí. -->
      <DocumentPostingPanel v-show="!isPhone || phoneDetailsOpen" ref="postingPanelRef" source="purchase-invoices" :doc-id="invoice.id" always-visible
        :advance="invoice.document_kind === 'advance' && isDoubleEntry"
        :doc-label="invoice.vendor_invoice_number || invoice.varsymbol" @reposted="onReposted">
        <div v-if="auth.canWrite('purchase_invoices') && !auth.isClientRole" class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutlineSm('warning')" @click="reviewOpen = true">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
            {{ t('purchase_invoice.extraction_review.open') }}
          </button>
        </div>
        <!-- Účetní údaje dokladu jako dvousloupcová tabulka: popisek vlevo, hodnota hned
             vedle, ať se nemusí hledat přes celou šířku sekce. -->
        <div class="border border-neutral-200 rounded-md overflow-hidden">
          <table class="w-full text-sm">
            <tbody class="divide-y divide-neutral-100">
              <tr>
                <th scope="row" class="w-2/5 sm:w-64 py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.fields.document_kind') }}</th>
                <td class="py-2 px-3 font-medium text-neutral-700">{{ t('purchase_invoice.document_kind.' + (invoice.document_kind || 'invoice')) }}</td>
              </tr>
              <tr>
                <th scope="row" class="py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.classification.vat_classification') }}</th>
                <td class="py-2 px-3 font-medium text-neutral-700">
                  <template v-if="invoice.vat_classification_code">
                    <span class="font-mono">{{ invoice.vat_classification_code }}</span>
                    <span v-if="vatClassificationLabel" class="ml-2 font-normal text-neutral-500">{{ vatClassificationLabel }}</span>
                  </template>
                  <span v-else class="text-neutral-400">—</span>
                </td>
              </tr>
              <tr>
                <th scope="row" class="py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.classification.tax_deductible') }}</th>
                <td class="py-2 px-3 font-medium" :class="invoice.tax_deductible === false ? 'text-danger-600' : 'text-success-600'">
                  {{ invoice.tax_deductible === false ? t('common.no') : t('common.yes') }}
                </td>
              </tr>
              <tr>
                <th scope="row" class="py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.fields.is_fixed_asset') }}</th>
                <td class="py-2 px-3 font-medium" :class="invoice.is_fixed_asset ? 'text-warning-600' : 'text-neutral-700'">
                  {{ invoice.is_fixed_asset ? t('common.yes') : t('common.no') }}
                </td>
              </tr>
              <tr>
                <th scope="row" class="py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.classification.expense_category') }}</th>
                <td class="py-2 px-3 font-medium text-neutral-700">
                  <template v-if="invoice.expense_category_label">
                    {{ invoice.expense_category_label }}
                    <span class="font-normal text-neutral-400">({{ invoice.expense_category_code }})</span>
                  </template>
                  <span v-else class="text-neutral-400">—</span>
                </td>
              </tr>
              <!-- Podle čeho se účtovalo. Sekce dosud ukazovala jen VÝSLEDEK (druh, účet),
                   takže se nedalo poznat, jestli za ním stojí firemní pravidlo (a dá se
                   opravit), nebo jen dohad z klíčových slov. -->
              <tr>
                <th scope="row" class="py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.classification.expense_rule') }}</th>
                <td class="py-2 px-3 font-medium text-neutral-700">
                  <template v-if="expenseRule">
                    <span v-if="expenseRule.rule_exists">{{ expenseRule.rule_name }}</span>
                    <span v-else class="text-warning-700">
                      {{ t('purchase_invoice.classification.expense_rule_deleted', { id: expenseRule.rule_id }) }}
                    </span>
                    <span v-if="expenseRule.rule_exists && expenseRule.rule_is_active === false"
                      class="ml-1 text-xs text-warning-700">
                      ({{ t('purchase_invoice.classification.expense_rule_inactive') }})
                    </span>
                    <button v-if="canEditExpenseRule" type="button" @click="openExpenseRuleEdit"
                      class="ml-2 cursor-pointer text-primary-600 hover:text-primary-700 hover:underline inline-flex items-center gap-1 text-xs whitespace-nowrap">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                      {{ t('purchase_invoice.classification.expense_rule_edit') }}
                    </button>
                  </template>
                  <span v-else-if="invoice.expense_classification?.source"
                    class="font-normal text-neutral-500">
                    {{ t('purchase_invoice.classification.expense_rule_none') }}
                    <span class="text-neutral-400">
                      ({{ t('purchase_invoice.classification.expense_source_' + invoice.expense_classification.source) }})
                    </span>
                  </span>
                  <span v-else class="font-normal text-neutral-400">{{ t('purchase_invoice.classification.expense_rule_manual') }}</span>
                </td>
              </tr>
              <!-- Zakázka (issue #29) — proklik na ekonomiku akce (výnos/náklad/marže). -->
              <tr>
                <th scope="row" class="py-2 px-3 text-left align-top font-normal text-neutral-500 bg-neutral-50">{{ t('purchase_invoice.classification.project') }}</th>
                <td class="py-2 px-3 font-medium text-neutral-700">
                  <RouterLink v-if="invoice.project_id" :to="`/projects/${invoice.project_id}`" class="text-primary-600 hover:underline">
                    {{ invoice.project_name }}
                  </RouterLink>
                  <span v-else class="text-neutral-400">—</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </DocumentPostingPanel>
      <!-- Dimenze dokladu (Firma → Dimenze) — i u zaúčtovaného dokladu, řádky deníku
           se přerazítkují. Sbalené pod zaúčtováním, stejně jako u vydané faktury. -->
      <DocumentDimensionsPanel v-show="!isPhone || phoneDetailsOpen" :key="`${invoice.id}:${procurementRefreshKey}`" doc-type="purchase-invoices" :doc-id="invoice.id" collapsible :initially-open="missingDimensions(invoice).length > 0" @saved="postingPanelRef?.reload()" />
      <!-- ═══ Položky ═══ -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <h3 class="text-sm font-medium text-neutral-700 px-5 py-3 border-b border-neutral-100">{{ t('purchase_invoice.items.title') }}</h3>
        <!-- Desktop: tabulka -->
        <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide">
            <tr>
              <th class="text-left py-2 px-5 font-medium">{{ t('purchase_invoice.items.description') }}</th>
              <th class="text-right py-2 px-2 font-medium">{{ t('purchase_invoice.items.quantity') }}</th>
              <th class="text-left py-2 px-2 font-medium">{{ t('purchase_invoice.items.unit') }}</th>
              <th class="text-right py-2 px-2 font-medium">{{ t('purchase_invoice.items.unit_price') }}</th>
              <th class="text-right py-2 px-2 font-medium">{{ t('purchase_invoice.items.vat_rate') }}</th>
              <th class="text-right py-2 px-5 font-medium">{{ t('purchase_invoice.items.total_with_vat') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="it in invoice.items" :key="it.id">
              <td v-if="isTextItem(it)" colspan="6" class="py-2 px-5 whitespace-pre-wrap">{{ it.description }}</td>
              <template v-else>
              <td class="py-2 px-5">
                <StockItemLink :item-id="it.stock_item_id">{{ it.description }}</StockItemLink>
                <!-- Daňové zařazení položky: druh nákladu (§DM — z něj se odvozuje
                     dlouhodobý/drobný majetek), klasifikace plnění a časové rozlišení
                     (§DČR), plus karta drobného majetku. Sdílené s mobilní kartou. -->
                <PurchaseItemMeta :item="it" :vat-state="itemVatStates.get(it.id ?? 0)" />
              </td>
              <td class="py-2 px-2 text-right font-mono">{{ isTimeItem(it) && it.duration_minutes != null ? formatDuration(it.duration_minutes) : it.quantity }}</td>
              <td class="py-2 px-2">{{ it.unit }}</td>
              <td class="py-2 px-2 text-right font-mono">{{ formatUnitPrice(displayUnitPriceNet(it), invoice.currency) }}</td>
              <td class="py-2 px-2 text-right">{{ it.vat_rate_snapshot }}%</td>
              <td class="py-2 px-5 text-right font-mono">{{ formatMoney(it.total_with_vat, invoice.currency) }}</td>
              </template>
            </tr>
          </tbody>
        </table>
        </div>

        <!-- Mobil: stack karet (stejný vzor jako vydaná faktura) -->
        <div class="md:hidden divide-y divide-neutral-100">
          <div v-for="it in invoice.items" :key="`m-${it.id}`" class="p-3 space-y-1.5">
            <div class="text-sm text-neutral-900 whitespace-pre-wrap"><StockItemLink :item-id="it.stock_item_id">{{ it.description }}</StockItemLink></div>
            <template v-if="!isTextItem(it)">
            <PurchaseItemMeta :item="it" :vat-state="itemVatStates.get(it.id ?? 0)" />
            <div class="flex items-baseline justify-between text-xs text-neutral-500">
              <span>
                <span class="font-mono text-neutral-700">{{ isTimeItem(it) && it.duration_minutes != null ? formatDuration(it.duration_minutes) : it.quantity }}</span>
                <span class="ml-1">{{ it.unit }}</span>
                <span class="text-neutral-400 mx-1.5">·</span>
                <span class="font-mono">{{ formatUnitPrice(displayUnitPriceNet(it), invoice.currency) }}</span>
                <span class="text-neutral-400 mx-1.5">·</span>
                <span>{{ it.vat_rate_snapshot }}%</span>
              </span>
            </div>
            <div class="flex items-baseline justify-between pt-1 text-sm">
              <span class="text-xs text-neutral-500">{{ t('purchase_invoice.items.total_with_vat') }}</span>
              <span class="font-mono font-semibold">{{ formatMoney(it.total_with_vat, invoice.currency) }}</span>
            </div>
            </template>
          </div>
        </div>
      </div>

      <!-- ═══ Totals + VAT breakdown ═══ -->
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3 flex items-center gap-2">
            {{ t('purchase_invoice.vat_breakdown.title') }}
            <span v-if="invoice.vat_overrides && invoice.vat_overrides.length"
              class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-warning-50 text-warning-700 border border-warning-500/40"
              :title="t('purchase_invoice.vat_recap.overridden_note')">
              {{ t('purchase_invoice.vat_breakdown.per_document') }}
            </span>
          </h3>
          <!-- Desktop: tabulka -->
          <table class="w-full text-sm hidden md:table">
            <thead>
              <tr class="text-xs uppercase tracking-wide text-neutral-500 border-b border-neutral-100">
                <th class="text-left py-1.5 font-medium">{{ t('purchase_invoice.vat_breakdown.rate') }}</th>
                <th class="text-right py-1.5 font-medium">{{ t('purchase_invoice.vat_breakdown.base') }}</th>
                <th class="text-right py-1.5 font-medium">{{ t('purchase_invoice.vat_breakdown.vat') }}</th>
                <th class="text-right py-1.5 font-medium">{{ t('purchase_invoice.vat_breakdown.with_vat') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="b in invoice.vat_breakdown" :key="b.vat_rate" class="border-b border-neutral-50">
                <td class="py-1.5">{{ b.vat_rate }}%</td>
                <td class="py-1.5 text-right font-mono">{{ formatMoney(b.without_vat, invoice.currency) }}</td>
                <td class="py-1.5 text-right font-mono">{{ formatMoney(b.vat, invoice.currency) }}</td>
                <td class="py-1.5 text-right font-mono">{{ formatMoney(b.with_vat, invoice.currency) }}</td>
              </tr>
            </tbody>
          </table>

          <!-- Mobil: karta na sazbu. Čtyři sloupce s částkami se na 390 px nevejdou
               a rozpadaly se na dva řádky bez vazby na záhlaví. -->
          <div class="md:hidden divide-y divide-neutral-100 -mt-1">
            <div v-for="b in invoice.vat_breakdown" :key="`m-${b.vat_rate}`" class="py-2 space-y-1">
              <div class="text-xs font-medium text-neutral-700">{{ t('purchase_invoice.vat_breakdown.rate') }} {{ b.vat_rate }}%</div>
              <div class="flex justify-between text-xs"><span class="text-neutral-500">{{ t('purchase_invoice.vat_breakdown.base') }}</span><span class="font-mono">{{ formatMoney(b.without_vat, invoice.currency) }}</span></div>
              <div class="flex justify-between text-xs"><span class="text-neutral-500">{{ t('purchase_invoice.vat_breakdown.vat') }}</span><span class="font-mono">{{ formatMoney(b.vat, invoice.currency) }}</span></div>
              <div class="flex justify-between text-xs"><span class="text-neutral-500">{{ t('purchase_invoice.vat_breakdown.with_vat') }}</span><span class="font-mono font-semibold">{{ formatMoney(b.with_vat, invoice.currency) }}</span></div>
            </div>
          </div>
          <div v-if="invoice.vat_allocations?.length" class="mt-4 pt-3 border-t border-neutral-200">
            <h4 class="text-xs font-medium text-neutral-600 mb-2">{{ t('purchase_invoice.vat_allocation.enable') }}</h4>
            <div class="space-y-2">
              <div v-for="a in invoice.vat_allocations" :key="a.id"
                class="flex flex-wrap items-center justify-between gap-2 text-xs rounded bg-neutral-50 px-3 py-2">
                <div>
                  <span class="font-medium">{{ a.description }}</span>
                  <span class="text-neutral-500 ml-2">{{ t('purchase_invoice.vat_allocation.usage_' + a.usage_type) }}</span>
                </div>
                <div class="flex flex-wrap items-center gap-3 whitespace-nowrap">
                  <span class="font-mono">{{ formatMoney(a.total_amount, invoice.currency) }}</span>
                  <span>{{ t('purchase_invoice.vat_deduction.' + a.vat_deduction) }}</span>
                  <span class="font-mono">MD {{ a.account_code }}</span>
                </div>
              </div>
            </div>
          </div>
        </div>
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.totals.with_vat') }}</h3>
          <dl data-density-values class="space-y-2 text-sm">
            <div data-density-value class="flex justify-between"><dt class="text-neutral-600">{{ t('purchase_invoice.totals.without_vat') }}</dt><dd class="font-mono">{{ formatMoney(invoice.total_without_vat, invoice.currency) }}</dd></div>
            <div data-density-value class="flex justify-between"><dt class="text-neutral-600">{{ t('purchase_invoice.totals.vat') }}</dt><dd class="font-mono">{{ formatMoney(invoice.total_vat, invoice.currency) }}</dd></div>
            <div data-density-value class="flex justify-between font-semibold border-t border-neutral-100 pt-2"><dt>{{ t('purchase_invoice.totals.with_vat') }}</dt><dd class="font-mono">{{ formatMoney(invoice.total_with_vat, invoice.currency) }}</dd></div>
            <template v-if="invoice.rounding && Math.abs(invoice.rounding) > 0.001">
              <div data-density-value class="flex justify-between text-neutral-500"><dt>{{ t('purchase_invoice.totals.rounding') }}</dt><dd class="font-mono">{{ invoice.rounding > 0 ? '+' : '' }}{{ formatMoney(invoice.rounding, invoice.currency) }}</dd></div>
              <div data-density-value class="flex justify-between font-semibold border-t border-neutral-100 pt-2"><dt>{{ t('purchase_invoice.totals.with_vat_rounded') }}</dt><dd class="font-mono">{{ formatMoney(invoice.total_with_vat + invoice.rounding, invoice.currency) }}</dd></div>
            </template>
            <div v-if="invoice.advance_paid_amount > 0" class="flex justify-between text-neutral-500"><dt>{{ t('purchase_invoice.totals.advance_paid') }}</dt><dd class="font-mono">−{{ formatMoney(invoice.advance_paid_amount, invoice.currency) }}</dd></div>
            <div data-density-value class="flex justify-between font-semibold text-lg border-t border-neutral-200 pt-2"><dt>{{ t('purchase_invoice.totals.to_pay') }}</dt><dd class="font-mono">{{ formatMoney((invoice.amount_to_pay ?? invoice.total_with_vat) + (invoice.rounding || 0), invoice.currency) }}</dd></div>
            <!-- Úhrada dokladu: uhrazeno / zbývá (v měně dokladu) -->
            <template v-if="showPaymentSummary">
              <div data-density-value class="flex justify-between text-neutral-600" data-testid="pi-paid-amount"><dt>{{ t('purchase_invoice.payment_summary.paid') }}</dt><dd class="font-mono">{{ formatMoney(paidAmountDisplay, invoice.currency) }}</dd></div>
              <div class="flex justify-between font-semibold" data-testid="pi-remaining-amount"
                :class="invoice.overpaid ? 'text-purple-700' : hasPaidShortfall ? 'text-warning-700' : (invoice.status !== 'paid' && (invoice.remaining_amount ?? 0) > 0.005 ? 'text-neutral-900' : 'text-neutral-500')">
                <dt>{{ t('purchase_invoice.payment_summary.remaining') }}</dt>
                <dd class="font-mono">{{ formatMoney(invoice.remaining_amount ?? 0, invoice.currency) }}</dd>
              </div>
              <div v-if="hasPaidShortfall" class="rounded-md bg-warning-50 border border-warning-500/30 px-3 py-2 text-xs text-warning-700">
                {{ t('purchase_invoice.payment_summary.shortfall_note') }}
                <button v-if="canSettleRest" type="button" @click="settleRestOpen = true"
                  :class="[btnOutline('warning'), 'mt-2 whitespace-nowrap']">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin" /></svg>
                  {{ t('purchase_invoice.payment_summary.settle_rest') }}
                </button>
              </div>
              <div v-if="invoice.overpaid" class="rounded-md bg-purple-50 border border-purple-500/30 px-3 py-2 text-xs text-purple-700">
                {{ t('purchase_invoice.payment_summary.overpaid_note') }}
              </div>
            </template>
            <!-- CZK přepočet (jen pokud faktura není CZK + má exchange_rate) -->
            <template v-if="invoice.currency !== 'CZK' && invoice.exchange_rate">
              <div class="border-t border-neutral-200 pt-3 mt-3">
                <h4 class="text-xs font-semibold uppercase tracking-wide text-neutral-500 mb-2">{{ t('invoice.czk_recap.title') }}</h4>
                <p class="text-xs text-neutral-500 mb-2">
                  {{ t('invoice.czk_recap.rate_info', {
                    rate: Number(invoice.exchange_rate).toFixed(3),
                    currency: invoice.currency,
                    date: invoice.exchange_rate_date ? formatDate(invoice.exchange_rate_date) : formatDate(invoice.tax_date || invoice.issue_date),
                  }) }}
                </p>
                <div data-density-value class="flex justify-between text-sm"><dt class="text-neutral-600">{{ t('purchase_invoice.totals.without_vat') }}</dt><dd class="font-mono">{{ formatMoney(invoice.total_without_vat * Number(invoice.exchange_rate), 'CZK') }}</dd></div>
                <div data-density-value class="flex justify-between text-sm"><dt class="text-neutral-600">{{ t('purchase_invoice.totals.vat') }}</dt><dd class="font-mono">{{ formatMoney(invoice.total_vat * Number(invoice.exchange_rate), 'CZK') }}</dd></div>
                <div data-density-value class="flex justify-between text-sm font-semibold border-t border-neutral-100 pt-1.5"><dt>{{ t('purchase_invoice.totals.with_vat') }}</dt><dd class="font-mono">{{ formatMoney((invoice.total_with_vat + (invoice.rounding || 0)) * Number(invoice.exchange_rate), 'CZK') }}</dd></div>
              </div>
            </template>
          </dl>
        </div>
      </div>

      <!-- ═══ Správa propojení se zálohou — jen nelinkované stavy (linkované jsou v banneru pod headerem) ═══ -->
      <div v-if="!invoice.settled_by && linkedAdvances.length === 0"
        class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-5">
        <h3 class="text-sm font-medium text-neutral-700 mb-3">
          {{ invoice.document_kind === 'advance'
              ? t('purchase_invoice.advance_link.title')
              : t('purchase_invoice.advance_link.title_settlement') }}
        </h3>

        <!-- Záloha zatím nevyúčtovaná → nabídka spárovat s fakturou (opačný směr) -->
        <div v-if="invoice.document_kind === 'advance'" class="flex items-center justify-between gap-3">
          <p class="text-sm text-neutral-500">{{ t('purchase_invoice.advance_link.not_settled') }}</p>
          <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe && invoice.has_settlement_candidates" type="button" @click="openPairModal('final')"
            class="cursor-pointer text-sm px-3 h-9 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md shrink-0">
            {{ t('purchase_invoice.advance_link.pair_settlement') }}
          </button>
        </div>

        <!-- Vyúčtovací faktura bez propojení → AI návrh / spárovat -->
        <template v-else>
          <div v-if="invoice.advance_link_suggestion" class="p-3 bg-primary-50 border border-primary-500/30 rounded-md flex gap-3 items-start">
            <div class="text-sm flex-1 min-w-0">
              <div class="font-medium text-primary-700">{{ t('purchase_invoice.advance_link.ai_suggestion_title') }}</div>
              <div class="text-neutral-600 mt-1">
                {{ t('purchase_invoice.advance_link.ai_suggestion_body') }}
                <span class="font-mono">{{ invoice.advance_link_suggestion.varsymbol || invoice.advance_link_suggestion.vendor_invoice_number || ('#' + invoice.advance_link_suggestion.id) }}</span>
                <span class="text-neutral-500 font-mono">({{ formatMoney(invoice.advance_link_suggestion.total_with_vat, invoice.advance_link_suggestion.currency) }})</span>
              </div>
            </div>
            <div v-if="auth.canWrite('purchase_invoices') && !lockedForMe" class="flex gap-2 shrink-0">
              <button type="button" @click="linkAdvance(invoice.advance_link_suggestion.id)" :disabled="linkingAdvance"
                class="cursor-pointer text-xs px-2 py-1 bg-primary-600 text-white rounded hover:bg-primary-700 disabled:opacity-50">
                {{ t('purchase_invoice.advance_link.confirm') }}
              </button>
              <button type="button" @click="dismissAdvanceSuggestion" :disabled="linkingAdvance"
                class="cursor-pointer text-xs px-2 py-1 border border-neutral-300 rounded text-neutral-600 hover:bg-neutral-50 disabled:opacity-50">
                {{ t('purchase_invoice.advance_link.dismiss') }}
              </button>
            </div>
          </div>

          <div v-else class="flex items-center justify-between gap-3">
            <p class="text-sm text-neutral-500">{{ t('purchase_invoice.advance_link.none') }}</p>
            <button v-if="auth.canWrite('purchase_invoices') && !lockedForMe && invoice.has_advance_candidates" type="button" @click="openPairModal('advance')"
              class="cursor-pointer text-sm px-3 h-9 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md shrink-0">
              {{ t('purchase_invoice.advance_link.pair') }}
            </button>
          </div>
        </template>
      </div>

      <TaxDocumentAdvanceModal v-if="invoice.document_kind === 'tax_document'" :open="taxDocumentAdvanceOpen"
        :tax-document-id="invoice.id" :currency="invoice.currency" :busy="linkingAdvance"
        @pick="linkTaxDocumentAdvance" @close="taxDocumentAdvanceOpen = false" />

      <!-- Modal výběru zálohy k propojení (sdílený s editorem konečné faktury) -->
      <AdvancePickerModal :open="advanceModalOpen"
        :title="pairMode === 'advance' ? t('purchase_invoice.advance_link.modal_title') : t('purchase_invoice.advance_link.modal_title_settlement')"
        :empty-text="pairMode === 'advance' ? t('purchase_invoice.advance_link.no_candidates') : t('purchase_invoice.advance_link.no_candidates_settlement')"
        :load="loadPairCandidates" :busy="linkingAdvance"
        @pick="pickCandidate" @close="advanceModalOpen = false" />

      <!-- Modal: Zaplatit pomocí QR -->
      <div v-if="qrOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="qrOpen = false">
        <div class="bg-surface rounded-lg shadow-xl max-w-sm w-full max-h-[90vh] overflow-y-auto">
          <div class="px-5 py-3 border-b border-neutral-100 flex items-center justify-between">
            <h3 class="font-medium">{{ t('purchase_invoice.qr.title') }}</h3>
            <button type="button" @click="qrOpen = false" class="cursor-pointer text-neutral-400 hover:text-neutral-600">✕</button>
          </div>
          <div class="p-5 space-y-4">
            <!-- Loading / probíhá lazy extrakce účtu -->
            <div v-if="qrLoading" class="py-10 text-center text-sm text-neutral-500">
              <svg class="animate-spin w-6 h-6 mx-auto mb-2 text-primary-500" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
              {{ t('purchase_invoice.qr.scanning') }}
            </div>

            <!-- Editace účtu (ruční) -->
            <template v-else-if="qrEditing">
              <div class="space-y-3">
                <label class="block">
                  <span class="text-xs text-neutral-500">{{ t('purchase_invoice.qr.account') }}</span>
                  <input v-model="qrForm.account_number" type="text" :placeholder="t('common.format_placeholder.account_number')"
                    class="w-full mt-0.5 px-3 h-9 text-sm border border-neutral-300 rounded-md font-mono" />
                </label>
                <label class="block">
                  <span class="text-xs text-neutral-500">{{ t('purchase_invoice.qr.bank_code') }}</span>
                  <input v-model="qrForm.bank_code" type="text" :placeholder="t('common.format_placeholder.bank_code')"
                    class="w-full mt-0.5 px-3 h-9 text-sm border border-neutral-300 rounded-md font-mono" />
                </label>
                <label class="block">
                  <span class="text-xs text-neutral-500">{{ t('purchase_invoice.qr.iban') }}</span>
                  <input v-model="qrForm.iban" type="text" :placeholder="t('common.format_placeholder.iban')"
                    class="w-full mt-0.5 px-3 h-9 text-sm border border-neutral-300 rounded-md font-mono" />
                </label>
                <label class="block">
                  <span class="text-xs text-neutral-500">{{ t('purchase_invoice.qr.bic') }}</span>
                  <input v-model="qrForm.bic" type="text" :placeholder="t('common.format_placeholder.bic')"
                    class="w-full mt-0.5 px-3 h-9 text-sm border border-neutral-300 rounded-md font-mono" />
                </label>
                <label class="block">
                  <span class="text-xs text-neutral-500">{{ t('purchase_invoice.qr.variable_symbol') }}</span>
                  <input v-model="qrForm.variable_symbol" type="text"
                    class="w-full mt-0.5 px-3 h-9 text-sm border border-neutral-300 rounded-md font-mono" />
                </label>
              </div>
              <div class="flex justify-end gap-2">
                <button type="button" @click="qrEditing = false"
                  class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md">{{ t('common.cancel') }}</button>
                <button type="button" @click="saveQrAccount" :disabled="qrSaving"
                  class="cursor-pointer px-3 h-9 text-sm bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">{{ t('purchase_invoice.qr.save') }}</button>
              </div>
            </template>

            <template v-else-if="qrData?.vat_risk || qrData?.vat_split_ordered">
              <VatQrReview :result="qrData" @confirm="openQr" />
              <button v-if="auth.canWrite('purchase_invoices')" type="button" :class="btnOutline('neutral')" @click="qrEditing = true">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" />
                </svg>
                {{ t('purchase_invoice.qr.edit') }}
              </button>
            </template>

            <!-- QR k dispozici -->
            <template v-else-if="qrData && qrData.qr_data_uri">
              <div class="flex flex-col items-center gap-2">
                <img :src="qrData.qr_data_uri" alt="QR" class="w-48 h-48 rounded bg-white p-2 border border-neutral-200" />
                <div class="text-lg font-semibold">{{ formatMoney(qrData.amount, qrData.currency) }}</div>
                <p class="text-xs text-neutral-500 text-center">{{ t('purchase_invoice.qr.scan_hint') }}</p>
              </div>
              <dl data-density-values class="text-sm space-y-1">
                <div v-if="qrData.account.iban" class="flex justify-between gap-2">
                  <dt class="text-neutral-500">{{ t('purchase_invoice.qr.iban') }}</dt><dd class="font-mono">{{ qrData.account.iban }}</dd>
                </div>
                <div v-else-if="qrData.account.account_number" class="flex justify-between gap-2">
                  <dt class="text-neutral-500">{{ t('purchase_invoice.qr.account') }}</dt><dd class="font-mono">{{ qrData.account.account_number }}/{{ qrData.account.bank_code }}</dd>
                </div>
                <div v-if="qrData.account.variable_symbol" class="flex justify-between gap-2">
                  <dt class="text-neutral-500">{{ t('purchase_invoice.qr.variable_symbol') }}</dt><dd class="font-mono">{{ qrData.account.variable_symbol }}</dd>
                </div>
                <div v-if="qrData.source" class="flex justify-between gap-2">
                  <dt class="text-neutral-500">{{ t('purchase_invoice.qr.source_label') }}</dt><dd>{{ t('purchase_invoice.qr.source.' + qrData.source) }}</dd>
                </div>
              </dl>
              <p v-if="qrData.source === 'qr_image'" class="text-xs text-warning-600">{{ t('purchase_invoice.qr.image_fallback_note') }}</p>
              <button v-if="auth.canWrite('purchase_invoices')" type="button" @click="qrEditing = true"
                class="cursor-pointer w-full px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md">{{ t('purchase_invoice.qr.edit') }}</button>
            </template>

            <!-- Účet chybí -->
            <template v-else>
              <p class="text-sm text-neutral-600">{{ t('purchase_invoice.qr.no_account') }}</p>
              <div v-if="auth.canWrite('purchase_invoices')" class="flex flex-col gap-2">
                <button v-if="qrData && qrData.can_extract" type="button" @click="runExtract"
                  class="cursor-pointer px-3 h-9 text-sm bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md inline-flex items-center justify-center gap-1.5">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"/></svg>
                  {{ t('purchase_invoice.qr.extract') }}
                </button>
                <button type="button" @click="qrEditing = true"
                  class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md">{{ t('purchase_invoice.qr.enter_manually') }}</button>
              </div>
            </template>
          </div>
        </div>
      </div>

      <!-- ═══ Originální PDF od dodavatele (na telefonu výš, pod souhrnem) ═══ -->
      <ReusePdfSection v-if="!isPhone" />

      <!-- ═══ Poznámky (jen pokud existují) ═══ -->
      <div v-if="invoice.note_above_items || invoice.note_below_items" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h3 class="text-sm font-medium text-neutral-700 mb-3">{{ t('purchase_invoice.fields.note_above_items') }} / {{ t('purchase_invoice.fields.note_below_items') }}</h3>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
          <div v-if="invoice.note_above_items">
            <div class="text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.fields.note_above_items') }}</div>
            <p class="whitespace-pre-line">{{ invoice.note_above_items }}</p>
          </div>
          <div v-if="invoice.note_below_items">
            <div class="text-xs text-neutral-500 mb-1">{{ t('purchase_invoice.fields.note_below_items') }}</div>
            <p class="whitespace-pre-line">{{ invoice.note_below_items }}</p>
          </div>
        </div>
      </div>

      <!-- ═══ Activity log (paralel s /invoices) ═══ -->
      <div v-if="activity.length > 0" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <button type="button" @click="activityOpen = !activityOpen"
          class="w-full px-5 py-3 flex items-center justify-between text-left hover:bg-neutral-50 cursor-pointer"
          :class="activityOpen ? 'border-b border-neutral-200' : ''">
          <span class="flex items-center gap-2">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.activity') }}</h3>
            <span class="text-xs text-neutral-400">{{ activity.length }}</span>
          </span>
          <svg class="w-4 h-4 text-neutral-400 transition-transform" :class="activityOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </button>
        <div v-show="activityOpen">
          <!-- Desktop: tabulka -->
          <div class="hidden md:block overflow-x-auto">
            <table class="w-full text-sm">
              <tbody class="divide-y divide-neutral-100">
                <tr v-for="a in activity" :key="a.id" class="hover:bg-neutral-50 align-top">
                  <td class="px-5 py-2 whitespace-nowrap">
                    <span class="text-xs px-2 py-0.5 rounded font-medium" :class="actionBadgeClass(a.action)">{{ actionShortLabel(a.action) }}</span>
                  </td>
                  <td class="px-3 py-2 text-xs text-neutral-500 whitespace-nowrap">{{ a.user_name || '—' }}</td>
                  <td class="px-3 py-2 font-mono text-xs text-neutral-400 whitespace-nowrap">{{ a.created_at.replace('T', ' ').slice(0, 19) }}</td>
                  <td class="px-3 py-2 text-xs text-neutral-600 break-all whitespace-pre-wrap leading-snug">{{ payloadText(a.payload) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <!-- Mobil: karty (payload na plnou šířku, jinak se zmáčkne do úzkého sloupce) -->
          <ul class="md:hidden divide-y divide-neutral-100">
            <li v-for="a in activity" :key="`m-${a.id}`" class="px-4 py-3 space-y-1.5">
              <div class="flex items-center justify-between gap-2">
                <span class="text-xs px-2 py-0.5 rounded font-medium" :class="actionBadgeClass(a.action)">{{ actionShortLabel(a.action) }}</span>
                <span class="font-mono text-xs text-neutral-400 whitespace-nowrap">{{ a.created_at.replace('T', ' ').slice(0, 19) }}</span>
              </div>
              <div class="text-xs text-neutral-500">{{ a.user_name || '—' }}</div>
              <div v-if="a.payload" class="text-xs text-neutral-600 break-all whitespace-pre-wrap leading-snug">{{ payloadText(a.payload) }}</div>
            </li>
          </ul>
        </div>
      </div>

      <!-- Označit jako uhrazené — evidenčně / pokladnou / zápočtem -->
      <PaymentMethodModal v-if="markPaidOpen && invoice" doc-type="purchase_invoice"
        :doc-id="invoice.id" :doc-number="invoice.vendor_invoice_number || `#${invoice.id}`"
        :amount="Number(invoice.remaining_amount ?? invoice.amount_to_pay ?? invoice.total_with_vat ?? 0)"
        :rounded-cash-payment="invoice.currency === 'CZK' && ['invoice', 'receipt'].includes(invoice.document_kind) && Math.abs(invoice.rounding || 0) >= 0.005"
        :currency="invoice.currency" :partner-name="invoice.vendor_snapshot?.company_name"
        :busy="acting" :is-credit-note="invoice.document_kind === 'credit_note'"
        @close="markPaidOpen = false" @done="onAltPayDone"
        @mark-paid="p => transition('paid', p.date)" />

      <!-- Vyrovnání zbytku (nedoplatku) zápočtem proti účtu: 321 MD / zvolený účet D. -->
      <PaymentMethodModal v-if="settleRestOpen && invoice" doc-type="purchase_invoice" settlement-only
        :doc-id="invoice.id" :doc-number="invoice.vendor_invoice_number || `#${invoice.id}`"
        :amount="Number(invoice.remaining_amount ?? 0)" :currency="invoice.currency"
        :partner-name="invoice.vendor_snapshot?.company_name"
        :default-account-code="invoice.currency === 'CZK' ? '648' : '663'"
        :title="t('purchase_invoice.payment_summary.settle_rest_title')"
        :intro="t('purchase_invoice.payment_summary.settle_rest_intro', { amount: formatMoney(invoice.remaining_amount ?? 0, invoice.currency) })"
        :confirm-label="t('purchase_invoice.payment_summary.settle_rest')"
        @close="settleRestOpen = false" @done="onSettleRestDone" />

      <AccrualSourcePanel v-if="invoice && invoice.status !== 'draft' && isDoubleEntry && auth.canRead('accounting.accruals')" class="mt-4 block" source-type="purchase_invoice" :source-id="invoice.id" />
      <LinkedDocumentsPanel v-if="invoice" class="mt-4 block" entity-type="purchase_invoice" :entity-id="invoice.id" />

      <section v-if="invoice && stockIntegrationVisible"
        class="mt-4 overflow-hidden rounded-lg border border-neutral-200 bg-surface shadow-sm">
        <header class="border-b border-neutral-200 px-5 py-3">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">
            {{ t('stock.receipt.history_title') }}
          </h3>
        </header>
        <div v-if="stockLoading" class="px-5 py-4 text-sm text-neutral-500">
          {{ t('common.loading') }}
        </div>
        <div v-else-if="stockError" class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
          <span class="text-sm text-danger-600">{{ stockError }}</span>
          <button type="button" :class="btnOutline('neutral')" class="!h-8 !px-2.5 !text-xs"
            @click="loadStockIntegration()">
            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" />
            </svg>
            {{ t('stock.invoice_card.retry') }}
          </button>
        </div>
        <div v-else-if="stockReceipts.length === 0" class="px-5 py-4 text-sm text-neutral-500">
          {{ t('stock.receipt.history_empty') }}
        </div>
        <div v-else class="divide-y divide-neutral-100">
          <RouterLink v-for="document in stockReceipts" :key="document.id"
            :to="`/stock/documents/${document.id}`"
            class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm hover:bg-neutral-50">
            <span class="min-w-0">
              <span class="font-mono text-xs text-neutral-500">{{ document.doc_number || t('stock.receipt.draft_number', { id: document.id }) }}</span>
              <span class="ml-2 text-neutral-700">{{ document.warehouse_name || document.warehouse_code || '' }}</span>
            </span>
            <span class="shrink-0 rounded px-2 py-0.5 text-xs font-medium"
              :class="document.status === 'posted' ? 'bg-success-50 text-success-600' : document.status === 'reversed' ? 'bg-danger-50 text-danger-500' : 'bg-neutral-100 text-neutral-600'">
              {{ t(`stock.doc_status.${document.status}`) }}
            </span>
          </RouterLink>
        </div>
      </section>

      <StockPurchaseMatchingPanel
        v-if="invoice && stockIntegrationVisible && isDoubleEntry && auth.canRead('accounting') && invoice.status !== 'draft'
          && invoice.status !== 'cancelled' && invoice.approval_status !== 'pending' && invoice.approval_status !== 'rejected'
          && (invoice.document_kind === 'invoice' || invoice.document_kind === 'receipt')"
        :key="invoice.id" :invoice-id="invoice.id"
        :can-write="auth.canWrite('stock') && auth.canWrite('accounting.journal.post')" @changed="loadStockIntegration()" />
      <StockReturnMatchingPanel
        v-if="invoice?.document_kind === 'credit_note' && stockIntegrationVisible && isDoubleEntry && auth.canRead('accounting')
          && !auth.isClientRole && invoice.status !== 'draft' && invoice.status !== 'cancelled'
          && invoice.approval_status !== 'pending' && invoice.approval_status !== 'rejected'"
        :key="invoice.id" :invoice-id="invoice.id" :can-write="auth.canWrite('stock') && auth.canWrite('accounting.journal.post')" />
      <StockReceiptModal v-if="stockReceiptOpen && invoice" :purchase-invoice-id="invoice.id"
        @close="stockReceiptOpen = false" @created="onStockReceiptCreated" />
    </DocumentPreviewSplit>
  </div>
    <PostingPreviewModal
      v-if="invoice"
      :open="postingPreviewOpen"
      source="purchase-invoices"
      :doc-id="invoice.id"
      :doc-label="invoice.vendor_invoice_number || invoice.varsymbol"
      @close="postingPreviewOpen = false"
      @posted="onPosted" />

    <ExpenseRuleTemplateModal v-if="expenseRuleTemplateOpen && invoice"
      :vendor-id="invoice.vendor_id" :vendor-name="invoice.vendor_company_name"
      :description-options="invoice.items.map(it => it.description)"
      :rule-id="editingExpenseRuleId"
      @close="expenseRuleTemplateOpen = false"
      @saved="() => { expenseRuleTemplateOpen = false; load() }" />
    <WorkspaceTeleport>
      <div v-if="isPhone && phonePdfOpen && invoice?.pdf_path" data-test="phone-pdf-modal" role="dialog" aria-modal="true"
        :aria-label="invoice.pdf_original_name || t('purchase_invoice.pdf.title')"
        class="fixed inset-0 z-50 flex flex-col overflow-y-auto bg-surface" @keydown.esc="phonePdfOpen = false">
        <div class="flex items-center gap-2 border-b border-neutral-200 px-3 py-2 pt-[max(0.5rem,env(safe-area-inset-top))]">
          <div class="flex-1 min-w-0 truncate text-sm font-medium">{{ invoice.pdf_original_name || t('purchase_invoice.pdf.title') }}</div>
          <a :href="purchaseInvoicesApi.pdfUrl(invoice.id)" target="_blank" rel="noopener" data-test="phone-pdf-download"
            :class="btnOutline('primary')" class="h-11 whitespace-nowrap"
            @click="downloadPdfToCompanyFolder($event, invoice.id, invoice.vendor_invoice_number)">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
            {{ t('common.download') }}
          </a>
          <button type="button" data-test="phone-pdf-close" :class="btnOutline('neutral')" class="h-11 whitespace-nowrap" @click="phonePdfOpen = false">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
            {{ t('common.close') }}
          </button>
        </div>
        <div v-if="phonePdfIsImage" class="flex-1 min-h-0 overflow-auto bg-neutral-100 p-2">
          <img :src="purchaseInvoicesApi.pdfUrl(invoice.id, true)" :alt="invoice.pdf_original_name || t('purchase_invoice.pdf.title')" class="w-full object-contain" />
        </div>
        <PdfCanvasViewer v-else class="flex-1 min-h-0" :src="purchaseInvoicesApi.pdfUrl(invoice.id, true)" :title="invoice.pdf_original_name" />
      </div>
      <RuleFormModal v-if="postingRuleOpen && invoice"
        :prefill="{ name: invoice.vendor_company_name || invoice.vendor_invoice_number || '', direction: invoice.total_with_vat < 0 ? 'incoming' : 'outgoing', applies_currency: invoice.currency, variable_symbol: invoice.payment_variable_symbol || invoice.varsymbol || null }"
        @close="postingRuleOpen = false" @saved="postingRuleOpen = false" />
      <InvoiceBankMatchModal v-if="bankMatchTarget" doc-type="purchase_invoice" :doc-id="bankMatchTarget.id" :doc-ref="bankMatchTarget.ref"
        :batch-available="bankMatchTarget.batchAvailable"
        @close="bankMatchTarget = null" @done="load" />
      <ConfirmDialog v-if="invoice && openingBalance.confirming.value"
        :title="openingBalance.confirming.value === 'mark' ? t('accounting.opening_balance_document.mark_title') : t('accounting.opening_balance_document.unmark_title')"
        :message="openingBalance.confirming.value === 'mark' ? t('accounting.opening_balance_document.mark_confirm') : t('accounting.opening_balance_document.unmark_confirm')"
        :confirm-label="openingBalance.confirming.value === 'mark' ? t('accounting.opening_balance_document.mark') : t('accounting.opening_balance_document.unmark')"
        :variant="openingBalance.confirming.value === 'mark' ? 'warning' : 'neutral'"
        :busy="openingBalance.busy.value"
        @confirm="openingBalance.confirm(invoice.id)" @cancel="openingBalance.confirming.value = null" />
    </WorkspaceTeleport>

</template>
