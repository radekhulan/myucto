<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  receiptImportApi,
  type ReceiptImportConfig, type ReceiptImportField, type ReceiptImportIssue, type ReceiptImportLine,
  type ReceiptImportOptions, type ReceiptImportPreview, type ReceiptImportProfile, type ReceiptImportSample,
  type ReceiptImportSource,
} from '@/api/receiptImport'
import { stockApi, type Warehouse } from '@/api/stock'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatNumber, formatUnitPrice } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import Modal from '@/components/ui/Modal.vue'
import DateInput from '@/components/ui/DateInput.vue'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import BulkJobTabs from '@/components/accounting/BulkJobTabs.vue'
import { BTN_DISABLED_NOTE, ICONS, btnFilled, btnOutline, btnOutlineSm, disabledTitle } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'

const props = defineProps<{
  /** Připojit řádky do existujícího konceptu příjemky; sklad se pak bere z dokladu. */
  documentId?: number
  /** Datum konceptu, do kterého se připojuje (rozhoduje o platnosti sazeb DPH). */
  documentDate?: string
}>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'created', documentId: number): void }>()

const { t, te } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const supplier = useSupplierStore()

function formatQuantity(value: string | number | null | undefined): string {
  return value == null || value === '' ? '' : formatNumber(Number(value), { maximumFractionDigits: 3 })
}

const canItemsWrite = computed(() => auth.canWrite('stock.items.write'))
const canEshopWrite = computed(() => auth.canWrite('eshop.write'))
const appending = computed(() => props.documentId != null)

type Step = 'upload' | 'mapping' | 'preview'
type PreviewTab = 'all' | 'matched' | 'new' | 'error' | 'warning'
const step = ref<Step>('upload')

const warehouses = ref<Warehouse[]>([])
const warehouseId = ref<number | null>(null)
const docDate = ref(props.documentDate?.slice(0, 10) || appIsoDate())
const vendorId = ref<number | null>(null)
const description = ref('')

const source = ref<ReceiptImportSource | null>(null)
const sample = ref<ReceiptImportSample | null>(null)
const profiles = ref<ReceiptImportProfile[]>([])
const profileId = ref<number | null>(null)
const profileName = ref('')
const profileVendorDefault = ref(false)
const preview = ref<ReceiptImportPreview | null>(null)
const activeTab = ref<PreviewTab>('all')

const uploading = ref(false)
const sampleLoading = ref(false)
const previewLoading = ref(false)
const confirming = ref(false)
const savingProfile = ref(false)
const dragOver = ref(false)
const error = ref('')
const errorCode = ref<string | null>(null)

function defaultOptions(): ReceiptImportOptions {
  return {
    create_missing_manufacturers: true,
    create_missing_attribute_options: true,
    fill_empty_card_fields: false,
    remember_vendor_sku: false,
    update_vendor_offers: false,
  }
}

const config = ref<ReceiptImportConfig>({
  mapping: {},
  attributes: [],
  reader: { encoding: 'UTF-8', delimiter: ';', sheet: 0 },
  options: defaultOptions(),
})

// Souběh požadavků: platí jen odpověď na poslední požadavek daného druhu ve stejné firmě a otevřeném okně.
let generation = 0
const requestVersions = new Map<string, number>()
interface RequestContext { kind: string; version: number; generation: number; supplierId: number | null }
function captureContext(kind: string): RequestContext {
  const version = (requestVersions.get(kind) ?? 0) + 1
  requestVersions.set(kind, version)
  return { kind, version, generation, supplierId: supplier.currentSupplierId }
}
function isCurrent(context: RequestContext): boolean {
  return context.generation === generation
    && context.supplierId === supplier.currentSupplierId
    && context.version === requestVersions.get(context.kind)
}

/** Kód chyby bez prefixu `stock.receipt_import.`; holé kódy uploadu se berou tak, jak přijdou. */
function shortCode(code: unknown): string | null {
  if (typeof code !== 'string' || code === '') return null
  if (code.startsWith('stock.receipt_import.')) return code.slice('stock.receipt_import.'.length)
  return code.includes('.') ? null : code
}

function setError(e: any) {
  const err = e?.response?.data?.error
  const code = shortCode(err?.code)
  const key = code ? `stock.receipt_import.error.${code}` : ''
  errorCode.value = code
  error.value = key && te(key) ? t(key, { ...(err ?? {}) }) : (err?.message || t('common.error'))
}
function clearError() { error.value = ''; errorCode.value = null }

const STALE_CODES = new Set(['preview_stale', 'preview_has_errors', 'preview_expired', 'preview_not_found'])
const canRetryPreview = computed(() => errorCode.value !== null && STALE_CODES.has(errorCode.value))

async function initialize() {
  const context = captureContext('initialize')
  try {
    const [nextWarehouses, nextProfiles] = await Promise.all([
      appending.value ? Promise.resolve([] as Warehouse[]) : stockApi.listWarehouses(true),
      receiptImportApi.listProfiles(),
    ])
    if (!isCurrent(context)) return
    warehouses.value = nextWarehouses
    if (!appending.value) warehouseId.value = nextWarehouses.find(w => w.is_default)?.id ?? nextWarehouses[0]?.id ?? null
    profiles.value = nextProfiles
  } catch (e) { if (isCurrent(context)) setError(e) }
}

function isAllowedFile(file: File): boolean {
  return /\.(csv|xlsx)$/i.test(file.name)
}

async function uploadFile(file: File | undefined) {
  if (!file || uploading.value) return
  if (!isAllowedFile(file)) {
    errorCode.value = null
    error.value = t('stock.receipt_import.error.file_type')
    return
  }
  const context = captureContext('upload')
  uploading.value = true
  clearError()
  source.value = null
  sample.value = null
  preview.value = null
  try {
    const uploaded = await receiptImportApi.upload(file)
    if (!isCurrent(context)) return
    source.value = uploaded
    await reloadSample('initial')
  } catch (e) { if (isCurrent(context)) setError(e) }
  finally { if (isCurrent(context)) uploading.value = false }
}

