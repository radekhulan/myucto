<script setup lang="ts">
import { ref, reactive, computed, onMounted, onBeforeUnmount, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { stockApi, type StockTake, type Warehouse, type WarehouseLocation, type StockCycleCount, type StockItemSearchResult } from '@/api/stock'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatDate } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import { appIsoDate } from '@/utils/date'
import DateInput from '@/components/ui/DateInput.vue'
import { catalogJobsApi, type CatalogJob } from '@/api/catalogJobs'
import CatalogJobProgress from '@/components/stock/CatalogJobProgress.vue'
import { eshopApi, type Category } from '@/api/eshop'
import { indentedCategoryLabel } from '@/utils/categoryLabel'
import StockScanBar from '@/components/stock/StockScanBar.vue'
import { parseScanInput, scannedBaseQty, countScanTarget, addCountedQty, formatQty, stepQty, scanFeedback } from './stockScan'
import { codeLabel } from '@/utils/codeLabel'

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const route = useRoute()
const router = useRouter()

const id = computed<number | null>(() => (route.params.id ? Number(route.params.id) : null))

// ── Seznam (bez :id) ────────────────────────────────────────────────────
const takes = ref<StockTake[]>([])
const cycles = ref<StockCycleCount[]>([])
const warehouses = ref<Warehouse[]>([])
const locations = ref<WarehouseLocation[]>([])
const takeLocationFilter = ref<number | null>(null)
const listLoading = ref(false)
const listFailed = ref(false)
const locationById = computed(() => new Map(locations.value.map(location => [location.id, `${location.code} - ${location.name}`])))
const locationFilterOptions = computed(() => locations.value.map(location => ({
  value: location.id, label: locationName(location.id), secondary: warehouseName(location.warehouse_id),
})))
let listRequest = 0

async function loadTakes() {
  const request = ++listRequest
  listLoading.value = true
  listFailed.value = false
  try {
    const result = await stockApi.listTakes(takeLocationFilter.value === null ? {} : { location_id: takeLocationFilter.value })
    if (request === listRequest) takes.value = result
  } catch {
    if (request === listRequest) listFailed.value = true
  } finally {
    if (request === listRequest) listLoading.value = false
  }
}
async function loadCycles() {
  try { cycles.value = await stockApi.listCycleCounts() } catch { cycles.value = [] }
}
async function loadList() {
  await Promise.all([loadTakes(), loadCycles()])
}

const createOpen = ref(false)

/**
 * Escape zavírá dialog nové inventury. Ten je psaný ručně (ne sdílený Modal.vue,
 * který Escape umí), takže z něj šlo ven jen křížkem nebo Zrušit.
 */
function onCreateEscape(e: KeyboardEvent) {
  if (e.key === 'Escape' && createOpen.value) {
    e.stopPropagation()
    createOpen.value = false
  }
}
onMounted(() => document.addEventListener('keydown', onCreateEscape))
onBeforeUnmount(() => document.removeEventListener('keydown', onCreateEscape))
const createForm = reactive({
  warehouse_id: null as number | null,
  location_id: null as number | null,
  take_date: appIsoDate(),
  note: '',
  counting_method: 'physical_count',
  responsible_count_name: '',
  responsible_inventory_name: '',
})
const createLocationOptions = computed(() => locations.value
  .filter(location => location.is_active && location.warehouse_id === createForm.warehouse_id)
  .map(location => ({ value: location.id, label: locationName(location.id) })))
const creating = ref(false)
const cycleOpen = ref(false)
const cycle = ref<StockCycleCount | null>(null)
const cycleForm = reactive({ warehouse_id: null as number | null, location_id: null as number | null, category_id: null as number | null, take_date: appIsoDate(), note: '' })
// Rozsah cyklické inventury: kategorie včetně podkategorií (archivované se nenabízejí).
const categories = ref<Category[]>([])
async function createCycle() {
  if (!cycleForm.warehouse_id) return
  try {
    cycle.value = await stockApi.createCycleCount({ warehouse_id: cycleForm.warehouse_id, location_id: cycleForm.location_id, category_id: cycleForm.category_id, take_date: cycleForm.take_date, note: cycleForm.note || undefined })
    cycleOpen.value = true
    await loadCycles()
  } catch (e: any) { toast.error(e?.response?.data?.error?.message || t('common.error')) }
}
async function openCycle(row: StockCycleCount) {
  flushAutosave()
  await scanQueue
  try { cycle.value = await stockApi.getCycleCount(row.id); cycleOpen.value = true } catch (e: any) { toast.error(e?.response?.data?.error?.message || t('common.error')) }
}
async function saveCycle(close = false) {
  if (!cycle.value) return
  cancelAutosave()
  try {
    cycle.value = await stockApi.updateCycleCount(cycle.value.id, countPayload(cycle.value.lines))
    if (close) cycle.value = await stockApi.closeCycleCount(cycle.value.id)
    await loadCycles()
    toast.success(t('common.saved'))
  } catch (e: any) { toast.error(e?.response?.data?.error?.message || t('common.error')) }
}
async function createTake() {
  if (!createForm.warehouse_id) return
  creating.value = true
  try {
    const take = await stockApi.createTake({
      warehouse_id: createForm.warehouse_id,
      location_id: createForm.location_id ?? undefined,
      take_date: createForm.take_date,
      note: createForm.note || undefined,
      counting_method: createForm.counting_method,
      responsible_count_name: createForm.responsible_count_name,
      responsible_inventory_name: createForm.responsible_inventory_name,
    })
    createOpen.value = false
    router.push(`/stock/takes/${take.id}`)
  } catch (e: any) {
    const err = e?.response?.data?.error
    const code = String(err?.code ?? '')
    const existingId = err?.items?.stock_take_id
    if (code.endsWith('stock_take_in_progress')) {
      toast.warning(t('stock.takes.already_in_progress'))
      if (existingId) { createOpen.value = false; router.push(`/stock/takes/${existingId}`) }
    } else if (code.endsWith('stock_take_exists')) {
      // Inventura pro sklad+datum už existuje → otevři ji místo syrové chyby.
      toast.warning(err?.message || t('common.error'))
      if (existingId) { createOpen.value = false; router.push(`/stock/takes/${existingId}`) }
    } else {
      toast.error(err?.message || t('common.error'))
    }
  } finally {
    creating.value = false
  }
}

