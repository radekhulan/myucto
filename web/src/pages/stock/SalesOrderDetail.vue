<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { salesOrdersApi, type SalesOrder, type SalesOrderPaymentStatus, type SalesOrderPayload } from '@/api/salesOrders'
import { clientsApi } from '@/api/clients'
import { stockApi, type StockItemSearchResult, type Warehouse } from '@/api/stock'
import { codebooksApi, type Currency, type VatRate } from '@/api/codebooks'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import SalesOrderReservationRelease from '@/components/stock/SalesOrderReservationRelease.vue'
import StockItemLink from '@/components/stock/StockItemLink.vue'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatNumber } from '@/composables/useFormat'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { stockSearchBadge } from '@/pages/invoices/invoiceStockAvailability'
import { quotedUnitPrice } from '@/pages/invoices/invoiceStockPricing'
import { enteredGrossPrice, grossFromNet } from '@/utils/stockSalePrice'
import { orderLineTotals, releasedQty, remainingLineTotals, sumOrderTotals, type OrderTotals } from '@/utils/salesOrderTotals'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()
const isNew = computed(() => route.name === 'stock-sales-order-new')
const id = computed(() => isNew.value ? null : Number(route.params.id))
const order = ref<SalesOrder | null>(null)
const warehouses = ref<Warehouse[]>([])
const currencies = ref<Currency[]>([])
const vatRates = ref<VatRate[]>([])
type ItemOption = { value: number; label: string; secondary?: string; badge?: string; badgeTone?: 'neutral' | 'warning' }
const itemOptions = ref<ItemOption[]>([])
const itemLoading = ref(false)
const itemsCache = new Map<number, StockItemSearchResult>()
const itemLabels = reactive<Record<number, string>>({})
const clientOptions = ref<{ value: number; label: string; secondary?: string }[]>([])
const clientLoading = ref(false)
const clientLabels = reactive<Record<number, string>>({})
let itemSearchRequest = 0
let clientSearchRequest = 0
const loading = ref(false)
const acting = ref(false)
const error = ref('')

interface LineForm { line_uuid?: string; stock_item_id: number | null; warehouse_id: number | null; description: string; unit: string; quantity: string; unit_price: string; discount_percent: string; vat_rate_id: number | null; set_selections?: Record<string, unknown> | unknown[] }
const form = reactive({ client_id: null as number | null, currency_id: null as number | null, order_number: '', allocation_policy: 'all_or_nothing' as 'all_or_nothing' | 'partial', prices_include_vat: false, exchange_rate: '', reservation_expires_at: '' })
const lines = ref<LineForm[]>([blankLine()])
const editable = computed(() => !order.value || order.value.commercial_status === 'draft')
const hasReservationShortage = computed(() => {
  if (!order.value || order.value.commercial_status !== 'confirmed') return false
  if (!['partially_reserved', 'partially_fulfilled'].includes(order.value.fulfillment_status)) return false
  const reserved = new Map((order.value.reservations ?? []).map(row => [row.source_line_id, Number(row.qty_reserved)]))
  return (order.value.lines ?? []).some(line => line.component_snapshot.some((component, componentNo) => {
    const required = Number(component.quantity ?? 0)
    return required > (reserved.get(`${line.line_uuid}#${componentNo}`) ?? 0) + 0.000_001
  }))
})

