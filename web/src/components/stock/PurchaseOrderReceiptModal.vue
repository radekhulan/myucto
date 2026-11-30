<script setup lang="ts">
import { ref, computed, onMounted, nextTick } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { purchaseOrdersApi, type PurchaseOrderReceiptProposal } from '@/api/purchaseOrders'
import { stockApi, type Warehouse, type StockItemSearchResult } from '@/api/stock'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { appIsoDate } from '@/utils/date'
import DateInput from '@/components/ui/DateInput.vue'
import StockScanBar from '@/components/stock/StockScanBar.vue'
import {
  parseScanInput, scannedBaseQty, formatQty, scanFeedback,
  receiptLineStatus, receiptScanTarget, receiptScanCandidates, type ReceiptLineStatus,
} from '@/pages/stock/stockScan'

/**
 * Příjem na sklad z objednávky dodavateli (Epic SKLAD, fáze 4).
 * Zobecnění `StockReceiptModal.vue` (příjem z přijaté faktury) pro řádky
 * objednávky — cena je tu ale jen ODHAD z objednávky (`cost_is_estimate`),
 * skutečná cena přijde až s fakturou. Doklad vznikne jako KONCEPT — uživatel
 * ho zaúčtuje v detailu skladového dokladu.
 *
 * Přijímat jde i čtečkou: režim skenování vynuluje přijímaná množství a každý
 * sken přičte kartu k jejímu řádku objednávky.
 */
const props = defineProps<{ orderId: number }>()
const emit = defineEmits<{ (e: 'close'): void }>()

const { t } = useI18n()
const toast = useToast()
const router = useRouter()

const loading = ref(true)
const saving = ref(false)
const error = ref('')

const proposal = ref<PurchaseOrderReceiptProposal | null>(null)
const warehouses = ref<Warehouse[]>([])
const warehouseId = ref<number | null>(null)
const docDate = ref(appIsoDate())
const description = ref('')
const allowOverDelivery = ref(false)

interface LineState {
  purchase_order_line_id: number
  stock_item_id: number | null
  sku: string | null
  description: string
  unit: string
  qty_ordered: string
  qty_received: string
  remaining: string
  quantity: string
  unit_cost: string
  cost_is_estimate: boolean
}
const lines = ref<LineState[]>([])

async function load() {
  loading.value = true
  try {
    const [prop, whs] = await Promise.all([
      purchaseOrdersApi.receiptPropose(props.orderId),
      stockApi.listWarehouses(true),
    ])
    proposal.value = prop
    warehouses.value = whs
    warehouseId.value = prop.order.warehouse_id ?? whs.find(w => w.is_default)?.id ?? whs[0]?.id ?? null
    lines.value = prop.lines.map(l => ({
      purchase_order_line_id: l.purchase_order_line_id,
      stock_item_id: l.stock_item_id,
      sku: l.sku,
      description: l.description,
      unit: l.unit,
      qty_ordered: l.qty_ordered,
      qty_received: l.qty_received,
      remaining: l.remaining_qty,
      quantity: l.remaining_qty,
      unit_cost: l.unit_cost,
      cost_is_estimate: l.cost_is_estimate,
    }))
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    loading.value = false
  }
}
onMounted(load)

const hasEstimatedCost = computed(() => proposal.value?.cost_is_estimate || lines.value.some(l => l.cost_is_estimate))

// Klientský guard proti přeplnění — stejná tolerance jako u příjmu z PF.
function lineOver(l: LineState): boolean {
  return Number(l.quantity) > Number(l.remaining) + 0.0005
}
const hasOver = computed(() => lines.value.some(lineOver))

function lineStatus(l: LineState): ReceiptLineStatus {
  return lineOver(l) ? 'over' : receiptLineStatus(l)
}
const STATUS_BADGE: Record<ReceiptLineStatus, string> = {
  missing: 'bg-neutral-100 text-neutral-600',
  complete: 'bg-success-50 text-success-700',
  over: 'bg-warning-50 text-warning-700',
}
function statusLabel(status: ReceiptLineStatus): string {
  if (status === 'over') return t('stock.orders.receipt_modal.status_over')
  if (status === 'complete') return t('stock.orders.receipt_modal.status_complete')
  return t('stock.orders.receipt_modal.status_missing')
}
const completeCount = computed(() => lines.value.filter(l => lineStatus(l) === 'complete').length)

