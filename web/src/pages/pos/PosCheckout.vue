<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AppBrand from '@/components/layout/AppBrand.vue'
import EetRecordBadge from '@/components/eet/EetRecordBadge.vue'
import Modal from '@/components/ui/Modal.vue'
import { formInput } from '@/components/ui/formStyles'
import PosKeypad from './PosKeypad.vue'
import { createPosScanBuffer, posScanMaxGap } from './scanBuffer'
import PosReceiptHistory from './PosReceiptHistory.vue'
import PosStaffCashTip from './PosStaffCashTip.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { apiErrorMessage } from '@/api/errors'
import { posApi, type PosCapabilities, type PosChannel, type PosReceipt } from '@/api/pos'
import type { CashRegister } from '@/api/cash'
import type { VatRate } from '@/api/codebooks'
import type { EetRecordStatus } from '@/api/eet'
import type { PriceListResponse } from '@/api/priceList'
import type { StockItemSearchResult } from '@/api/stock'
import { useAuthStore } from '@/stores/auth'
import { useSupplierSwitch } from '@/composables/useSupplierSwitch'
import { choosePosDevice, posDeviceAvailable, posDeviceId } from '@/utils/posEetDevice'
import { useSupplierStore } from '@/stores/supplier'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import {
  amountDue, emptyDesk, grossUnitCents, lineCents, maxLines, moneyInput,
  receiptLimitCents, saleRequest, type PosDesk, type PosLine, type PosProduct,
} from './posModel'

const { t, locale } = useI18n()
const auth = useAuthStore()
const router = useRouter()
const route = useRoute()
const security = useSessionSecurityStore()
const suppliers = useSupplierStore()
const supplier = computed(() => suppliers.currentSupplier)
const supplierId = computed(() => supplier.value?.id ?? 0)
const { switching, switchTo } = useSupplierSwitch()
const linkedSupplier = computed(() => posDeviceId(route.query.supplier_id))
const companyMismatch = computed(() => route.query.supplier_id !== undefined && linkedSupplier.value !== supplierId.value)
const switchTarget = computed(() => suppliers.domainLocked ? undefined
  : suppliers.availableSuppliers.find(entry => entry.id === linkedSupplier.value))
const storageKey = computed(() => `myucto.pos.v1.${auth.user?.id ?? 0}.${supplierId.value}`)
const desk = ref<PosDesk>(emptyDesk())
const capabilities = ref<PosCapabilities>()
const registers = ref<CashRegister[]>([])
const listedRegisters = ref<CashRegister[]>()
const vatRates = ref<VatRate[]>([])
const products = ref<PosProduct[]>([])
const search = ref('')
const section = ref<'catalog' | 'cart'>('catalog')
const catalogSource = ref<'stock' | 'priceList'>('priceList')
const checkout = ref(false)
const history = ref(false)
const refundBusy = ref(false)
const salesView = ref<'amount' | 'catalog'>('amount')
const stationOpen = ref(false)
const readyDeviceId = ref<number>()
const cashPad = ref(false)
const manualDescriptionOpen = ref(false)
const scanInput = ref<HTMLInputElement>()
const descriptionInput = ref<HTMLInputElement>()
const fullscreenAvailable = document.fullscreenEnabled
const fullscreenActive = ref(Boolean(document.fullscreenElement))
const scanCode = ref('')
const scanOutcome = ref<{ code: string, text: string, tone: 'error' | 'success' }>()
const scanAlternatives = ref<{ code: string, products: PosProduct[] }[]>([])
const scanJobs = ref(0)
const recentLine = ref<{ id: string, name: string, price: number }>()
const scanBuffer = createPosScanBuffer()
const keypadScanBuffer = createPosScanBuffer(8)
let keypadScanStart: string | undefined
let keypadScanTimestamp = 0
let scanQueue: Promise<void> = Promise.resolve()
const selectedReceipt = ref<PosReceipt | null>(null)
const busy = ref(false)
const online = ref(navigator.onLine)
const loading = ref(false)
const searchLoading = ref(false)
const message = ref('')
const error = ref('')
const catalogError = ref('')
const channel = ref<PosChannel>('cash')
const received = ref('')
const staffCashTip = ref('')
const staffCashTipCents = computed(() => staffCashTip.value.trim() ? moneyInput(staffCashTip.value) : 0)
const manualName = ref('')
const manualPrice = ref('')
const manualVat = ref<number>()
const manualCents = computed(() => moneyInput(manualPrice.value))
const machineKey = computed(() => `myucto.pos.station.${supplierId.value}`)
const stationNotReady = computed(() => Boolean(deviceIssue.value || linkedRegisterUnavailable.value
  || (capabilities.value?.mobile_receipt_channels.includes('cash') && registers.value.length && !registerId.value)))
let searchGeneration = 0

const canLock = computed(() => security.state?.session_state === 'active'
  && security.state.unlock_methods.includes('passkey'))
const canSell = computed(() => auth.canWrite('invoices.create')
  && auth.canWrite('invoices.issue') && auth.canWrite('invoices.mark_paid'))
const canUseStock = computed(() => supplier.value?.stock_enabled === true && auth.canRead('stock'))
const canUseEet = computed(() => auth.canWrite('eet.accept_payment'))
const canReturn = computed(() => canSell.value && auth.canWrite('invoices.cancel'))
const activeDevices = computed(() => capabilities.value?.devices.filter(entry => posDeviceAvailable(entry)) ?? [])
const device = computed(() => choosePosDevice(activeDevices.value, route.query.device_id,
  readyDeviceId.value ?? desk.value.deviceId, capabilities.value?.default_device_id ?? null))
const needsDevice = computed(() => Boolean(capabilities.value?.enabled || route.query.device_id !== undefined))
const canOpenEetSettings = computed(() => auth.canRead('eet.settings'))
const eetSettingsHref = '/eet/settings?section=devices'
const linkedRegister = computed(() => device.value?.cash_register_id ?? undefined)
const linkedRegisterUnavailable = computed(() => linkedRegister.value !== undefined && listedRegisters.value !== undefined
  && !registers.value.some(register => register.id === linkedRegister.value))
const registerId = computed(() => {
  if (linkedRegister.value !== undefined) return linkedRegister.value
  if (needsDevice.value && desk.value.registerDeviceId !== device.value?.id) return undefined
  return registers.value.find(register => register.id === desk.value.registerId)?.id
})
const registerName = computed(() => registers.value.find(register => register.id === linkedRegister.value)?.name
  ?? t('pos.register_id', { id: linkedRegister.value }))
const deviceIssue = computed(() => {
  if (!capabilities.value || device.value) return ''
  if (route.query.device_id !== undefined || (capabilities.value.enabled && (readyDeviceId.value !== undefined || desk.value.deviceId !== undefined))) {
    return t('pos.device_unavailable')
  }
  if (!capabilities.value.enabled) return ''
  return t(activeDevices.value.length ? 'pos.device_required' : 'pos.device_missing')
})

function deviceLabel(entry: (typeof activeDevices.value)[number]) {
  return entry.name ? `${entry.code} · ${entry.name}` : entry.code
}

function deviceUnitLabel(entry: (typeof activeDevices.value)[number]) {
  const unit = t('pos.device_unit', { number: entry.unit_number, name: entry.unit_name })
  const delegation = entry.delegation === 'single' ? t('pos.device_delegated', { eic: entry.delegating_eic })
    : entry.delegation === 'multiple' ? t('pos.device_delegated_multiple') : ''
  return delegation ? `${unit} · ${delegation}` : unit
}
const stationLabel = computed(() => device.value
  ? deviceLabel(device.value)
  : (registers.value.find(register => register.id === registerId.value)?.name ?? supplier.value?.company_name ?? ''))
const cashSuggestions = computed(() => [5000, 10000, 20000, 50000, 100000, 200000, 500000]
  .filter(amount => amount > payable.value).slice(0, 3))
const subtotal = computed(() => desk.value.lines.reduce((sum, line) => sum + lineCents(line), 0))
const payable = computed(() => amountDue(subtotal.value, channel.value, supplier.value?.default_rounding_mode))
const cashReceived = computed(() => received.value.trim() ? moneyInput(received.value) : payable.value)
const change = computed(() => channel.value === 'cash' && cashReceived.value !== null
  ? Math.max(cashReceived.value - payable.value, 0) : 0)