// Koncept se počítá živě z formuláře, potvrzená objednávka z uložených řádků bez uvolněných kusů (stejně jako PDF).
function draftTotals(line: LineForm): OrderTotals {
  const rate = vatRates.value.find(v => v.id === line.vat_rate_id)?.rate_percent
    ?? order.value?.lines?.find(l => l.vat_rate_id === line.vat_rate_id)?.vat_rate_snapshot ?? 0
  return orderLineTotals(line.quantity, line.unit_price, line.discount_percent, rate, form.prices_include_vat)
}
const orderTotals = computed(() => sumOrderTotals(editable.value ? lines.value.map(draftTotals) : (order.value?.lines ?? []).map(line => remainingLineTotals(order.value!, line))))
const currencyCode = computed(() => currencies.value.find(c => c.id === form.currency_id)?.code ?? order.value?.currency_code ?? 'CZK')
function lineAmounts(line: LineForm): { original: string | null; current: string } {
  const amount = (totals: OrderTotals) => formatMoney(form.prices_include_vat ? totals.gross : totals.net, currencyCode.value)
  const saved = editable.value ? undefined : order.value?.lines?.find(l => l.line_uuid === line.line_uuid)
  if (!saved) return { original: null, current: amount(draftTotals(line)) }
  const original = releasedQty(order.value!, saved) > 0 ? amount({ net: Number(saved.total_without_vat), gross: Number(saved.total_with_vat) }) : null
  return { original, current: amount(remainingLineTotals(order.value!, saved)) }
}

function blankLine(): LineForm { return { stock_item_id: null, warehouse_id: null, description: '', unit: 'ks', quantity: '1.000', unit_price: '0.000000', discount_percent: '0.00', vat_rate_id: null } }
function selectItem(line: LineForm) {
  const item = line.stock_item_id === null ? undefined : itemsCache.get(line.stock_item_id)
  if (!item) return
  line.description ||= item.name
  line.unit = item.unit
  line.vat_rate_id ||= item.vat_rate_id
  void priceLine(line, item)
}

// Cena po výběru zboží: nacenění pro odběratele jako na faktuře. Řádek jde dál přepsat ručně.
async function priceLine(line: LineForm, item: StockItemSearchResult) {
  const currency = currencies.value.find(c => c.id === form.currency_id)?.code ?? 'CZK'
  const foreign = currency !== 'CZK'
  const rate = vatRates.value.find(v => v.id === line.vat_rate_id)?.rate_percent ?? 0
  const gross = (net: number, card?: StockItemSearchResult) => !form.prices_include_vat ? net : (card && enteredGrossPrice(card, net, line.vat_rate_id)) ?? grossFromNet(net, rate)
  let net: number | null = null
  try {
    const res = await stockApi.quoteItems({
      client_id: form.client_id, currency, date: new Date().toLocaleDateString('sv'),
      lines: [{ key: 'l', stock_item_id: item.id, unit: item.unit, quantity: line.quantity || '1' }],
      ...(foreign ? { convert_from_czk: true, exchange_rate: form.exchange_rate ? Number(form.exchange_rate) : null } : {}),
    })
    net = quotedUnitPrice(res.lines?.[0] ?? {})
  } catch { /* spadne na cenu karty níže */ }
  if (line.stock_item_id !== item.id) return
  if (net === null && !foreign) net = Number(item.effective_price ?? item.sale_price_without_vat)
  if (net === null || !Number.isFinite(net)) return
  line.unit_price = gross(net, foreign ? undefined : item).toFixed(6)
}

async function searchItems(line: LineForm, query: string) {
  const current = ++itemSearchRequest
  itemLoading.value = true
  try {
    const found = await stockApi.searchItems(query, 30, line.warehouse_id)
    if (current !== itemSearchRequest) return
    for (const row of found) { itemsCache.set(row.id, row); itemLabels[row.id] = `${row.sku} - ${row.name}` }
    itemOptions.value = found.map(row => {
      const badge = stockSearchBadge(row, n => formatNumber(n, { maximumFractionDigits: 3 }))
      return { value: row.id, label: itemLabels[row.id]!, secondary: row.unit, badge: badge ? t('stock.availability.in_stock', { qty: badge.qty, unit: badge.unit }) : undefined, badgeTone: badge?.tone }
    })
  } catch (e) {
    if (current === itemSearchRequest) toast.error(apiErrorMessage(e))
  } finally {
    if (current === itemSearchRequest) itemLoading.value = false
  }
}
function pickItem(line: LineForm, itemId: number | null) { line.stock_item_id = itemId; selectItem(line) }
function itemOption(line: LineForm) {
  return line.stock_item_id === null ? null : { value: line.stock_item_id, label: itemLabels[line.stock_item_id] ?? line.description }
}

