<script setup lang="ts">
import { ref, reactive, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { stockApi, type StockDocument, type StockReceiptProposal, type StockItemSearchResult, type Warehouse, type LandedCostAllocation } from '@/api/stock'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatMoney } from '@/composables/useFormat'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { appIsoDate } from '@/utils/date'
import TabIcon from '@/components/ui/TabIcon.vue'
import DateInput from '@/components/ui/DateInput.vue'
import LandedCostSourcePicker from '@/components/stock/LandedCostSourcePicker.vue'

const props = defineProps<{ purchaseInvoiceId: number }>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'created', document: StockDocument): void }>()

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const canWriteCards = auth.canWrite('stock.items.write')
const canLinkLandedCosts = computed(() => auth.canRead('purchase_invoices'))

const loading = ref(true)
const saving = ref(false)
const error = ref('')

const proposal = ref<StockReceiptProposal | null>(null)
const warehouses = ref<Warehouse[]>([])

const warehouseId = ref<number | null>(null)
const docDate = ref(appIsoDate())
const includeLandedCosts = ref(false)
const calendar = ref<Awaited<ReturnType<typeof stockApi.accountingCalendar>> | null>(null)
const methodA = computed(() => calendar.value?.find(row => row.starts_on <= docDate.value)?.method === 'A')

interface LineState {
  purchase_invoice_item_id: number
  description: string
  remaining: string
  quantity: string
  unit_cost: string
  stock_item_id: number | null
  option: { value: number; label: string; secondary?: string } | null
  creatingNew: boolean
  recalculating: boolean
  recalcFailed: boolean
  newName: string
  seller_item_code: string | null
  /** Řádek faktury bez kódu a bez EAN: karta se k němu sama nehledá. */
  uncoded: boolean
  matched_stock_item_id: number | null
  match_source: 'vendor_sku' | 'ean' | 'sku' | 'code_ean' | null
  remember: boolean
  vendor_code_cards: { id: number; sku: string; name: string }[]
  intrastat_cn8_code: string | null
  intrastat_country_of_origin: string | null
  fill_intrastat: boolean
}
const lines = ref<LineState[]>([])
const rowOptions = reactive<Record<number, { value: number; label: string; secondary?: string }[]>>({})
const rowLoading = reactive<Record<number, boolean>>({})
const itemsCache = new Map<number, StockItemSearchResult>()

// L3: částky drž jako string (DECIMAL konvence).
interface CostState { purchase_invoice_item_id?: number; description: string; amount: string; allocation: LandedCostAllocation; include: boolean; customs_document_number?: string }
const costs = ref<CostState[]>([])
interface ExternalCostState {
  customs_document_number?: string
  purchase_invoice_id?: number
  purchase_invoice_item_id?: number
  description: string
  amount: string
  allocation: LandedCostAllocation
}
const externalCosts = ref<ExternalCostState[]>([])
const receivedItemIds = computed(() => lines.value
  .filter(line => line.stock_item_id !== null && Number(line.quantity) > 0).map(line => line.purchase_invoice_item_id))

function updateSource(cost: ExternalCostState, source: {
  purchase_invoice_id?: number; purchase_invoice_item_id?: number; description?: string
}) {
  cost.purchase_invoice_id = source.purchase_invoice_id
  cost.purchase_invoice_item_id = source.purchase_invoice_item_id
  cost.description = source.description ?? ''
}