const pending = computed(() => desk.value.pending)
const eetRecordStatuses: readonly EetRecordStatus[] = ['pending', 'sending', 'retry_wait', 'confirmed', 'confirmed_warning', 'action_required', 'verification_ok', 'external']
const receiptEetRecord = computed(() => eetRecordStatuses.find(status => status === selectedReceipt.value?.states.eet))
const receiptEetDecision = computed(() => {
  const state = selectedReceipt.value?.states.eet
  return state === 'inactive' || state === 'not_subject' ? `pos.eet.${state}` : 'pos.eet.other'
})
const qr = computed(() => pending.value?.receipt?.payment.intent)
const cartLocked = computed(() => !!pending.value || busy.value)
const connectionBlocked = computed(() => companyMismatch.value || !canSell.value || !online.value || !capabilities.value
  || (capabilities.value.enabled && !canUseEet.value))
const checkoutBlocked = computed(() => connectionBlocked.value || (needsDevice.value && !device.value)
  || scanJobs.value > 0 || scanAlternatives.value.length > 0)
const paymentMethods: { id: PosChannel, icon: string }[] = [
  { id: 'cash', icon: ICONS.coin }, { id: 'card_terminal', icon: 'M3 6h18v12H3zM3 10h18m-14 4h3' },
  { id: 'qr_in_person', icon: ICONS.qr }, { id: 'stored_value', icon: ICONS.tag },
]
const canPay = computed(() => !checkoutBlocked.value && !cartLocked.value && subtotal.value > 0 && subtotal.value <= receiptLimitCents)
const saleCardControlsLocked = computed(() => cartLocked.value || checkout.value || history.value)
const overLimit = computed(() => subtotal.value > receiptLimitCents || payable.value > receiptLimitCents)
const validPayment = computed(() => payable.value > 0 && !overLimit.value && channelAllowed(channel.value)
  && (channel.value !== 'cash' || (!!registerId.value && cashReceived.value !== null
    && cashReceived.value >= payable.value && staffCashTipCents.value !== null)))
const vatChoices = computed(() => supplier.value?.is_vat_payer
  ? [...new Set(vatRates.value.filter(rate => !rate.is_reverse_charge).map(rate => rate.rate_percent))] : [0])

const canAddAmount = computed(() => !saleCardControlsLocked.value && !loading.value && canSell.value
  && manualCents.value !== null && manualCents.value > 0 && vatChoices.value.includes(manualVat.value ?? -1))
const canScan = computed(() => online.value && !loading.value && !saleCardControlsLocked.value && !stationOpen.value
  && !companyMismatch.value && canSell.value && !!capabilities.value)

watch(vatChoices, (choices) => {
  if (choices.includes(manualVat.value ?? -1)) return
  const defaultRate = vatRates.value.find(rate => rate.is_default && choices.includes(rate.rate_percent))
  manualVat.value = defaultRate?.rate_percent ?? (choices.length === 1 ? choices[0] : undefined)
}, { immediate: true })

function currency(cents: number) {
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}

function readDesk(key: string) {
  const saved = localStorage.getItem(key)
  return saved ? JSON.parse(saved) as PosDesk : emptyDesk()
}

function updateDesk(next: PosDesk, key = storageKey.value) {
  try {
    localStorage.setItem(key, JSON.stringify(next))
    if (key === storageKey.value) desk.value = next
    return true
  } catch {
    error.value = t('pos.storage_error')
    return false
  }
}

async function editDesk(edit: (current: PosDesk) => PosDesk | null) {
  const key = storageKey.value
  if (!navigator.locks) { error.value = t('pos.lock_unavailable'); return false }
  try {
    return await navigator.locks.request(key, () => {
      if (key !== storageKey.value) return false
      const current = readDesk(key)
      const next = current.pending ? null : edit(current)
      if (next) return updateDesk(next, key)
      desk.value = current
      return false
    })
  } catch {
    if (key === storageKey.value) error.value = t('pos.storage_error')
    return false
  }
}

function syncStorage(event: StorageEvent) {
  if (event.key !== storageKey.value) return
  try { desk.value = readDesk(storageKey.value) } catch { error.value = t('pos.storage_error') }
}
function syncOnline() { online.value = navigator.onLine }

function stockProduct(item: StockItemSearchResult): PosProduct | null {
  const price = item.effective_price ?? item.sale_price_without_vat
  const vatRate = vatRates.value.find(rate => rate.id === item.vat_rate_id)?.rate_percent
  if (item.tracking_mode === 'serial' || item.tracking_mode === 'lot'
      || (item.matched_unit && item.matched_unit !== item.unit) || price === null
      || (supplier.value?.is_vat_payer && vatRate === undefined)) return null
  const rate = supplier.value?.is_vat_payer ? (vatRate ?? 0) : 0
  return { key: `stock:${item.id}`, code: item.sku, description: item.name, stockId: item.id,
    unit: item.unit, vatRate: rate, unitCents: grossUnitCents(price, rate, false) }
}

function priceProduct(item: PriceListResponse['data'][number]): PosProduct | null {
  const resolved = item.resolved_price
  const price = resolved?.unit_price_without_vat ?? (item.base_currency_code === 'CZK' ? item.base_unit_price
    : item.prices.find(entry => entry.currency_code === 'CZK' && !entry.archived)?.unit_price)
  if (price == null) return null
  const vatRate = supplier.value?.is_vat_payer ? item.vat_rate_percent : 0
  return { key: `price:${item.id}`, code: item.code, description: item.name, unit: item.unit,
    vatRate, unitCents: grossUnitCents(price, vatRate, resolved?.prices_include_vat ?? item.prices_include_vat) }
}

async function loadProducts() {
  const generation = ++searchGeneration
  const id = supplierId.value
  const query = search.value.trim()
  const source = catalogSource.value
  searchLoading.value = true
  catalogError.value = ''
  products.value = []
  try {
    const next = source === 'stock'
      ? (await posApi.stock(id, query)).map(stockProduct).filter(product => product !== null)
      : (await posApi.priceList(id, query)).map(priceProduct).filter(product => product !== null)
    if (generation === searchGeneration) products.value = next.filter(item => Number.isSafeInteger(item.unitCents) && item.unitCents > 0)
  } catch (issue) {
    if (generation === searchGeneration) catalogError.value = apiErrorMessage(issue, t('pos.catalog_error'))
  } finally {
    if (generation === searchGeneration) searchLoading.value = false
  }
}

watch([search, catalogSource], (_, __, onCleanup) => {
  ++searchGeneration
  const timeout = setTimeout(() => { if (!loading.value) void loadProducts() }, 200)
  onCleanup(() => clearTimeout(timeout))
})

async function initialize() {
  const id = supplierId.value
  if (!id || !auth.user || companyMismatch.value) return
  loading.value = true
  error.value = ''
  capabilities.value = undefined
  registers.value = []
  listedRegisters.value = undefined
  vatRates.value = []
  selectedReceipt.value = null
  products.value = []
  ++searchGeneration
  try {
    desk.value = readDesk(storageKey.value)
    readyDeviceId.value = posDeviceId(localStorage.getItem(machineKey.value))
    salesView.value = localStorage.getItem(`${machineKey.value}.view`) === 'catalog' ? 'catalog' : 'amount'
    scanOutcome.value = undefined
    scanAlternatives.value = []
    recentLine.value = undefined
    const [cap, rates, cash] = await Promise.all([
      posApi.capabilities(id), posApi.vatRates(id),
      posApi.registers(id).catch(() => undefined),
    ])
    if (id !== supplierId.value || companyMismatch.value) return
    capabilities.value = cap
    vatRates.value = rates
    listedRegisters.value = cash
    registers.value = (cash ?? []).filter(register => register.is_active && register.currency_code === 'CZK')
    if (!cap.enabled && route.query.device_id === undefined) {
      await editDesk(current => ({
        ...current,
        registerId: (registers.value.find(r => r.id === current.registerId)
          ?? registers.value.find(r => r.is_default) ?? registers.value[0])?.id,
        registerDeviceId: undefined,
      }))
    }
    catalogSource.value = canUseStock.value ? 'stock' : 'priceList'
    await loadProducts()
  } catch (issue) {
    if (id === supplierId.value) error.value = apiErrorMessage(issue, t('pos.load_error'))
  } finally {
    if (id === supplierId.value) loading.value = false
  }
}
watch([storageKey, companyMismatch], initialize, { immediate: true })
onMounted(() => {
  window.addEventListener('storage', syncStorage)
  window.addEventListener('online', syncOnline)
  window.addEventListener('offline', syncOnline)
  document.addEventListener('keydown', onDeskKey, true)
  document.addEventListener('focusin', resetScanBuffers)
  document.addEventListener('fullscreenchange', syncFullscreen)
})
onUnmounted(() => {
  window.removeEventListener('storage', syncStorage)
  window.removeEventListener('online', syncOnline)
  window.removeEventListener('offline', syncOnline)
  document.removeEventListener('keydown', onDeskKey, true)
  document.removeEventListener('focusin', resetScanBuffers)
  document.removeEventListener('fullscreenchange', syncFullscreen)
})