function pickFile(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  void uploadFile(file)
}
function onDrop(event: DragEvent) {
  dragOver.value = false
  void uploadFile(event.dataTransfer?.files?.[0])
}

/**
 * `initial` = první načtení souboru (výchozí profil dodavatele, jinak návrh mapování),
 * `vendor` = změna dodavatele (použije se jen jeho výchozí profil), `reader` = změna čtení souboru.
 */
async function reloadSample(mode: 'initial' | 'vendor' | 'reader') {
  if (!source.value) return
  const sourceId = source.value.id
  const context = captureContext('sample')
  sampleLoading.value = true
  clearError()
  try {
    const next = await receiptImportApi.sample(sourceId, {
      ...config.value.reader,
      vendor_id: vendorId.value ?? undefined,
    })
    if (!isCurrent(context) || source.value?.id !== sourceId) return
    sample.value = next
    if (mode !== 'reader' && next.vendor_profile) {
      applyProfile(next.vendor_profile)
      return
    }
    if (mode === 'initial') applySuggestion(next)
    else fillEmptyFromSuggestion(next)
    if (step.value === 'upload') step.value = 'mapping'
  } catch (e) { if (isCurrent(context)) setError(e) }
  finally { if (isCurrent(context)) sampleLoading.value = false }
}

function applySuggestion(next: ReceiptImportSample) {
  profileId.value = null
  profileName.value = ''
  profileVendorDefault.value = false
  config.value.mapping = { ...next.suggestion.mapping }
  config.value.attributes = next.suggestion.attributes.map(a => ({ ...a }))
  config.value.options = defaultOptions()
}

/** Po změně čtení souboru zůstane ruční mapování, prázdná pole doplní návrh. */
function fillEmptyFromSuggestion(next: ReceiptImportSample) {
  for (const field of next.fields) {
    if (!config.value.mapping[field] && next.suggestion.mapping[field]) config.value.mapping[field] = next.suggestion.mapping[field]
  }
  if (config.value.attributes.length === 0) config.value.attributes = next.suggestion.attributes.map(a => ({ ...a }))
}

function applyProfile(profile: ReceiptImportProfile) {
  profileId.value = profile.id
  profileName.value = profile.name
  profileVendorDefault.value = profile.is_vendor_default
  const readerChanged = JSON.stringify(profile.config.reader) !== JSON.stringify(config.value.reader)
  config.value = JSON.parse(JSON.stringify(profile.config)) as ReceiptImportConfig
  if (!profiles.value.some(p => p.id === profile.id)) profiles.value = [...profiles.value, profile]
  if (step.value === 'upload') step.value = 'mapping'
  if (readerChanged) void reloadSample('reader')
}

function onProfileSelect(id: number | null) {
  if (id === null) {
    if (sample.value) applySuggestion(sample.value)
    return
  }
  const profile = profiles.value.find(p => p.id === id)
  if (profile) applyProfile(profile)
}

function onReaderChange() {
  void reloadSample('reader')
}

watch(vendorId, (id) => {
  if (id === null) {
    config.value.options.remember_vendor_sku = false
    config.value.options.update_vendor_offers = false
    profileVendorDefault.value = false
  }
  if (source.value) void reloadSample('vendor')
})

const mappedHeaders = computed(() => new Set(sample.value?.header ?? []))
const missingHeaders = computed(() => {
  if (!sample.value) return []
  const used = [
    ...Object.values(config.value.mapping).filter((h): h is string => !!h),
    ...config.value.attributes.map(a => a.header).filter(Boolean),
  ]
  return [...new Set(used.filter(h => !mappedHeaders.value.has(h)))]
})

function isRequired(field: ReceiptImportField): boolean {
  return (sample.value?.required as string[] | undefined)?.includes(field) ?? false
}

function addAttributeRow() {
  const used = new Set(config.value.attributes.map(a => a.attribute_id))
  const next = sample.value?.attributes.find(a => !used.has(a.id))
  config.value.attributes.push({ attribute_id: next?.id ?? 0, header: '' })
}
function removeAttributeRow(index: number) {
  config.value.attributes.splice(index, 1)
}

const OPTION_KEYS = ['create_missing_manufacturers', 'create_missing_attribute_options', 'fill_empty_card_fields', 'remember_vendor_sku', 'update_vendor_offers'] as const
type OptionKey = typeof OPTION_KEYS[number]

/** Proč volbu nejde zapnout; null = volba je dostupná. */
function optionBlockedReason(key: OptionKey): string | null {
  if (key === 'create_missing_manufacturers' || key === 'create_missing_attribute_options') {
    return canEshopWrite.value ? null : t('stock.receipt_import.options.no_right_eshop')
  }
  if (!canItemsWrite.value) return t('stock.receipt_import.options.no_right_items')
  if ((key === 'remember_vendor_sku' || key === 'update_vendor_offers') && vendorId.value === null) {
    return t('stock.receipt_import.options.vendor_required')
  }
  return null
}

/** Volby zapisující na karty bez práva server odmítne celým požadavkem, proto se neposílají. */
function requestConfig(): ReceiptImportConfig {
  const options = { ...config.value.options }
  if (!canItemsWrite.value) {
    options.fill_empty_card_fields = false
    options.remember_vendor_sku = false
    options.update_vendor_offers = false
  }
  if (vendorId.value === null) {
    options.remember_vendor_sku = false
    options.update_vendor_offers = false
  }
  return {
    mapping: Object.fromEntries(Object.entries(config.value.mapping).filter(([, header]) => !!header)),
    attributes: config.value.attributes.filter(a => a.attribute_id > 0 && a.header !== ''),
    reader: { ...config.value.reader },
    options,
  }
}