async function load() {
  loading.value = true
  try {
    const [prop, whs, methods] = await Promise.all([
      stockApi.receiptPropose(props.purchaseInvoiceId),
      stockApi.listWarehouses(true),
      stockApi.accountingCalendar().catch(() => null),
    ])
    calendar.value = methods
    proposal.value = prop
    warehouses.value = whs
    warehouseId.value = whs.find(w => w.is_default)?.id ?? whs[0]?.id ?? null
    const uncodedIds = new Set((prop.uncoded_lines ?? []).map(l => l.purchase_invoice_item_id))
    const proposedLines = [...prop.lines, ...(prop.unmatched_lines ?? []), ...(prop.uncoded_lines ?? [])]
      .sort((a, b) => a.order_index - b.order_index || a.purchase_invoice_item_id - b.purchase_invoice_item_id)
    lines.value = proposedLines.map(l => ({
      purchase_invoice_item_id: l.purchase_invoice_item_id,
      description: l.description,
      remaining: l.remaining_qty,
      quantity: l.remaining_qty,
      unit_cost: l.unit_cost,
      // Návrh podle kódu karty se předvyplní, odesláním příjemky ho člověk potvrdí.
      stock_item_id: l.stock_item_id ?? l.matched_stock_item_id ?? null,
      option: null,
      creatingNew: false,
      recalculating: false,
      recalcFailed: false,
      newName: l.description,
      seller_item_code: l.seller_item_code ?? null,
      uncoded: uncodedIds.has(l.purchase_invoice_item_id),
      matched_stock_item_id: l.matched_stock_item_id ?? null,
      match_source: l.match_source ?? null,
      // Předvolené jen u karty vybrané v tomto okně (onSelect), návrh se sám nezapamatuje.
      remember: false,
      vendor_code_cards: l.vendor_code_cards ?? [],
      intrastat_cn8_code: l.intrastat_cn8_code ?? null,
      intrastat_country_of_origin: l.intrastat_country_of_origin ?? null,
      // Údaj z dokladu na kartu jde jen po výslovném zaškrtnutí.
      fill_intrastat: false,
    }))
    costs.value = prop.cost_candidates.map(c => ({
      purchase_invoice_item_id: c.purchase_invoice_item_id,
      description: c.description,
      amount: String(c.amount),
      allocation: 'by_value',
      include: false,
    }))
    // Dotáhni labely pro už namapované karty.
    await Promise.all(lines.value.filter(l => l.stock_item_id != null).map(async (l) => {
      try {
        const si = await stockApi.getItem(l.stock_item_id!)
        itemsCache.set(si.id, { id: si.id, sku: si.sku, name: si.name, unit: si.unit, vat_rate_id: si.vat_rate_id, sale_price_without_vat: si.sale_price_without_vat })
        l.option = { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit }
      } catch { /* karta smazána */ }
    }))
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('common.error')
  } finally {
    loading.value = false
  }
}
onMounted(load)

async function onSearch(rowIndex: number, q: string) {
  rowLoading[rowIndex] = true
  try {
    const res = await stockApi.searchItems(q, 30)
    for (const r of res) itemsCache.set(r.id, r)
    rowOptions[rowIndex] = res.map(r => ({ value: r.id, label: `${r.sku} - ${r.name}`, secondary: r.unit }))
  } catch { rowOptions[rowIndex] = [] } finally { rowLoading[rowIndex] = false }
}
function onSelect(rowIndex: number, itemId: number | null) {
  const row = lines.value[rowIndex]
  if (!row) return
  row.stock_item_id = itemId
  const si = itemId != null ? itemsCache.get(itemId) : null
  row.option = si ? { value: si.id, label: `${si.sku} - ${si.name}`, secondary: si.unit } : null
  row.remember = itemId != null && !isSuggestion(row)
  void recalcForCard(row)
}

// Zbytek a cena závisí na balení karty: po změně karty je spočítá server pro tuto kartu.
async function recalcForCard(row: LineState) {
  const card = row.stock_item_id
  row.recalcFailed = false
  row.recalculating = card != null
  if (card == null) return
  try {
    const p = await stockApi.receiptPropose(props.purchaseInvoiceId, { [row.purchase_invoice_item_id]: card })
    if (row.stock_item_id !== card) return
    const l = p.lines.find(x => x.purchase_invoice_item_id === row.purchase_invoice_item_id)
    // Server kartu nepřijal (služba, cizí karta): řádek nemá pro tuto kartu hodnoty.
    if (!l) throw new Error('card not accepted')
    row.remaining = l.remaining_qty
    row.quantity = l.remaining_qty
    row.unit_cost = l.unit_cost
  } catch {
    // Stará cena a množství patří jiné kartě: vyprázdnit, řádek pak blokuje odeslání.
    if (row.stock_item_id !== card) return
    row.quantity = ''
    row.remaining = ''
    row.unit_cost = ''
    row.recalcFailed = true
  } finally {
    if (row.stock_item_id === card) row.recalculating = false
  }
}

