<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AppBrand from '@/components/layout/AppBrand.vue'
import EetRecordBadge from '@/components/eet/EetRecordBadge.vue'
import Modal from '@/components/ui/Modal.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { formInput } from '@/components/ui/formStyles'
import PosKeypad from './PosKeypad.vue'
import PosCatalog from './PosCatalog.vue'
import PosBuyerPicker from './PosBuyerPicker.vue'
import { stockProduct, priceProduct } from './posCatalogProducts'
import { displayLines } from './posCustomerDisplayProtocol'
import { usePosCustomerDisplay } from './usePosCustomerDisplay'
import { usePosPickupDisplay } from './usePosPickupDisplay'
import { createPosScanBuffer, posScanMaxGap } from './scanBuffer'
import PosPricePicker from './PosPricePicker.vue'
import PosWeightedBarcodes from './PosWeightedBarcodes.vue'
import PosReceiptHistory from './PosReceiptHistory.vue'
import PosReceiptPrintLinks from './PosReceiptPrintLinks.vue'
import PosStaffCashTip from './PosStaffCashTip.vue'
import PosOfflineQueue from './PosOfflineQueue.vue'
import PosShiftPanel from './PosShiftPanel.vue'
import PosSalesReport from './PosSalesReport.vue'
import PosGastro from './PosGastro.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { posGastroApi, type GastroOrder, type GastroTable } from '@/api/posGastro'
import { posApi, type PosCapabilities, type PosChannel, type PosReceipt } from '@/api/pos'
import { posPricingApi, type PosPriceQuote } from '@/api/posPricing'
import { posTerminalApi, type PosTerminalAttempt } from '@/api/posTerminal'
import type { CashRegister } from '@/api/cash'
import type { VatRate } from '@/api/codebooks'
import type { EetRecordStatus } from '@/api/eet'
import { useAuthStore } from '@/stores/auth'
import { formatUnitPrice } from '@/composables/useFormat'
import { useSupplierSwitch } from '@/composables/useSupplierSwitch'
import { choosePosDevice, posDeviceAvailable, posDeviceId } from '@/utils/posEetDevice'
import { useSupplierStore } from '@/stores/supplier'
import { useSessionSecurityStore } from '@/stores/sessionSecurity'
import {
  amountDue, consumerSaleChannel, consumerSaleItems, emptyDesk, lineCents, maxLines, moneyInput,
  posOutboxLimit, priceCartKey, queueCashSale, receiptLimitCents, recordQueuedReceipt, saleRequest, storeUnitPrice, unitPriceForSale,
  type GastroCheckout, type PendingSale, type PosDesk, type PosLine, type PosProduct,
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
const customerDisplay = usePosCustomerDisplay()
const customerDisplayStatus = customerDisplay.status
const capabilities = ref<PosCapabilities>()
const registers = ref<CashRegister[]>([])
const listedRegisters = ref<CashRegister[]>()
const vatRates = ref<VatRate[]>([])
const section = ref<'catalog' | 'cart'>('catalog')
const checkout = ref(false)
const buyerOpen = ref(false)
const pricePicker = ref(false)
const clearPriceConfirmation = ref(false)
const priceClock = ref(Date.now())
const pricePaymentRecovery = ref(false)
const pricePaidWhen = ref('')
const pricing = computed(() => desk.value.pricing)
const canChoosePricing = computed(() => !auth.isClientRole && auth.canWrite('pos.price_levels')
  && auth.canRead('stock') && supplier.value?.stock_enabled === true)
const priceLines = computed(() => desk.value.lines.flatMap(line =>
  line.stockId ? [{ key: line.key, stock_item_id: line.stockId, quantity: String(line.quantity) }] : []))
function priceLinesFor(draft: PosDesk) {
  if (!draft.pricing) return draft.lines
  const quoted = new Map(draft.pricing.quote.items.map(line => [line.key, line]))
  return draft.lines.map(line => {
    const price = quoted.get(line.key)
    if (!price) return line
    return { ...line, description: price.description, unit: price.unit, preciseUnitPrice: undefined,
      ...storeUnitPrice(price.unit_price), vatRate: Number(price.vat_rate), listUnitPrice: price.list_unit_price ?? undefined }
  })
}
const pricedRows = computed(() => priceLinesFor(desk.value))
const pricingApproved = computed(() => {
  const approval = pricing.value?.approval
  return approval && priceClock.value - approval.observedAt < Date.parse(approval.expires_at) - Date.parse(approval.server_at)
    ? approval : undefined
})
const pricedRecoveryTime = computed(() => {
  const approval = pricing.value?.approval
  if (!approval || !pricePaymentRecovery.value || !pricePaidWhen.value) return undefined
  const time = Date.parse(pricePaidWhen.value)
  return time >= Date.parse(approval.approved_at) && time < Date.parse(approval.expires_at)
    && time <= Date.now() ? time : undefined
})
const pricingPayment = computed(() => pricingApproved.value
  ?? (pricedRecoveryTime.value !== undefined ? pricing.value?.approval : undefined))
watch(() => pricing.value?.approval?.approved_at, (approvedAt, _, onCleanup) => {
  pricePaymentRecovery.value = false
  pricePaidWhen.value = ''
  priceClock.value = Date.now()
  if (!approvedAt) return
  const timer = window.setInterval(() => { priceClock.value = Date.now() }, 500)
  onCleanup(() => window.clearInterval(timer))
}, { immediate: true })
const buyer = ref<{ value: number, label: string, secondary?: string }>()
const consumerSaleConfirmed = ref(false)
const history = ref<'receipts' | 'refund'>()
const gastroOpen = ref(false)
const gastroInitialOrder = ref<number>()
const receiptWithRemainder = ref<{ receiptId: number, orderId: number }>()
const mayReadGastro = computed(() => auth.canRead('pos.gastro'))
const mayReadKitchen = computed(() => auth.canRead('pos.kitchen'))
const refundBusy = ref(false)
const salesView = ref<'amount' | 'catalog'>('amount')
const stationOpen = ref(false)
const outboxOpen = ref(false)
const shiftOpen = ref(false)
const posSalesReportOpen = ref(false)
const outboxSyncing = ref(false)
const offlineDeviceId = ref<number>()
const readyDeviceId = ref<number>()
const cashPad = ref(false)
const terminalAvailable = ref(false)
const useTerminal = ref(false)
const recoveryTransaction = ref('')
const recoveryPaymentTime = ref('')
const recoveryTimestamp = computed(() => {
  const local = new Date(recoveryPaymentTime.value)
  return Number.isNaN(local.valueOf()) ? undefined : local.toISOString()
})
const terminalRefPattern = /^[A-Za-z0-9-]{4,64}$/
const manualDescriptionOpen = ref(false)
const scanInput = ref<HTMLInputElement>()
const descriptionInput = ref<HTMLInputElement>()
const fullscreenAvailable = document.fullscreenEnabled
const fullscreenActive = ref(Boolean(document.fullscreenElement))
const scanCode = ref('')
const scanOutcome = ref<{ code: string, text: string, tone: 'error' | 'success' }>()
type ScanCandidate = { product: PosProduct, quantity: number }
const scanAlternatives = ref<{ code: string, items: ScanCandidate[] }[]>([])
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
const message = ref('')
const error = ref('')
const channel = ref<PosChannel>('cash')
const received = ref('')
const staffCashTip = ref('')
const splitPayment = ref(false)
const cardPart = ref('')
const cardPartCents = computed(() => moneyInput(cardPart.value))
const splitActive = computed(() => !pricing.value && channel.value === 'cash' && splitPayment.value)
const staffCashTipCents = computed(() => staffCashTip.value.trim() ? moneyInput(staffCashTip.value) : 0)
const manualName = ref('')
const manualPrice = ref('')
const manualVat = ref<number>()
const manualCents = computed(() => moneyInput(manualPrice.value))
const machineKey = computed(() => `myucto.pos.station.${supplierId.value}`)
const receiptPaper = ref<58 | 80>(80)
watch(machineKey, (key) => {
  try { receiptPaper.value = localStorage.getItem(`${key}.receipt-paper`) === '58' ? 58 : 80 }
  catch { receiptPaper.value = 80 }
}, { immediate: true })

function selectReceiptPaper(event: Event) {
  receiptPaper.value = (event.target as HTMLSelectElement).value === '58' ? 58 : 80
  try { localStorage.setItem(`${machineKey.value}.receipt-paper`, String(receiptPaper.value)) }
  catch { /* Prohlížeč místní uložení nepovolil. */ }
}
const stationNotReady = computed(() => Boolean(deviceIssue.value || linkedRegisterUnavailable.value
  || (capabilities.value?.mobile_receipt_channels.includes('cash') && registers.value.length && !registerId.value)))

const canLock = computed(() => security.state?.session_state === 'active'
  && security.state.unlock_methods.includes('passkey'))
const maySell = computed(() => auth.canWrite('invoices.create')
  && auth.canWrite('invoices.issue') && auth.canWrite('invoices.mark_paid'))
const canUseStock = computed(() => supplier.value?.stock_enabled === true && auth.canRead('stock'))
const canUseEet = computed(() => auth.canWrite('eet.accept_payment'))
const canReturn = computed(() => canSell.value && auth.canWrite('invoices.cancel'))
const activeDevices = computed(() => capabilities.value?.devices.filter(entry => posDeviceAvailable(entry)) ?? [])
const device = computed(() => choosePosDevice(activeDevices.value, route.query.device_id,
  readyDeviceId.value ?? desk.value.deviceId, capabilities.value?.default_device_id ?? null, !maySell.value && mayReadKitchen.value))
const profile = computed(() => device.value?.pos_profile ?? 'standard')
const kitchenOnly = computed(() => profile.value === 'kitchen')
const canSell = computed(() => maySell.value && !kitchenOnly.value)
const canUseCatalog = computed(() => profile.value !== 'quick' && !kitchenOnly.value)
const canReadGastro = computed(() => mayReadGastro.value && (profile.value === 'standard' || profile.value === 'gastro'))
const canReadKitchen = computed(() => mayReadKitchen.value && (kitchenOnly.value || profile.value === 'standard' || profile.value === 'gastro'))
const pickupAuthorized = computed(() => canReadKitchen.value && !companyMismatch.value
  && security.state?.session_state === 'active' && !security.privacyCurtain)
const pickupDisplay = usePosPickupDisplay(supplierId, pickupAuthorized)
const pickupDisplayStatus = pickupDisplay.status
const gastroPanel = computed(() => !gastroInitialOrder.value && canReadKitchen.value && (route.query.gastro === 'kitchen' || !canReadGastro.value) ? 'kitchen' : 'tables')
watch([() => route.query.gastro, mayReadKitchen, mayReadGastro, () => Boolean(capabilities.value)], ([query]) => {
  if ((query === 'kitchen' && canReadKitchen.value) || (query === 'tables' && canReadGastro.value)) gastroOpen.value = true
}, { immediate: true })
watch([() => device.value?.id, profile], () => {
  if (!capabilities.value) return
  scanCode.value = ''
  scanAlternatives.value = []
  scanOutcome.value = undefined
  history.value = undefined
  if (kitchenOnly.value) {
    gastroOpen.value = false
    manualDescriptionOpen.value = false
    shiftOpen.value = false
    posSalesReportOpen.value = false
    buyerOpen.value = false
    pricePicker.value = false
    clearPriceConfirmation.value = false
    return
  }
  if (profile.value === 'standard') {
    try { salesView.value = localStorage.getItem(`${machineKey.value}.view`) === 'catalog' ? 'catalog' : 'amount' }
    catch { salesView.value = 'amount' }
  } else {
    salesView.value = profile.value === 'quick' ? 'amount' : 'catalog'
  }
  if (profile.value === 'gastro' && canReadGastro.value && !desk.value.pending && !desk.value.gastro && !checkout.value) {
    stationOpen.value = false
    gastroOpen.value = true
  } else if (!canReadGastro.value && !canReadKitchen.value) {
    gastroOpen.value = false
  }
})
const needsDevice = computed(() => Boolean(capabilities.value?.enabled || route.query.device_id !== undefined))
const hasStockLines = computed(() => desk.value.lines.some(line => line.stockId !== undefined && line.stockIsStocked !== false))
const stockWarehouseUnavailable = computed(() => hasStockLines.value && device.value?.stock_warehouse_available === false)
const warehouseLeaseCurrent = ref(false)
watch(() => device.value?.stock_warehouse_token_expires_at, (expiry, _, onCleanup) => {
  const duration = Date.parse(expiry ?? '') - Date.now()
  warehouseLeaseCurrent.value = duration > 0
  if (!warehouseLeaseCurrent.value) return
  const timer = window.setTimeout(() => { warehouseLeaseCurrent.value = false }, duration)
  onCleanup(() => window.clearTimeout(timer))
}, { immediate: true })
const activeWarehouseLease = computed(() => warehouseLeaseCurrent.value ? device.value?.stock_warehouse_token : undefined)
const offlineStockAllowed = computed(() => !hasStockLines.value
  || device.value?.stock_warehouse_id === undefined || activeWarehouseLease.value !== undefined)
const canReadReceipts = computed(() => auth.canRead('invoices') && !auth.isClientRole)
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
const subtotal = computed(() => pricedRows.value.reduce((sum, line) => sum + lineCents(line), 0))
const payable = computed(() => pricingPayment.value
  ? (moneyInput(pricingPayment.value.amount) ?? 0)
  : amountDue(subtotal.value, channel.value, supplier.value?.default_rounding_mode))
const cashDue = computed(() => splitActive.value ? Math.max(0, payable.value - (cardPartCents.value ?? 0)) : payable.value)
const cashReceived = computed(() => received.value.trim() ? moneyInput(received.value) : cashDue.value)
const change = computed(() => channel.value === 'cash' && cashReceived.value !== null
  ? Math.max(cashReceived.value - cashDue.value, 0) : 0)
const pending = computed(() => desk.value.pending)
const outbox = computed(() => desk.value.outbox ?? [])
const offlineCashCurrent = ref(false)
watch(() => device.value?.offline_cash_token_expires_at, (expiry, _, onCleanup) => {
  const validFor = Date.parse(expiry ?? '') - Date.now()
  offlineCashCurrent.value = validFor > 0
  if (!offlineCashCurrent.value) return
  const timer = window.setTimeout(() => { offlineCashCurrent.value = false }, validFor)
  onCleanup(() => window.clearTimeout(timer))
}, { immediate: true })
const offlineReady = computed(() => !kitchenOnly.value && offlineCashCurrent.value && Boolean(device.value?.offline_cash_token)
  && offlineDeviceId.value !== undefined && offlineDeviceId.value === device.value?.id
  && linkedRegister.value !== undefined && registers.value.some(register => register.id === linkedRegister.value)
  && security.state?.session_state === 'active' && !security.privacyCurtain
  && capabilities.value?.mobile_receipt_channels.includes('cash') === true)
const canQueueCash = computed(() => !desk.value.gastro && !pricing.value && offlineReady.value && offlineStockAllowed.value && !stockWarehouseUnavailable.value && outbox.value.length < posOutboxLimit)
const eetRecordStatuses: readonly EetRecordStatus[] = ['pending', 'sending', 'retry_wait', 'confirmed', 'confirmed_warning', 'action_required', 'verification_ok', 'external']
const receiptEetRecord = computed(() => eetRecordStatuses.find(status => status === selectedReceipt.value?.states.eet))
const receiptEetDecision = computed(() => {
  const state = selectedReceipt.value?.states.eet
  return state === 'inactive' || state === 'not_subject' ? `pos.eet.${state}` : 'pos.eet.other'
})
const qr = computed(() => pending.value?.receipt?.payment.intent)
const terminalPending = computed(() => pending.value?.terminal?.status !== 'completed' ? pending.value?.terminal : undefined)
const terminalCheckout = computed(() => !desk.value.gastro && !pricing.value && channel.value === 'card_terminal' && terminalAvailable.value && useTerminal.value)

watch([supplierId, () => device.value?.id, online, canSell], async ([id, deviceId, connected, selling], _, onCleanup) => {
  terminalAvailable.value = false
  if (!id || !deviceId || !connected || !selling) return
  const controller = new AbortController()
  onCleanup(() => controller.abort())
  try {
    const available = await posTerminalApi.available(id, deviceId, controller.signal)
    if (!controller.signal.aborted) {
      terminalAvailable.value = available
      useTerminal.value = available
    }
  } catch {
  }
}, { immediate: true })

watch([() => terminalPending.value?.status, online, busy, error], ([status, connected, active, issue], _, onCleanup) => {
  if (status !== 'pending' || !connected || active || issue) return
  const timer = window.setTimeout(() => verifyTerminal(), 3000)
  onCleanup(() => window.clearTimeout(timer))
})
const cartLocked = computed(() => !!pending.value || busy.value)
const refundBlocked = computed(() => cartLocked.value || !!pricing.value?.approval || scanJobs.value > 0 || outboxSyncing.value)
const authorizationBlocked = computed(() => companyMismatch.value || !maySell.value || !capabilities.value
  || (capabilities.value.enabled && !canUseEet.value))
const stationBlocked = computed(() => authorizationBlocked.value || kitchenOnly.value)
const connectionBlocked = computed(() => stationBlocked.value || !online.value)
const outboxBlocked = computed(() => authorizationBlocked.value || !online.value)
const checkoutBlocked = computed(() => stationBlocked.value || stockWarehouseUnavailable.value || (!online.value && !canQueueCash.value) || (needsDevice.value && !device.value)
  || scanJobs.value > 0 || scanAlternatives.value.length > 0)
const paymentMethods: { id: PosChannel, icon: string }[] = [
  { id: 'cash', icon: ICONS.coin }, { id: 'card_terminal', icon: 'M3 6h18v12H3zM3 10h18m-14 4h3' },
  { id: 'qr_in_person', icon: ICONS.qr }, { id: 'stored_value', icon: ICONS.tag },
]
const overSimplifiedLimit = computed(() => !!supplier.value?.is_vat_payer
  && (subtotal.value > receiptLimitCents || payable.value > receiptLimitCents))
const hasBuyer = computed(() => !!buyer.value && online.value && !desk.value.gastro)
const consumerSaleAvailable = computed(() => overSimplifiedLimit.value && !buyer.value
  && online.value && !checkoutBlocked.value && !desk.value.gastro && !pricing.value?.approval && !security.privacyCurtain
  && paymentMethods.some(method => consumerSaleChannel(method.id) && channelAllowed(method.id)))
const consumerSaleHasNamedItems = computed(() => consumerSaleItems(pricedRows.value))
const canConfirmConsumerSale = computed(() => consumerSaleAvailable.value && consumerSaleHasNamedItems.value
  && (!checkout.value || (consumerSaleChannel(channel.value) && !splitActive.value)))
const consumerSale = computed(() => pricing.value?.approval?.consumer_sale === true
  || (consumerSaleConfirmed.value && canConfirmConsumerSale.value))
const visiblePaymentMethods = computed(() => desk.value.gastro || consumerSale.value
  ? paymentMethods.filter(method => consumerSaleChannel(method.id)) : paymentMethods)
const needsBuyer = computed(() => overSimplifiedLimit.value && !hasBuyer.value && !consumerSale.value)
const canPay = computed(() => !checkoutBlocked.value && !cartLocked.value && subtotal.value > 0 && !needsBuyer.value)
const saleCardControlsLocked = computed(() => cartLocked.value || checkout.value || !!history.value || !!desk.value.gastro)
watch([storageKey, () => JSON.stringify(desk.value.lines), () => pricing.value?.quote.token,
  () => device.value?.id, registerId, canConfirmConsumerSale], () => {
  consumerSaleConfirmed.value = false
}, { flush: 'sync' })
watch(checkout, (open) => {
  if (!open) consumerSaleConfirmed.value = false
}, { flush: 'sync' })
watch([storageKey, () => desk.value.lines.length], ([, lines], [oldKey]) => {
  if (!lines || storageKey.value !== oldKey) buyer.value = undefined
})
const validPayment = computed(() => payable.value > 0 && !needsBuyer.value && channelAllowed(channel.value)
  && (channel.value !== 'cash' || (!!registerId.value && cashReceived.value !== null
    && cashReceived.value >= cashDue.value && staffCashTipCents.value !== null))
  && (!splitActive.value || (online.value && cardPartCents.value !== null && cardPartCents.value > 0 && cashDue.value > 0)))
const vatChoices = computed(() => supplier.value?.is_vat_payer
  ? [...new Set(vatRates.value.filter(rate => !rate.is_reverse_charge).map(rate => rate.rate_percent))] : [0])

const canAddAmount = computed(() => !saleCardControlsLocked.value && !loading.value && canSell.value
  && manualCents.value !== null && manualCents.value > 0 && vatChoices.value.includes(manualVat.value ?? -1))
const deskKeyboardReady = computed(() => (online.value || canQueueCash.value) && !pricing.value?.approval && !pricePicker.value && !clearPriceConfirmation.value && !loading.value && !saleCardControlsLocked.value && !stationOpen.value
  && !gastroOpen.value && !shiftOpen.value && !outboxOpen.value && !posSalesReportOpen.value && !buyerOpen.value
  && !companyMismatch.value && canSell.value && !!capabilities.value)
const canScan = computed(() => canUseCatalog.value && deskKeyboardReady.value)

watch(vatChoices, (choices) => {
  if (choices.includes(manualVat.value ?? -1)) return
  const defaultRate = vatRates.value.find(rate => rate.is_default && choices.includes(rate.rate_percent))
  manualVat.value = defaultRate?.rate_percent ?? (choices.length === 1 ? choices[0] : undefined)
}, { immediate: true })

function currency(cents: number) {
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(cents / 100)
}

function mirrorPosDesk(local: PosDesk = desk.value) {
  if (customerDisplayStatus.value === 'closed' || customerDisplayStatus.value === 'blocked') return
  const lines = displayLines(priceLinesFor(local), t('pos.quick_item'))
  const total = lines.reduce((sum, line) => sum + line.totalCents, 0)
  const tender = local.pending?.body.channel ?? (checkout.value ? channel.value : undefined)
  customerDisplay.publish({
    lines,
    phase: !lines.length ? 'idle' : tender ? 'payment' : 'sale',
    totalCents: local.pricing?.approval ? (moneyInput(local.pricing.approval.amount) ?? total) : tender ? amountDue(total, tender, supplier.value?.default_rounding_mode) : total,
  })
}

function openCustomerDisplay() {
  if (!canSell.value || companyMismatch.value || security.privacyCurtain) return
  if (customerDisplayStatus.value === 'disconnected') customerDisplay.close()
  const alreadyOpen = customerDisplayStatus.value === 'connected' || customerDisplayStatus.value === 'opening'
  customerDisplay.open()
  if (!alreadyOpen) mirrorPosDesk()
}

watch([storageKey, companyMismatch, canSell, () => device.value?.id, () => security.privacyCurtain], () => {
  customerDisplay.close()
}, { flush: 'sync' })
watch([storageKey, () => device.value?.id], pickupDisplay.close, { flush: 'sync' })
watch([checkout, channel], () => {
  if (desk.value.lines.length) mirrorPosDesk()
})

function readDesk(key: string) {
  const saved = localStorage.getItem(key)
  return saved ? JSON.parse(saved) as PosDesk : emptyDesk()
}

function updateDesk(next: PosDesk, key = storageKey.value) {
  try {
    localStorage.setItem(key, JSON.stringify(next))
    if (key === storageKey.value) {
      desk.value = next
      mirrorPosDesk(next)
    }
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
      if (next) {
        if (current.pricing && next.pricing === current.pricing && current.pricing.cart !== priceCartKey(next.lines)) {
          if (current.pricing.approval) return false
          message.value = t('pos.pricing.changed')
          return updateDesk({ ...next, pricing: undefined }, key)
        }
        return updateDesk(next, key)
      }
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
let offlineRefreshTimer: number | undefined
let refreshingOfflineCash = false
async function renewOfflineCash() {
  const id = supplierId.value
  const station = device.value
  if (!id || !online.value || !canSell.value || companyMismatch.value || !station?.cash_register_id
      || offlineDeviceId.value !== station.id || refreshingOfflineCash) return
  if (Date.parse(station.offline_cash_token_expires_at ?? '') - Date.now() > 5 * 60_000) return
  refreshingOfflineCash = true
  try {
    const cap = await posApi.capabilities(id)
    if (supplierId.value === id && !companyMismatch.value && device.value?.id === station.id) capabilities.value = cap
  } catch {
  } finally { refreshingOfflineCash = false }
}
function syncOnline() {
  online.value = navigator.onLine
  if (online.value) void renewOfflineCash()
}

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
  receiptWithRemainder.value = undefined
  gastroInitialOrder.value = undefined
  try {
    if (!maySell.value) {
      desk.value = emptyDesk()
      if (mayReadKitchen.value || mayReadGastro.value) {
        const cap = await posApi.capabilities(id).catch(() => undefined)
        if (id === supplierId.value && !companyMismatch.value) {
          capabilities.value = cap
          try { readyDeviceId.value = posDeviceId(localStorage.getItem(machineKey.value)) } catch { readyDeviceId.value = undefined }
        }
      }
      return
    }
    desk.value = readDesk(storageKey.value)
    const priced = desk.value.pricing
    if (priced?.quote.client_id && priced.buyerLabel) buyer.value = { value: priced.quote.client_id, label: priced.buyerLabel }
    readyDeviceId.value = posDeviceId(localStorage.getItem(machineKey.value))
    offlineDeviceId.value = posDeviceId(localStorage.getItem(`${machineKey.value}.offline-device`))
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
    if (desk.value.gastro && !kitchenOnly.value) {
      section.value = 'cart'
      if (!desk.value.gastro.loaded && !desk.value.pending && online.value) retryGastroReservation()
    }
  } catch (issue) {
    if (id === supplierId.value) error.value = apiErrorMessage(issue, t('pos.load_error'))
  } finally {
    if (id === supplierId.value) loading.value = false
  }
}
watch([storageKey, companyMismatch, maySell, mayReadKitchen, mayReadGastro], initialize, { immediate: true })
watch([outboxBlocked, loading, () => outbox.value.length], ([blocked, initializing]) => {
  if (!blocked && !initializing) void syncOutbox()
})
onMounted(() => {
  window.addEventListener('storage', syncStorage)
  window.addEventListener('online', syncOnline)
  window.addEventListener('offline', syncOnline)
  offlineRefreshTimer = window.setInterval(() => void renewOfflineCash(), 60_000)
  document.addEventListener('keydown', onDeskKey, true)
  document.addEventListener('focusin', resetScanBuffers)
  document.addEventListener('fullscreenchange', syncFullscreen)
})
onUnmounted(() => {
  window.removeEventListener('storage', syncStorage)
  window.removeEventListener('online', syncOnline)
  window.removeEventListener('offline', syncOnline)
  window.clearInterval(offlineRefreshTimer)
  document.removeEventListener('keydown', onDeskKey, true)
  document.removeEventListener('focusin', resetScanBuffers)
  document.removeEventListener('fullscreenchange', syncFullscreen)
})

async function add(product: PosProduct, quantity = 1) {
  if (saleCardControlsLocked.value || pricing.value?.approval || !canSell.value || !Number.isFinite(quantity) || quantity <= 0) return false
  let lineId = ''
  const saved = await editDesk(current => {
    const existing = current.lines.find(line => line.sourceKey === product.key && unitPriceForSale(line) === unitPriceForSale(product))
    if (existing) {
      lineId = existing.key
      return withQuantity(current, lineId, existing.quantity + quantity)
    }
    if (current.lines.length >= maxLines) { error.value = t('pos.line_limit'); return null }
    lineId = crypto.randomUUID()
    return { ...current, lines: [...current.lines, { ...product, sourceKey: product.key, key: lineId, quantity }] }
  })
  if (saved) {
    selectedReceipt.value = null
    recentLine.value = { id: lineId, name: product.description, price: lineCents({ ...product, quantity }) }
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
  if (cartLocked.value || pricing.value?.approval || desk.value.gastro) return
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
  if (!canUseCatalog.value && view === 'catalog') return
  salesView.value = view
  if (profile.value !== 'standard') return
  try { localStorage.setItem(`${machineKey.value}.view`, view) }
  catch { /* The switch still applies for this visit. */ }
}

function resetScanBuffers() {
  scanBuffer.clear()
  keypadScanBuffer.clear()
  keypadScanStart = undefined
}
function onDeskKey(event: KeyboardEvent) {
  if (!deskKeyboardReady.value || manualDescriptionOpen.value || event.isComposing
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
  if (!canScan.value) {
    resetScanBuffers()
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

const offlineScanCache = new Map<string, { candidate: ScanCandidate, checkedAt: number }>()
const offlineScanMaxAge = 30 * 60 * 1000
const offlineScanLimit = 100
watch([storageKey, () => device.value?.id, () => device.value?.stock_warehouse_id, offlineReady, canUseStock], () => offlineScanCache.clear(), { flush: 'sync' })

async function addScan(code: string, candidate: ScanCandidate, cached = false) {
  const { product, quantity } = candidate
  if (!await add(product, quantity)) return
  const item = quantity === 1 ? product.description
    : `${product.description} · ${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 3 }).format(quantity)} ${product.unit}`
  scanOutcome.value = { code, text: t(cached ? 'pos.offline_queue.cached_code' : 'pos.scan_added', { item }), tone: 'success' }
}

function queueScan(code: string) {
  if (!canScan.value || code.length > 120) return
  const id = supplierId.value
  const key = storageKey.value
  ++scanJobs.value
  scanQueue = scanQueue.then(async () => {
    if (key !== storageKey.value || !canScan.value) return
    if (!online.value) {
      const entry = offlineScanCache.get(code)
      if (entry && Date.now() - entry.checkedAt <= offlineScanMaxAge) {
        await addScan(code, entry.candidate, true)
      } else {
        scanOutcome.value = { code, text: t('pos.offline_queue.unknown_code'), tone: 'error' }
      }
      return
    }

    offlineScanCache.delete(code)
    const scannedDevice = device.value?.id
    const stockMatches = canUseStock.value ? await posApi.scan(id, code, device.value?.stock_warehouse_id ?? undefined) : []
    if (key !== storageKey.value || !canScan.value) return
    const responses = stockMatches.length
      ? stockMatches.map(item => ({ product: stockProduct(item, Boolean(supplier.value?.is_vat_payer), vatRates.value), quantity: Number(item.scan_quantity ?? '1') }))
      : supplier.value?.stock_enabled === true
        ? []
        : (await posApi.scanPriceList(id, code)).map(item => ({ product: priceProduct(item, Boolean(supplier.value?.is_vat_payer)), quantity: 1 }))
    if (key !== storageKey.value || !canScan.value) return
    const usable = responses.flatMap(({ product, quantity }) =>
      product && Number(unitPriceForSale(product)) > 0 && Number.isFinite(quantity) && quantity > 0 ? [{ product, quantity }] : [])
    const candidates = [...new Map(usable.map(item => [item.product.key, item])).values()]
    if (!candidates.length) {
      const virtualSet = stockMatches.some(item => item.is_set)
      scanOutcome.value = { code, text: virtualSet ? t('pos.recipe_assembly_required')
        : responses.length ? t('pos.unsupported_item') : t('pos.scan_unknown', { code }), tone: 'error' }
    } else if (candidates.length > 1 || (stockMatches.length > 1 && responses.some(item => item.product === null))) {
      scanAlternatives.value = [...scanAlternatives.value, { code, items: candidates }]
    } else {
      const candidate = candidates[0]!
      if (offlineReady.value && scannedDevice === device.value?.id) {
        if (offlineScanCache.size >= offlineScanLimit) {
          const oldest = offlineScanCache.keys().next()
          if (!oldest.done) offlineScanCache.delete(oldest.value)
        }
        offlineScanCache.set(code, { candidate, checkedAt: Date.now() })
      }
      await addScan(code, candidate)
    }
  }).catch(issue => {
    if (key !== storageKey.value) return
    const machineCode = apiErrorCode(issue)
    const message = machineCode === 'pos_weighted_barcode_invalid' ? t('pos.weighted.barcode_invalid')
      : machineCode === 'pos_weighted_item_invalid' ? t('pos.weighted.item_invalid')
      : apiErrorMessage(issue, t('pos.scan_failed', { code }))
    scanOutcome.value = { code, text: message, tone: 'error' }
  }).finally(() => { --scanJobs.value })
}

async function resolveScan(item?: ScanCandidate) {
  if (item && !await add(item.product, item.quantity)) return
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

async function removeGastroDraft(added: PosLine[]) {
  const submitted = new Map(added.map(line => [line.key, line]))
  await editDesk(current => {
    const matches = (line: PosLine) => {
      const expected = submitted.get(line.key)
      return expected && expected.quantity === line.quantity && unitPriceForSale(expected) === unitPriceForSale(line)
        && expected.description === line.description && expected.vatRate === line.vatRate && expected.unit === line.unit
        && expected.stockId === line.stockId
    }
    const remaining = current.lines.filter(line => !matches(line))
    if (remaining.some(line => submitted.has(line.key))) {
      message.value = t('pos.gastro.draft_changed')
    }
    return remaining.length < current.lines.length ? { ...current, lines: remaining } : null
  })
}

function park() {
  if (cartLocked.value || desk.value.gastro) return
  void editDesk(current => current.lines.length && current.parked.length < 12
    ? { ...current, lines: [], parked: [...current.parked, { id: crypto.randomUUID(), lines: current.lines }] }
    : null)
}
function restore(id: string) {
  if (cartLocked.value || desk.value.gastro) return
  void editDesk(current => {
    const parked = current.parked.find(cart => cart.id === id)
    return parked && !current.lines.length
      ? { ...current, lines: parked.lines, parked: current.parked.filter(cart => cart.id !== id) } : null
  })
}
async function selectDevice(event: Event) {
  const selected = activeDevices.value.find(entry => entry.id === posDeviceId((event.target as HTMLSelectElement).value))
  if (!selected || cartLocked.value || checkout.value || pricing.value?.approval || scanJobs.value
    || (selected.pos_profile === 'kitchen' && (desk.value.gastro || outbox.value.length))) return
  if (!selected.delegation || selected.delegation === 'none') {
    readyDeviceId.value = selected.id
    try { localStorage.setItem(machineKey.value, String(selected.id)) }
    catch { /* The URL still holds the selected device. */ }
  }
  if (!maySell.value || route.query.device_id !== undefined || (selected.delegation && selected.delegation !== 'none')) {
    await router.replace({ query: { ...route.query, supplier_id: String(supplierId.value), device_id: String(selected.id) } })
  } else {
    await editDesk(current => ({ ...current, deviceId: selected.id }))
  }
}
function selectRegister(event: Event) {
  if (pricing.value?.approval) return
  const registerId = Number((event.target as HTMLSelectElement).value) || undefined
  const registerDeviceId = device.value?.id
  void editDesk(current => ({ ...current, registerId, registerDeviceId }))
}

function channelAllowed(method: PosChannel) {
  if (pricing.value && (!online.value || (method !== 'cash' && method !== 'card_terminal')
      || (pricing.value.approval && method !== pricing.value.approval.channel))) return false
  if (desk.value.gastro && method !== 'cash' && method !== 'card_terminal') return false
  if (!capabilities.value?.mobile_receipt_channels?.includes(method)) return false
  if (!online.value) return method === 'cash' && canQueueCash.value
  if (method === 'cash') return !!registerId.value && !linkedRegisterUnavailable.value
  return method !== 'qr_in_person' || canUseEet.value
}

function openCheckout(method?: PosChannel) {
  if (!canPay.value) return
  const candidate = method ?? visiblePaymentMethods.value.find(entry => channelAllowed(entry.id))?.id
  if (!candidate || !channelAllowed(candidate)
      || (consumerSale.value && !consumerSaleChannel(candidate))
      || (supplier.value?.is_vat_payer
        && amountDue(subtotal.value, candidate, supplier.value.default_rounding_mode) > receiptLimitCents
        && !hasBuyer.value && !consumerSale.value)) return
  channel.value = candidate
  section.value = 'cart'
  cashPad.value = false
  useTerminal.value = !pricing.value && terminalAvailable.value
  received.value = ''
  staffCashTip.value = ''
  splitPayment.value = false
  cardPart.value = ''
  checkout.value = true
}

async function applyPricing(quote: PosPriceQuote) {
  pricePicker.value = false
  await editDesk(current => {
    if (current.pricing?.approval) return null
    const cart = priceCartKey(current.lines)
    if (JSON.stringify(quote.items.map(line => [line.key, line.stock_item_id, Number(line.quantity)])) !== cart
      || quote.client_id !== (buyer.value?.value ?? null)) {
      error.value = t('pos.pricing.changed')
      return null
    }
    return { ...current, pricing: { quote, cart, buyerLabel: buyer.value?.label } }
  })
}

async function clearPricing() {
  clearPriceConfirmation.value = false
  await editDesk(current => current.pending ? null : { ...current, pricing: undefined })
  checkout.value = false
}

async function selectBuyer(next: typeof buyer.value) {
  buyerOpen.value = false
  if (pricing.value?.approval || buyer.value?.value === next?.value) return
  buyer.value = next
  if (pricing.value) {
    await editDesk(current => current.pricing?.approval ? null : { ...current, pricing: undefined })
    message.value = t('pos.pricing.changed')
  }
}

function authorizePricing() {
  const method = channel.value
  if (method !== 'cash' && method !== 'card_terminal') return
  const quoteToken = pricing.value?.quote.token
  const confirmedConsumer = consumerSale.value || undefined
  void runSale(async (id, key) => {
    const current = readDesk(key)
    const active = current.pricing
    if (!active || current.pending || active.approval || active.quote.token !== quoteToken
        || active.cart !== priceCartKey(current.lines) || (confirmedConsumer && !consumerSale.value)) return
    const approval = await posPricingApi.authorize(id, quoteToken, method, device.value?.id, registerId.value, confirmedConsumer)
    updateDesk({ ...current, pricing: { ...active, approval: { ...approval, observedAt: Date.now() } } }, key)
  })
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
    : { ...remoteDesk, pending: null, lines: [], pricing: undefined, gastro: undefined, recent: [receipt, ...remoteDesk.recent.filter(item => item.receipt_id !== receipt.receipt_id)].slice(0, 20) }
  const saved = updateDesk(next, key)
  if (key !== storageKey.value) return
  checkout.value = false
  if (saved && !stillPending) {
    section.value = 'catalog'
    selectedReceipt.value = receipt
    receiptWithRemainder.value = remoteDesk.gastro?.itemIds
      ? { receiptId: receipt.receipt_id, orderId: remoteDesk.gastro.orderId } : undefined
    const amount = moneyInput(receipt.payment.amount)
    if (amount !== null) customerDisplay.confirm(amount)
  }
}

async function runSale(action: (id: number, key: string) => Promise<void>, offline = false) {
  if (busy.value || (offline ? stationBlocked.value || !canQueueCash.value : connectionBlocked.value)) return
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

async function loadGastroReservation(company: number, key: string, remote: PosDesk) {
  const checkout = remote.gastro
  if (!checkout || remote.pending) return
  try {
    const order = await posGastroApi.reserve(company, checkout)
    if (order.status === 'paid') {
      updateDesk({ ...remote, lines: [], gastro: undefined }, key)
      if (key === storageKey.value) message.value = t('pos.gastro.already_paid')
      return
    }
    const lines: PosLine[] = order.items.map(row => ({
      key: row.id, sourceKey: row.id, description: row.description, unit: row.unit, code: '',
      quantity: Number(row.quantity), ...storeUnitPrice(row.unit_price), vatRate: Number(row.vat_rate),
      ...(row.stock_item_id !== null ? { stockId: row.stock_item_id } : {}),
    }))
    updateDesk({ ...remote, lines, gastro: { ...checkout, loaded: true } }, key)
  } catch (issue) {
    if (['gastro_payment_locked', 'gastro_version_conflict', 'gastro_claim_released'].includes(apiErrorCode(issue))) {
      updateDesk({ ...remote, lines: [], gastro: undefined }, key)
    }
    throw issue
  }
}

function closeGastro() {
  gastroOpen.value = false
  gastroInitialOrder.value = undefined
}

function openGastroOrder(orderId: number) {
  gastroInitialOrder.value = orderId
  gastroOpen.value = true
}

function beginGastroCheckout(order: GastroOrder, table: GastroTable, itemIds?: string[]) {
  if (!canSell.value || desk.value.lines.length || desk.value.gastro || order.status !== 'ready') return
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (current.pending || current.gastro || current.lines.length) return
    const gastro: GastroCheckout = { orderId: order.id, version: order.version, claimKey: crypto.randomUUID(),
      tableLabel: table.zone + ' · ' + table.label, loaded: false, ...(itemIds ? { itemIds } : {}) }
    const next = { ...current, gastro }
    if (!updateDesk(next, key)) return
    closeGastro()
    selectedReceipt.value = null
    section.value = 'cart'
    await loadGastroReservation(id, key, next)
  })
}

function retryGastroReservation() {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (current.gastro?.loaded === false) await loadGastroReservation(id, key, current)
  })
}

function releaseGastroCheckout() {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (!current.gastro || current.pending) return
    await posGastroApi.release(id, current.gastro)
    updateDesk({ ...current, gastro: undefined, lines: [] }, key)
    if (key === storageKey.value) {
      checkout.value = false
      section.value = 'catalog'
      openGastroOrder(current.gastro.orderId)
    }
  })
}

function requestDeskReceipt(company: number, sale: PendingSale, gastro?: GastroCheckout) {
  if (sale.priceQuoteToken) return posPricingApi.complete(company, sale.priceQuoteToken, sale.body)
  if (!gastro) return posApi.receipt(company, sale.body, sale.key)
  return sale.gastroRecovery ? posGastroApi.recover(company, gastro) : posGastroApi.settle(company, gastro, sale.body)
}

function submit() {
  if (pending.value || checkoutBlocked.value || needsBuyer.value) return
  if (pricing.value && !pricingPayment.value) {
    if (!pricing.value.approval) authorizePricing()
    return
  }
  if (!validPayment.value) return
  const integratedTerminal = terminalCheckout.value
  if (device.value && !posDeviceAvailable(device.value)) {
    checkout.value = false
    void initialize()
    return
  }
  const observed = desk.value
  const deferred = !online.value
  const approval = pricingPayment.value
  const paidAt = pricedRecoveryTime.value
    ?? (approval ? Date.parse(approval.server_at) + Math.max(0, Date.now() - approval.observedAt) : Date.now())
  const body = saleRequest(pricedRows.value, { channel: channel.value, amount: payable.value, received: cashReceived.value,
    deviceId: device.value?.id, registerId: registerId.value, receivedAt: new Date(paidAt).toISOString() })
  if (consumerSale.value && !approval) body.consumer_sale = true
  if (channel.value === 'cash' && staffCashTipCents.value) {
    body.staff_cash_tip = (staffCashTipCents.value / 100).toFixed(2)
  }
  if (splitActive.value && cardPartCents.value !== null) {
    body.payment_parts = {
      cash: (cashDue.value / 100).toFixed(2),
      card_terminal: (cardPartCents.value / 100).toFixed(2),
    }
  }
  if (!deferred && buyer.value && !observed.gastro) body.client_id = buyer.value.value
  if (hasStockLines.value && activeWarehouseLease.value) body.stock_warehouse_token = activeWarehouseLease.value
  if (deferred) {
    body.deferred_cash = true
    if (device.value?.offline_cash_token) body.offline_cash_token = device.value.offline_cash_token
  }
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (current.pending || JSON.stringify(current) !== JSON.stringify(observed)) {
      desk.value = current
      error.value = t('pos.other_tab')
      return
    }
    if (body.consumer_sale && !consumerSale.value) return
    const requestId = crypto.randomUUID()
    if (deferred) {
      if (!canQueueCash.value || !(Date.parse(device.value?.offline_cash_token_expires_at ?? '') > Date.now())) {
        error.value = t('pos.offline')
        return
      }
      const next = queueCashSale(current, requestId, body)
      if (next && updateDesk(next, key)) {
        checkout.value = false
        section.value = 'catalog'
        if (online.value) void syncOutbox()
      }
      return
    }
    const next: PosDesk = {
      ...current,
      pending: { key: requestId, body, ...(integratedTerminal ? { terminal: {} } : {}),
        ...(current.pricing ? { priceQuoteToken: current.pricing.quote.token } : {}) },
    }
    if (!updateDesk(next, key)) return
    if (integratedTerminal) {
      const result = await posTerminalApi.start(id, body, requestId)
      showTerminalResult(result, key, next)
    } else {
      showResult(await requestDeskReceipt(id, next.pending!, next.gastro), key, next)
    }
  }, deferred)
}