const dateValid = computed(() => /^\d{4}-\d{2}-\d{2}$/.test(docDate.value))
const missingRequired = computed(() => (sample.value?.required ?? []).filter(field => !config.value.mapping[field]))
const previewBlockedReason = computed(() => {
  if (!appending.value && !warehouseId.value) return t('stock.receipt_import.blocked.warehouse')
  if (!dateValid.value) return t('stock.receipt_import.blocked.date')
  if (missingRequired.value.length > 0) {
    return t('stock.receipt_import.blocked.required', { fields: missingRequired.value.map(f => t(`stock.receipt_import.fields.${f}`)).join(', ') })
  }
  return null
})

async function runPreview() {
  if (!source.value || previewBlockedReason.value || previewLoading.value) return
  const sourceId = source.value.id
  const context = captureContext('preview')
  previewLoading.value = true
  clearError()
  try {
    const next = await receiptImportApi.preview({
      source_id: sourceId,
      config: requestConfig(),
      warehouse_id: appending.value ? undefined : (warehouseId.value ?? undefined),
      doc_date: docDate.value,
      vendor_id: vendorId.value ?? undefined,
      document_id: props.documentId,
      description: !appending.value && description.value.trim() ? description.value.trim() : undefined,
    })
    if (!isCurrent(context) || source.value?.id !== sourceId) return
    preview.value = next
    activeTab.value = next.counts.error > 0 ? 'error' : 'all'
    step.value = 'preview'
  } catch (e) { if (isCurrent(context)) setError(e) }
  finally { if (isCurrent(context)) previewLoading.value = false }
}

async function confirm() {
  if (!preview.value?.can_confirm || confirming.value) return
  const token = preview.value.token
  const context = captureContext('confirm')
  confirming.value = true
  clearError()
  try {
    const result = await receiptImportApi.confirm(token)
    if (!isCurrent(context)) return
    toast.success(t(result.appended ? 'stock.receipt_import.toast_appended' : 'stock.receipt_import.toast_created', {
      lines: result.line_count, items: result.created_items.length,
    }) + (result.created_masters.length > 0 ? t('stock.receipt_import.toast_masters', { count: result.created_masters.length }) : ''))
    emit('created', result.document.id)
  } catch (e) { if (isCurrent(context)) setError(e) }
  finally { if (isCurrent(context)) confirming.value = false }
}

const selectedProfile = computed(() => profiles.value.find(p => p.id === profileId.value) ?? null)

async function saveProfile(asNew: boolean) {
  const name = profileName.value.trim()
  if (!name || savingProfile.value) return
  const context = captureContext('profile')
  savingProfile.value = true
  clearError()
  const payload = {
    name,
    vendor_id: vendorId.value,
    is_vendor_default: vendorId.value !== null && profileVendorDefault.value,
    config: requestConfig(),
  }
  try {
    const current = selectedProfile.value
    const saved = !asNew && current
      ? await receiptImportApi.updateProfile(current.id, { ...payload, version: current.version })
      : await receiptImportApi.createProfile(payload)
    if (!isCurrent(context)) return
    profiles.value = [
      ...profiles.value
        .filter(p => p.id !== saved.id)
        .map(p => saved.is_vendor_default && p.vendor_id === saved.vendor_id ? { ...p, is_vendor_default: false } : p),
      saved,
    ].sort((a, b) => a.name.localeCompare(b.name))
    profileId.value = saved.id
    toast.success(t('stock.receipt_import.profile.saved'))
  } catch (e) { if (isCurrent(context)) setError(e) }
  finally { if (isCurrent(context)) savingProfile.value = false }
}

function backToMapping() {
  clearError()
  step.value = 'mapping'
}
function backToUpload() {
  clearError()
  step.value = 'upload'
}

const tabs = computed<PreviewTab[]>(() => {
  const base: PreviewTab[] = ['all', 'matched', 'new', 'error']
  return (preview.value?.counts.warning ?? 0) > 0 ? [...base, 'warning'] : base
})
const tabCounts = computed<Partial<Record<PreviewTab, number>>>(() => ({ ...(preview.value?.counts ?? {}) }))
const visibleLines = computed<ReceiptImportLine[]>(() => {
  const lines = preview.value?.lines ?? []
  switch (activeTab.value) {
    case 'matched': return lines.filter(l => l.status === 'matched')
    case 'new': return lines.filter(l => l.status === 'new')
    case 'error': return lines.filter(l => l.status === 'error' || l.errors.length > 0)
    case 'warning': return lines.filter(l => l.warnings.length > 0)
    default: return lines
  }
})

const STATUS_BADGE: Record<ReceiptImportLine['status'], string> = {
  matched: 'bg-success-50 text-success-600',
  new: 'bg-primary-50 text-primary-700',
  error: 'bg-danger-50 text-danger-500',
}

function issueParams(issue: ReceiptImportIssue): Record<string, unknown> {
  const params: Record<string, unknown> = { ...issue.params }
  if (Array.isArray(issue.params.rows)) params.rows = issue.params.rows.join(', ')
  if (Array.isArray(issue.params.units)) params.units = issue.params.units.join(', ')
  if (Array.isArray(issue.params.cards)) params.cards = issue.params.cards.map((c: { sku: string }) => c.sku).join(', ')
  if (typeof issue.params.field === 'string') {
    const fieldKey = `stock.receipt_import.fields.${issue.params.field}`
    params.field = te(fieldKey) ? t(fieldKey) : issue.params.field
  }
  return params
}

function issueText(issue: ReceiptImportIssue, kind: 'error' | 'warning'): string {
  const code = kind === 'warning' && issue.code === 'duplicate_ean_merged' && issue.params.prices_differ
    ? 'duplicate_ean_merged_prices' : issue.code
  const key = `stock.receipt_import.line_${kind}.${code}`
  return te(key) ? t(key, issueParams(issue)) : issue.message
}