/** Přijato celkem (dřívější příjmy + tento) proti očekávanému množství z objednávky. */
function receivedTotal(l: LineState): string {
  return formatQty(Number(l.qty_received || 0) + Number(l.quantity || 0))
}

const canSubmit = computed(() =>
  !!warehouseId.value
  && (allowOverDelivery.value || !hasOver.value)
  && lines.value.some(l => Number(l.quantity) > 0),
)

// Čtečka: sken přičte kartu k řádku objednávky (množství v základní jednotce karty).
const scanMode = ref(false)
const panel = ref<HTMLElement | null>(null)
const scanBar = ref<InstanceType<typeof StockScanBar> | null>(null)
const scanBusy = ref(false)
const scanStatus = ref<{ ok: boolean; text: string } | null>(null)
const scanChoices = ref<{ multiplier: number; items: StockItemSearchResult[] } | null>(null)
const lastScannedId = ref<number | null>(null)
let scanQueue: Promise<void> = Promise.resolve()

function startScanning() {
  for (const l of lines.value) l.quantity = '0'
  scanMode.value = true
  scanStatus.value = null
  scanChoices.value = null
  lastScannedId.value = null
  scanBar.value?.focus()
}

function fillRemaining() {
  for (const l of lines.value) l.quantity = l.remaining
  scanMode.value = false
  scanChoices.value = null
  lastScannedId.value = null
}

function onScan(raw: string) {
  // Čtečka posílá kódy rychle za sebou: zpracovat postupně, ať se skeny nesčítají přes sebe.
  scanQueue = scanQueue.then(() => resolveScan(raw))
}