const creatingItem = reactive<Record<number, boolean>>({})
async function createNewItem(rowIndex: number) {
  const row = lines.value[rowIndex]
  if (!row || !row.newName.trim()) return
  creatingItem[rowIndex] = true
  try {
    const created = await stockApi.createItem({ name: row.newName.trim(), item_type: 'goods', unit: 'ks' })
    itemsCache.set(created.id, { id: created.id, sku: created.sku, name: created.name, unit: created.unit, vat_rate_id: created.vat_rate_id, sale_price_without_vat: created.sale_price_without_vat })
    row.stock_item_id = created.id
    row.option = { value: created.id, label: `${created.sku} - ${created.name}`, secondary: created.unit }
    row.creatingNew = false
    row.remember = true
    void recalcForCard(row)
    toast.success(t('common.saved'))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    creatingItem[rowIndex] = false
  }
}

// M4: klientský guard proti přeplnění (qty > remaining), ať se to nezjistí až 409 po submitu.
// Tolerance 0.0005 zrcadlí backend (StockReceiptService).
function lineOver(l: LineState): boolean {
  // Neznámý zbytek (přepočet selhal) ohlídá server.
  return l.stock_item_id != null && l.remaining !== '' && Number(l.quantity) > Number(l.remaining) + 0.0005
}
const hasOver = computed(() => lines.value.some(lineOver))

/** Po neúspěšném přepočtu řádek blokuje odeslání, dokud se znovu nevybere karta nebo se množství nevynuluje. */
function recalcBlocks(l: LineState): boolean {
  return l.recalcFailed && l.stock_item_id != null && (l.quantity === '' || Number(l.quantity) !== 0)
}

/** Karta se liší od té, kterou by řádek dostal sám: nabídne se zapamatování kódu. */
function canRemember(l: LineState): boolean {
  return !!l.seller_item_code && l.stock_item_id != null
    && !(l.stock_item_id === l.matched_stock_item_id && l.match_source === 'vendor_sku')
}
/** Karty, kterým se kód zapamatováním odebere. */
function codeMovesFrom(l: LineState): string {
  return l.vendor_code_cards.filter(c => c.id !== l.stock_item_id).map(c => `${c.sku} - ${c.name}`).join(', ')
}
function isSuggestion(l: LineState): boolean {
  return l.stock_item_id === l.matched_stock_item_id && (l.match_source === 'sku' || l.match_source === 'code_ean')
}
function intrastatValues(l: LineState): string {
  return [
    l.intrastat_cn8_code ? t('stock.receipt.intrastat_code', { code: l.intrastat_cn8_code }) : '',
    l.intrastat_country_of_origin ? t('stock.receipt.intrastat_country', { code: l.intrastat_country_of_origin }) : '',
  ].filter(Boolean).join(', ')
}
function matchLabel(l: LineState): string {
  if (l.stock_item_id == null) return l.uncoded ? t('stock.receipt.match_uncoded') : l.seller_item_code ? t('stock.receipt.match_none') : ''
  if (l.stock_item_id !== l.matched_stock_item_id || !l.match_source) return ''
  return t(`stock.receipt.match_${l.match_source}`)
}
// Řádek naskladňovaný na kartu nemůže být zároveň vedlejším nákladem.
const visibleCosts = computed(() => costs.value.filter(c =>
  !lines.value.some(l => l.purchase_invoice_item_id === c.purchase_invoice_item_id && l.stock_item_id != null)))

const invalidExternalCost = computed(() => methodA.value && includeLandedCosts.value && externalCosts.value.some(cost =>
  !cost.purchase_invoice_id || !cost.purchase_invoice_item_id || !(Number(cost.amount) >= 0.01)
  || Number(cost.amount) > 999_999_999_999.99
  || (cost.purchase_invoice_id === props.purchaseInvoiceId && receivedItemIds.value.includes(cost.purchase_invoice_item_id)),
))
const canSubmit = computed(() =>
  !!warehouseId.value
  && !invalidExternalCost.value
  && !hasOver.value
  && !lines.value.some(l => l.recalculating || recalcBlocks(l))
  && lines.value.some(l => l.stock_item_id != null && Number(l.quantity) > 0),
)

