<script setup lang="ts">
import AiAssistantContextModal from '@/components/ai/AiAssistantContextModal.vue'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import LandedCostSourcePicker from '@/components/stock/LandedCostSourcePicker.vue'
import StockDatedCostBreakdown from '@/components/stock/StockDatedCostBreakdown.vue'
import { ref, reactive, computed, onMounted, onUnmounted, useId, watch } from 'vue'
import DimensionFields from '@/components/dimensions/DimensionFields.vue'
import type { DimensionMap } from '@/api/dimensions'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  stockApi, type StockDocument, type StockDocType, type StockDocumentPayload, type Warehouse,
  type StockItemSearchResult, type LandedCostAllocation, type StockTrackingMode, type StockReceiptLandedCost,
  type TrackingAllocationInput, type WarehouseLocation, type StockCorrectionImpact,
} from '@/api/stock'
import { clientsApi } from '@/api/clients'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useToast } from '@/composables/useToast'
import { confirmDialog } from '@/composables/useConfirmDialog'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate, formatMoney, formatUnitPrice, statusBadgeClass, statusLabel } from '@/composables/useFormat'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import StockItemLink from '@/components/stock/StockItemLink.vue'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { ICONS, btnFilled, btnOutline, btnOutlineSm } from '@/components/ui/buttonStyles'
import { appIsoDate } from '@/utils/date'
import DateInput from '@/components/ui/DateInput.vue'
import { codebooksApi, type Unit } from '@/api/codebooks'
import { useUnitDecimals } from '@/composables/useUnitDecimals'
import InsufficientStockDialog from '@/components/stock/InsufficientStockDialog.vue'
import ReceiptInvoiceModal from '@/components/stock/ReceiptInvoiceModal.vue'
import ReceiptImportModal from '@/components/stock/ReceiptImportModal.vue'
import { insufficientStockItems, type InsufficientStockItem } from '@/components/stock/insufficientStock'
import StockScanBar from '@/components/stock/StockScanBar.vue'
import { useUnsavedGuard } from '@/composables/useUnsavedGuard'
import {
  parseScanInput, scannedBaseQty, scanTarget, formatQty, stepQty, scanFeedback, matchLocation, addTrackingScan, type ScanLocations,
} from './stockScan'

const { t } = useI18n()
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const route = useRoute()
const router = useRouter()

const isEdit = computed(() => route.params.id !== undefined)
const docId = computed(() => (isEdit.value ? Number(route.params.id) : null))
const doc = ref<StockDocument | null>(null)
const loading = ref(false)
const error = ref('')
/** Výčet chybějících zásob ze zaúčtování nebo storna (okno místo toastu). */
const insufficientStock = ref<InsufficientStockItem[] | null>(null)

const warehouses = ref<Warehouse[]>([])
// Desetinná místa množství podle jednotky karty (2036): krok pole a upozornění, nic se nezaokrouhluje.
const units = ref<Unit[]>([])
const { decimalsFor: unitDecimalsFor, tooPrecise: quantityTooPrecise, stepFor: quantityStepFor } = useUnitDecimals(units)

interface LineRow {
  accounting_purpose?: string | null
  accounting_dimensions?: DimensionMap | null
  accounting_posting_plan?: { rule: string; debit: string; credit: string } | null
  stock_item_id: number | null
  qty: string
  unit_cost: string
  extra_cost: string
  /** Skutečná hodnota řádku zaúčtovaného dokladu (výdej a převod ji mají z ocenění skladu). */
  value_total: string
  note: string
  /** Základní jednotka karty, v ní je `qty`. */
  unit: string
  option: { value: number; label: string; secondary?: string } | null
  // H2: vazba na PF řádek (načtená příjemka) — MUSÍ se přenášet zpět, jinak update
  // vynuluje remaining-qty / over-receipt / „Přijato X/Y" / PF-changed warning.
  purchase_invoice_item_id: number | null
  remember_seller_code: boolean
  fill_intrastat: boolean
  source_description: string | null
  source_qty: string | null
  location_id: number | null
  location_to_id: number | null
  tracking_mode: StockTrackingMode
  tracking_allocations: TrackingAllocationInput[]
  tracking_units: Array<{ unit_code: string; numerator: number; denominator: number }>
}
function blankLine(): LineRow {
  return {
    accounting_purpose: null, accounting_dimensions: {},
    stock_item_id: null, qty: '1', unit_cost: '', extra_cost: '', value_total: '', note: '', unit: '', option: null,
    purchase_invoice_item_id: null, remember_seller_code: false, fill_intrastat: false, source_description: null, source_qty: null,
    location_id: null, location_to_id: null, tracking_mode: 'none', tracking_allocations: [], tracking_units: [],
  }
}

const form = reactive({
  doc_type: 'receipt' as StockDocType,
  accounting_purpose: '',
  warehouse_id: null as number | null,
  warehouse_to_id: null as number | null,
  doc_date: appIsoDate(),
  description: '',
  partner_name: '',
})
const lines = ref<LineRow[]>([blankLine()])
const locations = ref<WarehouseLocation[]>([])

// L3: částky drž jako string (DECIMAL konvence) — přepočet do haléřů až v alokátoru.
interface LandedCostRow { description: string; amount: string | number; allocation: LandedCostAllocation; purchase_invoice_id?: number; purchase_invoice_item_id?: number; customs_document_number?: string }
const maxLandedCostAmount = 999_999_999_999.99
const landedCosts = ref<LandedCostRow[]>([])
const editingPostedCosts = ref(false)
const savingPostedCosts = ref(false)
const postedCostsError = ref('')
const costImpact = ref<StockCorrectionImpact | null>(null)
const loadingCostImpact = ref(false)
const costDate = ref('')
let impactRequest = 0
watch([landedCosts, costDate], () => { impactRequest++; costImpact.value = null; loadingCostImpact.value = false }, { deep: true })
// Příjemka s uloženými náklady (z přijaté faktury nebo objednávky): server rozpouští jen je
// a extra_cost z řádků nebere, proto se přidaný náklad posílá do jejich seznamu.
const hasStoredLandedCosts = computed(() => (doc.value?.landed_costs?.length ?? 0) > 0)

/**
 * Klientský port PHP `LandedCostAllocator` (deterministický, shodný výsledek):
 * FLOOR podíly podle báze (by_value = qty×unit_cost, by_qty = qty), počítáno v haléřích
 * (int); haléřový zbytek (vždy ≥0) celý na řádek s NEJVYŠŠÍ hodnotou (value).
 * @param lines value v haléřích (int), qty v tisícinách (int)
 * @param costs amount v haléřích (int)
 * @returns extra_cost per index v haléřích (int); Σ = Σ zadaných částek
 */
function allocateLandedCosts(
  lines: Array<{ value: number; qty: number }>,
  costs: Array<{ amount: number; allocation: LandedCostAllocation }>,
): number[] {
  const n = lines.length
  const result = new Array<number>(n).fill(0)
  if (n === 0) return result
  // Řádek s nejvyšší hodnotou = kam padne haléřový zbytek (i pro by_qty).
  let maxIdx = 0
  for (let i = 1; i < n; i++) if (lines[i].value > lines[maxIdx].value) maxIdx = i
  for (const cost of costs) {
    const bases = lines.map(l => (cost.allocation === 'by_qty' ? l.qty : l.value))
    const totalBase = bases.reduce((s, b) => s + b, 0)
    if (totalBase <= 0) {
      result[maxIdx] += cost.amount
      continue
    }
    let allocated = 0
    for (let i = 0; i < n; i++) {
      const share = Math.floor((cost.amount * bases[i]) / totalBase)
      result[i] += share
      allocated += share
    }
    result[maxIdx] += cost.amount - allocated // zbytek ≥ 0
  }
  return result
}

// Per-řádek stav SearchableSelect (remote), stejný vzor jako InvoiceEditor B5.
const rowOptions = reactive<Record<number, { value: number; label: string; secondary?: string }[]>>({})
const rowLoading = reactive<Record<number, boolean>>({})
const itemsCache = new Map<number, StockItemSearchResult>()

const invoiceOpen = ref(false)
const receiptImportOpen = ref(false)
const isPosted = computed(() => doc.value?.status === 'posted')
const isReversed = computed(() => doc.value?.status === 'reversed')
/** Převzatý doklad (import historie skladu): storno backend odmítne, opravuje se vrácením importu. */
const isImported = computed(() => !!doc.value?.history_import_job_id)
const readOnly = computed(() => isPosted.value || isReversed.value)
const calendar = ref<Awaited<ReturnType<typeof stockApi.accountingCalendar>>>([])
const methodA = computed(() => calendar.value.find(row => row.starts_on <= form.doc_date)?.method === 'A')
const canLinkLandedCosts = computed(() => auth.canRead('purchase_invoices'))
const canChangeLandedCosts = computed(() => !methodA.value || canLinkLandedCosts.value)
const manualIssue = computed(() => methodA.value && form.doc_type === 'issue' && (!doc.value || doc.value.origin === 'manual') && !readOnly.value)
const purposes = ['sale', 'consumption', 'supplier_return', 'shortage', 'damage', 'normal_loss', 'donation', 'disposal']
const isTransfer = computed(() => form.doc_type === 'transfer')
const isReceipt = computed(() => form.doc_type === 'receipt')
const canEditPostedCosts = computed(() => isPosted.value && doc.value?.id === docId.value
  && canChangeLandedCosts.value && (!methodA.value || auth.canWrite('accounting.journal.post')) && doc.value?.can_update_landed_costs === true && typeof doc.value.landed_costs_revision === 'number' && auth.canWrite('stock.documents.write') && auth.canWrite('accounting'))
/** Proč u zaúčtované příjemky chybí úprava nákladů (jen uživatel, který by ji jinak směl). */
const postedCostsLockedReason = computed(() => isPosted.value && isReceipt.value && !canEditPostedCosts.value
  && doc.value?.landed_costs_locked_reason === 'period_closed'
  && auth.canWrite('stock.documents.write') && auth.canWrite('accounting')
  ? t('stock.documents.landed_costs_locked_period_closed') : '')
const landedCostFieldsEditable = computed(() => canChangeLandedCosts.value
  && (!readOnly.value || (editingPostedCosts.value && canEditPostedCosts.value)))