const MANUFACTURER_CODES = new Set(['manufacturer_unknown', 'manufacturer_create_forbidden', 'manufacturer_not_filled', 'manufacturer_archived'])
const ATTRIBUTE_CODES = new Set(['attribute_option_unknown', 'attribute_option_create_forbidden', 'attribute_value_invalid', 'attribute_archived', 'variant_option_missing'])
/** Chyby, které jdou opravit v mapování nebo volbách importu. */
const MAPPING_CODES = new Set(['name_missing', 'manufacturer_unknown', 'attribute_option_unknown', 'text_invalid', 'sku_taken', 'sku_duplicate', 'model_code_invalid', 'variant_option_missing'])

function issueHelp(issue: ReceiptImportIssue): string | null {
  const key = `stock.receipt_import.help.${issue.code}`
  return te(key) ? t(key, issueParams(issue)) : null
}

interface IssueLink { to: string; label: string }
function issueLinks(issue: ReceiptImportIssue): IssueLink[] {
  const links: IssueLink[] = []
  if (Array.isArray(issue.params.cards)) {
    for (const card of issue.params.cards as Array<{ id: number; sku: string; name: string }>) {
      links.push({ to: `/stock/items/${card.id}`, label: `${card.sku} - ${card.name}` })
    }
  }
  if (MANUFACTURER_CODES.has(issue.code)) links.push({ to: '/eshop?tab=manufacturers', label: t('stock.receipt_import.link_manufacturers') })
  if (ATTRIBUTE_CODES.has(issue.code)) links.push({ to: '/eshop?tab=attributes', label: t('stock.receipt_import.link_attributes') })
  return links
}

function attributeSummary(line: ReceiptImportLine): string {
  return line.attribute_values.map(a => `${a.attribute_name}: ${a.value}`).join(', ')
}

function closeAll() {
  generation++
  emit('close')
}

watch(() => supplier.currentSupplierId, closeAll)
onMounted(initialize)
onBeforeUnmount(() => { generation++ })
</script>

