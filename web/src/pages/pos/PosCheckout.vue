<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AppBrand from '@/components/layout/AppBrand.vue'
import EetRecordBadge from '@/components/eet/EetRecordBadge.vue'
import PosReceiptHistory from './PosReceiptHistory.vue'
import PosStaffCashTip from './PosStaffCashTip.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { apiErrorMessage } from '@/api/errors'
import { posApi, type PosCapabilities, type PosChannel, type PosReceipt } from '@/api/pos'
import type { CashRegister } from '@/api/cash'
import type { VatRate } from '@/api/codebooks'
import type { EetRecordStatus } from '@/api/eet'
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
const manual = ref(false)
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
const manualVat = ref(0)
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
  desk.value.deviceId, capabilities.value?.default_device_id ?? null))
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
  if (route.query.device_id !== undefined || (capabilities.value.enabled && desk.value.deviceId !== undefined)) {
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
const checkoutBlocked = computed(() => connectionBlocked.value || (needsDevice.value && !device.value))
const overLimit = computed(() => subtotal.value > receiptLimitCents || payable.value > receiptLimitCents)
const validPayment = computed(() => payable.value > 0 && !overLimit.value && channelAllowed(channel.value)
  && (channel.value !== 'cash' || (!!registerId.value && cashReceived.value !== null
    && cashReceived.value >= payable.value && staffCashTipCents.value !== null)))
const vatChoices = computed(() => supplier.value?.is_vat_payer
  ? [...new Set(vatRates.value.filter(rate => !rate.is_reverse_charge).map(rate => rate.rate_percent))] : [0])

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
  if (!navigator.locks) { error.value = t('pos.lock_unavailable'); return }
  try {
    await navigator.locks.request(key, () => {
      if (key !== storageKey.value) return
      const current = readDesk(key)
      const next = current.pending ? null : edit(current)
      if (next) updateDesk(next, key)
      else desk.value = current
    })
  } catch {
    if (key === storageKey.value) error.value = t('pos.storage_error')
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
      : (await posApi.priceList(id, query)).flatMap(item => {
          const price = item.base_currency_code === 'CZK' ? item.base_unit_price
            : item.prices.find(entry => entry.currency_code === 'CZK' && !entry.archived)?.unit_price
          if (price == null) return []
          const vatRate = supplier.value?.is_vat_payer ? item.vat_rate_percent : 0
          return [{ key: `price:${item.id}`, code: item.code, description: item.name,
            unit: item.unit, vatRate, unitCents: grossUnitCents(price, vatRate, item.prices_include_vat) }]
        })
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
})
onUnmounted(() => {
  window.removeEventListener('storage', syncStorage)
  window.removeEventListener('online', syncOnline)
  window.removeEventListener('offline', syncOnline)
})