async function searchClients(query: string) {
  const current = ++clientSearchRequest
  clientLoading.value = true
  try {
    const list = await clientsApi.list({ q: query, role: 'customers', per_page: 30 })
    if (current !== clientSearchRequest) return
    for (const client of list.data) clientLabels[client.id] = client.company_name || [client.first_name, client.last_name].filter(Boolean).join(' ') || `#${client.id}`
    clientOptions.value = list.data.map(client => ({ value: client.id, label: clientLabels[client.id]!, secondary: client.ic ?? undefined }))
  } catch (e) {
    if (current === clientSearchRequest) toast.error(apiErrorMessage(e))
  } finally {
    if (current === clientSearchRequest) clientLoading.value = false
  }
}
const selectedClient = computed(() => form.client_id === null ? null : { value: form.client_id, label: clientLabels[form.client_id] ?? `#${form.client_id}` })

async function loadReferences() {
  const [warehouseList, currencyList, vatList] = await Promise.all([
    stockApi.listWarehouses(true), codebooksApi.currencies(), codebooksApi.vatRates(),
  ])
  warehouses.value = warehouseList
  currencies.value = currencyList
  vatRates.value = vatList
}

// Podoba formuláře po načtení, pozná neuložené změny konceptu.
let savedForm = ''
const formState = () => JSON.stringify([form, lines.value])

async function loadOrder() {
  if (!id.value) return
  order.value = await salesOrdersApi.get(id.value)
  const current = order.value
  form.client_id = current.client_id
  clientLabels[current.client_id] = current.client_name
  form.currency_id = current.currency_id
  form.order_number = current.order_number
  form.allocation_policy = current.allocation_policy
  form.prices_include_vat = current.prices_include_vat
  form.exchange_rate = current.exchange_rate ?? ''
  form.reservation_expires_at = current.reservation_expires_at?.slice(0, 16) ?? ''
  lines.value = (current.lines ?? []).map(line => {
    if (line.stock_item_id !== null) itemLabels[line.stock_item_id] ??= line.sku_snapshot ? `${line.sku_snapshot} - ${line.description}` : line.description
    const selections = line.product_snapshot.selections
    return { line_uuid: line.line_uuid, stock_item_id: line.stock_item_id, warehouse_id: line.warehouse_id, description: line.description, unit: line.unit, quantity: line.quantity, unit_price: line.unit_price, discount_percent: line.discount_percent, vat_rate_id: line.vat_rate_id, set_selections: selections !== null && typeof selections === 'object' ? selections as Record<string, unknown> | unknown[] : undefined }
  })
  savedForm = formState()
}

function payload(): SalesOrderPayload {
  if (!form.client_id || !form.currency_id || lines.value.length === 0 || lines.value.some(line => !line.vat_rate_id || Number(line.quantity) <= 0)) throw new Error(t('sales_orders.validation'))
  return { ...form, client_id: form.client_id, currency_id: form.currency_id, exchange_rate: form.exchange_rate || null, reservation_expires_at: form.reservation_expires_at || null, row_version: order.value?.row_version, lines: lines.value.map(line => ({ ...line, vat_rate_id: line.vat_rate_id!, set_selections: line.set_selections })) }
}