/** Koncept výdeje a převodu ocení server metodou firmy platnou k datu dokladu. */
const draftValuationHint = computed(() => {
  const fifoFrom = supplierStore.currentSupplier?.stock_fifo_accounting_from
  return fifoFrom && form.doc_date >= fifoFrom.slice(0, 10)
    ? t('stock.documents.price_computed_hint_fifo')
    : t('stock.documents.price_computed_hint')
})
function postedUnitCost(row: LineRow): number | null {
  const qty = Number(row.qty)
  return qty > 0 && row.value_total !== '' ? Number(row.value_total) / qty : null
}
const isLocationTransfer = computed(() => isTransfer.value && form.warehouse_id !== null && form.warehouse_id === form.warehouse_to_id)
const locationById = computed(() => new Map(locations.value.map(location => [location.id, {
  value: location.id, label: `${location.code} - ${location.name}`, warehouseId: location.warehouse_id, active: location.is_active,
  secondary: location.is_active ? undefined : t('stock.locations.inactive'),
}])))
const sourceLocationOptions = computed(() => [...locationById.value.values()].filter(location =>
  location.warehouseId === form.warehouse_id && (!isReceipt.value || location.active),
))
const targetLocationOptions = computed(() => [...locationById.value.values()].filter(location =>
  location.warehouseId === form.warehouse_to_id && location.active,
))

async function loadRefData() {
  try { warehouses.value = await stockApi.listWarehouses(true) } catch { warehouses.value = [] }
  try { locations.value = await stockApi.listLocations() } catch { locations.value = [] }
  try { units.value = await codebooksApi.units() } catch { units.value = [] }
}

// Partner je volný text, adresář jen napovídá.
const partnerListId = useId()
const partnerOptions = ref<string[]>([])
let partnerVersion = 0
async function suggestPartners(q: string) {
  const version = ++partnerVersion
  if (!auth.canRead('clients')) {
    partnerOptions.value = []
    return
  }
  try {
    const query = q.trim()
    const res = await clientsApi.list({ q: query || undefined, role: query ? 'all' : isReceipt.value ? 'vendors' : 'customers', archived: false, per_page: 20 })
    if (version === partnerVersion) partnerOptions.value = [...new Set(res.data.map(client => client.company_name))]
  } catch { if (version === partnerVersion) partnerOptions.value = [] }
}
let partnerTimer: ReturnType<typeof setTimeout> | undefined
function onPartnerInput() {
  clearTimeout(partnerTimer)
  partnerTimer = setTimeout(() => { void suggestPartners(form.partner_name) }, 250)
}
onUnmounted(() => clearTimeout(partnerTimer))

async function onSearch(rowIndex: number, q: string) {
  rowLoading[rowIndex] = true
  try {
    const res = await stockApi.searchItems(q, 30)
    for (const r of res) itemsCache.set(r.id, r)
    rowOptions[rowIndex] = res.map(r => ({
      value: r.id,
      label: `${r.sku} - ${r.name}`,
      // U příjemky by prodejní cena v nabídce svádět mohla k záměně za nákupní.
      secondary: !isReceipt.value && r.sale_price_without_vat != null ? `${r.unit} · ${formatUnitPrice(Number(r.sale_price_without_vat))}` : r.unit,
    }))
  } catch { rowOptions[rowIndex] = [] } finally { rowLoading[rowIndex] = false }
}
async function loadTrackingUnits(row: LineRow, itemId: number) {
  if (row.tracking_mode === 'none') { row.tracking_units = []; return }
  try {
    const units = (await stockApi.itemTracking(itemId)).units
    if (row.stock_item_id === itemId) row.tracking_units = units
  } catch { if (row.stock_item_id === itemId) row.tracking_units = [] }
}
function onSelect(rowIndex: number, itemId: number | null) {
  const row = lines.value[rowIndex]
  if (!row) return
  if (row.stock_item_id !== itemId) {
    row.location_id = null
    row.location_to_id = null
  }
  row.stock_item_id = itemId
  if (itemId === null) { row.option = null; row.unit = ''; row.tracking_mode = 'none'; row.tracking_allocations = []; row.tracking_units = []; return }
  const si = itemsCache.get(itemId)
  if (si) {
    row.option = { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit }
    row.unit = si.unit
    row.tracking_mode = si.tracking_mode ?? 'none'
    row.tracking_allocations = []
    void loadTrackingUnits(row, itemId)
  }
  refreshAvailability()
}

function addLine() { lines.value.push(blankLine()) }
function removeLine(i: number) {
  lines.value.splice(i, 1)
  const shift = (index: number | null) => index === null || index === i ? null : index > i ? index - 1 : index
  lastScannedIndex.value = shift(lastScannedIndex.value)
  trackingCaptureIndex.value = shift(trackingCaptureIndex.value)
}

// Čtečka: kód + Enter přidá kartu do dokladu (stejná karta = množství navíc).
const scanBar = ref<InstanceType<typeof StockScanBar> | null>(null)
const scanBusy = ref(false)
const scanStatus = ref<{ ok: boolean; text: string } | null>(null)
/** Kód odpovídá více kartám: volba přímo pod polem čtečky. */
const scanChoices = ref<{ code: string; multiplier: number; items: StockItemSearchResult[] } | null>(null)
const lastScannedIndex = ref<number | null>(null)
let scanQueue: Promise<void> = Promise.resolve()

function onScan(raw: string) {
  // Čtečka posílá kódy rychle za sebou: zpracovat postupně, jinak by dva skeny
  // téže karty založily dva řádky místo jednoho s množstvím 2.
  scanQueue = scanQueue.then(() => resolveScan(raw))
}

/**
 * Lokace načtená štítkem regálu platí pro další skeny. U převodky mezi sklady
 * patří lokace cílového skladu do „kam"; u převodu v rámci skladu je první načtená
 * lokace „odkud" a další „kam".
 */
const scanLocations = reactive<ScanLocations>({ from: null, to: null })
/** Příjemka: řádek karty se sériovými čísly/šaržemi, kam jdou další neznámé kódy. */
const trackingCaptureIndex = ref<number | null>(null)

function scanError(text: string) {
  scanFeedback(false)
  scanStatus.value = { ok: false, text }
}

function locationLabel(id: number | null): string {
  if (id === null) return ''
  const location = locations.value.find(l => l.id === id)
  return location ? location.code : `#${id}`
}

function applyLocationScan(code: string): boolean {
  const warehouseIds = isTransfer.value ? [form.warehouse_id, form.warehouse_to_id] : [form.warehouse_id]
  const location = matchLocation(locations.value, code, warehouseIds)
  if (!location) return false
  const intoTarget = isTransfer.value && (isLocationTransfer.value
    ? scanLocations.from !== null && scanLocations.from !== location.id
    : location.warehouse_id === form.warehouse_to_id)
  if (intoTarget) scanLocations.to = location.id
  else scanLocations.from = location.id
  scanFeedback(true)
  scanStatus.value = { ok: true, text: t(intoTarget ? 'stock.scan.location_to_set' : 'stock.scan.location_set', { code: location.code, name: location.name }) }
  return true
}

function clearScanLocation(which: 'from' | 'to') {
  scanLocations[which] = null
  scanBar.value?.focus()
}

async function resolveScan(raw: string) {
  const parsed = parseScanInput(raw)
  if (!parsed) return
  scanChoices.value = null
  if (parsed.multiplier === 1 && applyLocationScan(parsed.code)) return
  scanBusy.value = true
  try {
    const items = await stockApi.scanItems(parsed.code, form.warehouse_id)
    if (items.length === 0) {
      if (!captureTracking(parsed.code, parsed.multiplier)) scanError(t('stock.scan.not_found', { code: parsed.code }))
    } else if (items.length > 1) {
      scanFeedback(false)
      scanChoices.value = { code: parsed.code, multiplier: parsed.multiplier, items }
      scanStatus.value = { ok: false, text: t('stock.scan.ambiguous', { code: parsed.code }) }
    } else {
      applyScan(items[0], parsed.multiplier)
    }
  } catch (e: any) {
    scanError(mapError(e))
  } finally {
    scanBusy.value = false
  }
}

function chooseScan(item: StockItemSearchResult) {
  const choice = scanChoices.value
  scanChoices.value = null
  if (choice) applyScan(item, choice.multiplier)
  scanBar.value?.focus()
}

function applyScan(item: StockItemSearchResult, multiplier: number) {
  itemsCache.set(item.id, item)
  const qty = scannedBaseQty(item, multiplier)
  const tracking = item.matched_tracking ?? null
  const mode = item.tracking_mode ?? 'none'
  const target = scanTarget(lines.value, item.id, mode, { ...scanLocations }, tracking !== null)
  if (target.kind !== 'merge') {
    if (target.kind === 'append') lines.value.push(blankLine())
    onSelect(target.index, item.id)
    const fresh = lines.value[target.index]
    fresh.qty = formatQty(tracking ? 0 : qty)
    if (mode === 'none') {
      fresh.location_id = scanLocations.from
      fresh.location_to_id = isTransfer.value ? scanLocations.to : null
    }
  }
  const row = lines.value[target.index]
  lastScannedIndex.value = target.index
  if (tracking) {
    trackingCaptureIndex.value = null
    const res = addTrackingScan(row.tracking_allocations, tracking, qty, { from: scanLocations.from, to: isTransfer.value ? scanLocations.to : null })
    row.qty = res.total
    if (res.result === 'duplicate') {
      scanError(t('stock.scan.serial_duplicate', { serial: tracking.serial_number ?? '' }))
      return
    }
    scanFeedback(true)
    scanStatus.value = { ok: true, text: t(tracking.tracking_type === 'serial' ? 'stock.scan.serial_added' : 'stock.scan.lot_added', {
      serial: tracking.serial_number ?? '', lot: tracking.lot_code ?? '', name: item.name, total: row.qty,
    }) }
    return
  }
  if (target.kind === 'merge') row.qty = formatQty(Number(row.qty || 0) + qty)
  // Kód karty se sledováním: na příjemce čekají další skeny na nová sériová čísla / šarži.
  trackingCaptureIndex.value = mode !== 'none' && isReceipt.value ? target.index : null
  scanFeedback(true)
  scanStatus.value = {
    ok: true,
    text: mode === 'none'
      ? t('stock.scan.added', { qty: formatQty(qty), unit: item.unit, name: item.name, total: row.qty })
      : t(isReceipt.value ? `stock.scan.awaiting_${mode}` : 'stock.scan.tracked_scan_code', { name: item.name }),
  }
}