function showTerminalResult(result: PosTerminalAttempt, key: string, current: PosDesk) {
  if (key !== storageKey.value || !current.pending) return
  if (result.status === 'cancelled') {
    if (updateDesk({ ...current, pending: null }, key)) {
      checkout.value = false
      message.value = t('pos.terminal.cancelled')
    }
    return
  }
  const next = { ...current, pending: {
    ...current.pending,
    terminal: { status: result.status, transactionId: result.transaction_id ?? undefined, requiresPaymentTime: result.requires_payment_time },
  } }
  if (result.receipt) showResult(result.receipt, key, next)
  else updateDesk(next, key)
}

function verifyTerminal(transactionId?: string, receivedAt?: string) {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    const sale = current.pending
    if (!sale?.terminal) return
    if (!sale.terminal.status) {
      const started = await posTerminalApi.start(id, sale.body, sale.key)
      showTerminalResult(started, key, current)
      if (started.status !== 'completed') return
    }
    const result = await posTerminalApi.sync(id, sale.key, transactionId, receivedAt)
    showTerminalResult(result, key, current)
    recoveryTransaction.value = ''
    recoveryPaymentTime.value = ''
  })
}

function toggleOfflineCash(event: Event) {
  const input = event.target as HTMLInputElement
  const id = device.value?.id
  if (id === undefined) return
  const next = input.checked ? id : undefined
  try {
    if (next === undefined) localStorage.removeItem(`${machineKey.value}.offline-device`)
    else localStorage.setItem(`${machineKey.value}.offline-device`, String(next))
    offlineDeviceId.value = next
  } catch {
    input.checked = offlineDeviceId.value === id
    error.value = t('pos.storage_error')
  }
}