<template>
  <Modal :title="appending ? t('stock.receipt_import.title_append') : t('stock.receipt_import.title')" width-class="max-w-6xl" :dirty="step !== 'upload' && !confirming" @close="closeAll">
    <div class="space-y-4">
      <ol class="flex flex-wrap gap-2 text-xs" :aria-label="t('stock.receipt_import.steps_label')">
        <li v-for="(s, index) in (['upload', 'mapping', 'preview'] as const)" :key="s"
          class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 whitespace-nowrap"
          :class="step === s ? 'bg-primary-50 text-primary-700 font-medium' : 'bg-neutral-100 text-neutral-500'">
          <span class="font-mono">{{ index + 1 }}</span>{{ t(`stock.receipt_import.step.${s}`) }}
        </li>
      </ol>

      <p v-if="error" data-test="import-error" class="rounded-md border border-danger-500/40 bg-danger-50 px-3 py-2 text-sm text-danger-500">
        {{ error }}
      </p>

      <!-- Krok 1: hlavička příjemky a soubor -->
      <section v-if="step === 'upload'" class="space-y-4">
        <p class="text-sm text-neutral-500">{{ appending ? t('stock.receipt_import.intro_append') : t('stock.receipt_import.intro') }}</p>
        <div class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <label v-if="!appending" :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.warehouse') }}<RequiredMark /></span>
            <select v-model="warehouseId" data-test="warehouse" :class="formInput">
              <option :value="null">{{ t('stock.receipt_import.select') }}</option>
              <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.code }} - {{ w.name }}</option>
            </select>
          </label>
          <label :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.date') }}<RequiredMark /></span>
            <DateInput v-model="docDate" :class="formInput" />
          </label>
          <div :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.vendor') }}</span>
            <ClientSearchSelect v-model="vendorId" role="vendors" teleport :placeholder="t('stock.receipt_import.vendor_placeholder')" />
          </div>
          <label v-if="!appending" :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.description') }}</span>
            <input v-model="description" type="text" maxlength="255" :class="formInput" />
          </label>
        </div>
        <p v-if="!canItemsWrite" class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-sm text-warning-700">
          {{ t('stock.receipt_import.no_card_right') }}
        </p>
        <label class="block cursor-pointer rounded-lg border-2 border-dashed p-6 text-center transition"
          :class="dragOver ? 'border-primary-500 bg-primary-50' : 'border-neutral-300 hover:border-primary-400 hover:bg-primary-50/30'"
          @dragenter.prevent="dragOver = true" @dragover.prevent="dragOver = true" @dragleave.prevent="dragOver = false" @drop.prevent="onDrop">
          <svg class="mx-auto h-6 w-6 text-primary-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.upload" /></svg>
          <span class="mt-2 block text-sm font-medium">{{ uploading || sampleLoading ? t('stock.receipt_import.uploading') : (source?.original_name || t('stock.receipt_import.choose_file')) }}</span>
          <span class="mt-1 block text-xs text-neutral-500">{{ t('stock.receipt_import.file_hint') }}</span>
          <input class="sr-only" type="file" accept=".csv,.xlsx" data-test="file-input" :disabled="uploading" @change="pickFile" />
        </label>
      </section>

      <!-- Krok 2: mapování sloupců -->
      <section v-else-if="step === 'mapping' && sample" class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
          <span class="text-neutral-600">{{ t('stock.receipt_import.file_loaded', { name: sample.source.original_name, rows: sample.rows.length }) }}</span>
        </div>

        <div class="grid min-w-0 grid-cols-1 gap-3 rounded-lg border border-neutral-200 bg-neutral-50 p-4 sm:grid-cols-2 lg:grid-cols-4">
          <label :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.profile.label') }}</span>
            <select :value="profileId" data-test="profile-select" :class="formInput"
              @change="onProfileSelect(($event.target as HTMLSelectElement).value === '' ? null : Number(($event.target as HTMLSelectElement).value))">
              <option value="">{{ t('stock.receipt_import.profile.none') }}</option>
              <option v-for="p in profiles" :key="p.id" :value="p.id">{{ p.vendor_name ? `${p.name} (${p.vendor_name})` : p.name }}</option>
            </select>
          </label>
          <label :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.reader.encoding') }}</span>
            <select v-model="config.reader.encoding" data-test="reader-encoding" :class="formInput" @change="onReaderChange">
              <option value="UTF-8">UTF-8</option><option value="Windows-1250">Windows-1250</option><option value="ISO-8859-2">ISO-8859-2</option>
            </select>
          </label>
          <label v-if="sample.source.format === 'csv'" :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.reader.delimiter') }}</span>
            <select v-model="config.reader.delimiter" data-test="reader-delimiter" :class="formInput" @change="onReaderChange">
              <option value=";">;</option><option value=",">,</option><option :value="'\t'">{{ t('stock.receipt_import.reader.tab') }}</option><option value="|">|</option>
            </select>
          </label>
          <label v-else :class="formLabel">
            <span class="font-medium">{{ t('stock.receipt_import.reader.sheet') }}</span>
            <input v-model.number="config.reader.sheet" data-test="reader-sheet" type="number" min="0" :class="formInput" @change="onReaderChange" />
          </label>
        </div>
        <p v-if="selectedProfile && sample.vendor_profile?.id === selectedProfile.id" class="text-xs text-success-600">
          {{ t('stock.receipt_import.profile.vendor_default_used', { name: selectedProfile.name }) }}
        </p>
        <p v-if="missingHeaders.length > 0" class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-sm text-warning-700">
          {{ t('stock.receipt_import.missing_headers', { headers: missingHeaders.join(', ') }) }}
        </p>

        <div>
          <h3 class="mb-2 text-sm font-medium text-neutral-700">{{ t('stock.receipt_import.mapping_title') }}</h3>
          <div class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label v-for="field in sample.fields" :key="field" :class="formLabel">
              <span class="font-medium">{{ t(`stock.receipt_import.fields.${field}`) }}<RequiredMark v-if="isRequired(field)" /></span>
              <select v-model="config.mapping[field]" :data-test="`map-${field}`" :class="formInput">
                <option :value="undefined">{{ t('stock.receipt_import.not_mapped') }}</option>
                <option v-for="header in sample.header" :key="header" :value="header">{{ header }}</option>
              </select>
            </label>
          </div>
        </div>

        <div class="space-y-2">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h3 class="text-sm font-medium text-neutral-700">{{ t('stock.receipt_import.attributes_title') }}</h3>
              <p class="text-xs text-neutral-500">{{ t('stock.receipt_import.attributes_hint') }}</p>
            </div>
            <button type="button" data-test="add-attribute" :disabled="sample.attributes.length === 0" :class="btnOutline('primary')" class="whitespace-nowrap" @click="addAttributeRow">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
              {{ t('stock.receipt_import.add_attribute') }}
            </button>
          </div>
          <p v-if="sample.attributes.length === 0" class="text-xs text-neutral-500">
            {{ t('stock.receipt_import.no_attributes') }}
            <RouterLink to="/eshop?tab=attributes" class="text-primary-700 underline" data-workspace-open="tab">{{ t('stock.receipt_import.link_attributes') }}</RouterLink>
          </p>
          <div v-for="(row, index) in config.attributes" :key="index" class="flex flex-wrap items-end gap-2">
            <label :class="formLabel" class="min-w-48 flex-1">
              <span class="text-xs text-neutral-500">{{ t('stock.receipt_import.attribute') }}</span>
              <select v-model.number="row.attribute_id" :class="formInput">
                <option :value="0">{{ t('stock.receipt_import.select') }}</option>
                <option v-for="a in sample.attributes" :key="a.id" :value="a.id">{{ a.name }}</option>
              </select>
            </label>
            <label :class="formLabel" class="min-w-48 flex-1">
              <span class="text-xs text-neutral-500">{{ t('stock.receipt_import.column') }}</span>
              <select v-model="row.header" :class="formInput">
                <option value="">{{ t('stock.receipt_import.select') }}</option>
                <option v-for="header in sample.header" :key="header" :value="header">{{ header }}</option>
              </select>
            </label>
            <button type="button" :class="btnOutline('danger')" class="whitespace-nowrap" :aria-label="t('stock.receipt_import.remove_attribute')" @click="removeAttributeRow(index)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
              {{ t('stock.receipt_import.remove_attribute') }}
            </button>
          </div>
        </div>

        <div class="space-y-2">
          <h3 class="text-sm font-medium text-neutral-700">{{ t('stock.receipt_import.options_title') }}</h3>
          <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
            <div v-for="key in OPTION_KEYS" :key="key" class="rounded-md border border-neutral-200 p-3">
              <label class="flex items-start gap-2 text-sm" :class="optionBlockedReason(key) ? 'cursor-not-allowed opacity-60' : 'cursor-pointer'">
                <input v-model="config.options[key]" type="checkbox" :data-test="`option-${key}`" :disabled="!!optionBlockedReason(key)"
                  class="mt-0.5 rounded border-neutral-300 text-primary-600" />
                <span>
                  <span class="font-medium">{{ t(`stock.receipt_import.options.${key}`) }}</span>
                  <span class="block text-xs text-neutral-500">{{ t(`stock.receipt_import.options.${key}_hint`) }}</span>
                </span>
              </label>
              <p v-if="optionBlockedReason(key)" :class="BTN_DISABLED_NOTE" class="mt-1">{{ optionBlockedReason(key) }}</p>
            </div>
          </div>
        </div>

        <div class="space-y-2 rounded-lg border border-neutral-200 p-4">
          <h3 class="text-sm font-medium text-neutral-700">{{ t('stock.receipt_import.profile.save_title') }}</h3>
          <div class="flex flex-wrap items-end gap-3">
            <label :class="formLabel" class="min-w-56 flex-1">
              <span class="text-xs text-neutral-500">{{ t('stock.receipt_import.profile.name') }}</span>
              <input v-model="profileName" type="text" maxlength="100" data-test="profile-name" :class="formInput" />
            </label>
            <label v-if="vendorId !== null" class="inline-flex h-9 cursor-pointer items-center gap-2 text-sm whitespace-nowrap">
              <input v-model="profileVendorDefault" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
              {{ t('stock.receipt_import.profile.vendor_default') }}
            </label>
            <div class="flex flex-wrap gap-2">
              <button v-if="selectedProfile" type="button" data-test="profile-update" :disabled="!profileName.trim() || savingProfile"
                :class="btnOutline('primary')" class="whitespace-nowrap" @click="saveProfile(false)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
                {{ t('stock.receipt_import.profile.update') }}
              </button>
              <button type="button" data-test="profile-create" :disabled="!profileName.trim() || savingProfile"
                :class="btnOutline('primary')" class="whitespace-nowrap" @click="saveProfile(true)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
                {{ selectedProfile ? t('stock.receipt_import.profile.save_as_new') : t('stock.receipt_import.profile.save') }}
              </button>
            </div>
          </div>
        </div>

        <div>
          <h3 class="mb-2 text-sm font-medium text-neutral-700">{{ t('stock.receipt_import.sample_title') }}</h3>
          <div class="overflow-x-auto rounded-lg border border-neutral-200">
            <table class="min-w-full text-xs">
              <thead class="bg-neutral-50"><tr><th v-for="header in sample.header" :key="header" class="px-3 py-2 text-left whitespace-nowrap">{{ header }}</th></tr></thead>
              <tbody>
                <tr v-for="(row, index) in sample.rows" :key="index" class="border-t border-neutral-200">
                  <td v-for="(cell, cellIndex) in row" :key="cellIndex" class="px-3 py-2 whitespace-nowrap">{{ cell }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- Krok 3: náhled -->
      <section v-else-if="step === 'preview' && preview" class="space-y-4">
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div class="rounded-lg border border-neutral-200 p-3">
            <div class="text-xs text-neutral-500">{{ t('stock.receipt_import.summary.lines') }}</div>
            <div class="text-lg font-semibold">{{ preview.counts.all }}</div>
          </div>
          <div class="rounded-lg border border-neutral-200 p-3">
            <div class="text-xs text-neutral-500">{{ t('stock.receipt_import.summary.matched') }}</div>
            <div class="text-lg font-semibold text-success-600">{{ preview.counts.matched }}</div>
          </div>
          <div class="rounded-lg border border-neutral-200 p-3">
            <div class="text-xs text-neutral-500">{{ t('stock.receipt_import.summary.new') }}</div>
            <div class="text-lg font-semibold text-primary-700">{{ preview.counts.new }}</div>
          </div>
          <div class="rounded-lg border border-neutral-200 p-3">
            <div class="text-xs text-neutral-500">{{ t('stock.receipt_import.summary.total_value') }}</div>
            <div class="text-lg font-semibold font-mono">{{ formatMoney(preview.total_value) }}</div>
          </div>
        </div>
        <div class="space-y-1 text-sm text-neutral-600">
          <p>{{ t('stock.receipt_import.summary.header', { warehouse: preview.header.warehouse_name ?? '', date: preview.header.doc_date }) }}
            <template v-if="preview.header.vendor_name">{{ t('stock.receipt_import.summary.vendor', { vendor: preview.header.vendor_name }) }}</template>
            <template v-if="preview.header.document_number">{{ t('stock.receipt_import.summary.document', { number: preview.header.document_number }) }}</template>
          </p>
          <p v-if="preview.manufacturers_to_create.length > 0" data-test="manufacturers-to-create">
            {{ t('stock.receipt_import.summary.manufacturers_to_create', { names: preview.manufacturers_to_create.join(', ') }) }}
          </p>
          <p v-if="preview.attribute_options_to_create.length > 0" data-test="options-to-create">
            {{ t('stock.receipt_import.summary.options_to_create', { values: preview.attribute_options_to_create.map(o => `${o.attribute_name}: ${o.label}`).join(', ') }) }}
          </p>
          <p v-if="preview.masters_to_create.length > 0" data-test="masters-to-create">
            {{ t('stock.receipt_import.summary.masters_to_create', { codes: preview.masters_to_create.join(', ') }) }}
          </p>
        </div>
        <p v-if="preview.counts.error > 0" class="rounded-md border border-danger-500/30 bg-danger-50 px-3 py-2 text-sm text-danger-500">
          {{ t('stock.receipt_import.has_errors', { count: preview.counts.error }) }}
        </p>

        <BulkJobTabs :tabs="tabs" :active="activeTab" :counts="tabCounts" i18n-prefix="stock.receipt_import" :label="t('stock.receipt_import.tabs_label')" @select="activeTab = $event" />

        <p v-if="visibleLines.length === 0" class="py-6 text-center text-sm text-neutral-500">{{ t('stock.receipt_import.no_lines') }}</p>

        <div v-else class="hidden overflow-x-auto rounded-lg border border-neutral-200 md:block">
          <table class="min-w-full text-sm" data-test="preview-table">
            <thead class="bg-neutral-50 text-xs text-neutral-500">
              <tr>
                <th class="px-3 py-2 text-left whitespace-nowrap">{{ t('stock.receipt_import.col.rows') }}</th>
                <th class="px-3 py-2 text-left">{{ t('stock.receipt_import.col.ean') }}</th>
                <th class="px-3 py-2 text-left">{{ t('stock.receipt_import.col.name') }}</th>
                <th class="px-3 py-2 text-left">{{ t('stock.receipt_import.col.card') }}</th>
                <th class="px-3 py-2 text-right">{{ t('stock.receipt_import.col.quantity') }}</th>
                <th class="px-3 py-2 text-right whitespace-nowrap">{{ t('stock.receipt_import.col.unit_cost') }}</th>
                <th class="px-3 py-2 text-right">{{ t('stock.receipt_import.col.value') }}</th>
                <th class="px-3 py-2 text-left">{{ t('stock.receipt_import.col.manufacturer') }}</th>
                <th class="px-3 py-2 text-left">{{ t('stock.receipt_import.col.attributes') }}</th>
                <th class="px-3 py-2 text-left">{{ t('stock.receipt_import.col.status') }}</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="line in visibleLines" :key="line.line_no">
                <tr class="border-t border-neutral-200 align-top" :data-line="line.line_no">
                  <td class="px-3 py-2 font-mono text-xs text-neutral-500">{{ line.source_rows.join(', ') }}</td>
                  <td class="px-3 py-2 font-mono text-xs">{{ line.ean }}</td>
                  <td class="px-3 py-2">{{ line.name }}</td>
                  <td class="px-3 py-2">
                    <RouterLink v-if="line.stock_item" :to="`/stock/items/${line.stock_item.id}`" class="text-primary-700 hover:underline" data-workspace-open="tab">{{ line.stock_item.sku }} - {{ line.stock_item.name }}</RouterLink>
                    <span v-else-if="line.status === 'new'" class="text-primary-700">{{ t('stock.receipt_import.new_card', { sku: line.sku ?? line.ean ?? '' }) }}</span>
                    <span v-if="line.match_source" class="block text-xs text-neutral-500">{{ t(`stock.receipt_import.match.${line.match_source}`) }}</span>
                    <span v-if="!line.stock_item && line.model_code" class="block text-xs text-neutral-500">
                      {{ t('stock.receipt_import.model', { code: line.model_code }) }}
                      <span v-if="line.model_create" class="ml-1 rounded bg-primary-50 px-1.5 py-0.5 text-[10px] text-primary-700 whitespace-nowrap">{{ t('stock.receipt_import.will_create') }}</span>
                    </span>
                  </td>
                  <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ formatQuantity(line.quantity) }} {{ line.stock_item?.unit ?? line.unit ?? '' }}</td>
                  <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ line.unit_cost != null ? formatUnitPrice(line.unit_cost) : '' }}</td>
                  <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ line.value != null ? formatMoney(line.value) : '' }}</td>
                  <td class="px-3 py-2">
                    {{ line.manufacturer_name }}
                    <span v-if="line.manufacturer_create" class="ml-1 rounded bg-primary-50 px-1.5 py-0.5 text-[10px] text-primary-700 whitespace-nowrap">{{ t('stock.receipt_import.will_create') }}</span>
                  </td>
                  <td class="px-3 py-2 text-xs">
                    <span v-for="a in line.attribute_values" :key="a.attribute_id" class="block">
                      {{ a.attribute_name }}: {{ a.value }}
                      <span v-if="a.create_option" class="ml-1 rounded bg-primary-50 px-1.5 py-0.5 text-[10px] text-primary-700 whitespace-nowrap">{{ t('stock.receipt_import.will_create') }}</span>
                    </span>
                  </td>
                  <td class="px-3 py-2">
                    <span class="rounded px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="STATUS_BADGE[line.status]">{{ t(`stock.receipt_import.status.${line.status}`) }}</span>
                    <span v-if="line.warnings.length > 0" class="mt-1 block w-fit rounded bg-warning-50 px-2 py-0.5 text-xs text-warning-700 whitespace-nowrap">{{ t('stock.receipt_import.status.warning') }}</span>
                  </td>
                </tr>
                <tr v-if="line.errors.length > 0 || line.warnings.length > 0 || line.card_fill.length > 0" class="bg-neutral-50/60">
                  <td colspan="10" class="px-3 pb-3 pt-0">
                    <div class="space-y-1.5">
                      <div v-for="(issue, i) in line.errors" :key="`e${i}`" data-test="line-error" class="rounded-md border border-danger-500/30 bg-danger-50 px-3 py-2 text-xs text-danger-500">
                        <p class="font-medium">{{ issueText(issue, 'error') }}</p>
                        <p v-if="issueHelp(issue)" class="mt-0.5 text-neutral-700">{{ issueHelp(issue) }}</p>
                        <div v-if="issueLinks(issue).length > 0 || MAPPING_CODES.has(issue.code)" class="mt-1 flex flex-wrap gap-2">
                          <RouterLink v-for="link in issueLinks(issue)" :key="link.to" :to="link.to" target="_blank" :class="btnOutlineSm('primary')">
                            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                            {{ link.label }}
                          </RouterLink>
                          <button v-if="MAPPING_CODES.has(issue.code)" type="button" :class="btnOutlineSm('neutral')" @click="backToMapping">
                            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.settings" /></svg>
                            {{ t('stock.receipt_import.edit_mapping') }}
                          </button>
                        </div>
                      </div>
                      <div v-for="(issue, i) in line.warnings" :key="`w${i}`" data-test="line-warning" class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-xs text-warning-700">
                        <p>{{ issueText(issue, 'warning') }}</p>
                        <p v-if="issueHelp(issue)" class="mt-0.5 text-neutral-700">{{ issueHelp(issue) }}</p>
                        <div v-if="issueLinks(issue).length > 0" class="mt-1 flex flex-wrap gap-2">
                          <RouterLink v-for="link in issueLinks(issue)" :key="link.to" :to="link.to" target="_blank" :class="btnOutlineSm('primary')">
                            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                            {{ link.label }}
                          </RouterLink>
                        </div>
                      </div>
                      <p v-if="line.card_fill.length > 0" class="text-xs text-neutral-500">
                        {{ t('stock.receipt_import.card_fill', { fields: line.card_fill.map(f => t(`stock.receipt_import.card_fill_field.${f}`)).join(', ') }) }}
                      </p>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>

        <!-- Mobil: karty místo tabulky -->
        <div v-if="visibleLines.length > 0" class="space-y-2 md:hidden">
          <div v-for="line in visibleLines" :key="`m-${line.line_no}`" class="rounded-lg border border-neutral-200 bg-surface p-3 shadow-sm">
            <div class="flex items-center justify-between gap-2">
              <span class="font-mono text-xs text-neutral-500">{{ t('stock.receipt_import.mobile_rows', { rows: line.source_rows.join(', ') }) }} · {{ line.ean }}</span>
              <span class="rounded px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="STATUS_BADGE[line.status]">{{ t(`stock.receipt_import.status.${line.status}`) }}</span>
            </div>
            <div class="mt-0.5 font-medium">{{ line.name }}</div>
            <div class="text-xs">
              <RouterLink v-if="line.stock_item" :to="`/stock/items/${line.stock_item.id}`" class="text-primary-700" data-workspace-open="tab">{{ line.stock_item.sku }} - {{ line.stock_item.name }}</RouterLink>
              <span v-else-if="line.status === 'new'" class="text-primary-700">{{ t('stock.receipt_import.new_card', { sku: line.sku ?? line.ean ?? '' }) }}</span>
            </div>
            <div class="mt-1.5 flex items-center justify-between text-sm">
              <span class="text-neutral-600">{{ formatQuantity(line.quantity) }} {{ line.stock_item?.unit ?? line.unit ?? '' }} × {{ line.unit_cost != null ? formatUnitPrice(line.unit_cost) : '' }}</span>
              <span class="font-mono">{{ line.value != null ? formatMoney(line.value) : '' }}</span>
            </div>
            <p v-if="line.manufacturer_name || line.attribute_values.length > 0" class="mt-1 text-xs text-neutral-500">
              {{ [line.manufacturer_name, attributeSummary(line)].filter(Boolean).join(' · ') }}
              <span v-if="line.manufacturer_create || line.attribute_values.some(a => a.create_option)" class="ml-1 rounded bg-primary-50 px-1.5 py-0.5 text-[10px] text-primary-700">{{ t('stock.receipt_import.will_create') }}</span>
            </p>
            <div v-for="(issue, i) in line.errors" :key="`me${i}`" class="mt-2 rounded-md border border-danger-500/30 bg-danger-50 px-2 py-1.5 text-xs text-danger-500">
              <p class="font-medium">{{ issueText(issue, 'error') }}</p>
              <p v-if="issueHelp(issue)" class="mt-0.5 text-neutral-700">{{ issueHelp(issue) }}</p>
              <div v-if="issueLinks(issue).length > 0 || MAPPING_CODES.has(issue.code)" class="mt-1 flex flex-wrap gap-2">
                <RouterLink v-for="link in issueLinks(issue)" :key="link.to" :to="link.to" target="_blank" :class="btnOutlineSm('primary')">
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
                  {{ link.label }}
                </RouterLink>
                <button v-if="MAPPING_CODES.has(issue.code)" type="button" :class="btnOutlineSm('neutral')" @click="backToMapping">
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.settings" /></svg>
                  {{ t('stock.receipt_import.edit_mapping') }}
                </button>
              </div>
            </div>
            <div v-for="(issue, i) in line.warnings" :key="`mw${i}`" class="mt-2 rounded-md border border-warning-500/30 bg-warning-50 px-2 py-1.5 text-xs text-warning-700">
              <p>{{ issueText(issue, 'warning') }}</p>
              <p v-if="issueHelp(issue)" class="mt-0.5 text-neutral-700">{{ issueHelp(issue) }}</p>
            </div>
          </div>
        </div>
      </section>
    </div>

    <template #footer>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <button type="button" data-test="cancel" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="closeAll">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button v-if="step === 'upload' && sample" type="button" data-test="to-mapping" :disabled="uploading || sampleLoading"
          :class="btnFilled('primary')" class="whitespace-nowrap" @click="step = 'mapping'">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronRight" /></svg>
          {{ t('stock.receipt_import.to_mapping') }}
        </button>
        <template v-if="step === 'mapping'">
          <button type="button" data-test="back-upload" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="backToUpload">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronLeft" /></svg>
            {{ t('stock.receipt_import.back_upload') }}
          </button>
          <button type="button" data-test="run-preview" :disabled="!!previewBlockedReason || previewLoading || sampleLoading"
            :title="disabledTitle(!!previewBlockedReason, previewBlockedReason)" :class="btnFilled('primary')" class="whitespace-nowrap" @click="runPreview">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
            {{ previewLoading ? t('common.loading') : t('stock.receipt_import.preview') }}
          </button>
        </template>
        <template v-else-if="step === 'preview' && preview">
          <button type="button" data-test="back-mapping" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="backToMapping">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronLeft" /></svg>
            {{ t('stock.receipt_import.back_mapping') }}
          </button>
          <button v-if="canRetryPreview || !preview.can_confirm" type="button" data-test="refresh-preview" :disabled="previewLoading"
            :class="btnOutline('primary')" class="whitespace-nowrap" @click="runPreview">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
            {{ t('stock.receipt_import.refresh_preview') }}
          </button>
          <button v-if="preview.can_confirm" type="button" data-test="confirm-import" :disabled="confirming" :class="btnFilled('success')" class="whitespace-nowrap" @click="confirm">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ confirming ? t('common.saving') : (appending ? t('stock.receipt_import.confirm_append') : t('stock.receipt_import.confirm_create')) }}
          </button>
        </template>
      </div>
      <p v-if="step === 'mapping' && previewBlockedReason" :class="BTN_DISABLED_NOTE" class="mt-2 ml-auto text-right">{{ previewBlockedReason }}</p>
    </template>
  </Modal>
</template>