async function add(product: PosProduct) {
  if (saleCardControlsLocked.value || !canSell.value) return false
  let lineId = ''
  const saved = await editDesk(current => {
    const existing = current.lines.find(line => line.sourceKey === product.key && line.unitCents === product.unitCents)
    if (existing) {
      lineId = existing.key
      return withQuantity(current, lineId, existing.quantity + 1)
    }
    if (current.lines.length >= maxLines) { error.value = t('pos.line_limit'); return null }
    lineId = crypto.randomUUID()
    return { ...current, lines: [...current.lines, { ...product, sourceKey: product.key, key: lineId, quantity: 1 }] }
  })
  if (saved) {
    selectedReceipt.value = null
    recentLine.value = { id: lineId, name: product.description, price: product.unitCents }
    await nextTick()
    const line = document.getElementById(`pos-line-${lineId}`)
    const list = line?.parentElement
    if (line && list && line.offsetTop + line.offsetHeight > list.scrollTop + list.clientHeight) {
      list.scrollTop = line.offsetTop + line.offsetHeight - list.clientHeight
    }
  }
  return saved
}

function withQuantity(current: PosDesk, key: string, quantity: number): PosDesk | null {
  const normalized = Math.round(quantity * 1000) / 1000
  if (!Number.isFinite(normalized) || normalized > 1_000_000) return null
  return { ...current, lines: normalized <= 0
    ? current.lines.filter(item => item.key !== key)
    : current.lines.map(item => item.key === key ? { ...item, quantity: normalized } : item) }
}

function changeQuantity(line: PosLine, value: number, relative = false) {
  if (cartLocked.value) return
  void editDesk(current => {
    const active = current.lines.find(item => item.key === line.key)
    return active ? withQuantity(current, active.key, relative ? active.quantity + value : value) : null
  })
}

function setQuantity(line: PosLine, event: Event) {
  const input = event.target as HTMLInputElement
  const value = input.value.trim().replace(',', '.')
  if (!/^\d+(?:\.\d{1,3})?$/.test(value) || Number(value) <= 0 || Number(value) > 1_000_000) {
    input.value = String(line.quantity)
    return
  }
  changeQuantity(line, Number(value))
}

function syncFullscreen() { fullscreenActive.value = Boolean(document.fullscreenElement) }

async function toggleFullscreen() {
  try {
    if (fullscreenActive.value) await document.exitFullscreen()
    else if (fullscreenAvailable) await document.documentElement.requestFullscreen()
  } catch {
    error.value = t('pos.fullscreen_unavailable')
  }
}

async function toggleManualDescription() {
  manualDescriptionOpen.value = !manualDescriptionOpen.value
  if (manualDescriptionOpen.value) {
    await nextTick()
    descriptionInput.value?.focus()
  }
}

function switchSalesView(view: 'amount' | 'catalog') {
  salesView.value = view
  try { localStorage.setItem(`${machineKey.value}.view`, view) }
  catch { /* The switch still applies for this visit. */ }
}

function resetScanBuffers() {
  scanBuffer.clear()
  keypadScanBuffer.clear()
  keypadScanStart = undefined
}
function onDeskKey(event: KeyboardEvent) {
  if (!canScan.value || manualDescriptionOpen.value || stationOpen.value || event.isComposing
      || event.repeat || event.ctrlKey || event.altKey || event.metaKey) {
    resetScanBuffers()
    return
  }
  const target = event.target instanceof Element ? event.target : null
  const editing = target?.closest('input, textarea, select, [contenteditable="true"]')
  if (event.key === 'F2' && !editing) {
    event.preventDefault()
    openCheckout()
    return
  }
  if (event.key === 'F4') {
    event.preventDefault()
    section.value = 'catalog'
    void nextTick(() => scanInput.value?.focus())
    return
  }
  if (target?.closest('.pos-amount :is([data-pos-keypad-input], [data-keypad-key])')) {
    if (keypadScanStart === undefined || event.timeStamp - keypadScanTimestamp > posScanMaxGap) keypadScanStart = manualPrice.value
    keypadScanTimestamp = event.timeStamp
    const code = keypadScanBuffer.accept(event.key, event.timeStamp)
    if (code) {
      event.preventDefault()
      event.stopPropagation()
      manualPrice.value = keypadScanStart
      queueScan(code)
    }
    if (event.key.length !== 1 || !/^[\p{L}\p{N}._:/-]$/u.test(event.key)) keypadScanStart = undefined
    return
  }
  if (editing) return
  const code = scanBuffer.accept(event.key, event.timeStamp)
  if (code) {
    event.preventDefault()
    queueScan(code)
  }
}

function submitScan() {
  const code = scanCode.value.trim()
  if (!code || !canScan.value) return
  scanCode.value = ''
  queueScan(code)
}

function queueScan(code: string) {
  if (!canScan.value || code.length > 120) return
  const id = supplierId.value
  const key = storageKey.value
  ++scanJobs.value
  scanQueue = scanQueue.then(async () => {
    if (key !== storageKey.value || !canScan.value) return
    const stockMatches = canUseStock.value ? await posApi.scan(id, code) : []
    if (key !== storageKey.value || !canScan.value) return
    const responses = stockMatches.length
      ? stockMatches.map(stockProduct)
      : supplier.value?.stock_enabled === true
        ? []
        : (await posApi.scanPriceList(id, code)).map(priceProduct)
    if (key !== storageKey.value || !canScan.value) return
    const candidates = [...new Map(responses.filter(product => product !== null).filter(product => product.unitCents > 0).map(product => [product.key, product])).values()]
    if (!candidates.length) {
      scanOutcome.value = { code, text: responses.length ? t('pos.unsupported_item') : t('pos.scan_unknown', { code }), tone: 'error' }
    } else if (candidates.length > 1 || (stockMatches.length > 1 && responses.some(product => product === null))) {
      scanAlternatives.value = [...scanAlternatives.value, { code, products: candidates }]
    } else if (await add(candidates[0]!)) {
      scanOutcome.value = { code, text: t('pos.scan_added', { item: candidates[0]!.description }), tone: 'success' }
    }
  }).catch(issue => {
    if (key === storageKey.value) scanOutcome.value = { code, text: apiErrorMessage(issue, t('pos.scan_failed', { code })), tone: 'error' }
  }).finally(() => { --scanJobs.value })
}

async function resolveScan(product?: PosProduct) {
  if (product && !await add(product)) return
  scanAlternatives.value = scanAlternatives.value.slice(1)
}

async function addManual() {
  if (!canAddAmount.value || manualCents.value === null || manualVat.value === undefined) return
  if (await add({ key: crypto.randomUUID(), code: '', description: manualName.value.trim() || t('pos.quick_item'),
    unit: 'ks', unitCents: manualCents.value, vatRate: manualVat.value })) {
    manualName.value = ''
    manualPrice.value = ''
    manualDescriptionOpen.value = false
  }
}

function park() {
  if (cartLocked.value) return
  void editDesk(current => current.lines.length && current.parked.length < 12
    ? { ...current, lines: [], parked: [...current.parked, { id: crypto.randomUUID(), lines: current.lines }] }
    : null)
}
function restore(id: string) {
  if (cartLocked.value) return
  void editDesk(current => {
    const parked = current.parked.find(cart => cart.id === id)
    return parked && !current.lines.length
      ? { ...current, lines: parked.lines, parked: current.parked.filter(cart => cart.id !== id) } : null
  })
}
async function selectDevice(event: Event) {
  const selected = activeDevices.value.find(entry => entry.id === posDeviceId((event.target as HTMLSelectElement).value))
  if (!selected || cartLocked.value || checkout.value || scanJobs.value) return
  if (!selected.delegation || selected.delegation === 'none') {
    readyDeviceId.value = selected.id
    try { localStorage.setItem(machineKey.value, String(selected.id)) }
    catch { /* The URL still holds the selected device. */ }
  }
  if (route.query.device_id !== undefined || (selected.delegation && selected.delegation !== 'none')) {
    await router.replace({ query: { ...route.query, supplier_id: String(supplierId.value), device_id: String(selected.id) } })
  } else {
    await editDesk(current => ({ ...current, deviceId: selected.id }))
  }
}
function selectRegister(event: Event) {
  const registerId = Number((event.target as HTMLSelectElement).value) || undefined
  const registerDeviceId = device.value?.id
  void editDesk(current => ({ ...current, registerId, registerDeviceId }))
}

