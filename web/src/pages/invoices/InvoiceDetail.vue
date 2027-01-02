<script setup lang="ts">
import AiAssistantContextModal from '@/components/ai/AiAssistantContextModal.vue'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { useWindowTitle } from '@/composables/useWindowTitle'
import { eshopApi } from '@/api/eshop'
import ClientQuickLinks from '@/components/clients/ClientQuickLinks.vue'
import PartnerIdentityLine from '@/components/clients/PartnerIdentityLine.vue'
import PartnerFromCardDialog from '@/components/clients/PartnerFromCardDialog.vue'
import InvoiceTextsInline from './InvoiceTextsInline.vue'
import { partnerChangeBlockedText } from '@/components/clients/partnerIdentity'
import LinkedDocumentsPanel from '@/components/documents/LinkedDocumentsPanel.vue'
import AccrualSourcePanel from '@/components/accounting/AccrualSourcePanel.vue'
import DocumentPreviewSplit from '@/components/documents/DocumentPreviewSplit.vue'
import { ref, reactive, computed, onMounted, onBeforeUnmount, watch, defineAsyncComponent } from 'vue'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useDisplayPrefs } from '@/composables/useDisplayPrefs'
import { invoicesApi, type Invoice, type InvoiceCashDocument, type WorkReport, type ApprovalStatus, type InvoiceAttachment, type AdvanceCandidate, type AdvanceDrawdownCandidate, type AdvanceDrawdownSuggestions, type InvoiceAdvanceDrawdown, type InvoicePayment, type PenaltyPreview, type RelatedBankTransaction } from '@/api/invoices'
import {
  ADVANCE_DRAWDOWN_TABS, allRemainingSelection, defaultDrawdownAmount, defaultWholeSelection, uncoveredSupply,
  wholeDrawdownPreview, wholeDrawdownSelectable, type AdvanceDrawdownMode, type AdvanceDrawdownTab,
} from './invoiceAdvanceDrawdown'
import BulkJobTabs from '@/components/accounting/BulkJobTabs.vue'
import { hasPaymentSchedule, isCalendarType } from '@/utils/invoiceCalendar'
import { hasAdvanceLink, zeroInvoice } from './invoiceZero'
import { invoiceVatStatusFromSnapshot } from '@/utils/invoiceVatStatus'
import {
  settingsApi,
  type PdfSignatureDocumentEntityType,
  type PdfSignatureDocumentSelection,
  type PdfSignatureDocumentSelectionSource,
  type SigningProfile,
} from '@/api/settings'
import { adminApi, type InvoiceSmtpLog } from '@/api/admin'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { draftDeletionLockedForClient } from '@/api/locks'
import AcceptPaymentDialog from '@/components/eet/AcceptPaymentDialog.vue'
import QrInPersonPayment from '@/components/eet/QrInPersonPayment.vue'
import EetInvoiceSummary from '@/components/eet/EetInvoiceSummary.vue'
import EetCreditNoteRefundDialog from '@/components/eet/EetCreditNoteRefundDialog.vue'
import { eetApi, type EetCreditNoteRefundInfo, type EetInvoiceSummaryItem } from '@/api/eet'
import { useEetCapabilities } from '@/composables/useEetCapabilities'
import { stockApi, type StockDocument, type StockFifoLine, type StockSalesReport } from '@/api/stock'
import { formatPeriod, formatMoney, formatHourlyRate, formatUnitPrice, formatDate, formatUtcDateTime, formatNumber, formatPercent, statusLabel, invoiceTypeLabel, statusBadgeClass, displayStatus } from '@/composables/useFormat'
import { durationTotal, formatDuration, isPreciseUnitPrice, isTimeItem, itemQuantity, workRowTotal } from '@/utils/timeBilling'
import { invoiceIssuedBy } from '@/pages/invoices/invoiceIssuedBy'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { pdfFileName, savePdfToCompanyFolder } from '@/composables/useCompanyPdfSave'
import { printPdf } from '@/composables/usePrintPdf'
import InsufficientStockDialog from '@/components/stock/InsufficientStockDialog.vue'
import InvoiceStockCard from '@/components/stock/InvoiceStockCard.vue'
import StockItemLink from '@/components/stock/StockItemLink.vue'
import FifoMarginLine from '@/components/stock/FifoMarginLine.vue'
import FifoMarginSummary from '@/components/stock/FifoMarginSummary.vue'
import { insufficientStockItems, type InsufficientStockItem } from '@/components/stock/insufficientStock'
import { useHotkey } from '@/composables/useHotkey'
import { useToast } from '@/composables/useToast'
import { useAccountingPeriodToast } from '@/composables/useAccountingPeriodToast'
import { useNumberingTemplateToast } from '@/composables/useNumberingTemplateToast'
import BillingRecap from '@/components/work-reports/BillingRecap.vue'
import WorkReportModal from '@/components/modals/WorkReportModal.vue'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { documentActionGroups, prioritizeAfterPayment } from '@/components/ui/actionGroups'
import { useCompanyMessageContextActions } from '@/composables/useCompanyMessageContextActions'
import { offsetRoute } from '@/components/accounting/offsetLink'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import TagInput from '@/components/documents/TagInput.vue'
import LockedBadge from '@/components/ui/LockedBadge.vue'
import PostingBadge from '@/components/ui/PostingBadge.vue'
import DocumentPostingPanel from '@/components/accounting/DocumentPostingPanel.vue'
import LockedPeriodAckModal from '@/components/accounting/LockedPeriodAckModal.vue'
import { useLockedPeriodAck } from '@/composables/useLockedPeriodAck'
import DocumentDimensionsPanel from '@/components/dimensions/DocumentDimensionsPanel.vue'
import { accountingApi } from '@/api/accounting'
import { cashApi } from '@/api/cash'
import { vatClassificationsApi, type VatClassification } from '@/api/vatClassifications'
import { codebooksApi, type Unit } from '@/api/codebooks'
import { useUnitLabels } from '@/composables/useUnitLabels'
import { useSidePreview } from '@/composables/useSidePreview'
import { appIsoDate, overdueDays } from '@/utils/date'
import DateInput from '@/components/ui/DateInput.vue'
import Modal from '@/components/ui/Modal.vue'
import DialogActions from '@/components/ui/DialogActions.vue'
import ItemAccrualFields from '@/components/invoice/ItemAccrualFields.vue'
import CreditNoteOffsetNotice from '@/components/invoices/CreditNoteOffsetNotice.vue'
import InvoiceOtherItemLink from '@/components/invoices/InvoiceOtherItemLink.vue'
import WorkspaceTeleport from '@/components/workspace/WorkspaceTeleport.vue'
import ListNavArrows from '@/components/ui/ListNavArrows.vue'
import { useIsPhone } from '@/composables/useIsPhone'
import { useListNavigation } from '@/composables/useListNavigation'
import { useOpeningBalanceDocument } from '@/composables/useOpeningBalanceDocument'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import PaymentTaxRateDialog from '@/components/invoices/PaymentTaxRateDialog.vue'
import { codeLabel } from '@/utils/codeLabel'
import { invoicePaymentMethodLabel } from '@/utils/invoicePaymentMethod'

const PaymentMethodModal = defineAsyncComponent(() => import('@/components/invoices/PaymentMethodModal.vue'))
const RefundPaymentDialog = defineAsyncComponent(() => import('@/components/invoices/RefundPaymentDialog.vue'))
const RuleFormModal = defineAsyncComponent(() => import('@/components/bank/RuleFormModal.vue'))
const InvoiceBankMatchModal = defineAsyncComponent(() => import('@/components/bank/InvoiceBankMatchModal.vue'))

const { t, locale } = useI18n()
const displayPrefs = useDisplayPrefs()
const toast = useToast()
// Chybějící účetní období = nejčastější důvod, proč „Zaúčtovat" neprojde (import
// historie). Toast k němu nese proklik na Uzávěrku, ne jen konstatování.
const postingErrorToast = useAccountingPeriodToast()
const issueErrorToast = useNumberingTemplateToast()

// Telefon: souhrn částky nahoře a sbalené karty nastavení dokladu.
const isPhone = useIsPhone()
const phoneDetailsOpen = ref(false)

const auth = useAuthStore()
const isAdmin = computed(() => auth.isCompanyAdminRole)

const supplierStore = useSupplierStore()
const supplierIsVatPayer = computed(() => supplierStore.currentSupplier?.is_vat_payer ?? true)
// Podvojné účetnictví → deník existuje (badge „Zaúčtováno" + proklik do deníku). V daňové
// evidenci se doklady „neúčtují", proto se účetní badge ani proklik nezobrazují.
const isDoubleEntry = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.accounting_mode === 'double_entry')
const stockEnabled = computed(() => auth.hasCommercialFeatures && supplierStore.currentSupplier?.stock_enabled === true)

function formatRate(rate: number): string {
  const tag = locale.value === 'cs' ? 'cs-CZ' : 'en-US'
  return rate.toLocaleString(tag, { minimumFractionDigits: 3, maximumFractionDigits: 4 })
}

const route = useRoute()
const router = useRouter()
const listNav = useListNavigation({
  kind: 'invoices',
  currentId: () => Number(route.params.id) || 0,
  detailRoute: id => ({ name: 'invoice-detail', params: { id } }),
  fetchPage: async (params, page) => {
    const result = await invoicesApi.listGrouped({ ...(params as Parameters<typeof invoicesApi.listGrouped>[0]), page })
    return { ids: result.data.flatMap(g => g.invoices.map(inv => inv.id)), pages: result.meta.pages ?? 1 }
  },
  scope: () => supplierStore.currentSupplierId,
})

const invoice = ref<Invoice | null>(null)
const messageActions = useCompanyMessageContextActions('sales_invoice', () => invoice.value?.id,
  { group: () => t('common.action_groups.communication') })
// Plátcovství firmy k datu dokladu: vystavený doklad nese údaj ze supplier_snapshot,
// koncept (ještě bez snapshotu) dnešní stav firmy.
const documentSupplierIsVatPayer = computed(() => (invoice.value?.status !== 'draft'
  ? invoiceVatStatusFromSnapshot(invoice.value?.supplier_snapshot)?.is_vat_payer
  : undefined) ?? supplierIsVatPayer.value)
const showsSimplifiedTaxFlag = computed(() => invoice.value?.invoice_type !== 'invoice'
  || (invoiceVatStatusFromSnapshot(invoice.value.supplier_snapshot)?.is_vat_payer ?? supplierIsVatPayer.value))
const fetchedTaxDocumentLinks = ref<Pick<Invoice, 'id' | 'parent_invoice_id' | 'advance_tax_documents' | 'can_unlink_tax_document_advance'> | null>(null)
watch(invoice, inv => {
  if (inv?.advance_tax_documents !== undefined || inv?.can_unlink_tax_document_advance !== undefined) {
    fetchedTaxDocumentLinks.value = {
      id: inv.id, parent_invoice_id: inv.parent_invoice_id, advance_tax_documents: inv.advance_tax_documents,
      can_unlink_tax_document_advance: inv.can_unlink_tax_document_advance,
    }
  } else if (inv?.id !== fetchedTaxDocumentLinks.value?.id) {
    fetchedTaxDocumentLinks.value = null
  }
})

// Cenová hladina dokladu (např. urgentní objednávka): jméno z číselníku, bez práva
// k číselníku nebo u smazané hladiny aspoň id.
const priceLevelName = ref<string | null>(null)
watch(() => invoice.value?.price_level_id ?? null, async (id) => {
  priceLevelName.value = null
  if (id == null || !stockEnabled.value) return
  try {
    priceLevelName.value = (await eshopApi.listPriceLevels()).find(l => l.id === id)?.name ?? `#${id}`
  } catch { priceLevelName.value = `#${id}` }
}, { immediate: true })
const postingPanelRef = ref<InstanceType<typeof DocumentPostingPanel> | null>(null)
// Zámek dokladu (F6) — čte se VÝHRADNĚ z BE pole `locked`, FE ze status/booked_at
// nic neodvozuje. Blokuje mutace jen roli client; staff UI zůstává (autorita je BE).
const lockedForMe = computed(() => !!invoice.value?.locked?.is_locked && auth.isClientRole)
// Údaje odběratele na vystaveném dokladu (snapshot, jde do Knihy DPH a KH) proti aktuální kartě.
const partnerFromCardOpen = ref(false)
const canTakeClientFromCard = computed(() => !!invoice.value && !!invoice.value.client_id && !auth.isClientRole
  && auth.canWrite('invoices') && !lockedForMe.value && invoice.value.status !== 'draft')
const clientFromCardBlocked = computed(() => partnerChangeBlockedText(t, invoice.value?.client_dic_check?.blocked))
const clientCard = computed(() => {
  const inv = invoice.value
  if (!inv) return null
  const vat = inv.client_current_is_vat_payer
  return { id: Number(inv.client_id), ic: inv.client_ic ?? null, dic: inv.client_dic ?? null, is_vat_payer: vat == null ? null : Boolean(Number(vat)) }
})
const bankMatchTarget = ref<{ id: number; ref: string | null; batchAvailable: boolean } | null>(null)
const canMatchBankPayment = computed(() => !!invoice.value && !lockedForMe.value
  && !auth.isClientRole && auth.canRead('bank') && auth.canWrite('bank.match')
  && (Number(invoice.value.amount_to_pay) > 0 || (Number(invoice.value.amount_to_pay) < 0
    && ['invoice', 'credit_note'].includes(invoice.value.invoice_type)
    && (invoice.value.invoice_type === 'credit_note' || !invoice.value.parent_invoice_id)))
  && ['issued', 'sent', 'reminded', 'paid'].includes(invoice.value.status)
  && ['invoice', 'proforma', 'credit_note'].includes(invoice.value.invoice_type))
function openBankMatch() {
  const doc = invoice.value
  if (doc && canMatchBankPayment.value) {
    bankMatchTarget.value = {
      id: doc.id, ref: doc.varsymbol,
      batchAvailable: doc.status !== 'paid' && doc.amount_to_pay - (doc.paid_total ?? 0) > 0.005,
    }
  }
}
watch(() => [route.params.id, supplierStore.currentSupplierId], () => { bankMatchTarget.value = null })
const wrModalOpen = ref(false)
const loading = ref(true)
const error = ref('')
const busy = ref<string | null>(null)

// ───── EET: přijetí platby s posouzením evidence ─────
const eet = useEetCapabilities()
const eetAcceptOpen = ref(false)
const eetQrOpen = ref(false)
const eetRefresh = ref(0)
/** ID plateb faktury, ke kterým existuje EET tržba (úhradu s tržbou nelze smazat). */
const eetPaymentIds = ref<Set<number>>(new Set())
function onEetSummaryLoaded(items: EetInvoiceSummaryItem[]) {
  const ids = new Set<number>()
  for (const it of items) {
    if (!it.eet_record && !it.eet) continue
    for (const a of it.allocations ?? []) if (a.invoice_payment_id != null) ids.add(a.invoice_payment_id)
  }
  eetPaymentIds.value = ids
}
/** Volba z editoru (?eet=accept|qr): dialog se otevře, jakmile je faktura vystavená. */
const pendingEet = ref<'accept' | 'qr' | null>(null)
/** Výčet chybějících zásob z neúspěšného vystavení (okno místo toastu). */
const insufficientStock = ref<InsufficientStockItem[] | null>(null)
let loadGeneration = 0

// V režimu „ceny s DPH" nese unit_price_without_vat brutto (kvůli haléřově přesnému
// výpočtu DPH koeficientem). Pro zobrazení proto ukazujeme skutečné NETTO dopočtené
// z uloženého řádkového základu (total_without_vat / množství). V běžném režimu je
// unit_price_without_vat už netto → vracíme ho beze změny.
function displayUnitPriceNet(item: { quantity: number; unit_price_without_vat: number; total_without_vat?: number; unit?: string; duration_minutes?: number | null; stock_item_id?: number | null }): number {
  if (invoice.value?.prices_include_vat && Number(item.quantity)) {
    if (isPreciseUnitPrice(item)) {
      return Math.round(((item.total_without_vat ?? 0) / itemQuantity(item)) * 1e6) / 1e6
    }
    return Math.round(((item.total_without_vat ?? 0) / Number(item.quantity)) * 100) / 100
  }
  return item.unit_price_without_vat
}

// Cancel modal state
const cancelOpen = ref(false)
const cancelMode = ref<'internal' | 'credit_note' | 'delete'>('credit_note')
const cancelReason = ref('')

// Send modal state
const sendOpen = ref(false)
const sendTo = ref('')
const sendNote = ref('')
// #86 — vyřešení příjemci z backendu (provenance chips + editovatelné cc/bcc)
const sendCcText = ref('')
const sendBccText = ref('')
const sendCcBccVisible = ref(false)
const sendResolved = ref<Array<{ email: string; recipient: 'to' | 'cc' | 'bcc'; source: 'contact' | 'project' | 'main_email'; usage: string | null; label: string | null }>>([])

// Reminder modal state
const reminderOpen = ref(false)

// Approval modals
const approvalStatusOpen = ref(false)
const approvalStatusDraft = ref<ApprovalStatus>('none')
const approvalRejectReason = ref('')

// Web faktura (trvalý veřejný odkaz) — modal
const publicLinkOpen = ref(false)
const publicLinkUrl = ref('')
const publicLinkViewedAt = ref<string | null>(null)
const publicLinkPublishedAt = ref<string | null>(null)
const publicLinkBusy = ref(false)

const activity = ref<Array<{ id: number; user_name: string | null; action: string; payload: any; created_at: string }>>([])
const activityOpen = ref(false)
const signingOpen = ref(false)
const pdfHistory = ref<Array<{ id: number; filename: string; size_bytes: number; sha256: string; was_sent: boolean; sent_to: string[] | null; reason: string; archived_at: string }>>([])
const pdfHistoryOpen = ref(false)
// Náhled zdrojového PDF z importu — stejný lepkavý přepínač jako u přijatých dokladů,
// jen ve vlastním page_key, aby si prodej a nákup nešahaly do stavu.
const importedPdfPreview = useSidePreview('invoices')
const importedPdfPreviewOpen = importedPdfPreview.open
// Otisk cesty (obsahuje hash obsahu) v URL: po nahrazení originálu se náhled načte znovu.
const importedPdfInlineUrl = computed(
  () => (invoice.value
    ? `${invoicesApi.importedPdfUrl(invoice.value.id, true)}&v=${encodeURIComponent(invoice.value.imported_pdf_path ?? '')}#view=FitH`
    : ''),
)

// SMTP analýza (box jen pro admina, když je log analýza zapnutá; lazy-load na rozbalení)
const smtpEnabled = ref(false)
const smtpOpen = ref(false)
const smtpData = ref<InvoiceSmtpLog | null>(null)
const smtpLoading = ref(false)
function toggleSmtp() {
  smtpOpen.value = !smtpOpen.value
  if (smtpOpen.value && smtpData.value === null && invoice.value && !smtpLoading.value) {
    smtpLoading.value = true
    adminApi.invoiceSmtpLog(invoice.value.id)
      .then(d => { smtpData.value = d })
      .catch(() => { smtpData.value = { enabled: true, sent: false, connector: null, sends: [], recipients: [], events: [] } })
      .finally(() => { smtpLoading.value = false })
  }
}
const smtpStatusBadge: Record<string, string> = {
  delivered: 'bg-success-50 text-success-700',
  queued: 'bg-primary-100 text-primary-700',
  deferred: 'bg-warning-50 text-warning-600',
  rejected: 'bg-danger-100 text-danger-700',
  error: 'bg-danger-50 text-danger-600',
  info: 'bg-neutral-100 text-neutral-600',
}
function smtpBadge(s: string | null): string { return s ? (smtpStatusBadge[s] ?? 'bg-neutral-100 text-neutral-600') : 'bg-neutral-100 text-neutral-600' }
const attachments = ref<InvoiceAttachment[]>([])
// Příloha e-mailu je u drtivé většiny faktur výjimka, takže panel stojí sbalený
// (stejně jako Historie PDF a Aktivita vedle) a sám se otevře, až něco nese.
const attachmentsOpen = ref(false)
const attachmentsBusy = ref(false)
const attachmentsDragOver = ref(false)
const attachmentInput = ref<HTMLInputElement | null>(null)
const workReport = ref<WorkReport | null>(null)
const signatureSelections = ref<Partial<Record<PdfSignatureDocumentEntityType, PdfSignatureDocumentSelection>>>({})
const signingProfiles = ref<SigningProfile[]>([])
const signatureSelectionLoading = ref(false)
const signatureSelectionSaving = ref<PdfSignatureDocumentEntityType | null>(null)
const wrHasDates = computed(() => !!workReport.value?.items.some(i => !!i.work_date))
/** Viditelné sloupce výkazu; bez uložených voleb vše jako dřív. */
const wrShow = computed(() => {
  const options = workReport.value?.effective_display_options
  return { hours: options?.hours !== false, rate: !workReport.value?.billing_snapshot && options?.rate !== false, amount: !workReport.value?.billing_snapshot && options?.amount !== false }
})
const hasPdfSigningProfiles = computed(() => signingProfiles.value.some(
  profile => profile.is_active && profile.allowed_usages.includes('pdf'),
))
// Kartu „Elektronický podpis dokumentu" ukážeme jen když je podepisování pro
// tohoto dodavatele skutečně nastavené (existuje aktivní profil s PDF využitím).
// Jinak by ji u každé faktury viděl i uživatel, který nikdy nepodepisuje (balast).
const canManageSignatureSelection = computed(() => auth.canWrite('invoices') && hasPdfSigningProfiles.value)
const adminSigningProfiles = computed(() => signingProfiles.value.filter(
  profile => profile.owner_user_id === null && profile.is_active && profile.allowed_usages.includes('pdf'),
))
// Pravdivá indikace pro badge „Podepsáno": backend říká, zda se TENTO doklad
// reálně podepíše (zapnutý výstup + resolvovatelný profil s certifikátem),
// ne jen že existuje nějaký profil.
const invoiceWillBeSigned = computed(() => signatureSelection('invoice')?.effective_will_sign === true)
const signatureSelectionRows = computed(() => {
  const rows: Array<{ entityType: PdfSignatureDocumentEntityType; label: string }> = [
    { entityType: 'invoice', label: t('invoice.signing.output_invoice') as string },
  ]
  if (workReport.value) rows.push({ entityType: 'work_report', label: t('invoice.signing.output_work_report') as string })
  return rows
})

// ─── Interní štítky ───────────────────────────────────────────────────────
// Mění se i u vystavené a zaúčtované faktury samostatnou akcí (bez vynucené úpravy):
// nejsou účetním údajem a zákazník je nevidí.
const tagsEditing = ref(false)
const tagsSaving = ref(false)
const tagsDraft = ref<string[]>([])
const tagsEnabled = computed(() => !auth.isClientRole && supplierStore.currentSupplier?.tags_enabled === true)
const canEditTags = computed(() => !!invoice.value && tagsEnabled.value && auth.canWrite('invoices'))

function startTagsEdit() {
  tagsDraft.value = (invoice.value?.tags ?? []).map(tag => tag.name)
  tagsEditing.value = true
}