async function syncOutbox(repair = false) {
  if (outboxSyncing.value || outboxBlocked.value || pending.value || !navigator.locks || !outbox.value.length) return
  const id = supplierId.value
  const key = storageKey.value
  outboxSyncing.value = true
  try {
    do {
      const shouldContinue = await navigator.locks.request(key, async () => {
        if (storageKey.value !== key || outboxBlocked.value) return false
        let current = readDesk(key)
        let sale = current.outbox?.[0]
        if (current.pending || !sale) return false
        if (sale.receipt?.document_issue && !sale.body.resume_receipt_id) {
          if (!repair) return false
          const resumed = { ...sale, key: crypto.randomUUID(), body: { ...sale.body, resume_receipt_id: sale.receipt.receipt_id } }
          current = { ...current, outbox: [resumed, ...(current.outbox ?? []).slice(1)] }
          if (!updateDesk(current, key)) return false
          sale = resumed
        }
        try {
          const receipt = await posApi.receipt(id, sale.body, sale.key)
          if (storageKey.value !== key) {
            updateDesk(recordQueuedReceipt(current, sale, receipt), key)
            return false
          }
          const next = recordQueuedReceipt(current, sale, receipt)
          return updateDesk(next, key) && (next.outbox?.length ?? 0) < (current.outbox?.length ?? 0)
        } catch (issue) {
          const fallback = t('pos.offline_queue.send_failed')
          const failed = { ...sale, error: apiErrorCode(issue) ? apiErrorMessage(issue, fallback) : fallback }
          updateDesk({ ...current, outbox: [failed, ...(current.outbox ?? []).slice(1)] }, key)
          return false
        }
      })
      repair = false
      if (!shouldContinue) break
    } while (outbox.value.length)
  } catch {
    if (storageKey.value === key) error.value = t('pos.storage_error')
  } finally {
    outboxSyncing.value = false
  }
}