function channelAllowed(method: PosChannel) {
  if (!capabilities.value?.mobile_receipt_channels?.includes(method)) return false
  if (method === 'cash') return !!registerId.value && !linkedRegisterUnavailable.value
  return method !== 'qr_in_person' || canUseEet.value
}

function openCheckout(method?: PosChannel) {
  if (!canPay.value) return
  const candidate = method ?? paymentMethods.find(entry => channelAllowed(entry.id))?.id
  if (!candidate || !channelAllowed(candidate) || amountDue(subtotal.value, candidate, supplier.value?.default_rounding_mode) > receiptLimitCents) return
  channel.value = candidate
  section.value = 'cart'
  cashPad.value = false
  received.value = ''
  staffCashTip.value = ''
  checkout.value = true
}

function showResult(receipt: PosReceipt, key: string, remoteDesk: PosDesk) {
  if (receipt.payment.intent?.status === 'cancelled') {
    updateDesk({ ...remoteDesk, pending: null }, key)
    if (key === storageKey.value) message.value = t('pos.qr_cancelled')
    return
  }
  const money = receipt.payment.intent?.status ?? receipt.states.money
  const stillPending = !!receipt.document_issue || !receipt.invoice || !['settled', 'operator_confirmed'].includes(money)
  const next = stillPending
    ? { ...remoteDesk, pending: { ...remoteDesk.pending!, receipt, qrOperation: undefined } }
    : { ...remoteDesk, pending: null, lines: [], recent: [receipt, ...remoteDesk.recent.filter(item => item.receipt_id !== receipt.receipt_id)].slice(0, 20) }
  const saved = updateDesk(next, key)
  if (key !== storageKey.value) return
  checkout.value = false
  if (saved && !stillPending) {
    section.value = 'catalog'
    selectedReceipt.value = receipt
  }
}

async function runSale(action: (id: number, key: string) => Promise<void>) {
  if (busy.value || connectionBlocked.value) return
  const id = supplierId.value
  const key = storageKey.value
  busy.value = true
  error.value = ''
  message.value = ''
  try {
    if (!navigator.locks) { error.value = t('pos.lock_unavailable'); return }
    await navigator.locks.request(key, { ifAvailable: true }, async lock => {
      if (!lock) { error.value = t('pos.other_tab'); return }
      if (key !== storageKey.value) return
      await action(id, key)
    })
  } catch (issue) {
    if (key === storageKey.value) error.value = apiErrorMessage(issue, t('pos.payment_error'))
  } finally {
    busy.value = false
  }
}

function submit() {
  if (pending.value || checkoutBlocked.value || !validPayment.value) return
  if (device.value && !posDeviceAvailable(device.value)) {
    checkout.value = false
    void initialize()
    return
  }
  const observed = desk.value
  const body = saleRequest(observed.lines, { channel: channel.value, amount: payable.value, received: cashReceived.value,
    deviceId: device.value?.id, registerId: registerId.value, receivedAt: new Date().toISOString() })
  if (channel.value === 'cash' && staffCashTipCents.value) {
    body.staff_cash_tip = (staffCashTipCents.value / 100).toFixed(2)
  }
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (current.pending || JSON.stringify(current) !== JSON.stringify(observed)) {
      desk.value = current
      error.value = t('pos.other_tab')
      return
    }
    const next = { ...current, pending: { key: crypto.randomUUID(), body } }
    if (!updateDesk(next, key)) return
    showResult(await posApi.receipt(id, body, next.pending.key), key, next)
  })
}

function retry() {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (!current.pending) return
    showResult(await posApi.receipt(id, current.pending.body, current.pending.key), key, current)
  })
}

function resolveDocument() {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (!current.pending?.receipt?.document_issue) return
    const next = { ...current, pending: {
      key: crypto.randomUUID(),
      body: { ...current.pending.body, resume_receipt_id: current.pending.receipt.receipt_id },
    } }
    if (updateDesk(next, key)) showResult(await posApi.receipt(id, next.pending.body, next.pending.key), key, next)
  })
}

function resolveQr(operation: 'confirm' | 'cancel') {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    const saved = current.pending
    const receipt = saved?.receipt
    const intent = receipt?.payment.intent
    if (!saved || !receipt || !intent || (saved.qrOperation && saved.qrOperation !== operation)) return
    const next = { ...current, pending: { ...saved, qrOperation: operation } }
    if (!updateDesk(next, key)) return
    if (operation === 'confirm') {
      await posApi.confirmQr(id, intent.public_id, saved.key + '-confirm')
      showResult(await posApi.receipt(id, saved.body, saved.key), key, next)
    } else {
      await posApi.cancelQr(id, receipt.receipt_id, saved.key + '-cancel')
      updateDesk({ ...current, pending: null }, key)
      message.value = t('pos.qr_cancelled')
    }
  })
}

async function lockCheckout() {
  if (busy.value || refundBusy.value) return
  busy.value = true
  try { await security.lock() }
  catch { error.value = t('pos.lock_failed') }
  finally { busy.value = false }
}

async function switchOperator() {
  if (busy.value || refundBusy.value || pending.value) return
  busy.value = true
  try {
    const returnTo = route.fullPath
    await auth.logout()
    security.clear()
    await router.replace({ name: 'login', query: { return_to: returnTo } })
  } catch {
    security.markLocked()
    security.error = 'logout_failed'
  } finally { busy.value = false }
}

</script>