/**
 * Příjemka: neznámý kód po kódu karty se sledováním je nové sériové číslo (1 kus)
 * nebo šarže řádku. Jinde se neznámý kód nepřijímá - vydat lze jen evidované.
 */
function captureTracking(code: string, multiplier: number): boolean {
  const index = trackingCaptureIndex.value
  const row = index !== null ? lines.value[index] : undefined
  if (!isReceipt.value || !row || row.tracking_mode === 'none' || row.stock_item_id === null) return false
  const serial = row.tracking_mode === 'serial'
  const qty = !serial && row.tracking_allocations.length === 0 ? Number(row.qty || 0) || multiplier : multiplier
  const res = addTrackingScan(row.tracking_allocations, {
    tracking_type: serial ? 'serial' : 'lot', serial_number: serial ? code : null, lot_code: serial ? null : code, expires_on: null,
  }, qty, { from: scanLocations.from, to: null })
  row.qty = res.total
  lastScannedIndex.value = index
  if (res.result === 'duplicate') {
    scanError(t('stock.scan.serial_duplicate', { serial: code }))
    return true
  }
  scanFeedback(true)
  const name = row.option?.label ?? ''
  scanStatus.value = { ok: true, text: t(serial ? 'stock.scan.serial_added' : 'stock.scan.lot_added', { serial: code, lot: code, name, total: row.qty }) }
  return true
}

function changeQty(row: LineRow, delta: number) {
  row.qty = stepQty(row.qty, delta)
}

const lineCount = computed(() => lines.value.filter(l => l.stock_item_id !== null).length)

/** Částka v haléřích; toFixed odstraní šum desetinné aritmetiky (1,005 × 100). */
function toHaler(value: number): number { return Math.round(Number((value * 100).toFixed(4))) }
/**
 * Hodnota dokladu bez DPH v haléřích, stejně jako řádek Celkem v PDF (součet hodnot řádků).
 * Rozpracovanou příjemku počítá průběžně z množství, jednotkové ceny a vedlejších nákladů,
 * zaúčtovaný doklad sčítá uložené hodnoty řádků. Výdejka a převodka mají hodnotu až po zaúčtování.
 */
const documentTotal = computed<{ total: number; goods: number; extra: number } | null>(() => {
  const rows = lines.value.filter(row => row.stock_item_id !== null)
  if (!rows.length || isLocationTransfer.value) return null
  const extra = isReceipt.value
    ? rows.reduce((sum, row) => sum + toHaler(Number(row.extra_cost || 0)), 0)
      + (readOnly.value || hasStoredLandedCosts.value ? 0 : landedCosts.value.reduce((sum, cost) => sum + toHaler(Number(cost.amount || 0)), 0))
    : 0
  if (readOnly.value) {
    if (rows.some(row => row.value_total === '')) return null
    const total = rows.reduce((sum, row) => sum + toHaler(Number(row.value_total)), 0)
    return { total, goods: total - extra, extra }
  }
  if (!isReceipt.value) return null
  const goods = rows.reduce((sum, row) => sum + toHaler(Number(row.qty || 0) * Number(row.unit_cost || 0)), 0)
  return { total: goods + extra, goods, extra }
})
function changeWarehouse(field: 'location_id' | 'location_to_id') {
  for (const row of lines.value) row[field] = null
  scanLocations[field === 'location_id' ? 'from' : 'to'] = null
  if (field === 'location_id') void refreshAvailability()
}
function changeDocumentType(type: StockDocType) {
  form.doc_type = type
  if (type !== 'transfer') changeWarehouse('location_to_id')
}
function selectedLocation(id: number | null) {
  if (id === null) return null
  return locationById.value.get(id) ?? { value: id, label: `#${id}` }
}
function addTracking(row: LineRow) {
  row.tracking_allocations.push({ quantity: row.tracking_mode === 'serial' ? '1.000' : row.qty, serial_number: null, lot_code: null, expires_on: null, location_id: null, location_to_id: null })
}
function locationsFor(warehouseId: number | null) { return locations.value.filter(l => l.warehouse_id === warehouseId && l.is_active) }
function addLandedCost() { landedCosts.value.push({ description: '', amount: '', allocation: 'by_value' }) }
function removeLandedCost(i: number) { landedCosts.value.splice(i, 1) }
function setLandedCostSource(cost: LandedCostRow, source: {
  purchase_invoice_id?: number; purchase_invoice_item_id?: number; description?: string
}) {
  cost.purchase_invoice_id = source.purchase_invoice_id
  cost.purchase_invoice_item_id = source.purchase_invoice_item_id
  if (source.description) cost.description = source.description
}


// Dostupnost (nezávazný náhled) pro výdejku/převodku.
const availabilityMap = ref<Record<string, string>>({})
async function refreshAvailability() {
  if (isReceipt.value) return
  const ids = [...new Set(lines.value.map(l => l.stock_item_id).filter((v): v is number => !!v))]
  if (ids.length === 0) { availabilityMap.value = {}; return }
  try { availabilityMap.value = await stockApi.availability(ids, form.warehouse_id ?? undefined) } catch { /* nezávazné */ }
}
function rowAvailability(row: LineRow): string | null {
  if (!row.stock_item_id) return null
  return availabilityMap.value[String(row.stock_item_id)] ?? '0'
}

function landedCostRows(d: StockDocument): LandedCostRow[] {
  return (d.landed_costs ?? []).map(c => ({
    description: c.description,
    amount: c.amount,
    allocation: c.allocation,
    purchase_invoice_id: c.purchase_invoice_id ?? undefined,
    purchase_invoice_item_id: c.purchase_invoice_item_id ?? undefined,
    customs_document_number: c.customs_document_number ?? undefined,
  }))
}

function landedCostPayload(): StockReceiptLandedCost[] {
  return landedCosts.value.map(cost => ({ ...cost, amount: Number(cost.amount) }))
}

function openPostedCosts() {
  if (!canEditPostedCosts.value || !doc.value || blockDemoMutation()) return
  landedCosts.value = landedCostRows(doc.value)
  postedCostsError.value = ''
  costDate.value = ''
  editingPostedCosts.value = true
}

async function closePostedCosts() {
  if (savingPostedCosts.value || !doc.value) return
  landedCosts.value = landedCostRows(doc.value)
  postedCostsError.value = ''
  editingPostedCosts.value = false
  await loadDocument()
}

async function savePostedCosts() {
  const receipt = doc.value
  if (!receipt || receipt.landed_costs_revision === undefined || !canEditPostedCosts.value || !editingPostedCosts.value || savingPostedCosts.value || blockDemoMutation()) return
  postedCostsError.value = landedCostValidationError()
  if (postedCostsError.value || (methodA.value && !costImpact.value)) return
  savingPostedCosts.value = true
  try {
    const saved = costImpact.value
      ? await stockApi.updateDocumentLandedCosts(receipt.id, landedCostPayload(), receipt.landed_costs_revision, costImpact.value.fingerprint, costImpact.value.correction_date || costDate.value || undefined)
      : await stockApi.updateDocumentLandedCosts(receipt.id, landedCostPayload(), receipt.landed_costs_revision)
    if (docId.value !== receipt.id) return
    doc.value = saved
    landedCosts.value = landedCostRows(saved)
    editingPostedCosts.value = false
    await loadDocument()
    toast.success(t('common.saved'))
  } catch (reason) {
    if (docId.value === receipt.id) postedCostsError.value = mapError(reason)
  } finally {
    savingPostedCosts.value = false
  }
}

async function previewPostedCosts() {
  const receipt = doc.value
  if (!receipt || receipt.landed_costs_revision === undefined || !methodA.value || !canEditPostedCosts.value) return
  postedCostsError.value = landedCostValidationError()
  if (postedCostsError.value) return
  const request = ++impactRequest
  loadingCostImpact.value = true
  try {
    const impact = await stockApi.previewDocumentLandedCosts(receipt.id, landedCostPayload(), receipt.landed_costs_revision, costDate.value || undefined)
    if (request === impactRequest && receipt.id === docId.value && editingPostedCosts.value) costImpact.value = impact
  } catch (reason) {
    if (request === impactRequest) postedCostsError.value = mapError(reason)
  } finally {
    if (request === impactRequest) loadingCostImpact.value = false
  }
}

async function loadDocument() {
  if (!docId.value) return
  loading.value = true
  try {
    const d = await stockApi.getDocument(docId.value)
    doc.value = d
    form.doc_type = d.doc_type
    form.accounting_purpose = d.accounting_purpose && purposes.includes(d.accounting_purpose) ? d.accounting_purpose : ''
    form.warehouse_id = d.warehouse_id
    form.warehouse_to_id = d.warehouse_to_id
    form.doc_date = d.doc_date.slice(0, 10)
    form.description = d.description
    form.partner_name = d.partner_name ?? ''
    lines.value = (d.lines ?? []).map(l => {
      const row: LineRow = {
        accounting_purpose: l.accounting_purpose ?? null,
        accounting_dimensions: l.accounting_dimensions ?? {},
        accounting_posting_plan: l.accounting_posting_plan ?? null,
        stock_item_id: l.stock_item_id,
        qty: String(l.qty),
        unit_cost: l.unit_cost != null ? String(l.unit_cost) : '',
        extra_cost: l.extra_cost != null ? String(l.extra_cost) : '',
        value_total: l.value_total != null ? String(l.value_total) : '',
        note: l.note ?? '',
        unit: l.unit ?? '',
        option: l.sku ? { value: l.stock_item_id, label: `${l.sku} - ${l.name}`, secondary: l.unit } : null,
        purchase_invoice_item_id: l.purchase_invoice_item_id ?? null,
        remember_seller_code: l.remember_seller_code === true,
        fill_intrastat: l.fill_intrastat === true,
        source_description: l.source_description ?? null,
        source_qty: l.source_qty != null ? String(l.source_qty) : null,
        location_id: l.location_id ?? null,
        location_to_id: l.location_to_id ?? null,
        tracking_mode: l.tracking_mode ?? 'none',
        tracking_allocations: (l.tracking_allocations ?? []).map(a => ({ ...a, unit_code: a.unit_code ?? '' })),
        tracking_units: [],
      }
      return row
    })
    await Promise.all(lines.value.filter(row => row.stock_item_id !== null).map(row => loadTrackingUnits(row, row.stock_item_id as number)))
    if (lines.value.length === 0) lines.value = [blankLine()]
    lastScannedIndex.value = null
    trackingCaptureIndex.value = null
    landedCosts.value = landedCostRows(d)
    savedSignature.value = draftSignature()
    await refreshAvailability()
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    loading.value = false
  }
}