function retry() {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (!current.pending) return
    showResult(await requestDeskReceipt(id, current.pending, current.gastro), key, current)
  })
}

function resolveDocument() {
  void runSale(async (id, key) => {
    const current = readDesk(key)
    if (!current.pending?.receipt?.document_issue) return
    const next = { ...current, pending: {
      key: crypto.randomUUID(),
      body: { ...current.pending.body, resume_receipt_id: current.pending.receipt.receipt_id },
      ...(current.gastro ? { gastroRecovery: true } : {}),
      ...(current.pending.priceQuoteToken ? { priceQuoteToken: current.pending.priceQuoteToken } : {}),
    } }
    if (updateDesk(next, key)) showResult(await requestDeskReceipt(id, next.pending, next.gastro), key, next)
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
  customerDisplay.close()
  pickupDisplay.close()
  busy.value = true
  try { await security.lock() }
  catch { error.value = t('pos.lock_failed') }
  finally { busy.value = false }
}

async function switchOperator() {
  if (busy.value || refundBusy.value || pending.value || outbox.value.length) return
  customerDisplay.close()
  pickupDisplay.close()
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
            <h1 class="truncate text-sm font-bold sm:text-base" :aria-label="t('pos.title')">
              <span class="max-[370px]:hidden">{{ t('pos.title') }}</span>
              <span class="min-[371px]:hidden">{{ t('pos.title_short') }}</span>
            </h1>
            <p class="pos-station-label truncate text-xs text-neutral-600" :title="stationLabel">{{ stationLabel }}</p>
            <p v-if="!online" class="pos-header-offline truncate text-xs font-medium text-warning-800">
              {{ t(canQueueCash ? 'pos.offline_queue.cash_only' : 'pos.offline_queue.disconnected') }}
            </p>
            <p v-if="scanOutcome" class="pos-header-outcome truncate text-xs" :title="scanOutcome.text"
              :class="scanOutcome.tone === 'error' ? 'text-danger-700' : 'text-success-700'"
              :role="scanOutcome.tone === 'error' ? 'alert' : 'status'">{{ scanOutcome.text }}</p>
          </div>
        </div>
        <div v-if="!companyMismatch" class="flex max-w-full shrink-0 flex-wrap items-center justify-end gap-1.5 sm:gap-2">
          <button v-if="!kitchenOnly" type="button" class="pos-header-action" :aria-pressed="history === 'receipts'" :disabled="refundBusy"
            :title="t('pos.history_short')" @click="history = history === 'receipts' ? undefined : 'receipts'">
            <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clock" /></svg>
            <span class="max-[480px]:sr-only">{{ t('pos.history_short') }}</span>
          </button>
          <button v-if="canReturn" type="button" class="pos-header-action whitespace-nowrap" data-test="pos-refund"
            :aria-pressed="history === 'refund'" :disabled="refundBusy || (history !== 'refund' && refundBlocked)"
            :title="t(refundBlocked ? 'pos.returns.finish_sale' : 'pos.returns.title')" @click="history = history === 'refund' ? undefined : 'refund'">
            <svg class="size-5 shrink-0 max-[370px]:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
            {{ t('pos.returns.title') }}
          </button>
          <button v-if="!kitchenOnly && (canReadGastro || canReadKitchen)" type="button" class="pos-header-action"
            :disabled="cartLocked || checkout || !!pricing?.approval || scanJobs > 0 || !!desk.gastro" :aria-pressed="gastroOpen"
            :aria-label="t(canReadGastro ? 'pos.gastro.tables' : 'pos.gastro.kitchen')"
            :title="t(canReadGastro ? 'pos.gastro.tables' : 'pos.gastro.kitchen')" @click="gastroOpen = true">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path d="M4 5h16M4 10h16M7 10v10m10-10v10M4 5v5m16-5v5" />
            </svg>
          </button>
          <button v-if="fullscreenAvailable" type="button" class="pos-header-action pos-fullscreen"
            :aria-label="t(fullscreenActive ? 'pos.exit_fullscreen' : 'pos.fullscreen')" :title="t(fullscreenActive ? 'pos.exit_fullscreen' : 'pos.fullscreen')"
            @click="toggleFullscreen">
            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="fullscreenActive ? 'M9 3v6H3m12-6v6h6M3 15h6v6m12-6h-6v6' : 'M3 9V3h6m6 0h6v6M3 15v6h6m6 0h6v-6'" />
            </svg>
          </button>
          <button v-if="outbox.length" type="button" class="pos-header-action pos-header-outbox"
            :aria-label="t('pos.offline_queue.waiting', { count: outbox.length })" @click="outboxOpen = true">
            <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clock" /></svg>
            {{ outbox.length }}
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
      <p v-if="!kitchenOnly && (!canSell || (capabilities?.enabled && !canUseEet))" role="status" class="rounded-lg bg-warning-50 p-3 text-warning-800">{{ t('pos.permission') }}</p>

      <div v-if="!online || outbox.length || (!kitchenOnly && !history && stationNotReady)"
        class="pos-notice flex min-h-11 shrink-0 items-center justify-between gap-1 rounded-lg bg-warning-50 px-2 text-xs text-warning-800"
        :class="{ 'pos-notice-offline': !online || outbox.length }" role="status">
        <span v-if="!online" :title="t(canQueueCash ? 'pos.offline_queue.accept_cash' : 'pos.offline')">
          {{ t(canQueueCash ? 'pos.offline_queue.cash_only' : 'pos.offline_queue.disconnected') }}
        </span>
        <span v-else-if="stationNotReady">{{ deviceIssue || (linkedRegisterUnavailable ? t('pos.register_unavailable') : t('pos.register_choose')) }}</span>
        <button v-if="outbox.length" type="button" class="pos-header-action" @click="outboxOpen = true">{{ t('pos.offline_queue.waiting', { count: outbox.length }) }}</button>
        <button v-else-if="online && stationNotReady" type="button" class="pos-header-action" @click="stationOpen = true">{{ t('pos.station_settings') }}</button>
      </div>
      <PosPricePicker v-if="pricePicker" :key="supplierId" :company="supplierId" :lines="priceLines" :buyer="buyer?.value"
        :current-level="pricing?.quote.price_level_id" @select="applyPricing" @close="pricePicker = false" />
      <ConfirmDialog v-if="clearPriceConfirmation" :title="t('pos.pricing.clear')" :message="t('pos.pricing.clear_approval')"
        :confirm-label="t('pos.pricing.clear')" @confirm="clearPricing" @cancel="clearPriceConfirmation = false" />
      <PosOfflineQueue v-if="outboxOpen" :sales="outbox" :busy="outboxSyncing" :can-sync="!outboxBlocked && !pending"
        @sync="syncOutbox" @close="outboxOpen = false" />
      <PosShiftPanel v-if="shiftOpen && registerId" :key="`${supplierId}:${registerId}:${device?.id}`"
        :scope="{ supplierId, registerId, deviceId: device?.id }" :user-id="auth.user?.id ?? 0" :register="registers.find(item => item.id === registerId)?.name ?? registerName"
        :outbox-count="outbox.length" @close="shiftOpen = false" />
      <Modal v-if="stationOpen" :title="t('pos.station_settings')" width-class="max-w-lg" @close="stationOpen = false">
        <div class="space-y-4">
          <div v-if="!kitchenOnly && canReadReceipts" class="space-y-1">
            <label for="pos-receipt-paper" class="text-sm font-semibold">{{ t('pos.thermal.paper') }}</label>
            <select id="pos-receipt-paper" :value="receiptPaper" :class="[formInput, 'min-h-11']"
              aria-describedby="pos-receipt-paper-hint" @change="selectReceiptPaper">
              <option :value="58">{{ t('pos.thermal.paper_width', { width: 58 }) }}</option>
              <option :value="80">{{ t('pos.thermal.paper_width', { width: 80 }) }}</option>
            </select>
            <p id="pos-receipt-paper-hint" class="text-sm text-neutral-600">{{ t('pos.thermal.paper_hint') }}</p>
          </div>
          <div v-if="capabilities && (needsDevice || activeDevices.length)" class="space-y-2">
            <label for="pos-eet-device" class="text-sm font-semibold">{{ t('pos.device') }}</label>
            <select id="pos-eet-device" :value="device?.id ?? ''" :disabled="!activeDevices.length || cartLocked || checkout || !!pricing?.approval || scanJobs > 0"
              :class="[formInput, 'min-h-11']" @change="selectDevice">
              <option value="" disabled>{{ t('pos.device_choose') }}</option>
              <option v-for="entry in activeDevices" :key="entry.id" :value="entry.id">{{ deviceLabel(entry) }}</option>
            </select>
            <p v-if="device" class="break-words text-sm text-neutral-600" data-test="pos-eet-device-detail">{{ deviceUnitLabel(device) }}</p>
            <p v-if="device && profile !== 'standard'" class="text-sm font-semibold text-primary-700">
              {{ t(`eet.devices.pos_profiles.${profile}`) }}
            </p>
            <p v-if="!kitchenOnly && device?.stock_warehouse_name" class="break-words text-sm text-neutral-600" data-test="pos-stock-warehouse">
              {{ t('eet.devices.stock_warehouse') }} · {{ device.stock_warehouse_name }}
            </p>
            <p v-if="!kitchenOnly && device?.stock_warehouse_available === false" role="status" class="text-sm text-warning-800">
              {{ t('pos.warehouse_unavailable') }}
            </p>
            <p v-if="deviceIssue" role="status" class="text-sm text-warning-800">{{ deviceIssue }}</p>
          </div>
          <div v-if="!kitchenOnly && linkedRegister !== undefined" class="space-y-1">
            <p class="text-sm font-semibold">{{ t('pos.cash_register') }}</p>
            <p class="break-words text-sm">{{ registerName }}</p>
            <p v-if="linkedRegisterUnavailable" role="status" class="text-sm text-warning-800">{{ t('pos.register_unavailable') }}</p>
          </div>
          <label v-else-if="!kitchenOnly && registers.length" class="grid gap-1 text-sm font-semibold">{{ t('pos.cash_register') }}
            <select :value="registerId ?? ''" :disabled="cartLocked || checkout || !!pricing?.approval || scanJobs > 0" :class="[formInput, 'min-h-11']" @change="selectRegister">
              <option value="" disabled>{{ t('pos.register_choose') }}</option>
              <option v-for="register in registers" :key="register.id" :value="register.id">{{ register.name }}</option>
            </select>
          </label>
          <PosWeightedBarcodes v-if="canUseCatalog && canUseStock && !auth.isClientRole && auth.canWrite('stock.items.write')" :key="supplierId" :company="supplierId" />
          <label v-if="!kitchenOnly && device && linkedRegister && !linkedRegisterUnavailable" class="flex min-h-11 items-center gap-2 text-sm font-semibold">
            <input type="checkbox" class="size-4 accent-primary-600" :checked="offlineDeviceId === device.id"
              :disabled="!online || outbox.length > 0" @change="toggleOfflineCash" />
            <span>{{ t('pos.offline_queue.enable') }}</span>
          </label>
          <div v-if="canSell" class="space-y-2 border-t border-neutral-200 pt-3">
            <div class="flex flex-wrap gap-2">
              <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="openCustomerDisplay">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="M4 5h16v11H4zM8 20h8m-4-4v4" />
                </svg>
                {{ t(customerDisplayStatus === 'connected' ? 'pos.display_focus' : 'pos.display_open') }}
              </button>
              <button v-if="customerDisplayStatus !== 'closed' && customerDisplayStatus !== 'blocked'" type="button"
                :class="[btnOutline('neutral'), 'min-h-11']" @click="customerDisplay.close()">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="m6 6 12 12M18 6 6 18" />
                </svg>
                {{ t('pos.display_close') }}
              </button>
            </div>
            <p v-if="customerDisplayStatus === 'blocked'" role="alert" class="text-sm text-warning-800">{{ t('pos.display_blocked') }}</p>
            <p v-else-if="customerDisplayStatus === 'disconnected'" role="status" class="text-sm text-warning-800">{{ t('pos.display_disconnected') }}</p>
          </div>
          <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
            <button v-if="registerId && online && auth.canRead('cash')" type="button"
              :class="[btnOutline('neutral'), 'min-h-11']" @click="stationOpen = false; shiftOpen = true">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clock" /></svg>
              {{ t('pos.shift.title') }}
            </button>
            <button v-if="online && auth.canRead('invoices')" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
              @click="stationOpen = false; posSalesReportOpen = true">
              <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chart" /></svg>
              {{ t('pos.sales_report.title') }}
            </button>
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
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || refundBusy || !!pending || scanJobs > 0 || outbox.length > 0"
              :title="pending || outbox.length ? t('pos.pending_switch') : undefined" @click="switchOperator">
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
      <p v-if="kitchenOnly && !canReadKitchen" role="status" class="rounded-lg bg-warning-50 p-3 text-warning-800">{{ t('pos.kitchen_permission') }}</p>
      <PosGastro v-if="(gastroOpen || kitchenOnly) && (canReadGastro || canReadKitchen)" :key="`${supplierId}:${kitchenOnly}`"
        :supplier-id="supplierId" :draft="kitchenOnly || pricing ? [] : desk.lines" :station-view="kitchenOnly"
        :initial-panel="kitchenOnly ? 'kitchen' : gastroPanel" :initial-order-id="kitchenOnly ? undefined : gastroInitialOrder"
        :can-checkout="canSell" :can-read-tables="canReadGastro" :can-write-tables="auth.canWrite('pos.gastro')"
        :can-create-tables="auth.canWrite('pos.gastro.manage')" :can-read-kitchen="canReadKitchen" :can-write-kitchen="auth.canWrite('pos.kitchen')"
        :pickup-status="pickupDisplayStatus" @open-pickup="pickupDisplay.open()" @close-pickup="pickupDisplay.close()"
        @kitchen-ready="pickupDisplay.refresh(true)" @attached="removeGastroDraft" @checkout="beginGastroCheckout" @close="closeGastro" />
      <PosSalesReport v-if="posSalesReportOpen" :supplier-id="supplierId" :device-id="device?.id" @close="posSalesReportOpen = false" />
      <PosBuyerPicker v-if="buyerOpen" :selected="buyer" @close="buyerOpen = false"
        @select="selectBuyer" />
      <PosReceiptHistory v-if="!kitchenOnly && history" class="min-h-0 flex-1 overflow-y-auto" :key="storageKey" :supplier-id="supplierId" :storage-key="storageKey"
        :device-id="device?.id" :cash-register-id="registerId" :fixed-register="linkedRegister !== undefined"
        :can-return="canReturn" :can-return-cash="!linkedRegisterUnavailable && auth.canWrite('cash.document.write')"
        :registers="registers" :recent="desk.recent" :online="online" :receipt-paper="receiptPaper"
        :blocked="refundBlocked" :refund-mode="history === 'refund'"
        @busy="refundBusy = $event" @close="history = undefined"
        @open-local="selectedReceipt = $event; history = undefined" />

      <section v-if="!kitchenOnly && selectedReceipt && !history" class="overflow-y-auto rounded-xl border border-success-200 bg-surface p-4" aria-live="polite">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="font-semibold">{{ t(selectedReceipt.invoice?.is_consumer_sale ? 'pos.consumer_sale.saved' : 'pos.receipt_saved',
              { number: selectedReceipt.invoice?.number ?? selectedReceipt.receipt_id }) }}</h2>
            <div class="mt-1 flex flex-wrap items-center gap-2 text-sm text-neutral-600">
              <span>{{ t(selectedReceipt.states.money === 'settled' ? 'pos.paid' : 'pos.payment_confirmed') }}</span>
              <EetRecordBadge :status="receiptEetRecord" :empty-key="receiptEetDecision" />
            </div>
            <p v-for="part in selectedReceipt.payment.parts" :key="part.channel" class="text-sm text-neutral-600">
              {{ t('pos.channel.' + part.channel) }} {{ currency(Number(part.amount) * 100) }}
            </p>
            <p v-if="Number(selectedReceipt.payment.change_amount) > 0" class="text-sm font-semibold">{{ t('pos.change', { amount: currency(Number(selectedReceipt.payment.change_amount) * 100) }) }}</p>
            <p v-if="selectedReceipt.payment.staff_cash_tip" class="mt-1 text-sm text-neutral-600">
              {{ t('pos.staff_cash_tip.recorded', { amount: currency(Number(selectedReceipt.payment.staff_cash_tip) * 100) }) }}
            </p>
            <p v-for="warning in selectedReceipt.warnings" :key="warning.message" class="text-sm text-warning-800">{{ warning.message }}</p>
          </div>
          <div class="flex flex-wrap gap-2">
            <PosReceiptPrintLinks v-if="selectedReceipt.invoice && canReadReceipts && online"
              :supplier-id="supplierId" :invoice-id="selectedReceipt.invoice.id" :paper="receiptPaper"
              :thermal="selectedReceipt.states.document === 'paid'" />
            <a v-if="selectedReceipt.public_receipt_url" :href="selectedReceipt.public_receipt_url" target="_blank" rel="noopener" :class="[btnOutline('neutral'), 'min-h-11']">{{ t('pos.public_receipt') }}</a>
            <button v-if="receiptWithRemainder?.receiptId === selectedReceipt.receipt_id && canReadGastro" type="button"
              :class="[btnOutline('primary'), 'min-h-11']" @click="openGastroOrder(receiptWithRemainder.orderId)">
              {{ t('pos.gastro.checkout_remaining') }}
            </button>
            <button type="button" :class="[btnFilled('primary'), 'min-h-11']" @click="selectedReceipt = null">{{ t('pos.new_sale') }}</button>
          </div>
        </div>
      </section>

      <div v-if="!kitchenOnly && (!loading || capabilities)" v-show="!history && !selectedReceipt" class="pos-stage min-h-0 min-w-0 flex-1" :class="{ 'pos-stage-payment': checkout || pending, 'pos-stage-gastro': desk.gastro }">
        <section v-if="!desk.gastro" :class="['pos-entry pos-panel', { 'is-mobile-hidden': section === 'cart' || pending }]" :aria-label="t('pos.entry')">
          <form v-if="canUseCatalog" class="pos-scan flex min-w-0 items-center gap-2" @submit.prevent="submitScan">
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
              <button v-for="item in scanAlternatives[0].items" :key="item.product.key" type="button" :class="[btnOutline('primary'), 'min-h-11 whitespace-normal']"
                @click="resolveScan(item)">{{ item.product.description }} · {{ formatUnitPrice(unitPriceForSale(item.product), 'CZK', locale) }}</button>
              <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="resolveScan()">{{ t('common.cancel') }}</button>
            </div>
          </div>
          <div v-if="canUseCatalog" class="pos-modes grid shrink-0 grid-cols-2 gap-1" role="group" :aria-label="t('pos.entry')">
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
          <PosCatalog v-if="canUseCatalog && supplierId && canSell && !loading" v-show="salesView === 'catalog'" :active="salesView === 'catalog'"
            :supplier-id="supplierId" :is-vat-payer="Boolean(supplier?.is_vat_payer)" :vat-rates="vatRates"
            :source="canUseStock ? 'stock' : supplier?.stock_enabled === true ? null : 'priceList'"
            :disabled="saleCardControlsLocked || !canSell" @add="add" />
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
          <div v-if="desk.gastro" class="flex shrink-0 flex-wrap items-center justify-between gap-2 rounded-lg bg-primary-50 p-2 text-sm text-primary-800">
            <span class="min-w-0 break-words font-semibold">{{ desk.gastro.tableLabel }}</span>
            <button v-if="!desk.gastro.loaded" type="button" :class="[btnOutline('primary'), 'min-h-11']"
              :disabled="busy || !online" @click="retryGastroReservation">{{ t('pos.retry') }}</button>
            <button v-if="!pending && !checkout" type="button" :class="[btnOutline('neutral'), 'min-h-11 whitespace-normal']"
              :disabled="busy || !online" @click="releaseGastroCheckout">{{ t('pos.gastro.release_payment') }}</button>
          </div>
          <div v-if="pending" class="min-h-0 flex-1 space-y-3 overflow-y-auto p-3" aria-live="polite">
            <template v-if="terminalPending">
              <h3 class="font-semibold">{{ t('pos.terminal.waiting') }}</h3>
              <p class="text-sm text-neutral-700">{{ t(terminalPending.status === 'unknown' ? 'pos.terminal.unknown' : 'pos.terminal.check_hint') }}</p>
              <p v-if="terminalPending.transactionId" class="text-xs tabular-nums text-neutral-600">{{ terminalPending.transactionId }}</p>
              <form v-if="terminalPending.status === 'unknown' || terminalPending.status === 'starting'"
                class="grid min-w-0 gap-2" @submit.prevent="verifyTerminal(recoveryTransaction.trim() || undefined)">
                <label class="grid gap-1 text-sm font-medium">
                  {{ t('pos.terminal.transaction_id') }}
                  <input v-model="recoveryTransaction" maxlength="64" :class="[formInput, 'min-h-11']" autocomplete="off" />
                </label>
                <button type="submit" :class="[btnOutline('primary'), 'min-h-11 justify-self-start']"
                  :disabled="busy || !online || (!!recoveryTransaction && !terminalRefPattern.test(recoveryTransaction.trim()))">
                  {{ t('pos.terminal.check') }}
                </button>
              </form>
              <form v-else-if="terminalPending.requiresPaymentTime" class="grid min-w-0 gap-2"
                @submit.prevent="verifyTerminal(undefined, recoveryTimestamp)">
                <label class="grid min-w-0 gap-1 text-sm font-semibold">
                  {{ t('pos.terminal.capture_time') }}
                  <input v-model="recoveryPaymentTime" type="datetime-local" step="1" required
                    :class="[formInput, 'min-h-11 min-w-0']" />
                </label>
                <p class="text-sm text-neutral-600">{{ t('pos.terminal.capture_time_hint') }}</p>
                <button type="submit" :class="[btnOutline('primary'), 'min-h-11 justify-self-start']"
                  :disabled="busy || !online || !recoveryTimestamp">{{ t('pos.terminal.check') }}</button>
              </form>
              <button v-else type="button" :class="[btnOutline('primary'), 'min-h-11']" :disabled="busy || !online" @click="verifyTerminal()">
                {{ t('pos.terminal.check') }}
              </button>
            </template>
            <template v-else-if="qr?.status === 'initiated'">
              <h3 class="font-semibold">{{ t('pos.qr_pending') }}</h3>
              <img v-if="qr.qr?.image_data_uri" :src="qr.qr.image_data_uri" :alt="t('pos.qr')" class="mx-auto w-52 max-w-full rounded-lg bg-white p-2" />
              <p v-if="qr.bank_credit_found" role="status" class="rounded-lg bg-success-50 p-2 text-sm text-success-800">{{ t('pos.qr_bank_credit_found') }}</p>
              <p v-else class="text-sm text-neutral-600">{{ t('pos.qr_confirm_hint') }}</p>
              <div class="flex flex-wrap gap-2">
                <button type="button" :disabled="busy || !online || pending.qrOperation === 'cancel'" :class="[btnFilled('primary'), 'min-h-12']" @click="resolveQr('confirm')">{{ t('pos.confirm_qr') }}</button>
                <button type="button" :disabled="busy || !online || qr.bank_credit_found || !capabilities?.mobile_receipt_cancel || pending.qrOperation === 'confirm'" :class="[btnOutline('danger'), 'min-h-12']" @click="resolveQr('cancel')">{{ t('pos.cancel_qr') }}</button>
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
              <li v-for="line in pricedRows" :id="`pos-line-${line.key}`" :key="line.key"
                class="min-w-0 rounded px-1.5 py-2" :class="{ 'bg-primary-50': recentLine?.id === line.key }">
                <div class="flex items-start justify-between gap-2">
                  <span class="min-w-0 break-words text-sm font-semibold">{{ line.description }}</span>
                  <strong class="shrink-0 text-sm tabular-nums">{{ currency(lineCents(line)) }}</strong>
                </div>
                <div v-if="!desk.gastro && !pricing?.approval" class="mt-1 flex flex-wrap items-center gap-1.5">
                  <button type="button" class="pos-step" :aria-label="t('pos.decrease', { item: line.description })" @click="changeQuantity(line, -1, true)">−</button>
                  <input :value="line.quantity" inputmode="decimal" class="pos-control w-16 text-center" :aria-label="t('pos.quantity', { item: line.description })"
                    @change="setQuantity(line, $event)" />
                  <button type="button" class="pos-step" :aria-label="t('pos.increase', { item: line.description })" @click="changeQuantity(line, 1, true)">+</button>
                  <span class="text-xs tabular-nums text-neutral-600">
                    <del v-if="line.listUnitPrice != null && Number(line.listUnitPrice) !== Number(unitPriceForSale(line))"
                      class="me-1" :aria-label="t('pos.pricing.list_price')">{{ formatUnitPrice(line.listUnitPrice, 'CZK', locale) }}</del>
                    {{ formatUnitPrice(unitPriceForSale(line), 'CZK', locale) }} / {{ line.unit }}
                  </span>
                  <button type="button" class="pos-step ms-auto text-danger-700" :aria-label="t('pos.remove', { item: line.description })" @click="changeQuantity(line, 0)">
                    <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                  </button>
                </div>
              </li>
            </ul>
            <div v-if="!desk.gastro && (desk.lines.length || desk.parked.length)" class="flex max-h-24 shrink-0 flex-wrap gap-1 overflow-y-auto">
              <button v-if="canChoosePricing && desk.lines.length && !pricing?.approval" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
                :disabled="!online || priceLines.length !== desk.lines.length" @click="pricePicker = true">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.tag" /></svg>
                {{ t('pos.pricing.title') }}
              </button>
              <button v-if="desk.lines.length && !pricing" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="desk.parked.length >= 12" @click="park">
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
                <button v-for="method in visiblePaymentMethods" :key="method.id" type="button"
                  class="pos-method min-w-0" :data-method="method.id" :aria-pressed="channel === method.id"
                  :disabled="!channelAllowed(method.id)" @click="channel = method.id">
                  <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="method.icon" /></svg>
                  {{ t('pos.channel.' + method.id) }}
                </button>
              </div>
                            <div v-if="pricing?.approval && !pricingApproved" class="space-y-2 rounded-lg bg-warning-50 p-3 text-sm text-warning-800">
                <p>{{ t('pos.pricing.expired') }}</p>
                <button v-if="!pricePaymentRecovery" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
                  @click="pricePaymentRecovery = true">{{ t('pos.pricing.recover_paid') }}</button>
                <label v-else class="grid gap-1">
                  {{ t('pos.pricing.paid_time') }}
                  <input v-model="pricePaidWhen" type="datetime-local" step="1" :class="[formInput, 'min-h-11']" />
                </label>
              </div>
              <p v-if="pricing && !pricing.approval" class="rounded-lg bg-accent-50 p-3 text-sm text-[var(--pos-accent-text)]">
                {{ t('pos.pricing.preview_only') }}
              </p>
              <template v-else-if="channel === 'cash' && (!pricing || pricingPayment)">
                <div v-if="splitActive" class="grid grid-cols-2 items-end gap-2">
                  <label class="grid min-w-0 gap-1 text-xs font-semibold">{{ t('pos.split.card_part') }}
                    <input v-model="cardPart" :class="[formInput, 'min-h-11 text-base tabular-nums']" inputmode="decimal"
                      :aria-invalid="cardPart !== '' && (cardPartCents === null || cardPartCents <= 0 || cashDue === 0)" />
                  </label>
                  <p class="min-w-0 rounded-lg bg-success-50 px-2 py-2 text-sm font-bold tabular-nums text-success-800">
                    {{ t('pos.split.cash_part', { amount: currency(cashDue) }) }}
                  </p>
                  <p class="col-span-2 text-xs text-neutral-600">{{ t('pos.split.verify_card') }}</p>
                </div>
                <div class="grid grid-cols-2 items-end gap-2">
                  <label class="grid min-w-0 gap-1 text-xs font-semibold">{{ t('pos.received') }}
                    <input v-model="received" :class="[formInput, 'min-h-11 text-base tabular-nums']" inputmode="decimal" :placeholder="(cashDue / 100).toFixed(2)" />
                  </label>
                  <p class="min-w-0 rounded-lg bg-success-50 px-2 py-2 text-sm font-bold tabular-nums text-success-800">{{ t('pos.change', { amount: currency(change) }) }}</p>
                </div>
                <div class="flex flex-wrap gap-1.5">
                  <button type="button" class="pos-cash-chip" @click="received = ''">{{ t('pos.exact_cash') }}</button>
                  <button v-for="amount in splitActive ? [] : cashSuggestions" :key="amount" type="button" class="pos-cash-chip"
                    @click="received = String(amount / 100)">{{ currency(amount) }}</button>
                  <button type="button" class="pos-cash-chip" :aria-label="t('pos.cash_keypad')" :aria-pressed="cashPad" @click="cashPad = !cashPad">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.keyboard" /></svg>
                  </button>
                </div>
                <div class="flex flex-wrap items-start gap-1.5">
                  <PosStaffCashTip v-model="staffCashTip" :disabled="busy" />
                  <button v-if="!pricing && !consumerSale && (online || splitPayment)" type="button" class="pos-cash-chip"
                    :aria-label="t('pos.split.toggle')" :aria-pressed="splitPayment" :disabled="!online"
                    @click="splitPayment = !splitPayment">{{ t('pos.split.short') }}</button>
                </div>
              </template>
              <template v-else-if="channel === 'card_terminal' && (!pricing || pricingPayment)">
                <label v-if="terminalAvailable && !desk.gastro && !pricing" class="flex min-h-11 items-center gap-2 rounded-lg bg-accent-50 p-2 text-sm font-semibold text-[var(--pos-accent-text)]">
                  <input v-model="useTerminal" type="checkbox" class="size-4 shrink-0 accent-primary-600" />
                  {{ t('pos.terminal.use_comgate') }}
                </label>
                <p v-if="!terminalCheckout" class="rounded-lg bg-accent-50 p-3 text-sm text-[var(--pos-accent-text)]">{{ t(pricedRecoveryTime !== undefined ? 'pos.pricing.recover_confirmation' : 'pos.card_hint') }}</p>
              </template>
              <p v-else-if="channel === 'stored_value'" class="rounded-lg bg-neutral-50 p-3 text-sm text-neutral-700">{{ t('pos.voucher_hint') }}</p>
            </template>
          </div>
          <p v-if="!pending && stockWarehouseUnavailable" role="status" class="rounded-lg bg-warning-50 p-2 text-sm text-warning-800">
            {{ t('pos.warehouse_unavailable') }}
          </p>
          <p v-else-if="!pending && !online && !offlineStockAllowed" role="status" class="rounded-lg bg-warning-50 p-2 text-sm text-warning-800">
            {{ t('pos.warehouse_offline_unverified') }}
          </p>
          <div v-if="!pending && pricing" class="flex shrink-0 flex-wrap items-center justify-between gap-2 rounded-lg bg-primary-50 px-2 py-1 text-sm text-primary-800">
            <span class="min-w-0 break-words font-semibold">
              {{ pricing.quote.campaign_name || pricing.quote.price_level_name }}
              <template v-if="pricing.buyerLabel"> · {{ pricing.buyerLabel }}</template>
              <template v-else-if="pricing.approval?.consumer_sale"> · {{ t('pos.consumer_sale.title') }}</template>
            </span>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy"
              @click="pricing.approval ? clearPriceConfirmation = true : clearPricing()">{{ t('pos.pricing.clear') }}</button>
          </div>
          <div v-if="!pending && overSimplifiedLimit && !pricing?.approval" class="shrink-0 rounded-lg bg-warning-50 p-2 text-xs text-warning-800">
            <div class="flex flex-wrap items-center justify-between gap-1">
              <p v-if="!consumerSale" role="status" class="min-w-0 break-words">{{ buyer?.label ?? t(canConfirmConsumerSale ? 'pos.consumer_sale.choose'
                : online && !desk.gastro && auth.canRead('clients') ? 'pos.buyer.required' : 'pos.over_limit') }}</p>
              <button v-if="online && !desk.gastro && auth.canRead('clients')" type="button" class="pos-header-action"
                @click="buyerOpen = true">{{ t('pos.buyer.choose') }}</button>
            </div>
            <label v-if="canConfirmConsumerSale" class="flex min-h-11 items-center gap-2 p-1.5">
              <input id="pos-consumer-sale" v-model="consumerSaleConfirmed" type="checkbox" class="size-4 shrink-0 accent-primary-600" />
              <span>
                <span class="block font-semibold">{{ t('pos.consumer_sale.confirm') }}</span>
                <span class="block">{{ t('pos.consumer_sale.hint') }}</span>
              </span>
            </label>
            <p v-else-if="consumerSaleAvailable && !consumerSaleHasNamedItems" class="mt-1">{{ t('pos.consumer_sale.items_required') }}</p>
          </div>
          <div v-if="!pending" class="pos-total shrink-0">
            <div class="flex min-w-0 items-center justify-between gap-2">
              <span class="text-xs font-semibold">{{ t('pos.total') }}</span>
              <strong class="truncate text-2xl font-bold tabular-nums sm:text-3xl">{{ currency(checkout ? payable : subtotal) }}</strong>
            </div>
            <button v-if="checkout" type="button" class="pos-confirm mt-2 w-full" :disabled="busy || checkoutBlocked || needsBuyer || (pricing && !pricingPayment ? !!pricing.approval : !validPayment)" @click="submit">
              <svg class="size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="channel === 'qr_in_person' ? ICONS.qr : ICONS.check" /></svg>
              {{ t(pricing && !pricingPayment ? 'pos.pricing.authorize' : terminalCheckout ? 'pos.terminal.start' : !online && channel === 'cash'
                ? 'pos.offline_queue.save_payment' : channel === 'qr_in_person' ? 'pos.generate_qr' : 'pos.confirm_sale') }}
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
      <div v-if="!kitchenOnly && !history && !selectedReceipt && section === 'catalog' && !pending" class="pos-dock grid shrink-0 grid-cols-[1fr_auto] items-stretch gap-2 min-[760px]:hidden">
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

.pos-controls { overscroll-behavior: contain; }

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
.pos-header-outcome, .pos-header-offline, .pos-header .pos-header-outbox { display: none; }
.pos-modes { border-radius: .65rem; background: var(--color-neutral-100); padding: .18rem; }
.pos-mode { border-color: transparent; color: var(--color-neutral-700); }
.pos-mode[aria-pressed="true"] { border-color: var(--color-primary-200); background: var(--color-primary-50); color: var(--color-primary-800); }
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
.pos-stage-gastro { grid-template-columns: minmax(0, 1fr); }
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
  .pos-notice-offline { display: none; }
  .pos-header-offline { display: block; }
  .pos-header .pos-header-outbox { display: inline-flex; }
  .pos-header:has(.pos-header-offline) :is(.pos-station-label, .pos-header-outcome) { display: none; }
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