function add(product: PosProduct) {
  if (cartLocked.value || !canSell.value) return
  void editDesk(current => {
    const existing = current.lines.find(line => line.sourceKey === product.key && line.unitCents === product.unitCents)
    if (existing) return withQuantity(current, existing.key, existing.quantity + 1)
    if (current.lines.length >= maxLines) { error.value = t('pos.line_limit'); return null }
    return { ...current, lines: [...current.lines, { ...product, sourceKey: product.key, key: crypto.randomUUID(), quantity: 1 }] }
  })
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

async function scan() {
  const code = search.value.trim()
  if (!code || busy.value || cartLocked.value) return
  if (canUseStock.value && catalogSource.value === 'stock') {
    try {
      const id = supplierId.value
      const matches = await posApi.scan(id, code)
      if (id !== supplierId.value || search.value.trim() !== code) return
      if (matches.length === 1) {
        const product = stockProduct(matches[0])
        if (product && product.unitCents > 0) { add(product); search.value = ''; return }
        error.value = t('pos.unsupported_item')
        return
      }
    } catch (issue) { error.value = apiErrorMessage(issue, t('pos.catalog_error')); return }
  } else {
    const exact = products.value.find(product => product.code.toLowerCase() === code.toLowerCase())
    if (exact) { add(exact); search.value = ''; return }
  }
  await loadProducts()
}

function addManual() {
  const unitCents = moneyInput(manualPrice.value)
  if (!manualName.value.trim() || !unitCents || !vatChoices.value.includes(manualVat.value)) return
  add({ key: crypto.randomUUID(), code: '', description: manualName.value.trim(), unit: 'ks',
    unitCents, vatRate: manualVat.value })
  manual.value = false
  manualName.value = ''
  manualPrice.value = ''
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
  if (!selected || cartLocked.value || checkout.value) return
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

function openCheckout() {
  if (checkoutBlocked.value || cartLocked.value || !desk.value.lines.length) return
  channel.value = channelAllowed('cash') ? 'cash' : 'card_terminal'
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

function startManual() {
  manualVat.value = vatRates.value.find(rate => rate.is_default && vatChoices.value.includes(rate.rate_percent))?.rate_percent
    ?? vatChoices.value[0] ?? 0
  manual.value = !manual.value
}
</script>

<template>
  <div class="pos-shell flex min-h-dvh flex-col bg-neutral-50 text-neutral-800">
    <header class="border-b border-neutral-200 bg-surface">
      <div class="mx-auto flex max-w-[100rem] flex-wrap items-center justify-between gap-2 px-4 py-2 sm:px-6">
        <div class="flex min-w-0 items-center gap-3">
          <RouterLink to="/invoices" :title="t('pos.back')" :aria-label="t('pos.back')" class="flex min-h-11 shrink-0 items-center gap-1.5">
            <AppBrand text-class="hidden min-[480px]:inline" />
          </RouterLink>
          <div class="min-w-0 border-l border-neutral-200 pl-3">
            <h1 class="text-lg font-semibold">{{ t('pos.title') }}</h1>
            <p class="truncate text-xs text-neutral-600">{{ supplier?.company_name }}</p>
          </div>
        </div>
        <div v-if="!companyMismatch" class="flex flex-wrap items-center gap-2">
          <span v-if="!online" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" role="status">{{ t('pos.offline') }}</span>
          <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :aria-pressed="history" :disabled="busy || refundBusy" @click="history = !history">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clock" /></svg>
            {{ t('pos.history_short') }}
          </button>
          <button v-if="canLock" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || refundBusy" @click="lockCheckout">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.lock" /></svg>
            {{ t('pos.lock') }}
          </button>
          <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || refundBusy || !!pending"
            :title="pending ? t('pos.pending_switch') : undefined" @click="switchOperator">
            {{ t('pos.switch_operator') }}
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
    <main v-else class="mx-auto flex w-full max-w-[100rem] flex-1 flex-col gap-3 px-3 py-4 sm:px-6">
      <div v-if="error" role="alert" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">
        {{ error }}
        <button v-if="!capabilities" type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="initialize">{{ t('pos.retry') }}</button>
      </div>
      <p v-if="message" role="status" class="rounded-lg border border-success-200 bg-success-50 p-3 text-success-800">{{ message }}</p>
      <p v-if="!canSell || (capabilities?.enabled && !canUseEet)" role="status" class="rounded-lg bg-warning-50 p-3 text-warning-800">{{ t('pos.permission') }}</p>

      <PosReceiptHistory v-if="history" :key="storageKey" :supplier-id="supplierId" :storage-key="storageKey"
        :device-id="device?.id" :cash-register-id="registerId" :fixed-register="linkedRegister !== undefined"
        :can-return="canReturn" :can-return-cash="!linkedRegisterUnavailable && auth.canWrite('cash.document.write')"
        :registers="registers" :recent="desk.recent" :online="online"
        :blocked="cartLocked || checkout"
        @busy="refundBusy = $event" @close="history = false"
        @open-local="selectedReceipt = $event; history = false" />

      <section v-if="selectedReceipt && !history" class="rounded-xl border border-success-200 bg-surface p-4" aria-live="polite">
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

      <div v-show="!history" class="grid min-w-0 gap-4 min-[900px]:grid-cols-[minmax(0,1.35fr)_minmax(21rem,1fr)]">
        <section :class="['min-w-0 space-y-3', section === 'cart' || pending ? 'hidden min-[900px]:block' : '']" :aria-label="t('pos.catalog')">
          <div class="rounded-xl border border-neutral-200 bg-surface p-3 sm:p-4">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
              <h2 class="font-semibold">{{ t('pos.catalog') }}</h2>
              <button type="button" :class="[btnOutline('primary'), 'min-h-11']" :disabled="cartLocked || !canSell" @click="startManual">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
                {{ t('pos.manual') }}
              </button>
            </div>
            <form v-if="manual" class="mb-3 grid grid-cols-2 gap-2 rounded-lg bg-neutral-50 p-3 sm:grid-cols-[2fr_1fr_1fr_auto]" @submit.prevent="addManual">
              <label class="col-span-2 grid gap-1 text-sm sm:col-span-1">{{ t('pos.item_name') }}
                <input v-model="manualName" required maxlength="500" class="pos-control" />
              </label>
              <label class="grid gap-1 text-sm">{{ t('pos.item_price') }}
                <input v-model="manualPrice" required inputmode="decimal" class="pos-control" />
              </label>
              <label class="grid gap-1 text-sm">{{ t('pos.vat') }}
                <select v-model.number="manualVat" class="pos-control">
                  <option v-for="rate in vatChoices" :key="rate" :value="rate">{{ rate }} %</option>
                </select>
              </label>
              <button type="submit" :disabled="!manualName.trim() || !moneyInput(manualPrice)" :class="[btnFilled('primary'), 'col-span-2 min-h-11 self-end sm:col-span-1']">{{ t('pos.add') }}</button>
            </form>
            <form class="flex gap-2" role="search" @submit.prevent="scan">
              <input v-model="search" type="search" :aria-label="t('pos.search')" :placeholder="t('pos.search')" autocomplete="off" class="pos-control min-w-0 flex-1" />
              <button type="submit" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 px-2']" :aria-label="t('pos.find')">
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
              </button>
            </form>
            <div v-if="canUseStock" class="mt-2 flex flex-wrap gap-2">
              <button v-for="source in (['stock', 'priceList'] as const)" :key="source" type="button" :aria-pressed="catalogSource === source"
                :class="[btnOutline(catalogSource === source ? 'primary' : 'neutral'), 'min-h-11']" @click="catalogSource = source">
                {{ t('pos.' + source) }}
              </button>
            </div>
          </div>
          <p v-if="catalogError" role="alert" class="text-sm text-danger-700">{{ catalogError }}</p>
          <p v-else-if="loading || searchLoading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
          <p v-else-if="!products.length" class="text-sm text-neutral-600">{{ t('pos.no_products') }}</p>
          <div v-else class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4">
            <button v-for="product in products" :key="product.key" type="button" :disabled="cartLocked || !canSell"
              class="flex min-h-24 min-w-0 flex-col items-start justify-between gap-2 rounded-lg border border-neutral-200 bg-surface p-3 text-left hover:border-primary-300 hover:bg-primary-50 active:bg-primary-100 disabled:opacity-60"
              @click="add(product)">
              <span class="w-full break-words text-sm font-medium leading-snug">{{ product.description }}</span>
              <span class="flex w-full flex-wrap items-baseline justify-between gap-x-2 gap-y-1">
                <strong class="text-sm tabular-nums text-primary-700">{{ currency(product.unitCents) }}</strong>
                <span v-if="product.code" class="max-w-full truncate text-xs text-neutral-500" :title="product.code">{{ product.code }}</span>
              </span>
            </button>
          </div>
        </section>

        <section :class="['min-w-0 self-start rounded-xl border border-neutral-200 bg-surface min-[900px]:sticky min-[900px]:top-4', section === 'catalog' && !pending ? 'hidden min-[900px]:block' : '']" :aria-label="t('pos.cart')">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-200 p-3 sm:px-4">
            <h2 class="font-semibold">{{ t('pos.cart') }}</h2>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-[900px]:hidden']" :disabled="cartLocked" @click="section = 'catalog'">{{ t('pos.catalog') }}</button>
          </div>
          <div v-if="pending" class="space-y-3 p-4" aria-live="polite">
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
          <template v-else>
            <div class="space-y-3 p-3 sm:p-4">
              <div v-if="!checkout && capabilities && (needsDevice || activeDevices.length || registers.length)"
                class="space-y-2 border-b border-neutral-200 pb-3">
                <div v-if="needsDevice || activeDevices.length" class="space-y-1">
                  <div class="flex flex-wrap items-center justify-between gap-x-2">
                    <label for="pos-eet-device" class="text-xs font-medium text-neutral-700">{{ t('pos.device') }}</label>
                    <a v-if="canOpenEetSettings" :href="eetSettingsHref" target="_blank" rel="noopener"
                      class="inline-flex min-h-11 items-center text-sm text-primary-700 hover:underline">{{ t('pos.device_settings') }}</a>
                  </div>
                  <select id="pos-eet-device" :value="device?.id ?? ''" :disabled="!activeDevices.length" class="pos-control min-w-0 w-full"
                    :aria-describedby="deviceIssue ? 'pos-eet-device-issue' : undefined" @change="selectDevice">
                    <option value="" disabled>{{ t('pos.device_choose') }}</option>
                    <option v-for="entry in activeDevices" :key="entry.id" :value="entry.id">{{ deviceLabel(entry) }}</option>
                  </select>
                  <p v-if="device" class="break-words text-xs text-neutral-600" data-test="pos-eet-device-detail">{{ deviceUnitLabel(device) }}</p>
                  <p v-if="deviceIssue" id="pos-eet-device-issue" role="status" class="text-sm text-warning-800">{{ deviceIssue }}</p>
                </div>
                <div v-if="linkedRegister !== undefined" class="break-words text-sm text-neutral-700">
                  <span class="font-medium">{{ t('pos.cash_register') }}</span> · {{ registerName }}
                  <p v-if="linkedRegisterUnavailable" role="status" class="mt-1 text-warning-800">{{ t('pos.register_unavailable') }}</p>
                </div>
                <label v-else-if="registers.length" class="grid gap-1 text-xs font-medium text-neutral-700">{{ t('pos.cash_register') }}
                  <select :value="registerId ?? ''" class="pos-control min-w-0 w-full" @change="selectRegister">
                    <option value="" disabled>{{ t('pos.register_choose') }}</option>
                    <option v-for="register in registers" :key="register.id" :value="register.id">{{ register.name }}</option>
                  </select>
                </label>
              </div>
              <p v-if="!desk.lines.length" class="py-3 text-sm text-neutral-600">{{ t('pos.empty_cart') }}</p>
              <ul v-else class="max-h-[45dvh] divide-y divide-neutral-200 overflow-y-auto">
                <li v-for="line in desk.lines" :key="line.key" class="py-2">
                  <div class="flex justify-between gap-3">
                    <span class="min-w-0 break-words text-sm font-medium">{{ line.description }}</span>
                    <strong class="shrink-0 text-sm tabular-nums">{{ currency(lineCents(line)) }}</strong>
                  </div>
                  <div class="mt-1 flex flex-wrap items-center gap-2">
                    <button type="button" class="pos-step" :disabled="checkout" :aria-label="t('pos.decrease', { item: line.description })" @click="changeQuantity(line, -1, true)">−</button>
                    <input :value="line.quantity" inputmode="decimal" class="pos-control w-20 text-center" :disabled="checkout" :aria-label="t('pos.quantity', { item: line.description })"
                      @change="setQuantity(line, $event)" />
                    <button type="button" class="pos-step" :disabled="checkout" :aria-label="t('pos.increase', { item: line.description })" @click="changeQuantity(line, 1, true)">+</button>
                    <span class="text-xs tabular-nums text-neutral-600">{{ currency(line.unitCents) }} / {{ line.unit }}</span>
                    <button type="button" class="pos-step ml-auto text-danger-700" :disabled="checkout" :aria-label="t('pos.remove', { item: line.description })" @click="changeQuantity(line, 0)">
                      <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                    </button>
                  </div>
                </li>
              </ul>
              <div v-if="!checkout && (desk.lines.length || desk.parked.length)" class="flex flex-wrap gap-2">
                <button v-if="desk.lines.length" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="desk.parked.length >= 12" @click="park">{{ t('pos.park') }}</button>
                <button v-for="(parked, i) in desk.parked" :key="parked.id" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="desk.lines.length > 0" @click="restore(parked.id)">
                  {{ t('pos.parked', { number: i + 1, total: currency(parked.lines.reduce((sum, line) => sum + lineCents(line), 0)) }) }}
                </button>
              </div>
              <div v-if="checkout" class="space-y-3 border-t border-neutral-200 pt-3">
                <div class="grid grid-cols-2 gap-2">
                  <button v-for="method in (['cash', 'card_terminal', 'qr_in_person', 'stored_value'] as const)" :key="method" type="button"
                    :class="[btnOutline(channel === method ? 'primary' : 'neutral'), 'min-h-12 w-full whitespace-normal', channel === method ? 'bg-primary-50' : '']" :aria-pressed="channel === method"
                    :disabled="!channelAllowed(method)" @click="channel = method">
                    {{ t('pos.channel.' + method) }}
                  </button>
                </div>
                <div v-if="channel === 'cash'" class="grid gap-2 sm:grid-cols-2">
                  <label class="grid gap-1 text-sm">{{ t('pos.received') }}
                    <input v-model="received" class="pos-control tabular-nums" inputmode="decimal" :placeholder="(payable / 100).toFixed(2)" />
                  </label>
                  <p class="self-end pb-2 text-sm font-semibold tabular-nums">{{ t('pos.change', { amount: currency(change) }) }}</p>
                  <PosStaffCashTip v-model="staffCashTip" class="sm:col-span-2" :disabled="busy" />
                </div>
                <p v-else-if="channel === 'card_terminal'" class="text-sm text-neutral-600">{{ t('pos.card_hint') }}</p>
                <p v-else-if="channel === 'stored_value'" class="text-sm text-neutral-600">{{ t('pos.voucher_hint') }}</p>
                <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="checkout = false">{{ t('pos.back_to_cart') }}</button>
              </div>
              <p v-if="overLimit" role="status" class="rounded-lg bg-warning-50 p-3 text-sm text-warning-800">{{ t('pos.over_limit') }}</p>
            </div>
            <div class="sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-b-xl border-t border-neutral-200 bg-surface p-3 sm:px-4">
              <div>
                <p class="text-xs text-neutral-600">{{ t('pos.total') }}</p>
                <strong class="text-xl tabular-nums">{{ currency(checkout ? payable : subtotal) }}</strong>
              </div>
              <button v-if="checkout" type="button" :class="[btnFilled('primary'), 'min-h-14']"
                :disabled="busy || checkoutBlocked || !validPayment" @click="submit">
                {{ channel === 'qr_in_person' ? t('pos.generate_qr') : t('pos.confirm_sale') }}
              </button>
              <button v-else type="button" :class="[btnFilled('primary'), 'min-h-14']"
                :disabled="checkoutBlocked || !desk.lines.length || overLimit" @click="openCheckout">{{ t('pos.pay') }}</button>
            </div>
          </template>
        </section>
      </div>
      <div v-if="!history && section === 'catalog' && !pending" class="pos-cart-bar sticky bottom-0 mt-auto flex items-center justify-end border-t border-neutral-200 bg-surface/95 p-2 min-[900px]:hidden">
        <button type="button" :class="[btnFilled('primary'), 'min-h-14 w-full justify-between px-4']" @click="section = 'cart'">
          <span>{{ t('pos.cart') }} ({{ desk.lines.length }})</span><strong class="tabular-nums">{{ currency(subtotal) }}</strong>
        </button>
      </div>
    </main>
  </div>
</template>

<style scoped>
.pos-shell {
  min-width: 0;
  padding-bottom: env(safe-area-inset-bottom);
}

.pos-control {
  min-height: 2.75rem;
  padding-inline-start: .65rem;
  border: 1px solid var(--color-neutral-300);
  border-radius: .5rem;
  background-color: var(--color-surface);
  font-size: 1rem;
}

.pos-step {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 2.75rem;
  min-height: 2.75rem;
  border: 1px solid var(--color-neutral-300);
  border-radius: .5rem;
  font-size: 1.15rem;
}

.pos-step:disabled {
  opacity: .5;
}

.pos-cart-bar {
  padding-bottom: max(.5rem, env(safe-area-inset-bottom));
}
</style>