function mapError(e: any): string {
  const code = e?.response?.data?.error?.code
  if (code === 'insufficient_stock' || code === 'stock.error.insufficient_stock') {
    const items = (e?.response?.data?.error?.items ?? e?.response?.data?.error?.details ?? []) as Array<{ sku: string; name: string; requested: string; available: string }>
    const lines2 = items.map(it => t('stock.documents.insufficient_stock_line', it)).join('; ')
    return `${t('stock.documents.insufficient_stock_title')}: ${lines2}`
  }
  if (code) {
    const key = code.startsWith('stock.error.') ? code : `stock.error.${code}`
    const localized = t(key)
    if (localized !== key) return localized
  }
  return e?.response?.data?.error?.message || t('common.error')
}

function buildPayload(rows: LineRow[]): StockDocumentPayload {
  // H1: bez uložených nákladů backend /stock/documents čte jen per-řádkový `extra_cost`.
  // Vedlejší náklady proto rozpustíme klientsky do extra_cost (deterministicky, shodně s PHP).
  // Příjemka s uloženými náklady je posílá seznamem `landed_costs` a rozpustí je server.
  let allocated: number[] = new Array<number>(rows.length).fill(0)
  if (isReceipt.value && !methodA.value && landedCosts.value.length > 0 && !hasStoredLandedCosts.value) {
    const baseLines = rows.map(l => ({
      value: Math.round(Number(l.qty) * Number(l.unit_cost || 0) * 100),
      qty: Math.round(Number(l.qty) * 1000),
    }))
    const costs = landedCosts.value.map(c => ({ amount: Math.round(Number(c.amount) * 100), allocation: c.allocation }))
    allocated = allocateLandedCosts(baseLines, costs)
  }

  return {
    doc_type: form.doc_type,
    accounting_purpose: manualIssue.value ? form.accounting_purpose || null : undefined,
    // H2: u NAČTENÉHO dokladu přenes hlavičkovou vazbu (jinak update utne PF/FV/inventuru).
    origin: doc.value?.origin === 'serial_assignment' ? undefined : doc.value?.origin,
    doc_date: form.doc_date,
    description: form.description.trim(),
    warehouse_id: form.warehouse_id!,
    warehouse_to_id: isTransfer.value ? (form.warehouse_to_id ?? undefined) : undefined,
    partner_name: form.partner_name.trim() || null,
    invoice_id: doc.value?.invoice_id ?? undefined,
    purchase_invoice_id: doc.value?.purchase_invoice_id ?? undefined,
    stock_take_id: doc.value?.stock_take_id ?? undefined,
    landed_costs: isReceipt.value && (methodA.value
      ? canLinkLandedCosts.value && (hasStoredLandedCosts.value || landedCosts.value.length > 0)
      : hasStoredLandedCosts.value)
      ? landedCostPayload()
      : undefined,
    lines: rows.map((l, i) => {
      const manualExtraH = isReceipt.value && l.extra_cost ? Math.round(Number(l.extra_cost) * 100) : 0
      const totalExtraH = manualExtraH + (allocated[i] ?? 0)
      return {
        stock_item_id: l.stock_item_id!,
        accounting_purpose: manualIssue.value ? l.accounting_purpose : undefined,
        accounting_dimensions: manualIssue.value
          ? Object.fromEntries(Object.entries(l.accounting_dimensions ?? {}).filter((entry): entry is [string, number] => typeof entry[1] === 'number'))
          : undefined,
        qty: l.qty,
        unit_cost: isReceipt.value && l.unit_cost ? l.unit_cost : undefined,
        extra_cost: isReceipt.value && !methodA.value && totalExtraH > 0 ? (totalExtraH / 100).toFixed(2) : undefined,
        // H2: per-řádek vazba na PF řádek — backend validateBody je čte, replaceLines uloží.
        purchase_invoice_item_id: l.purchase_invoice_item_id ?? undefined,
        remember_seller_code: l.remember_seller_code || undefined,
        fill_intrastat: l.fill_intrastat || undefined,
        source_description: l.source_description ?? undefined,
        source_qty: l.source_qty ?? undefined,
        note: l.note.trim() || undefined,
        location_id: l.tracking_mode === 'none' ? l.location_id : undefined,
        location_to_id: isTransfer.value && l.tracking_mode === 'none' ? l.location_to_id : undefined,
        tracking_allocations: l.tracking_mode === 'none' ? undefined : l.tracking_allocations,
      }
    }),
  }
}

const saving = ref(false)
const posting = ref(false)
const reversing = ref(false)

function validate(): boolean {
  error.value = ''
  if (!form.warehouse_id) { error.value = t('stock.documents.field_warehouse'); return false }
  if (isTransfer.value && !form.warehouse_to_id) {
    error.value = t('stock.documents.field_warehouse_to'); return false
  }
  if (!form.description.trim()) { error.value = t('stock.documents.field_description'); return false }
  const validLines = lines.value.filter(l => l.stock_item_id != null && Number(l.qty) > 0)
  if (validLines.length === 0) {
    error.value = t('stock.documents.no_lines'); return false
  }
  if (isLocationTransfer.value && validLines.some(line => line.tracking_mode !== 'none')) {
    error.value = t('stock.documents.location_transfer_untracked'); return false
  }
  if (isLocationTransfer.value && validLines.some(line => line.location_id === line.location_to_id)) {
    error.value = t('stock.documents.location_transfer_distinct'); return false
  }
  if (lines.value.some(l => l.stock_item_id != null && quantityTooPrecise(l.qty, l.unit))) {
    error.value = t('stock.error.quantity_decimals'); return false
  }
  if (isReceipt.value) error.value = landedCostValidationError()
  return !error.value
}

function landedCostValidationError(): string {
  if (!canChangeLandedCosts.value) return ''
  for (const [index, cost] of landedCosts.value.entries()) {
    if (methodA.value && (!cost.purchase_invoice_id || !cost.purchase_invoice_item_id)) {
      return t('stock.landed_source.required', { row: index + 1 })
    }
    const amount = Number(cost.amount)
    if (!(amount >= 0.01 && amount <= maxLandedCostAmount)) {
      return t('stock.documents.landed_cost_invalid_amount', { row: index + 1 })
    }
    if ([...cost.description].length > 255) {
      return t('stock.documents.landed_cost_invalid_description', { row: index + 1 })
    }
  }
  return ''
}

async function saveDocument(): Promise<number> {
  const rows = lines.value.filter(l => l.stock_item_id != null && Number(l.qty) > 0)
  const payload = buildPayload(rows)
  const id = docId.value
  const saved = id ? await stockApi.updateDocument(id, payload) : await stockApi.createDocument(payload)
  doc.value = saved
  if (saved.doc_type === 'receipt') {
    landedCosts.value = landedCostRows(saved)
    saved.lines?.forEach((line, index) => {
      const row = rows[index]
      if (row) row.extra_cost = line.extra_cost == null ? '' : String(line.extra_cost)
    })
  }
  unsaved.markSaved()
  if (!id) router.replace(`/stock/documents/${saved.id}`)
  return saved.id
}

async function saveDraft() {
  if (!validate()) return
  saving.value = true
  try {
    await saveDocument()
    toast.success(t('common.saved'))
    await loadDocument()
  } catch (e: any) {
    error.value = mapError(e)
  } finally {
    saving.value = false
  }
}

async function post() {
  if (!validate()) return
  if (manualIssue.value && lines.value.some(row => row.stock_item_id && !row.accounting_purpose && !form.accounting_purpose)) {
    error.value = t('stock.perpetual.required')
    return
  }
  if (manualIssue.value) {
    const selected = new Set(lines.value.filter(row => row.stock_item_id).map(row => row.accounting_purpose || form.accounting_purpose))
    if (selected.size > 1 && ['shortage', 'damage', 'disposal', 'donation', 'normal_loss'].some(purpose => selected.has(purpose))) {
      error.value = t('stock.perpetual.separate_issue')
      return
    }
  }
  // Prázdná nákupní cena se ukládá jako nula: zboží by leželo na skladě v nulové hodnotě.
  const unpriced = isReceipt.value ? lines.value.filter(l => l.stock_item_id != null && Number(l.qty) > 0 && !(Number(l.unit_cost) > 0)) : []
  if (unpriced.length && !await confirmDialog({
    title: t('stock.documents.zero_cost_title'),
    message: t('stock.documents.zero_cost_message', { items: unpriced.map(l => l.option?.label ?? `#${l.stock_item_id}`).join(', ') }),
    confirmLabel: t('stock.documents.post'),
  })) return
  posting.value = true
  try {
    const id = await saveDocument()
    doc.value = await stockApi.postDocument(id)
    toast.success(t('common.saved'))
    if (doc.value.warnings?.length) {
      for (const w of doc.value.warnings) toast.warning(w)
    }
    await loadDocument()
  } catch (e: any) {
    // Nedostatek ukáže jen okno s výčtem, bez chybového pruhu a toastu.
    const shortage = insufficientStockItems(e)
    if (shortage) {
      insufficientStock.value = shortage
    } else {
      error.value = mapError(e)
      toast.error(error.value)
    }
  } finally {
    posting.value = false
  }
}

const reverseOpen = ref(false)
const reverseReason = ref('')
async function reverse() {
  if (!docId.value) return
  reversing.value = true
  try {
    await stockApi.reverseDocument(docId.value, reverseReason.value.trim() || undefined)
    toast.success(t('common.saved'))
    reverseOpen.value = false
    await loadDocument()
  } catch (e: any) {
    const shortage = insufficientStockItems(e)
    if (shortage) {
      reverseOpen.value = false
      insufficientStock.value = shortage
    } else {
      toast.error(mapError(e))
    }
  } finally {
    reversing.value = false
  }
}

/** Otisk formuláře pro poznání neuložených změn před připojením řádků ze souboru. */
const savedSignature = ref('')
function draftSignature(): string {
  return JSON.stringify(buildPayload(lines.value.filter(l => l.stock_item_id != null && Number(l.qty) > 0)))
}