// ── Wizard (s :id) ──────────────────────────────────────────────────────
const take = ref<StockTake | null>(null)
const wizLoading = ref(false)
const starting = ref(false)
const cancellingPreparation = ref(false)
const preparationJob = computed<CatalogJob | null>(() => take.value?.preparation_job ?? null)
const preparing = computed(() => take.value?.status === 'preparing')
const preparationFailed = computed(() => ['failed', 'cancelled'].includes(preparationJob.value?.status ?? ''))
const preparationRunning = computed(() => preparing.value && !preparationFailed.value)
let preparationTimer: ReturnType<typeof setTimeout> | undefined
let disposed = false
const closing = ref(false)
const savingLines = ref(false)

const step = computed<'setup' | 'counting' | 'recap'>(() => {
  if (!take.value) return 'setup'
  if (take.value.status === 'draft' || preparing.value) return 'setup'
  if (take.value.status === 'counting') return 'counting'
  return 'recap'
})

async function loadTake(silent = false) {
  if (!id.value) return
  const requestedId = id.value
  if (!silent) wizLoading.value = true
  try {
    const result = await stockApi.getTake(requestedId)
    if (!disposed && requestedId === id.value) take.value = result
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally { if (!silent) wizLoading.value = false }
}

async function startCounting() {
  if (!id.value) return
  starting.value = true
  try {
    take.value = await stockApi.startTake(id.value)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally { starting.value = false }
}

async function pollPreparation() {
  if (!id.value || !preparationRunning.value || disposed) return
  await loadTake(true)
  if (preparationRunning.value && !disposed) preparationTimer = setTimeout(() => { void pollPreparation() }, 1200)
}
async function cancelPreparation() {
  if (!id.value) return
  cancellingPreparation.value = true
  try { await catalogJobsApi.cancelTakePreparation(id.value); await loadTake() } catch (e: any) { toast.error(e?.response?.data?.error?.message || t('common.error')) } finally { cancellingPreparation.value = false }
}
async function retryPreparation() {
  if (!id.value) return
  try { await catalogJobsApi.retryTakePreparation(id.value); await loadTake() } catch (e: any) { toast.error(e?.response?.data?.error?.message || t('common.error')) }
}

function takeAllExpected() {
  if (!take.value?.lines) return
  for (const l of take.value.lines) l.counted_qty = l.expected_qty
}

async function saveProgress() {
  if (!id.value || !take.value?.lines) return
  cancelAutosave()
  savingLines.value = true
  try {
    take.value = await stockApi.updateTake(id.value, countPayload(take.value.lines))
    toast.success(t('common.saved'))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally { savingLines.value = false }
}

// Karta, která na skladu nikdy nebyla, v inventuře řádek nemá — když ji na skladu najdou, přidá se ručně.
const addItemPick = ref<number | null>(null)
const addItemResults = ref<StockItemSearchResult[]>([])
const addItemLoading = ref(false)
const addingItem = ref(false)
let addItemSearchSeq = 0
const addItemOptions = computed(() => {
  const present = new Set((take.value?.lines ?? []).map(l => l.stock_item_id))
  return addItemResults.value
    .filter(i => !present.has(i.id) && (take.value?.location_id == null || (i.tracking_mode ?? 'none') === 'none'))
    .map(i => ({ value: i.id, label: `${i.sku} ${i.name}` }))
})
async function searchAddItem(query: string) {
  const seq = ++addItemSearchSeq
  addItemLoading.value = true
  try {
    const found = await stockApi.searchItems(query, 30)
    if (seq === addItemSearchSeq) addItemResults.value = found
  } catch {
    if (seq === addItemSearchSeq) addItemResults.value = []
  } finally {
    if (seq === addItemSearchSeq) addItemLoading.value = false
  }
}
async function addItem(itemId: number | null) {
  try {
    await addItemToTake(itemId)
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  }
}
/** Přidá kartu do inventury (s uložením rozpočítaných řádků); chybu nechá volajícímu. */
async function addItemToTake(itemId: number | null) {
  if (!id.value || !take.value?.lines || itemId == null) return
  cancelAutosave()
  addingItem.value = true
  try {
    take.value = await stockApi.updateTake(id.value, countPayload(take.value.lines), [itemId])
  } finally {
    addingItem.value = false
    addItemPick.value = null
  }
}

function countPayload(lines: Array<{ id: number; counted_qty: string | number | null; surplus_unit_cost: string | number | null }>) {
  return lines.map(l => ({ id: l.id, counted_qty: l.counted_qty, surplus_unit_cost: l.surplus_unit_cost }))
}
function errorText(e: any): string {
  return e?.response?.data?.error?.message || t('common.error')
}

// Čtečka při počítání: kód + Enter přičte počet ke kartě (inventura i cyklická inventura).
type CountKind = 'take' | 'cycle'
const scanBar = ref<InstanceType<typeof StockScanBar> | null>(null)
const scanBusy = ref(false)
const scanStatus = ref<{ ok: boolean; text: string } | null>(null)
const scanChoices = ref<{ kind: CountKind; code: string; multiplier: number; items: StockItemSearchResult[] } | null>(null)
const lastScanned = ref<{ kind: CountKind; lineId: number } | null>(null)
let scanQueue: Promise<void> = Promise.resolve()

function countLines(kind: CountKind) {
  return kind === 'take' ? take.value?.lines ?? null : cycle.value?.lines ?? null
}
function isLastScanned(kind: CountKind, lineId: number) {
  return lastScanned.value?.kind === kind && lastScanned.value.lineId === lineId
}
function scanFailed(text: string) {
  scanFeedback(false)
  scanStatus.value = { ok: false, text }
}

function onScan(kind: CountKind, raw: string) {
  // Skeny zpracovat postupně: dva rychlé skeny téže karty mimo inventuru by ji přidaly dvakrát.
  scanQueue = scanQueue.then(() => resolveScan(kind, raw))
}

async function resolveScan(kind: CountKind, raw: string) {
  const parsed = parseScanInput(raw)
  if (!parsed) return
  scanBusy.value = true
  scanChoices.value = null
  try {
    const warehouseId = kind === 'take' ? take.value?.warehouse_id : cycle.value?.warehouse_id
    const items = await stockApi.scanItems(parsed.code, warehouseId ?? null)
    if (items.length === 0) {
      scanFailed(t('stock.scan.not_found', { code: parsed.code }))
    } else if (items.length > 1) {
      scanFailed(t('stock.scan.ambiguous', { code: parsed.code }))
      scanChoices.value = { kind, code: parsed.code, multiplier: parsed.multiplier, items }
    } else {
      await applyCountScan(kind, items[0], parsed.multiplier, parsed.code)
    }
  } catch (e: any) {
    scanFailed(errorText(e))
  } finally {
    scanBusy.value = false
  }
}

function chooseScan(item: StockItemSearchResult) {
  const choice = scanChoices.value
  scanChoices.value = null
  if (choice) {
    scanQueue = scanQueue.then(async () => {
      try { await applyCountScan(choice.kind, item, choice.multiplier, choice.code) } catch (e: any) { scanFailed(errorText(e)) }
    })
  }
  scanBar.value?.focus()
}

async function applyCountScan(kind: CountKind, item: StockItemSearchResult, multiplier: number, code: string) {
  let target = countScanTarget(countLines(kind) ?? [], item.id)
  if (target.kind === 'ambiguous') return scanFailed(t('stock.takes.scan_tracked', { name: item.name }))
  if (target.kind === 'missing') {
    // Cyklická inventura má rozsah daný přípravou, kartu do ní dodatečně přidat nejde.
    if (kind === 'cycle') return scanFailed(t('stock.cycles.scan_not_in_cycle', { code }))
    await addItemToTake(item.id)
    target = countScanTarget(countLines(kind) ?? [], item.id)
    if (target.kind !== 'found') return scanFailed(t('stock.scan.not_found', { code }))
  }
  const line = countLines(kind)![target.index]
  const qty = scannedBaseQty(item, multiplier)
  line.counted_qty = addCountedQty(line.counted_qty, qty)
  lastScanned.value = { kind, lineId: line.id }
  scanFeedback(true)
  scanStatus.value = { ok: true, text: t('stock.scan.added', { qty: formatQty(qty), unit: item.unit, name: item.name, total: line.counted_qty }) }
  scheduleAutosave(kind)
  await nextTick()
  document.querySelector(`[data-scan-line="${kind}-${line.id}"]`)?.scrollIntoView({ block: 'nearest' })
  scanBar.value?.focus()
}

function changeCounted(line: { counted_qty: string | null }, delta: number) {
  line.counted_qty = stepQty(line.counted_qty == null ? '' : String(line.counted_qty), delta)
}

// Průběžné uložení po skenech: jedno volání po ~1,5 s klidu, ať se rozpočítaná práce
// neztratí a API se nevolá po každém kódu. Odpověď nepřepisuje řádky, aby nezmizely
// skeny načtené mezitím.
const AUTOSAVE_MS = 1500
let autosaveTimer: ReturnType<typeof setTimeout> | undefined
let autosavePending: (() => Promise<void>) | null = null

function scheduleAutosave(kind: CountKind) {
  cancelAutosave()
  const subject = kind === 'take' ? take.value : cycle.value
  if (!subject) return
  autosavePending = async () => {
    try {
      if (kind === 'take' && subject.status === 'counting' && subject.lines) await stockApi.updateTake(subject.id, countPayload(subject.lines))
      else if (kind === 'cycle' && subject.status === 'counting' && subject.lines) await stockApi.updateCycleCount(subject.id, countPayload(subject.lines))
    } catch (e: any) {
      scanFailed(t('stock.takes.autosave_failed', { error: errorText(e) }))
    }
  }
  autosaveTimer = setTimeout(flushAutosave, AUTOSAVE_MS)
}
function cancelAutosave() {
  if (autosaveTimer) clearTimeout(autosaveTimer)
  autosaveTimer = undefined
  autosavePending = null
}
function flushAutosave() {
  const save = autosavePending
  cancelAutosave()
  if (save) scanQueue = scanQueue.then(save)
}

const diffLines = computed(() => (take.value?.lines ?? []).filter(l => l.diff_qty != null && Number(l.diff_qty) !== 0))

async function closeTake() {
  if (!id.value) return
  if (!confirm(t('stock.takes.close_confirm'))) return
  cancelAutosave()
  closing.value = true
  try {
    // M2: nejdřív ulož napočítané stavy (jinak by se inventura uzavřela jako by nic
    // nenapočítala → žádné rozdílové doklady). Až pak uzavři.
    if (take.value?.status === 'counting' && take.value.lines) {
      await stockApi.updateTake(id.value, countPayload(take.value.lines))
    }
    const res = await stockApi.closeTake(id.value)
    take.value = res
    toast.success(t('common.saved'))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally { closing.value = false }
}

onMounted(async () => {
  try { [warehouses.value, locations.value] = await Promise.all([stockApi.listWarehouses(true), stockApi.listLocations()]) } catch { warehouses.value = []; locations.value = [] }
  // Strom kategorií čte e-shop endpoint; bez práva číst e-shop výběr kategorie chybí (žádné 403).
  if (auth.canRead('eshop')) eshopApi.listCategories().then(list => { categories.value = list.filter(c => !c.archived) }).catch(() => { categories.value = [] })
  if (id.value) await loadTake()
  else await loadList()
})
onBeforeUnmount(() => { disposed = true; if (preparationTimer) clearTimeout(preparationTimer); flushAutosave() })

// TakeWizard slouží pro /stock/takes i /stock/takes/:id — Vue Router recykluje stejnou
// instanci, takže onMounted se při router.push (po vytvoření / klik na řádek / zpět na seznam)
// znovu nespustí. Bez tohoto watche zůstane detail prázdný do ručního refreshe.
watch(id, async (newId, oldId) => {
  if (newId === oldId) return
  flushAutosave()
  scanStatus.value = null
  scanChoices.value = null
  lastScanned.value = null
  if (newId) {
    await loadTake()
  } else {
    take.value = null
    await loadList()
  }
})
watch(preparationRunning, (value) => { if (preparationTimer) clearTimeout(preparationTimer); if (value) void pollPreparation() })
watch(cycleOpen, (open) => {
  if (open) return
  flushAutosave()
  scanStatus.value = null
  scanChoices.value = null
  lastScanned.value = null
})
watch(() => cycleForm.warehouse_id, () => { cycleForm.location_id = null })
watch(() => createForm.warehouse_id, () => { createForm.location_id = null })
watch(takeLocationFilter, () => { if (!id.value) void loadTakes() })

function warehouseName(wid: number): string {
  return warehouses.value.find(w => w.id === wid)?.name ?? `#${wid}`
}
function locationName(locationId: number): string {
  return locationById.value.get(locationId) ?? `#${locationId}`
}
const STATUS_BADGE: Record<string, string> = {
  draft: 'bg-neutral-100 text-neutral-600',
  preparing: 'bg-primary-50 text-primary-700',
  counting: 'bg-warning-50 text-warning-600',
  closed: 'bg-success-50 text-success-600',
}
</script>

<template>
  <div>
    <!-- Seznam inventur -->
    <template v-if="!id">
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div>
          <h1 class="text-2xl font-semibold">{{ t('stock.takes.title') }}</h1>
          <p class="text-sm text-neutral-500 mt-0.5">{{ t('stock.takes.subtitle') }}</p>
        </div>
        <button v-if="auth.canWrite('stock.take')" @click="createOpen = true" :class="btnFilled('primary')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
          {{ t('stock.takes.new') }}
        </button>
      </div>

      <div v-if="locationFilterOptions.length" class="mb-3 max-w-sm">
        <label for="stock-take-location-filter" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_location') }}</label>
        <SearchableSelect v-model="takeLocationFilter" input-id="stock-take-location-filter" :options="locationFilterOptions"
          :placeholder="t('stock.takes.all_locations')" :clear-label="t('common.empty_state.clear_filters')" :no-results-label="t('common.no_results')" />
      </div>
      <div v-if="listLoading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>
      <EmptyState v-else-if="listFailed" boxed variant="failed" @action="loadTakes" />
      <EmptyState v-else-if="takes.length === 0" boxed icon="clipboardCheck"
        :variant="takeLocationFilter === null ? 'empty' : 'filtered'"
        :title="t(takeLocationFilter === null ? 'stock.takes.empty_title' : 'stock.takes.location_empty')"
        :message="takeLocationFilter === null ? t('stock.takes.empty_hint') : undefined"
        :cta="takeLocationFilter === null && auth.canWrite('stock.take') ? t('stock.takes.new') : undefined"
        @action="takeLocationFilter === null ? (createOpen = true) : (takeLocationFilter = null)" />
      <div v-else class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('stock.takes.field_date') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('stock.documents.col_warehouse') }}</th>
              <th class="px-3 py-2 text-center font-medium">{{ t('stock.documents.col_status') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="tk in takes" :key="tk.id" class="cursor-pointer hover:bg-neutral-50" @click="router.push(`/stock/takes/${tk.id}`)">
              <td class="px-3 py-2 whitespace-nowrap">
                <RouterLink class="row-link" :to="`/stock/takes/${tk.id}`" @click.stop @auxclick.stop>{{ formatDate(tk.take_date) }}</RouterLink>
              </td>
              <td class="px-3 py-2">
                {{ warehouseName(tk.warehouse_id) }}
                <div v-if="tk.location_id != null" class="text-xs text-neutral-500">{{ locationName(tk.location_id) }}</div>
              </td>
              <td class="px-3 py-2 text-center">
                <span class="text-xs px-2 py-0.5 rounded font-medium" :class="STATUS_BADGE[tk.status]">{{ codeLabel(t, 'stock.take_status', tk.status) }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="mt-4 bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <div class="px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-2">
          <div><h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('stock.cycles.title') }}</h2><p class="text-xs text-neutral-400 mt-0.5">{{ t('stock.cycles.hint') }}</p></div>
          <div class="flex flex-wrap gap-2">
            <select v-model="cycleForm.warehouse_id" data-testid="cycle-warehouse" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm"><option :value="null">{{ t('stock.takes.field_warehouse') }}</option><option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option></select>
            <select v-model="cycleForm.location_id" :disabled="!cycleForm.warehouse_id" class="h-9 px-2 border border-neutral-300 rounded-md bg-surface text-sm"><option :value="null">{{ t('stock.cycles.all_locations') }}</option><option v-for="location in locations.filter(l => l.is_active && l.warehouse_id === cycleForm.warehouse_id)" :key="location.id" :value="location.id">{{ location.code }} - {{ location.name }}</option></select>
            <select v-if="categories.length" v-model="cycleForm.category_id" data-testid="cycle-category" :title="t('stock.cycles.category_scope')" :aria-label="t('stock.cycles.category_scope')" class="h-9 max-w-56 px-2 border border-neutral-300 rounded-md bg-surface text-sm"><option :value="null">{{ t('stock.cycles.all_categories') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ indentedCategoryLabel(c) }}</option></select>
            <button v-if="auth.canWrite('stock.take')" type="button" data-testid="cycle-create" @click="createCycle" :disabled="!cycleForm.warehouse_id" :class="btnFilled('primary')"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>{{ t('stock.cycles.new') }}</button>
          </div>
        </div>
        <div v-if="cycles.length === 0" class="px-5 py-5 text-sm text-neutral-400">{{ t('stock.cycles.empty') }}</div>
        <button v-for="row in cycles" :key="row.id" type="button" data-testid="cycle-row" @click="openCycle(row)" class="w-full px-5 py-3 border-t border-neutral-100 flex flex-wrap items-center justify-between gap-2 text-left hover:bg-neutral-50">
          <span>{{ warehouseName(row.warehouse_id) }} · {{ formatDate(row.take_date) }}<span v-if="row.category_name" class="text-neutral-500"> · {{ t('stock.cycles.scope_category', { name: row.category_name }) }}</span></span><span class="text-xs px-2 py-0.5 rounded bg-neutral-100 text-neutral-600">{{ t(`stock.cycles.status.${row.status}`) }}</span>
        </button>
      </div>

      <!-- Modal: nová inventura -->
      <div v-if="createOpen" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" @click.self="createOpen = false">
        <div class="bg-surface rounded-xl shadow-lg max-w-md w-full p-5">
          <h3 class="text-lg font-semibold mb-3">{{ t('stock.takes.new') }}</h3>
          <div class="space-y-3">
            <div>
              <label for="stock-take-warehouse" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_warehouse') }}</label>
              <select id="stock-take-warehouse" v-model="createForm.warehouse_id" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                <option :value="null">—</option>
                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
              </select>
            </div>
            <div v-if="createLocationOptions.length">
              <label for="stock-take-location" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_location') }}</label>
              <SearchableSelect v-model="createForm.location_id" input-id="stock-take-location" :options="createLocationOptions"
                :placeholder="t('stock.cycles.all_locations')" :clear-label="t('stock.locations.clear_selection')" :no-results-label="t('common.no_results')" />
              <p v-if="createForm.location_id !== null" class="mt-1 text-xs text-neutral-500">{{ t('stock.takes.location_untracked_hint') }}</p>
            </div>
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_date') }}</label>
              <DateInput v-model="createForm.take_date" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            </div>
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_note') }}</label>
              <textarea v-model="createForm.note" rows="2" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
            </div>
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_counting_method') }}</label>
              <select v-model="createForm.counting_method" class="w-full h-10 px-3 border border-neutral-300 rounded-md bg-surface text-sm">
                <option value="physical_count">{{ t('stock.takes.method_physical_count') }}</option>
                <option value="measurement">{{ t('stock.takes.method_measurement') }}</option>
                <option value="weighing">{{ t('stock.takes.method_weighing') }}</option>
                <option value="other">{{ t('stock.takes.method_other') }}</option>
              </select>
            </div>
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_responsible_count') }}</label>
              <input v-model="createForm.responsible_count_name" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            </div>
            <div>
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.field_responsible_inventory') }}</label>
              <input v-model="createForm.responsible_inventory_name" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
            </div>
          </div>
          <div class="flex justify-end gap-2 mt-4">
            <button @click="createOpen = false" :class="btnOutline('neutral')">{{ t('common.cancel') }}</button>
            <button @click="createTake" :disabled="creating || !createForm.warehouse_id || !createForm.responsible_count_name || !createForm.responsible_inventory_name" :class="btnFilled('primary')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
              {{ creating ? t('common.saving') : t('common.create') }}
            </button>
          </div>
        </div>
      </div>
      <div v-if="cycleOpen && cycle" class="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" @click.self="cycleOpen = false">
        <div class="bg-surface rounded-xl shadow-lg max-w-4xl w-full p-5 max-h-[90vh] overflow-auto">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-3"><div><h3 class="text-lg font-semibold">{{ t('stock.cycles.title') }} #{{ cycle.id }}</h3><p class="text-sm text-neutral-500" data-testid="cycle-scope">{{ warehouseName(cycle.warehouse_id) }} · {{ formatDate(cycle.take_date) }}<template v-if="cycle.category_name"> · {{ t('stock.cycles.scope_category', { name: cycle.category_name }) }}</template></p></div><button type="button" @click="openCycle(cycle)" :class="btnOutline('neutral')">{{ t('common.refresh') }}</button></div>
          <CatalogJobProgress v-if="cycle.preparation_job && ['queued', 'running', 'failed', 'cancelled'].includes(cycle.preparation_job.status)" class="mb-3" :job="cycle.preparation_job" :can-cancel="false" />
          <p v-if="cycle.status !== 'counting' && cycle.status !== 'closed'" class="text-sm text-neutral-500 py-5">{{ t('stock.cycles.preparing') }}</p>
          <div v-else class="space-y-2">
            <p v-if="cycle.status === 'counting'" class="text-sm text-neutral-600 bg-neutral-50 border border-neutral-200 rounded-md px-3 py-2">{{ t('stock.cycles.reference_hint') }}</p>
            <div v-if="cycle.status === 'counting' && auth.canWrite('stock.take')" data-test="cycle-scan" class="sticky top-0 z-20 bg-surface border border-neutral-200 rounded-lg shadow-sm p-3">
              <StockScanBar ref="scanBar" :busy="scanBusy" :status="scanStatus" :hint="t('stock.cycles.scan_hint')" autofocus @scan="onScan('cycle', $event)" />
              <div v-if="scanChoices?.kind === 'cycle'" data-test="stock-scan-choices" class="mt-2 rounded-md border border-warning-500/50 bg-warning-50 divide-y divide-warning-500/20">
                <button v-for="item in scanChoices.items" :key="item.id" type="button" @click="chooseScan(item)"
                  class="cursor-pointer w-full text-left px-3 py-2.5 text-sm hover:bg-warning-100 flex flex-wrap items-center justify-between gap-x-3">
                  <span><span class="font-mono text-xs text-neutral-500">{{ item.sku }}</span> {{ item.name }}</span>
                  <span class="text-xs text-neutral-500">{{ item.matched_unit ? `${item.unit} · ${item.matched_unit}` : item.unit }}</span>
                </button>
              </div>
            </div>
            <div v-for="line in cycle.lines" :key="line.id" :data-scan-line="`cycle-${line.id}`" data-test="cycle-line"
              :class="['grid grid-cols-2 sm:grid-cols-12 gap-2 items-center border-b border-neutral-100 py-2 text-sm transition-colors', isLastScanned('cycle', line.id) ? 'bg-success-50/70' : '']">
              <div class="col-span-2 sm:col-span-5 min-w-0 break-words"><span class="font-mono">{{ line.sku }}</span> {{ line.name }}<div v-if="line.serial_number || line.lot_code" class="text-xs text-neutral-500 font-mono">{{ line.serial_number ?? line.lot_code }}</div></div>
              <div class="col-span-2 sm:col-span-2 sm:text-right font-mono"><span class="sm:hidden font-sans text-xs text-neutral-500">{{ t('stock.takes.col_expected') }}: </span>{{ line.expected_qty }} {{ line.unit }}</div>
              <div class="col-span-2 sm:col-span-2 flex items-center gap-2">
                <button v-if="cycle.status === 'counting'" type="button" data-test="cycle-qty-minus" :aria-label="t('stock.scan.qty_minus')" @click="changeCounted(line, -1)"
                  :class="[btnOutline('neutral'), 'sm:hidden h-11! w-11! px-0! justify-center shrink-0']">
                  <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.minus" /></svg>
                </button>
                <input v-model="line.counted_qty" type="number" inputmode="decimal" step="0.001" min="0" :disabled="cycle.status === 'closed'" :aria-label="t('stock.cycles.counted')"
                  class="flex-1 min-w-0 w-full h-11 sm:h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono text-base sm:text-sm" :placeholder="t('stock.cycles.counted')" />
                <button v-if="cycle.status === 'counting'" type="button" data-test="cycle-qty-plus" :aria-label="t('stock.scan.qty_plus')" @click="changeCounted(line, 1)"
                  :class="[btnOutline('primary'), 'sm:hidden h-11! w-11! px-0! justify-center shrink-0']">
                  <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                </button>
              </div>
              <input v-model="line.surplus_unit_cost" type="number" inputmode="decimal" step="0.000001" min="0" :disabled="cycle.status === 'closed'" :aria-label="t('stock.cycles.surplus_cost')"
                class="col-span-2 sm:col-span-3 min-w-0 w-full h-11 sm:h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono text-base sm:text-sm" :placeholder="t('stock.cycles.surplus_cost')" />
            </div>
          </div>
          <div class="flex flex-wrap justify-end gap-2 mt-4"><button type="button" @click="cycleOpen = false" :class="btnOutline('neutral')">{{ t('common.close') }}</button><button v-if="cycle.status === 'counting'" type="button" @click="saveCycle(false)" :class="btnOutline('primary')">{{ t('common.save') }}</button><button v-if="cycle.status === 'counting'" type="button" @click="saveCycle(true)" :class="btnFilled('success')"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>{{ t('stock.cycles.close') }}</button></div>
        </div>
      </div>
    </template>

    <!-- Wizard -->
    <template v-else>
      <div v-if="wizLoading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>
      <template v-else-if="take">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
          <div>
            <h1 class="text-2xl font-semibold">{{ t('stock.takes.title') }} - {{ warehouseName(take.warehouse_id) }}</h1>
            <p class="text-sm text-neutral-500 mt-0.5">
              {{ formatDate(take.take_date) }}<template v-if="take.location_id != null"> · {{ locationName(take.location_id) }}</template>
            </p>
          </div>
          <span class="text-xs px-2 py-0.5 rounded font-medium" :class="STATUS_BADGE[take.status]">{{ codeLabel(t, 'stock.take_status', take.status) }}</span>
        </div>

        <!-- Stepper -->
        <div class="flex items-center gap-2 mb-5 text-sm">
          <span class="px-3 py-1.5 rounded-md font-medium" :class="step === 'setup' ? 'bg-primary-600 text-white' : 'bg-neutral-100 text-neutral-500'">1. {{ t('stock.takes.step_setup') }}</span>
          <span class="text-neutral-300">→</span>
          <span class="px-3 py-1.5 rounded-md font-medium" :class="step === 'counting' ? 'bg-primary-600 text-white' : 'bg-neutral-100 text-neutral-500'">2. {{ t('stock.takes.step_counting') }}</span>
          <span class="text-neutral-300">→</span>
          <span class="px-3 py-1.5 rounded-md font-medium" :class="step === 'recap' ? 'bg-primary-600 text-white' : 'bg-neutral-100 text-neutral-500'">3. {{ t('stock.takes.step_recap') }}</span>
        </div>

        <!-- Krok 1: založení -->
        <div v-if="preparing" class="bg-surface border border-primary-200 rounded-lg shadow-sm p-5">
          <h2 class="font-semibold">{{ t(preparationFailed ? 'stock.takes.preparation_failed' : 'stock.takes.preparation_running') }}</h2>
          <CatalogJobProgress class="mt-3" :job="preparationJob" :cancelling="cancellingPreparation" :can-cancel="auth.canWrite('stock.take')" @cancel="cancelPreparation" />
          <div v-if="preparationFailed && auth.canWrite('stock.take')" class="mt-3 flex flex-wrap gap-2">
            <button type="button" :class="btnOutline('primary')" @click="retryPreparation"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8 8 0 0 0 4.582 9M4.582 9H9m11 11v-5h-.581A8 8 0 0 1 4.58 13H15" /></svg>{{ t('common.retry') }}</button>
            <button type="button" :disabled="cancellingPreparation" :class="btnOutline('danger')" @click="cancelPreparation"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>{{ cancellingPreparation ? t('eshop.jobs.job_cancelling') : t('common.cancel') }}</button>
          </div>
        </div>
        <div v-else-if="step === 'setup'" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-5">
          <p class="text-sm text-neutral-600 mb-4">{{ t('stock.takes.setup_hint') }}</p>
          <button v-if="auth.canWrite('stock.take')" @click="startCounting" :disabled="starting" :class="btnFilled('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.play" /></svg>
            {{ starting ? t('common.saving') : t('stock.takes.start') }}
          </button>
        </div>

        <!-- Krok 2: sčítání -->
        <div v-else-if="step === 'counting'">
          <div class="mb-4 px-3 py-2 rounded-md bg-warning-50 border border-warning-500/30 text-warning-700 text-sm">
            {{ t('stock.takes.counting_in_progress', { date: formatDate(take.take_date) }) }}
          </div>
          <!-- Čtečka: na mobilu přilepená nahoře, aby zůstala vidět i při rolování řádků. -->
          <div v-if="auth.canWrite('stock.take')" data-test="take-scan" class="sticky top-0 z-20 sm:static bg-surface border border-neutral-200 rounded-lg shadow-sm p-3 sm:px-5 mb-4">
            <StockScanBar ref="scanBar" :busy="scanBusy" :status="scanStatus" :hint="t('stock.takes.scan_hint')" autofocus @scan="onScan('take', $event)" />
            <div v-if="scanChoices?.kind === 'take'" data-test="stock-scan-choices" class="mt-2 rounded-md border border-warning-500/50 bg-warning-50 divide-y divide-warning-500/20">
              <button v-for="item in scanChoices.items" :key="item.id" type="button" @click="chooseScan(item)"
                class="cursor-pointer w-full text-left px-3 py-2.5 text-sm hover:bg-warning-100 flex flex-wrap items-center justify-between gap-x-3">
                <span><span class="font-mono text-xs text-neutral-500">{{ item.sku }}</span> {{ item.name }}</span>
                <span class="text-xs text-neutral-500">{{ item.matched_unit ? `${item.unit} · ${item.matched_unit}` : item.unit }}</span>
              </button>
            </div>
          </div>
          <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
            <div class="px-3 sm:px-5 py-3 border-b border-neutral-200 flex flex-wrap items-center justify-between gap-2">
              <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('stock.takes.step_counting') }}</h3>
              <button v-if="auth.canWrite('stock.take')" @click="takeAllExpected" :class="[btnOutline('neutral'), 'whitespace-nowrap']">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
                {{ t('stock.takes.take_all_expected') }}
              </button>
            </div>
            <!-- Hlavička sloupců jen na desktopu, na mobilu má řádek vlastní popisky. -->
            <div class="hidden sm:grid grid-cols-12 gap-3 px-4 py-2 border-b border-neutral-200 bg-neutral-50 text-xs font-medium uppercase tracking-wide text-neutral-500">
              <div class="col-span-4">{{ t('stock.takes.col_item') }}</div>
              <div class="col-span-2 text-right">{{ t('stock.takes.col_expected') }}</div>
              <div class="col-span-3 text-right">{{ t('stock.takes.col_counted') }}</div>
              <div class="col-span-1 text-right">{{ t('stock.takes.col_diff') }}</div>
              <div class="col-span-2 text-right">{{ t('stock.takes.col_surplus_cost') }}</div>
            </div>
            <div class="divide-y divide-neutral-100">
              <div v-for="l in take.lines" :key="l.id" :data-scan-line="`take-${l.id}`" data-test="take-line"
                :class="['px-3 sm:px-4 py-2 grid grid-cols-2 sm:grid-cols-12 gap-x-3 gap-y-2 items-center text-sm transition-colors', isLastScanned('take', l.id) ? 'bg-success-50/70' : '']">
                <div class="col-span-2 sm:col-span-4 sm:order-1 min-w-0 break-words">
                  <span class="font-mono text-xs text-neutral-500">{{ l.item_sku }}</span> {{ l.item_name }}
                </div>
                <div class="sm:col-span-2 sm:order-2 sm:text-right font-mono">
                  <span class="sm:hidden font-sans text-xs text-neutral-500">{{ t('stock.takes.col_expected') }}: </span>{{ l.expected_qty }}
                </div>
                <div class="text-right sm:col-span-1 sm:order-4 font-mono"
                  :class="l.counted_qty == null || l.counted_qty === '' ? 'text-neutral-300' : Number(l.counted_qty) - Number(l.expected_qty) !== 0 ? 'text-warning-600 font-semibold' : 'text-success-600'">
                  <span class="sm:hidden font-sans text-xs text-neutral-500 font-normal">{{ t('stock.takes.col_diff') }}: </span>{{ l.counted_qty != null && l.counted_qty !== '' ? formatQty(Number(l.counted_qty) - Number(l.expected_qty)) : '—' }}
                </div>
                <div class="col-span-2 sm:col-span-3 sm:order-3">
                  <div v-if="auth.canWrite('stock.take')" class="flex items-center gap-2">
                    <!-- −/+ jen na mobilu: palcem na čtečce, ve sloupci na desktopu by zúžily pole. -->
                    <button type="button" data-test="take-qty-minus" :aria-label="t('stock.scan.qty_minus')" @click="changeCounted(l, -1)"
                      :class="[btnOutline('neutral'), 'sm:hidden h-11! w-11! px-0! justify-center shrink-0']">
                      <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.minus" /></svg>
                    </button>
                    <input v-model="l.counted_qty" type="number" inputmode="decimal" step="0.001" min="0" :aria-label="t('stock.takes.col_counted')"
                      class="flex-1 min-w-0 w-full h-11 sm:h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono text-base sm:text-sm" />
                    <button type="button" data-test="take-qty-plus" :aria-label="t('stock.scan.qty_plus')" @click="changeCounted(l, 1)"
                      :class="[btnOutline('primary'), 'sm:hidden h-11! w-11! px-0! justify-center shrink-0']">
                      <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                    </button>
                  </div>
                  <div v-else class="text-right font-mono">{{ l.counted_qty ?? '—' }}</div>
                </div>
                <div v-if="auth.canWrite('stock.take') && l.counted_qty != null && l.counted_qty !== '' && Number(l.counted_qty) > Number(l.expected_qty)" class="col-span-2 sm:order-5 sm:text-right">
                  <label class="sm:hidden block text-xs font-medium text-neutral-500 mb-1">{{ t('stock.takes.col_surplus_cost') }}</label>
                  <input v-model="l.surplus_unit_cost" type="number" inputmode="decimal" min="0.000001" step="0.000001" :aria-label="t('stock.takes.col_surplus_cost')"
                    class="w-full sm:w-32 h-11 sm:h-9 px-2 border border-neutral-300 rounded-md bg-surface text-right font-mono text-base sm:text-sm" />
                </div>
                <div v-else class="hidden sm:block sm:col-span-2 sm:order-5 text-right text-neutral-300">—</div>
              </div>
            </div>
            <div v-if="auth.canWrite('stock.take')" class="px-5 py-3 border-t border-neutral-200" data-test="take-add-item">
              <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.takes.add_item') }}</label>
              <div class="max-w-md">
                <SearchableSelect :model-value="addItemPick" remote :options="addItemOptions" :loading="addItemLoading || addingItem"
                  :placeholder="t('stock.takes.add_item_placeholder')" :no-results-label="t('common.no_results')" teleport
                  @search="searchAddItem" @update:model-value="addItem" />
              </div>
              <p class="text-xs text-neutral-500 mt-1">{{ t(take.location_id == null ? 'stock.takes.add_item_hint' : 'stock.takes.location_untracked_hint') }}</p>
            </div>
            <div v-if="auth.canWrite('stock.take')" class="px-5 py-3 border-t border-neutral-200 flex flex-wrap justify-end gap-2">
              <button @click="saveProgress" :disabled="savingLines" :class="btnOutline('primary')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
                {{ savingLines ? t('common.saving') : t('stock.takes.save_progress') }}
              </button>
              <button @click="closeTake" :disabled="closing" :class="btnFilled('primary')">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.checkCircle" /></svg>
                {{ closing ? t('common.saving') : t('stock.takes.close') }}
              </button>
            </div>
          </div>
        </div>

        <!-- Krok 3: rekapitulace -->
        <div v-else class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-5">
          <h3 class="text-sm font-semibold uppercase tracking-wide text-neutral-500 mb-1">{{ t('stock.takes.recap_title') }}</h3>
          <p class="text-xs text-neutral-500 mb-4">{{ t('stock.takes.recap_hint') }}</p>
          <div v-if="diffLines.length === 0" class="text-sm text-neutral-500 py-4">{{ t('stock.takes.no_diffs') }}</div>
          <table v-else class="w-full text-sm mb-4">
            <thead class="text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="text-left font-medium py-1">{{ t('stock.takes.col_item') }}</th>
                <th class="text-right font-medium py-1">{{ t('stock.takes.col_expected') }}</th>
                <th class="text-right font-medium py-1">{{ t('stock.takes.col_counted') }}</th>
                <th class="text-right font-medium py-1">{{ t('stock.takes.col_diff') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="l in diffLines" :key="l.id">
                <td class="py-1"><span class="font-mono text-xs text-neutral-500">{{ l.item_sku }}</span> {{ l.item_name }}</td>
                <td class="py-1 text-right font-mono">{{ l.expected_qty }}</td>
                <td class="py-1 text-right font-mono">{{ l.counted_qty }}</td>
                <td class="py-1 text-right font-mono" :class="Number(l.diff_qty) < 0 ? 'text-danger-500' : 'text-success-600'">{{ l.diff_qty }}</td>
              </tr>
            </tbody>
          </table>
          <div v-if="take.status === 'closed'" class="flex flex-wrap gap-3 text-sm">
            <a :href="stockApi.takePdfUrl(take.id)" target="_blank" class="text-primary-600 hover:text-primary-700">{{ t('stock.takes.pdf') }} →</a>
            <RouterLink v-if="take.receipt_document_id" :to="`/stock/documents/${take.receipt_document_id}`" class="text-primary-600 hover:text-primary-700">
              {{ t('stock.takes.closed_receipt') }} →
            </RouterLink>
            <RouterLink v-if="take.issue_document_id" :to="`/stock/documents/${take.issue_document_id}`" class="text-primary-600 hover:text-primary-700">
              {{ t('stock.takes.closed_issue') }} →
            </RouterLink>
          </div>
          <button v-else-if="auth.canWrite('stock.take')" @click="closeTake" :disabled="closing" :class="btnFilled('primary')">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.checkCircle" /></svg>
            {{ closing ? t('common.saving') : t('stock.takes.close') }}
          </button>
        </div>
      </template>
    </template>
  </div>
</template>