async function save() {
  acting.value = true; error.value = ''
  try {
    const saved = id.value ? await salesOrdersApi.update(id.value, payload()) : await salesOrdersApi.create(payload())
    toast.success(t('common.saved'))
    if (!id.value) await router.replace(`/stock/sales-orders/${saved.id}`)
    await loadOrder()
  } catch (e) { error.value = apiErrorMessage(e) } finally { acting.value = false }
}
async function confirmOrder() {
  if (!id.value) return
  acting.value = true
  try {
    // Server potvrzuje uloženou podobu, rozepsané změny proto nejdřív uložit.
    if (formState() !== savedForm) { await salesOrdersApi.update(id.value, payload()); await loadOrder() }
    order.value = await salesOrdersApi.confirm(id.value)
    toast.success(t('sales_orders.confirmed'))
  } catch (e) { toast.error(apiErrorMessage(e)) } finally { acting.value = false }
}
async function reserveRemainder() { if (!id.value) return; acting.value = true; try { order.value = await salesOrdersApi.reserveRemainder(id.value); toast.success(t('sales_orders.remainder_reserved')) } catch (e) { toast.error(apiErrorMessage(e)) } finally { acting.value = false } }
async function cancelOrder() { if (!id.value || !confirm(t('sales_orders.cancel_confirm'))) return; acting.value = true; try { order.value = await salesOrdersApi.cancel(id.value); toast.success(t('sales_orders.cancelled')) } catch (e) { toast.error(apiErrorMessage(e)) } finally { acting.value = false } }
async function createInvoice() { if (!id.value) return; acting.value = true; try { const invoice = await salesOrdersApi.invoice(id.value); await router.push(`/invoices/${invoice.id}`) } catch (e) { toast.error(apiErrorMessage(e)) } finally { acting.value = false } }
async function openFulfillment() {
  if (!order.value) return
  await router.push(order.value.fulfillment_task_id
    ? { path: '/stock/fulfillment', query: { task: String(order.value.fulfillment_task_id) } }
    : { path: '/stock/fulfillment', query: { source_type: 'sales_order', source_id: order.value.order_uuid } })
}
async function changePayment(event: Event) { if (!id.value || !order.value) return; try { order.value = await salesOrdersApi.payment(id.value, (event.target as HTMLSelectElement).value as SalesOrderPaymentStatus, order.value.row_version) } catch (e) { toast.error(apiErrorMessage(e)); await loadOrder() } }

const actions = computed<ActionItem[]>(() => [
  { key: 'save', label: t('common.save'), icon: 'check', tier: 'primary', variant: 'primary', show: editable.value, loading: acting.value, run: save },
  { key: 'confirm', label: t('sales_orders.confirm'), icon: 'check', tier: 'primary', variant: 'success', show: order.value?.commercial_status === 'draft', loading: acting.value, run: confirmOrder },
  { key: 'reserve-remainder', label: t('sales_orders.reserve_remainder'), icon: 'check', tier: 'primary', variant: 'success', show: hasReservationShortage.value, loading: acting.value, run: reserveRemainder },
  { key: 'invoice', label: t('sales_orders.create_invoice'), icon: 'box', tier: 'secondary', variant: 'neutral', show: auth.canWrite('invoices.create') && (order.value?.commercial_status === 'confirmed' || order.value?.commercial_status === 'completed'), run: createInvoice },
  { key: 'fulfillment', label: t('stock.fulfillment.title'), icon: 'box', tier: 'secondary', variant: 'neutral', show: auth.canWrite('stock.documents.write') && !!order.value?.reservations?.some(row => Number(row.remaining_qty) > 0), run: openFulfillment },
  { key: 'pdf', label: t('stock.orders.pdf'), icon: 'download', tier: 'secondary', variant: 'neutral', show: !!order.value, run: () => window.open(salesOrdersApi.pdfUrl(order.value!.id), '_blank', 'noopener') },
  { key: 'cancel', label: t('sales_orders.cancel'), icon: 'x', tier: 'overflow', variant: 'danger', show: !!order.value && ['draft', 'confirmed'].includes(order.value.commercial_status), run: cancelOrder },
])

onMounted(async () => { loading.value = true; try { await loadReferences(); if (id.value) await loadOrder(); else { form.currency_id = currencies.value.find(c => c.is_default)?.id ?? currencies.value[0]?.id ?? null; const wh = warehouses.value.find(w => w.is_default)?.id ?? warehouses.value[0]?.id ?? null; lines.value[0]!.warehouse_id = wh } } catch (e) { error.value = apiErrorMessage(e) } finally { loading.value = false } })
</script>