<template>
  <div class="pos-shell flex flex-col bg-neutral-100 text-neutral-800">
    <header class="pos-header shrink-0 border-b border-neutral-200 bg-surface">
      <div class="mx-auto flex max-w-[100rem] items-center justify-between gap-2 px-2.5 py-1.5 sm:px-5">
        <div class="flex min-w-0 items-center gap-2.5">
          <RouterLink to="/invoices" :title="t('pos.back')" :aria-label="t('pos.back')" class="grid min-h-11 shrink-0 place-items-center">
            <AppBrand text-class="hidden" />
          </RouterLink>
          <div class="min-w-0">
            <h1 class="truncate text-sm font-bold sm:text-base">{{ t('pos.title') }}</h1>
            <p class="pos-station-label truncate text-xs text-neutral-600" :title="stationLabel">{{ stationLabel }}</p>
            <p v-if="scanOutcome" class="pos-header-outcome truncate text-xs" :title="scanOutcome.text"
              :class="scanOutcome.tone === 'error' ? 'text-danger-700' : 'text-success-700'"
              :role="scanOutcome.tone === 'error' ? 'alert' : 'status'">{{ scanOutcome.text }}</p>
          </div>
        </div>
        <div v-if="!companyMismatch" class="flex shrink-0 items-center gap-1.5 sm:gap-2">
          <button type="button" class="pos-header-action" :aria-pressed="history" :disabled="refundBusy" @click="history = !history">
            <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clock" /></svg>
            <span class="max-[370px]:sr-only">{{ t('pos.history_short') }}</span>
          </button>
          <button v-if="fullscreenAvailable" type="button" class="pos-header-action pos-fullscreen"
            :aria-label="t(fullscreenActive ? 'pos.exit_fullscreen' : 'pos.fullscreen')" :title="t(fullscreenActive ? 'pos.exit_fullscreen' : 'pos.fullscreen')"
            @click="toggleFullscreen">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="fullscreenActive ? 'M9 3v6H3m12-6v6h6M3 15h6v6m12-6h-6v6' : 'M3 9V3h6m6 0h6v6M3 15v6h6m6 0h6v-6'" />
            </svg>
          </button>
          <button type="button" class="pos-header-action" :aria-label="t('pos.station_settings')" :title="t('pos.station_settings')" @click="stationOpen = true">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.settings" /></svg>
          </button>
        </div>
      </div>
    </header>

    <main v-if="companyMismatch" class="mx-auto w-full max-w-xl space-y-3 px-4 py-8">
      <p role="status">{{ t(switchTarget ? 'pos.device_other_company' : 'pos.device_company_unavailable') }}</p>
      <button v-if="switchTarget" type="button" :class="[btnFilled('primary'), 'min-h-11']" :disabled="switching"
        @click="switchTo(switchTarget.id, route.fullPath)">{{ t('pos.device_switch_company', { name: switchTarget.company_name }) }}</button>
      <RouterLink v-else to="/pos" :class="[btnOutline('neutral'), 'min-h-11']">{{ t('pos.current_company_checkout') }}</RouterLink>
    </main>
    <main v-else class="pos-main mx-auto flex flex-1 flex-col overflow-hidden">
      <div v-if="error" role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">
        {{ error }}
        <button v-if="!capabilities" type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="initialize">{{ t('pos.retry') }}</button>
      </div>
      <p v-if="message" role="status" class="rounded-lg border border-success-200 bg-success-50 p-3 text-success-800">{{ message }}</p>
      <p v-if="!canSell || (capabilities?.enabled && !canUseEet)" role="status" class="rounded-lg bg-warning-50 p-3 text-warning-800">{{ t('pos.permission') }}</p>

      <div v-if="!online || (!history && stationNotReady)" class="flex shrink-0 flex-wrap items-center justify-between gap-1 rounded-lg bg-warning-50 px-2 py-1 text-xs text-warning-800" role="status">
        <span>{{ !online ? t('pos.offline') : deviceIssue || (linkedRegisterUnavailable ? t('pos.register_unavailable') : t('pos.register_choose')) }}</span>
        <button v-if="online" type="button" class="pos-header-action" @click="stationOpen = true">{{ t('pos.station_settings') }}</button>
      </div>
      <Modal v-if="stationOpen" :title="t('pos.station_settings')" width-class="max-w-lg" @close="stationOpen = false">
        <div class="space-y-4">
          <div v-if="capabilities && (needsDevice || activeDevices.length)" class="space-y-2">
            <label for="pos-eet-device" class="text-sm font-semibold">{{ t('pos.device') }}</label>
            <select id="pos-eet-device" :value="device?.id ?? ''" :disabled="!activeDevices.length || cartLocked || checkout || scanJobs > 0"
              :class="[formInput, 'min-h-11']" @change="selectDevice">
              <option value="" disabled>{{ t('pos.device_choose') }}</option>
              <option v-for="entry in activeDevices" :key="entry.id" :value="entry.id">{{ deviceLabel(entry) }}</option>
            </select>
            <p v-if="device" class="break-words text-sm text-neutral-600" data-test="pos-eet-device-detail">{{ deviceUnitLabel(device) }}</p>
            <p v-if="deviceIssue" role="status" class="text-sm text-warning-800">{{ deviceIssue }}</p>
          </div>
          <div v-if="linkedRegister !== undefined" class="space-y-1">
            <p class="text-sm font-semibold">{{ t('pos.cash_register') }}</p>
            <p class="break-words text-sm">{{ registerName }}</p>
            <p v-if="linkedRegisterUnavailable" role="status" class="text-sm text-warning-800">{{ t('pos.register_unavailable') }}</p>
          </div>
          <label v-else-if="registers.length" class="grid gap-1 text-sm font-semibold">{{ t('pos.cash_register') }}
            <select :value="registerId ?? ''" :disabled="cartLocked || checkout || scanJobs > 0" :class="[formInput, 'min-h-11']" @change="selectRegister">
              <option value="" disabled>{{ t('pos.register_choose') }}</option>
              <option v-for="register in registers" :key="register.id" :value="register.id">{{ register.name }}</option>
            </select>
          </label>
          <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
            <a v-if="canOpenEetSettings" :href="eetSettingsHref" target="_blank" rel="noopener" :class="[btnOutline('neutral'), 'min-h-11']">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
              {{ t('pos.device_settings') }}
            </a>
            <button v-if="fullscreenAvailable" type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="toggleFullscreen">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 9V3h6m6 0h6v6M3 15v6h6m6 0h6v-6" /></svg>
              {{ t(fullscreenActive ? 'pos.exit_fullscreen' : 'pos.fullscreen') }}
            </button>
            <button v-if="canLock" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || refundBusy" @click="lockCheckout">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.lock" /></svg>
              {{ t('pos.lock') }}
            </button>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || refundBusy || !!pending || scanJobs > 0"
              :title="pending ? t('pos.pending_switch') : undefined" @click="switchOperator">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.user" /></svg>
              {{ t('pos.switch_operator') }}
            </button>
          </div>
        </div>
      </Modal>
      <Modal v-if="manualDescriptionOpen" :title="t('pos.add_name')" width-class="max-w-lg" @close="manualDescriptionOpen = false">
        <form class="space-y-3" @submit.prevent="manualDescriptionOpen = false">
          <input ref="descriptionInput" v-model="manualName" maxlength="500" :class="[formInput, 'min-h-11 text-base']"
            :aria-label="t('pos.item_name')" :placeholder="t('pos.item_name')" />
          <div class="flex justify-end">
            <button type="submit" :class="[btnFilled('primary'), 'min-h-11']">{{ t('common.confirm') }}</button>
          </div>
        </form>
      </Modal>
      <PosReceiptHistory v-if="history" class="min-h-0 flex-1 overflow-y-auto" :key="storageKey" :supplier-id="supplierId" :storage-key="storageKey"
        :device-id="device?.id" :cash-register-id="registerId" :fixed-register="linkedRegister !== undefined"
        :can-return="canReturn" :can-return-cash="!linkedRegisterUnavailable && auth.canWrite('cash.document.write')"
        :registers="registers" :recent="desk.recent" :online="online"
        :blocked="cartLocked || checkout"
        @busy="refundBusy = $event" @close="history = false"
        @open-local="selectedReceipt = $event; history = false" />

      <section v-if="selectedReceipt && !history" class="overflow-y-auto rounded-xl border border-success-200 bg-surface p-4" aria-live="polite">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="font-semibold">{{ t('pos.receipt_saved', { number: selectedReceipt.invoice?.number ?? selectedReceipt.receipt_id }) }}</h2>
            <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-neutral-600">
              <span>{{ t(selectedReceipt.states.money === 'settled' ? 'pos.paid' : 'pos.payment_confirmed') }}</span>
              <EetRecordBadge :status="receiptEetRecord" :empty-key="receiptEetDecision" />
            </div>
            <p v-if="Number(selectedReceipt.payment.change_amount) > 0" class="text-sm font-semibold">{{ t('pos.change', { amount: currency(Number(selectedReceipt.payment.change_amount) * 100) }) }}</p>
            <p v-if="selectedReceipt.payment.staff_cash_tip" class="mt-1 text-sm text-neutral-600">
              {{ t('pos.staff_cash_tip.recorded', { amount: currency(Number(selectedReceipt.payment.staff_cash_tip) * 100) }) }}
            </p>
            <p v-for="warning in selectedReceipt.warnings" :key="warning.message" class="text-sm text-warning-800">{{ warning.message }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <a v-if="selectedReceipt.invoice" :href="`/api/invoices/${selectedReceipt.invoice.id}/pdf?supplier_id=${supplierId}`" target="_blank" rel="noopener" :class="[btnOutline('neutral'), 'min-h-11']">{{ t('pos.pdf') }}</a>
            <a v-if="selectedReceipt.public_receipt_url" :href="selectedReceipt.public_receipt_url" target="_blank" rel="noopener" :class="[btnOutline('neutral'), 'min-h-11']">{{ t('pos.public_receipt') }}</a>
            <button type="button" :class="[btnFilled('primary'), 'min-h-11']" @click="selectedReceipt = null">{{ t('pos.new_sale') }}</button>
          </div>
        </div>
      </section>

      <div v-show="!history && !selectedReceipt" class="pos-stage min-h-0 min-w-0 flex-1" :class="{ 'pos-stage-payment': checkout || pending }">
        <section :class="['pos-entry pos-panel', { 'is-mobile-hidden': section === 'cart' || pending }]" :aria-label="t('pos.entry')">
          <form class="pos-scan flex min-w-0 items-center gap-2" @submit.prevent="submitScan">
            <svg class="size-6 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.barcode" /></svg>
            <input ref="scanInput" v-model="scanCode" :disabled="!canScan" :aria-label="t('pos.scan')"
              :placeholder="t('pos.scan_placeholder')" maxlength="120" type="text" autocomplete="off" autocapitalize="off" spellcheck="false"
              enterkeyhint="go" class="pos-scan-input min-w-0 flex-1" />
            <button type="submit" class="pos-scan-submit" :disabled="!canScan || !scanCode.trim()" :aria-label="t('pos.scan_submit')">
              <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
            </button>
          </form>
          <p v-if="scanOutcome" class="pos-scan-outcome min-w-0 truncate px-1 text-xs"
            :class="scanOutcome.tone === 'error' ? 'text-danger-700' : 'text-success-700'"
            :title="scanOutcome.text" :role="scanOutcome.tone === 'error' ? 'alert' : 'status'">{{ scanOutcome.text }}</p>
          <div v-if="scanAlternatives[0]" class="rounded-lg border border-warning-200 bg-warning-50 p-2 text-sm" role="region" :aria-label="t('pos.scan_multiple', { code: scanAlternatives[0].code })">
            <p class="mb-1 font-semibold">{{ t('pos.scan_multiple', { code: scanAlternatives[0].code }) }}</p>
            <div class="flex max-h-28 flex-wrap gap-1 overflow-y-auto">
              <button v-for="product in scanAlternatives[0].products" :key="product.key" type="button" :class="[btnOutline('primary'), 'min-h-11 whitespace-normal']"
                @click="resolveScan(product)">{{ product.description }} · {{ currency(product.unitCents) }}</button>
              <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="resolveScan()">{{ t('common.cancel') }}</button>
            </div>
          </div>
          <div class="pos-modes grid shrink-0 grid-cols-2 gap-1" role="group" :aria-label="t('pos.entry')">
            <button type="button" class="pos-mode" :aria-pressed="salesView === 'amount'" @click="switchSalesView('amount')">
              <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.keyboard" /></svg>
              {{ t('pos.mode_amount') }}
            </button>
            <button type="button" class="pos-mode" :aria-pressed="salesView === 'catalog'" @click="switchSalesView('catalog')">
              <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.box" /></svg>
              {{ t('pos.mode_catalog') }}
            </button>
          </div>
          <div v-show="salesView === 'amount'" class="pos-amount min-h-0 min-w-0 flex-1">
            <PosKeypad v-model="manualPrice" class="pos-sale-pad" compact :disabled="saleCardControlsLocked || loading || !canSell" @submit="addManual" />
            <div class="pos-amount-actions flex min-w-0 items-center gap-1.5">
              <label v-if="supplier?.is_vat_payer" class="flex shrink-0 items-center gap-1 text-xs font-semibold">
                <span>{{ t('pos.vat') }}</span>
                <select v-model.number="manualVat" :class="[formInput, 'pos-vat min-h-11 text-sm']" :disabled="saleCardControlsLocked || !vatChoices.length">
                  <option :value="undefined" disabled>{{ t('pos.choose_vat') }}</option>
                  <option v-for="rate in vatChoices" :key="rate" :value="rate">{{ rate }} %</option>
                </select>
              </label>
              <button type="button" class="pos-header-action shrink-0" :disabled="saleCardControlsLocked" :title="manualName || t('pos.add_name')"
                :aria-label="t('pos.add_name')" :aria-pressed="Boolean(manualName)" @click="toggleManualDescription">
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
              </button>
              <button type="button" class="pos-add min-w-0 flex-1" :aria-label="t('pos.add_to_cart')" :disabled="!canAddAmount" @click="addManual">
                <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
                <span class="max-[380px]:hidden">{{ t('pos.add_to_cart') }}</span>
                <span class="min-[381px]:hidden">{{ t('pos.add_short') }}</span>
              </button>
            </div>
          </div>
          <div v-show="salesView === 'catalog'" class="flex min-h-0 min-w-0 flex-1 flex-col gap-2">
            <input v-model="search" type="search" :aria-label="t('pos.catalog_search')" :placeholder="t('pos.catalog_search')"
              autocomplete="off" :class="[formInput, 'min-h-11 shrink-0 text-base']" />
            <p v-if="catalogError" role="alert" class="text-sm text-danger-700">{{ catalogError }}</p>
            <p v-else-if="loading || searchLoading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
            <p v-else-if="!products.length" class="p-3 text-sm text-neutral-600">{{ t('pos.no_products') }}</p>
            <div v-else class="pos-products grid min-h-0 auto-rows-max grid-cols-2 gap-2 overflow-y-auto xl:grid-cols-3">
              <button v-for="product in products" :key="product.key" type="button" :disabled="saleCardControlsLocked || !canSell"
                class="pos-product flex min-w-0 flex-col items-start justify-between gap-2 text-left" @click="add(product)">
                <span class="w-full break-words text-sm font-semibold leading-snug">{{ product.description }}</span>
                <span class="flex w-full flex-wrap items-baseline justify-between gap-x-2 gap-y-1">
                  <strong class="tabular-nums text-primary-700">{{ currency(product.unitCents) }}</strong>
                  <span v-if="product.code" class="max-w-full truncate text-xs text-neutral-500" :title="product.code">{{ product.code }}</span>
                </span>
              </button>
            </div>
          </div>
        </section>

        <section :class="['pos-cart pos-panel min-h-0 min-w-0', { 'is-mobile-hidden': section === 'catalog' && !pending }]" :aria-label="t('pos.cart')">
          <div class="flex shrink-0 flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 items-center gap-2">
              <h2 class="truncate text-lg font-bold">{{ t(checkout ? 'pos.payment_title' : 'pos.cart') }}</h2>
              <span v-if="desk.lines.length && !checkout" class="rounded-full bg-primary-50 px-2 py-0.5 text-xs font-bold text-primary-700">{{ desk.lines.length }}</span>
            </div>
            <button v-if="!pending && !checkout" type="button" :class="[btnOutline('neutral'), 'min-h-11 min-[760px]:hidden']" @click="section = 'catalog'">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>{{ t('pos.back_to_entry') }}
            </button>
            <button v-if="checkout" type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="checkout = false">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>{{ t('pos.back_to_cart') }}
            </button>
          </div>
          <div v-if="pending" class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3" aria-live="polite">
            <template v-if="qr?.status === 'initiated'">
              <h3 class="font-semibold">{{ t('pos.qr_pending') }}</h3>
              <img v-if="qr.qr?.image_data_uri" :src="qr.qr.image_data_uri" :alt="t('pos.qr')" class="mx-auto w-52 max-w-full rounded-lg bg-white p-2" />
              <p class="text-sm text-neutral-600">{{ t('pos.qr_confirm_hint') }}</p>
              <div class="flex flex-wrap gap-2">
                <button type="button" :disabled="busy || !online || pending.qrOperation === 'cancel'" :class="[btnFilled('primary'), 'min-h-12']" @click="resolveQr('confirm')">{{ t('pos.confirm_qr') }}</button>
                <button type="button" :disabled="busy || !online || !capabilities?.mobile_receipt_cancel || pending.qrOperation === 'confirm'" :class="[btnOutline('danger'), 'min-h-12']" @click="resolveQr('cancel')">{{ t('pos.cancel_qr') }}</button>
                <button type="button" :disabled="busy || !online || !!pending.qrOperation" :class="[btnOutline('neutral'), 'min-h-12']" @click="retry">{{ t('pos.refresh') }}</button>
              </div>
            </template>
            <template v-else-if="pending.receipt?.document_issue">
              <h3 class="font-semibold text-warning-800">{{ t('pos.document_pending') }}</h3>
              <p class="text-sm">{{ pending.receipt.document_issue.message }}</p>
              <button type="button" :disabled="busy || !online" :class="[btnOutline('primary'), 'min-h-12']" @click="resolveDocument">{{ t('pos.finish_document') }}</button>
            </template>
            <template v-else>
              <h3 class="font-semibold">{{ t('pos.pending') }}</h3>
              <p class="text-sm text-neutral-600">{{ t('pos.pending_hint') }}</p>
              <button type="button" :disabled="busy || !online" :class="[btnOutline('primary'), 'min-h-12']" @click="retry">{{ t('pos.retry') }}</button>
            </template>
          </div>
          <template v-else-if="!checkout">
            <p v-if="!desk.lines.length" class="grid min-h-0 flex-1 content-center justify-items-center gap-2 p-2 text-center text-sm text-neutral-600">
              <svg class="size-9 text-primary-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path :d="ICONS.inbox" /></svg>
              {{ t('pos.empty_cart') }}
            </p>
            <ul v-else class="relative min-h-0 flex-1 divide-y divide-neutral-200 overflow-y-auto" :aria-label="t('pos.cart_lines')">
              <li v-for="line in desk.lines" :id="`pos-line-${line.key}`" :key="line.key"
                class="min-w-0 rounded px-1.5 py-2" :class="{ 'bg-primary-50': recentLine?.id === line.key }">
                <div class="flex items-start justify-between gap-2">
                  <span class="min-w-0 break-words text-sm font-semibold">{{ line.description }}</span>
                  <strong class="shrink-0 text-sm tabular-nums">{{ currency(lineCents(line)) }}</strong>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                  <button type="button" class="pos-step" :aria-label="t('pos.decrease', { item: line.description })" @click="changeQuantity(line, -1, true)">−</button>
                  <input :value="line.quantity" inputmode="decimal" class="pos-control w-16 text-center" :aria-label="t('pos.quantity', { item: line.description })"
                    @change="setQuantity(line, $event)" />
                  <button type="button" class="pos-step" :aria-label="t('pos.increase', { item: line.description })" @click="changeQuantity(line, 1, true)">+</button>
                  <span class="text-xs tabular-nums text-neutral-600">{{ currency(line.unitCents) }} / {{ line.unit }}</span>
                  <button type="button" class="pos-step ms-auto text-danger-700" :aria-label="t('pos.remove', { item: line.description })" @click="changeQuantity(line, 0)">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                  </button>
                </div>
              </li>
            </ul>
            <div v-if="desk.lines.length || desk.parked.length" class="flex max-h-24 shrink-0 flex-wrap gap-1 overflow-y-auto">
              <button v-if="desk.lines.length" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="desk.parked.length >= 12" @click="park">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.pause" /></svg>
                {{ t('pos.park') }}
              </button>
              <button v-for="(parked, i) in desk.parked" :key="parked.id" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
                :disabled="desk.lines.length > 0" @click="restore(parked.id)">
                {{ t('pos.parked', { number: i + 1, total: currency(parked.lines.reduce((sum, line) => sum + lineCents(line), 0)) }) }}
              </button>
            </div>
          </template>
          <div v-else class="pos-payment min-h-0 flex-1 overflow-y-auto">
            <div v-if="channel === 'cash' && cashPad" class="pos-cash-pad grid gap-2">
              <div class="flex items-center justify-between gap-2">
                <span class="text-sm font-bold text-success-800">{{ t('pos.change', { amount: currency(change) }) }}</span>
                <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="cashPad = false">{{ t('common.confirm') }}</button>
              </div>
              <PosKeypad v-model="received" class="pos-tender-pad" compact :disabled="busy" @submit="cashPad = false" />
            </div>
            <template v-else>
              <div class="grid grid-cols-2 gap-1.5" role="group" :aria-label="t('pos.payment_title')">
                <button v-for="method in paymentMethods" :key="method.id" type="button"
                  class="pos-method min-w-0" :data-method="method.id" :aria-pressed="channel === method.id"
                  :disabled="!channelAllowed(method.id)" @click="channel = method.id">
                  <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="method.icon" /></svg>
                  {{ t('pos.channel.' + method.id) }}
                </button>
              </div>
              <template v-if="channel === 'cash'">
                <div class="grid grid-cols-2 items-end gap-2">
                  <label class="grid min-w-0 gap-1 text-xs font-semibold">{{ t('pos.received') }}
                    <input v-model="received" :class="[formInput, 'min-h-11 text-base tabular-nums']" inputmode="decimal" :placeholder="(payable / 100).toFixed(2)" />
                  </label>
                  <p class="min-w-0 rounded-lg bg-success-50 px-2 py-2 text-sm font-bold tabular-nums text-success-800">{{ t('pos.change', { amount: currency(change) }) }}</p>
                </div>
                <div class="flex flex-wrap gap-1.5">
                  <button type="button" class="pos-cash-chip" @click="received = ''">{{ t('pos.exact_cash') }}</button>
                  <button v-for="amount in cashSuggestions" :key="amount" type="button" class="pos-cash-chip"
                    @click="received = String(amount / 100)">{{ currency(amount) }}</button>
                  <button type="button" class="pos-cash-chip" :aria-label="t('pos.cash_keypad')" :aria-pressed="cashPad" @click="cashPad = !cashPad">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.keyboard" /></svg>
                  </button>
                </div>
                <PosStaffCashTip v-model="staffCashTip" :disabled="busy" />
              </template>
              <p v-else-if="channel === 'card_terminal'" class="rounded-lg bg-accent-50 p-3 text-sm text-[var(--pos-accent-text)]">{{ t('pos.card_hint') }}</p>
              <p v-else-if="channel === 'stored_value'" class="rounded-lg bg-neutral-50 p-3 text-sm text-neutral-700">{{ t('pos.voucher_hint') }}</p>
            </template>
          </div>
          <p v-if="!pending && overLimit" role="status" class="shrink-0 rounded-lg bg-warning-50 p-2 text-xs text-warning-800">{{ t('pos.over_limit') }}</p>
          <div v-if="!pending" class="pos-total shrink-0">
            <div class="flex min-w-0 items-center justify-between gap-2">
              <span class="text-xs font-semibold">{{ t('pos.total') }}</span>
              <strong class="truncate text-2xl font-bold tabular-nums sm:text-3xl">{{ currency(checkout ? payable : subtotal) }}</strong>
            </div>
            <button v-if="checkout" type="button" class="pos-confirm mt-2 w-full" :disabled="busy || checkoutBlocked || !validPayment" @click="submit">
              <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="channel === 'qr_in_person' ? ICONS.qr : ICONS.check" /></svg>
              {{ channel === 'qr_in_person' ? t('pos.generate_qr') : t('pos.confirm_sale') }}
            </button>
            <div v-else class="mt-2 grid grid-cols-2 gap-1.5">
              <button v-for="method in paymentMethods.filter(item => item.id === 'cash' || item.id === 'card_terminal')" :key="method.id"
                type="button" class="pos-method" :data-method="method.id" :disabled="!canPay || !channelAllowed(method.id)" @click="openCheckout(method.id)">
                <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="method.icon" /></svg>
                {{ t('pos.channel.' + method.id) }}
              </button>
              <button type="button" class="pos-other-payment col-span-2" :disabled="!canPay || !paymentMethods.some(method => channelAllowed(method.id))" @click="openCheckout()">
                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.qr" /></svg>
                {{ t('pos.payment_options') }}
              </button>
            </div>
          </div>
        </section>
      </div>
      <div v-if="!history && !selectedReceipt && section === 'catalog' && !pending" class="pos-dock grid shrink-0 grid-cols-[1fr_auto] items-stretch gap-2 min-[760px]:hidden">
        <button type="button" class="pos-dock-cart min-w-0" @click="section = 'cart'">
          <span class="truncate">{{ t('pos.cart') }} · {{ desk.lines.length }}</span>
          <strong class="truncate text-lg tabular-nums">{{ currency(subtotal) }}</strong>
        </button>
        <button type="button" class="pos-confirm" :disabled="!canPay || !paymentMethods.some(method => channelAllowed(method.id))" @click="openCheckout()">
          <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
          {{ t('pos.pay') }}
        </button>
      </div>
    </main>
  </div>
</template>

<style scoped>
:global(html:has(.pos-shell)) { scrollbar-gutter: auto; overflow: hidden; }
:global(#app:has(.pos-shell)) { min-height: 100dvh; }
.pos-shell {
  --pos-gap: clamp(.375rem, 1.15dvh, .85rem);
  --pos-key-height: clamp(2.75rem, 9.1dvh, 6rem);
  --pos-accent-text: color-mix(in srgb, var(--color-neutral-900) 68%, var(--color-accent-500));
  height: 100dvh;
  min-width: 0;
  overflow: hidden;
  padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
}

.pos-main {
  width: 100%;
  max-width: 100rem;
  min-height: 0;
  gap: var(--pos-gap);
  padding: var(--pos-gap) clamp(.375rem, 1.2vw, 1.1rem);
}

.pos-stage {
  display: grid;
  gap: var(--pos-gap);
}

.pos-panel {
  display: flex;
  min-width: 0;
  min-height: 0;
  flex-direction: column;
  gap: var(--pos-gap);
  overflow: hidden;
  border: 1px solid var(--color-neutral-200);
  border-radius: .9rem;
  background: var(--color-surface);
  padding: clamp(.5rem, 1.4dvh, 1.125rem);
}

.pos-entry { border-top: 3px solid var(--color-primary-500); }
.pos-cart { border-top: 3px solid var(--color-success-500); }

.pos-amount {
  display: grid;
  align-content: start;
  gap: var(--pos-gap);
  overflow-y: auto;
  overscroll-behavior: contain;
}

.pos-vat { width: 5.25rem; }
.pos-payment { display: grid; align-content: start; gap: var(--pos-gap); }
.pos-cash-pad { --pos-key-height: 2.75rem; }
.pos-cash-pad :deep([data-pos-keypad-display]) { padding-block: .2rem; }

.pos-controls,
.pos-products { overscroll-behavior: contain; }

.pos-header-action, .pos-mode, .pos-method, .pos-other-payment, .pos-cash-chip, .pos-add, .pos-confirm, .pos-dock-cart {
  display: inline-flex;
  min-height: 2.75rem;
  align-items: center;
  justify-content: center;
  gap: .45rem;
  border: 1px solid var(--color-neutral-300);
  border-radius: .55rem;
  padding-inline: .65rem;
  font-size: .875rem;
  font-weight: 650;
  touch-action: manipulation;
  cursor: pointer;
}

.pos-header-action { min-width: 2.75rem; background: var(--color-surface); color: var(--color-neutral-700); }
.pos-header-action[aria-pressed="true"], .pos-header-action:hover { background: var(--color-primary-50); color: var(--color-primary-700); }
.pos-scan {
  min-height: 2.8rem;
  padding-inline: .6rem .25rem;
  border: 1px solid var(--color-accent-100);
  border-radius: .6rem;
  background: var(--color-accent-50);
  color: var(--pos-accent-text);
}
.pos-scan:focus-within { outline: 2px solid var(--color-accent-500); outline-offset: 1px; }
.pos-scan-input { min-height: 2.6rem; outline: none; background: transparent; color: var(--color-neutral-900); font-size: 1rem; }
.pos-scan-input::placeholder { color: var(--color-neutral-600); opacity: 1; }
.pos-scan-submit {
  display: inline-grid;
  min-height: 2.75rem;
  min-width: 2.75rem;
  place-items: center;
  border-radius: .45rem;
  color: var(--pos-accent-text);
}
.pos-scan-submit:hover:not(:disabled) { background: var(--color-accent-100); }
.pos-scan-outcome { line-height: 1rem; }
.pos-header-outcome { display: none; }
.pos-modes { border-radius: .65rem; background: var(--color-neutral-100); padding: .18rem; }
.pos-mode { border-color: transparent; color: var(--color-neutral-700); }
.pos-mode[aria-pressed="true"] { border-color: var(--color-primary-200); background: var(--color-primary-50); color: var(--color-primary-800); }
.pos-product {
  min-height: 5.35rem;
  border: 1px solid var(--color-neutral-200);
  border-radius: .65rem;
  padding: .7rem;
  background: var(--color-neutral-50);
}
.pos-product:hover:not(:disabled), .pos-product:active:not(:disabled) { border-color: var(--color-primary-400); background: var(--color-primary-50); }
.pos-control {
  min-height: 2.75rem;
  border: 1px solid var(--color-neutral-300);
  border-radius: .45rem;
  background-color: var(--color-surface);
  font-size: 1rem;
}
.pos-step {
  display: inline-grid;
  min-width: 2.75rem;
  min-height: 2.75rem;
  place-items: center;
  border: 1px solid var(--color-neutral-300);
  border-radius: .45rem;
  background: var(--color-surface);
  font-size: 1.15rem;
}
.pos-step:hover { background: var(--color-neutral-100); }
.pos-total {
  border-radius: .75rem;
  padding: clamp(.55rem, 1.6dvh, .95rem);
  border: 1px solid var(--color-primary-200);
  background: var(--color-primary-50);
  color: var(--color-primary-900);
}
.pos-method { white-space: normal; }
.pos-method[data-method="cash"] { border-color: var(--color-success-200); background: var(--color-success-50); color: var(--color-success-800); }
.pos-method[data-method="card_terminal"], .pos-method[data-method="qr_in_person"] { border-color: var(--color-accent-100); background: var(--color-accent-50); color: var(--pos-accent-text); }
.pos-method[data-method="stored_value"] { border-color: var(--color-warning-200); background: var(--color-warning-50); color: var(--color-warning-800); }
.pos-method[aria-pressed="true"] { outline: 2px solid currentColor; outline-offset: -2px; }
.pos-method:hover:not(:disabled), .pos-cash-chip:hover:not(:disabled) { box-shadow: inset 0 0 0 1px currentColor; }
.pos-other-payment { border-color: var(--color-primary-200); background: var(--color-surface); color: var(--color-primary-700); }
.pos-cash-chip { border-color: var(--color-success-200); background: var(--color-surface); color: var(--color-success-800); }
.pos-add, .pos-confirm { min-height: 3rem; border-color: transparent; color: white; }
.pos-add { background: color-mix(in srgb, var(--color-primary-600), black 9%); }
.pos-confirm { background: var(--color-success-700); }
.pos-add:hover:not(:disabled) { background: color-mix(in srgb, var(--color-primary-600), black 20%); }
.pos-confirm:hover:not(:disabled) { background: color-mix(in srgb, var(--color-success-700), black 12%); }
.pos-shell button:disabled { cursor: not-allowed; opacity: .48; }
.pos-shell :is(button, input, select, a):focus-visible { outline: 2px solid var(--color-primary-500); outline-offset: 1px; }
.pos-scan-input:focus-visible { outline: none !important; }
.pos-dock-cart {
  justify-content: space-between;
  min-height: 3rem;
  border-color: var(--color-primary-200);
  background: var(--color-primary-50);
  color: var(--color-primary-900);
}
@media (min-width: 760px) {
  .pos-stage { grid-template-columns: minmax(0, 1.12fr) minmax(17rem, .88fr); }
}
@media (max-width: 759px) {
  .pos-stage { grid-template-rows: minmax(0, 1fr); }
  .is-mobile-hidden, .pos-fullscreen { display: none; }
}
@media (max-height: 740px) {
  .pos-shell { --pos-key-height: clamp(2.75rem, 8.1dvh, 3.8rem); }
}
@media (max-height: 650px) {
  .pos-shell { --pos-gap: .3rem; --pos-key-height: 2.75rem; }
  .pos-amount :deep([data-pos-keypad-display]) { padding-block: .25rem; }
  .pos-amount .pos-add { min-height: 2.75rem; }
}
@media (max-height: 440px) and (min-width: 530px) {
  .pos-shell { --pos-gap: .3rem; --pos-key-height: 2.5rem; }
  .pos-header > div { padding-block: .15rem; }
  .pos-panel { padding: .4rem; }
  .pos-amount :deep([data-pos-keypad-input]) { font-size: 1.35rem; }
  .pos-entry { display: grid; grid-template-columns: minmax(0, 1fr) minmax(8rem, .68fr); grid-template-rows: auto minmax(0, 1fr); align-content: start; }
  .pos-entry > :not(.pos-scan, .pos-modes) { grid-column: 1 / -1; }
  .pos-entry:has([role="region"]) { grid-template-rows: auto auto minmax(0, 1fr); }
  .pos-scan-outcome, .pos-station-label:has(+ .pos-header-outcome) { display: none; }
  .pos-header-outcome { display: block; }
  .pos-modes { grid-row: 1; grid-column: 2; padding: .08rem; }
  .pos-stage-payment { grid-template-columns: minmax(0, 1fr); }
  .pos-stage-payment .pos-entry { display: none; }
  .pos-payment > [role="group"] { grid-template-columns: repeat(4, minmax(0, 1fr)); }
  .pos-tender-pad { grid-template-columns: minmax(5.5rem, .24fr) minmax(0, 1fr); align-items: start; }
  .pos-cash-pad :deep([data-pos-keypad-keys]) { grid-template-columns: repeat(8, minmax(0, 1fr)); }
  .pos-amount { grid-template-columns: minmax(0, 1fr) minmax(5.5rem, .42fr); align-content: start; }
  .pos-amount-actions { flex-wrap: wrap; align-self: start; }
  .pos-amount-actions .pos-add { flex-basis: 100%; }
  .pos-add { min-height: 2.75rem; }
  .pos-add > span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
}
@media (max-height: 440px) and (min-width: 530px) and (max-width: 759px) {
  .pos-entry.is-mobile-hidden { display: none; }
  .pos-shell { --pos-key-height: 2.75rem; }
  .pos-main { gap: .15rem; padding-block: .15rem; }
  .pos-panel { padding: .25rem; }
  .pos-amount { grid-template-columns: minmax(0, 1fr); }
  .pos-sale-pad { grid-template-columns: minmax(5.5rem, .24fr) minmax(0, 1fr); align-items: start; }
  .pos-sale-pad :deep([data-pos-keypad-keys]) { grid-template-columns: repeat(8, minmax(0, 1fr)); }
  .pos-amount-actions .pos-add { flex-basis: 0; }
  .pos-cash-pad { grid-template-columns: minmax(6.5rem, .23fr) minmax(0, 1fr); align-items: start; }
  .pos-cash-pad > :first-child { flex-direction: column; align-items: flex-start; }
  .pos-tender-pad { display: contents; }
  .pos-tender-pad :deep([data-pos-keypad-display]) { grid-column: 1; grid-row: 2; }
  .pos-tender-pad :deep([data-pos-keypad-keys]) { grid-column: 2; grid-row: 1 / span 2; align-self: start; }
  .pos-stage-payment .pos-total { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; align-items: center; }
  .pos-stage-payment .pos-confirm { margin-top: 0; }
}
</style>