async function submit() {
  if (!canSubmit.value) return
  saving.value = true
  error.value = ''
  try {
    const document = await stockApi.receiptCreate(props.purchaseInvoiceId, {
      warehouse_id: warehouseId.value!,
      doc_date: docDate.value,
      lines: lines.value
        .filter(l => l.stock_item_id != null && Number(l.quantity) > 0)
        .map(l => ({
          purchase_invoice_item_id: l.purchase_invoice_item_id,
          stock_item_id: l.stock_item_id!,
          quantity: l.quantity,
          unit_cost: l.unit_cost || undefined,
          remember_seller_code: canWriteCards && canRemember(l) && l.remember ? true : undefined,
          fill_intrastat: canWriteCards && l.fill_intrastat && intrastatValues(l) !== '' ? true : undefined,
        })),
      landed_costs: includeLandedCosts.value && (!methodA.value || canLinkLandedCosts.value)
        ? [
            ...visibleCosts.value.filter(c => c.include && Number(c.amount) > 0).map(c => ({
              ...(methodA.value ? {
                purchase_invoice_id: props.purchaseInvoiceId, customs_document_number: c.customs_document_number,
              } : {}),
              purchase_invoice_item_id: c.purchase_invoice_item_id,
              description: c.description,
              amount: Number(c.amount),
              allocation: c.allocation,
            })),
            ...(methodA.value ? externalCosts.value.map(c => ({ ...c, amount: Number(c.amount) })) : []),
          ]
        : undefined,
    })
    toast.success(t('common.saved'))
    emit('created', document)
  } catch (e: any) {
    const err = e?.response?.data?.error
    const code = err?.code
    if (code === 'over_receipt' || code === 'stock.error.over_receipt') {
      // M4: detail je v `items` (Json::error payload), ne v `remaining` na kořeni erroru.
      const remaining = Array.isArray(err?.items) ? (err.items[0]?.remaining ?? '') : ''
      error.value = t('stock.receipt.over_receipt', { remaining })
    } else {
      error.value = err?.message || t('common.error')
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="fixed inset-0 bg-black/40 z-50 flex items-start justify-center p-4 overflow-y-auto" @click.self="emit('close')">
    <div class="bg-surface rounded-xl shadow-lg max-w-3xl w-full my-8">
      <header class="px-5 py-4 border-b border-neutral-200 flex items-center justify-between gap-3">
        <h3 class="text-lg font-semibold">{{ t('stock.receipt.modal_title') }}</h3>
        <button @click="emit('close')" class="cursor-pointer text-neutral-400 hover:text-neutral-700 text-2xl leading-none">&times;</button>
      </header>

      <div class="p-5 space-y-4">
        <div v-if="loading" class="text-center text-neutral-500 py-8 text-sm">{{ t('common.loading') }}</div>
        <template v-else-if="proposal">
          <div v-if="proposal.pf_changed_after_receipt" class="px-3 py-2 rounded-md bg-warning-50 border border-warning-500/30 text-warning-700 text-sm">
            {{ t('stock.receipt.pf_changed_warning') }}
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('stock.receipt.field_warehouse') }}</label>
              <select v-model="warehouseId" class="w-full h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm">
                <option :value="null">—</option>
                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('stock.receipt.field_date') }}</label>
              <DateInput v-model="docDate" class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
            </div>
          </div>

          <div class="border border-neutral-200 rounded-lg overflow-hidden">
            <div v-for="(l, i) in lines" :key="l.purchase_invoice_item_id" class="p-3 border-b border-neutral-100 last:border-b-0 space-y-2">
              <div class="text-sm font-medium">{{ l.description }}</div>
              <div v-if="l.seller_item_code || matchLabel(l)" class="flex flex-wrap items-center gap-2 text-xs text-neutral-500">
                <span v-if="l.seller_item_code">{{ t('stock.receipt.seller_code', { code: l.seller_item_code }) }}</span>
                <span v-if="matchLabel(l)" class="px-1.5 py-0.5 rounded"
                  :class="l.stock_item_id == null || isSuggestion(l) ? 'bg-warning-50 text-warning-700' : 'bg-success-50 text-success-600'">{{ matchLabel(l) }}</span>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-start">
                <div class="sm:col-span-6">
                  <SearchableSelect
                    :model-value="l.stock_item_id"
                    :options="rowOptions[i] ?? []"
                    remote
                    :loading="rowLoading[i]"
                    :selected-option="l.option"
                    :placeholder="t('stock.documents.col_item')"
                    :no-results-label="t('common.no_results')"
                    @search="(q: string) => onSearch(i, q)"
                    @update:model-value="(v: number | null) => onSelect(i, v)"
                  />
                  <button v-if="!l.stock_item_id && !l.creatingNew" type="button" @click="l.creatingNew = true"
                    :class="btnOutline('primary')" class="!h-7 !px-2 !text-xs mt-1">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                    {{ t('stock.receipt.field_new_item') }}
                  </button>
                  <div v-if="l.creatingNew" class="flex items-center gap-1.5 mt-1">
                    <input v-model="l.newName" type="text" class="flex-1 h-8 px-2 border border-neutral-300 rounded-md text-xs" />
                    <button type="button" @click="createNewItem(i)" :disabled="creatingItem[i]" :class="btnFilled('primary')" class="!h-8 !px-2 !text-xs">
                      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                      {{ t('common.create') }}
                    </button>
                  </div>
                </div>
                <div class="sm:col-span-3">
                  <label class="block text-[10px] text-neutral-400">{{ t('stock.receipt.col_remaining') }}: {{ l.remaining }}</label>
                  <input v-model="l.quantity" type="number" step="0.001" min="0"
                    :class="['w-full h-9 px-2 border rounded-md text-right font-mono text-sm', lineOver(l) ? 'border-danger-400 bg-danger-50' : 'border-neutral-300']" />
                  <p v-if="lineOver(l)" class="text-[10px] text-danger-500 mt-0.5">{{ t('stock.receipt.over_receipt', { remaining: l.remaining }) }}</p>
                </div>
                <div class="sm:col-span-3">
                  <label class="block text-[10px] text-neutral-400">{{ t('stock.receipt.col_unit_cost') }}</label>
                  <input v-model="l.unit_cost" type="number" step="0.000001" min="0"
                    class="w-full h-9 px-2 border border-neutral-300 rounded-md text-right font-mono text-sm" />
                </div>
              </div>
              <p v-if="recalcBlocks(l)" data-test="recalc-failed" class="text-xs text-danger-500">{{ t('stock.receipt.recalc_failed') }}</p>
              <label v-if="canWriteCards && canRemember(l)" class="inline-flex items-center gap-2 text-xs cursor-pointer">
                <input v-model="l.remember" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                {{ t('stock.receipt.remember_code', { code: l.seller_item_code }) }}
              </label>
              <p v-else-if="canRemember(l)" class="text-xs text-neutral-500">{{ t('stock.receipt.remember_no_right') }}</p>
              <p v-if="canWriteCards && canRemember(l) && l.remember && codeMovesFrom(l)" class="text-xs text-warning-700">
                {{ t('stock.receipt.remember_moves_from', { cards: codeMovesFrom(l) }) }}
              </p>
              <label v-if="canWriteCards && l.stock_item_id != null && intrastatValues(l)" class="flex items-center gap-2 text-xs cursor-pointer">
                <input v-model="l.fill_intrastat" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                {{ t('stock.receipt.intrastat_fill', { values: intrastatValues(l) }) }}
              </label>
            </div>
          </div>

          <p v-if="calendar === null" class="text-xs text-neutral-500">{{ t('stock.perpetual.load_error') }}</p>
          <p v-else-if="methodA && !canLinkLandedCosts" class="text-xs text-neutral-500">
            {{ t('stock.landed_source.permission') }}
          </p>
          <div v-if="calendar !== null && (methodA ? canLinkLandedCosts : visibleCosts.length > 0)" class="border-t border-neutral-100 pt-3">
            <label class="inline-flex items-center gap-2 text-sm cursor-pointer">
              <input v-model="includeLandedCosts" data-test="include-landed-costs" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('stock.receipt.landed_costs_checkbox') }}
            </label>
            <div v-if="includeLandedCosts" class="mt-2 space-y-2">
              <div v-for="c in visibleCosts" :key="c.purchase_invoice_item_id" class="space-y-2 text-sm">
                <div class="flex items-center gap-2">
                  <input v-model="c.include" :data-test="`landed-candidate-${c.purchase_invoice_item_id}`" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
                  <span class="flex-1 truncate">{{ c.description }}</span>
                  <span class="font-mono text-neutral-500">{{ formatMoney(Number(c.amount) || 0) }}</span>
                  <select v-model="c.allocation" class="h-8 px-1.5 border border-neutral-300 rounded-md bg-surface text-xs">
                    <option value="by_value">{{ t('stock.documents.allocation_by_value') }}</option>
                    <option value="by_qty">{{ t('stock.documents.allocation_by_qty') }}</option>
                    <option v-if="methodA" value="by_weight">{{ t('stock.documents.allocation_by_weight') }}</option>
                  </select>
                </div>
                <label v-if="methodA && c.include" class="block max-w-sm text-sm">
                  {{ t('stock.landed_source.customs_document') }}
                  <input v-model.trim="c.customs_document_number" type="text" maxlength="96" :disabled="saving"
                    class="form-input mt-1 w-full" />
                </label>
              </div>
              <template v-if="methodA">
                <div v-for="(cost, index) in externalCosts" :key="index" class="space-y-2 border-t border-neutral-100 pt-2">
                  <LandedCostSourcePicker
                    :invoice-id="cost.purchase_invoice_id" :item-id="cost.purchase_invoice_item_id"
                    :excluded-invoice-id="purchaseInvoiceId" :excluded-item-ids="receivedItemIds"
                    :disabled="saving" @change="updateSource(cost, $event)" />
                  <label class="block max-w-sm text-sm">
                    {{ t('stock.landed_source.customs_document') }}
                    <input v-model.trim="cost.customs_document_number" data-test="landed-customs-document" type="text" maxlength="96"
                      :disabled="saving" class="form-input mt-1 w-full" />
                  </label>
                  <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-center gap-2">
                    <input v-model="cost.amount" data-test="landed-external-amount" type="number" step="0.01" min="0.01" max="999999999999.99"
                      class="form-input min-w-0" :aria-label="t('stock.documents.landed_cost_amount')"
                      :placeholder="t('stock.landed_source.amount')" :disabled="saving" />
                    <select v-model="cost.allocation" class="form-select min-w-0" :disabled="saving"
                      :aria-label="t('stock.documents.landed_cost_allocation')">
                      <option value="by_value">{{ t('stock.documents.allocation_by_value') }}</option>
                      <option value="by_qty">{{ t('stock.documents.allocation_by_qty') }}</option>
                      <option v-if="methodA" value="by_weight">{{ t('stock.documents.allocation_by_weight') }}</option>
                    </select>
                    <button type="button" :class="btnOutline('danger')" :disabled="saving" @click="externalCosts.splice(index, 1)">
                      <TabIcon name="trash" />{{ t('common.delete') }}
                    </button>
                  </div>
                </div>
                <button type="button" :class="btnOutline('neutral')" data-test="add-external-landed-cost"
                  :disabled="saving" @click="externalCosts.push({ description: '', amount: '', allocation: 'by_value' })">
                  <TabIcon name="plus" />{{ t('stock.landed_source.add_invoice') }}
                </button>
              </template>
            </div>
          </div>

          <div v-if="error" class="text-sm text-danger-500">{{ error }}</div>
        </template>
      </div>

      <footer class="px-5 py-4 border-t border-neutral-200 flex justify-end gap-2">
        <button @click="emit('close')" :class="btnOutline('neutral')">{{ t('common.cancel') }}</button>
        <button @click="submit" :disabled="!canSubmit || saving" :class="btnFilled('success')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.checkCircle" /></svg>
          {{ saving ? t('common.saving') : t('stock.receipt.submit') }}
        </button>
      </footer>
    </div>
  </div>
</template>