/**
 * Server připojí řádky ze souboru k uložené verzi konceptu a editor pak doklad znovu načte.
 * Neuložené úpravy proto nejdřív uložíme, jinak by se ztratily.
 */
async function openReceiptImport() {
  if (draftSignature() !== savedSignature.value) {
    if (!validate()) return
    saving.value = true
    try {
      await saveDocument()
      await loadDocument()
    } catch (e: any) {
      error.value = mapError(e)
      return
    } finally {
      saving.value = false
    }
  }
  receiptImportOpen.value = true
}

async function onReceiptImported() {
  receiptImportOpen.value = false
  await loadDocument()
}

const { entry: assistantEntry, canAsk: canAskAssistant, open: openAssistant, close: closeAssistant } = useAssistantEntry()
function askAboutStockDocument() {
  const saved = doc.value
  if (saved) openAssistant({ kind: 'stock', id: saved.id, as_of: saved.doc_date, intent: 'explain_document' }, saved.doc_number || undefined)
}

const actions = computed<ActionItem[]>(() => [
  {
    key: 'ask-assistant', label: t('accounting.ai_assistant.context.document'), icon: 'help', tier: 'overflow', variant: 'primary',
    show: canAskAssistant.value && !!doc.value && doc.value.id === docId.value, run: askAboutStockDocument,
  },
  {
    key: 'post', label: t('stock.documents.post'), icon: 'check', tier: 'primary', variant: 'primary',
    show: auth.canWrite('stock.documents.write') && !readOnly.value, loading: posting.value, run: post,
  },
  {
    key: 'save-draft', label: t('stock.documents.save_draft'), icon: 'doc', tier: 'secondary', variant: 'neutral',
    show: auth.canWrite('stock.documents.write') && !readOnly.value, loading: saving.value, run: saveDraft,
  },
  {
    // Řádky ze souboru dodavatele jdou připojit jen do uloženého konceptu příjemky.
    key: 'receipt-import', label: t('stock.receipt_import.action_append'), icon: 'upload', tier: 'secondary', variant: 'primary',
    show: auth.canWrite('stock.documents.write') && !!docId.value && doc.value?.doc_type === 'receipt' && doc.value?.status === 'draft',
    loading: saving.value, run: openReceiptImport,
  },
  {
    key: 'print', label: t('stock.documents.print_pdf'), icon: 'download', tier: 'secondary', variant: 'neutral',
    show: !!docId.value, run: () => window.open(stockApi.documentPdfUrl(docId.value!), '_blank', 'noopener'),
  },
  {
    // Jen zaúčtovaná: API koncept příjemky odmítne.
    key: 'invoice', label: t('stock.receipt_invoice.action'), icon: 'doc', tier: 'secondary', variant: 'neutral',
    show: auth.canWrite('stock.documents.write') && auth.canWrite('invoices.create') && isPosted.value && isReceipt.value, run: () => { invoiceOpen.value = true },
  },
  {
    key: 'reverse', label: t('stock.documents.cancel'), icon: 'uturn', tier: 'overflow', variant: 'danger',
    show: auth.canWrite('stock.documents.write') && isPosted.value && !isImported.value, run: () => { reverseOpen.value = true },
  },
])

const formReady = ref(false)
const unsaved = useUnsavedGuard({
  ready: () => formReady.value && !loading.value && !readOnly.value,
  state: () => ({ form, lines: lines.value.map(({ option: _option, ...line }) => line), landedCosts: landedCosts.value }),
})

onMounted(async () => {
  try { await prepareForm() } finally { formReady.value = true }
})

async function prepareForm() {
  if (supplierStore.currentSupplier?.accounting_mode === 'double_entry') {
    try { calendar.value = await stockApi.accountingCalendar() }
    catch { toast.warning(t('stock.perpetual.load_error')) }
  }
  await loadRefData()
  if (isEdit.value) {
    await loadDocument()
  } else {
    const qType = route.query.doc_type
    if (typeof qType === 'string' && ['receipt', 'issue', 'transfer'].includes(qType)) form.doc_type = qType as StockDocType
    const defWh = warehouses.value.find(w => w.is_default)?.id ?? warehouses.value[0]?.id ?? null
    form.warehouse_id = route.query.warehouse_id ? Number(route.query.warehouse_id) : defWh
    const qItem = route.query.stock_item_id
    if (typeof qItem === 'string' && /^\d+$/.test(qItem)) {
      try {
        const si = await stockApi.getItem(Number(qItem))
        itemsCache.set(si.id, si)
        lines.value = [{
          ...blankLine(), stock_item_id: si.id, unit: si.unit, tracking_mode: si.tracking_mode ?? 'none',
          option: { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit },
        }]
        void loadTrackingUnits(lines.value[0], si.id)
        void refreshAvailability()
      } catch { /* ignore */ }
    }
  }
}
</script>