async function resolveScan(raw: string) {
  const parsed = parseScanInput(raw)
  if (!parsed) return
  scanBusy.value = true
  scanChoices.value = null
  try {
    const items = await stockApi.scanItems(parsed.code, warehouseId.value)
    const inOrder = receiptScanCandidates(lines.value, items)
    if (items.length === 0) {
      scanFeedback(false)
      scanStatus.value = { ok: false, text: t('stock.scan.not_found', { code: parsed.code }) }
    } else if (inOrder.length === 0) {
      scanFeedback(false)
      scanStatus.value = { ok: false, text: t('stock.orders.receipt_modal.scan_not_in_order', { code: parsed.code }) }
    } else if (inOrder.length > 1) {
      scanFeedback(false)
      scanChoices.value = { multiplier: parsed.multiplier, items: inOrder }
      scanStatus.value = { ok: false, text: t('stock.scan.ambiguous', { code: parsed.code }) }
    } else {
      applyScan(inOrder[0], parsed.multiplier)
    }
  } catch (e: any) {
    scanFeedback(false)
    scanStatus.value = { ok: false, text: e?.response?.data?.error?.message || t('common.error') }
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
  const index = receiptScanTarget(lines.value, item.id)
  if (index < 0) return
  const row = lines.value[index]
  const qty = scannedBaseQty(item, multiplier)
  row.quantity = formatQty(Number(row.quantity || 0) + qty)
  lastScannedId.value = row.purchase_order_line_id
  const ok = lineStatus(row) !== 'over'
  scanFeedback(ok)
  scanStatus.value = {
    ok,
    text: t('stock.scan.added', { qty: formatQty(qty), unit: row.unit, name: row.description, total: row.quantity }),
  }
  void nextTick(() => {
    panel.value?.querySelector(`[data-line-id="${row.purchase_order_line_id}"]`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
    scanBar.value?.focus()
  })
}

async function submit() {
  if (!canSubmit.value) return
  saving.value = true
  error.value = ''
  try {
    const doc = await purchaseOrdersApi.receiptCreate(props.orderId, {
      warehouse_id: warehouseId.value!,
      doc_date: docDate.value,
      description: description.value.trim() || undefined,
      allow_over_delivery: allowOverDelivery.value || undefined,
      lines: lines.value
        .filter(l => Number(l.quantity) > 0)
        .map(l => ({
          purchase_order_line_id: l.purchase_order_line_id,
          qty: l.quantity,
          unit_cost: l.unit_cost || undefined,
        })),
    })
    toast.success(t('common.saved'))
    emit('close')
    router.push(`/stock/documents/${doc.id}`)
  } catch (e: any) {
    const err = e?.response?.data?.error
    const code = err?.code
    if (code === 'over_receipt' || code === 'stock.error.over_receipt') {
      error.value = t('stock.orders.receipt_modal.over_receipt_error')
    } else {
      error.value = err?.message || t('common.error')
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="fixed inset-0 bg-black/40 z-50 flex items-start justify-center sm:p-4 overflow-y-auto overflow-x-hidden" @click.self="emit('close')">
    <div ref="panel" class="bg-surface sm:rounded-xl shadow-lg max-w-3xl w-full min-h-full sm:min-h-0 sm:my-8 flex flex-col" data-test="po-receipt-modal">
      <header class="px-4 sm:px-5 py-3 sm:py-4 border-b border-neutral-200 flex items-center justify-between gap-3">
        <h3 class="text-lg font-semibold min-w-0">{{ t('stock.orders.receipt_modal.title') }}</h3>
        <button @click="emit('close')" :aria-label="t('common.close')" class="cursor-pointer text-neutral-400 hover:text-neutral-700 text-2xl leading-none shrink-0">&times;</button>
      </header>

      <div class="p-4 sm:p-5 space-y-4 flex-1">
        <div v-if="loading" class="text-center text-neutral-500 py-8 text-sm">{{ t('common.loading') }}</div>
        <template v-else-if="proposal">
          <div v-if="hasEstimatedCost" class="px-3 py-2.5 rounded-md bg-warning-50 border border-warning-500/30 text-warning-700 text-sm flex items-start gap-2">
            <svg class="w-5 h-5 shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
            </svg>
            <span>{{ t('stock.orders.receipt_modal.cost_estimate_warning') }}</span>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('stock.orders.receipt_modal.field_warehouse') }}</label>
              <select v-model="warehouseId" class="w-full h-11 sm:h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
                <option :value="null">—</option>
                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('stock.orders.receipt_modal.field_date') }}</label>
              <DateInput v-model="docDate" class="w-full h-11 sm:h-9 px-2 border border-neutral-300 rounded-md text-sm" />
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('stock.orders.receipt_modal.field_description') }}</label>
              <input v-model="description" type="text" class="w-full h-11 sm:h-9 px-2 border border-neutral-300 rounded-md text-sm" />
            </div>
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm font-medium text-neutral-700" data-test="po-receipt-summary">
              {{ t('stock.orders.receipt_modal.complete_summary', { n: completeCount, m: lines.length }) }}
            </span>
            <div class="flex flex-wrap gap-2">
              <button v-if="!scanMode" type="button" data-test="po-receipt-scan-start" :class="[btnOutline('primary'), 'whitespace-nowrap']" @click="startScanning">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.barcode" /></svg>
                {{ t('stock.orders.receipt_modal.scan_start') }}
              </button>
              <button v-else type="button" data-test="po-receipt-fill-remaining" :class="[btnOutline('neutral'), 'whitespace-nowrap']" @click="fillRemaining">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.clipboardCheck" /></svg>
                {{ t('stock.orders.receipt_modal.fill_remaining') }}
              </button>
            </div>
          </div>

          <!-- Čtečka zůstává při rolování řádků nahoře (na mobilu je modal přes celou obrazovku). -->
          <div v-show="scanMode" class="sticky top-0 z-10 bg-surface border border-neutral-200 rounded-lg shadow-sm p-3">
            <StockScanBar ref="scanBar" :busy="scanBusy" :status="scanStatus" @scan="onScan" />
            <div v-if="scanChoices" data-test="stock-scan-choices" class="mt-2 rounded-md border border-warning-500/50 bg-warning-50 divide-y divide-warning-500/20">
              <button v-for="item in scanChoices.items" :key="item.id" type="button" @click="chooseScan(item)"
                class="cursor-pointer w-full text-left px-3 py-2.5 text-sm hover:bg-warning-100 flex flex-wrap items-center justify-between gap-x-3">
                <span><span class="font-mono text-xs text-neutral-500">{{ item.sku }}</span> {{ item.name }}</span>
                <span class="text-xs text-neutral-500">{{ item.matched_unit ? `${item.unit} · ${item.matched_unit}` : item.unit }}</span>
              </button>
            </div>
          </div>

          <div class="border border-neutral-200 rounded-lg overflow-hidden">
            <div v-for="(l, i) in lines" :key="l.purchase_order_line_id" :data-line-id="l.purchase_order_line_id" data-test="po-receipt-line"
              :class="['p-3 border-b border-neutral-100 last:border-b-0 space-y-2 scroll-mt-40 transition-colors',
                lastScannedId === l.purchase_order_line_id ? 'bg-primary-50 ring-2 ring-inset ring-primary-400' : '']">
              <div class="text-sm font-medium flex flex-wrap items-center gap-x-2 gap-y-1 min-w-0">
                <span class="font-mono text-xs text-neutral-400" v-if="l.sku">{{ l.sku }}</span>
                <span class="min-w-0 break-words">{{ l.description }}</span>
                <span v-if="l.cost_is_estimate" class="text-[10px] px-1.5 py-0.5 rounded bg-warning-50 text-warning-600 font-medium">
                  {{ t('stock.orders.receipt_modal.estimate_badge') }}
                </span>
              </div>
              <div class="flex flex-wrap items-center gap-2 text-sm">
                <span class="font-mono font-semibold" data-test="po-receipt-progress">
                  {{ receivedTotal(l) }} / {{ l.qty_ordered }} {{ l.unit }}
                </span>
                <span :class="['text-xs px-2 py-0.5 rounded-full font-medium', STATUS_BADGE[lineStatus(l)]]" data-test="po-receipt-status">
                  {{ statusLabel(lineStatus(l)) }}
                </span>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-start">
                <div class="sm:col-span-4 text-xs text-neutral-400">
                  {{ t('stock.orders.receipt_modal.col_ordered') }}: {{ l.qty_ordered }} {{ l.unit }}
                  · {{ t('stock.orders.receipt_modal.col_received') }}: {{ l.qty_received }} {{ l.unit }}
                </div>
                <div class="sm:col-span-4">
                  <label class="block text-[10px] text-neutral-400">{{ t('stock.orders.receipt_modal.col_remaining') }}: {{ l.remaining }}</label>
                  <input v-model="lines[i].quantity" type="number" inputmode="decimal" step="0.001" min="0"
                    :class="['w-full h-11 px-2 border rounded-md text-right font-mono text-base', lineOver(l) ? 'border-danger-400 bg-danger-50' : 'border-neutral-300']" />
                  <p v-if="lineOver(l)" class="text-[10px] text-danger-500 mt-0.5">{{ t('stock.orders.receipt_modal.over_receipt_error') }}</p>
                </div>
                <div class="sm:col-span-4">
                  <label class="block text-[10px] text-neutral-400">{{ t('stock.orders.receipt_modal.col_unit_cost') }}</label>
                  <input v-model="lines[i].unit_cost" type="number" inputmode="decimal" step="0.000001" min="0"
                    class="w-full h-11 px-2 border border-neutral-300 rounded-md text-right font-mono text-base" />
                </div>
              </div>
            </div>
          </div>

          <label v-if="hasOver" class="inline-flex items-center gap-2 text-sm cursor-pointer text-warning-700">
            <input v-model="allowOverDelivery" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
            {{ t('stock.orders.receipt_modal.allow_over_delivery') }}
          </label>

          <div v-if="error" class="text-sm text-danger-500">{{ error }}</div>
        </template>
      </div>

      <footer class="sticky bottom-0 bg-surface px-4 sm:px-5 py-3 sm:py-4 border-t border-neutral-200 flex flex-wrap justify-end gap-2 sm:rounded-b-xl">
        <button @click="emit('close')" :class="[btnOutline('neutral'), 'whitespace-nowrap']">{{ t('common.cancel') }}</button>
        <button @click="submit" :disabled="!canSubmit || saving" :class="[btnFilled('success'), 'whitespace-nowrap']">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.checkCircle" /></svg>
          {{ saving ? t('common.saving') : t('stock.orders.receipt_modal.submit') }}
        </button>
      </footer>
    </div>
  </div>
</template>