async function saveTags() {
  if (!invoice.value) return
  tagsSaving.value = true
  try {
    const saved = await invoicesApi.setTags(invoice.value.id, tagsDraft.value)
    invoice.value = { ...invoice.value, tags: saved.tags ?? [] }
    tagsEditing.value = false
    toast.success(t('entity_tags.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    tagsSaving.value = false
  }
}

// ─── Popis faktury (#522) a interní poznámka (#389) ──────────────────────
// Interní texty, mění se i u vystavené a zaúčtované faktury samostatnou akcí.
// Interní poznámku detail ukáže jen se zapnutou volbou firmy.
const textsEditing = ref(false)
const canEditTexts = computed(() => !!invoice.value && auth.canWrite('invoices'))
const internalNoteEnabled = computed(() => supplierStore.currentSupplier?.invoice_internal_note_enabled === true)
function onTextsSaved(saved: Invoice) {
  if (!invoice.value) return
  invoice.value = { ...invoice.value, invoice_description: saved.invoice_description ?? null, internal_note: saved.internal_note ?? null }
}

// ─── Časové rozlišení výnosu (384) ───────────────────────────────────────
// Období u řádků jde nastavit i u vystavené a zaúčtované faktury: zápis faktury se
// nemění, období čte až uzávěrka. Vzhled drží editor (odkaz → pole u položek).
const accrualEditing = ref(false)
const accrualSaving = ref(false)
const accrualDraft = reactive<Record<number, { from: string | null; to: string | null }>>({})
const canEditAccrual = computed(() => !!invoice.value
  && auth.canWrite('invoices')
  && invoice.value.status !== 'cancelled'
  && invoice.value.invoice_type !== 'cancellation'
  && invoice.value.invoice_type !== 'proforma')

function startAccrualEdit() {
  for (const key of Object.keys(accrualDraft)) delete accrualDraft[Number(key)]
  for (const item of invoice.value?.items ?? []) {
    // Slevový ani textový řádek vlastní výnos k rozlišení nemá.
    if (item.id == null || item.item_kind === 'discount' || item.item_kind === 'text') continue
    accrualDraft[item.id] = { from: item.accrual_from ?? null, to: item.accrual_to ?? null }
  }
  accrualEditing.value = true
}

async function saveAccrual() {
  if (!invoice.value) return
  accrualSaving.value = true
  try {
    await invoicesApi.setAccrual(invoice.value.id, Object.entries(accrualDraft).map(([id, period]) => ({
      id: Number(id),
      accrual_from: period.from || null,
      accrual_to: period.to || null,
    })))
    const reloaded = await invoicesApi.get(invoice.value.id)
    invoice.value = reloaded
    accrualEditing.value = false
    toast.success(t('accrual_period.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    accrualSaving.value = false
  }
}

async function load() {
  const generation = ++loadGeneration
  const invoiceId = Number(route.params.id)
  loading.value = true
  error.value = ''
  invoice.value = null
  activity.value = []
  workReport.value = null
  pdfHistory.value = []
  attachments.value = []
  payments.value = []
  bankTransactions.value = []
  paymentsLoaded.value = false
  stockDocuments.value = []
  sourceReceipts.value = []
  stockDocumentsError.value = ''
  stockDocumentsLoading.value = stockIntegrationVisible.value
  openingBalance.reset()
  const current = () => generation === loadGeneration
  // Dotazy, které potřebují jen id z URL, startují spolu s načtením dokladu; výsledek
  // se ale použije až po úspěšném načtení dokladu, stejně jako dřív.
  const invoiceRequest = invoicesApi.get(invoiceId)
  const invoiceReady = invoiceRequest.then(() => current(), () => false)
  const afterInvoice = <T>(request: Promise<T>, apply: (value: T) => void, fail?: () => void) => {
    Promise.all([invoiceReady, request]).then(
      ([ok, value]) => { if (ok && current()) apply(value) },
      async () => { if (await invoiceReady && current()) fail?.() },
    )
  }
  const signatureProfilesRequest = auth.canWrite('invoices') ? loadSignatureProfiles() : null
  afterInvoice(invoicesApi.activity(invoiceId), a => { activity.value = a })
  afterInvoice(invoicesApi.getWorkReport(invoiceId), async wr => {
    workReport.value = wr
    await signatureProfilesRequest
    if (current() && wr && canManageSignatureSelection.value) loadSignatureSelection('work_report')
  })
  afterInvoice(invoicesApi.listPdfs(invoiceId), items => { pdfHistory.value = items })
  // SMTP analýza — jen pro admina; levný probe, zda je log analýza zapnutá.
  if (auth.isSuperadmin) {
    afterInvoice(adminApi.smtpLogStatus(), st => { smtpEnabled.value = st.enabled }, () => { smtpEnabled.value = false })
  }
  afterInvoice(invoicesApi.listAttachments(invoiceId), items => {
    attachments.value = items
    if (items.length > 0) attachmentsOpen.value = true
  })
  if (stockIntegrationVisible.value) void loadStockDocuments(invoiceId, generation, invoiceReady)
  try {
    const loadedInvoice = await invoiceRequest
    if (!current()) return
    invoice.value = loadedInvoice
    void openingBalance.load(invoiceId)
  } catch (e) {
    if (!current()) return
    error.value = apiErrorMessage(e)
    stockDocumentsLoading.value = false
    return
  } finally {
    if (current()) loading.value = false
  }
  loadPayments(invoiceId, generation)
  if (signatureProfilesRequest) {
    await signatureProfilesRequest
    if (!current()) return
    if (hasPdfSigningProfiles.value) loadSignatureSelection('invoice')
  }
}

// ───── Sklad (Epic SKLAD) — karta „Sklad" ──────────────────────────────
const stockDocuments = ref<StockDocument[]>([])
const stockDocumentsLoading = ref(false)
const stockDocumentsError = ref('')
/** Příjemky, ze kterých faktura vznikla. Karta Sklad je ukazuje s výdejkami. */
const sourceReceipts = ref<StockDocument[]>([])
const stockCardDocuments = computed(() => [...stockDocuments.value, ...sourceReceipts.value])
const stockIntegrationVisible = computed(() => stockEnabled.value && auth.canRead('stock'))
const stockFifoInvoiceId = computed(() => {
  const supplier = supplierStore.currentSupplier
  const doc = invoice.value
  if (!stockIntegrationVisible.value || auth.isClientRole || !auth.canRead('invoices') || !auth.canRead('accounting')
    || !supplier || (!supplier.stock_fifo_from && !supplier.stock_fifo_accounting_from)
    || !doc || !['invoice', 'credit_note'].includes(doc.invoice_type)
    || doc.status === 'draft' || doc.status === 'cancelled'
    || !doc.items?.some(item => item.stock_item_id != null)) return null
  return doc.id
})
const fifoReport = ref<StockSalesReport | null>(null)
const fifoError = ref(false)
const fifoLines = computed(() => {
  const lines = new Map<number, StockFifoLine>()
  for (const row of fifoReport.value?.items ?? []) {
    if (row.fifo) lines.set(row.invoice_item_id, row.fifo)
  }
  return lines
})
let fifoGeneration = 0

async function loadFifoMargin(invoiceId: number) {
  const generation = ++fifoGeneration
  const invoiceGeneration = loadGeneration
  const supplierId = supplierStore.currentSupplierId
  const current = () => generation === fifoGeneration && invoiceGeneration === loadGeneration
    && invoiceId === stockFifoInvoiceId.value && supplierId === supplierStore.currentSupplierId
  fifoError.value = false
  try {
    const request = { invoice_id: invoiceId, include_fifo: true, per_page: 500 }
    const first = await stockApi.reportSales(request)
    if (!current()) return
    if (!first.fifo_available) { fifoReport.value = null; return }
    const items = [...first.items]
    for (let page = 2; page <= first.pagination.pages; page++) {
      const next = await stockApi.reportSales({ ...request, page })
      if (!current()) return
      items.push(...next.items)
    }
    fifoReport.value = { ...first, items }
  } catch {
    if (current()) {
      fifoReport.value = null
      fifoError.value = true
    }
  }
}

watch([stockFifoInvoiceId, () => supplierStore.currentSupplierId], ([id]) => {
  ++fifoGeneration
  fifoReport.value = null
  fifoError.value = false
  if (id !== null) void loadFifoMargin(id)
})

async function loadStockDocuments(invoiceId = Number(route.params.id), generation = loadGeneration, invoiceReady: Promise<boolean> = Promise.resolve(true)) {
  stockDocumentsLoading.value = true
  stockDocumentsError.value = ''
  try {
    const request = Promise.allSettled([stockApi.documentsForInvoice(invoiceId), stockApi.sourceReceipts(invoiceId)])
    if (!await invoiceReady || generation !== loadGeneration) return
    const [docs, receipts] = await request
    if (generation !== loadGeneration) return
    // Výpadek jednoho seznamu nesmí schovat ten druhý.
    stockDocuments.value = docs.status === 'fulfilled' ? docs.value : []
    sourceReceipts.value = receipts.status === 'fulfilled' ? receipts.value : []
    stockDocumentsError.value = [
      docs.status === 'rejected' ? t('stock.invoice_card.issues_failed', { error: apiErrorMessage(docs.reason) }) : '',
      receipts.status === 'rejected' ? t('stock.invoice_card.receipts_failed', { error: apiErrorMessage(receipts.reason) }) : '',
    ].filter(Boolean).join(' ')
  } catch (e) {
    if (generation !== loadGeneration) return
    stockDocuments.value = []
    sourceReceipts.value = []
    stockDocumentsError.value = apiErrorMessage(e)
  } finally {
    if (generation === loadGeneration) stockDocumentsLoading.value = false
  }
}

// ───── Evidence plateb / částečné úhrady (#89) ─────────────────────────
const payments = ref<InvoicePayment[]>([])
const bankTransactions = ref<RelatedBankTransaction[]>([])
const paymentsLoaded = ref(false)

function paymentsRelevant(): boolean {
  const inv = invoice.value
  return !!inv
    && ['invoice', 'proforma'].includes(inv.invoice_type)
    && inv.status !== 'draft' && inv.status !== 'cancelled'
}

function loadPayments(invoiceId = invoice.value?.id ?? 0, generation = loadGeneration) {
  paymentsLoaded.value = false
  if (!invoiceId || !invoice.value || (!paymentsRelevant() && invoice.value.status !== 'draft')) {
    payments.value = []
    bankTransactions.value = []
    return
  }
  invoicesApi.listPayments(invoiceId)
    .then(r => {
      if (generation !== loadGeneration) return
      if (!Array.isArray(r.payments) || !Array.isArray(r.bank_transactions)) return
      payments.value = r.payments
      bankTransactions.value = r.bank_transactions ?? []
      paymentsLoaded.value = true
    })
    .catch(() => {
      if (generation !== loadGeneration) return
      payments.value = []
      bankTransactions.value = []
    })
}

function bankSourceLabel(source: RelatedBankTransaction['statement_source']): string {
  return codeLabel(t, 'invoice.payments.bank_sources', source)
}

const unrecordedBankTransactions = computed(() => {
  const recorded = new Set(payments.value.map(p => p.bank_transaction_id).filter((id): id is number => id !== null))
  return bankTransactions.value.filter(tx => !recorded.has(tx.id))
})

// Doklad z importu souborů: výchozí datum úhrady je pozdější z vystavení a splatnosti (nejvýš
// dnes), ne dnešek, jinak by historický doklad dostal úhradu, v daňové evidenci i příjem,
// v letošním roce. Stejné pravidlo má server (InvoicePaidDateDefault).
const markPaidDefaultDate = computed<string | undefined>(() => {
  const inv = invoice.value
  if (!inv?.import_batch_id) return undefined
  const latest = [inv.issue_date, inv.due_date].filter((d): d is string => !!d).map(d => d.slice(0, 10)).sort().pop()
  const today = appIsoDate()
  return latest && latest < today ? latest : today
})

const remainingToPay = computed(() => {
  if (!invoice.value) return 0
  return Math.round(((invoice.value.amount_to_pay ?? 0) - (invoice.value.paid_total ?? 0)) * 100) / 100
})

// Souhrn na telefonu: stejná částka, jakou končí sumace dokladu (zbývá / k úhradě / celkem).
const phoneSummaryLabel = computed(() => {
  const inv = invoice.value
  if (!inv) return ''
  if ((inv.paid_total ?? 0) > 0) return t('invoice.payments.remaining')
  if (inv.advance_paid_amount > 0) return t('invoice.amount_to_pay')
  return t('invoice.totals.total')
})
const phoneSummaryAmount = computed(() => {
  const inv = invoice.value
  if (!inv) return 0
  if ((inv.paid_total ?? 0) > 0) return Math.max(remainingToPay.value, 0)
  if (inv.advance_paid_amount > 0) return inv.amount_to_pay
  return inv.totals.with_vat
})
const phoneSummaryAmountClass = computed(() => {
  if (!invoice.value || (invoice.value.paid_total ?? 0) <= 0) return 'text-primary-700'
  return remainingToPay.value > 0 ? 'text-amber-700' : 'text-success-600'
})

// Modal částečné úhrady
const partialOpen = ref(false)
const partialAmount = ref<string>('')
const partialDate = ref<string>(appIsoDate())
const partialVs = ref('')
const partialRef = ref('')
const partialNote = ref('')
const partialCreateTaxDoc = ref(false)

// Daňový doklad k přijaté platbě dává smysl jen u zálohy plátce DPH bez reverse
// charge — a jen dokud neexistuje finál (jeho § 37a odpočty jsou zafixované,
// dodatečný daňový doklad by úplatu zdanil podruhé; backend to taky odmítne).
const taxDocApplicable = computed(() =>
  isProforma.value && documentSupplierIsVatPayer.value && !invoice.value?.reverse_charge
  && !invoice.value?.final_invoice)

// Státy spotřeby OSS řádků dokladu: null = doklad OSS plnění nemá (řádek se nezobrazí),
// prázdný řetězec = má, ale bez vyplněné země. Kódy stačí — detail je interní obrazovka,
// plné názvy států nese doložka na dokladu (PDF i veřejný náhled).
const ossConsumerCountries = computed<string | null>(() => {
  const items = invoice.value?.items ?? []
  const oss = items.filter(it => it.oss_applicable)
  if (!oss.length) return null
  const codes = [...new Set(oss
    .map(it => (it.oss_consumer_country ?? '').trim().toUpperCase())
    .filter(c => c.length === 2))].sort()
  return codes.join(', ')
})

const canPartialPayment = computed(() =>
  !!invoice.value
  && ['invoice', 'proforma'].includes(invoice.value.invoice_type)
  && ['issued', 'sent', 'reminded'].includes(invoice.value.status)
  && remainingToPay.value > 0
  && auth.canWrite('invoices')
  && !lockedForMe.value)

function openPartialPayment(prefill?: number) {
  partialAmount.value = prefill ? String(prefill) : ''
  partialDate.value = appIsoDate()
  partialVs.value = ''
  partialRef.value = ''
  partialNote.value = ''
  partialCreateTaxDoc.value = taxDocApplicable.value
  partialOpen.value = true
}

// Pozastávka (zádržné): stav počítá server, detail ho jen zobrazuje.
const retentionState = computed(() => invoice.value?.retention_state ?? null)
const retentionStatus = computed<{ label: string; cls: string } | null>(() => {
  const st = retentionState.value
  if (!st) return null
  if (st.paid) return { label: t('invoice.retention.status_paid'), cls: 'bg-success-50 text-success-700' }
  if (st.is_overdue) return { label: t('invoice.retention.status_overdue'), cls: 'bg-danger-50 text-danger-600' }
  if (st.is_due) return { label: t('invoice.retention.status_due'), cls: 'bg-warning-50 text-warning-700' }
  return { label: t('invoice.retention.status_unpaid'), cls: 'bg-neutral-100 text-neutral-600' }
})
const canPayWithoutRetention = computed(() => canPartialPayment.value
  && (retentionState.value?.outstanding_now ?? 0) > 0.005)
function openPayWithoutRetention() {
  openPartialPayment(retentionState.value?.outstanding_now)
}

const retentionDialogOpen = ref(false)
const retentionDueDraft = ref('')
const retentionNoteDraft = ref('')
const canSetRetention = computed(() => !!invoice.value && !!retentionState.value
  && invoice.value.status !== 'draft' && invoice.value.status !== 'cancelled'
  && auth.canWrite('invoices.mark_paid') && !lockedForMe.value)
function openRetentionDialog() {
  retentionDueDraft.value = (invoice.value?.retention_due_date ?? '').slice(0, 10)
  retentionNoteDraft.value = invoice.value?.retention_note ?? ''
  retentionDialogOpen.value = true
}
async function saveRetention() {
  if (!invoice.value) return
  if (retentionDueDraft.value && retentionDueDraft.value < invoice.value.due_date.slice(0, 10)) {
    toast.error(t('invoice.retention.error_due_date'))
    return
  }
  busy.value = 'retention'
  try {
    invoice.value = await invoicesApi.setRetention(invoice.value.id, {
      retention_due_date: retentionDueDraft.value || null,
      retention_note: retentionNoteDraft.value.trim() || null,
    })
    retentionDialogOpen.value = false
    toast.success(t('invoice.retention.saved'))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.operation_failed')))
  } finally {
    busy.value = null
  }
}

async function submitPartialPayment() {
  if (!invoice.value) return
  const amount = Number(String(partialAmount.value).replace(',', '.'))
  if (!Number.isFinite(amount) || amount <= 0) {
    toast.error(t('invoice.payments.invalid_amount'))
    return
  }
  busy.value = 'partial-payment'
  try {
    const r = await invoicesApi.createPayment(invoice.value.id, {
      amount,
      paid_on: partialDate.value,
      variable_symbol: partialVs.value.trim() || null,
      bank_reference: partialRef.value.trim() || null,
      note: partialNote.value.trim() || null,
    })
    invoice.value = r.invoice
    payments.value = r.payments
    partialOpen.value = false
    toast.success(r.became_paid
      ? t('invoice.payments.recorded_paid')
      : t('invoice.payments.recorded', { remaining: formatMoney(r.remaining, invoice.value.currency) }))
    // Daňový doklad k přijaté platbě (jen částečná úhrada zálohy — plná úhrada
    // jde přes finální doklad, který nabízí tlačítko „Vystavit daňový doklad").
    if (partialCreateTaxDoc.value && taxDocApplicable.value && !r.became_paid) {
      await createTaxDocForPayment(r.payment.id)
    }
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    if (handleEetContextRequired(e)) return
    toast.error(e?.response?.data?.error?.message || t('invoice.operation_failed'))
  } finally {
    busy.value = null
  }
}

// Záloha převzatá bez sazeb DPH: server si vyžádá sazbu plnění (`proforma_without_vat_rates`).
const taxRateDialog = ref<{ paymentId: number; paidOn: string; message: string } | null>(null)

async function createTaxDocForPayment(paymentId: number, vatRateId?: number) {
  if (!invoice.value) return
  busy.value = 'payment-tax-doc'
  try {
    const r = await invoicesApi.createPaymentTaxDocument(invoice.value.id, paymentId, vatRateId)
    payments.value = r.payments
    taxRateDialog.value = null
    toast.success(t('invoice.payments.tax_doc_created'))
    // Rovnou do detailu konceptu — uživatel ho zkontroluje a vystaví jedním klikem.
    router.push(`/invoices/${r.tax_document_id}`)
  } catch (e: any) {
    const err = e?.response?.data?.error
    if (err?.code === 'proforma_without_vat_rates' && !vatRateId) {
      taxRateDialog.value = { paymentId, paidOn: String(err.paid_on ?? ''), message: String(err.message ?? '') }
    } else {
      toast.error(err?.message || t('invoice.operation_failed'))
    }
  } finally {
    busy.value = null
  }
}

// Daňové doklady k platbám (nestornované) — viditelný cross-link banner na záloze.
const paymentTaxDocs = computed(() =>
  payments.value.filter(p => p.tax_document_invoice_id && p.tax_document_status !== 'cancelled'))
const advanceTaxDocuments = computed(() => {
  const docs = new Map((fetchedTaxDocumentLinks.value?.advance_tax_documents ?? []).map(doc => [doc.id, doc]))
  for (const payment of paymentTaxDocs.value) {
    if (payment.tax_document_invoice_id && payment.tax_document_status) {
      docs.set(payment.tax_document_invoice_id, {
        id: payment.tax_document_invoice_id, varsymbol: payment.tax_document_varsymbol ?? null, status: payment.tax_document_status,
      })
    }
  }
  return [...docs.values()]
})

async function deletePayment(p: InvoicePayment) {
  if (!invoice.value) return
  if (!confirm(t('invoice.payments.delete_confirm', {
    amount: formatMoney(p.amount, invoice.value.currency),
    date: formatDate(p.paid_on),
  }))) return
  busy.value = 'payment-delete'
  try {
    const r = await invoicesApi.deletePayment(invoice.value.id, p.id)
    invoice.value = r.invoice
    payments.value = r.payments
    toast.success(t('invoice.payments.deleted'))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(eetHistoryMessage(e) || e?.response?.data?.error?.message || t('invoice.operation_failed'))
  } finally {
    busy.value = null
  }
}

// Přeúčtování běží uvnitř sekce Zaúčtování ({@see DocumentPostingPanel}) — tlačítko
// patří k zápisu, kterého se týká. Doklad se přenačte, protože se mění „kdo/kdy zaúčtoval".
async function onReposted() {
  await load()
  toast.success(t('accounting.repost.done'))
}

// Faktura krytá ostatní pohledávkou: vazba mění zaúčtování i úhrady faktury.
const otherItemLinkRef = ref<InstanceType<typeof InvoiceOtherItemLink> | null>(null)
const canLinkOtherItem = computed(() =>
  isDoubleEntry.value
  && auth.canWrite('accounting.journal.post')
  && auth.canWrite('invoices')
  && auth.canRead('other_items')
  && !lockedForMe.value)
const canOfferOtherItemLink = computed(() =>
  !!invoice.value
  && canLinkOtherItem.value
  && !invoice.value.other_item_id
  && invoice.value.invoice_type === 'invoice'
  && invoice.value.status !== 'cancelled'
  && Math.abs(Number(invoice.value.total_vat ?? 0)) < 0.005)

async function onOtherItemLinkChanged(updated: Invoice) {
  invoice.value = updated
  await postingPanelRef.value?.reload()
  invoicesApi.activity(updated.id).then(a => { activity.value = a }).catch(() => {})
}

async function loadSignatureProfiles() {
  try {
    signingProfiles.value = await settingsApi.listSigningProfiles()
  } catch {
    signingProfiles.value = []
  }
}

async function loadSignatureSelection(entityType: PdfSignatureDocumentEntityType) {
  if (!invoice.value) return
  signatureSelectionLoading.value = true
  try {
    const selection = await settingsApi.getPdfSignatureDocumentSelection(entityType, invoice.value.id)
    signatureSelections.value = { ...signatureSelections.value, [entityType]: selection }
  } catch {
    // UI zůstane bez řádku nastavení, pokud endpoint není pro roli dostupný.
  } finally {
    signatureSelectionLoading.value = false
  }
}

function signatureSelection(entityType: PdfSignatureDocumentEntityType): PdfSignatureDocumentSelection | null {
  return signatureSelections.value[entityType] || null
}

function setSignatureSelectionSource(entityType: PdfSignatureDocumentEntityType, source: PdfSignatureDocumentSelectionSource) {
  const current = signatureSelection(entityType)
  if (!current) return
  signatureSelections.value = {
    ...signatureSelections.value,
    [entityType]: {
      ...current,
      selection_source: source,
      admin_profile_id: source === 'admin_profile_settings' ? current.admin_profile_id : null,
    },
  }
}

function setSignatureAdminProfile(entityType: PdfSignatureDocumentEntityType, profileId: number | null) {
  const current = signatureSelection(entityType)
  if (!current) return
  signatureSelections.value = {
    ...signatureSelections.value,
    [entityType]: {
      ...current,
      admin_profile_id: profileId,
    },
  }
}

function signatureSelectionSourceLabel(source: string): string {
  if (source === 'inherit') return t('invoice.signing.source_inherit') as string
  return t(`settings.signing_output_source_${source}`) as string
}

function signatureProfileName(profileId: number | null): string {
  if (profileId === null) return t('settings.signing_output_profile_none') as string
  return signingProfiles.value.find(profile => profile.id === profileId)?.name || `#${profileId}`
}

async function saveSignatureSelection(entityType: PdfSignatureDocumentEntityType) {
  if (!invoice.value) return
  const selection = signatureSelection(entityType)
  if (!selection) return
  signatureSelectionSaving.value = entityType
  try {
    const saved = await settingsApi.updatePdfSignatureDocumentSelection(entityType, invoice.value.id, {
      selection_source: selection.selection_source,
      admin_profile_id: selection.selection_source === 'admin_profile_settings' && isAdmin.value
        ? selection.admin_profile_id
        : null,
    })
    signatureSelections.value = { ...signatureSelections.value, [entityType]: saved }
    toast.success(t('invoice.signing.saved'))
    if (entityType === 'invoice') {
      invoicesApi.listPdfs(invoice.value.id).then(items => { pdfHistory.value = items }).catch(() => {})
    }
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    signatureSelectionSaving.value = null
  }
}

function attachmentsAvailable(inv: Invoice | null): boolean {
  if (!inv) return false
  return ['invoice', 'proforma', 'credit_note'].includes(inv.invoice_type)
}

async function uploadAttachmentFiles(files: File[]) {
  if (!invoice.value || files.length === 0) return
  attachmentsBusy.value = true
  try {
    const r = await invoicesApi.uploadAttachments(invoice.value.id, files)
    attachments.value = r.items
    toast.success(t('invoice.attachments.upload_done', { n: r.created.length }))
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.attachments.upload_failed')))
  } finally {
    attachmentsBusy.value = false
    if (attachmentInput.value) attachmentInput.value.value = ''
  }
}

async function onAttachmentInputChange(ev: Event) {
  const input = ev.target as HTMLInputElement
  const files = input.files ? Array.from(input.files) : []
  await uploadAttachmentFiles(files)
}

async function onAttachmentDrop(ev: DragEvent) {
  ev.preventDefault()
  attachmentsDragOver.value = false
  const files = ev.dataTransfer?.files ? Array.from(ev.dataTransfer.files) : []
  await uploadAttachmentFiles(files)
}

async function deleteAttachment(att: InvoiceAttachment) {
  if (!invoice.value) return
  if (!window.confirm(t('invoice.attachments.confirm_delete', { name: att.original_name }))) return
  try {
    await invoicesApi.deleteAttachment(invoice.value.id, att.id)
    attachments.value = attachments.value.filter(a => a.id !== att.id)
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.attachments.delete_failed')))
  }
}

// Originál PDF dokladu (imported_pdf_*): nahrání, náhrada a odebrání. Nemění stav ani
// zaúčtování, proto nezávisí na zámku dokladu, jen na zápisu do vydaných faktur.
const canManageOriginalPdf = computed(() => !!invoice.value
  && invoice.value.invoice_type !== 'cancellation'
  && auth.canWrite('invoices'))
const originalPdfBusy = ref(false)
const originalPdfDragOver = ref(false)
const originalPdfInput = ref<HTMLInputElement | null>(null)

async function uploadOriginalPdf(file: File | undefined) {
  if (!invoice.value || !file) return
  if (!/\.pdf$/i.test(file.name) && file.type !== 'application/pdf') {
    toast.error(t('invoice.imported_pdf.only_pdf'))
    return
  }
  originalPdfBusy.value = true
  try {
    const r = await invoicesApi.uploadImportedPdf(invoice.value.id, file)
    invoice.value.imported_pdf_path = r.imported_pdf_path
    invoice.value.imported_pdf_original_name = r.imported_pdf_original_name
    invoice.value.imported_pdf_size_bytes = r.imported_pdf_size_bytes
    toast.success(t(r.replaced ? 'invoice.imported_pdf.replaced' : 'invoice.imported_pdf.uploaded'))
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.imported_pdf.upload_failed')))
  } finally {
    originalPdfBusy.value = false
    if (originalPdfInput.value) originalPdfInput.value.value = ''
  }
}

function onOriginalPdfInputChange(ev: Event) {
  const input = ev.target as HTMLInputElement
  void uploadOriginalPdf(input.files?.[0])
}

function onOriginalPdfDrop(ev: DragEvent) {
  ev.preventDefault()
  originalPdfDragOver.value = false
  if (!canManageOriginalPdf.value || originalPdfBusy.value) return
  void uploadOriginalPdf(ev.dataTransfer?.files?.[0])
}

async function removeOriginalPdf() {
  if (!invoice.value?.imported_pdf_path) return
  const name = invoice.value.imported_pdf_original_name || 'invoice.pdf'
  if (!window.confirm(t('invoice.imported_pdf.confirm_remove', { name }))) return
  originalPdfBusy.value = true
  try {
    await invoicesApi.deleteImportedPdf(invoice.value.id)
    invoice.value.imported_pdf_path = null
    invoice.value.imported_pdf_original_name = null
    invoice.value.imported_pdf_size_bytes = null
    toast.success(t('invoice.imported_pdf.removed'))
  } catch (e: any) {
    toast.error(apiErrorMessage(e, t('invoice.imported_pdf.remove_failed')))
  } finally {
    originalPdfBusy.value = false
  }
}

function pdfReasonLabel(reason: string): string {
  const map: Record<string, string> = {
    'sent': 'invoice.pdf_history.reason.sent',
    'invalidate_update': 'invoice.pdf_history.reason.update',
    'invalidate_issue': 'invoice.pdf_history.reason.issue',
    'invalidate_allocate': 'invoice.pdf_history.reason.allocate',
    'invalidate_workreport': 'invoice.pdf_history.reason.workreport',
    'invalidate_signature_selection': 'invoice.pdf_history.reason.signature_selection',
    'invalidate_signature_config': 'invoice.pdf_history.reason.signature_config',
    'approval_request': 'invoice.pdf_history.reason.approval_request',
    'approval_reminder': 'invoice.pdf_history.reason.approval_reminder',
    'invalidate_currency': 'invoice.pdf_history.reason.currency',
    'invalidate_manual': 'invoice.pdf_history.reason.manual',
    'invalidate_mark_paid': 'invoice.pdf_history.reason.mark_paid',
    'invalidate_unmark_paid': 'invoice.pdf_history.reason.unmark_paid',
    'invalidate_payment_change': 'invoice.pdf_history.reason.payment_change',
    'backfill_sent': 'invoice.pdf_history.reason.backfill_sent',
  }
  return map[reason] ? (t(map[reason]) as string) : reason
}

function formatBytes(n: number): string {
  if (n < 1024) return n + ' B'
  if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB'
  return (n / (1024 * 1024)).toFixed(2) + ' MB'
}

// Doklad nese jen KÓD klasifikace plnění; popis („§ 92e stavební práce…") žije
// v číselníku. Bez něj by v detailu svítil holý kód. Číselník je malý a společný
// pro celou firmu; když se nenačte, zůstane samotný kód.
const vatClassifications = ref<VatClassification[]>([])
const vatClassificationLabel = computed(() => {
  const code = invoice.value?.vat_classification_code
  if (!code) return null
  return vatClassifications.value.find(vc => vc.code === code)?.label ?? null
})

async function loadVatClassifications() {
  try {
    vatClassifications.value = await vatClassificationsApi.list('sale', true)
  } catch {
    vatClassifications.value = []
  }
}

const units = ref<Unit[]>([])
const { unitLabel } = useUnitLabels(units, locale)

async function loadUnits() {
  try {
    units.value = await codebooksApi.units()
  } catch {
    units.value = []
  }
}

onMounted(() => {
  void load()
  void loadVatClassifications()
  void loadUnits()
})
// Detail se recykluje při navigaci /invoices/:id → :id (proklik na související doklad,
// dobropis/parent) → onMounted se znovu nespustí, proto přenačtení řídí watch.
watch(() => route.params.id, load)
onBeforeUnmount(() => { loadGeneration++ })

function actionLabel(a: string): string {
  const map: Record<string, string> = {
    'invoice.created': 'invoice.actions.created',
    'invoice.updated': 'invoice.actions.updated',
    'invoice.force_updated': 'invoice.actions.force_updated',
    'invoice.tags_changed': 'invoice.actions.tags_changed',
    'invoice.texts_changed': 'invoice.actions.texts_changed',
    'invoice.issued': 'invoice.actions.issued',
    'invoice.paid': 'invoice.actions.paid',
    'invoice.cancelled': 'invoice.actions.cancelled',
    'invoice.uncancelled': 'invoice.actions.uncancelled',
    'invoice.cloned': 'invoice.actions.cloned',
    'invoice.credit_note_created': 'invoice.actions.credit_note_created',
    'invoice.reminder_sent': 'invoice.actions.reminder_sent',
    'invoice.sent': 'invoice.actions.sent',
    'email.sent': 'invoice.actions.email_sent',
    'email.sent_test': 'invoice.actions.email_sent_test',
    'email.sent_test_reminder': 'invoice.actions.email_sent_test_reminder',
    'pdf.generated': 'invoice.actions.pdf_generated',
    'invoice.approval_requested':     'invoice.actions.approval_requested',
    'invoice.approval_request_test':  'invoice.actions.approval_request_test',
    'invoice.approval_approved':      'invoice.actions.approval_approved',
    'invoice.approval_rejected':      'invoice.actions.approval_rejected',
    'invoice.approval_reset':         'invoice.actions.approval_reset',
    'invoice.public_link_created':     'invoice.actions.public_link_created',
    'invoice.public_link_regenerated': 'invoice.actions.public_link_regenerated',
    'invoice.public_link_published':   'invoice.actions.public_link_published',
    'invoice.public_viewed':           'invoice.actions.public_viewed',
    'invoice.public_pdf_downloaded':   'invoice.actions.public_pdf_downloaded',
    'invoice.public_isdoc_downloaded': 'invoice.actions.public_isdoc_downloaded',
    'invoice.public_attachment_downloaded': 'invoice.actions.public_attachment_downloaded',
    'proforma.final_issued':          'invoice.actions.proforma_final_issued',
    'invoice.payment_matched':        'invoice.actions.payment_matched',
    'invoice.bank_payment_released':  'invoice.actions.bank_payment_released',
    'invoice.payment_thanks_sent':    'invoice.actions.payment_thanks_sent',
    'invoice.payment_thanks_queued':  'invoice.actions.payment_thanks_queued',
    'invoice.payment_thanks_failed':  'invoice.actions.payment_thanks_failed',
    'invoice.payment_thanks_skipped': 'invoice.actions.payment_thanks_skipped',
    'invoice.tax_document_advance_linked': 'invoice.tax_document_advance.linked',
    'invoice.tax_document_advance_unlinked': 'invoice.tax_document_advance.unlinked',
  }
  return map[a] ? (t(map[a]) as string) : a
}

function actionColor(a: string): string {
  if (a.includes('reminder')) return 'bg-warning-50 text-warning-600'
  if (a.includes('payment_thanks_failed')) return 'bg-danger-50 text-danger-500'
  if (a.includes('bank_payment_released')) return 'bg-warning-50 text-warning-600'
  if (a.includes('approval_approved')) return 'bg-success-50 text-success-600'
  if (a.includes('approval_rejected')) return 'bg-danger-50 text-danger-500'
  if (a.includes('approval')) return 'bg-primary-100 text-primary-700'
  if (a.includes('issued') || a.includes('paid') || a.includes('sent')) return 'bg-success-50 text-success-600'
  if (a.includes('cancelled') || a.includes('force')) return 'bg-warning-50 text-warning-600'
  if (a.includes('credit_note') || a.includes('cloned')) return 'bg-primary-100 text-primary-700'
  return 'bg-neutral-100 text-neutral-600'
}

function payloadText(payload: any): string {
  if (!payload) return ''
  return Object.entries(payload)
    .map(([k, v]) => {
      // 'changed' = seznam sémantických klíčů polí (z editace faktury) → přelož na
      // čitelné názvy, ať historie ukáže „změněno: odběratel, poznámka pod položkami".
      if (k === 'changed' && Array.isArray(v)) {
        const names = v.map((f) => {
          const key = `invoice.changed_fields.${f}`
          const label = t(key) as string
          return label === key ? String(f) : label
        })
        return `${t('invoice.changed_label')}: ${names.join(', ')}`
      }
      if (k === 'via_api_token') return null
      if (k === 'api_token' && v && typeof v === 'object') {
        const tok = v as { name?: string; prefix?: string }
        return t('invoice.via_api_token', { name: tok.name ?? '', prefix: tok.prefix ?? '' })
      }
      // Důvod nevyřízeného poděkování za úhradu (PaymentThanksMailer skip reasons).
      if (k === 'reason' && typeof v === 'string') {
        const key = `invoice.payment_thanks_reasons.${v}`
        const label = t(key) as string
        if (label !== key) return `${k}=${label}`
      }
      return k + '=' + (typeof v === 'object' ? JSON.stringify(v) : String(v))
    })
    .filter((part): part is string => part !== null)
    .join(' · ')
}

// Zaúčtovaná faktura v uzamčeném období: server vrátí varování, po potvrzení účetním
// smaže zápis v deníku i fakturu naráz ({@link LockedPeriodAckModal}).
const lockedAck = useLockedPeriodAck()

async function deleteInvoice() {
  if (!invoice.value) return
  // Pro cancellation doklad: smaž PARENT (cascade pak odstraní i tento storno),
  // jinak by zůstala originálka v 'cancelled' bez storno dokladu — interní storno
  // bez parenta nedává smysl jako samostatný účetní doklad.
  // Dobropis se ale maže samostatně — je to plnohodnotný účetní doklad, parent
  // zůstává v cancelled stavu (admin si může případně ručně upravit).
  if (invoice.value.invoice_type === 'cancellation' && invoice.value.parent_invoice_id) {
    return deleteCancellationParent()
  }
  // Per-status confirm — pro vystavené/odeslané/zaplacené/stornované je delší vysvětlující
  // hláška (force-delete účetního dokladu, cascade na storno/dobropis).
  // UI tlačítko force-delete se admin-only zobrazuje (canDelete), backend má stejný guard.
  const status = invoice.value.status
  const isCN = invoice.value.invoice_type === 'credit_note'
  let confirmKey: string
  switch (status) {
    case 'draft':     confirmKey = isCN ? 'invoice.delete_draft_confirm_cn'     : 'invoice.delete_draft_confirm';     break
    case 'cancelled': confirmKey = isCN ? 'invoice.delete_cancelled_confirm_cn' : 'invoice.delete_cancelled_confirm'; break
    case 'paid':      confirmKey = 'invoice.delete_paid_confirm';                                                     break
    case 'sent':      confirmKey = isCN ? 'invoice.delete_sent_confirm_cn'      : 'invoice.delete_sent_confirm';      break
    case 'issued':
    case 'reminded':
    default:          confirmKey = isCN ? 'invoice.delete_issued_confirm_cn'    : 'invoice.delete_issued_confirm';    break
  }
  const vs = invoice.value.varsymbol || `#${invoice.value.id}`
  if (!confirm(t(confirmKey, { varsymbol: vs }))) return
  busy.value = 'delete'
  try {
    const invoiceId = invoice.value.id
    const res = await lockedAck.run(ack => invoicesApi.delete(invoiceId, status !== 'draft', ack))
    if (res === null) return
    if (res?.cascade_deleted && res.cascade_deleted > 0) {
      toast.success(t('invoice.deleted_with_cascade', { n: res.cascade_deleted }))
    }
    router.push('/invoices')
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.delete_failed'))
  } finally {
    busy.value = null
  }
}

async function deleteCancellationParent() {
  if (!invoice.value || !invoice.value.parent_invoice_id) return
  const parentId = invoice.value.parent_invoice_id
  // Najdi varsymbol parenta pro hezčí confirm — fallback na #id
  let parentVs = `#${parentId}`
  try {
    const parent = await invoicesApi.get(parentId)
    if (parent?.varsymbol) parentVs = parent.varsymbol
  } catch { /* ignore — fallback stačí */ }
  if (!confirm(t('invoice.delete_cancelled_confirm', { varsymbol: parentVs }))) return
  busy.value = 'delete'
  try {
    const res = await lockedAck.run(ack => invoicesApi.delete(parentId, true, ack))
    if (res === null) return
    if (res?.cascade_deleted && res.cascade_deleted > 0) {
      toast.success(t('invoice.deleted_with_cascade', { n: res.cascade_deleted }))
    }
    router.push('/invoices')
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.delete_failed'))
  } finally {
    busy.value = null
  }
}

async function issue() {
  if (busy.value || !invoice.value || invoice.value.status !== 'draft') return
  if (invoice.value.items.length === 0) {
    toast.error( t('invoice.issue_no_items'))
    return
  }
  if (!canIssueDraft.value) {
    toast.error(t('invoice.amount_positive_required'))
    return
  }
  const type = invoice.value.invoice_type
  const skipConfirm = (type === 'invoice' || type === 'proforma' || type === 'credit_note')
    && displayPrefs.value[`skip_issue_${type}`]
  if (isZeroInvoice.value) {
    if (!confirmZero('confirm_issue')) return
  } else if (!skipConfirm && !confirm(t(type === 'credit_note' ? 'invoice.issue_confirm_cn' : 'invoice.issue_confirm'))) return
  busy.value = 'issue'
  try {
    invoice.value = isZeroInvoice.value
      ? await invoicesApi.issue(invoice.value.id, { confirm_zero_invoice: true })
      : await invoicesApi.issue(invoice.value.id)
    toast.success( t('invoice.issued_as', { varsymbol: invoice.value.varsymbol }))
    if (pendingEet.value) await eet.reload()
    // Prodej majetku (1177): faktura je vystavená, ale karta zůstala v užívání (zavřené
    // období, nedoúčtovaný odpis minulého roku…). Bez téhle hlášky by jediná stopa byla
    // v auditním logu a účetní by na to přišla až u inventarizace.
    for (const w of invoice.value.asset_sale_warnings ?? []) {
      toast.warning(`${t('invoice.asset_sale.not_closed', { name: w.name })} ${w.message}`)
    }
    // Hotovostní vyrovnání (migrace 1327): vystavení faktury s formou úhrady „Hotově"
    // a zvolenou pokladnou z ní udělá zaúčtovaný PPD. Neúspěch jen hlásíme — faktura
    // je vystavená a zákazník ji má, jen zůstala neuhrazená.
    const settlement = invoice.value._cash_settlement
    if (settlement?.status === 'created') {
      toast.success(t('cash_settlement.created', { number: settlement.doc_number ?? '' }))
    } else if (settlement?.status === 'failed') {
      toast.warning(t('cash_settlement.failed') + (settlement.message ? ` (${settlement.message})` : ''))
    } else if (settlement?.status === 'skipped' && settlement.reason) {
      toast.info(t(`cash_settlement.reason.${settlement.reason}`))
    }
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
    invoicesApi.listPdfs(invoice.value.id).then(items => { pdfHistory.value = items }).catch(() => {})
    // Sklad (Epic SKLAD, B5): auto-výdejka vznikla v téže transakci co issue —
    // dotáhni ji, ať uživatel vidí číslo výdejky rovnou po vystavení.
    if (stockIntegrationVisible.value) {
      stockApi.documentsForInvoice(invoice.value.id).then(docs => {
        stockDocuments.value = docs
        const issueDoc = docs.find(d => d.doc_type === 'issue' && d.status === 'posted')
        if (issueDoc?.doc_number) toast.success(t('invoice.issued_stock_document', { number: issueDoc.doc_number }))
      }).catch(() => {})
    }
  } catch (e: any) {
    const code = e?.response?.data?.error?.code
    const shortage = insufficientStockItems(e)
    if (shortage) {
      insufficientStock.value = shortage
    } else if (code === 'stock.error.insufficient_stock') {
      toast.error(e?.response?.data?.error?.message || t('invoice.issue_failed'))
    } else if (code === 'stock.error.tracking_selection_required') {
      const items = (e?.response?.data?.error?.items ?? []) as Array<{ sku: string | null; name: string | null; selected: string; required: string }>
      const qty = (v: string) => formatNumber(Number(v), { maximumFractionDigits: 3 })
      const lines = items.map(it => t('invoice.tracking.required_line', { name: [it.sku, it.name].filter(Boolean).join(' '), selected: qty(it.selected), required: qty(it.required) })).join('; ')
      toast.error(`${t('invoice.tracking.required_toast')} ${lines}`)
    } else {
      issueErrorToast(e, t('invoice.issue_failed'))
    }
  } finally {
    busy.value = null
  }
}

const paidAtInput = ref<string>(appIsoDate())
const markPaidOpen = ref(false)

useHotkey('escape', () => {
  if (markPaidOpen.value)     markPaidOpen.value = false
  else if (partialOpen.value) partialOpen.value = false
  else if (cancelOpen.value)  cancelOpen.value = false
  else if (sendOpen.value)    sendOpen.value = false
  else if (reminderOpen.value) reminderOpen.value = false
  else if (approvalStatusOpen.value) approvalStatusOpen.value = false
  else if (publicLinkOpen.value) publicLinkOpen.value = false
})

// Děkovný e-mail za úhradu (issue #57)
const sendThanks = ref(false)
const thanksEnabled = computed(() => supplierStore.currentSupplier?.payment_thanks_enabled ?? false)
const thanksHasRecipient = computed(() => !!invoice.value?.client_main_email)
async function openMarkPaid() {
  paidAtInput.value = appIsoDate()
  if (hasNothingToPay.value) {
    sendThanks.value = false
    if (confirm(t('zeroInvoice.resolve_confirm'))) await markPaid()
    return
  }
  sendThanks.value = thanksEnabled.value && thanksHasRecipient.value
    && (supplierStore.currentSupplier?.payment_thanks_default_checked ?? false)
  markPaidOpen.value = true
}

async function markPaid() {
  if (!invoice.value) return
  busy.value = 'paid'
  try {
    invoice.value = await invoicesApi.markPaid(invoice.value.id, paidAtInput.value, {
      sendThanks: thanksEnabled.value && sendThanks.value,
    })
    loadPayments() // mark-paid vytváří platbu na zbytek (#89) — box Platby bez reloadu
    markPaidOpen.value = false
    toast.success(hasNothingToPay.value ? t('zeroInvoice.resolved') : t('invoice.marked_paid_at', { date: paidAtInput.value }))
    const pt = invoice.value.payment_thanks
    if (pt?.status === 'sent') toast.success(t('invoice.payment_thanks_sent'))
    else if (pt?.status === 'queued') toast.success(t('invoice.payment_thanks_queued'))
    else if (pt?.status === 'failed') toast.warning(t('invoice.payment_thanks_failed'))
    else if (pt?.status === 'skipped' && pt.reason === 'no_recipient') toast.warning(t('invoice.payment_thanks_no_recipient'))
  } catch (e: any) {
    if (handleEetContextRequired(e)) return
    toast.error( e?.response?.data?.error?.message || t('invoice.operation_failed'))
  } finally {
    busy.value = null
  }
}

// Evidenční označení z modalu — modal drží datum i volbu děkovného e-mailu,
// vlastní markPaid() (vč. hlášek o odeslání díků) zůstává tady.
function onPlainMarkPaid(payload: { date: string; sendThanks: boolean }) {
  paidAtInput.value = payload.date
  sendThanks.value = payload.sendThanks
  markPaid()
}

// Pokladna/zápočet proběhly v modalu — jen dotáhnout aktuální stav faktury.
async function onAltPayDone() {
  markPaidOpen.value = false
  await load()
  loadPayments()
}

async function rebuildSnapshots() {
  if (!invoice.value) return
  if (!window.confirm(t('invoice.rebuild_snapshots_confirm'))) return
  busy.value = 'rebuild-snapshots'
  try {
    invoice.value = await invoicesApi.rebuildSnapshots(invoice.value.id)
    toast.success(t('invoice.rebuild_snapshots_done'))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.operation_failed'))
  } finally {
    busy.value = null
  }
}

async function unmarkPaid() {
  if (!invoice.value) return
  if (!window.confirm(t('invoice.unmark_paid_confirm', { varsymbol: invoice.value.varsymbol || '' }))) return
  busy.value = 'unmark-paid'
  try {
    invoice.value = await invoicesApi.unmarkPaid(invoice.value.id)
    loadPayments() // unmark-paid evidované platby smazal
    toast.success(t('invoice.unmark_paid_done'))
  } catch (e: any) {
    toast.error(eetHistoryMessage(e) || e?.response?.data?.error?.message || t('invoice.operation_failed'))
  } finally {
    busy.value = null
  }
}

async function uncancelInvoice() {
  if (!invoice.value) return
  if (!window.confirm(t('invoice.uncancel_confirm', { varsymbol: invoice.value.varsymbol || `#${invoice.value.id}` }))) return
  busy.value = 'uncancel'
  try {
    await invoicesApi.uncancel(invoice.value.id)
    await load()
    toast.success(t('invoice.uncancel_done'))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.uncancel_failed'))
  } finally {
    busy.value = null
  }
}

function openCancelModal() {
  // Dobropisu nelze vystavit další dobropis a kalendář se ruší jen interně — default mode = internal.
  cancelMode.value = isCreditNoteSource.value || isCalendar.value ? 'internal' : 'credit_note'
  cancelOpen.value = true
}

async function cancel() {
  if (!invoice.value) return
  // 3. možnost v modalu — force-delete účetního dokladu (admin only).
  // Modal jen otevře potvrzovací dialog s detailním per-status warningem v deleteInvoice().
  if (cancelMode.value === 'delete') {
    cancelOpen.value = false
    await deleteInvoice()
    return
  }
  busy.value = 'cancel'
  try {
    const result = await invoicesApi.cancel(invoice.value.id, cancelMode.value, cancelReason.value)
    cancelOpen.value = false
    cancelReason.value = ''
    if (result.credit_note_id) {
      router.push(`/invoices/${result.credit_note_id}/edit`)
    } else {
      await load()
      toast.success( t('invoice.cancelled_ok'))
    }
  } catch (e: any) {
    toast.error( e?.response?.data?.error?.message || t('invoice.cancel_failed'))
  } finally {
    busy.value = null
  }
}

async function issueFinalFromProforma() {
  if (!invoice.value) return
  if (invoice.value.invoice_type !== 'proforma') return
  if (invoice.value.status !== 'paid' && Number(invoice.value.paid_total ?? 0) <= 0) return
  if (!confirm(t('invoice.issue_final_confirm', { varsymbol: invoice.value.varsymbol || `#${invoice.value.id}` }))) return
  busy.value = 'issue-final'
  try {
    const r = await invoicesApi.issueFinal(invoice.value.id)
    if (!r?.final_invoice_id) {
      toast.error(t('invoice.invalid_response'))
      return
    }
    router.push(r.edit_url || `/invoices/${r.final_invoice_id}/edit`)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.issue_final_failed'))
  } finally {
    busy.value = null
  }
}

// ── Propojení zálohové faktury (proforma) ↔ daňového dokladu — z obou stran ──
// 'advance' = jsem na daňovém dokladu, vybírám zálohu; 'final' = jsem na záloze,
// vybírám daňový doklad. Vazba (parent_invoice_id) se vždy ukládá na daňový doklad.
const advanceModalOpen = ref(false)
type PairMode = 'advance' | 'final' | 'tax-document' | 'tax-document-advance'
const pairMode = ref<PairMode>('advance')
const advanceCandidates = ref<AdvanceCandidate[]>([])
const loadingCandidates = ref(false)
const linkingAdvance = ref(false)
const isTaxDocumentPair = computed(() => pairMode.value === 'tax-document' || pairMode.value === 'tax-document-advance')
const pairModalTitle = computed(() => {
  switch (pairMode.value) {
    case 'tax-document': return t('invoice.tax_document_advance.select_tax_document')
    case 'tax-document-advance': return t('invoice.tax_document_advance.select_advance')
    case 'final': return t('invoice.advance_link.modal_title_final')
    case 'advance': return t('invoice.advance_link.modal_title')
  }
})
const noPairCandidates = computed(() => {
  if (isTaxDocumentPair.value) return t('invoice.tax_document_advance.no_candidates')
  return pairMode.value === 'advance' ? t('invoice.advance_link.no_candidates') : t('invoice.advance_link.no_candidates_final')
})
watch(() => route.params.id, () => {
  if (isTaxDocumentPair.value) advanceModalOpen.value = false
})

// Daňový doklad bez rodiče → lze zpětně spárovat se zálohou.
const canPairAdvance = computed(() =>
  !!invoice.value
  && invoice.value.invoice_type === 'invoice'
  && !invoice.value.parent_invoice
  && invoice.value.has_advance_candidates === true
  && auth.canWrite('invoices')
  && !lockedForMe.value)
// Nepropojená proforma → lze spárovat s daňovým dokladem (opačný směr).
const canPairFinal = computed(() =>
  !!invoice.value
  && invoice.value.invoice_type === 'proforma'
  && !invoice.value.final_invoice
  && invoice.value.has_final_candidates === true
  && auth.canWrite('invoices')
  && !lockedForMe.value)
// Propojeno se zálohou (proforma) → lze odpojit. Rodič storna/dobropisu (non-proforma) ne.
const linkedProforma = computed(() =>
  invoice.value?.parent_invoice?.invoice_type === 'proforma' ? invoice.value.parent_invoice : null)
// Daňový doklad k přijaté platbě (§ 28) vystavuje jen plátce DPH bez přenesené daňové
// povinnosti a vazba má smysl až u vystaveného dokladu. Neplátci, identifikované osobě
// ani konceptu se pruh „Záloha nemá navázané daňové doklady" nezobrazuje.
const canLinkTaxDocumentAdvance = computed(() => {
  const inv = invoice.value
  return !!inv && auth.canWrite('invoices') && inv.status !== 'cancelled' && inv.status !== 'draft'
    && documentSupplierIsVatPayer.value && !inv.reverse_charge
    && (inv.invoice_type === 'proforma' || (inv.invoice_type === 'tax_document' && !inv.parent_invoice_id))
})
const hasIssuedFinalInvoice = computed(() => {
  const final = invoice.value?.final_invoice
  return !!final && final.status !== 'draft' && final.status !== 'cancelled'
})
const canUnlinkTaxDocumentAdvance = computed(() => {
  const latest = fetchedTaxDocumentLinks.value
  return auth.canWrite('invoices') && latest?.can_unlink_tax_document_advance === true
    && latest.parent_invoice_id === linkedProforma.value?.id
})
// Odpočtový řádek zálohy § 37a = záporný řádek mimo slevový (stejná definice jako na serveru).
const hasAdvanceDeduction = computed(() =>
  (invoice.value?.items ?? []).some(i => Number(i.total_with_vat) < 0 && (i.item_kind ?? 'standard') !== 'discount'))

async function openPairModal(mode: PairMode) {
  if (!invoice.value) return
  const id = invoice.value.id
  pairMode.value = mode
  advanceModalOpen.value = true
  loadingCandidates.value = true
  try {
    if (mode === 'tax-document' || mode === 'tax-document-advance') {
      advanceCandidates.value = []
      const candidates = await invoicesApi.taxDocumentAdvanceCandidates(id)
      if (invoice.value?.id === id && pairMode.value === mode) advanceCandidates.value = candidates
    } else {
      advanceCandidates.value = mode === 'advance'
        ? await invoicesApi.advanceCandidates(id)
        : await invoicesApi.finalCandidates(id)
    }
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    loadingCandidates.value = false
  }
}

// candId = id druhého dokladu (zálohy nebo daňového dokladu, dle pairMode).
async function pickCandidate(candId: number) {
  if (!invoice.value || linkingAdvance.value) return
  const id = invoice.value.id
  linkingAdvance.value = true
  try {
    if (isTaxDocumentPair.value) {
      const fromAdvance = pairMode.value === 'tax-document'
      const result = await invoicesApi.linkTaxDocumentAdvance(fromAdvance ? candId : id, fromAdvance ? id : candId)
      if (invoice.value?.id === id) {
        advanceModalOpen.value = false
        await load()
      }
      toast.success(t('invoice.tax_document_advance.linked'))
      if (result.filed_vat_period) toast.warning(t('invoice.tax_document_advance.filed_period', { period: result.filed_vat_period }))
      if (result.accounting_period_locked) toast.warning(t('invoice.tax_document_advance.locked_period'))
      return
    }
    if (pairMode.value === 'advance') {
      // Jsem na daňovém dokladu, candId = záloha → vazba na current.
      invoice.value = await invoicesApi.linkAdvance(invoice.value.id, candId)
    } else {
      // Jsem na záloze, candId = daňový doklad → vazba na něj, pak obnovím proformu.
      await invoicesApi.linkAdvance(candId, invoice.value.id)
      await load()
    }
    advanceModalOpen.value = false
    toast.success(t('invoice.advance_link.linked'))
    if (invoice.value) {
      invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
    }
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

async function unlinkTaxDocumentAdvance() {
  if (!invoice.value || !canUnlinkTaxDocumentAdvance.value || linkingAdvance.value) return
  if (!confirm(t('invoice.tax_document_advance.unlink_confirm'))) return
  const id = invoice.value.id
  linkingAdvance.value = true
  try {
    await invoicesApi.unlinkTaxDocumentAdvance(id)
    if (invoice.value?.id === id) await load()
    toast.success(t('invoice.tax_document_advance.unlinked'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

// targetId = id daňového dokladu, jehož vazbu rušíme. Default = aktuální doklad
// (jsem na daňovém dokladu). Z detailu zálohy předáme id navázané faktury → reload.
async function unlinkAdvance(targetId?: number) {
  if (!invoice.value || linkingAdvance.value) return
  if (!confirm(t('invoice.advance_link.unlink_confirm'))) return
  linkingAdvance.value = true
  try {
    if (targetId && targetId !== invoice.value.id) {
      await invoicesApi.unlinkAdvance(targetId)
      await load()
    } else {
      invoice.value = await invoicesApi.unlinkAdvance(invoice.value.id)
    }
    toast.success(t('invoice.advance_link.unlinked'))
    if (invoice.value) {
      invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
    }
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    linkingAdvance.value = false
  }
}

// ── Čerpání záloh (koncept faktury odečte jednu nebo víc zaplacených záloh, i jen část) ──
const drawdownOpen = ref(false)
const drawdownCandidates = ref<AdvanceDrawdownCandidate[]>([])
const drawdownLoading = ref(false)
const drawdownSaving = ref(false)
const drawdownProformaId = ref<number | null>(null)
const drawdownAmount = ref<number | null>(null)
const drawdownMode = ref<AdvanceDrawdownMode>('gross')
const drawdownError = ref('')
const drawdownErrorCode = ref('')
const drawdownTab = ref<AdvanceDrawdownTab>('part')
const drawdownWholeIds = ref<number[]>([])
const drawdownSuggestions = ref<AdvanceDrawdownSuggestions | null>(null)
const drawdownReplaceHeader = ref(false)

const drawdownSummary = computed(() => invoice.value?.advance_drawdown ?? null)
const drawdownList = computed(() => drawdownSummary.value?.drawdowns ?? [])
const headerAdvancePaid = computed(() => Number(invoice.value?.advance_paid_amount ?? 0))
const wholePreview = computed(() => wholeDrawdownPreview(drawdownSummary.value, drawdownCandidates.value,
  drawdownWholeIds.value, drawdownReplaceHeader.value ? 0 : headerAdvancePaid.value))
const wholeSelectable = computed(() => drawdownCandidates.value.filter(wholeDrawdownSelectable))
/** Přeplatek k vrácení firma povoluje (Nastavení → Fakturace); bez toho ho server odmítne. */
const drawdownRefundAllowed = computed(() => drawdownSuggestions.value?.refund_allowed
  ?? supplierStore.currentSupplier?.allow_refund_invoices ?? false)
const wholeRefundBlocked = computed(() => wholePreview.value.overpayment > 0 && !drawdownRefundAllowed.value)
const canEditRefundSetting = computed(() => auth.canWrite('settings.company.write'))
const REFUND_SETTING_ROUTE = { name: 'admin-settings', query: { tab: 'documents' } } as const
const wholeValid = computed(() => drawdownWholeIds.value.length > 0 && !wholeRefundBlocked.value
  && drawdownWholeIds.value.every(id => wholeSelectable.value.some(c => c.id === id)))
const selectedDrawdown = computed(() =>
  drawdownCandidates.value.find(c => c.id === drawdownProformaId.value) ?? null)
const drawdownLimit = computed(() => selectedDrawdown.value
  ? drawdownLimitFor(selectedDrawdown.value, drawdownMode.value)
  : 0)
const drawdownPercentPreview = computed(() => {
  const supply = Number(drawdownSummary.value?.supply.gross ?? 0)
  return Math.round(supply * Number(drawdownAmount.value ?? 0)) / 100
})
const drawdownAmountValid = computed(() => {
  const a = Number(drawdownAmount.value)
  if (!selectedDrawdown.value || !drawdownSelectable(selectedDrawdown.value) || !Number.isFinite(a) || a <= 0) return false
  if (drawdownMode.value === 'percent') return a <= 100 && drawdownPercentPreview.value <= drawdownLimit.value + 0.005
  return a <= drawdownLimit.value + 0.005
})

/** Zálohu bez zaúčtované úhrady (advance_receipt_not_posted) ani zálohu čerpanou v saldokontu čerpání odmítne. */
function drawdownSelectable(c: AdvanceDrawdownCandidate): boolean {
  return c.receipt_posted !== false && c.saldo_blocked !== true
}

function drawdownLimitFor(c: AdvanceDrawdownCandidate, mode: AdvanceDrawdownMode): number {
  return mode === 'net' ? Number(c.available_base ?? c.available) : Number(c.available)
}

function selectDrawdown(id: number) {
  drawdownProformaId.value = id
  const c = drawdownCandidates.value.find(x => x.id === id)
  if (drawdownMode.value === 'percent') drawdownMode.value = 'gross'
  drawdownAmount.value = c
    ? defaultDrawdownAmount(c, drawdownMode.value, drawdownSummary.value)
    : null
}

function setDrawdownMode(mode: AdvanceDrawdownMode) {
  drawdownMode.value = mode
  const c = selectedDrawdown.value
  drawdownAmount.value = c ? defaultDrawdownAmount(c, mode, drawdownSummary.value) : null
}

async function loadDrawdownCandidates() {
  if (!invoice.value) return
  drawdownLoading.value = true
  try {
    const [candidates, suggestions] = await Promise.all([
      invoicesApi.advanceDrawdownCandidates(invoice.value.id),
      invoicesApi.advanceDrawdownSuggestions(invoice.value.id).catch(() => null),
    ])
    drawdownCandidates.value = candidates
    drawdownSuggestions.value = suggestions
    drawdownWholeIds.value = defaultWholeSelection(candidates)
    drawdownReplaceHeader.value = suggestions?.header_advance_matches === true
    const selectable = drawdownCandidates.value.filter(drawdownSelectable)
    const pre = selectable.find(c => !Number(c.drawn) && Number(c.available) > 0.005)
      ?? selectable[0]
    if (pre) selectDrawdown(pre.id)
    else drawdownProformaId.value = null
  } catch (e) {
    drawdownError.value = apiErrorMessage(e)
  } finally {
    drawdownLoading.value = false
  }
}

async function openDrawdownModal() {
  if (!invoice.value) return
  drawdownError.value = ''
  drawdownCandidates.value = []
  drawdownProformaId.value = null
  drawdownAmount.value = null
  drawdownMode.value = 'gross'
  drawdownErrorCode.value = ''
  drawdownSuggestions.value = null
  drawdownWholeIds.value = []
  drawdownOpen.value = true
  await loadDrawdownCandidates()
  // Zálohy navržené podle VS se odečítají celé; bez návrhu zůstává čerpání jedné zálohy.
  drawdownTab.value = drawdownCandidates.value.some(c => c.suggested && wholeDrawdownSelectable(c)) ? 'whole' : 'part'
}

function setDrawdownError(e: unknown) {
  drawdownError.value = apiErrorMessage(e)
  drawdownErrorCode.value = apiErrorCode(e)
}

function setDrawdownTab(tab: AdvanceDrawdownTab) {
  drawdownTab.value = tab
  drawdownError.value = ''
  drawdownErrorCode.value = ''
}

function toggleWholeDrawdown(id: number) {
  const i = drawdownWholeIds.value.indexOf(id)
  if (i === -1) drawdownWholeIds.value = [...drawdownWholeIds.value, id]
  else drawdownWholeIds.value = drawdownWholeIds.value.filter(x => x !== id)
}

function selectAllRemainingDrawdowns() {
  drawdownWholeIds.value = allRemainingSelection(drawdownCandidates.value)
}

async function confirmWholeDrawdown() {
  if (!invoice.value || drawdownSaving.value || !wholeValid.value) return
  drawdownSaving.value = true
  drawdownError.value = ''
  drawdownErrorCode.value = ''
  try {
    const r = await invoicesApi.applyAdvanceDrawdownFull(invoice.value.id, {
      proforma_ids: drawdownWholeIds.value,
      replace_header_advance: drawdownReplaceHeader.value && headerAdvancePaid.value > 0.005,
    })
    invoice.value = r.invoice
    toast.success(t('invoice.advance_drawdown.applied_whole', { n: drawdownWholeIds.value.length }))
    invoicesApi.activity(r.invoice.id).then(a => { activity.value = a }).catch(() => {})
    await loadDrawdownCandidates()
  } catch (e) {
    setDrawdownError(e)
  } finally {
    drawdownSaving.value = false
  }
}

async function confirmDrawdown() {
  if (!invoice.value || drawdownSaving.value || !drawdownAmountValid.value || drawdownProformaId.value === null) return
  drawdownSaving.value = true
  drawdownError.value = ''
  drawdownErrorCode.value = ''
  try {
    const amount = Number(drawdownAmount.value)
    const r = await invoicesApi.applyAdvanceDrawdown(invoice.value.id, drawdownMode.value === 'percent'
      ? { proforma_id: drawdownProformaId.value, percent: amount }
      : { proforma_id: drawdownProformaId.value, amount, basis: drawdownMode.value })
    invoice.value = r.invoice
    toast.success(t('invoice.advance_drawdown.applied'))
    invoicesApi.activity(r.invoice.id).then(a => { activity.value = a }).catch(() => {})
    // Modal zůstává otevřený, ať jde přidat další zálohu.
    await loadDrawdownCandidates()
  } catch (e) {
    setDrawdownError(e)
  } finally {
    drawdownSaving.value = false
  }
}

async function removeDrawdownOf(d: InvoiceAdvanceDrawdown) {
  if (!invoice.value || drawdownSaving.value) return
  if (!confirm(t('invoice.advance_drawdown.remove_one_confirm', { number: d.varsymbol || `#${d.proforma_id}` }))) return
  drawdownSaving.value = true
  drawdownError.value = ''
  try {
    invoice.value = await invoicesApi.removeAdvanceDrawdown(invoice.value.id, d.proforma_id)
    toast.success(t('invoice.advance_drawdown.removed'))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
    await loadDrawdownCandidates()
  } catch (e) {
    setDrawdownError(e)
  } finally {
    drawdownSaving.value = false
  }
}

async function removeDrawdown() {
  if (!invoice.value || busy.value !== null) return
  if (!confirm(t('invoice.advance_drawdown.remove_confirm'))) return
  busy.value = 'drawdown-remove'
  try {
    invoice.value = await invoicesApi.removeAdvanceDrawdown(invoice.value.id)
    toast.success(t('invoice.advance_drawdown.removed'))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busy.value = null
  }
}

async function convertToTaxDocument() {
  if (!invoice.value || busy.value !== null) return
  if (!confirm(t('invoice.convert_to_tax_document.confirm'))) return
  busy.value = 'convert-tax-doc'
  try {
    const r = await invoicesApi.convertToTaxDocument(invoice.value.id)
    toast.success(t('invoice.convert_to_tax_document.done'))
    router.push(`/invoices/${r.tax_document_ids[0] ?? r.proforma_id}`)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busy.value = null
  }
}

async function cloneInvoice() {
  if (!invoice.value) return
  if (!confirm(t('invoice.clone_confirm', { varsymbol: invoice.value.varsymbol || `#${invoice.value.id}` }))) return
  const incrementMonths = confirm(t('invoice.clone_increment_confirm'))
  busy.value = 'clone'
  try {
    const r = await invoicesApi.clone(invoice.value.id, { increment_month_in_descriptions: incrementMonths })
    if (!r?.draft_id) {
      toast.error( t('invoice.invalid_response'))
      return
    }
    router.push(`/invoices/${r.draft_id}/edit`)
  } catch (e: any) {
    toast.error( e?.response?.data?.error?.message || t('invoice.clone_failed'))
  } finally {
    busy.value = null
  }
}

function editIssued() {
  if (!invoice.value) return
  const ok = confirm(t('invoice.edit_issued_confirm', {
    varsymbol: invoice.value.varsymbol || '',
    sent: invoice.value.sent_at ? t('invoice.edit_issued_confirm_sent') : '',
  }))
  if (!ok) return
  router.push(`/invoices/${invoice.value.id}/edit?force=1`)
}

// Chrome/Edge: dialog Uložit jako ve složce, kam se naposledy ukládalo PDF této firmy
// (#104). Jinde (a když dialog nejde otevřít) PDF otevře v nové záložce jako dřív.
async function downloadPdf() {
  if (!invoice.value) return
  const inv = invoice.value
  try {
    const result = await savePdfToCompanyFolder(
      invoicesApi.pdfUrl(inv.id, true),
      pdfFileName(inv.varsymbol, `faktura-${inv.id}`),
      supplierStore.currentSupplierId,
    )
    if (result === 'saved') toast.success(t('common.pdf_saved_to_folder'))
    if (result !== 'unsupported') return
  } catch {
    toast.error(t('common.pdf_save_failed'))
    return
  }
  window.open(invoicesApi.pdfUrl(inv.id, true), '_blank')
}

// Telefon: PDF se sdílí přímo do aplikací (pošta, chat) přes Web Share API se souborem.
// Prohlížeč bez sdílení souborů dostane jen „Stáhnout PDF".
const canSharePdfFiles = (() => {
  if (typeof navigator === 'undefined' || typeof navigator.share !== 'function' || typeof navigator.canShare !== 'function') return false
  try {
    return navigator.canShare({ files: [new File([''], 'x.pdf', { type: 'application/pdf' })] })
  } catch {
    return false
  }
})()

async function sharePdf() {
  if (!invoice.value) return
  const inv = invoice.value
  try {
    const response = await fetch(invoicesApi.pdfUrl(inv.id, true), { credentials: 'same-origin' })
    if (!response.ok) throw new Error(`PDF download failed (${response.status})`)
    const file = new File([await response.blob()], pdfFileName(inv.varsymbol, `faktura-${inv.id}`), { type: 'application/pdf' })
    await navigator.share({ files: [file], title: file.name })
  } catch (e: unknown) {
    if ((e as { name?: string })?.name === 'AbortError') return
    toast.error(t('invoice.phone.share_failed'), { label: t('invoice.download_pdf'), handler: downloadPdf })
  }
}

function viewPdf() {
  if (!invoice.value) return
  window.open(invoicesApi.pdfUrl(invoice.value.id, false), '_blank', 'noopener')
}

// Tisk stejného PDF jako „Zobrazit PDF" bez odbočky do nové záložky (usePrintPdf).
// Selhání (stažení, načtení, tisk) nabídne v toastu běžné zobrazení PDF: nové okno
// se otevře až kliknutím, po asynchronním čekání by ho zastavil blokátor oken.
async function printInvoicePdf() {
  if (!invoice.value) return
  const id = invoice.value.id
  try {
    await printPdf(`/invoices/${id}/pdf`, invoicesApi.pdfUrl(id, false))
  } catch {
    toast.error(t('invoice.print_failed'), { label: t('invoice.view_pdf'), handler: viewPdf })
  }
}

// Tisk PPD/VPD z boxu úhrad za stejných podmínek jako „Tisk PDF" v pokladně: koncept
// PDF nemá (server ho odmítne) a GET /accounting/cash-documents/{id}/pdf chce právo `cash`.
function canPrintCashDocument(doc: InvoiceCashDocument): boolean {
  return doc.status !== 'draft' && auth.canRead('cash')
}

async function printCashDocument(doc: InvoiceCashDocument) {
  const viewUrl = cashApi.documentPdfUrl(doc.id)
  try {
    await printPdf(`/accounting/cash-documents/${doc.id}/pdf`, viewUrl)
  } catch {
    toast.error(t('invoice.print_failed'), { label: t('invoice.view_pdf'), handler: () => { window.open(viewUrl, '_blank', 'noopener') } })
  }
}

async function sendTest() {
  if (!invoice.value) return
  busy.value = 'send-test'
  try {
    const r = await invoicesApi.sendTest(invoice.value.id)
    toast.success( t('invoice.send_test_done', { recipients: r.sent_to.join(', ') }))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error( e?.response?.data?.error?.message || t('invoice.send_test_failed'))
  } finally {
    busy.value = null
  }
}

async function sendTestReminder() {
  if (!invoice.value) return
  busy.value = 'send-test-reminder'
  try {
    const r = await invoicesApi.sendTestReminder(invoice.value.id)
    toast.success( t('invoice.send_test_reminder_done', { recipients: r.sent_to.join(', '), days: r.days_overdue }))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error( e?.response?.data?.error?.message || t('invoice.send_test_reminder_failed'))
  } finally {
    busy.value = null
  }
}

// ─── Web faktura — trvalý veřejný odkaz (kopírovat / regenerovat / stav zobrazení) ───
async function openPublicLink() {
  if (!invoice.value) return
  publicLinkOpen.value = true
  publicLinkBusy.value = true
  publicLinkUrl.value = ''
  try {
    const r = await invoicesApi.publicLink(invoice.value.id)
    publicLinkUrl.value = r.url
    publicLinkViewedAt.value = r.public_viewed_at
    publicLinkPublishedAt.value = r.published_at ?? null
  } catch (e: any) {
    publicLinkOpen.value = false
    toast.error(e?.response?.data?.error?.message || t('invoice.public_link.load_failed'))
  } finally {
    publicLinkBusy.value = false
  }
}

async function copyPublicLink() {
  if (!publicLinkUrl.value) return
  try {
    await navigator.clipboard.writeText(publicLinkUrl.value)
    toast.success(t('invoice.public_link.copied'))
  } catch {
    toast.error(t('invoice.public_link.copy_failed'))
  }
}

async function publishPublicLink() {
  if (!invoice.value || isDraft.value || invoice.value.status === 'cancelled' || publicLinkBusy.value) return
  const id = invoice.value.id
  publicLinkBusy.value = true
  try {
    const result = await invoicesApi.publishPublicLink(id)
    if (invoice.value?.id !== id) return
    publicLinkUrl.value = result.url
    publicLinkViewedAt.value = result.public_viewed_at
    publicLinkPublishedAt.value = result.published_at
    toast.success(t('invoice.public_link.published'))
    invoicesApi.activity(id).then(a => { if (invoice.value?.id === id) activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.public_link.publish_failed'))
  } finally {
    publicLinkBusy.value = false
  }
}

async function regeneratePublicLink() {
  if (!invoice.value) return
  if (!confirm(t('invoice.public_link.regenerate_confirm'))) return
  publicLinkBusy.value = true
  try {
    const r = await invoicesApi.regeneratePublicLink(invoice.value.id)
    publicLinkUrl.value = r.url
    publicLinkViewedAt.value = null
    publicLinkPublishedAt.value = r.published_at ?? null
    invoice.value.public_viewed_at = null
    toast.success(t('invoice.public_link.regenerated'))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.public_link.regenerate_failed'))
  } finally {
    publicLinkBusy.value = false
  }
}

const isZeroInvoice = computed(() => !!invoice.value && zeroInvoice(invoice.value, invoice.value.amount_to_pay))
const hasNothingToPay = computed(() => invoice.value?.nothing_to_pay
  ?? (isZeroInvoice.value && Number(invoice.value?.paid_total ?? 0) === 0))
const invoiceStatus = computed(() => {
  const inv = invoice.value
  if (!inv) return ''
  if (inv.status === 'paid' && hasNothingToPay.value) return 'no_payment'
  return displayStatus(inv.status, inv.payment_status, inv.invoice_type)
})
function confirmZero(action: 'confirm_issue' | 'confirm_approval'): boolean {
  const amount = formatMoney(0, invoice.value?.currency)
  return confirm(t(`zeroInvoice.${action}`, { amount }) + '\n\n' + t('zeroInvoice.warning'))
}
const settledWithoutPaymentText = computed(() => hasNothingToPay.value
  ? t('zeroInvoice.nothing_to_pay')
  : t('invoice.payments.imported_without_details', { date: invoice.value?.paid_at ? formatDate(invoice.value.paid_at) : '—' }))
const canIssueDraft = computed(() => {
  if (!invoice.value) return false
  if (invoice.value.invoice_type === 'proforma') {
    return Number(invoice.value.amount_to_pay ?? 0) > 0
  }
  if (invoice.value.invoice_type === 'invoice' && hasAdvanceLink(invoice.value)) {
    return true
  }
  if (invoice.value.invoice_type !== 'invoice') return true
  if (Number(invoice.value.amount_to_pay ?? 0) > 0 || isZeroInvoice.value) return true
  // Faktura k vyplacení (zrcadlí backend InvoiceAmountPolicy::isAllowedRefundInvoice).
  return (supplierStore.currentSupplier?.allow_refund_invoices ?? false)
    && Number(invoice.value.amount_to_pay ?? 0) < 0
    && invoice.value.items.some(it => Math.round(Number(it.quantity) * Number(it.unit_price_without_vat) * 100) > 0)
})

const canSendTestReminder = computed(() =>
  invoice.value
  && invoice.value.invoice_type === 'invoice'
  && (invoice.value.payment_method ?? 'bank_transfer') === 'bank_transfer'
  && Number(invoice.value.amount_to_pay ?? 0) > 0
)

async function openSendModal() {
  if (!invoice.value) return
  // Příjemce vyřeší backend (RecipientResolver, #86) — kontakty klienta dle účelu
  // `documents` + e-maily zakázky; modal zobrazí provenanci a nechá vše upravit.
  // Fallback (chyba API): dosavadní lokální složení main + billing emails.
  sendNote.value = ''
  sendResolved.value = []
  sendCcText.value = ''
  sendBccText.value = ''
  sendCcBccVisible.value = false
  try {
    const r = await invoicesApi.recipients(invoice.value.id, 'documents')
    sendTo.value = r.to.join(', ')
    sendCcText.value = r.cc.join(', ')
    sendBccText.value = r.bcc.join(', ')
    sendCcBccVisible.value = r.cc.length > 0 || r.bcc.length > 0
    sendResolved.value = r.resolved
  } catch {
    const main = invoice.value.client_main_email || ''
    const billing = (invoice.value.project_billing_emails || []).map(b => b.email)
    sendTo.value = Array.from(new Set([main, ...billing].filter(Boolean))).join(', ')
  }
  sendOpen.value = true
}

/** Lidský popis zdroje příjemce pro chip v modalu (#86). */
function recipientSourceLabel(rr: { source: string; usage: string | null; label: string | null }): string {
  if (rr.source === 'contact') {
    const usage = rr.usage ? t(`client.email_contacts.usage.${rr.usage}`) : ''
    return rr.label ? `${t('invoice.send_source_contact')}: ${rr.label}` : `${t('invoice.send_source_contact')}: ${usage}`
  }
  if (rr.source === 'project') return t('invoice.send_source_project')
  if (rr.source === 'supplier') return t('invoice.send_source_supplier')
  return t('invoice.send_source_main')
}

async function send() {
  if (!invoice.value) return
  const recipients = sendTo.value.split(',').map(e => e.trim()).filter(Boolean)
  if (!recipients.length) {
    toast.error( t('invoice.recipients_required'))
    return
  }
  busy.value = 'send'
  try {
    const note = sendNote.value.trim()
    const cc = sendCcText.value.split(',').map(e => e.trim()).filter(Boolean)
    const bcc = sendBccText.value.split(',').map(e => e.trim()).filter(Boolean)
    const r = await invoicesApi.send(invoice.value.id, {
      to: recipients,
      ...(cc.length ? { cc } : {}),
      ...(bcc.length ? { bcc } : {}),
      ...(note ? { note } : {}),
    })
    sendOpen.value = false
    toast.success( t('invoice.send_done', { recipients: r.sent_to.join(', ') }))
    await load()
  } catch (e: any) {
    toast.error( e?.response?.data?.error?.message || t('invoice.send_failed'))
  } finally {
    busy.value = null
  }
}

const isDraft = computed(() => invoice.value?.status === 'draft')
const canPdf = computed(() => !!invoice.value && (!isDraft.value || invoice.value.items.length > 0))
const isProforma = computed(() => invoice.value?.invoice_type === 'proforma')
// Vystavený kalendář nenese pohledávku, úhrady ani zápis v deníku, ty jsou na dokladech splátek.
const isCalendar = computed(() => isCalendarType(invoice.value?.invoice_type))
const isRentCalendar = computed(() => invoice.value?.invoice_type === 'rent_calendar')
// Interní doklad splátky. Daňový doklad k její úhradě má calendar_id taky, ale dá se stornovat běžně.
const isCalendarInstalment = computed(() =>
  !!invoice.value?.calendar_id && ['invoice', 'proforma'].includes(invoice.value.invoice_type))
const calendarScheduleRows = computed(() =>
  hasPaymentSchedule(invoice.value?.invoice_type) ? invoice.value?.payment_schedule ?? [] : [])
// Dobropisovaná částka: koncept ani stornovaný dobropis fakturu nesnižují; součet jen v měně faktury.
const creditedTotal = computed(() => (invoice.value?.credit_notes ?? [])
  .filter(cn => cn.status !== 'draft' && cn.status !== 'cancelled' && cn.currency === invoice.value?.currency)
  .reduce((sum, cn) => sum + cn.total_with_vat, 0))
// Vyúčtovat lze i částečně uhrazenou proformu (#89) — odpočet pokryje přijaté platby.
const canIssueFinal = computed(() => isProforma.value
  && (invoice.value?.status === 'paid' || Number(invoice.value?.paid_total ?? 0) > 0)
  && !invoice.value?.final_invoice)
const isIssued = computed(() => invoice.value && ['issued', 'sent', 'reminded'].includes(invoice.value.status))
// Úprava už vystaveného dokladu (?force=1): správce nebo role s právem invoices.edit_issued,
// stejně jako RequestAuthorization::canEditIssuedInvoice na serveru.
const canAdminEdit = computed(() =>
  (isAdmin.value || auth.canWrite('invoices.edit_issued'))
  && !isDraft.value && invoice.value?.invoice_type !== 'cancellation')
// Odečíst zálohu i na vystavené faktuře: server ji přeúčtuje, proto stejné právo jako
// RequestAuthorization::canRepostIssuedInvoice (úprava vystavené faktury + zaúčtování).
const canDrawdownIssued = computed(() => !!invoice.value && invoice.value.invoice_type === 'invoice'
  && ['issued', 'sent', 'reminded', 'paid'].includes(invoice.value.status)
  && (isAdmin.value || (auth.canWrite('invoices.edit_issued') && auth.canWrite('accounting.journal.post'))))
const hasPositiveAmountToPay = computed(() => {
  if (!invoice.value) return false
  if (invoice.value.invoice_type === 'cancellation') return false
  if (!['invoice', 'proforma'].includes(invoice.value.invoice_type)) return true
  return Number(invoice.value.amount_to_pay ?? 0) > 0
})
// Zrcadlí backend InvoiceAmountPolicy::canBeMarkedPaid(): finální daňový doklad
// k zaplacené proformě má amount_to_pay = 0 (záloha pokryla celek), přesto je
// legitimní ho označit za zaplacený — inkaso (kasová metoda) se totiž do
// cash-flow/limitu paušální daně promítá až přes finální doklad, ne přes proformu.
const canMarkPaid = computed(() => {
  if (!invoice.value) return false
  if (invoice.value.invoice_type === 'invoice' && invoice.value.parent_invoice_id) return true
  return hasPositiveAmountToPay.value || hasNothingToPay.value
})
// Doklad k vyplacení (zrcadlí backend RefundDocument::isOpenRefund): jen se zapnutým
// vyplácením přeplatků u firmy, jinak dobropis zůstává u dosavadního „Uhradit".
const isOpenRefund = computed(() => {
  const inv = invoice.value
  return !!inv && (supplierStore.currentSupplier?.allow_refund_invoices ?? false)
    && ['invoice', 'credit_note'].includes(inv.invoice_type)
    && (inv.invoice_type === 'credit_note' || !inv.parent_invoice_id)
    && ['issued', 'sent', 'reminded'].includes(inv.status)
    && Number(inv.amount_to_pay ?? 0) < 0
})
const refundDialogOpen = ref(false)
// Zápočet dobropisu (issue #140): dobropis s opravovanou fakturou, nebo faktura,
// které už dobropis snížil „Zbývá uhradit". Jinde se nic nenačítá.
const hasCreditNoteOffsetContext = computed(() => {
  const inv = invoice.value
  if (!inv) return false
  // Dobropis i bez vazby: zápočet podle dohody jde i proti jiné faktuře téhož odběratele.
  if (inv.invoice_type === 'credit_note') return true
  return inv.invoice_type === 'invoice' && payments.value.some(p => p.source === 'credit_note')
})

/** Vrácení k dobropisu s evidovanými tržbami opravované faktury: způsob vrácení rozhoduje o záporné tržbě EET. */
const eetRefundInfo = ref<EetCreditNoteRefundInfo | null>(null)
function onEetRefundDone(updated: Invoice) {
  invoice.value = updated
  eetRefresh.value++
  toast.success(t('refundPayment.marked_refunded'))
}
async function markRefunded() {
  if (!invoice.value) return
  if (invoice.value.invoice_type === 'credit_note' && invoice.value.parent_invoice_id && eet.enabled.value) {
    try {
      const summary = await eetApi.invoiceSummary(invoice.value.id)
      if (summary.refund && Number(summary.refund.evidenced.remaining_czk) > 0) {
        eetRefundInfo.value = summary.refund
        return
      }
    } catch {
      // Bez souhrnu EET pokračuje původní cesta; server sám odmítne vrácení bez okolností.
    }
  }
  if (!window.confirm(t('refundPayment.mark_refunded_confirm', { varsymbol: invoice.value.varsymbol || '' }))) return
  busy.value = 'mark-refunded'
  try {
    invoice.value = await invoicesApi.markPaid(invoice.value.id, appIsoDate())
    toast.success(t('refundPayment.marked_refunded'))
  } catch (e) {
    toast.error(apiErrorMessage(e, t('invoice.operation_failed')))
  } finally {
    busy.value = null
  }
}
const canCancel = computed(() => invoice.value && ['issued', 'sent', 'reminded', 'paid'].includes(invoice.value.status)
  && invoice.value.invoice_type !== 'cancellation')
// Dobropisu nelze vystavit další dobropis — v modalu skryjeme tu volbu.
const isCreditNoteSource = computed(() => invoice.value?.invoice_type === 'credit_note')
// Cancellation = interní storno doklad, nikdy se neposílá klientovi (na rozdíl od dobropisu)
const canSendEmail = computed(() =>
  invoice.value
  && ['issued', 'sent', 'reminded', 'paid'].includes(invoice.value.status)
  && invoice.value.invoice_type !== 'cancellation'
)
const canSendTest = computed(() => invoice.value && invoice.value.invoice_type !== 'cancellation')

// Upomínka — jen pro běžnou fakturu (ne proforma/dobropis/storno) ve stavu issued/sent/reminded,
// po splatnosti a placenou bankovním převodem (kartové/hotovostní úhrady se neupomínají).
const canSendReminder = computed(() => {
  if (!invoice.value) return false
  if (invoice.value.invoice_type !== 'invoice') return false
  if (!['issued', 'sent', 'reminded'].includes(invoice.value.status)) return false
  if ((invoice.value.payment_method ?? 'bank_transfer') !== 'bank_transfer') return false
  if (Number(invoice.value.amount_to_pay ?? 0) <= 0) return false
  return overdueDays(invoice.value.due_date) > 0
})

const daysOverdue = computed(() => {
  if (!invoice.value) return 0
  return overdueDays(invoice.value.due_date)
})

// #86 — příjemci upomínky z resolveru (kontakty s účelem `reminders`, fallback documents/main).
const reminderResolved = ref<Array<{ email: string; recipient: 'to' | 'cc' | 'bcc'; source: 'contact' | 'project' | 'main_email'; usage: string | null; label: string | null }>>([])

// #60 — příjemci upomínky editovatelní jako u odeslání faktury (další člověk bez
// zásahu do kontaktů klienta).
const reminderTo = ref('')
const reminderCcText = ref('')
const reminderBccText = ref('')
const reminderCcBccVisible = ref(false)

async function openReminderModal() {
  if (!invoice.value) return
  reminderResolved.value = []
  reminderCcText.value = ''
  reminderBccText.value = ''
  reminderCcBccVisible.value = false
  try {
    const r = await invoicesApi.recipients(invoice.value.id, 'reminders')
    reminderTo.value = r.to.join(', ')
    reminderCcText.value = r.cc.join(', ')
    reminderBccText.value = r.bcc.join(', ')
    reminderCcBccVisible.value = r.cc.length > 0 || r.bcc.length > 0
    reminderResolved.value = r.resolved
  } catch {
    const main = invoice.value.client_main_email || ''
    const billing = (invoice.value.project_billing_emails || []).map(b => b.email)
    reminderTo.value = Array.from(new Set([main, ...billing].filter(Boolean))).join(', ')
  }
  reminderOpen.value = true
}

async function sendReminder() {
  if (!invoice.value) return
  const to = reminderTo.value.split(',').map(e => e.trim()).filter(Boolean)
  if (!to.length) {
    toast.error(t('invoice.recipients_required'))
    return
  }
  busy.value = 'reminder'
  try {
    const cc = reminderCcText.value.split(',').map(e => e.trim()).filter(Boolean)
    const bcc = reminderBccText.value.split(',').map(e => e.trim()).filter(Boolean)
    const r = await invoicesApi.sendReminder(invoice.value.id, {
      to,
      ...(cc.length ? { cc } : {}),
      ...(bcc.length ? { bcc } : {}),
    })
    invoice.value = r.invoice
    reminderOpen.value = false
    toast.success( t('invoice.reminder_sent_ok', { recipients: r.sent_to.join(', '), days: r.days_overdue }))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error( e?.response?.data?.error?.message || t('invoice.reminder_failed'))
  } finally {
    busy.value = null
  }
}

// Penalizace — úrok z prodlení (NV č. 351/2013 Sb.)
const canCreatePenalty = computed(() => {
  if (!invoice.value) return false
  if (invoice.value.invoice_type !== 'invoice') return false
  if (!['issued', 'sent', 'reminded'].includes(invoice.value.status)) return false
  if (Number(invoice.value.amount_to_pay ?? 0) <= 0) return false
  return daysOverdue.value > 0
})

const penaltyOpen = ref(false)
const penaltyPreview = ref<PenaltyPreview | null>(null)

async function openPenaltyModal() {
  if (!invoice.value) return
  penaltyPreview.value = null
  busy.value = 'penalty-preview'
  try {
    penaltyPreview.value = await invoicesApi.penaltyPreview(invoice.value.id)
    penaltyOpen.value = true
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    busy.value = null
  }
}

async function createPenalty() {
  if (!invoice.value) return
  busy.value = 'penalty'
  try {
    const created = await invoicesApi.createPenalty(invoice.value.id)
    penaltyOpen.value = false
    toast.success(t('invoice.penalty.created'))
    router.push(`/invoices/${created.id}`)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    busy.value = null
  }
}

// ───── Schvalování výkazu zákazníkem ─────────────────────────────────
const requiresApproval = computed(() =>
  !!invoice.value?.project_requires_approval && !!workReport.value
)
const approvalStatus = computed(() => invoice.value?.approval_status ?? 'none')
const canRequestApproval = computed(() =>
  requiresApproval.value && invoice.value?.status === 'draft' && canIssueDraft.value
)
const approvalTokenExpired = computed(() => {
  if (approvalStatus.value !== 'requested') return false
  const exp = invoice.value?.approval_token_expires_at
  if (!exp) return false
  return new Date(exp) < new Date()
})
const approvalBadgeClass = computed(() => {
  if (approvalTokenExpired.value) return 'bg-warning-50 text-warning-600'
  switch (approvalStatus.value) {
    case 'requested': return 'bg-primary-100 text-primary-700'
    case 'approved':  return 'bg-success-50 text-success-600'
    case 'rejected':  return 'bg-danger-50 text-danger-500'
    default:          return 'bg-neutral-100 text-neutral-600'
  }
})

async function requestApproval() {
  if (!invoice.value) return
  if (isZeroInvoice.value ? !confirmZero('confirm_approval') : !confirm(t('invoice.approval.request_confirm'))) return
  busy.value = 'approval-request'
  try {
    const r = isZeroInvoice.value
      ? await invoicesApi.requestApproval(invoice.value.id, { confirm_zero_invoice: true })
      : await invoicesApi.requestApproval(invoice.value.id)
    invoice.value = r.invoice
    toast.success(t('invoice.approval.request_sent', { recipients: r.sent_to.join(', ') }))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.approval.request_failed'))
  } finally {
    busy.value = null
  }
}

async function requestApprovalTest() {
  if (!invoice.value) return
  busy.value = 'approval-test'
  try {
    const r = await invoicesApi.requestApprovalTest(invoice.value.id)
    toast.success(t('invoice.approval.test_sent', { recipients: r.sent_to.join(', ') }))
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.approval.test_failed'))
  } finally {
    busy.value = null
  }
}

function openApprovalStatusModal() {
  if (!invoice.value) return
  approvalStatusDraft.value = invoice.value.approval_status
  approvalRejectReason.value = invoice.value.approval_rejection_reason || ''
  approvalStatusOpen.value = true
}

async function updateApprovalStatus() {
  if (!invoice.value) return
  if (approvalStatusDraft.value === 'rejected' && !approvalRejectReason.value.trim()) {
    toast.error(t('invoice.approval.reason_required'))
    return
  }
  const approveZero = approvalStatusDraft.value === 'approved' && invoice.value.status === 'draft' && isZeroInvoice.value
  if (approveZero && !confirmZero('confirm_approval')) return
  busy.value = 'approval-status'
  try {
    // approved: komentář volitelný, rejected: reason povinný, none: nic neposílat (reset)
    const text = approvalStatusDraft.value === 'none'
      ? undefined
      : (approvalRejectReason.value.trim() || undefined)
    const r = await invoicesApi.updateApprovalStatus(
      invoice.value.id,
      approvalStatusDraft.value,
      text,
      approveZero ? { confirm_zero_invoice: true } : undefined,
    )
    invoice.value = r.invoice
    approvalStatusOpen.value = false
    if (r.auto_send_error) {
      toast.error(t('invoice.approval.auto_send_failed', { error: r.auto_send_error }))
    } else if (r.auto_send && r.auto_send.sent_to.length > 0) {
      toast.success(t('invoice.approval.approved_and_sent', { recipients: r.auto_send.sent_to.join(', ') }))
    } else {
      toast.success(t('invoice.approval.status_updated'))
    }
    invoicesApi.activity(invoice.value.id).then(a => { activity.value = a }).catch(() => {})
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('invoice.approval.status_update_failed'))
  } finally {
    busy.value = null
  }
}

// Doklad převzatý z počátečních stavů: částku nese otevírací zápis, vlastní zápis nemá.
const openingBalance = useOpeningBalanceDocument({
  api: { get: invoicesApi.openingBalance, mark: invoicesApi.markOpeningBalance, unmark: invoicesApi.unmarkOpeningBalance },
  agenda: 'invoices',
  enabled: () => isDoubleEntry.value && !!invoice.value && invoice.value.status !== 'draft',
  onChanged: () => load(),
})
const canMarkOpeningBalance = computed(() => !!invoice.value && openingBalance.canManage.value
  && !openingBalance.inOpening.value && invoice.value.status !== 'cancelled'
  && !invoice.value.locked?.journal_entry_id && !lockedForMe.value)
const canUnmarkOpeningBalance = computed(() => openingBalance.canManage.value && openingBalance.inOpening.value)

// Zaúčtování do deníku (podvojné účetnictví). BE je idempotentní (source_type+source_id),
// po úspěchu přenačteme detail (booked_at → badge „Zaúčtováno" + proklik do deníku).
const canPostToJournal = computed(() =>
  !!invoice.value
  && isDoubleEntry.value
  && !invoice.value.nothing_to_post
  && !openingBalance.inOpening.value
  && !invoice.value.locked?.journal_entry_id
  && !invoice.value.other_item_id
  && invoice.value.status !== 'draft'
  && invoice.value.status !== 'cancelled'
  && auth.canWrite('invoices'))

// Doklad označený jako zaúčtovaný (booked_at), ke kterému v deníku zápis není - typicky
// po převodu z jiného programu, kde doklad zaúčtovaný nebyl. Zaúčtování zůstává dostupné.
// Vystavená faktura prodeje, jejíž karta majetku zůstala v užívání (zavřené období, chybějící
// odpis). Hláška po vystavení zmizí a faktura vystavená automaticky ji neukáže vůbec.
const openAssetCards = computed(() => {
  const inv = invoice.value
  if (!inv || inv.invoice_type !== 'invoice' || ['draft', 'cancelled'].includes(inv.status)) return []
  return (inv.items ?? []).filter(item => item.asset_status === 'in_use' || item.small_asset_status === 'in_use')
})
const bookedWithoutEntry = computed(() => canPostToJournal.value && !!invoice.value?.booked_at
  && ['invoice', 'credit_note', 'tax_document', 'penalty'].includes(invoice.value.invoice_type))

async function postToJournal() {
  if (!invoice.value || !canPostToJournal.value) return
  if (!confirm(t('common.post_document_confirm'))) return
  busy.value = 'post'
  try {
    const posted = await accountingApi.postInvoice(invoice.value.id)
    await load()
    if (posted._warnings?.includes('entry_date_outside_document_year')) {
      toast.warning(t('accounting.posting_warnings.entry_date_outside_document_year'))
    } else {
      toast.success(t('common.post_document_success'))
    }
  } catch (e: any) {
    postingErrorToast(e)
  } finally {
    busy.value = null
  }
}

const postingRuleOpen = ref(false)

watch(() => route.query.eet, (v) => {
  if (v !== 'accept' && v !== 'qr') return
  pendingEet.value = v
  const { eet: _drop, ...rest } = route.query
  void router.replace({ query: rest })
}, { immediate: true })

/** Platbu lze přijmout u vystavené faktury se zbývající částkou a při aktivní EET. */
const eetPayAvailable = computed(() =>
  eet.canAccept.value && paymentsRelevant() && !!isIssued.value
  && remainingToPay.value > 0 && !lockedForMe.value)

watch([pendingEet, eetPayAvailable, () => eet.loaded.value], () => {
  if (!pendingEet.value || !eet.loaded.value || !invoice.value || isDraft.value) return
  if (eetPayAvailable.value) {
    if (pendingEet.value === 'qr') eetQrOpen.value = true
    else eetAcceptOpen.value = true
  }
  pendingEet.value = null
})

function onEetPaymentDone() {
  eetRefresh.value++
  loadPayments()
  invoicesApi.get(invoice.value!.id).then(inv => { invoice.value = inv }).catch(() => {})
}
function closeEetDialogs() {
  const changed = eetAcceptOpen.value || eetQrOpen.value
  eetAcceptOpen.value = false
  eetQrOpen.value = false
  if (changed) onEetPaymentDone()
}
/** Starý endpoint bez kontextu platby při aktivní EET vrací 422; nabídneme nový dialog. */
function handleEetContextRequired(e: unknown): boolean {
  if (apiErrorCode(e) !== 'eet_context_required') return false
  toast.info(t('eet.invoice.context_required'))
  markPaidOpen.value = false
  partialOpen.value = false
  if (eetPayAvailable.value) eetAcceptOpen.value = true
  return true
}
function eetHistoryMessage(e: unknown): string | null {
  return apiErrorCode(e) === 'eet_history_exists' ? t('eet.invoice.history_exists') : null
}

// ─── Lišta akcí (sdílená ActionBar) — primary se mění dle lifecyclu dokladu ───
// Pravidlo „1 primární akce": je-li doklad po splatnosti, primární = Upomínka a Uhradit klesá
// na sekundární; jinak je primární Uhradit.
// Vystavený kalendář jde jen poslat, vytisknout a celý stornovat; zbytek se děje na splátkách.
const ISSUED_CALENDAR_ACTIONS = new Set(['send', 'send-test', 'view-pdf', 'print', 'pdf', 'cancel', 'client'])
const CONSUMER_SALE_ACTIONS = new Set([
  'ask-assistant', 'view-pdf', 'print', 'pdf', 'public-link', 'post', 'journal', 'posting-rule', 'wr', 'bank-match',
])
// Doklady splátek odběratel nedostává (PDF je kalendář) a rozpisu na vytištěném kalendáři se
// nesmí rozejít: žádná úprava, kopie ani odeslání. Úhrady, upomínky a dobropis zůstávají.
const CALENDAR_DOCUMENT_HIDDEN_ACTIONS = new Set([
  'send', 'send-test', 'edit', 'edit-admin', 'clone', 'public-link', 'approval', 'approval-test',
  'recurring-from', 'rebuild-snapshots', 'uncancel', 'delete-cancelled',
])
const { entry: assistantEntry, canAsk: canAskAssistant, open: openAssistant, close: closeAssistant } = useAssistantEntry()

const invoiceActions = computed<ActionItem[]>(() => {
  const inv = invoice.value
  if (!inv) return []
  const w = auth.canWrite('invoices')
  const canIssue = auth.canWrite('invoices.issue')
  const canSend = auth.canWrite('invoices.send')
  const canRemind = auth.canWrite('invoices.reminder')
  const canMarkPaidPermission = auth.canWrite('invoices.mark_paid')
  const canCancelPermission = auth.canWrite('invoices.cancel')
  const canClonePermission = auth.canWrite('invoices.clone')
  const canDeletePermission = auth.canWrite('invoices.delete')
  const canApprovalPermission = auth.canWrite('invoices.approval')
  const b = busy.value !== null
  const approvalPending = requiresApproval.value && approvalStatus.value !== 'approved'
  const firstSend = (inv.invoice_type === 'invoice' || isProforma.value) && !inv.sent_at && canSend && !inv.calendar_id
    && (inv.status === 'issued' || inv.status === 'paid')
  const markPaidPrimary = !canSendReminder.value
  const groups = documentActionGroups(t)
  const actions: ActionItem[] = [
    { key: 'ask-assistant', label: t('accounting.ai_assistant.context.document'), icon: 'help', tier: 'overflow', group: groups.accounting, variant: 'primary',
      show: canAskAssistant.value, run: () => openAssistant({ kind: 'invoice', id: inv.id, as_of: inv.tax_date || inv.issue_date,
        currency: inv.currency || undefined, intent: 'explain_document' }, inv.varsymbol || undefined) },
    // ── Upravit: vždy první sekundární akce, ať je v hlavičce hned vedle hlavního kroku ──
    { key: 'edit', label: t('common.edit'), icon: 'edit', tier: 'secondary', variant: 'success',
      show: isDraft.value && w && !lockedForMe.value, to: `/invoices/${inv.id}/edit` },
    { key: 'edit-admin', label: t('invoice.edit_admin'), icon: 'edit', tier: 'secondary', variant: 'warning',
      show: canAdminEdit.value, disabled: b, run: editIssued },
    // ── primary (1 dle stavu) ──
    { key: 'issue', label: t('invoice.issue'), icon: 'check', tier: 'primary', variant: 'primary',
      show: isDraft.value && canIssueDraft.value && canIssue && !lockedForMe.value,
      disabled: b || approvalPending, loading: busy.value === 'issue',
      title: approvalPending ? (t('invoice.approval.issue_blocked') as string) : undefined,
      run: issue },
    { key: 'issue-final', label: t('invoice.issue_final'), icon: 'doc', tier: 'primary', variant: 'primary',
      show: canIssueFinal.value && canIssue, disabled: b, loading: busy.value === 'issue-final', run: issueFinalFromProforma },
    { key: 'mark-paid', label: t(hasNothingToPay.value ? 'zeroInvoice.resolve' : 'invoice.mark_paid'), icon: 'checkCircle',
      tier: markPaidPrimary ? 'primary' : 'secondary', group: groups.payments, variant: 'success',
      show: isIssued.value && canMarkPaid.value && canMarkPaidPermission && !lockedForMe.value && !isOpenRefund.value && !eetPayAvailable.value, disabled: b, run: openMarkPaid },
    { key: 'eet-accept', label: t('eet.pay.action'), icon: 'checkCircle',
      tier: markPaidPrimary ? 'primary' : 'secondary', group: groups.payments, variant: 'success',
      show: eetPayAvailable.value && !isOpenRefund.value, disabled: b, run: () => { eetAcceptOpen.value = true } },
    { key: 'eet-qr', label: t('eet.qr.action'), icon: 'qr', tier: 'secondary', group: groups.payments, variant: 'success',
      show: eetPayAvailable.value && !isOpenRefund.value && (invoice.value?.currency ?? 'CZK') === 'CZK', disabled: b, run: () => { eetQrOpen.value = true } },
    { key: 'refund', label: t('refundPayment.action'), icon: 'upload', tier: 'primary', variant: 'primary',
      show: isOpenRefund.value && inv.payment_method !== 'cash' && auth.canRead('purchase_invoices.payment_orders'),
      disabled: b, run: () => { refundDialogOpen.value = true } },
    { key: 'reminder', label: t('invoice.send_reminder'), icon: 'bell', tier: 'primary', variant: 'warning',
      show: canSendReminder.value && canRemind, disabled: b,
      title: t('invoice.reminder_tooltip', { days: daysOverdue.value }) as string, run: openReminderModal },
    // ── secondary ── Odeslání klientovi hned za úhradou, ať je v hlavičce vidět vedle hlavního kroku.
    // Skupina určuje, kam akce spadne v „…“, když se do hlavičky nevejde.
    { key: 'send', label: t('invoice.send_to_client'), icon: 'send',
      tier: firstSend && isPhone.value ? 'primary' : 'secondary', group: groups.communication, variant: 'primary',
      show: canSendEmail.value && canSend, disabled: b, run: openSendModal },
    { key: 'bank-match', label: t('bank.invoice_match.action'), icon: 'link', tier: 'secondary', group: groups.payments, variant: 'success',
      show: canMatchBankPayment.value, disabled: b, run: openBankMatch },
    { key: 'approval', label: t('invoice.approval.send_request'), icon: 'send', tier: 'secondary', group: groups.communication, variant: 'primary',
      show: canRequestApproval.value && canApprovalPermission, disabled: b, loading: busy.value === 'approval-request', run: requestApproval },
    { key: 'partial', label: t('invoice.partial_payment'), icon: 'coin', tier: 'secondary', group: groups.payments, variant: 'warning',
      show: canPartialPayment.value && !eetPayAvailable.value, disabled: b, run: () => openPartialPayment() },
    { key: 'paid-without-retention', label: t('invoice.retention.pay_without'), icon: 'checkCircle', tier: 'secondary', group: groups.payments, variant: 'success',
      show: canPayWithoutRetention.value && !eetPayAvailable.value, disabled: b, run: openPayWithoutRetention },
    { key: 'retention-due', label: t('invoice.retention.set_due_action'), icon: 'calendar', tier: 'overflow', group: groups.payments, variant: 'neutral',
      show: canSetRetention.value, disabled: b, run: openRetentionDialog },
    // Vzájemný zápočet s partnerem: stránka Zápočty předvyplněná odběratelem a touto fakturou.
    { key: 'mutual-offset', label: t('accounting.offsets.mutual_offset_action'), icon: 'swap', tier: 'secondary', group: groups.payments, variant: 'primary',
      show: isDoubleEntry.value && auth.canWrite('accounting.offsets') && isIssued.value && inv.invoice_type === 'invoice'
        && (inv.currency ?? 'CZK') === 'CZK' && Number(inv.amount_to_pay ?? 0) - Number(inv.paid_total ?? 0) > 0.005,
      to: offsetRoute(Number(inv.client_id), [{ doc_type: 'invoice', doc_id: inv.id, amount: null }]) },
    { key: 'advance-drawdown', label: t('invoice.advance_drawdown.action'), icon: 'coin', tier: 'secondary', group: groups.payments, variant: 'warning',
      show: ((isDraft.value && inv.invoice_type === 'invoice' && w) || canDrawdownIssued.value) && !lockedForMe.value, disabled: b,
      title: t(isDraft.value ? 'invoice.advance_drawdown.tooltip' : 'invoice.advance_drawdown.tooltip_issued') as string, run: openDrawdownModal },
    { key: 'wr', label: t('invoice.wr_btn'), icon: 'chart', tier: 'secondary', variant: 'primary',
      show: isDraft.value && inv.invoice_type !== 'tax_document' && w && !lockedForMe.value,
      title: t('invoice.wr_btn') as string, run: () => { wrModalOpen.value = true } },
    // ── zaúčtování (podvojné účetnictví) — sekundární, ať nekoliduje s primární
    // platební/upomínkovou akcí (pravidlo „1 primární akce dle stavu" výše) ──
    { key: 'other-item-link', label: t('invoice.other_item_link.action'), icon: 'link', tier: 'secondary', group: groups.accounting, variant: 'primary',
      show: canOfferOtherItemLink.value, disabled: b,
      title: t('invoice.other_item_link.action_tooltip') as string, run: () => { void otherItemLinkRef.value?.open() } },
    { key: 'post', label: t('common.post_document'), icon: 'clipboardCheck', tier: 'secondary', group: groups.accounting, variant: 'primary',
      show: canPostToJournal.value, disabled: b, loading: busy.value === 'post', run: postToJournal },
    { key: 'journal', label: t('common.view_in_journal'), icon: 'chart', tier: 'secondary', group: groups.accounting, variant: 'neutral',
      show: isDoubleEntry.value && auth.canRead('accounting') && !!inv.locked?.journal_entry_id,
      to: { name: 'accounting-journal', query: { source_type: 'invoice', source_id: String(inv.id) } } },
    { key: 'client-from-card', label: t('client.partner_identity.take_client_menu'), icon: 'user', tier: 'secondary', group: groups.accounting, variant: 'warning',
      show: canTakeClientFromCard.value, disabled: b || !!clientFromCardBlocked.value,
      disabledReason: clientFromCardBlocked.value ?? undefined, run: () => { partnerFromCardOpen.value = true } },
    // ── nabídka „…“ po skupinách: Platby a párování ──
    { key: 'link-tax-document', label: t('invoice.tax_document_advance.link_tax_document'), icon: 'link', tier: 'overflow', group: groups.payments, variant: 'primary',
      show: isProforma.value && hasIssuedFinalInvoice.value && canLinkTaxDocumentAdvance.value && advanceTaxDocuments.value.length === 0,
      disabled: b || linkingAdvance.value, run: () => openPairModal('tax-document') },
    { key: 'advance-drawdown-remove', label: t('invoice.advance_drawdown.remove'), icon: 'uturn', tier: 'overflow', group: groups.payments, variant: 'neutral',
      show: isDraft.value && inv.invoice_type === 'invoice' && (inv.parent_invoice?.invoice_type === 'proforma' || drawdownList.value.length > 0)
        && w && !lockedForMe.value,
      disabled: b, loading: busy.value === 'drawdown-remove', run: removeDrawdown },
    { key: 'mark-refunded', label: t('refundPayment.mark_refunded'), icon: 'checkCircle', tier: 'overflow', group: groups.payments, variant: 'success',
      show: isOpenRefund.value && canMarkPaidPermission, disabled: b, loading: busy.value === 'mark-refunded', run: markRefunded },
    // Koncept vyúčtovací faktury po úhradě zálohy → daňový doklad k přijaté platbě
    // (záloha na plnění, které ještě nenastalo). Route vyžaduje invoices.delete
    // (koncept zmizí), akce navíc invoices.mark_paid.
    { key: 'convert-tax-doc', label: t('invoice.convert_to_tax_document.action'), icon: 'swap', tier: 'overflow', group: groups.payments, variant: 'warning',
      show: isDraft.value && inv.invoice_type === 'invoice' && inv.parent_invoice?.invoice_type === 'proforma'
        && documentSupplierIsVatPayer.value && !inv.reverse_charge && canDeletePermission && canMarkPaidPermission && !lockedForMe.value,
      disabled: b, loading: busy.value === 'convert-tax-doc', run: convertToTaxDocument },
    // ── Komunikace (konverzace se zprávami doplní messageActions na konci pole) ──
    { key: 'client', label: t('invoice.client_detail'), icon: 'user', tier: 'overflow', group: groups.communication, variant: 'neutral',
      to: `/clients/${inv.client_id}` },
    { key: 'send-test', label: t('invoice.send_test'), icon: 'send', tier: 'overflow', group: groups.communication, variant: 'primary',
      show: canSendTest.value, disabled: b, loading: busy.value === 'send-test', run: sendTest },
    { key: 'approval-test', label: t('invoice.approval.test_send'), icon: 'send', tier: 'overflow', group: groups.communication, variant: 'primary',
      show: requiresApproval.value, disabled: b, loading: busy.value === 'approval-test', run: requestApprovalTest },
    { key: 'send-test-reminder', label: t('invoice.send_test_reminder'), icon: 'bell', tier: 'overflow', group: groups.communication, variant: 'warning',
      show: canSendTestReminder.value, disabled: b, loading: busy.value === 'send-test-reminder', run: sendTestReminder },
    // ── Účetnictví ──
    { key: 'posting-rule', label: t('accounting.template.create_posting_rule'), icon: 'doc', tier: 'overflow', group: groups.accounting, variant: 'neutral',
      show: isDoubleEntry.value && auth.canWrite('bank.rules'), run: () => { postingRuleOpen.value = true } },
    // ── Doklady a export ──
    { key: 'view-pdf', label: t('invoice.view_pdf'), icon: 'eye', tier: 'overflow', group: groups.documents, variant: 'neutral',
      show: !isDraft.value || inv.items.length > 0, run: viewPdf },
    { key: 'print', label: t('invoice.print'), icon: 'printer', tier: 'overflow', group: groups.documents, variant: 'neutral',
      show: !isDraft.value || inv.items.length > 0, run: printInvoicePdf },
    { key: 'pdf', label: t('invoice.download_pdf'), icon: 'doc', tier: 'overflow', group: groups.documents, variant: 'neutral',
      show: !isDraft.value || inv.items.length > 0,
      title: invoiceWillBeSigned.value ? (t('invoice.download_pdf_tooltip_signed') as string) : undefined,
      run: downloadPdf },
    { key: 'isdoc', label: t('invoice.download_isdoc'), icon: 'download', tier: 'overflow', group: groups.documents, variant: 'neutral',
      show: !isDraft.value && inv.status !== 'cancelled',
      href: invoicesApi.isdocUrl(inv.id), download: true },
    { key: 'public-link', label: t('invoice.public_link.btn'), icon: 'link', tier: 'overflow', group: groups.documents, variant: 'primary',
      show: !isDraft.value && w && auth.invoicePublicLinksEnabled, disabled: b,
      title: t('invoice.public_link.btn_title') as string, run: openPublicLink },
    // ── Vytvořit ──
    { key: 'clone', label: t('invoice.clone'), icon: 'copy', tier: 'overflow', group: groups.create, variant: 'primary',
      show: !isDraft.value && !['cancellation', 'credit_note'].includes(inv.invoice_type) && canClonePermission,
      disabled: b, loading: busy.value === 'clone', run: cloneInvoice },
    { key: 'penalty', label: t('invoice.penalty.action'), icon: 'coin', tier: 'overflow', group: groups.create, variant: 'warning',
      show: canCreatePenalty.value && w, disabled: b, loading: busy.value === 'penalty-preview',
      title: t('invoice.penalty.tooltip', { days: daysOverdue.value }) as string, run: openPenaltyModal },
    { key: 'recurring-from', label: t('recurring.create_from_invoice'), icon: 'cycle', tier: 'overflow', group: groups.create, variant: 'primary',
      show: inv.invoice_type === 'invoice' && !inv.recurring_template_id,
      to: { name: 'recurring-new', query: { from_invoice: inv.id } } },
    // ── Pokročilé (sbalené): vzácné a správcovské zásahy ──
    { key: 'unmark-paid', label: t('invoice.unmark_paid'), icon: 'uturn', tier: 'advanced', variant: 'warning',
      show: isAdmin.value && inv.status === 'paid' && !hasNothingToPay.value && inv.invoice_type !== 'cancellation', disabled: b, loading: busy.value === 'unmark-paid', run: unmarkPaid },
    { key: 'rebuild-snapshots', label: t('invoice.rebuild_snapshots'), icon: 'cycle', tier: 'advanced', variant: 'warning',
      show: isAdmin.value && !isDraft.value && inv.status !== 'cancelled',
      disabled: b, loading: busy.value === 'rebuild-snapshots', run: rebuildSnapshots },
    { key: 'opening-balance-mark', label: t('accounting.opening_balance_document.mark'), icon: 'archive', tier: 'advanced', variant: 'warning',
      show: canMarkOpeningBalance.value, disabled: b || openingBalance.busy.value,
      title: t('accounting.opening_balance_document.mark_tooltip') as string, run: () => { openingBalance.confirming.value = 'mark' } },
    { key: 'opening-balance-unmark', label: t('accounting.opening_balance_document.unmark'), icon: 'uturn', tier: 'advanced', variant: 'neutral',
      show: canUnmarkOpeningBalance.value, disabled: b || openingBalance.busy.value,
      run: () => { openingBalance.confirming.value = 'unmark' } },
    { key: 'uncancel', label: t('invoice.uncancel'), icon: 'uturn', tier: 'advanced', variant: 'warning',
      show: inv.status === 'cancelled' && ['invoice', 'proforma'].includes(inv.invoice_type) && canCancelPermission && !lockedForMe.value,
      disabled: b, loading: busy.value === 'uncancel', run: uncancelInvoice },
    // ── storno a mazání: vždy úplně dole, červeně ──
    { key: 'cancel', label: isCalendar.value ? t('invoice.calendar.cancel_action')
        : isCalendarInstalment.value ? t('invoice.modals.cancel_credit_note')
        : isCreditNoteSource.value ? t('invoice.cancel_credit_note') : t('invoice.cancel_or_credit'),
      icon: 'trash', tier: 'destructive', variant: 'danger',
      show: canCancel.value && canCancelPermission && !lockedForMe.value, disabled: b, run: openCancelModal },
    { key: 'delete', label: t('common.delete'), icon: 'trash', tier: 'destructive', variant: 'danger',
      show: isDraft.value && canDeletePermission && !(auth.isClientRole && draftDeletionLockedForClient(inv.locked,
        payments.value.length > 0 || bankTransactions.value.length > 0 || !!inv.cash_documents?.length, paymentsLoaded.value)), disabled: b, run: deleteInvoice },
    { key: 'delete-cancelled', label: t('invoice.delete_cancelled'), icon: 'trash', tier: 'destructive', variant: 'danger',
      show: isAdmin.value && canDeletePermission && (inv.status === 'cancelled' || (inv.invoice_type === 'cancellation' && !!inv.parent_invoice_id)),
      disabled: b, loading: busy.value === 'delete', run: deleteInvoice },
  ]
  const ordered = inv.status === 'paid' ? actions
    : prioritizeAfterPayment(actions, ['mark-paid', 'eet-accept'], firstSend ? 'send' : 'bank-match')
  if (isCalendar.value && !isDraft.value) return [...ordered.filter(a => ISSUED_CALENDAR_ACTIONS.has(a.key)), ...messageActions.value]
  if (inv.is_consumer_sale) return ordered.filter(a => CONSUMER_SALE_ACTIONS.has(a.key))
  if (inv.calendar_id) return [...ordered.filter(a => !CALENDAR_DOCUMENT_HIDDEN_ACTIONS.has(a.key)), ...messageActions.value]
  return [...ordered, ...messageActions.value]
})
useWindowTitle(
  () => invoice.value ? [invoiceTypeLabel(invoice.value.invoice_type, !!invoice.value.is_simplified, invoice.value.is_consumer_sale), invoice.value.varsymbol].filter(Boolean).join(' ') : null,
  () => invoice.value?.client_company_name ?? null,
)
useWindowRefresh(async () => {
  const generation = loadGeneration
  const invoiceId = Number(route.params.id)
  const [updated, events] = await Promise.all([invoicesApi.get(invoiceId), invoicesApi.activity(invoiceId)])
  if (generation !== loadGeneration || invoiceId !== Number(route.params.id)) return
  invoice.value = updated
  activity.value = events
  loadPayments(invoiceId, generation)
  void openingBalance.load(invoiceId)
  if (stockIntegrationVisible.value) void loadStockDocuments(invoiceId, generation)
  if (stockFifoInvoiceId.value === invoiceId) void loadFifoMargin(invoiceId)
}, () => !loading.value && !busy.value && !accrualEditing.value && !accrualSaving.value
  && !tagsEditing.value && !tagsSaving.value && !textsEditing.value
  && !sendOpen.value && !reminderOpen.value && !cancelOpen.value && !partialOpen.value && !retentionDialogOpen.value
  && !markPaidOpen.value && !advanceModalOpen.value && !drawdownOpen.value && !penaltyOpen.value
  && !approvalStatusOpen.value && !wrModalOpen.value && !refundDialogOpen.value && !bankMatchTarget.value
  && !openingBalance.confirming.value && !openingBalance.busy.value)
const { control: densityControl, density: documentDensity } = useDocumentDensity('sales-detail')
</script>

<template>
  <div v-if="loading" class="text-center text-neutral-500 py-12">{{ t('common.loading') }}</div>
  <div v-else-if="error" class="max-w-5xl rounded-md border border-danger-500/40 bg-danger-50 px-3 py-2 text-sm text-danger-500">
    {{ error }}
  </div>

  <div v-else-if="invoice">
    <DocumentPreviewSplit :ctrl="importedPdfPreview" :show="!!invoice.imported_pdf_path && importedPdfPreviewOpen"
      :src="importedPdfInlineUrl" :file-name="invoice.imported_pdf_original_name" form-class="space-y-4" narrow-class="max-w-5xl" :form-density="documentDensity">
      <div class="flex flex-wrap items-center gap-2" data-test="document-detail-navigation">
        <RouterLink :to="listNav.listPath.value ?? '/invoices'" :aria-label="t('invoice.back_to_list')" :title="t('invoice.back_to_list')"
          class="document-detail-back whitespace-nowrap text-sm text-neutral-600 hover:text-neutral-900">
          <span>{{ t('invoice.back_to_list') }}</span>
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </RouterLink>
        <div class="ml-auto flex flex-wrap items-center justify-end gap-2">
          <ListNavArrows v-if="listNav.active.value" :has-previous="listNav.hasPrevious.value" :has-next="listNav.hasNext.value"
            :busy="listNav.busy.value" @previous="listNav.previous" @next="listNav.next" />
          <DensityToggle :ctrl="densityControl" document-appearance compact-trigger data-test="document-density-toggle" />
        </div>
      </div>
      <!-- Hlavička se zalamuje podle místa, ne podle breakpointu: ve sloupci vedle náhledu PDF
           by štítky vedle akcí dostaly tak úzký pruh, že by šel každý na vlastní řádek. -->
      <div class="flex flex-wrap items-start justify-between gap-3 md:gap-4" data-test="detail-header">
        <h1 data-density-title class="text-2xl font-semibold flex items-center gap-x-3 gap-y-2 flex-wrap min-w-0 flex-[1_1_20rem] *:whitespace-nowrap *:max-w-full">
          <span v-if="invoice.varsymbol" class="font-mono">{{ invoice.varsymbol }}</span>
          <span v-else class="text-neutral-400 font-mono">{{ t(invoice.invoice_type === 'cancellation' ? 'invoice.cancellation_id' : 'invoice.draft_id', { id: invoice.id }) }}</span>
          <span class="text-xs px-2 py-0.5 rounded font-normal" :class="statusBadgeClass(invoiceStatus)">
            {{ statusLabel(invoiceStatus) }}
          </span>
          <span class="text-xs px-2 py-0.5 rounded font-normal bg-neutral-100 text-neutral-600" data-test="invoice-type-badge">
            {{ invoiceTypeLabel(invoice.invoice_type, !!invoice.is_simplified, invoice.is_consumer_sale) }}
          </span>
          <PostingBadge v-if="invoice.locked?.journal_entry_id"
            :booked-at="invoice.booked_at" :journal-entry-id="invoice.locked.journal_entry_id" />
          <LockedBadge v-else-if="invoice.locked" :lock="invoice.locked" />
          <span v-if="openingBalance.inOpening.value" data-test="opening-balance-badge"
            class="text-xs px-2 py-0.5 rounded font-normal bg-neutral-100 text-neutral-600 border border-neutral-200"
            :title="t('accounting.opening_balance_document.badge_tooltip', { date: formatDate(openingBalance.state.value?.entry_date ?? null) })">
            {{ t('accounting.opening_balance_document.badge') }}
          </span>
          <span v-if="invoice.income_tax_exempt"
            class="text-xs px-2 py-0.5 rounded font-normal bg-amber-100 text-amber-800 border border-amber-200"
            :title="invoice.income_tax_exempt_reason || ''">
            {{ t('invoice.income_tax_exempt_badge') }}
          </span>
          <span v-if="retentionState" data-test="retention-badge"
            class="text-xs px-2 py-0.5 rounded font-normal bg-amber-100 text-amber-800 border border-amber-200">
            {{ t('invoice.retention.title') }}
          </span>
          <RouterLink v-if="invoice.recurring_template_id"
            :to="{ name: 'recurring-edit', params: { id: invoice.recurring_template_id } }"
            class="text-xs px-2 py-0.5 rounded font-normal bg-primary-50 text-primary-700 border border-primary-200 hover:bg-primary-100"
            :title="t('recurring.badge_from_template_title', { id: invoice.recurring_template_id })">
            ↻ {{ t('recurring.badge_from_template') }}
          </RouterLink>
          <span v-if="requiresApproval"
            class="text-xs px-2 py-0.5 rounded font-normal" :class="approvalBadgeClass">
            {{ t('invoice.approval.badge') }}:
            {{ approvalTokenExpired
                ? t('invoice.approval.status_expired')
                : t('invoice.approval.status_' + approvalStatus) }}
          </span>
          <span v-if="invoice.public_viewed_at"
            class="text-xs px-2 py-0.5 rounded font-normal bg-success-50 text-success-600"
            :title="t('invoice.public_link.viewed_at', { date: invoice.public_viewed_at.replace('T', ' ').slice(0, 16) })">
            👁 {{ t('invoice.public_link.viewed_badge') }}
          </span>
        </h1>
        <ActionBar :actions="invoiceActions" :desktop-inline="3" />
        <AiAssistantContextModal v-if="assistantEntry" :entry="assistantEntry" @close="closeAssistant" />
      </div>

      <!-- Příznak zaúčtování bez zápisu v deníku (např. převzato z jiného programu nezaúčtované). -->
      <div v-for="item in openAssetCards" :key="`asset-${item.id}`" class="p-3 bg-warning-50 border border-warning-500/40 rounded-md text-sm text-warning-700" data-test="asset-card-open">
        {{ t('invoice.asset_sale.still_in_use', { name: item.asset_name || item.small_asset_name || '' }) }}
        <RouterLink :to="item.asset_id ? { name: 'accounting-asset-detail', params: { id: item.asset_id } } : '/accounting/small-assets'" class="font-medium text-primary-700 hover:underline">{{ t('invoice.asset_sale.open_card') }}</RouterLink>
      </div>
      <div v-if="bookedWithoutEntry" class="p-3 bg-warning-50 border border-warning-500/40 rounded-md text-sm text-warning-700" data-test="booked-without-entry">
        <div class="font-medium">{{ t('common.booked_without_entry_title') }}</div>
        <div class="mt-1 text-warning-700/90">{{ t('common.booked_without_entry_hint') }}</div>
      </div>

      <div class="flex items-start justify-between gap-4">
        <div class="flex-1 min-w-0 space-y-1">
          <div class="text-lg font-semibold text-neutral-900">
            <RouterLink :to="`/invoices?client_id=${invoice.client_id}`"
              class="text-primary-700 hover:text-primary-800 hover:underline"
              :title="t('invoice.show_invoices_for_client')">
              {{ invoice.client_company_name }}
            </RouterLink>
            <ClientQuickLinks v-if="invoice.client_id" :client-id="invoice.client_id" />
          </div>
          <PartnerIdentityLine v-if="invoice.client_id && !invoice.client_is_walk_in" :client="clientCard" :document-has-vat="Number(invoice.total_vat) !== 0"
            :document-check="invoice.client_dic_check" :can-take-from-card="canTakeClientFromCard" @take-from-card="partnerFromCardOpen = true" />
          <div v-if="invoice.project_name" class="text-sm text-neutral-600">
            {{ invoice.project_name }}
          </div>
          <InvoiceTextsInline :invoice-id="invoice.id" :description="invoice.invoice_description" :can-edit="canEditTexts"
            :internal-note="invoice.internal_note ?? null" :show-internal-note="internalNoteEnabled"
            @saved="onTextsSaved" @editing="(v) => (textsEditing = v)" />
          <div v-if="invoice.client_main_email || invoice.project_billing_emails?.length" class="text-xs text-neutral-500 flex flex-wrap gap-x-3 gap-y-0.5">
            <span v-if="invoice.client_main_email">✉ {{ invoice.client_main_email }}</span>
            <span v-for="b in (invoice.project_billing_emails || []).filter(b => b.email !== invoice!.client_main_email)" :key="b.email">
              ✉ {{ b.email }}<span v-if="b.label" class="text-neutral-400"> ({{ b.label }})</span>
            </span>
          </div>
          <div v-if="tagsEnabled && (invoice.tags?.length || canEditTags)" class="pt-1" data-test="invoice-tags">
            <div v-if="!tagsEditing" class="flex flex-wrap items-center gap-1">
              <span v-for="tag in invoice.tags" :key="tag.id" class="text-xs px-2 py-0.5 rounded-full bg-primary-50 text-primary-700">
                {{ tag.name }}
              </span>
              <button v-if="canEditTags" type="button" class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap"
                data-test="invoice-tags-edit" @click="startTagsEdit">
                {{ invoice.tags?.length ? t('entity_tags.edit') : t('entity_tags.add') }}
              </button>
            </div>
            <div v-else class="flex flex-wrap items-start gap-2">
              <label :for="`invoice-tags-${invoice.id}`" class="sr-only">{{ t('entity_tags.label') }}</label>
              <TagInput v-model="tagsDraft" resource="invoices" :input-id="`invoice-tags-${invoice.id}`" :autofocus="true" class="w-full sm:w-96" />
              <div class="flex flex-wrap items-center gap-2">
                <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="tagsSaving" @click="tagsEditing = false">
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
                  {{ t('common.cancel') }}
                </button>
                <button type="button" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="tagsSaving" data-test="invoice-tags-save" @click="saveTags">
                  <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
                  {{ t('entity_tags.save') }}
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Telefon: částka, splatnost a stav úhrady hned pod nadpisem (sumace je jinak
           několik obrazovek dolů) a PDF po ruce. -->
      <div v-if="isPhone" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-4 shadow-sm space-y-3" data-test="invoice-phone-summary">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <div class="text-[11px] font-semibold uppercase tracking-[0.12em] text-neutral-500">{{ phoneSummaryLabel }}</div>
            <div class="font-mono text-2xl font-semibold tabular-nums" :class="phoneSummaryAmountClass" data-test="invoice-phone-amount">
              {{ formatMoney(phoneSummaryAmount, invoice.currency) }}
            </div>
            <div class="text-sm text-neutral-600 mt-0.5">{{ t('invoice.due_date') }}: {{ formatDate(invoice.due_date) }}</div>
          </div>
          <span class="shrink-0 text-sm font-medium px-3 py-1 rounded-full" data-test="invoice-phone-status"
            :class="statusBadgeClass(invoiceStatus)">
            {{ statusLabel(invoiceStatus) }}
          </span>
        </div>
        <div v-if="canPdf" class="flex flex-wrap gap-2">
          <button type="button" :class="btnOutline('neutral')" class="flex-1 justify-center h-11" data-test="invoice-phone-pdf" @click="downloadPdf">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.download" /></svg>
            {{ t('invoice.download_pdf') }}
          </button>
          <button v-if="canSharePdfFiles" type="button" :class="btnOutline('primary')" class="flex-1 justify-center h-11" data-test="invoice-phone-share" @click="sharePdf">
            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.upload" /></svg>
            {{ t('invoice.phone.share_pdf') }}
          </button>
        </div>
      </div>

      <!-- Označit jako uhrazené — evidenčně / pokladnou / zápočtem -->
      <PaymentMethodModal v-if="markPaidOpen && invoice" doc-type="invoice" :is-proforma="invoice.invoice_type === 'proforma'"
        :doc-id="invoice.id" :doc-number="invoice.varsymbol || `#${invoice.id}`"
        :amount="remainingToPay" :partner-name="invoice.client_company_name" :default-date="markPaidDefaultDate"
        :thanks="{ enabled: thanksEnabled, hasRecipient: thanksHasRecipient, defaultChecked: sendThanks }"
        :busy="busy === 'paid'" :is-credit-note="invoice.invoice_type === 'credit_note'"
        @close="markPaidOpen = false" @done="onAltPayDone" @mark-paid="onPlainMarkPaid" />

      <!-- EET: přijetí platby a QR platba na místě -->
      <AcceptPaymentDialog v-if="eetAcceptOpen && invoice" :invoice-id="invoice.id" :currency="invoice.currency"
        :remaining="remainingToPay" :default-device-id="eet.capabilities.value?.default_device_id"
        :environment="eet.capabilities.value?.environment"
        @close="closeEetDialogs" @done="onEetPaymentDone" @qr="eetAcceptOpen = false; eetQrOpen = true" />
      <QrInPersonPayment v-if="eetQrOpen && invoice" :invoice-id="invoice.id" :currency="invoice.currency"
        :remaining="remainingToPay" :default-device-id="eet.capabilities.value?.default_device_id"
        :environment="eet.capabilities.value?.environment"
        @close="closeEetDialogs" @done="onEetPaymentDone" />

      <!-- EET: vrácení peněz k dobropisu jako záporná tržba -->
      <EetCreditNoteRefundDialog v-if="eetRefundInfo && invoice" :credit-note-id="invoice.id" :refund="eetRefundInfo"
        :default-device-id="eet.capabilities.value?.default_device_id"
        @close="eetRefundInfo = null" @done="onEetRefundDone" />

      <!-- Vrátit peníze odběrateli — platební příkaz s jednou vratkou -->
      <RefundPaymentDialog v-if="refundDialogOpen && invoice" :invoice-id="invoice.id"
        @close="refundDialogOpen = false" />

      <!-- Modal web faktury (trvalý veřejný odkaz) -->
      <div v-if="publicLinkOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-lg w-full p-5">
          <h3 class="text-lg font-semibold mb-1">{{ t('invoice.public_link.modal_title') }}</h3>
          <p class="text-xs text-neutral-500 mb-4">{{ t('invoice.public_link.modal_hint') }}</p>

          <div v-if="publicLinkBusy && !publicLinkUrl" class="text-sm text-neutral-500 py-4 text-center">…</div>
          <template v-else-if="publicLinkUrl">
            <div class="flex gap-2 mb-3">
              <input :value="publicLinkUrl" readonly @focus="($event.target as HTMLInputElement).select()"
                class="flex-1 h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono bg-neutral-50 min-w-0" />
              <button @click="copyPublicLink"
                class="cursor-pointer px-3 h-10 text-sm bg-primary-600 hover:bg-primary-700 text-white font-medium rounded-md shrink-0">
                {{ t('invoice.public_link.copy') }}
              </button>
            </div>

            <p class="text-xs mb-4" :class="publicLinkViewedAt ? 'text-success-600' : 'text-neutral-500'">
              {{ publicLinkViewedAt
                  ? t('invoice.public_link.viewed_at', { date: publicLinkViewedAt.replace('T', ' ').slice(0, 16) })
                  : t('invoice.public_link.not_viewed') }}
            </p>
            <p class="text-xs text-neutral-500 mb-4">{{ t('invoice.public_link.email_note') }}</p>
            <div v-if="publicLinkPublishedAt || (invoice && !isDraft && invoice.status !== 'cancelled')" class="mb-4 flex flex-wrap items-center gap-2">
              <p v-if="publicLinkPublishedAt" class="text-sm text-success-700" role="status">
                {{ t('invoice.public_link.published_at', { date: formatUtcDateTime(publicLinkPublishedAt) }) }}
              </p>
              <template v-else>
                <button type="button" :class="btnFilled('primary')" :disabled="publicLinkBusy" @click="publishPublicLink">
                  <svg viewBox="0 0 24 24" class="size-4" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>
                  {{ t('invoice.public_link.publish') }}
                </button>
                <p class="text-xs text-neutral-500">{{ t('invoice.public_link.publish_hint') }}</p>
              </template>
            </div>

            <div class="flex flex-wrap justify-between gap-2">
              <button @click="regeneratePublicLink" :disabled="publicLinkBusy"
                class="cursor-pointer px-3 h-9 text-sm border border-warning-500/50 rounded-md text-warning-600 hover:bg-warning-50 disabled:opacity-50"
                :title="t('invoice.public_link.regenerate_title')">
                {{ publicLinkBusy ? '…' : t('invoice.public_link.regenerate') }}
              </button>
              <div class="flex gap-2">
                <a :href="publicLinkUrl" target="_blank" rel="noopener"
                  class="px-3 h-9 inline-flex items-center text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">
                  {{ t('invoice.public_link.open') }}
                </a>
                <button @click="publicLinkOpen = false"
                  class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">
                  {{ t('common.close') }}
                </button>
              </div>
            </div>
          </template>
        </div>
      </div>

      <!-- Modal částečné úhrady (#89) -->
      <div v-if="partialOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-sm w-full p-5">
          <h3 class="text-lg font-semibold mb-1">{{ t('invoice.modals.partial_payment_title') }}</h3>
          <p class="text-xs text-neutral-500 mb-3">
            {{ t('invoice.modals.partial_payment_remaining', { remaining: formatMoney(remainingToPay, invoice.currency) }) }}
          </p>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.modals.partial_payment_amount') }} ({{ invoice.currency }})</label>
          <input v-model="partialAmount" type="number" step="0.01" min="0.01" :placeholder="String(remainingToPay)"
            class="w-full h-10 px-3 border border-neutral-300 rounded-md mb-3 font-mono" />
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.modals.mark_paid_date') }}</label>
          <DateInput v-model="partialDate" class="w-full h-10 px-3 border border-neutral-300 rounded-md mb-3" />
          <div class="grid grid-cols-2 gap-2 mb-3">
            <div>
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.payments.vs') }}</label>
              <input v-model="partialVs" type="text" maxlength="20" class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.payments.reference') }}</label>
              <input v-model="partialRef" type="text" maxlength="120" class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
            </div>
          </div>
          <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.payments.note') }}</label>
          <input v-model="partialNote" type="text" maxlength="255" class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm mb-3" />
          <label v-if="taxDocApplicable" class="flex items-start gap-2 text-sm text-neutral-700 mb-4 cursor-pointer">
            <input v-model="partialCreateTaxDoc" type="checkbox" class="mt-0.5 rounded border-neutral-300 text-primary-600" />
            <span>
              {{ t('invoice.payments.create_tax_doc_checkbox') }}
              <span class="block text-xs text-neutral-500">{{ t('invoice.payments.create_tax_doc_hint') }}</span>
            </span>
          </label>
          <div class="flex justify-end gap-2">
            <button @click="partialOpen = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">{{ t('common.cancel') }}</button>
            <button @click="submitPartialPayment" :disabled="busy !== null"
              class="cursor-pointer px-4 h-9 text-sm bg-amber-500 hover:bg-amber-600 disabled:bg-neutral-300 text-white font-medium rounded-md">
              {{ busy === 'partial-payment' ? '…' : t('common.confirm') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Cancel modal -->
      <div v-if="cancelOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
          <h3 class="text-lg font-semibold mb-3">{{ isCreditNoteSource ? t('invoice.modals.cancel_title_cn') : t('invoice.modals.cancel_title') }}</h3>
          <p v-if="isCalendar" class="text-sm text-neutral-600 mb-3">{{ t('invoice.calendar.cancel_hint') }}</p>
          <p v-else class="text-sm text-neutral-600 mb-3">{{ t('invoice.modals.cancel_choose') }}</p>
          <div class="space-y-2 mb-4">
            <label v-if="!isCreditNoteSource && !isCalendar" class="flex items-start gap-2 p-3 border rounded-md cursor-pointer"
              :class="cancelMode === 'credit_note' ? 'border-primary-500 bg-primary-50' : 'border-neutral-200'">
              <input type="radio" v-model="cancelMode" value="credit_note" class="mt-1" />
              <div>
                <div class="font-medium text-sm">{{ t('invoice.modals.cancel_credit_note') }}</div>
                <div class="text-xs text-neutral-500">{{ t('invoice.modals.cancel_credit_desc') }}</div>
              </div>
            </label>
            <label v-if="!isCalendarInstalment" class="flex items-start gap-2 p-3 border rounded-md cursor-pointer"
              :class="cancelMode === 'internal' ? 'border-primary-500 bg-primary-50' : 'border-neutral-200'">
              <input type="radio" v-model="cancelMode" value="internal" class="mt-1" />
              <div>
                <div class="font-medium text-sm">{{ t('invoice.modals.cancel_internal') }}</div>
                <div class="text-xs text-neutral-500">{{ isCreditNoteSource ? t('invoice.modals.cancel_internal_desc_cn') : t('invoice.modals.cancel_internal_desc') }}</div>
              </div>
            </label>
            <!-- 3. možnost: force-delete účetního dokladu — admin only.
                 Po výběru a potvrzení modalky se otevře window.confirm s plným per-status warningem. -->
            <label v-if="isAdmin && !isCalendar && !invoice.calendar_id" class="flex items-start gap-2 p-3 border rounded-md cursor-pointer"
              :class="cancelMode === 'delete' ? 'border-danger-500 bg-danger-50' : 'border-neutral-200'">
              <input type="radio" v-model="cancelMode" value="delete" class="mt-1" />
              <div>
                <div class="font-medium text-sm text-danger-600">⚠ {{ isCreditNoteSource ? t('invoice.modals.cancel_delete_cn') : t('invoice.modals.cancel_delete') }}</div>
                <div class="text-xs text-neutral-500 mt-0.5">{{ isCreditNoteSource ? t('invoice.modals.cancel_delete_desc_cn') : t('invoice.modals.cancel_delete_desc') }}</div>
              </div>
            </label>
          </div>
          <template v-if="cancelMode !== 'delete'">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.modals.cancel_reason') }}</label>
            <textarea v-model="cancelReason" rows="2" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm mb-4"></textarea>
          </template>
          <div class="flex justify-end gap-2">
            <button @click="cancelOpen = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">{{ t('common.cancel') }}</button>
            <button @click="cancel" :disabled="busy !== null"
              :class="[
                'cursor-pointer px-4 h-9 text-sm disabled:bg-neutral-300 text-white font-medium rounded-md',
                cancelMode === 'delete'
                  ? 'bg-danger-500 hover:bg-danger-600'
                  : 'bg-warning-500 hover:bg-warning-600',
              ]">
              {{ busy === 'cancel' || busy === 'delete' ? '…' : t('common.confirm') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Send modal -->
      <div v-if="sendOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
          <h3 class="text-lg font-semibold mb-3">{{ t('invoice.modals.send_title') }}</h3>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.modals.send_recipients') }}</label>
          <input v-model="sendTo" type="text" class="w-full h-10 px-3 border border-neutral-300 rounded-md mb-2 text-sm" />

          <!-- CC/BCC — editovatelné; zobrazí se když je resolver naplnil, jinak na klik -->
          <template v-if="sendCcBccVisible">
            <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.modals.send_cc_label') }}</label>
            <input v-model="sendCcText" type="text" class="w-full h-9 px-3 border border-neutral-300 rounded-md mb-2 text-sm" />
            <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.modals.send_bcc_label') }}</label>
            <input v-model="sendBccText" type="text" class="w-full h-9 px-3 border border-neutral-300 rounded-md mb-2 text-sm" />
          </template>
          <button v-else type="button" @click="sendCcBccVisible = true"
            class="cursor-pointer text-xs text-primary-700 hover:text-primary-800 mb-2">+ CC / BCC</button>

          <!-- Provenance (#86) — vysvětluje, ODKUD se každá adresa v polích výše vzala
               (nejsou to další příjemci; duplicity už jsou sloučené) -->
          <div v-if="sendResolved.length" class="rounded-md bg-neutral-50 border border-neutral-200 px-2.5 py-2 mb-2">
            <div class="text-[11px] text-neutral-500 mb-1">{{ t('invoice.modals.send_sources_label') }}</div>
            <div class="flex flex-wrap gap-1.5">
              <span v-for="rr in sendResolved" :key="rr.email"
                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-surface border border-neutral-200 text-xs"
                :title="rr.email">
                <span class="font-mono">{{ rr.email }}</span>
                <span class="text-neutral-400">·</span>
                <span class="text-neutral-500">{{ recipientSourceLabel(rr) }}</span>
                <span v-if="rr.recipient !== 'to'" class="uppercase text-[10px] font-semibold text-primary-700">{{ rr.recipient }}</span>
              </span>
            </div>
          </div>
          <p class="text-xs text-neutral-500 mb-4">{{ t('invoice.modals.send_default_hint') }}</p>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.modals.send_note_label') }}</label>
          <textarea v-model="sendNote" rows="4" maxlength="5000"
            :placeholder="t('invoice.modals.send_note_placeholder')"
            class="w-full px-3 py-2 border border-neutral-300 rounded-md mb-2 text-sm font-sans resize-y"></textarea>
          <p class="text-xs text-neutral-500 mb-4">{{ t('invoice.modals.send_note_hint') }}</p>
          <div class="flex justify-end gap-2">
            <button @click="sendOpen = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">{{ t('common.cancel') }}</button>
            <button @click="send" :disabled="busy !== null"
              class="cursor-pointer px-4 h-9 text-sm bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">
              {{ busy === 'send' ? '…' : t('common.send') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Reminder modal -->
      <div v-if="reminderOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
          <h3 class="text-lg font-semibold mb-1">{{ t('invoice.modals.reminder_title') }}</h3>
          <p class="text-sm text-warning-600 font-medium mb-3">{{ t('invoice.modals.reminder_overdue', { days: daysOverdue }) }}</p>
          <p class="text-sm text-neutral-600 mb-3">{{ t('invoice.modals.reminder_body') }}</p>
          <!-- #60: příjemci editovatelní jako u odeslání faktury; předvyplní je resolver (#86) -->
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.modals.reminder_recipients') }}</label>
          <input v-model="reminderTo" type="text" class="w-full h-10 px-3 border border-neutral-300 rounded-md mb-2 text-sm" />
          <template v-if="reminderCcBccVisible">
            <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.modals.send_cc_label') }}</label>
            <input v-model="reminderCcText" type="text" class="w-full h-9 px-3 border border-neutral-300 rounded-md mb-2 text-sm" />
            <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('invoice.modals.send_bcc_label') }}</label>
            <input v-model="reminderBccText" type="text" class="w-full h-9 px-3 border border-neutral-300 rounded-md mb-2 text-sm" />
          </template>
          <button v-else type="button" @click="reminderCcBccVisible = true"
            class="cursor-pointer text-xs text-primary-700 hover:text-primary-800 mb-2">+ CC / BCC</button>
          <div v-if="reminderResolved.length" class="rounded-md bg-neutral-50 border border-neutral-200 px-2.5 py-2 mb-2">
            <div class="text-[11px] text-neutral-500 mb-1">{{ t('invoice.modals.send_sources_label') }}</div>
            <div class="flex flex-wrap gap-1.5">
              <span v-for="rr in reminderResolved" :key="rr.email"
                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-surface border border-neutral-200 text-xs"
                :title="rr.email">
                <span class="font-mono">{{ rr.email }}</span>
                <span class="text-neutral-400">·</span>
                <span class="text-neutral-500">{{ recipientSourceLabel(rr) }}</span>
                <span v-if="rr.recipient !== 'to'" class="uppercase text-[10px] font-semibold text-primary-700">{{ rr.recipient }}</span>
              </span>
            </div>
          </div>
          <p class="text-xs text-neutral-500 mb-4">{{ t('invoice.modals.reminder_default_hint') }}</p>
          <div v-if="invoice && invoice.reminder_count > 0" class="text-xs text-neutral-500 mb-4">
            {{ t('invoice.reminder_at', { count: invoice.reminder_count, date: formatDate(invoice.last_reminder_at) }) }}
          </div>
          <div class="flex justify-end gap-2">
            <button @click="reminderOpen = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">{{ t('common.cancel') }}</button>
            <button @click="sendReminder" :disabled="busy !== null"
              class="cursor-pointer px-4 h-9 text-sm bg-warning-500 hover:bg-warning-600 disabled:bg-neutral-300 text-white font-medium rounded-md">
              {{ busy === 'reminder' ? '…' : t('invoice.send_reminder') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Penalizace — úrok z prodlení (NV 351/2013) -->
      <div v-if="penaltyOpen && penaltyPreview" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-lg w-full p-5">
          <h3 class="text-lg font-semibold mb-1">{{ t('invoice.penalty.modal_title') }}</h3>
          <p class="text-sm text-neutral-600 mb-3">{{ t('invoice.penalty.modal_body') }}</p>
          <p v-if="penaltyPreview.previously_covered_through" class="text-xs text-primary-600 bg-primary-50 border border-primary-200 rounded-md px-3 py-2 mb-3">
            {{ t('invoice.penalty.continues_from', { date: formatDate(penaltyPreview.previously_covered_through) }) }}
          </p>

          <dl data-density-values class="text-sm bg-neutral-50 border border-neutral-200 rounded-md px-3 py-2 mb-3 space-y-1">
            <div data-density-value class="flex justify-between"><dt class="text-neutral-500">{{ t('invoice.penalty.principal') }}</dt>
              <dd class="font-mono">{{ formatMoney(penaltyPreview.principal, penaltyPreview.currency) }}</dd></div>
            <div data-density-value class="flex justify-between"><dt class="text-neutral-500">{{ t('invoice.penalty.days') }}</dt>
              <dd class="font-mono">{{ penaltyPreview.total_days }}</dd></div>
            <div data-density-value class="flex justify-between"><dt class="text-neutral-500">{{ t('invoice.penalty.due_date') }}</dt>
              <dd class="font-mono">{{ formatDate(penaltyPreview.due_date) }}</dd></div>
          </dl>

          <div v-if="penaltyPreview.segments.length" class="overflow-x-auto mb-3">
            <table class="w-full text-xs">
              <thead class="text-neutral-500 border-b border-neutral-200">
                <tr>
                  <th class="px-2 py-1 text-left font-medium">{{ t('invoice.penalty.period') }}</th>
                  <th class="px-2 py-1 text-right font-medium">{{ t('invoice.penalty.days') }}</th>
                  <th class="px-2 py-1 text-right font-medium">{{ t('invoice.penalty.rate') }}</th>
                  <th class="px-2 py-1 text-right font-medium">{{ t('invoice.penalty.interest') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <tr v-for="(s, i) in penaltyPreview.segments" :key="i">
                  <td class="px-2 py-1 whitespace-nowrap">{{ formatDate(s.from) }} – {{ formatDate(s.to) }}</td>
                  <td class="px-2 py-1 text-right font-mono">{{ s.days }}</td>
                  <td class="px-2 py-1 text-right font-mono">{{ s.annual_rate }} % <span class="text-neutral-400">({{ s.repo_rate }}+{{ penaltyPreview.surcharge_points }})</span></td>
                  <td class="px-2 py-1 text-right font-mono">{{ formatMoney(s.interest, penaltyPreview.currency) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="flex justify-between items-baseline border-t border-neutral-200 pt-2 mb-4">
            <span class="text-sm font-medium">{{ t('invoice.penalty.total') }}</span>
            <span class="text-lg font-semibold text-warning-600 font-mono">{{ formatMoney(penaltyPreview.total_interest, penaltyPreview.currency) }}</span>
          </div>

          <div class="flex justify-end gap-2">
            <button @click="penaltyOpen = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">{{ t('common.cancel') }}</button>
            <button @click="createPenalty" :disabled="busy !== null || penaltyPreview.total_interest <= 0"
              class="cursor-pointer px-4 h-9 text-sm bg-warning-500 hover:bg-warning-600 disabled:bg-neutral-300 text-white font-medium rounded-md">
              {{ busy === 'penalty' ? '…' : t('invoice.penalty.confirm') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Cross-link na související doklad: proforma → vystavený daňový doklad; doklad → rodič -->
      <!-- Proforma propojená s daňovým dokladem → odkaz + zrušení propojení -->
      <div v-if="isProforma && invoice.final_invoice"
        class="flex items-center justify-between gap-3 bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm mb-4">
        <span class="text-primary-700 min-w-0">
          {{ t('invoice.linked.final_invoice') }}
          <RouterLink :to="`/invoices/${invoice.final_invoice.id}`" class="font-mono font-medium hover:underline">
            {{ invoice.final_invoice.varsymbol || `#${invoice.final_invoice.id}` }}
          </RouterLink>
        </span>
        <button v-if="auth.canWrite('invoices') && !lockedForMe" type="button" @click="unlinkAdvance(invoice.final_invoice.id)" :disabled="linkingAdvance"
          class="cursor-pointer text-xs px-2 py-1 border border-neutral-300 rounded text-neutral-600 hover:bg-neutral-50 disabled:opacity-50 shrink-0 bg-surface">
          {{ t('invoice.advance_link.unlink') }}
        </button>
      </div>
      <!-- Daňové doklady k přijatým platbám zálohy (#89) — viditelný cross-link -->
      <div v-if="isProforma && (advanceTaxDocuments.length > 0 || (canLinkTaxDocumentAdvance && !hasIssuedFinalInvoice))"
        class="flex flex-wrap items-center justify-between gap-3 bg-amber-50 border border-amber-500/30 rounded-lg px-4 py-2.5 text-sm mb-4"
        data-test="advance-tax-documents">
        <span v-if="advanceTaxDocuments.length > 0" class="text-amber-700 min-w-0">
          {{ t('invoice.payments.tax_docs_banner') }}
          <template v-for="(doc, i) in advanceTaxDocuments" :key="doc.id">
            <RouterLink :to="`/invoices/${doc.id}`" class="font-mono font-medium hover:underline">
              {{ doc.varsymbol || `#${doc.id}` }}</RouterLink><span v-if="doc.status === 'draft'" class="text-amber-600/80"> ({{ t('status.draft').toLowerCase() }})</span><span v-if="i < advanceTaxDocuments.length - 1">, </span>
          </template>
        </span>
        <span v-else class="text-neutral-600">{{ t('invoice.tax_document_advance.no_tax_documents') }}</span>
        <button v-if="canLinkTaxDocumentAdvance" type="button" :class="btnOutlineSm('primary')" :disabled="linkingAdvance"
          data-test="tax-document-advance-link" @click="openPairModal('tax-document')">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.link" /></svg>
          {{ t('invoice.tax_document_advance.link_tax_document') }}
        </button>
      </div>
      <!-- Nepropojená proforma → nabídka spárovat s daňovým dokladem (opačný směr) -->
      <div v-if="paymentTaxDocs.length === 0 && canPairFinal"
        class="flex items-center justify-between gap-3 bg-neutral-50 border border-neutral-200 rounded-lg px-4 py-2.5 text-sm mb-4">
        <span class="text-neutral-500">{{ t('invoice.advance_link.none_final') }}</span>
        <button type="button" @click="openPairModal('final')"
          class="cursor-pointer text-xs px-3 py-1.5 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md shrink-0 bg-surface">
          {{ t('invoice.advance_link.pair_final') }}
        </button>
      </div>
      <!-- Interní doklad splátky a daňový doklad k její úhradě → odkaz na kalendář -->
      <RouterLink v-if="invoice.calendar_id" :to="`/invoices/${invoice.calendar_id}`"
        class="flex items-center justify-between gap-3 bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm hover:bg-primary-100 transition mb-4">
        <span class="text-primary-700 min-w-0">{{ isCalendarInstalment ? t('invoice.calendar.instalment_notice') : t('invoice.calendar.payment_document_notice') }}</span>
        <span class="font-medium text-primary-700 whitespace-nowrap">{{ t('invoice.calendar.open_calendar') }} →</span>
      </RouterLink>
      <!-- Rozpis plateb kalendáře; po vystavení vede každý řádek na doklad splátky -->
      <div v-if="calendarScheduleRows.length > 0" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden mb-4">
        <header class="px-5 py-3 border-b border-neutral-200">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.calendar.instalments') }}</h3>
        </header>
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th class="px-5 py-2 font-medium">{{ t('invoice.calendar.instalment_document') }}</th>
                <th v-if="isRentCalendar" class="px-3 py-2 font-medium">{{ t('invoice.tax_date') }}</th>
                <th class="px-3 py-2 font-medium">{{ t('invoice.payment_schedule_due_on') }}</th>
                <th class="px-5 py-2 font-medium text-right">{{ t('invoice.totals.total') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, i) in calendarScheduleRows" :key="row.id ?? i" class="border-t border-neutral-200">
                <td class="px-5 py-2">
                  <RouterLink v-if="row.instalment_invoice_id" :to="`/invoices/${row.instalment_invoice_id}`" class="text-primary-700 font-medium hover:underline whitespace-nowrap">
                    {{ t('invoice.calendar.instalment_n', { n: i + 1 }) }}
                  </RouterLink>
                  <span v-else class="whitespace-nowrap">{{ t('invoice.calendar.instalment_n', { n: i + 1 }) }}</span>
                </td>
                <td v-if="isRentCalendar" class="px-3 py-2 whitespace-nowrap">{{ formatDate(row.tax_date ?? row.due_on) }}</td>
                <td class="px-3 py-2 whitespace-nowrap">{{ formatDate(row.due_on) }}</td>
                <td class="px-5 py-2 text-right font-mono whitespace-nowrap">{{ formatMoney(row.total_amount, invoice.currency) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <!-- Faktura krytá ostatní pohledávkou (prodej zaúčtovaný už smlouvou) -->
      <InvoiceOtherItemLink ref="otherItemLinkRef" :invoice="invoice" :can-link="canLinkOtherItem"
        @updated="onOtherItemLinkChanged" />
      <!-- Zápočet dobropisu s opravovanou fakturou (issue #140) -->
      <CreditNoteOffsetNotice v-if="!isDraft && hasCreditNoteOffsetContext"
        doc-type="invoice" :doc-id="invoice.id" :is-credit-note="invoice.invoice_type === 'credit_note'"
        :currency="invoice.currency" :can-write="auth.canWrite('invoices.mark_paid')" @changed="load" />
      <!-- Dobropisy k faktuře (parent_invoice_id): odkaz, datum, stav a částka; pod nimi dobropisovaný součet -->
      <div v-if="invoice.credit_notes?.length" data-test="invoice-credit-notes"
        class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden mb-4">
        <header class="px-5 py-3 border-b border-neutral-200">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.credit_notes.title') }}</h3>
        </header>
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th class="px-5 py-2 font-medium">{{ t('invoice.credit_notes.number') }}</th>
                <th class="px-3 py-2 font-medium">{{ t('invoice.issue_date') }}</th>
                <th class="px-3 py-2 font-medium">{{ t('invoice.credit_notes.status') }}</th>
                <th class="px-5 py-2 font-medium text-right">{{ t('invoice.totals.total') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="cn in invoice.credit_notes" :key="cn.id" class="border-t border-neutral-200" data-test="invoice-credit-note">
                <td class="px-5 py-2">
                  <RouterLink :to="`/invoices/${cn.id}`" class="font-mono font-medium text-primary-700 hover:underline whitespace-nowrap">
                    {{ cn.varsymbol || `#${cn.id}` }}
                  </RouterLink>
                </td>
                <td class="px-3 py-2 whitespace-nowrap">{{ formatDate(cn.issue_date) }}</td>
                <td class="px-3 py-2"><span :class="statusBadgeClass(cn.status)">{{ statusLabel(cn.status) }}</span></td>
                <td class="px-5 py-2 text-right font-mono whitespace-nowrap">{{ formatMoney(cn.total_with_vat, cn.currency) }}</td>
              </tr>
            </tbody>
            <tfoot class="bg-neutral-50">
              <tr class="border-t border-neutral-200">
                <td colspan="3" class="px-5 py-2">
                  <span class="font-medium">{{ t('invoice.credit_notes.total') }}</span>
                  <span class="text-xs text-neutral-500"> ({{ t('invoice.credit_notes.total_hint') }})</span>
                </td>
                <td class="px-5 py-2 text-right font-mono font-semibold whitespace-nowrap" data-test="invoice-credit-notes-total">
                  {{ formatMoney(creditedTotal, invoice.currency) }}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
      <!-- Rodič storna/dobropisu (původní faktura) → prostý odkaz -->
      <RouterLink v-if="invoice.parent_invoice && !linkedProforma"
        :to="`/invoices/${invoice.parent_invoice.id}`"
        class="flex items-center justify-between gap-3 bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm hover:bg-primary-100 transition mb-4">
        <span class="text-primary-700">{{ t('invoice.linked.parent') }}</span>
        <span class="font-medium text-primary-700 font-mono">{{ invoice.parent_invoice.varsymbol || `#${invoice.parent_invoice.id}` }} →</span>
      </RouterLink>
      <!-- Propojeno se zálohou (proforma) → odkaz + zrušení propojení -->
      <div v-else-if="linkedProforma"
        class="flex flex-wrap items-center justify-between gap-3 bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm mb-4">
        <span class="text-primary-700 min-w-0">
          {{ t('invoice.linked.proforma') }}
          <RouterLink :to="`/invoices/${linkedProforma.id}`" class="font-mono font-medium hover:underline">
            {{ linkedProforma.varsymbol || `#${linkedProforma.id}` }}
          </RouterLink>
        </span>
        <!-- Koncept s odpočtem zálohy § 37a rozpojí jen odebrání čerpání (smaže i odpočet);
             vystavený doklad s odpočtem backend rozpojit nedovolí. -->
        <button v-if="canUnlinkTaxDocumentAdvance"
          type="button" :class="btnOutlineSm('danger')" :disabled="linkingAdvance"
          data-test="tax-document-advance-unlink" @click="unlinkTaxDocumentAdvance">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.uturn" /></svg>
          {{ t('invoice.tax_document_advance.unlink') }}
        </button>
        <button v-else-if="auth.canWrite('invoices') && invoice.invoice_type !== 'tax_document' && !lockedForMe && hasAdvanceDeduction && isDraft"
          type="button" @click="removeDrawdown()" :disabled="busy !== null"
          class="cursor-pointer text-xs px-2 py-1 border border-neutral-300 rounded text-neutral-600 hover:bg-neutral-50 disabled:opacity-50 shrink-0 bg-surface">
          {{ t('invoice.advance_drawdown.remove') }}
        </button>
        <button v-else-if="auth.canWrite('invoices') && invoice.invoice_type !== 'tax_document' && !lockedForMe && !hasAdvanceDeduction" type="button" @click="unlinkAdvance()" :disabled="linkingAdvance"
          class="cursor-pointer text-xs px-2 py-1 border border-neutral-300 rounded text-neutral-600 hover:bg-neutral-50 disabled:opacity-50 shrink-0 bg-surface">
          {{ t('invoice.advance_link.unlink') }}
        </button>
      </div>
      <div v-else-if="invoice.invoice_type === 'tax_document' && !invoice.parent_invoice_id"
        class="flex flex-wrap items-center justify-between gap-3 bg-neutral-50 border border-neutral-200 rounded-lg px-4 py-2.5 text-sm mb-4">
        <span class="text-neutral-600">{{ t('invoice.tax_document_advance.none') }}</span>
        <button v-if="canLinkTaxDocumentAdvance" type="button" :class="btnOutlineSm('primary')" :disabled="linkingAdvance"
          data-test="tax-document-advance-link" @click="openPairModal('tax-document-advance')">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.link" /></svg>
          {{ t('invoice.tax_document_advance.link_advance') }}
        </button>
      </div>
      <!-- Faktura čerpá víc záloh (vazbu dokladu nemá) → odkazy na zálohy a úprava čerpání -->
      <div v-else-if="drawdownList.length > 0" data-test="drawdown-banner"
        class="flex flex-wrap items-center justify-between gap-3 bg-primary-50 border border-primary-200 rounded-lg px-4 py-2.5 text-sm mb-4">
        <span class="text-primary-700 min-w-0">
          {{ t('invoice.advance_drawdown.linked_many') }}
          <template v-for="(d, i) in drawdownList" :key="d.proforma_id">
            <span v-if="i > 0">, </span>
            <RouterLink :to="`/invoices/${d.proforma_id}`" class="font-mono font-medium hover:underline">{{ d.varsymbol || `#${d.proforma_id}` }}</RouterLink>
          </template>
        </span>
        <button v-if="auth.canWrite('invoices') && !lockedForMe && isDraft" type="button" @click="openDrawdownModal()"
          class="cursor-pointer whitespace-nowrap text-xs px-2 py-1 border border-neutral-300 rounded text-neutral-600 hover:bg-neutral-50 shrink-0 bg-surface">
          {{ t('invoice.advance_drawdown.edit') }}
        </button>
      </div>
      <!-- Daňový doklad bez vazby → nabídka spárovat se zálohou -->
      <div v-else-if="canPairAdvance"
        class="flex items-center justify-between gap-3 bg-neutral-50 border border-neutral-200 rounded-lg px-4 py-2.5 text-sm mb-4">
        <span class="text-neutral-500">{{ t('invoice.advance_link.none') }}</span>
        <button type="button" @click="openPairModal('advance')"
          class="cursor-pointer text-xs px-3 py-1.5 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md shrink-0 bg-surface">
          {{ t('invoice.advance_link.pair') }}
        </button>
      </div>

      <!-- Modal výběru dokladu k propojení (záloha ⇄ daňový doklad dle pairMode) -->
      <div v-if="advanceModalOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="advanceModalOpen = false">
        <div class="bg-surface rounded-lg shadow-xl max-w-lg w-full max-h-[80vh] overflow-hidden flex flex-col"
          role="dialog" aria-modal="true" :aria-label="pairModalTitle" :data-test="isTaxDocumentPair ? 'tax-document-advance-modal' : undefined">
          <div class="px-5 py-3 border-b border-neutral-100 flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-medium">{{ pairModalTitle }}</h3>
            <button type="button" @click="advanceModalOpen = false" :class="btnOutlineSm()" :aria-label="t('invoice.advance_drawdown.close')">
              <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
            </button>
          </div>
          <div class="p-4 overflow-y-auto">
            <div v-if="loadingCandidates" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>
            <div v-else-if="advanceCandidates.length === 0" class="text-sm text-neutral-500">{{ noPairCandidates }}</div>
            <ul v-else class="space-y-2">
              <li v-for="cand in advanceCandidates" :key="cand.id">
                <button type="button" @click="pickCandidate(cand.id)" :disabled="linkingAdvance"
                  :data-test="isTaxDocumentPair ? 'tax-document-advance-candidate' : undefined"
                  :class="isTaxDocumentPair ? btnOutline('primary') + ' min-h-9 h-auto py-2' : 'cursor-pointer px-3 py-2 border border-neutral-200 rounded-md hover:border-primary-400 hover:bg-primary-50 disabled:opacity-50'"
                  class="w-full flex flex-wrap justify-between items-center gap-3 text-left">
                  <span class="inline-flex items-center gap-1.5 font-mono text-sm">
                    <svg v-if="isTaxDocumentPair" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.link" /></svg>
                    {{ cand.varsymbol || ('#' + cand.id) }}
                  </span>
                  <span class="text-sm text-neutral-500">{{ cand.issue_date ? formatDate(cand.issue_date) : '' }} · {{ formatMoney(cand.total_with_vat, cand.currency) }}</span>
                </button>
              </li>
            </ul>
          </div>
        </div>
      </div>

      <!-- Modal čerpání záloh: seznam čerpání na faktuře a přidání / úprava další zálohy -->
      <div v-if="drawdownOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" data-test="drawdown-modal" @click.self="drawdownOpen = false">
        <div class="bg-surface rounded-lg shadow-xl max-w-2xl w-full max-h-[85vh] overflow-hidden flex flex-col">
          <div class="px-5 py-3 border-b border-neutral-100 flex items-center justify-between">
            <h3 class="font-medium">{{ t('invoice.advance_drawdown.modal_title') }}</h3>
            <button type="button" @click="drawdownOpen = false" class="cursor-pointer text-neutral-400 hover:text-neutral-600">✕</button>
          </div>
          <div class="p-4 overflow-y-auto space-y-4">
            <p v-if="!isDraft" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-700" data-test="drawdown-issued-hint">
              {{ t('invoice.advance_drawdown.issued_hint') }}
            </p>
            <div v-if="drawdownSummary" class="text-sm text-neutral-600 flex flex-wrap justify-between gap-2" data-test="drawdown-supply">
              <span>{{ t('invoice.advance_drawdown.supply') }}: <strong>{{ formatMoney(drawdownSummary.supply.gross, invoice.currency) }}</strong></span>
              <span class="text-neutral-500">{{ t('invoice.advance_drawdown.supply_left') }}: {{ formatMoney(uncoveredSupply(drawdownSummary, 'gross'), invoice.currency) }}</span>
            </div>
            <div v-if="drawdownList.length > 0">
              <h4 class="text-xs font-medium uppercase tracking-wide text-neutral-500 mb-1.5">{{ t('invoice.advance_drawdown.current') }}</h4>
              <ul class="divide-y divide-neutral-100 border border-neutral-200 rounded-md" data-test="drawdown-current">
                <li v-for="d in drawdownList" :key="d.proforma_id" class="px-3 py-2 flex flex-wrap items-center gap-2 text-sm">
                  <RouterLink :to="`/invoices/${d.proforma_id}`" class="font-mono hover:underline">{{ d.varsymbol || `#${d.proforma_id}` }}</RouterLink>
                  <span class="ml-auto text-right">
                    {{ formatMoney(d.gross, invoice.currency) }}
                    <span class="text-xs text-neutral-500">({{ t('invoice.advance_drawdown.mode_net') }} {{ formatMoney(d.base, invoice.currency) }})</span>
                  </span>
                  <button v-if="isDraft || canDrawdownIssued" type="button" :disabled="drawdownSaving" data-test="drawdown-remove-one" @click="removeDrawdownOf(d)"
                    class="cursor-pointer inline-flex items-center gap-1 whitespace-nowrap text-xs px-2 py-1 border border-danger-300 text-danger-700 rounded hover:bg-danger-50 disabled:opacity-50 bg-surface">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.uturn" /></svg>
                    {{ t('invoice.advance_drawdown.remove_one') }}
                  </button>
                </li>
              </ul>
            </div>
            <div v-if="drawdownSuggestions && drawdownSuggestions.other_clients.length > 0" data-test="drawdown-other-clients"
              class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-700 space-y-1">
              <p>{{ t('invoice.advance_drawdown.other_clients', { vs: drawdownSuggestions.variable_symbol }) }}</p>
              <ul class="list-disc pl-5">
                <li v-for="oc in drawdownSuggestions.other_clients" :key="oc.client_id">
                  <RouterLink :to="`/clients/${oc.client_id}`" class="font-medium hover:underline">{{ oc.client_name }}</RouterLink>
                  · {{ t('invoice.advance_drawdown.other_clients_count', { n: oc.advances, amount: formatMoney(oc.total_with_vat, invoice.currency) }) }}
                </li>
              </ul>
              <p class="text-xs">{{ t('invoice.advance_drawdown.other_clients_hint') }}</p>
            </div>
            <div v-if="drawdownLoading" class="text-sm text-neutral-500">{{ t('common.loading') }}</div>
            <div v-else-if="drawdownCandidates.length === 0 && !drawdownError" class="text-sm text-neutral-500">{{ t('invoice.advance_drawdown.no_candidates') }}</div>
            <template v-else-if="drawdownCandidates.length > 0">
              <BulkJobTabs :tabs="ADVANCE_DRAWDOWN_TABS" :active="drawdownTab" i18n-prefix="invoice.advance_drawdown"
                :label="t('invoice.advance_drawdown.modal_title')" data-test="drawdown-tabs" @select="setDrawdownTab" />
            </template>
            <template v-if="!drawdownLoading && drawdownCandidates.length > 0 && drawdownTab === 'whole'">
              <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span v-if="drawdownSuggestions?.variable_symbol" class="text-neutral-600" data-test="drawdown-vs">
                  {{ t('invoice.advance_drawdown.vs_hint', { vs: drawdownSuggestions.variable_symbol, n: drawdownSuggestions.suggested_ids.length }) }}
                </span>
                <span v-else class="text-neutral-500">{{ t('invoice.advance_drawdown.no_vs') }}</span>
                <button type="button" :class="btnOutlineSm('primary')" :disabled="wholeSelectable.length === 0"
                  data-test="drawdown-select-all" @click="selectAllRemainingDrawdowns">
                  <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
                  {{ t('invoice.advance_drawdown.select_all') }}
                </button>
              </div>
              <ul class="space-y-2" data-test="drawdown-whole-candidates">
                <li v-for="cand in drawdownCandidates" :key="cand.id" :data-test="`drawdown-whole-${cand.id}`">
                  <label class="flex items-center gap-3 px-3 py-2 border rounded-md"
                    :class="!wholeDrawdownSelectable(cand) ? 'cursor-not-allowed opacity-60 border-neutral-200 bg-neutral-50'
                      : drawdownWholeIds.includes(cand.id) ? 'cursor-pointer border-primary-500 bg-primary-50' : 'cursor-pointer border-neutral-200 hover:border-primary-400'">
                    <input type="checkbox" :checked="drawdownWholeIds.includes(cand.id)" :disabled="!wholeDrawdownSelectable(cand)"
                      @change="toggleWholeDrawdown(cand.id)" />
                    <span class="min-w-0">
                      <span class="font-mono text-sm">{{ cand.varsymbol || ('#' + cand.id) }}</span>
                      <span v-if="cand.vs_match" class="ml-2 text-xs px-1.5 py-0.5 rounded bg-success-50 text-success-700" data-test="drawdown-vs-match">
                        {{ t('invoice.advance_drawdown.vs_match') }}
                      </span>
                      <span v-if="cand.tax_documents" class="block text-xs text-neutral-500 truncate">{{ cand.tax_documents }}</span>
                      <span v-if="cand.saldo_blocked" class="block text-xs text-warning-700" data-test="drawdown-saldo-blocked">
                        {{ Number(cand.saldo_drawn) > 0.005
                          ? t('invoice.advance_drawdown.saldo_blocked', { amount: formatMoney(Number(cand.saldo_drawn), 'CZK') })
                          : t('invoice.advance_drawdown.saldo_blocked_final') }}
                        <RouterLink to="/accounting/saldo" class="underline">{{ t('invoice.advance_drawdown.open_saldo') }}</RouterLink>
                      </span>
                      <span v-else-if="cand.receipt_posted === false" class="block text-xs text-warning-700">
                        {{ t('invoice.advance_drawdown.receipt_not_posted') }}
                        <RouterLink :to="`/invoices/${cand.id}`" class="underline">{{ t('invoice.advance_drawdown.open_advance') }}</RouterLink>
                      </span>
                    </span>
                    <span class="text-xs text-neutral-500 ml-auto text-right">
                      {{ cand.issue_date ? formatDate(cand.issue_date) : '' }} · {{ t('invoice.advance_drawdown.total') }} {{ formatMoney(cand.total_with_vat, invoice.currency) }}
                      <br />{{ t('invoice.advance_drawdown.available') }} {{ formatMoney(cand.available, invoice.currency) }}
                      <template v-if="Number(cand.drawn) > 0"><br /><span class="text-primary-700">{{ t('invoice.advance_drawdown.drawn') }} {{ formatMoney(Number(cand.drawn), invoice.currency) }}</span></template>
                    </span>
                  </label>
                </li>
              </ul>
              <div v-if="headerAdvancePaid > 0.005" class="rounded-md border p-3 text-sm space-y-1" data-test="drawdown-header-advance"
                :class="drawdownSuggestions?.header_advance_matches ? 'border-primary-200 bg-primary-50 text-primary-700' : 'border-warning-500/40 bg-warning-50 text-warning-700'">
                <p>{{ t('invoice.advance_drawdown.header_advance', { amount: formatMoney(headerAdvancePaid, invoice.currency) }) }}</p>
                <label v-if="drawdownSuggestions?.header_advance_matches" class="flex items-center gap-2 cursor-pointer">
                  <input v-model="drawdownReplaceHeader" type="checkbox" data-test="drawdown-replace-header" />
                  {{ t('invoice.advance_drawdown.header_replace') }}
                </label>
                <p v-else class="text-xs">
                  {{ t('invoice.advance_drawdown.header_mismatch') }}
                  <RouterLink v-if="isDraft" :to="`/invoices/${invoice.id}/edit`" class="underline">{{ t('invoice.advance_drawdown.header_edit') }}</RouterLink>
                </p>
              </div>
              <dl data-density-values class="rounded-md border border-neutral-200 bg-neutral-50 p-3 text-sm space-y-1" data-test="drawdown-whole-summary">
                <div data-density-value class="flex justify-between gap-2"><dt>{{ t('invoice.advance_drawdown.supply') }}</dt><dd>{{ formatMoney(wholePreview.supply, invoice.currency) }}</dd></div>
                <div data-density-value class="flex justify-between gap-2"><dt>{{ t('invoice.advance_drawdown.deductions') }}</dt><dd>−{{ formatMoney(wholePreview.deductions, invoice.currency) }}</dd></div>
                <div v-if="wholePreview.overpayment > 0" class="flex justify-between gap-2 font-medium text-primary-700" data-test="drawdown-overpayment">
                  <dt>{{ t('invoice.advance_drawdown.overpayment', { amount: formatMoney(wholePreview.overpayment, invoice.currency) }) }}</dt>
                </div>
                <div data-density-value v-else class="flex justify-between gap-2 font-medium"><dt>{{ t('invoice.advance_drawdown.to_pay') }}</dt><dd>{{ formatMoney(wholePreview.result, invoice.currency) }}</dd></div>
                <p v-if="wholePreview.overpayment > 0 && !wholeRefundBlocked" class="text-xs text-neutral-600">{{ t('invoice.advance_drawdown.overpayment_hint') }}</p>
              </dl>
              <div v-if="wholeRefundBlocked" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-700 space-y-1" data-test="drawdown-refund-blocked">
                <p>{{ t('invoice.advance_drawdown.refund_not_allowed') }}</p>
                <RouterLink v-if="canEditRefundSetting" :to="REFUND_SETTING_ROUTE" class="underline font-medium" data-test="drawdown-refund-setting">
                  {{ t('invoice.advance_drawdown.refund_setting_link') }}
                </RouterLink>
                <p v-else class="text-xs">{{ t('invoice.advance_drawdown.refund_ask_admin') }}</p>
              </div>
            </template>
            <template v-else-if="!drawdownLoading && drawdownCandidates.length > 0">
              <h4 v-if="drawdownList.length > 0" class="text-xs font-medium uppercase tracking-wide text-neutral-500 -mb-2">{{ t('invoice.advance_drawdown.pick') }}</h4>
              <ul class="space-y-2" data-test="drawdown-candidates">
                <li v-for="cand in drawdownCandidates" :key="cand.id" :data-test="`drawdown-candidate-${cand.id}`">
                  <label class="flex items-center gap-3 px-3 py-2 border rounded-md"
                    :class="!drawdownSelectable(cand) ? 'cursor-not-allowed opacity-60 border-neutral-200 bg-neutral-50'
                      : drawdownProformaId === cand.id ? 'cursor-pointer border-primary-500 bg-primary-50' : 'cursor-pointer border-neutral-200 hover:border-primary-400'">
                    <input type="radio" name="drawdown-proforma" :value="cand.id" :checked="drawdownProformaId === cand.id"
                      :disabled="!drawdownSelectable(cand)" @change="selectDrawdown(cand.id)" />
                    <span class="min-w-0">
                      <span class="font-mono text-sm">{{ cand.varsymbol || ('#' + cand.id) }}</span>
                      <span v-if="cand.tax_documents" class="block text-xs text-neutral-500 truncate">{{ cand.tax_documents }}</span>
                      <span v-if="cand.saldo_blocked" class="block text-xs text-warning-700" data-test="drawdown-saldo-blocked">
                        {{ Number(cand.saldo_drawn) > 0.005
                          ? t('invoice.advance_drawdown.saldo_blocked', { amount: formatMoney(Number(cand.saldo_drawn), 'CZK') })
                          : t('invoice.advance_drawdown.saldo_blocked_final') }}
                        <RouterLink to="/accounting/saldo" class="underline">{{ t('invoice.advance_drawdown.open_saldo') }}</RouterLink>
                      </span>
                      <span v-else-if="!drawdownSelectable(cand)" class="block text-xs text-warning-700" data-test="drawdown-receipt-not-posted">
                        {{ t('invoice.advance_drawdown.receipt_not_posted') }}
                        <RouterLink :to="`/invoices/${cand.id}`" class="underline">{{ t('invoice.advance_drawdown.open_advance') }}</RouterLink>
                      </span>
                    </span>
                    <span class="text-xs text-neutral-500 ml-auto text-right">
                      {{ cand.issue_date ? formatDate(cand.issue_date) : '' }} · {{ t('invoice.advance_drawdown.total') }} {{ formatMoney(cand.total_with_vat, invoice.currency) }}
                      <br />{{ t('invoice.advance_drawdown.available') }} {{ formatMoney(cand.available, invoice.currency) }}
                      <template v-if="Number(cand.drawn) > 0"><br /><span class="text-primary-700">{{ t('invoice.advance_drawdown.drawn') }} {{ formatMoney(Number(cand.drawn), invoice.currency) }}</span></template>
                    </span>
                  </label>
                </li>
              </ul>
              <div>
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                  <label class="text-sm text-neutral-600" for="drawdown-amount">{{ t('invoice.advance_drawdown.amount') }}</label>
                  <div class="inline-flex flex-wrap rounded-md border border-neutral-300 overflow-hidden text-xs" role="group" data-test="drawdown-mode">
                    <button v-for="m in (['gross', 'net', 'percent'] as const)" :key="m" type="button" :data-mode="m"
                      class="cursor-pointer whitespace-nowrap px-2 py-1"
                      :class="drawdownMode === m ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-600 hover:bg-neutral-50'"
                      @click="setDrawdownMode(m)">
                      {{ t(`invoice.advance_drawdown.mode_${m}`) }}
                    </button>
                  </div>
                </div>
                <input id="drawdown-amount" v-model.number="drawdownAmount" type="number" step="0.01" min="0.01"
                  :max="drawdownMode === 'percent' ? 100 : drawdownLimit" class="w-full border border-neutral-300 rounded-md px-3 py-2 text-sm bg-surface" />
                <p v-if="drawdownMode === 'percent'" class="text-xs text-neutral-600 mt-1" data-test="drawdown-percent-preview">
                  {{ t('invoice.advance_drawdown.percent_preview', { amount: formatMoney(drawdownPercentPreview, invoice.currency) }) }}
                </p>
                <p class="text-xs text-neutral-500 mt-1">{{ t('invoice.advance_drawdown.amount_hint') }}</p>
              </div>
            </template>
            <div v-if="drawdownError" class="text-sm text-danger-600 space-y-1" data-test="drawdown-error">
              <p>{{ drawdownError }}</p>
              <button v-if="drawdownTab === 'part' && drawdownErrorCode === 'drawdown_failed'" type="button" :class="btnOutlineSm('primary')"
                data-test="drawdown-error-whole" @click="setDrawdownTab('whole')">
                {{ t('invoice.advance_drawdown.error_switch_whole') }}
              </button>
              <template v-if="drawdownErrorCode === 'refund_not_allowed'">
                <RouterLink v-if="canEditRefundSetting" :to="REFUND_SETTING_ROUTE" class="underline font-medium block">
                  {{ t('invoice.advance_drawdown.refund_setting_link') }}
                </RouterLink>
                <p v-else class="text-xs">{{ t('invoice.advance_drawdown.refund_ask_admin') }}</p>
              </template>
            </div>
          </div>
          <div class="px-5 py-3 border-t border-neutral-100 flex flex-wrap justify-end gap-2">
            <button type="button" @click="drawdownOpen = false"
              class="cursor-pointer whitespace-nowrap text-sm px-3 py-1.5 border border-neutral-300 rounded-md hover:bg-neutral-50">{{ t('invoice.advance_drawdown.close') }}</button>
            <button v-if="drawdownTab === 'whole' && drawdownCandidates.length > 0" type="button" data-test="drawdown-confirm-whole" @click="confirmWholeDrawdown" :disabled="!wholeValid || drawdownSaving"
              class="cursor-pointer inline-flex items-center gap-1.5 whitespace-nowrap text-sm px-3 py-1.5 rounded-md bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
              <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.coin" /></svg>
              {{ t('invoice.advance_drawdown.confirm_whole', { n: drawdownWholeIds.length }) }}
            </button>
            <button v-else type="button" data-test="drawdown-confirm" @click="confirmDrawdown" :disabled="!drawdownAmountValid || drawdownSaving"
              class="cursor-pointer inline-flex items-center gap-1.5 whitespace-nowrap text-sm px-3 py-1.5 rounded-md bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
              <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.coin" /></svg>
              {{ Number(selectedDrawdown?.drawn) > 0 ? t('invoice.advance_drawdown.confirm_update') : t('invoice.advance_drawdown.confirm') }}
            </button>
          </div>
        </div>
      </div>

      <button v-if="isPhone" type="button" data-test="invoice-phone-details-toggle"
        class="cursor-pointer w-full min-h-11 px-4 flex items-center justify-between gap-2 bg-surface border border-neutral-200 rounded-lg shadow-sm text-sm font-medium text-neutral-700"
        :aria-expanded="phoneDetailsOpen" @click="phoneDetailsOpen = !phoneDetailsOpen">
        {{ phoneDetailsOpen ? t('invoice.phone.details_hide') : t('invoice.phone.details_show') }}
        <svg class="h-4 w-4 transition-transform" :class="phoneDetailsOpen ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.chevron" /></svg>
      </button>
      <div v-show="!isPhone || phoneDetailsOpen" class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,19rem),1fr))] gap-4" data-test="invoice-detail-cards">
        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">
            {{ t('invoice.issue_date') }}
            <template v-if="!isProforma && !isCalendar"> / {{ t('invoice.tax_date') }}</template>
            / {{ t('invoice.due_date') }}
          </h3>
          <dl data-density-values class="space-y-1.5 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('invoice.issue_date') }}</dt><dd>{{ formatDate(invoice.issue_date) }}</dd></div>
            <div v-if="invoice.tax_date && !isProforma" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('invoice.tax_date') }}</dt><dd>{{ formatDate(invoice.tax_date) }}</dd></div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('invoice.due_date') }}</dt><dd>{{ formatDate(invoice.due_date) }}</dd></div>
            <div v-if="invoice.calendar_contract_ref" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('invoice.calendar_contract_ref') }}</dt>
              <dd class="text-right">{{ invoice.calendar_contract_ref }}</dd>
            </div>
            <div v-if="invoice.payment_variable_symbol" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('invoice.payment_variable_symbol') }}</dt>
              <dd class="font-mono text-right">{{ invoice.payment_variable_symbol }}</dd>
            </div>
            <div v-if="invoice.advance_pairing_symbol" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"
              data-test="advance-pairing-symbol" :title="t('invoice.advance_pairing_symbol_hint')">
              <dt class="text-neutral-500">{{ t('invoice.advance_pairing_symbol') }}</dt>
              <dd class="font-mono text-right">{{ invoice.advance_pairing_symbol }}</dd>
            </div>
            <div v-if="invoice.supplier_order_number" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('invoice.supplier_order_number') }}</dt>
              <dd class="font-mono text-right">{{ invoice.supplier_order_number }}</dd>
            </div>
            <div v-if="invoiceIssuedBy(invoice)" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right" data-test="invoice-issued-by">
              <dt class="text-neutral-500">{{ t('invoice.issued_by') }}</dt>
              <dd class="text-right">{{ invoiceIssuedBy(invoice) }}</dd>
            </div>
            <div v-if="invoice.paid_at && !hasNothingToPay" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('status.paid') }}</dt><dd>{{ formatDate(invoice.paid_at) }}</dd></div>
          </dl>
        </div>

        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">{{ t('common.currency') }} &amp; {{ t('invoice.totals.vat') }}</h3>
          <dl data-density-values class="space-y-1.5 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('common.currency') }}</dt><dd class="font-mono">{{ invoice.currency }}</dd></div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right"><dt class="text-neutral-500">{{ t('invoice.language') }}</dt><dd>{{ invoice.language.toUpperCase() }}</dd></div>
            <!-- Reverse charge se ukazuje v kartě „Daňové zařazení" níž (jeden domov
                 pro daňová pole), tady zůstává jen měna, jazyk, OSS doložka a úhrada. -->
            <!-- OSS řádek se ukazuje jen na dokladu, který OSS plnění opravdu má — jinak by
                 u drtivé většiny faktur jen přibyl prázdný řádek. Doklad v tomhle režimu nese
                 v PDF i ve veřejném náhledu doložku o odvodu daně ve státě spotřeby. -->
            <div v-if="ossConsumerCountries !== null" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right" :title="t('invoice.oss.clause_hint')">
              <dt class="text-neutral-500">{{ t('invoice.oss.clause_row') }}</dt>
              <dd class="text-right">{{ ossConsumerCountries || t('invoice.oss.clause_countries_unknown') }}</dd>
            </div>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 [&>dd]:ml-auto [&>dd]:text-right">
              <dt class="text-neutral-500">{{ t('payment_method.label') }}</dt>
              <dd>{{ invoicePaymentMethodLabel(t, invoice.payment_method, invoice.payment_gateway_name) }}</dd>
            </div>
          </dl>
        </div>

        <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">{{ t('settings.account_cz') }}</h3>
          <dl data-density-values v-if="(invoice.payment_method ?? 'bank_transfer') === 'bank_transfer'" class="space-y-1 text-sm">
            <div v-if="invoice.bank_account_number" class="font-mono text-xs">
              {{ invoice.bank_account_number }} / {{ invoice.bank_code }}
            </div>
            <div v-if="invoice.bank_iban" class="font-mono text-xs break-all">{{ invoice.bank_iban }}</div>
            <div v-if="invoice.bank_name" class="text-neutral-600">{{ invoice.bank_name }}</div>
            <div v-if="!invoice.bank_account_number && !invoice.bank_iban" class="text-neutral-400 text-xs">
              {{ t('invoice.bank_not_set', { currency: invoice.currency }) }}
            </div>
          </dl>
          <div v-else class="text-xs text-neutral-500">
            {{ t('payment_method.hint') }}
          </div>
        </div>
      </div>

      <!-- Poznámka nad položkami -->
      <div v-if="invoice.note_above_items" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-2">{{ t('invoice.note') }}</h3>
        <p class="text-sm text-neutral-700 whitespace-pre-wrap">{{ invoice.note_above_items }}</p>
      </div>

      <!-- Zaúčtování — sbalené, načítá se na pozadí a zobrazí se jen u zaúčtovaného dokladu. -->
      <DocumentPostingPanel ref="postingPanelRef" source="invoices" :doc-id="invoice.id" :doc-label="invoice.varsymbol"
        @reposted="onReposted" />
      <!-- Dimenze dokladu (Firma → Dimenze) — i u zaúčtovaného dokladu, řádky deníku
           se přerazítkují. -->
      <DocumentDimensionsPanel doc-type="invoices" :doc-id="invoice.id" collapsible @saved="postingPanelRef?.reload()" />

      <!-- Položky -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <div class="px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.items') }}</h3>
          <div v-if="canEditAccrual" class="flex flex-wrap items-center justify-end gap-2">
            <button v-if="!accrualEditing" type="button" class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap"
              :title="t('accrual_period.hint')" data-test="accrual-edit" @click="startAccrualEdit">
              {{ t('accrual_period.show') }}
            </button>
            <template v-else>
              <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="accrualSaving" @click="accrualEditing = false">
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
                {{ t('common.cancel') }}
              </button>
              <button type="button" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="accrualSaving" data-test="accrual-save" @click="saveAccrual">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
                {{ t('accrual_period.save') }}
              </button>
            </template>
          </div>
        </div>
        <p v-if="invoice.status === 'draft' && invoice.items.some(i => i.manual_price)" data-test="manual-price-warning"
          class="px-5 py-2 border-b border-warning-500/30 bg-warning-50 text-sm text-warning-700">{{ t('invoice.manual_price_warning') }}</p>
        <FifoMarginSummary v-if="stockFifoInvoiceId && fifoReport?.fifo_summary" :summary="fifoReport.fifo_summary"
          class="border-b border-neutral-200 bg-neutral-50" />
        <div v-else-if="stockFifoInvoiceId && fifoError" class="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-200 px-4 py-2 text-sm text-warning-700">
          {{ t('stock.reports.fifo.load_error') }}
          <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" @click="loadFifoMargin(stockFifoInvoiceId)">
            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
            {{ t('stock.invoice_card.retry') }}
          </button>
        </div>
        <!-- Desktop: tabulka -->
        <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-sm table-sticky-first">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-4 py-2 text-left font-medium">{{ t('invoice.items_table.description') }}</th>
              <th class="px-4 py-2 text-right font-medium">{{ t('invoice.items_table.qty') }}</th>
              <th class="px-4 py-2 text-left font-medium">{{ t('invoice.items_table.unit') }}</th>
              <th class="px-4 py-2 text-right font-medium">{{ t('invoice.items_table.unit_price') }}</th>
              <th v-if="documentSupplierIsVatPayer" class="px-4 py-2 text-center font-medium">{{ t('invoice.items_table.vat') }}</th>
              <th v-if="documentSupplierIsVatPayer" class="px-4 py-2 text-right font-medium">{{ t('invoice.items_table.without_vat') }}</th>
              <th class="px-4 py-2 text-right font-medium">{{ documentSupplierIsVatPayer ? t('invoice.items_table.with_vat') : t('invoice.totals.total') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <template v-for="item in invoice.items" :key="item.id">
            <!-- Textový řádek: jen text přes celou šířku, bez částek. -->
            <tr v-if="item.item_kind === 'text'" data-test="invoice-text-row">
              <td :colspan="documentSupplierIsVatPayer ? 7 : 5" class="px-4 py-2.5 whitespace-pre-wrap font-medium text-neutral-800">{{ item.description }}</td>
            </tr>
            <tr v-else :class="item.item_kind === 'discount' ? 'text-warning-700' : ''">
              <td class="px-4 py-2.5 whitespace-pre-wrap">
                <a v-if="item.linked_work_report_id" href="#invoice-work-report" class="text-primary-700 hover:underline" :title="t('work_report_billing.linked_report')">{{ item.description }}</a><StockItemLink v-else :item-id="item.stock_item_id">{{ item.description }}</StockItemLink>
                <!-- OSS je vlastnost ŘÁDKU, ne dokladu — dole v doložce je jen souhrn zemí,
                     takže bez tohohle štítku není vidět, který řádek do OSS jde a který čeká na posouzení. -->
                <span v-if="item.oss_applicable"
                  class="ml-1.5 px-1 py-0.5 rounded bg-primary-50 text-primary-700 text-[10px] font-semibold whitespace-nowrap"
                  :title="t('invoice.oss.clause_hint')">
                  {{ t('invoice.oss.enabled') }}&nbsp;{{ item.oss_consumer_country || '—' }}
                </span>
                <span v-if="item.oss_needs_manual_review"
                  class="ml-1 px-1 py-0.5 rounded bg-warning-50 text-warning-700 text-[10px] font-semibold whitespace-nowrap"
                  :title="t('invoice.oss.needs_review_hint')">
                  {{ t('invoice.oss.needs_review') }}
                </span>
                <ItemAccrualFields v-if="accrualEditing && item.id != null && accrualDraft[item.id]" class="whitespace-normal"
                  :description="item.description"
                  v-model:from="accrualDraft[item.id]!.from" v-model:to="accrualDraft[item.id]!.to" />
                <div v-else-if="item.accrual_from && item.accrual_to" class="mt-0.5 text-xs text-neutral-500 whitespace-normal">
                  {{ t('accrual_period.badge', { from: formatDate(item.accrual_from), to: formatDate(item.accrual_to) }) }}
                </div>
                <FifoMarginLine v-if="stockFifoInvoiceId && fifoReport?.fifo_available && (item.stock_item_id != null || fifoLines.has(item.id ?? 0))"
                  :fifo="fifoLines.get(item.id ?? 0) ?? null" :label="item.description" class="mt-1.5" />
              </td>
              <td class="px-4 py-2.5 text-right font-mono">{{ item.item_kind === 'discount' ? '' : (isTimeItem(item) && item.duration_minutes != null ? formatDuration(item.duration_minutes) : item.quantity) }}</td>
              <td class="px-4 py-2.5 text-neutral-600">{{ item.item_kind === 'discount' ? '' : unitLabel(item.unit) }}</td>
              <td class="px-4 py-2.5 text-right font-mono">{{ item.item_kind === 'discount' ? '' : formatUnitPrice(displayUnitPriceNet(item), invoice.currency) }}</td>
              <td v-if="documentSupplierIsVatPayer" class="px-4 py-2.5 text-center text-xs">{{ formatPercent(item.vat_rate_snapshot ?? 0) }}</td>
              <td v-if="documentSupplierIsVatPayer" class="px-4 py-2.5 text-right font-mono">{{ formatMoney(item.total_without_vat ?? 0, invoice.currency) }}</td>
              <td class="px-4 py-2.5 text-right font-mono font-medium">{{ formatMoney(documentSupplierIsVatPayer ? (item.total_with_vat ?? 0) : (item.total_without_vat ?? 0), invoice.currency) }}</td>
            </tr>
            </template>
          </tbody>
        </table>
        </div>

        <!-- Mobile: stack karet -->
        <div class="md:hidden divide-y divide-neutral-100">
          <div v-for="item in invoice.items" :key="`m-${item.id}`" class="p-3 space-y-1.5">
            <div v-if="item.item_kind === 'text'" class="text-sm whitespace-pre-wrap font-medium text-neutral-800" data-test="invoice-text-row-mobile">{{ item.description }}</div>
            <template v-else>
            <div class="text-sm whitespace-pre-wrap" :class="item.item_kind === 'discount' ? 'text-warning-700' : 'text-neutral-900'">
              <a v-if="item.linked_work_report_id" href="#invoice-work-report" class="text-primary-700 hover:underline" :title="t('work_report_billing.linked_report')">{{ item.description }}</a><StockItemLink v-else :item-id="item.stock_item_id">{{ item.description }}</StockItemLink>
              <span v-if="item.oss_applicable"
                class="ml-1.5 px-1 py-0.5 rounded bg-primary-50 text-primary-700 text-[10px] font-semibold whitespace-nowrap">
                {{ t('invoice.oss.enabled') }}&nbsp;{{ item.oss_consumer_country || '—' }}
              </span>
              <span v-if="item.oss_needs_manual_review"
                class="ml-1 px-1 py-0.5 rounded bg-warning-50 text-warning-700 text-[10px] font-semibold whitespace-nowrap"
                :title="t('invoice.oss.needs_review_hint')">
                {{ t('invoice.oss.needs_review') }}
              </span>
            </div>
            <ItemAccrualFields v-if="accrualEditing && item.id != null && accrualDraft[item.id]" stacked
              :description="item.description"
              v-model:from="accrualDraft[item.id]!.from" v-model:to="accrualDraft[item.id]!.to" />
            <div v-else-if="item.accrual_from && item.accrual_to" class="text-xs text-neutral-500">
              {{ t('accrual_period.badge', { from: formatDate(item.accrual_from), to: formatDate(item.accrual_to) }) }}
            </div>
            <div v-if="item.item_kind !== 'discount'" class="flex items-baseline justify-between text-xs text-neutral-500">
              <span>
                <span class="font-mono text-neutral-700">{{ isTimeItem(item) && item.duration_minutes != null ? formatDuration(item.duration_minutes) : item.quantity }}</span>
                <span class="ml-1">{{ unitLabel(item.unit) }}</span>
                <span class="text-neutral-400 mx-1.5">·</span>
                <span class="font-mono">{{ formatUnitPrice(displayUnitPriceNet(item), invoice.currency) }}</span>
                <template v-if="documentSupplierIsVatPayer">
                  <span class="text-neutral-400 mx-1.5">·</span>
                  <span>{{ formatPercent(item.vat_rate_snapshot ?? 0) }}</span>
                </template>
              </span>
            </div>
            <div class="flex items-baseline justify-between pt-1 text-sm">
              <span class="text-xs text-neutral-500">{{ documentSupplierIsVatPayer ? t('invoice.items_table.with_vat') : t('invoice.totals.total') }}</span>
              <span class="font-mono font-semibold">{{ formatMoney(documentSupplierIsVatPayer ? (item.total_with_vat ?? 0) : (item.total_without_vat ?? 0), invoice.currency) }}</span>
            </div>
            <FifoMarginLine v-if="stockFifoInvoiceId && fifoReport?.fifo_available && (item.stock_item_id != null || fifoLines.has(item.id ?? 0))"
              :fifo="fifoLines.get(item.id ?? 0) ?? null" :label="item.description" class="mt-2 border-t border-neutral-100 pt-2" />
            </template>
          </div>
        </div>
      </div>

      <!-- Sumace -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">{{ t('invoice.summary') }}</h3>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <dl data-density-values class="space-y-1 text-sm">
            <template v-if="documentSupplierIsVatPayer">
              <div v-for="b in invoice.vat_breakdown" :key="b.rate" class="flex justify-between">
                <dt class="text-neutral-500">{{ t('invoice.totals.base') }} {{ formatPercent(b.rate) }}</dt>
                <dd class="font-mono">{{ formatMoney(b.base, invoice.currency) }}</dd>
              </div>
              <div v-for="b in invoice.vat_breakdown" :key="'v'+b.rate" v-show="b.vat !== 0" class="flex justify-between">
                <dt class="text-neutral-500">{{ t('invoice.totals.vat') }} {{ formatPercent(b.rate) }}</dt>
                <dd class="font-mono">{{ formatMoney(b.vat, invoice.currency) }}</dd>
              </div>
            </template>
          </dl>
          <dl data-density-values class="space-y-1 text-sm">
            <div v-if="documentSupplierIsVatPayer" class="flex justify-between font-semibold">
              <dt>{{ t('invoice.totals.without_vat') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.totals.without_vat, invoice.currency) }}</dd>
            </div>
            <div v-if="documentSupplierIsVatPayer" class="flex justify-between font-semibold">
              <dt>{{ t('invoice.totals.vat_total') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.totals.vat, invoice.currency) }}</dd>
            </div>
            <div v-if="invoice.totals.rounding" class="flex justify-between text-neutral-600">
              <dt>{{ t('invoice.rounding.label') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.totals.rounding, invoice.currency) }}</dd>
            </div>
            <!-- Celková částka je závěr celého dokladu — dostává silnější linku,
                 vzduch a o dva stupně větší číslo. Dřív se lišila od mezisoučtů
                 jen barvou a oko po ní muselo hledat. -->
            <div class="flex items-baseline justify-between gap-4 border-t-2 border-neutral-300 pt-3 mt-3">
              <dt class="text-[11px] font-semibold uppercase tracking-[0.12em] text-neutral-500">{{ t('invoice.totals.total') }}</dt>
              <dd class="font-mono text-2xl font-semibold text-primary-700 tabular-nums">{{ formatMoney(invoice.totals.with_vat, invoice.currency) }}</dd>
            </div>
            <div v-if="invoice.advance_paid_amount > 0" class="flex justify-between text-sm text-neutral-600 pt-2">
              <dt>{{ invoice.invoice_type === 'tax_document' ? t('invoice.totals.payment_received') : t('invoice.totals.advance_deduction') }}</dt>
              <dd class="font-mono">−{{ formatMoney(invoice.advance_paid_amount, invoice.currency) }}</dd>
            </div>
            <div v-if="invoice.advance_paid_amount > 0" class="flex justify-between text-base font-semibold">
              <dt>{{ t('invoice.amount_to_pay') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.amount_to_pay, invoice.currency) }}</dd>
            </div>
            <!-- Evidované platby (#89): uhrazeno + zbývá -->
            <template v-if="(invoice.paid_total ?? 0) > 0">
              <div class="flex justify-between text-sm text-neutral-600 pt-2">
                <dt>{{ t('invoice.payments.paid_total') }}</dt>
                <dd class="font-mono">−{{ formatMoney(invoice.paid_total, invoice.currency) }}</dd>
              </div>
              <div class="flex justify-between text-base font-semibold"
                :class="remainingToPay > 0 ? 'text-amber-700' : 'text-success-600'">
                <dt>{{ t('invoice.payments.remaining') }}</dt>
                <dd class="font-mono">{{ formatMoney(Math.max(remainingToPay, 0), invoice.currency) }}</dd>
              </div>
              <div v-if="remainingToPay < -0.05" class="flex justify-between text-sm font-medium text-purple-700">
                <dt>{{ t('status.overpaid') }}</dt>
                <dd class="font-mono">+{{ formatMoney(-remainingToPay, invoice.currency) }}</dd>
              </div>
            </template>
            <div v-if="invoice.czk_recap" class="text-xs text-neutral-500 pt-2 border-t border-neutral-200 mt-2">
              {{ t('invoice.czk_recap.rate_info', {
                rate: formatRate(invoice.czk_recap.rate),
                currency: invoice.currency,
                date: formatDate(invoice.czk_recap.rate_date),
              }) }}
            </div>
          </dl>
        </div>
      </div>

      <!-- Pozastávka (zádržné): jen u faktury, která ji má -->
      <div v-if="retentionState" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm" data-test="retention-block">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.retention.title') }}</h3>
          <span v-if="retentionStatus" class="text-xs px-2 py-0.5 rounded" :class="retentionStatus.cls" data-test="retention-status">{{ retentionStatus.label }}</span>
        </div>
        <dl data-density-values class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 text-sm">
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ invoice.retention_mode === 'percent' && invoice.retention_percent
              ? t('invoice.retention.summary_percent', { percent: formatPercent(invoice.retention_percent) })
              : t('invoice.retention.amount') }}</dt>
            <dd class="font-mono">{{ formatMoney(retentionState.amount, invoice.currency) }}</dd>
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.retention.due_date') }}</dt>
            <dd>{{ retentionState.due_date ? formatDate(retentionState.due_date) : t('invoice.retention.until_completion') }}</dd>
          </div>
          <div class="flex justify-between gap-3 font-semibold">
            <dt>{{ t('invoice.retention.amount_now') }}</dt>
            <dd class="font-mono">{{ formatMoney(retentionState.amount_now, invoice.currency) }}</dd>
          </div>
          <div v-if="!retentionState.paid" class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.retention.outstanding') }}</dt>
            <dd class="font-mono">{{ formatMoney(retentionState.outstanding, invoice.currency) }}</dd>
          </div>
          <div v-if="invoice.retention_note" class="sm:col-span-2 text-neutral-600 pt-1">{{ invoice.retention_note }}</div>
        </dl>
      </div>

      <Modal v-if="retentionDialogOpen" :title="t('invoice.retention.set_due_action')" width-class="max-w-sm" @close="retentionDialogOpen = false">
        <div class="space-y-3" data-test="retention-dialog">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.retention.due_date') }}</label>
            <DateInput v-model="retentionDueDraft" class="w-full h-10 px-3 border border-neutral-300 rounded-md" />
            <p class="text-xs text-neutral-500 mt-1">{{ t('invoice.retention.due_date_hint') }}</p>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.retention.note') }}</label>
            <input v-model="retentionNoteDraft" type="text" maxlength="255" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <DialogActions :actions="[
            { key: 'cancel', label: t('common.cancel'), icon: 'x', variant: 'neutral', run: () => { retentionDialogOpen = false } },
            { key: 'save', label: t('common.save'), icon: 'check', tier: 'primary', variant: 'primary', disabled: busy !== null, loading: busy === 'retention', run: saveRetention },
          ]" />
        </div>
      </Modal>

      <!-- Platby (#89) — evidence úhrad faktury -->
      <div v-if="paymentsRelevant() && (payments.length > 0 || (invoice.paid_total ?? 0) > 0)"
        class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <div class="px-5 py-3 border-b border-neutral-200 flex items-center justify-between gap-3">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.payments.title') }}</h3>
          <button v-if="canPartialPayment" @click="eetPayAvailable ? (eetAcceptOpen = true) : openPartialPayment()" :disabled="busy !== null"
            class="cursor-pointer text-xs px-2.5 py-1 border border-amber-500/50 text-amber-700 hover:bg-amber-50 rounded-md">
            + {{ t('invoice.payments.add') }}
          </button>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.paid_on') }}</th>
                <th class="px-4 py-2 text-right font-medium">{{ t('invoice.payments.amount') }}</th>
                <th class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.source') }}</th>
                <th class="px-4 py-2 text-left font-medium hidden md:table-cell">{{ t('invoice.payments.reference') }}</th>
                <th v-if="isProforma" class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.tax_doc') }}</th>
                <th class="px-4 py-2"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="p in payments" :key="p.id">
                <td class="px-4 py-2.5">{{ formatDate(p.paid_on) }}</td>
                <td class="px-4 py-2.5 text-right font-mono font-medium">{{ formatMoney(p.amount, p.currency) }}</td>
                <td class="px-4 py-2.5">
                  <span v-if="p.taken_over" data-test="payment-taken-over"
                    class="text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-600 cursor-help"
                    :title="t('invoice.payments.sources.' + p.source) + (p.note ? ': ' + p.note : '')">
                    {{ t('invoice.payments.taken_over') }}
                  </span>
                  <span v-else class="text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-600">
                    {{ t('invoice.payments.sources.' + p.source) }}
                  </span>
                  <RouterLink v-if="p.bank_statement_id" :to="`/bank/${p.bank_statement_id}`"
                    class="ml-1 text-xs text-primary-700 hover:underline">{{ t('invoice.payments.statement_link') }}</RouterLink>
                </td>
                <td class="px-4 py-2.5 hidden md:table-cell text-xs text-neutral-500">
                  <span v-if="p.variable_symbol" class="font-mono">VS {{ p.variable_symbol }}</span>
                  <span v-if="p.bank_reference" class="ml-1">{{ p.bank_reference }}</span>
                  <span v-if="p.note" class="block text-neutral-400">{{ p.note }}</span>
                </td>
                <td v-if="isProforma" class="px-4 py-2.5">
                  <RouterLink v-if="p.tax_document_invoice_id && p.tax_document_status !== 'cancelled'"
                    :to="`/invoices/${p.tax_document_invoice_id}`"
                    class="text-xs text-primary-700 hover:underline font-mono">
                    {{ p.tax_document_varsymbol || `#${p.tax_document_invoice_id}` }}
                    <span v-if="p.tax_document_status === 'draft'" class="text-neutral-400">({{ t('status.draft') }})</span>
                  </RouterLink>
                  <button v-else-if="taxDocApplicable && !p.prior_year && !p.tax_declared_by_origin && auth.canWrite('invoices') && !lockedForMe" @click="createTaxDocForPayment(p.id)"
                    :disabled="busy !== null"
                    class="cursor-pointer text-xs px-2 py-0.5 border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded">
                    {{ t('invoice.payments.create_tax_doc') }}
                  </button>
                  <span v-else class="text-xs text-neutral-400">—</span>
                </td>
                <td class="px-4 py-2.5 text-right">
                  <button v-if="auth.canWrite('invoices') && !lockedForMe && !p.bank_transaction_id && !p.cash_document_number && (!p.taken_over_locked || (p.money_s3_filler && canAdminEdit)) && !eetPaymentIds.has(p.id) && !(p.tax_document_invoice_id && p.tax_document_status !== 'cancelled')"
                    @click="deletePayment(p)" :disabled="busy !== null"
                    class="cursor-pointer text-xs text-danger-500 hover:text-danger-700"
                    :title="t('common.delete')">✕</button>
                  <span v-else-if="p.bank_transaction_id" class="text-xs text-neutral-300" :title="t('invoice.payments.locked_bank')">🔒</span>
                  <span v-else-if="p.cash_document_number" data-test="payment-locked-cash" class="text-xs text-neutral-300" :title="t('invoice.payments.locked_cash', { number: p.cash_document_number })">🔒</span>
                  <span v-else-if="p.taken_over_locked" data-test="payment-locked-taken-over" class="text-xs text-neutral-300" :title="t('invoice.payments.locked_taken_over')">🔒</span>
                  <span v-else-if="eetPaymentIds.has(p.id)" class="text-xs text-neutral-300" :title="t('eet.invoice.locked_eet')">🔒</span>
                </td>
              </tr>
            </tbody>
            <tfoot class="bg-neutral-50 text-sm">
              <tr>
                <td class="px-4 py-2 font-medium">{{ t('invoice.payments.paid_total') }}</td>
                <td class="px-4 py-2 text-right font-mono font-semibold">{{ formatMoney(invoice.paid_total ?? 0, invoice.currency) }}</td>
                <td :colspan="isProforma ? 4 : 3" class="px-4 py-2 text-right text-xs"
                  :class="remainingToPay > 0 ? 'text-amber-700' : 'text-success-600'">
                  {{ remainingToPay > 0
                    ? t('invoice.payments.remaining') + ': ' + formatMoney(remainingToPay, invoice.currency)
                    : (remainingToPay < -0.05 ? t('status.overpaid') + ' +' + formatMoney(-remainingToPay, invoice.currency) : t('status.paid')) }}
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>

      <div v-if="paymentsRelevant() && unrecordedBankTransactions.length > 0"
        class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <div class="px-5 py-3 border-b border-neutral-200">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.payments.bank_transactions_title') }}</h3>
          <p class="text-xs text-neutral-500 mt-1">{{ t('invoice.payments.bank_transactions_hint') }}</p>
        </div>
        <div class="hidden md:block overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.paid_on') }}</th>
                <th class="px-4 py-2 text-right font-medium">{{ t('invoice.payments.amount') }}</th>
                <th class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.source') }}</th>
                <th class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.counterparty') }}</th>
                <th class="px-4 py-2 text-left font-medium">{{ t('invoice.payments.reference') }}</th>
                <th class="px-4 py-2"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="tx in unrecordedBankTransactions" :key="tx.id">
                <td class="px-4 py-2.5">{{ formatDate(tx.posted_at) }}</td>
                <td class="px-4 py-2.5 text-right font-mono font-medium">{{ formatMoney(tx.amount, tx.currency ?? invoice.currency) }}</td>
                <td class="px-4 py-2.5">
                  <span class="text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-600">{{ bankSourceLabel(tx.statement_source) }}</span>
                </td>
                <td class="px-4 py-2.5 text-xs">
                  <div v-if="tx.counterparty_account" class="font-mono text-neutral-700">
                    {{ tx.counterparty_account }}<span v-if="tx.counterparty_bank">/{{ tx.counterparty_bank }}</span>
                  </div>
                  <div v-if="tx.counterparty_name" class="text-neutral-500">{{ tx.counterparty_name }}</div>
                </td>
                <td class="px-4 py-2.5 text-xs text-neutral-500">
                  <div>
                    <span v-if="tx.variable_symbol" class="font-mono">VS {{ tx.variable_symbol }}</span>
                    <span v-if="tx.constant_symbol" class="font-mono ml-1">/ KS {{ tx.constant_symbol }}</span>
                    <span v-if="tx.specific_symbol" class="font-mono ml-1">/ SS {{ tx.specific_symbol }}</span>
                  </div>
                  <div v-if="tx.description">{{ tx.description }}</div>
                  <div v-if="tx.bank_ref" class="text-neutral-400">{{ tx.bank_ref }}</div>
                </td>
                <td class="px-4 py-2.5 text-right">
                  <RouterLink :to="`/bank/${tx.statement_id}`" class="text-xs text-primary-700 hover:underline">
                    {{ t('invoice.payments.statement_link') }}
                  </RouterLink>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="md:hidden divide-y divide-neutral-100">
          <div v-for="tx in unrecordedBankTransactions" :key="`bank-${tx.id}`" class="p-4 space-y-2 text-sm">
            <div class="flex items-baseline justify-between gap-3">
              <span class="text-neutral-500">{{ formatDate(tx.posted_at) }}</span>
              <span class="font-mono font-medium">{{ formatMoney(tx.amount, tx.currency ?? invoice.currency) }}</span>
            </div>
            <div class="flex items-center justify-between gap-3">
              <span class="text-xs px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-600">{{ bankSourceLabel(tx.statement_source) }}</span>
              <RouterLink :to="`/bank/${tx.statement_id}`" class="text-xs text-primary-700 hover:underline">
                {{ t('invoice.payments.statement_link') }}
              </RouterLink>
            </div>
            <div class="text-xs">
              <div v-if="tx.counterparty_account" class="font-mono text-neutral-700">
                {{ tx.counterparty_account }}<span v-if="tx.counterparty_bank">/{{ tx.counterparty_bank }}</span>
              </div>
              <div v-if="tx.counterparty_name" class="text-neutral-500">{{ tx.counterparty_name }}</div>
            </div>
            <div class="text-xs text-neutral-500">
              <span v-if="tx.variable_symbol" class="font-mono">VS {{ tx.variable_symbol }}</span>
              <span v-if="tx.constant_symbol" class="font-mono ml-1">/ KS {{ tx.constant_symbol }}</span>
              <span v-if="tx.specific_symbol" class="font-mono ml-1">/ SS {{ tx.specific_symbol }}</span>
              <div v-if="tx.description">{{ tx.description }}</div>
              <div v-if="tx.bank_ref" class="text-neutral-400">{{ tx.bank_ref }}</div>
            </div>
          </div>
        </div>
      </div>

      <div v-else-if="paymentsLoaded && paymentsRelevant() && invoice.status === 'paid' && payments.length === 0 && !invoice.cash_documents?.length"
        class="bg-neutral-50 border border-neutral-200 rounded-lg px-5 py-4 text-sm text-neutral-600">
        {{ settledWithoutPaymentText }}
      </div>

      <div v-if="pendingEet && isDraft && !isZeroInvoice && eet.enabled.value" class="rounded-lg border border-primary-600/30 bg-primary-50 px-5 py-3 text-sm text-primary-700" data-test="eet-pending-hint">
        {{ t(pendingEet === 'qr' ? 'eet.invoice.pending_qr' : 'eet.invoice.pending_accept') }}
      </div>

      <EetInvoiceSummary v-if="eet.capabilities.value && (paymentsRelevant() || (invoice.invoice_type === 'credit_note' && !!invoice.parent_invoice_id))"
        :invoice-id="invoice.id" :refresh-key="eetRefresh" @loaded="onEetSummaryLoaded" />

      <div v-if="invoice.cash_documents?.length"
        class="bg-surface border border-neutral-200 rounded-lg px-5 py-4 shadow-sm text-sm space-y-1.5" data-invoice-cash-documents>
        <div v-for="doc in invoice.cash_documents" :key="doc.id" class="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span class="text-neutral-600">{{ t(doc.doc_type === 'out' ? 'invoice.cash_documents.paid_out' : 'invoice.cash_documents.paid_in') }}</span>
          <RouterLink
            :to="{ path: '/accounting/cash', query: { register_id: String(doc.register_id), q: doc.doc_number } }"
            :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']"
          >
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
            <span class="font-mono">{{ doc.doc_number }}</span>
          </RouterLink>
          <span class="text-neutral-500">{{ formatDate(doc.issue_date) }}</span>
          <span class="font-mono">{{ formatMoney(doc.total_amount, 'CZK') }}</span>
          <span v-if="doc.status === 'draft'" class="text-xs text-warning-700">{{ t('invoice.cash_documents.draft') }}</span>
          <button v-if="canPrintCashDocument(doc)" type="button" @click="printCashDocument(doc)"
            :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']">
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.printer" /></svg>
            {{ t('cash.print') }}
          </button>
        </div>
      </div>

      <!-- CZK přepočet pro faktury v cizí měně -->
      <div v-if="invoice.czk_recap" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">
          {{ t('invoice.czk_recap.title') }}
        </h3>
        <p class="text-xs text-neutral-500 mb-3">
          {{ t('invoice.czk_recap.rate_info', {
            rate: formatRate(invoice.czk_recap.rate),
            currency: invoice.currency,
            date: formatDate(invoice.czk_recap.rate_date),
          }) }}
          <span v-if="invoice.czk_recap.fallback_used" class="text-warning-600">
            ({{ t('invoice.czk_recap.fallback_note') }})
          </span>
        </p>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <dl data-density-values class="space-y-1 text-sm">
            <div v-for="b in invoice.czk_recap.breakdown" :key="'cb'+b.rate" class="flex justify-between">
              <dt class="text-neutral-500">{{ t('invoice.totals.base') }} {{ formatPercent(b.rate) }}</dt>
              <dd class="font-mono">{{ formatMoney(b.base_czk, 'CZK') }}</dd>
            </div>
            <div v-for="b in invoice.czk_recap.breakdown" :key="'cv'+b.rate" v-show="b.vat_czk !== 0" class="flex justify-between">
              <dt class="text-neutral-500">{{ t('invoice.totals.vat') }} {{ formatPercent(b.rate) }}</dt>
              <dd class="font-mono">{{ formatMoney(b.vat_czk, 'CZK') }}</dd>
            </div>
          </dl>
          <dl data-density-values class="space-y-1 text-sm">
            <div class="flex justify-between font-semibold">
              <dt>{{ t('invoice.totals.without_vat') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.czk_recap.total_without_vat_czk, 'CZK') }}</dd>
            </div>
            <div class="flex justify-between font-semibold">
              <dt>{{ t('invoice.totals.vat_total') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.czk_recap.total_vat_czk, 'CZK') }}</dd>
            </div>
            <div class="flex justify-between border-t border-neutral-300 pt-2 mt-2 text-lg font-semibold text-primary-700">
              <dt>{{ t('invoice.totals.total') }}</dt>
              <dd class="font-mono">{{ formatMoney(invoice.czk_recap.total_with_vat_czk, 'CZK') }}</dd>
            </div>
          </dl>
        </div>
      </div>

      <div v-if="invoice.note_below_items" data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-2">{{ t('invoice.note') }}</h3>
        <p class="text-sm text-neutral-700 whitespace-pre-wrap">{{ invoice.note_below_items }}</p>
      </div>

      <!-- Daňové zařazení — co jde nastavit v editoru, musí být vidět i v detailu.
           Dřív tu byl jen proužek s kategorií výnosu a zbytek (klasifikace plnění,
           zjednodušený doklad § 30, ceny včetně DPH, osvobození od daně z příjmů)
           nešlo bez otevření editoru zkontrolovat. -->
      <div data-density-card class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-3">{{ t('invoice.classification.section') }}</h3>
        <dl data-density-values class="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-1.5 text-sm">
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.reverse_charge') }}</dt>
            <dd class="font-medium text-right" :class="invoice.reverse_charge ? 'text-warning-600' : 'text-neutral-700'">
              {{ invoice.reverse_charge ? t('common.yes') : t('common.no') }}
            </dd>
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.classification.vat_classification') }}</dt>
            <dd class="font-medium text-right text-neutral-700">
              <template v-if="invoice.vat_classification_code">
                <span class="font-mono">{{ invoice.vat_classification_code }}</span>
                <span v-if="vatClassificationLabel" class="ml-1 text-neutral-400">{{ vatClassificationLabel }}</span>
              </template>
              <span v-else class="text-neutral-400">{{ t('invoice.classification.no_vat_class') }}</span>
            </dd>
          </div>
          <div v-if="stockEnabled && invoice.price_level_id != null" class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.price_level.label') }}</dt>
            <dd class="font-medium text-right">{{ priceLevelName ?? '…' }}</dd>
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ showsSimplifiedTaxFlag ? t('invoice.simplified_document') : t('invoice.without_customer') }}</dt>
            <dd class="font-medium text-right">{{ (showsSimplifiedTaxFlag ? invoice.is_simplified : invoice.client_is_walk_in) ? t('common.yes') : t('common.no') }}</dd>
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.prices_include_vat') }}</dt>
            <dd class="font-medium text-right">{{ invoice.prices_include_vat ? t('common.yes') : t('common.no') }}</dd>
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.classification.income_tax_exempt') }}</dt>
            <dd class="font-medium text-right" :class="invoice.income_tax_exempt ? 'text-warning-600' : 'text-neutral-700'">
              {{ invoice.income_tax_exempt ? t('common.yes') : t('common.no') }}
              <span v-if="invoice.income_tax_exempt && invoice.income_tax_exempt_reason" class="block text-xs font-normal text-neutral-400">{{ invoice.income_tax_exempt_reason }}</span>
            </dd>
          </div>
          <div class="flex justify-between gap-3">
            <dt class="text-neutral-500">{{ t('invoice.classification.revenue_category') }}</dt>
            <dd class="font-medium text-right text-neutral-700">
              <template v-if="invoice.revenue_category_label">
                {{ invoice.revenue_category_label }}
                <span class="text-neutral-400">({{ invoice.revenue_category_code }})</span>
              </template>
              <span v-else class="text-neutral-400">—</span>
            </dd>
          </div>
        </dl>
      </div>

      <!-- Výkaz víceprací -->
      <div v-if="workReport" id="invoice-work-report" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden scroll-mt-4">
        <header class="px-5 py-3 border-b border-neutral-200 flex items-baseline justify-between gap-3">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.work_report') }}</h3>
          <span class="text-sm text-neutral-700">{{ workReport.title }}</span>
        </header>
        <div v-if="workReport.billing_snapshot" class="px-5 py-3 space-y-3">
          <p v-if="workReport.billing_period" class="text-sm text-neutral-500">{{ t('work_report_billing.period') }}: {{ formatPeriod(workReport.billing_period) }}</p>
          <p v-if="workReport.billing_error" class="text-sm text-warning-600" data-test="billing-error">{{ t('work_report_billing.invalid', { message: workReport.billing_error }) }}</p>
          <p v-else-if="workReport.billing_stale" class="text-sm text-warning-600">{{ t('work_report_billing.stale') }}</p>
          <BillingRecap v-if="workReport.billing_preview" :preview="workReport.billing_preview" :currency="invoice.currency" :prices-include-vat="!!invoice.prices_include_vat" />
        </div>
        <!-- Desktop: tabulka -->
        <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-sm table-sticky-first" :class="{ 'wr-compact': workReport.effective_display_options?.compact }">
          <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide">
            <tr>
              <th class="text-left px-5 py-2 font-medium">{{ t('invoice.wr_description') }}</th>
              <th v-if="workReport.effective_display_options?.date !== false && wrHasDates" class="text-left px-4 py-2 font-medium w-32">{{ t('invoice.wr_date') }}</th>
              <th v-if="workReport.effective_display_options?.hours !== false" class="text-right px-4 py-2 font-medium w-28">{{ t('invoice.wr_hours') }}</th>
              <th v-if="wrShow.rate" class="text-right px-4 py-2 font-medium w-32">{{ t('invoice.wr_rate') }}</th>
              <th v-if="wrShow.amount" class="text-right px-5 py-2 font-medium w-36">{{ t('invoice.wr_total') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="(it, i) in workReport.items" :key="i">
              <td class="px-5 py-2 text-neutral-800 whitespace-pre-wrap">{{ it.description }}</td>
              <td v-if="workReport.effective_display_options?.date !== false && wrHasDates" class="px-4 py-2 text-neutral-600 whitespace-nowrap">{{ formatDate(it.work_date) }}</td>
              <td v-if="workReport.effective_display_options?.hours !== false" class="px-4 py-2 text-right font-mono">{{ (it.duration_minutes != null ? formatDuration(it.duration_minutes) : Number(it.hours).toLocaleString('cs', { minimumFractionDigits: 2, maximumFractionDigits: 2 })) }}</td>
              <td v-if="wrShow.rate" class="px-4 py-2 text-right font-mono">{{ formatHourlyRate(it.rate, invoice.currency) }}</td>
              <td v-if="wrShow.amount" class="px-5 py-2 text-right font-mono">{{ formatMoney(workRowTotal(it), invoice.currency) }}</td>
            </tr>
            <tr v-if="workReport.effective_display_options?.hours !== false || workReport.effective_display_options?.amount !== false" class="bg-neutral-50 font-semibold">
              <td class="px-5 py-2 text-right" :colspan="workReport.effective_display_options?.date !== false && wrHasDates ? 2 : 1">{{ t('invoice.totals.total') }}</td>
              <td v-if="workReport.effective_display_options?.hours !== false" class="px-4 py-2 text-right font-mono">{{ durationTotal(workReport.items) ?? workReport.total_hours.toLocaleString('cs', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }} h</td>
              <td v-if="wrShow.rate"></td>
              <td v-if="wrShow.amount" class="px-5 py-2 text-right font-mono">{{ formatMoney(workReport.total_amount, invoice.currency) }}</td>
            </tr>
          </tbody>
        </table>
        </div>

        <!-- Mobile: stack karet -->
        <div class="md:hidden divide-y divide-neutral-100" :class="{ 'wr-compact': workReport.effective_display_options?.compact }">
          <div v-for="(it, i) in workReport.items" :key="`m-${i}`" class="p-3 space-y-1">
            <div class="text-sm whitespace-pre-wrap text-neutral-800">{{ it.description }}</div>
            <div class="flex items-baseline justify-between text-xs text-neutral-500">
              <span v-if="workReport.effective_display_options?.date !== false && wrHasDates" class="font-mono">{{ formatDate(it.work_date) }}</span>
              <span v-else></span>
              <span>
                <span v-if="wrShow.hours" class="font-mono text-neutral-700">{{ (it.duration_minutes != null ? formatDuration(it.duration_minutes) : Number(it.hours).toLocaleString('cs', { minimumFractionDigits: 2, maximumFractionDigits: 2 })) }} h</span>
                <span v-if="wrShow.hours && wrShow.rate" class="text-neutral-400 mx-1.5">·</span>
                <span v-if="wrShow.rate" class="font-mono">{{ formatHourlyRate(it.rate, invoice.currency) }}</span>
                <span v-if="wrShow.amount && (wrShow.hours || wrShow.rate)" class="text-neutral-400 mx-1.5">·</span>
                <span v-if="wrShow.amount" class="font-mono font-semibold text-neutral-900">{{ formatMoney(workRowTotal(it), invoice.currency) }}</span>
              </span>
            </div>
          </div>
          <div v-if="workReport.effective_display_options?.hours !== false || workReport.effective_display_options?.amount !== false" class="bg-neutral-50 p-3 flex items-center justify-between font-semibold">
            <span v-if="workReport.effective_display_options?.hours !== false" class="font-mono">Σ {{ durationTotal(workReport.items) ?? workReport.total_hours.toLocaleString('cs', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }} h</span>
            <span v-if="wrShow.amount" class="font-mono">{{ formatMoney(workReport.total_amount, invoice.currency) }}</span>
          </div>
        </div>
      </div>

      <!-- Výkaz materiálu -->
      <div v-if="workReport && workReport.material_total > 0" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <header class="px-5 py-3 border-b border-neutral-200 flex items-baseline justify-between gap-3">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.work_report_material') }}</h3>
          <span class="text-sm text-neutral-700">{{ workReport.material_title }}</span>
        </header>
        <!-- Desktop: tabulka -->
        <div class="hidden md:block overflow-x-auto">
          <table class="w-full text-sm table-sticky-first">
            <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide">
              <tr>
                <th class="text-left px-5 py-2 font-medium">{{ t('invoice.wr_description') }}</th>
                <th class="text-right px-4 py-2 font-medium w-24">{{ t('invoice.wr_material_qty') }}</th>
                <th class="text-left px-4 py-2 font-medium w-20">{{ t('invoice.wr_material_unit') }}</th>
                <th class="text-right px-4 py-2 font-medium w-32">{{ t('invoice.wr_material_unit_price') }}</th>
                <th class="text-right px-5 py-2 font-medium w-36">{{ t('invoice.wr_total') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="(m, i) in workReport.materials" :key="i">
                <td class="px-5 py-2 text-neutral-800 whitespace-pre-wrap">{{ m.description }}</td>
                <td class="px-4 py-2 text-right font-mono">{{ Number(m.quantity).toLocaleString('cs', { maximumFractionDigits: 3 }) }}</td>
                <td class="px-4 py-2 text-neutral-600">{{ unitLabel(m.unit) }}</td>
                <td class="px-4 py-2 text-right font-mono">{{ formatUnitPrice(m.unit_price, invoice.currency) }}</td>
                <td class="px-5 py-2 text-right font-mono">{{ formatMoney(Number(m.total_amount ?? Number(m.quantity) * Number(m.unit_price)), invoice.currency) }}</td>
              </tr>
              <tr class="bg-neutral-50 font-semibold">
                <td class="px-5 py-2 text-right" colspan="4">{{ t('invoice.totals.total') }}</td>
                <td class="px-5 py-2 text-right font-mono">{{ formatMoney(workReport.material_total, invoice.currency) }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Mobile: stack karet -->
        <div class="md:hidden divide-y divide-neutral-100">
          <div v-for="(m, i) in workReport.materials" :key="`mm-${i}`" class="p-3 space-y-1">
            <div class="text-sm whitespace-pre-wrap text-neutral-800">{{ m.description }}</div>
            <div class="flex items-baseline justify-between text-xs text-neutral-500">
              <span class="font-mono">{{ Number(m.quantity).toLocaleString('cs', { maximumFractionDigits: 3 }) }} {{ unitLabel(m.unit) }}</span>
              <span>
                <span class="font-mono">{{ formatUnitPrice(m.unit_price, invoice.currency) }}</span>
                <span class="text-neutral-400 mx-1.5">·</span>
                <span class="font-mono font-semibold text-neutral-900">{{ formatMoney(Number(m.total_amount ?? Number(m.quantity) * Number(m.unit_price)), invoice.currency) }}</span>
              </span>
            </div>
          </div>
          <div class="bg-neutral-50 p-3 flex items-center justify-end font-semibold">
            <span class="font-mono">{{ formatMoney(workReport.material_total, invoice.currency) }}</span>
          </div>
        </div>
      </div>

      <!-- Stav schválení výkazu — viditelné jen pokud projekt vyžaduje + výkaz existuje -->
      <div v-if="requiresApproval" class="bg-surface border border-neutral-200 rounded-lg shadow-sm">
        <header class="px-5 py-3 border-b border-neutral-200">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.approval.section_title') }}</h3>
        </header>
        <div class="px-5 py-4">
          <div class="flex flex-wrap items-start justify-between gap-4">
            <dl data-density-values class="space-y-1.5 text-sm flex-1 min-w-[260px]">
              <div class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">{{ t('invoice.approval.current_status') }}</dt>
                <dd>
                  <span class="inline-block px-2 py-0.5 rounded text-xs font-medium" :class="approvalBadgeClass">
                    {{ t('invoice.approval.status_' + approvalStatus) }}
                  </span>
                </dd>
              </div>
              <div v-if="invoice.approval_requested_at" class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">{{ t('invoice.approval.requested_at') }}</dt>
                <dd class="font-mono text-xs">{{ invoice.approval_requested_at }}</dd>
              </div>
              <div v-if="invoice.approval_token_expires_at && approvalStatus === 'requested'" class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">{{ t('invoice.approval.expires_at') }}</dt>
                <dd class="font-mono text-xs"
                  :class="approvalTokenExpired ? 'text-warning-600 font-semibold' : ''">
                  {{ invoice.approval_token_expires_at }}
                  <span v-if="approvalTokenExpired" class="ml-1">({{ t('invoice.approval.status_expired') }})</span>
                </dd>
              </div>
              <div v-if="invoice.approval_reminder_count > 0" class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">{{ t('invoice.approval.reminders_sent') }}</dt>
                <dd class="text-xs">
                  {{ invoice.approval_reminder_count }}×
                  <span v-if="invoice.approval_reminder_at" class="text-neutral-500">
                    ({{ t('invoice.approval.last_reminder') }}: {{ invoice.approval_reminder_at }})
                  </span>
                </dd>
              </div>
              <div v-if="invoice.approval_decided_at" class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">{{ t('invoice.approval.decided_at') }}</dt>
                <dd class="font-mono text-xs">{{ invoice.approval_decided_at }}</dd>
              </div>
              <div v-if="invoice.approval_decided_by_email" class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">{{ t('invoice.approval.decided_by') }}</dt>
                <dd class="text-xs">{{ invoice.approval_decided_by_email }}</dd>
              </div>
              <div v-if="invoice.approval_rejection_reason" class="flex items-baseline gap-3">
                <dt class="text-neutral-500 w-32">
                  {{ approvalStatus === 'rejected'
                      ? t('invoice.approval.rejection_reason')
                      : t('invoice.approval.comment') }}
                </dt>
                <dd class="text-sm whitespace-pre-wrap"
                  :class="approvalStatus === 'rejected' ? 'text-danger-600' : 'text-neutral-700'">
                  {{ invoice.approval_rejection_reason }}
                </dd>
              </div>
            </dl>
            <button v-if="isAdmin" @click="openApprovalStatusModal" :disabled="busy !== null"
              class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md">
              {{ t('invoice.approval.change_status') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Approval status modal (admin) -->
      <div v-if="approvalStatusOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
        <div data-density-card class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
          <h3 class="text-lg font-semibold mb-3">{{ t('invoice.approval.modal_title') }}</h3>
          <p class="text-sm text-neutral-600 mb-3">{{ t('invoice.approval.modal_hint') }}</p>
          <div class="space-y-2 mb-4">
            <label v-for="opt in (['none','approved','rejected'] as const)" :key="opt"
              class="flex items-start gap-2 p-3 border rounded-md cursor-pointer"
              :class="approvalStatusDraft === opt ? 'border-primary-500 bg-primary-50' : 'border-neutral-200'">
              <input type="radio" v-model="approvalStatusDraft" :value="opt" class="mt-1" />
              <div>
                <div class="font-medium text-sm">{{ t('invoice.approval.status_' + opt) }}</div>
                <div class="text-xs text-neutral-500">{{ t('invoice.approval.modal_desc_' + opt) }}</div>
              </div>
            </label>
          </div>
          <div v-if="approvalStatusDraft === 'rejected'" class="mb-4">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.approval.rejection_reason') }} *</label>
            <textarea v-model="approvalRejectReason" rows="2" required
              class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
          </div>
          <div v-else-if="approvalStatusDraft === 'approved'" class="mb-4">
            <label class="block text-sm font-medium text-neutral-700 mb-1">
              {{ t('invoice.approval.comment') }}
              <span class="text-xs text-neutral-500 font-normal">({{ t('invoice.approval.comment_optional') }})</span>
            </label>
            <textarea v-model="approvalRejectReason" rows="2"
              class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
          </div>
          <div class="flex justify-end gap-2">
            <button @click="approvalStatusOpen = false" class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 rounded-md text-neutral-700 hover:bg-neutral-50">{{ t('common.cancel') }}</button>
            <button @click="updateApprovalStatus" :disabled="busy !== null"
              class="cursor-pointer px-4 h-9 text-sm bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">
              {{ busy === 'approval-status' ? '…' : t('common.save') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Přílohy emailu (PDF/Office/obrázky se přibalí při odeslání faktury) -->
      <div v-if="invoice && attachmentsAvailable(invoice)"
           class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <button type="button" @click="attachmentsOpen = !attachmentsOpen"
          class="w-full px-5 py-3 flex items-center justify-between text-left hover:bg-neutral-50 cursor-pointer gap-3"
          :class="attachmentsOpen ? 'border-b border-neutral-200' : ''">
          <span class="min-w-0">
            <span class="flex items-center gap-2">
              <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">
                {{ t('invoice.attachments.title') }}
              </h3>
              <span class="text-xs text-neutral-400">{{ attachments.length }}</span>
            </span>
            <span v-if="attachmentsOpen" class="block text-xs text-neutral-500 mt-0.5">{{ t('invoice.attachments.hint') }}</span>
          </span>
          <svg class="w-4 h-4 text-neutral-400 shrink-0 transition-transform" :class="attachmentsOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </button>

        <ul v-if="attachmentsOpen && attachments.length > 0" class="divide-y divide-neutral-100">
          <li v-for="a in attachments" :key="a.id" class="px-5 py-2.5 text-sm flex items-center gap-3">
            <svg class="w-4 h-4 text-neutral-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round"
                    d="M15.172 7l-6.586 6.586a2 2 0 1 0 2.828 2.828l6.414-6.414a4 4 0 1 0-5.656-5.656L5.05 11.05a6 6 0 1 0 8.486 8.486L20 13"/>
            </svg>
            <span class="text-neutral-700 text-xs flex-1 truncate" :title="a.original_name">{{ a.original_name }}</span>
            <span class="text-neutral-400 text-xs whitespace-nowrap">{{ formatBytes(a.size_bytes) }}</span>
            <span class="text-neutral-400 text-xs whitespace-nowrap hidden md:inline">
              {{ a.uploaded_at.replace('T', ' ').slice(0, 16) }}
            </span>
            <a :href="invoicesApi.attachmentUrl(invoice!.id, a.id, false)" target="_blank"
               class="text-xs text-primary-600 hover:text-primary-700 font-medium inline-flex items-center gap-1">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round"
                      d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
              {{ t('common.view') }}
            </a>
            <a :href="invoicesApi.attachmentUrl(invoice!.id, a.id, true)"
               class="text-xs text-primary-600 hover:text-primary-700 font-medium inline-flex items-center gap-1">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round"
                      d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
              </svg>
              {{ t('common.download') }}
            </a>
            <button v-if="!lockedForMe" @click="deleteAttachment(a)" type="button"
                    class="text-xs text-danger-500 hover:text-danger-600 cursor-pointer inline-flex items-center gap-1">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round"
                      d="M10 11v6m4-6v6m1 5H9a2 2 0 0 1-2-2V7h10v13a2 2 0 0 1-2 2zM5 7h14l-1-3H6L5 7z"/>
              </svg>
              {{ t('common.delete') }}
            </button>
          </li>
        </ul>

        <div v-show="attachmentsOpen" class="px-5 py-3"
             :class="attachmentsDragOver ? 'bg-primary-50' : 'bg-neutral-50/50'"
             @dragover.prevent="attachmentsDragOver = true"
             @dragleave.prevent="attachmentsDragOver = false"
             @drop="onAttachmentDrop">
          <label class="flex flex-col md:flex-row items-stretch md:items-center gap-2 md:gap-3 cursor-pointer">
            <input ref="attachmentInput" type="file" multiple
                   class="hidden"
                   @change="onAttachmentInputChange" />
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

      <!-- Originál PDF dokladu (import iDoklad/Fakturoid nebo ruční nahrání) — oddělený od našeho rendered PDF -->
      <div v-if="invoice && (invoice.imported_pdf_path || canManageOriginalPdf)"
           class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden"
           :class="originalPdfDragOver ? 'ring-2 ring-primary-300' : ''"
           data-test="invoice-original-pdf"
           @dragover.prevent="canManageOriginalPdf && (originalPdfDragOver = true)"
           @dragleave.prevent="originalPdfDragOver = false"
           @drop="onOriginalPdfDrop">
        <input v-if="canManageOriginalPdf" ref="originalPdfInput" type="file" accept="application/pdf,.pdf"
               class="hidden" @change="onOriginalPdfInputChange" />
        <div class="px-4 sm:px-5 py-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div class="flex items-center gap-2 min-w-0">
            <svg class="w-5 h-5 text-neutral-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M7 21h10a2 2 0 0 0 2-2V9.414a1 1 0 0 0-.293-.707l-5.414-5.414A1 1 0 0 0 12.586 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2z"/></svg>
            <div class="min-w-0">
              <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.imported_pdf.title') }}</h3>
              <div v-if="invoice.imported_pdf_path" class="text-xs text-neutral-500 truncate" :title="invoice.imported_pdf_original_name || 'invoice.pdf'">
                {{ invoice.imported_pdf_original_name || 'invoice.pdf' }}
                <template v-if="Number(invoice.imported_pdf_size_bytes)"> · {{ formatBytes(Number(invoice.imported_pdf_size_bytes)) }}</template>
              </div>
              <div v-else class="text-xs text-neutral-500">
                {{ t('invoice.imported_pdf.missing') }}
                <span class="max-sm:hidden">{{ t('invoice.imported_pdf.drop_here') }}</span>
              </div>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-2 shrink-0">
            <template v-if="invoice.imported_pdf_path">
              <button type="button" @click="importedPdfPreview.toggle()"
                class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                {{ importedPdfPreviewOpen ? t('invoice.imported_pdf.hide') : t('invoice.imported_pdf.show') }}
              </button>
              <a :href="invoicesApi.importedPdfUrl(invoice.id, false)" target="_blank"
                 class="cursor-pointer px-3 h-9 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap">
                <svg class="w-4 h-4 text-primary-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                {{ t('common.download') }}
              </a>
              <template v-if="canManageOriginalPdf">
                <button type="button" :disabled="originalPdfBusy" data-test="original-pdf-replace"
                  @click="originalPdfInput?.click()"
                  class="cursor-pointer px-3 h-9 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap disabled:opacity-50 disabled:cursor-not-allowed">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-8l-4-4m0 0l-4 4m4-4v12"/></svg>
                  {{ originalPdfBusy ? t('invoice.imported_pdf.uploading') : t('invoice.imported_pdf.replace') }}
                </button>
                <button type="button" :disabled="originalPdfBusy" data-test="original-pdf-remove"
                  @click="removeOriginalPdf"
                  class="cursor-pointer px-3 h-9 text-sm border border-danger-300 text-danger-600 hover:bg-danger-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap disabled:opacity-50 disabled:cursor-not-allowed">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 11v6m4-6v6m1 5H9a2 2 0 0 1-2-2V7h10v13a2 2 0 0 1-2 2zM5 7h14l-1-3H6L5 7z"/></svg>
                  {{ t('invoice.imported_pdf.remove') }}
                </button>
              </template>
            </template>
            <button v-else-if="canManageOriginalPdf" type="button" :disabled="originalPdfBusy" data-test="original-pdf-upload"
              @click="originalPdfInput?.click()"
              class="cursor-pointer px-3 h-9 text-sm border border-primary-300 text-primary-600 hover:bg-primary-50 rounded-md inline-flex items-center gap-1.5 whitespace-nowrap disabled:opacity-50 disabled:cursor-not-allowed">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-8l-4-4m0 0l-4 4m4-4v12"/></svg>
              {{ originalPdfBusy ? t('invoice.imported_pdf.uploading') : t('invoice.imported_pdf.upload') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Historie PDF -->
      <div v-if="pdfHistory.length > 0" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <button type="button" @click="pdfHistoryOpen = !pdfHistoryOpen"
          class="w-full px-5 py-3 flex items-center justify-between text-left hover:bg-neutral-50 cursor-pointer"
          :class="pdfHistoryOpen ? 'border-b border-neutral-200' : ''">
          <span class="flex items-center gap-2">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.pdf_history.title') }}</h3>
            <span class="text-xs text-neutral-400">{{ pdfHistory.length }}</span>
          </span>
          <svg class="w-4 h-4 text-neutral-400 transition-transform" :class="pdfHistoryOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </button>
        <ul v-show="pdfHistoryOpen" class="divide-y divide-neutral-100">
          <li v-for="p in pdfHistory" :key="p.id"
              class="px-4 sm:px-5 py-2.5 text-sm flex flex-col gap-1.5 md:flex-row md:items-center md:gap-3">
            <!-- Badge + název souboru -->
            <div class="flex items-center gap-2 min-w-0 md:flex-1">
              <span v-if="p.was_sent" class="shrink-0 text-xs px-2 py-0.5 rounded font-medium bg-success-50 text-success-600 inline-flex items-center gap-1">
                <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 8l7.89 5.26a2 2 0 0 0 2.22 0L21 8M5 19h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2z"/></svg>
                {{ t('invoice.pdf_history.sent') }}
              </span>
              <span v-else class="shrink-0 text-xs px-2 py-0.5 rounded font-medium bg-neutral-100 text-neutral-600">{{ pdfReasonLabel(p.reason) }}</span>
              <span class="text-neutral-700 text-xs min-w-0 break-all md:truncate" :title="p.filename">{{ p.filename }}</span>
            </div>
            <!-- Meta: velikost · datum · příjemci -->
            <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-neutral-400 md:flex-nowrap md:whitespace-nowrap">
              <span>{{ formatBytes(p.size_bytes) }}</span>
              <span>{{ p.archived_at.replace('T', ' ').slice(0, 19) }}</span>
              <span v-if="p.was_sent && p.sent_to && p.sent_to.length" class="text-neutral-500 break-all md:truncate md:max-w-xs" :title="p.sent_to.join(', ')">→ {{ p.sent_to.join(', ') }}</span>
            </div>
            <!-- Akce -->
            <div class="flex items-center gap-4">
              <a :href="invoicesApi.archivedPdfUrl(invoice!.id, p.id, false)" target="_blank"
                 class="text-xs text-primary-600 hover:text-primary-700 font-medium inline-flex items-center gap-1">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                {{ t('common.view') }}
              </a>
              <a :href="invoicesApi.archivedPdfUrl(invoice!.id, p.id, true)"
                 class="text-xs text-primary-600 hover:text-primary-700 font-medium inline-flex items-center gap-1">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                {{ t('common.download') }}
              </a>
            </div>
          </li>
        </ul>
      </div>

      <!-- Elektronický podpis dokumentu -->
      <div v-if="canManageSignatureSelection" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <button type="button" @click="signingOpen = !signingOpen"
          class="w-full px-5 py-3 flex items-center justify-between gap-3 text-left hover:bg-neutral-50 cursor-pointer"
          :class="signingOpen ? 'border-b border-neutral-200' : ''">
          <span class="min-w-0">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.signing.title') }}</h3>
            <span v-if="signingOpen" class="block text-xs text-neutral-500 mt-0.5">{{ t('invoice.signing.hint') }}</span>
          </span>
          <svg class="w-4 h-4 text-neutral-400 shrink-0 transition-transform" :class="signingOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </button>
        <template v-if="signingOpen">
        <div v-if="signatureSelectionLoading && signatureSelectionRows.some(row => !signatureSelection(row.entityType))"
          class="px-5 py-4 text-sm text-neutral-500">
          {{ t('common.loading') }}
        </div>
        <div v-else class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead class="bg-neutral-50 text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-5 py-2 text-left font-medium">{{ t('invoice.signing.output') }}</th>
                <th class="px-3 py-2 text-left font-medium">{{ t('settings.signing_output_selection_source') }}</th>
                <th class="px-3 py-2 text-left font-medium">{{ t('settings.signing_output_profile') }}</th>
                <th class="px-3 py-2 text-left font-medium">{{ t('invoice.signing.effective') }}</th>
                <th class="px-5 py-2 w-24"></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="row in signatureSelectionRows" :key="row.entityType">
                <td class="px-5 py-2 font-medium text-neutral-800">{{ row.label }}</td>
                <td class="px-3 py-2">
                  <select
                    :value="signatureSelection(row.entityType)?.selection_source || 'inherit'"
                    @change="setSignatureSelectionSource(row.entityType, ($event.target as HTMLSelectElement).value as PdfSignatureDocumentSelectionSource)"
                    class="h-8 w-48 px-2 border border-neutral-300 rounded-md text-xs bg-surface">
                    <option value="inherit">{{ t('invoice.signing.source_inherit') }}</option>
                    <option value="logged_in_user">{{ t('settings.signing_output_source_logged_in_user') }}</option>
                    <option value="admin_profile_settings">{{ t('settings.signing_output_source_admin_profile_settings') }}</option>
                  </select>
                </td>
                <td class="px-3 py-2">
                  <select
                    v-if="isAdmin && signatureSelection(row.entityType)?.selection_source === 'admin_profile_settings'"
                    :value="signatureSelection(row.entityType)?.admin_profile_id || ''"
                    @change="setSignatureAdminProfile(row.entityType, ($event.target as HTMLSelectElement).value ? Number(($event.target as HTMLSelectElement).value) : null)"
                    class="h-8 w-48 px-2 border border-neutral-300 rounded-md text-xs bg-surface">
                    <option value="">{{ t('invoice.signing.admin_profile_inherited') }}</option>
                    <option v-for="profile in adminSigningProfiles" :key="profile.id" :value="profile.id">
                      {{ profile.name }} ({{ profile.code }})
                    </option>
                  </select>
                  <span v-else class="text-neutral-500">
                    {{ signatureSelection(row.entityType)?.selection_source === 'admin_profile_settings'
                      ? t('invoice.signing.admin_profile_inherited')
                      : '—' }}
                  </span>
                </td>
                <td class="px-3 py-2 text-neutral-600">
                  <template v-if="signatureSelection(row.entityType)">
                    {{ signatureSelectionSourceLabel(signatureSelection(row.entityType)!.effective_selection_source) }}
                    <span v-if="signatureSelection(row.entityType)!.effective_selection_source === 'admin_profile_settings'"
                      class="text-neutral-400">
                      · {{ signatureProfileName(signatureSelection(row.entityType)!.effective_admin_profile_id) }}
                    </span>
                  </template>
                </td>
                <td class="px-5 py-2 text-right">
                  <button @click="saveSignatureSelection(row.entityType)" type="button"
                    :disabled="signatureSelectionSaving === row.entityType || !signatureSelection(row.entityType)"
                    class="cursor-pointer text-primary-600 hover:text-primary-700 disabled:opacity-50">
                    {{ signatureSelectionSaving === row.entityType ? t('common.loading') : t('common.save') }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        </template>
      </div>

      <!-- Aktivita -->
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
                    <span class="text-xs px-2 py-0.5 rounded font-medium" :class="actionColor(a.action)">{{ actionLabel(a.action) }}</span>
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
                <span class="text-xs px-2 py-0.5 rounded font-medium" :class="actionColor(a.action)">{{ actionLabel(a.action) }}</span>
                <span class="font-mono text-xs text-neutral-400 whitespace-nowrap">{{ a.created_at.replace('T', ' ').slice(0, 19) }}</span>
              </div>
              <div class="text-xs text-neutral-500">{{ a.user_name || '—' }}</div>
              <div v-if="a.payload" class="text-xs text-neutral-600 break-all whitespace-pre-wrap leading-snug">{{ payloadText(a.payload) }}</div>
            </li>
          </ul>
        </div>
      </div>

      <!-- SMTP analýza (admin + zapnutá log analýza; lazy-load na rozbalení) -->
      <div v-if="invoice && auth.isSuperadmin && smtpEnabled" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <button type="button" @click="toggleSmtp"
          class="w-full px-5 py-3 flex items-center justify-between text-left hover:bg-neutral-50 cursor-pointer"
          :class="smtpOpen ? 'border-b border-neutral-200' : ''">
          <span class="flex items-center gap-2">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('invoice.smtp_log.title') }}</h3>
            <span v-if="smtpData?.sent" class="text-xs text-neutral-400">{{ smtpData.events.length }}</span>
          </span>
          <svg class="w-4 h-4 text-neutral-400 transition-transform" :class="smtpOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </button>
        <div v-show="smtpOpen" class="px-5 py-4">
          <div v-if="smtpLoading" class="text-sm text-neutral-500 py-4 text-center">{{ t('common.loading') }}</div>

          <template v-else-if="smtpData">
            <p v-if="!smtpData.sent" class="text-sm text-neutral-500">{{ t('invoice.smtp_log.not_sent') }}</p>

            <template v-else>
              <p class="text-xs text-neutral-400 mb-3">{{ t('invoice.smtp_log.hint') }}<span v-if="smtpData.connector"> · {{ smtpData.connector.label }}</span></p>

              <!-- Per-příjemce souhrn -->
              <div class="flex flex-wrap gap-2 mb-4">
                <div v-for="r in smtpData.recipients" :key="r.recipient"
                     class="text-xs px-2.5 py-1.5 rounded-md border border-neutral-200 flex items-center gap-2">
                  <span class="font-mono text-neutral-700 break-all">{{ r.recipient }}</span>
                  <span v-if="r.last_status" class="px-1.5 py-0.5 rounded font-medium" :class="smtpBadge(r.last_status)">{{ t(`smtp_logs.status.${r.last_status}`) }}</span>
                  <span v-else class="text-neutral-400">{{ t('invoice.smtp_log.no_log') }}</span>
                  <span v-if="r.deferred" class="text-warning-600" :title="t('smtp_logs.status.deferred')">⏳{{ r.deferred }}</span>
                  <span v-if="r.rejected" class="text-danger-600" :title="t('smtp_logs.status.rejected')">⛔{{ r.rejected }}</span>
                </div>
              </div>

              <!-- Události z logu -->
              <div v-if="smtpData.events.length" class="border border-neutral-200 rounded-md overflow-hidden">
                <div v-for="(e, i) in smtpData.events" :key="i"
                     class="px-3 py-2 text-xs flex flex-col sm:flex-row sm:items-start gap-1 sm:gap-3 border-b border-neutral-100 last:border-0"
                     :class="e.status === 'rejected' || e.status === 'error' ? 'bg-danger-50/40' : (e.status === 'deferred' ? 'bg-warning-50/30' : '')">
                  <span class="font-mono text-neutral-400 whitespace-nowrap">{{ e.ts.slice(0, 19) }}</span>
                  <span class="px-1.5 py-0.5 rounded font-medium self-start" :class="smtpBadge(e.status)">{{ t(`smtp_logs.status.${e.status}`) }}</span>
                  <span class="text-neutral-700 break-all">{{ e.recipients.join(', ') }}</span>
                  <span v-if="e.remote_host" class="font-mono text-neutral-400 break-all">{{ e.remote_host }}</span>
                  <span class="text-neutral-500 break-words sm:ml-auto sm:text-right">{{ e.response || '—' }}</span>
                </div>
              </div>
              <p v-else class="text-sm text-neutral-500">{{ t('invoice.smtp_log.no_events') }}</p>
            </template>
          </template>
        </div>
      </div>


      <!-- Karta Sklad (Epic SKLAD) — výdejky/vratky vzniklé z této faktury -->
      <InvoiceStockCard v-if="invoice && stockIntegrationVisible"
        :documents="stockCardDocuments" :loading="stockDocumentsLoading" :error="stockDocumentsError"
        @retry="loadStockDocuments()" />

      <PartnerFromCardDialog v-if="invoice && partnerFromCardOpen" kind="sale" :invoice-id="invoice.id"
        @close="partnerFromCardOpen = false" @applied="load" />
      <!-- Work report modal (jen pro draft + workflow projekty) -->
      <WorkReportModal v-if="invoice"
        v-model="wrModalOpen"
        :invoice-id="invoice.id"
        @saved="load" />

      <AccrualSourcePanel v-if="invoice && invoice.status !== 'draft' && isDoubleEntry && auth.canRead('accounting.accruals')" class="mt-4 block" source-type="invoice" :source-id="invoice.id" />
      <LinkedDocumentsPanel v-if="invoice" class="mt-4 block" entity-type="invoice" :entity-id="invoice.id" />
    </DocumentPreviewSplit>
    <WorkspaceTeleport>
      <RuleFormModal v-if="postingRuleOpen && invoice"
        :prefill="{ name: invoice.client_company_name || invoice.varsymbol || '', direction: invoice.total_with_vat < 0 ? 'outgoing' : 'incoming', applies_currency: invoice.currency, variable_symbol: invoice.payment_varsymbol || invoice.varsymbol || null }"
        @close="postingRuleOpen = false" @saved="postingRuleOpen = false" />
    </WorkspaceTeleport>
    <LockedPeriodAckModal :ref="(el: any) => { lockedAck.modal.value = el }" />
    <InsufficientStockDialog v-if="insufficientStock" :items="insufficientStock" @close="insufficientStock = null" />
    <PaymentTaxRateDialog v-if="taxRateDialog" :paid-on="taxRateDialog.paidOn" :message="taxRateDialog.message" :busy="busy !== null"
      @pick="id => taxRateDialog && createTaxDocForPayment(taxRateDialog.paymentId, id)" @close="taxRateDialog = null" />
    <ConfirmDialog v-if="invoice && openingBalance.confirming.value"
      :title="openingBalance.confirming.value === 'mark' ? t('accounting.opening_balance_document.mark_title') : t('accounting.opening_balance_document.unmark_title')"
      :message="openingBalance.confirming.value === 'mark' ? t('accounting.opening_balance_document.mark_confirm') : t('accounting.opening_balance_document.unmark_confirm')"
      :confirm-label="openingBalance.confirming.value === 'mark' ? t('accounting.opening_balance_document.mark') : t('accounting.opening_balance_document.unmark')"
      :variant="openingBalance.confirming.value === 'mark' ? 'warning' : 'neutral'"
      :busy="openingBalance.busy.value"
      @confirm="openingBalance.confirm(invoice.id)" @cancel="openingBalance.confirming.value = null" />
  </div>
    <WorkspaceTeleport>
      <InvoiceBankMatchModal v-if="bankMatchTarget" doc-type="invoice" :doc-id="bankMatchTarget.id" :doc-ref="bankMatchTarget.ref"
        :batch-available="bankMatchTarget.batchAvailable"
        @close="bankMatchTarget = null" @done="load" />
    </WorkspaceTeleport>
</template>

<style scoped>
.wr-compact :is(th, td) { padding-top: 0.2rem; padding-bottom: 0.2rem; font-size: 0.75rem; }
.wr-compact > div { padding-top: 0.4rem; padding-bottom: 0.4rem; }
</style>