<template>
  <div>
    <div v-if="loading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>
    <template v-else>
      <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
        <div>
          <h1 class="text-xl sm:text-2xl font-semibold">
            {{ doc?.doc_number || t('stock.documents.new_title') }}
          </h1>
          <p class="text-sm text-neutral-500 mt-0.5 flex items-center gap-2 flex-wrap">
            <span>{{ t(`stock.doc_type.${form.doc_type}`) }}</span>
            <span v-if="doc" class="text-xs px-2 py-0.5 rounded font-medium"
              :class="doc.status === 'posted' ? 'bg-success-50 text-success-600' : doc.status === 'reversed' ? 'bg-danger-50 text-danger-500' : 'bg-neutral-100 text-neutral-600'">
              {{ t(`stock.doc_status.${doc.status}`) }}
            </span>
            <span v-if="isPosted" class="text-xs px-2 py-0.5 rounded font-medium bg-primary-50 text-primary-700">
              {{ t('stock.documents.posted_badge') }}
            </span>
            <span v-if="isImported" data-test="imported-badge" class="text-xs px-2 py-0.5 rounded font-medium bg-neutral-100 text-neutral-600" :title="t('stock.history_import.imported_hint')">
              {{ t('stock.history_import.imported_badge') }}
            </span>
          </p>
        </div>
        <ActionBar :actions="actions" />
        <AiAssistantContextModal v-if="assistantEntry" :entry="assistantEntry" @close="closeAssistant" />
      </div>

      <div v-if="!readOnly && !isEdit" class="mb-4">
        <div class="inline-flex rounded-md border border-neutral-300 overflow-hidden">
          <button v-for="dt in (['receipt', 'issue', 'transfer'] as const)" :key="dt" type="button" @click="changeDocumentType(dt)"
            class="cursor-pointer px-3 h-9 text-sm font-medium inline-flex items-center gap-1.5 whitespace-nowrap"
            :class="form.doc_type === dt ? 'bg-primary-600 text-white' : 'bg-surface text-neutral-600 hover:bg-neutral-50'">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" :d="dt === 'receipt' ? ICONS.download : dt === 'issue' ? ICONS.upload : ICONS.swap" />
            </svg>
            {{ t(`stock.doc_type.${dt}`) }}
          </button>
        </div>
      </div>

      <div v-if="methodA || doc?.journal_entry_id" class="mb-4 flex flex-wrap items-center gap-3 text-sm">
        <span class="rounded-md bg-primary-50 px-3 py-1 font-medium text-primary-800">{{ t('stock.perpetual.title') }}</span>
        <label v-if="manualIssue" class="flex flex-wrap items-center gap-2">
          {{ t('stock.analytics.default_purpose') }}
          <select v-model="form.accounting_purpose" data-test="stock-purpose" class="h-10 rounded-md border border-neutral-300 bg-surface px-3">
            <option value="">{{ t('stock.analytics.row_purposes') }}</option>
            <option v-for="p in purposes" :key="p" :value="p">{{ t(`stock.perpetual.purposes.${p}`) }}</option>
          </select>
        </label>
        <span v-else-if="doc?.accounting_purpose && doc.accounting_purpose !== 'line_purposes'">{{ t(`stock.perpetual.purposes.${doc.accounting_purpose}`) }}</span>
        <span v-else-if="isTransfer" class="text-neutral-600">{{ t('stock.perpetual.transfer') }}</span>
        <span v-else-if="isReceipt && !readOnly" class="text-neutral-600">{{ t('stock.perpetual.receipt_hint') }}</span>
        <RouterLink v-if="doc?.journal_entry_id && auth.canRead('accounting')" class="text-primary-700 underline"
          :to="{ name: 'accounting-journal', query: { entry_id: doc.journal_entry_id } }">
          {{ t('stock.perpetual.entry', { id: doc.journal_entry_id }) }}
        </RouterLink>
        <span v-if="doc?.accounting_revision">{{ t('stock.perpetual.adjustments', { count: doc.accounting_revision }) }}</span>
      </div>
      <div v-if="doc?.origin && doc.origin !== 'manual'" class="mb-4 text-xs text-neutral-500">
        {{ t('stock.documents.col_origin') }}: {{ t(`stock.origin.${doc.origin}`) }}
      </div>

      <!-- Čtečka: první na stránce (skenování je hlavní práce skladníka), na mobilu
           přilepená nahoře, aby zůstala vidět i při rolování řádků. -->
      <div v-if="!readOnly" class="sticky top-0 z-20 sm:static bg-surface border border-neutral-200 rounded-lg shadow-sm p-3 sm:px-5 mb-4">
        <StockScanBar ref="scanBar" :busy="scanBusy" :status="scanStatus" :autofocus="!isEdit" @scan="onScan" />
        <div v-if="scanLocations.from !== null || scanLocations.to !== null" data-test="stock-scan-locations" class="mt-2 flex flex-wrap items-center gap-2">
          <span v-for="which in (['from', 'to'] as const)" v-show="scanLocations[which] !== null" :key="which"
            class="inline-flex items-center gap-1.5 rounded-full bg-primary-50 text-primary-700 border border-primary-500/30 pl-3 pr-1 h-8 text-sm whitespace-nowrap">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.pin" /></svg>
            {{ t(which === 'to' ? 'stock.scan.location_chip_to' : isTransfer ? 'stock.scan.location_chip_from' : 'stock.scan.location_chip', { code: locationLabel(scanLocations[which]) }) }}
            <button type="button" :aria-label="t('stock.scan.location_clear')" :title="t('stock.scan.location_clear')" @click="clearScanLocation(which)"
              class="cursor-pointer w-6 h-6 inline-flex items-center justify-center rounded-full hover:bg-primary-100">
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
            </button>
          </span>
        </div>
        <div v-if="scanChoices" data-test="stock-scan-choices" class="mt-2 rounded-md border border-warning-500/50 bg-warning-50 divide-y divide-warning-500/20">
          <button v-for="item in scanChoices.items" :key="item.id" type="button" @click="chooseScan(item)"
            class="cursor-pointer w-full text-left px-3 py-2.5 text-sm hover:bg-warning-100 flex flex-wrap items-center justify-between gap-x-3">
            <span><span class="font-mono text-xs text-neutral-500">{{ item.sku }}</span> {{ item.name }}</span>
            <span class="text-xs text-neutral-500">{{ item.matched_unit ? `${item.unit} · ${item.matched_unit}` : item.unit }}</span>
          </button>
        </div>
      </div>

      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-3 sm:p-5 space-y-3 sm:space-y-4 mb-4">
        <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ isTransfer ? t('stock.documents.field_warehouse_from') : t('stock.documents.field_warehouse') }}</label>
            <select v-model="form.warehouse_id" :disabled="readOnly" @change="changeWarehouse('location_id')" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface disabled:bg-neutral-50 text-sm">
              <option :value="null">—</option>
              <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
            </select>
          </div>
          <div v-if="isTransfer">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.documents.field_warehouse_to') }}</label>
            <select v-model="form.warehouse_to_id" :disabled="readOnly" @change="changeWarehouse('location_to_id')" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface disabled:bg-neutral-50 text-sm">
              <option :value="null">—</option>
              <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.documents.field_date') }}</label>
            <DateInput v-model="form.doc_date" :disabled="readOnly" class="w-full h-10 px-3 border border-neutral-300 rounded-md disabled:bg-neutral-50 text-sm" />
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.documents.field_description') }}</label>
            <input v-model="form.description" type="text" :disabled="readOnly" class="w-full h-10 px-3 border border-neutral-300 rounded-md disabled:bg-neutral-50 text-sm" />
          </div>
          <div>
            <label :for="`${partnerListId}-input`" class="block text-sm font-medium text-neutral-700 mb-1">{{ t(isReceipt ? 'stock.documents.field_partner_receipt' : isTransfer ? 'stock.documents.field_partner' : 'stock.documents.field_partner_issue') }}</label>
            <input :id="`${partnerListId}-input`" v-model="form.partner_name" type="text" :list="partnerListId" autocomplete="off" :disabled="readOnly"
              @focus="suggestPartners(form.partner_name)" @input="onPartnerInput" class="w-full h-10 px-3 border border-neutral-300 rounded-md disabled:bg-neutral-50 text-sm" />
            <datalist :id="partnerListId">
              <option v-for="name in partnerOptions" :key="name" :value="name" />
            </datalist>
          </div>
        </div>
        <p class="hidden sm:block text-xs text-neutral-400">{{ t('stock.documents.number_preview_generic') }}</p>
      </div>

      <!-- Řádky -->
      <!-- overflow-visible: aby našeptávač (SearchableSelect dropdown) nebyl oříznut boxem -->
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm mb-4">
        <div class="px-3 sm:px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">
            {{ t('stock.documents.lines_title') }}
            <span v-if="lineCount" data-test="stock-line-count" class="ml-1 normal-case font-medium text-neutral-400">({{ lineCount }})</span>
          </h3>
          <button v-if="!readOnly" type="button" @click="addLine" :class="[btnOutline('primary'), 'whitespace-nowrap']">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
            {{ t('stock.documents.add_line') }}
          </button>
        </div>
        <!-- Hlavička sloupců — jen desktop (na mobilu má každé pole vlastní label uvnitř řádku) -->
        <div class="hidden sm:grid grid-cols-12 gap-3 px-4 py-2 border-b border-neutral-200 bg-neutral-50/60 text-xs font-medium uppercase tracking-wide text-neutral-500">
          <div class="col-span-4">{{ t('stock.documents.col_item') }}</div>
          <div class="col-span-2 text-right">{{ t('stock.documents.col_qty') }}</div>
          <div class="col-span-2 text-right">{{ t('stock.documents.col_unit_cost') }}</div>
          <div class="col-span-3">{{ t('stock.documents.field_description') }}</div>
          <div class="col-span-1"></div>
        </div>
        <div class="divide-y divide-neutral-100">
          <div v-if="lines.length === 0" class="px-5 py-6 text-center text-sm text-neutral-400">{{ t('stock.documents.no_lines') }}</div>
          <div v-for="(row, i) in lines" :key="i" data-test="stock-line"
            :class="['p-3 sm:p-4 grid grid-cols-2 sm:grid-cols-12 gap-2 sm:gap-3 items-start transition-colors', lastScannedIndex === i && !readOnly ? 'bg-success-50/70' : '']">
            <div class="col-span-2 sm:col-span-4">
              <label class="block text-xs font-medium text-neutral-500 mb-1 sm:hidden">{{ t('stock.documents.col_item') }}</label>
              <RouterLink v-if="readOnly && row.stock_item_id && row.option && auth.canRead('stock')"
                :to="`/stock/items/${row.stock_item_id}`"
                class="flex min-h-10 items-center text-sm break-words text-primary-600 hover:text-primary-700">{{ row.option.label }}</RouterLink>
              <SearchableSelect v-else
                :model-value="row.stock_item_id"
                :options="rowOptions[i] ?? []"
                remote
                :loading="rowLoading[i]"
                :selected-option="row.option"
                :disabled="readOnly"
                :placeholder="t('stock.documents.col_item')"
                :no-results-label="t('common.no_results')"
                @search="(q: string) => onSearch(i, q)"
                @update:model-value="(v: number | null) => onSelect(i, v)"
              />
              <StockItemLink v-if="!readOnly" :item-id="row.stock_item_id" new-tab link-only class="mt-1 inline-block text-xs">{{ t('stock.items.open_card') }}</StockItemLink>
              <p v-if="!isReceipt && row.stock_item_id" class="text-xs mt-0.5 text-neutral-400">
                {{ t(row.location_id !== null || isLocationTransfer ? 'stock.documents.col_available_warehouse' : 'stock.documents.col_available') }}: {{ rowAvailability(row) }}
              </p>
              <div v-if="row.remember_seller_code && !readOnly" class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-neutral-500">
                <span>{{ t('stock.receipt.remember_line_note') }}</span>
                <button type="button" :class="btnOutlineSm('neutral')" @click="row.remember_seller_code = false">
                  <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                  {{ t('stock.receipt.remember_line_cancel') }}
                </button>
              </div>
              <div v-if="row.fill_intrastat && !readOnly" class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-neutral-500">
                <span>{{ t('stock.receipt.intrastat_line_note') }}</span>
                <button type="button" :class="btnOutlineSm('neutral')" @click="row.fill_intrastat = false">
                  <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
                  {{ t('stock.receipt.intrastat_line_cancel') }}
                </button>
              </div>
            </div>
            <div class="col-span-2 sm:col-span-2">
              <label class="block text-xs font-medium text-neutral-500 mb-1 sm:hidden">{{ t('stock.documents.col_qty') }}<span v-if="row.unit"> ({{ row.unit }})</span></label>
              <div class="flex items-center gap-2">
                <!-- −/+ jen na mobilu: palcem na čtečce, ve sloupci na desktopu by zúžily pole. -->
                <button v-if="!readOnly" type="button" data-test="stock-qty-minus" :aria-label="t('stock.scan.qty_minus')" @click="changeQty(row, -1)"
                  :class="[btnOutline('neutral'), 'sm:hidden h-11! w-11! px-0! justify-center shrink-0']">
                  <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.minus" /></svg>
                </button>
                <input v-model="row.qty" v-select-on-focus type="number" inputmode="decimal" :step="quantityStepFor(row.unit)" min="0" :readonly="readOnly"
                  :class="['flex-1 min-w-0 w-full h-11 sm:h-10 px-2 border rounded-md bg-surface text-right font-mono text-base sm:text-sm disabled:bg-neutral-50', !readOnly && quantityTooPrecise(row.qty, row.unit) ? 'border-danger-400' : 'border-neutral-300']" :disabled="readOnly" />
                <button v-if="!readOnly" type="button" data-test="stock-qty-plus" :aria-label="t('stock.scan.qty_plus')" @click="changeQty(row, 1)"
                  :class="[btnOutline('primary'), 'sm:hidden h-11! w-11! px-0! justify-center shrink-0']">
                  <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                </button>
                <button v-if="!readOnly" type="button" @click="removeLine(i)" :title="t('common.delete')" :aria-label="t('common.delete')"
                  class="sm:hidden cursor-pointer w-11 h-11 shrink-0 inline-flex items-center justify-center text-danger-500 hover:bg-danger-50 rounded-md">
                  <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
                </button>
              </div>
              <p v-if="!readOnly && quantityTooPrecise(row.qty, row.unit)" data-test="qty-decimals-warning" class="mt-1 text-xs text-danger-600">
                {{ t('invoice.quantity_decimals_warning', { unit: row.unit, n: unitDecimalsFor(row.unit) }) }}
              </p>
            </div>
            <div :class="['col-span-1 sm:col-span-2', isReceipt ? '' : 'hidden sm:block']">
              <label class="block text-xs font-medium text-neutral-500 mb-1 sm:hidden">{{ t('stock.documents.col_unit_cost') }}</label>
              <input v-if="isReceipt" v-model="row.unit_cost" v-select-on-focus type="number" step="0.000001" min="0" :readonly="readOnly"
                class="w-full h-10 px-2 border border-neutral-300 rounded-md text-right font-mono text-sm disabled:bg-neutral-50" :disabled="readOnly" />
              <div v-else-if="readOnly && !isLocationTransfer && row.value_total !== ''" data-test="stock-line-posted-value"
                class="min-h-10 flex flex-col items-end justify-center text-right">
                <span class="font-mono text-sm whitespace-nowrap">{{ formatMoney(row.value_total) }}</span>
                <span v-if="postedUnitCost(row) !== null" class="text-xs text-neutral-500 whitespace-nowrap">
                  {{ t('stock.documents.posted_unit_cost', { price: formatUnitPrice(postedUnitCost(row)), unit: row.unit || t('stock.documents.posted_unit_fallback') }) }}
                </span>
              </div>
              <div v-else class="h-10 flex items-center justify-end text-xs text-neutral-400 italic" data-test="stock-line-valuation-hint">{{ isLocationTransfer ? t('stock.documents.location_transfer_valuation') : draftValuationHint }}</div>
              <!-- Rozpuštěné vedlejší náklady jsou na řádku už uložené, ale sekce
                   níž se při načtení dokladu neplní. Bez tohohle řádku uživatel
                   nevidí, že tam nějaká částka je, a další náklad přičte navrch. -->
              <p v-if="isReceipt && Number(row.extra_cost) > 0" class="text-xs mt-0.5 text-right text-neutral-500">
                {{ t('stock.documents.extra_cost_allocated') }}: <span class="whitespace-nowrap">{{ formatMoney(row.extra_cost) }}</span>
              </p>
            </div>
            <div :class="[isReceipt ? 'col-span-1' : 'col-span-2', 'sm:col-span-3']">
              <label class="block text-xs font-medium text-neutral-500 mb-1 sm:hidden">{{ t('stock.documents.field_description') }}</label>
              <input v-model="row.note" type="text" :disabled="readOnly"
                class="w-full h-10 px-2 border border-neutral-300 rounded-md bg-surface text-sm disabled:bg-neutral-50" />
            </div>
            <div class="hidden sm:flex sm:col-span-1 sm:justify-end">
              <button v-if="!readOnly" type="button" @click="removeLine(i)" :title="t('common.delete')"
                class="cursor-pointer w-9 h-9 inline-flex items-center justify-center text-danger-500 hover:bg-danger-50 rounded-md">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
              </button>
            </div>
            <div v-if="row.stock_item_id !== null && (manualIssue || (readOnly && methodA && row.accounting_purpose))"
              class="col-span-2 sm:col-span-12 flex flex-wrap items-end gap-3">
              <label v-if="manualIssue" class="min-w-[10rem] text-xs font-medium text-neutral-600">
                {{ t('stock.perpetual.purpose') }}
                <select v-model="row.accounting_purpose" data-test="stock-line-purpose"
                  class="block h-9 w-full rounded border border-neutral-300 bg-surface px-2 text-sm">
                  <option :value="null">{{ t('stock.analytics.use_default_purpose') }}</option>
                  <option v-for="p in purposes" :key="p" :value="p">{{ t(`stock.perpetual.purposes.${p}`) }}</option>
                </select>
              </label>
              <span v-else class="text-sm">{{ t(`stock.perpetual.purposes.${row.accounting_purpose}`) }}</span>
              <DimensionFields v-if="manualIssue || Object.keys(row.accounting_dimensions ?? {}).length"
                v-model="row.accounting_dimensions" :disabled="readOnly" compact class="min-w-0 flex-1" />
              <span v-if="readOnly && row.accounting_posting_plan && row.accounting_posting_plan.debit !== row.accounting_posting_plan.credit && auth.canRead('accounting')"
                class="text-sm text-neutral-600">
                {{ t('stock.analytics.account_pair', { debit: row.accounting_posting_plan.debit, credit: row.accounting_posting_plan.credit }) }}
              </span>
            </div>
            <div v-if="row.stock_item_id !== null && row.tracking_mode === 'none' && (isLocationTransfer || row.location_id !== null || row.location_to_id !== null || (!readOnly && (sourceLocationOptions.length || (isTransfer && targetLocationOptions.length))))"
              class="col-span-2 sm:col-span-12 grid grid-cols-1 sm:grid-cols-2 gap-2 rounded-md border border-neutral-200 bg-neutral-50/60 p-3">
              <div>
                <label :for="`stock-line-${i}-location`" class="block text-xs font-medium text-neutral-600 mb-1">{{ isTransfer ? t('stock.documents.field_location_from') : t('stock.documents.field_location') }}</label>
                <SearchableSelect v-model="row.location_id" :input-id="`stock-line-${i}-location`" :options="sourceLocationOptions"
                  :selected-option="selectedLocation(row.location_id)" :disabled="readOnly || (!sourceLocationOptions.length && row.location_id === null)"
                  :placeholder="t(isReceipt || isLocationTransfer || readOnly ? 'stock.tracking.no_location' : 'stock.documents.automatic_location')"
                  :clear-label="t('stock.locations.clear_selection')" :no-results-label="t('common.no_results')" />
              </div>
              <div v-if="isTransfer">
                <label :for="`stock-line-${i}-location-to`" class="block text-xs font-medium text-neutral-600 mb-1">{{ t('stock.documents.field_location_to') }}</label>
                <SearchableSelect v-model="row.location_to_id" :input-id="`stock-line-${i}-location-to`" :options="targetLocationOptions"
                  :selected-option="selectedLocation(row.location_to_id)" :disabled="readOnly || (!targetLocationOptions.length && row.location_to_id === null)"
                  :placeholder="t('stock.tracking.no_location')" :clear-label="t('stock.locations.clear_selection')" :no-results-label="t('common.no_results')" />
              </div>
            </div>
            <div v-if="row.tracking_mode !== 'none'" class="col-span-2 sm:col-span-12 rounded-md border border-neutral-200 bg-neutral-50/60 p-3">
              <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                <p class="text-xs font-semibold text-neutral-700">{{ t(`stock.tracking.mode_${row.tracking_mode}`) }}</p>
                <button v-if="!readOnly" type="button" @click="addTracking(row)" :class="btnOutline('primary')">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                  {{ t('stock.tracking.add_allocation') }}
                </button>
              </div>
              <p v-if="row.tracking_allocations.length === 0" class="text-xs text-warning-600">{{ t('stock.tracking.required_hint') }}</p>
              <div v-for="(allocation, ai) in row.tracking_allocations" :key="ai" class="grid grid-cols-1 sm:grid-cols-7 gap-2 mb-2">
                <input v-if="row.tracking_mode === 'serial'" v-model="allocation.serial_number" :disabled="readOnly" :placeholder="t('stock.tracking.serial_number')" class="h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
                <input v-else v-model="allocation.lot_code" :disabled="readOnly" :placeholder="t('stock.tracking.lot_code')" class="h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono" />
                <DateInput v-if="row.tracking_mode === 'lot'" v-model="allocation.expires_on" :disabled="readOnly" class="h-9 px-2 border border-neutral-300 rounded-md text-sm" />
                <input v-model="allocation.quantity" type="number" step="0.001" min="0.001" :disabled="readOnly || row.tracking_mode === 'serial'" class="h-9 px-2 border border-neutral-300 rounded-md text-sm text-right font-mono" />
                <select v-model="allocation.unit_code" :disabled="readOnly || row.tracking_mode === 'serial'" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
                  <option value="">{{ t('stock.tracking.base_unit', { unit: row.option?.secondary ?? '' }) }}</option>
                  <option v-for="unit in row.tracking_units" :key="unit.unit_code" :value="unit.unit_code">{{ unit.unit_code }} ({{ unit.numerator }}/{{ unit.denominator }})</option>
                </select>
                <select v-model="allocation.location_id" :disabled="readOnly" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
                  <option :value="null">{{ t('stock.tracking.no_location') }}</option>
                  <option v-for="location in locationsFor(form.warehouse_id)" :key="location.id" :value="location.id">{{ location.code }} - {{ location.name }}</option>
                </select>
                <select v-if="isTransfer" v-model="allocation.location_to_id" :disabled="readOnly" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
                  <option :value="null">{{ t('stock.tracking.no_location') }}</option>
                  <option v-for="location in locationsFor(form.warehouse_to_id)" :key="location.id" :value="location.id">{{ location.code }} - {{ location.name }}</option>
                </select>
                <button v-if="!readOnly" type="button" @click="row.tracking_allocations.splice(ai, 1)" :class="btnOutline('danger')">{{ t('common.delete') }}</button>
              </div>
            </div>
          </div>
        </div>
        <div v-if="documentTotal" data-test="stock-document-total"
          class="px-3 sm:px-5 py-3 border-t border-neutral-200 bg-neutral-50/60 rounded-b-lg flex flex-wrap items-baseline justify-end gap-x-6 gap-y-1 text-sm">
          <span v-if="documentTotal.extra > 0" class="text-neutral-500">{{ t('stock.documents.total_goods') }}:
            <span class="font-mono whitespace-nowrap">{{ formatMoney(documentTotal.goods / 100) }}</span></span>
          <span v-if="documentTotal.extra > 0" class="text-neutral-500">{{ t('stock.documents.total_extra') }}:
            <span class="font-mono whitespace-nowrap">{{ formatMoney(documentTotal.extra / 100) }}</span></span>
          <span class="font-semibold text-neutral-800">{{ t('stock.documents.total_value') }}:
            <span data-test="stock-document-total-value" class="font-mono whitespace-nowrap">{{ formatMoney(documentTotal.total / 100) }}</span></span>
        </div>
      </div>

      <section v-if="isReceipt && (!readOnly || canEditPostedCosts || hasStoredLandedCosts || postedCostsLockedReason)"
        class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden mb-4" data-test="stock-landed-costs">
        <div class="px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-2">
          <div class="min-w-0">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('stock.documents.landed_costs_title') }}</h3>
            <p v-if="landedCostFieldsEditable" class="text-xs text-neutral-500 mt-0.5">
              {{ t(readOnly ? 'stock.documents.posted_landed_costs_hint' : 'stock.documents.landed_costs_hint') }}
            </p>
          </div>
          <p v-if="methodA && !canLinkLandedCosts && !readOnly" class="text-xs text-neutral-500">
            {{ t('stock.landed_source.permission') }}
          </p>
          <button v-if="landedCostFieldsEditable" type="button" @click="addLandedCost" :disabled="savingPostedCosts" :class="btnOutline('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
            {{ t('stock.documents.add_landed_cost') }}
          </button>
          <button v-else-if="canEditPostedCosts" type="button" @click="openPostedCosts" :class="btnOutline('neutral')" data-test="stock-edit-posted-landed-costs">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
            {{ t('stock.documents.edit_landed_costs') }}
          </button>
          <p v-else-if="postedCostsLockedReason" data-test="stock-landed-costs-locked" class="flex items-center gap-1.5 text-xs text-neutral-500">
            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.lock" /></svg>
            {{ postedCostsLockedReason }}
          </p>
        </div>
        <div v-if="landedCostFieldsEditable && landedCosts.length" class="divide-y divide-neutral-100">
          <div v-for="(c, i) in landedCosts" :key="i"
            class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-2 p-3 lg:grid-cols-[minmax(0,1.3fr)_minmax(7rem,.6fr)_minmax(9.75rem,.7fr)_auto]">
            <LandedCostSourcePicker v-if="methodA" class="col-span-full"
              :invoice-id="c.purchase_invoice_id" :item-id="c.purchase_invoice_item_id" :disabled="savingPostedCosts"
              @change="setLandedCostSource(c, $event)" />
            <label v-if="methodA" class="col-span-full max-w-sm text-sm">
              {{ t('stock.landed_source.customs_document') }}
              <input v-model.trim="c.customs_document_number" type="text" maxlength="96" :disabled="savingPostedCosts"
                class="form-input mt-1 w-full" />
            </label>
            <input v-model="c.description" type="text" :placeholder="t('stock.documents.field_description')" :aria-label="t('stock.documents.field_description')"
              :disabled="savingPostedCosts" class="form-input col-span-2 min-w-0 w-full lg:col-span-1" />
            <input v-model="c.amount" type="number" inputmode="decimal" step="0.01" min="0.01" :max="maxLandedCostAmount"
              :placeholder="t('common.amount')" :aria-label="t('stock.documents.landed_cost_amount')"
              :disabled="savingPostedCosts" class="form-input col-span-2 min-w-0 w-full text-right font-mono lg:col-span-1" />
            <select v-model="c.allocation" class="form-select min-w-0 w-full" :aria-label="t('stock.documents.landed_cost_allocation')" :disabled="savingPostedCosts">
              <option value="by_value">{{ t('stock.documents.allocation_by_value') }}</option>
              <option value="by_qty">{{ t('stock.documents.allocation_by_qty') }}</option>
              <option v-if="methodA" value="by_weight">{{ t('stock.documents.allocation_by_weight') }}</option>
            </select>
            <button type="button" @click="removeLandedCost(i)" :title="t('common.delete')" :aria-label="t('common.delete')"
              :disabled="savingPostedCosts"
              class="justify-self-end cursor-pointer w-9 h-9 inline-flex items-center justify-center text-danger-500 hover:bg-danger-50 rounded-md disabled:opacity-50">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
            </button>
          </div>
        </div>
        <ul v-else-if="!landedCostFieldsEditable && landedCosts.length" class="divide-y divide-neutral-100 text-sm">
          <li v-for="(cost, index) in landedCosts" :key="index" class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 px-5 py-3">
            <div class="min-w-0">
              <p class="break-words font-medium">{{ cost.description }}</p>
              <p v-if="cost.customs_document_number" class="break-words text-xs text-neutral-500">
                {{ t('stock.landed_source.customs_document') }} {{ cost.customs_document_number }}
              </p>
              <p class="text-xs text-neutral-500">
                {{ t(`stock.documents.landed_cost_allocated_${cost.allocation}`) }}
              </p>
            </div>
            <span class="max-w-full break-words font-mono">{{ formatMoney(cost.amount) }}</span>
          </li>
        </ul>
        <p v-else-if="readOnly && !editingPostedCosts" class="px-5 py-3 text-xs text-neutral-500">{{ t('stock.documents.no_stored_landed_costs') }}</p>
        <div v-if="editingPostedCosts" class="space-y-2 border-t border-neutral-200 px-5 py-3">
          <p v-if="postedCostsError" role="alert" class="break-words text-xs text-danger-700">{{ postedCostsError }}</p>
          <label v-if="methodA && doc?.dated_costs_enabled" class="block max-w-sm text-sm">
            {{ t('stock.purchase_match.correction_date') }}
            <DateInput v-model="costDate" :min="doc.doc_date" :disabled="savingPostedCosts" class="form-input" />
            <span class="mt-1 block text-xs text-neutral-500">{{ t('stock.purchase_match.date_help') }}</span>
          </label>
          <div v-if="costImpact" class="space-y-2" data-test="stock-accounting-impact">
            <h4 class="text-sm font-semibold">{{ t('stock.analytics.impact') }}</h4>
            <p v-if="costImpact.correction_date" class="text-sm">{{ t('stock.purchase_match.dated_note', { date: formatDate(costImpact.correction_date) }) }}</p>
            <p v-if="costImpact.stock_value && costImpact.expense_value" class="text-sm font-medium">
              {{ t('stock.purchase_match.split', { difference: formatMoney(Number(costImpact.stock_value) + Number(costImpact.expense_value)),
                stock: formatMoney(costImpact.stock_value), expense: formatMoney(costImpact.expense_value) }) }}
            </p>
            <StockDatedCostBreakdown v-if="costImpact.breakdown?.length" :parts="costImpact.breakdown" />
            <p v-if="!costImpact.rows.length" class="text-sm">{{ t('stock.analytics.no_impact') }}</p>
            <ul v-else class="divide-y border-y text-sm">
              <li v-for="(row, index) in costImpact.rows" :key="index" class="flex flex-wrap gap-2 py-2">
                <RouterLink :to="{ name: 'stock-document-detail', params: { id: row.document_id } }" class="font-medium text-primary-700 underline">{{ row.doc_number }}</RouterLink>
                <span>{{ formatDate(row.doc_date) }}</span>
                <span v-if="!costImpact.correction_date">{{ formatMoney(row.old_amount) }} → {{ formatMoney(row.new_amount) }}</span>
                <span>{{ t(`stock.analytics.side.${row.side}`) }} {{ row.account_code }} · {{ formatMoney(row.amount) }}</span>
                <span v-for="dimension in row.dimensions" :key="dimension.type_id" class="text-neutral-600">
                  {{ dimension.type_name }} · {{ dimension.value_name }}
                </span>
              </li>
            </ul>
            <p v-if="costImpact.has_more" class="text-sm">{{ t('stock.analytics.more_impact') }}</p>
          </div>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="savingPostedCosts"
              data-test="stock-cancel-posted-landed-costs" @click="closePostedCosts">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
            <button v-if="methodA" type="button" :class="btnOutline('primary')" :disabled="savingPostedCosts || loadingCostImpact"
              data-test="stock-preview-posted-landed-costs" @click="previewPostedCosts">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
              {{ t('stock.analytics.preview') }}
            </button>
            <button type="button" :class="btnFilled('primary')" :disabled="savingPostedCosts || (methodA && !costImpact)"
              data-test="stock-save-posted-landed-costs" @click="savePostedCosts">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ t(savingPostedCosts ? 'common.saving' : 'stock.documents.save_landed_costs') }}
            </button>
          </div>
        </div>
      </section>

      <div v-if="error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500 mb-4">{{ error }}</div>

      <!-- Storno modal -->
      <div v-if="reverseOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" @click.self="reverseOpen = false">
        <div class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
          <h3 class="text-lg font-semibold mb-1">{{ t('stock.documents.cancel_confirm_title') }}</h3>
          <p class="text-sm text-neutral-500 mb-3">{{ doc?.doc_number }}</p>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.documents.cancel_reason') }}</label>
          <textarea v-model="reverseReason" rows="2" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm mb-3"></textarea>
          <div class="flex flex-wrap justify-end gap-2">
            <button @click="reverseOpen = false" :class="btnOutline('neutral')">{{ t('common.cancel') }}</button>
            <button @click="reverse" :disabled="reversing" :class="btnFilled('danger')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
              {{ reversing ? t('common.saving') : t('stock.documents.cancel') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Vydané faktury vzniklé z řádků příjemky -->
      <div v-if="auth.canRead('invoices') && doc?.sales_invoices?.length" data-test="receipt-sales-invoices" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden mb-4">
        <div class="px-5 py-3 border-b border-neutral-200">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('stock.receipt_invoice.list_title') }}</h3>
        </div>
        <div class="divide-y divide-neutral-100">
          <RouterLink v-for="i in doc.sales_invoices" :key="i.invoice_id" :to="`/invoices/${i.invoice_id}`"
            class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5 text-sm hover:bg-neutral-50">
            <span class="flex flex-wrap items-center gap-2">
              <span class="font-mono text-xs text-neutral-500">{{ i.varsymbol || t('stock.receipt_invoice.draft') }}</span>
              <span>{{ i.client_name }}</span>
              <span class="text-xs text-neutral-500">{{ t('stock.receipt_invoice.lines', { lines: i.line_nos.join(', ') }) }}</span>
            </span>
            <span class="text-xs px-2 py-0.5 rounded" :class="statusBadgeClass(i.status ?? '')">{{ statusLabel(i.status ?? '') }}</span>
          </RouterLink>
        </div>
      </div>

      <ReceiptInvoiceModal v-if="invoiceOpen && doc" :document="doc" @close="invoiceOpen = false" />
      <ReceiptImportModal v-if="receiptImportOpen && doc" :document-id="doc.id" :document-date="doc.doc_date" @close="receiptImportOpen = false" @created="onReceiptImported" />

      <div v-if="!readOnly" class="flex justify-end">
        <RouterLink to="/stock/documents" class="text-sm text-neutral-500 hover:text-neutral-700">{{ t('common.cancel') }}</RouterLink>
      </div>

      <!-- Mobil a čtečky: tytéž akce jako ActionBar nahoře, na dosah palce po skenování. -->
      <div v-if="!readOnly && auth.canWrite('stock.documents.write')" data-test="stock-mobile-actions"
        class="sm:hidden sticky bottom-[var(--app-footer-height,0px)] z-20 mt-4 -mx-1 flex items-center gap-2 bg-surface border border-neutral-200 rounded-lg shadow-lg p-2">
        <span class="text-xs text-neutral-500 px-1 whitespace-nowrap">{{ t('stock.scan.lines_count', { n: lineCount }) }}</span>
        <button type="button" :disabled="saving || posting" @click="saveDraft" :class="[btnOutline('neutral'), 'h-11! ml-auto whitespace-nowrap']">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
          {{ t('stock.scan.save_short') }}
        </button>
        <button type="button" :disabled="saving || posting" @click="post" :class="[btnFilled('primary'), 'h-11! whitespace-nowrap']">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t('stock.documents.post') }}
        </button>
      </div>
    </template>
    <InsufficientStockDialog v-if="insufficientStock" :items="insufficientStock" @close="insufficientStock = null" />
  </div>
</template>