<template>
  <div>
    <RouterLink to="/stock/sales-orders" class="text-sm text-primary-700 hover:underline">{{ t('sales_orders.back') }}</RouterLink>
    <div class="flex flex-wrap items-start justify-between gap-3 my-4"><div><h1 class="text-2xl font-semibold">{{ order?.order_number || t('sales_orders.new') }}</h1><p v-if="order" class="text-sm text-neutral-500 mt-1">{{ t(`sales_orders.commercial.${order.commercial_status}`) }} · {{ t(`sales_orders.fulfillment.${order.fulfillment_status}`) }}</p></div><ActionBar :actions="actions" /></div>
    <div v-if="error" class="bg-danger-50 text-danger-500 border border-danger-500/30 rounded-md p-3 mb-4">{{ error }}</div>
    <div v-if="loading" class="text-center text-neutral-500 py-12">{{ t('common.loading') }}</div>
    <template v-else>
      <section class="bg-surface border border-neutral-200 rounded-lg p-4 mb-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        <div class="text-sm"><span class="block text-neutral-600 mb-1">{{ t('sales_orders.customer') }}</span><SearchableSelect v-model="form.client_id" remote :loading="clientLoading" :options="clientOptions" :selected-option="selectedClient" :disabled="!editable" :placeholder="t('sales_orders.customer')" :no-results-label="t('common.no_results')" @search="searchClients" /></div>
        <label class="text-sm"><span class="block text-neutral-600 mb-1">{{ t('sales_orders.number') }}</span><input v-model="form.order_number" :disabled="!editable" class="w-full h-10 px-3 bg-surface border border-neutral-300 rounded-md" /></label>
        <label class="text-sm"><span class="block text-neutral-600 mb-1">{{ t('sales_orders.currency') }}</span><select v-model="form.currency_id" :disabled="!editable" class="w-full h-10 px-3 bg-surface border border-neutral-300 rounded-md"><option v-for="currency in currencies" :key="currency.id" :value="currency.id">{{ currency.code }}</option></select></label>
        <label class="text-sm"><span class="block text-neutral-600 mb-1">{{ t('sales_orders.policy') }}</span><select v-model="form.allocation_policy" :disabled="!editable" class="w-full h-10 px-3 bg-surface border border-neutral-300 rounded-md"><option value="all_or_nothing">{{ t('sales_orders.all_or_nothing') }}</option><option value="partial">{{ t('sales_orders.partial') }}</option></select></label>
        <label class="text-sm"><span class="block text-neutral-600 mb-1">{{ t('sales_orders.expiry') }}</span><input v-model="form.reservation_expires_at" :disabled="!editable" type="datetime-local" class="w-full h-10 px-3 bg-surface border border-neutral-300 rounded-md" /></label>
        <label class="flex items-end gap-2 h-10 mt-5 text-sm"><input v-model="form.prices_include_vat" :disabled="!editable" type="checkbox" />{{ t('sales_orders.prices_include_vat') }}</label>
        <label v-if="order" class="text-sm"><span class="block text-neutral-600 mb-1">{{ t('sales_orders.payment_state') }}</span><select :value="order.payment_status" class="w-full h-10 px-3 bg-surface border border-neutral-300 rounded-md" @change="changePayment"><option v-for="state in ['unpaid','authorized','partially_paid','paid','refunded','partially_refunded']" :key="state" :value="state">{{ t(`sales_orders.payment.${state}`) }}</option></select></label>
      </section>

      <section class="bg-surface border border-neutral-200 rounded-lg overflow-x-auto mb-4"><table class="w-full min-w-[1040px] text-sm"><thead class="bg-neutral-50"><tr><th class="text-left p-3">{{ t('sales_orders.item') }}</th><th class="text-left p-3">{{ t('sales_orders.warehouse') }}</th><th class="text-right p-3">{{ t('sales_orders.quantity') }}</th><th class="text-right p-3">{{ t('sales_orders.price') }}</th><th class="text-right p-3">{{ t('sales_orders.discount') }}</th><th class="text-left p-3">{{ t('sales_orders.vat') }}</th><th class="text-right p-3">{{ t(form.prices_include_vat ? 'sales_orders.total_with_vat' : 'sales_orders.total_without_vat') }}</th><th class="w-12" /></tr></thead><tbody class="divide-y divide-neutral-100"><tr v-for="(line, index) in lines" :key="line.line_uuid ?? index"><td class="p-2"><StockItemLink v-if="!editable && line.stock_item_id !== null" :item-id="line.stock_item_id">{{ itemOption(line)?.label }}</StockItemLink><SearchableSelect v-else :model-value="line.stock_item_id" remote teleport :loading="itemLoading" :options="itemOptions" :selected-option="itemOption(line)" :disabled="!editable" :placeholder="line.description || t('sales_orders.item')" :no-results-label="t('common.no_results')" @search="(q: string) => searchItems(line, q)" @update:model-value="(v: number | null) => pickItem(line, v)"><template #option="{ option }"><div class="flex items-start gap-2"><div class="truncate min-w-0 flex-1">{{ option.label }}</div><span v-if="(option as ItemOption).badge" data-test="stock-option-badge" :class="['shrink-0 px-1.5 py-0.5 rounded border text-xs font-normal whitespace-nowrap tabular-nums', (option as ItemOption).badgeTone === 'warning' ? 'border-warning-500/40 bg-warning-50 text-warning-700' : 'border-neutral-200 bg-neutral-50 text-neutral-600']">{{ (option as ItemOption).badge }}</span></div><div v-if="option.secondary" class="text-xs text-neutral-500 truncate">{{ option.secondary }}</div></template></SearchableSelect><StockItemLink v-if="editable" :item-id="line.stock_item_id" new-tab link-only class="mt-1 inline-block text-xs">{{ t('stock.items.open_card') }}</StockItemLink></td><td class="p-2"><select v-model="line.warehouse_id" :disabled="!editable" class="w-full h-9 px-2 bg-surface border border-neutral-300 rounded"><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></td><td class="p-2"><input v-model="line.quantity" v-select-on-focus :disabled="!editable" class="w-24 h-9 px-2 text-right bg-surface border border-neutral-300 rounded" /></td><td class="p-2"><input v-model="line.unit_price" v-select-on-focus :disabled="!editable" class="w-28 h-9 px-2 text-right bg-surface border border-neutral-300 rounded" /></td><td class="p-2"><input v-model="line.discount_percent" :disabled="!editable" class="w-20 h-9 px-2 text-right bg-surface border border-neutral-300 rounded" /></td><td class="p-2"><select v-model="line.vat_rate_id" :disabled="!editable" class="h-9 px-2 bg-surface border border-neutral-300 rounded"><option v-for="vat in vatRates" :key="vat.id" :value="vat.id">{{ vat.rate_percent }} %</option></select></td><td data-test="line-total" class="p-2 text-right tabular-nums whitespace-nowrap"><s v-if="lineAmounts(line).original" class="mr-2 text-neutral-400">{{ lineAmounts(line).original }}</s>{{ lineAmounts(line).current }}</td><td class="p-2"><button v-if="editable && lines.length > 1" type="button" :class="btnOutlineSm('danger')" @click="lines.splice(index, 1)"><svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.trash" stroke-width="1.8" /></svg></button></td></tr></tbody></table></section>
      <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" @click="lines.push(blankLine())"><svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.plus" stroke-width="1.8" /></svg>{{ t('sales_orders.add_line') }}</button>
      <SalesOrderReservationRelease v-if="order" :order="order" @updated="order = $event" />
      <div v-if="order" class="mt-4 bg-surface border border-neutral-200 rounded-lg p-4 flex flex-wrap justify-between gap-4"><div class="text-sm text-neutral-600">{{ t('sales_orders.reserved_summary', { reserved: order.reservations?.reduce((sum, row) => sum + Number(row.remaining_qty), 0).toFixed(3) ?? '0.000' }) }}</div><div data-test="order-total" class="text-right tabular-nums"><div class="text-sm text-neutral-600">{{ t('sales_orders.total_without_vat') }}: {{ formatMoney(orderTotals.net, currencyCode) }}</div><strong>{{ t('sales_orders.total_with_vat') }}: {{ formatMoney(orderTotals.gross, currencyCode) }}</strong></div></div>
    </template>
  </div>
</template>
