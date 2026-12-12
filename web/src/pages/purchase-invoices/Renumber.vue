<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { purchaseInvoicesApi, type PurchaseRenumberBasis, type PurchaseRenumberPlan } from '@/api/purchaseInvoices'
import { renumberApi, type AgendaRenumberPlan, type RenumberAgenda, type RenumberSelection } from '@/api/renumber'
import { numberSeriesApi, type NumberSeriesKind, type NumberSeriesOption, type NumberSeriesScope } from '@/api/numberSeries'
import { cashApi, type CashRegister } from '@/api/cash'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { ICONS, btnFilled, btnOutline, disabledTitle } from '@/components/ui/buttonStyles'
import { numberSeriesLabel } from '@/utils/numberSeries'

/**
 * Přečíslování dokladů jednoho měsíce podle data. Záložky = agendy: přijaté doklady
 * (výchozí), pokladna, ostatní pohledávky, ostatní závazky a interní doklady. Náhled
 * se načte po výběru měsíce, samotné přečíslování až po potvrzení. Přijaté doklady se
 * číslují podle zvoleného data (vystavení, přijetí, DUZP); výchozí je nastavení firmy,
 * které vrací náhled, a server zvolené datum do nastavení uloží při přečíslování.
 * Doklad s číslem jiného měsíce, který se do měsíce přesune, ukáže poznámku. Pravidla (co se
 * přečísluje, co zůstane, kdy je měsíc zamčený) drží backend
 * (PurchaseInvoiceRenumberService, AgendaRenumberService), stránka je jen zobrazuje.
 * Záložka se ukáže jen s právem zápisu dané agendy, stejným, jaké chce server.
 */
type Agenda = 'purchase' | RenumberAgenda

interface ViewRow {
  id: number
  date: string
  party: string
  detail: string
  kind: string
  number: string
  newNumber: string
  changed: boolean
  reason: string
  issued?: string
  received?: string
  taxDate?: string
  fallback?: boolean
  fromPeriod?: string | null
  filedKhSection?: string
  filedKhAggregatePeriod?: boolean
}

interface ViewPlan {
  changes: ViewRow[]
  kept: ViewRow[]
  blocked: ViewRow[]
  hash?: string
}

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const route = useRoute()
const router = useRouter()

const mode = computed(() => supplierStore.currentSupplier?.accounting_mode ?? '')
const cashMode = computed(() => mode.value === 'double_entry' || mode.value === 'tax_evidence')

const tabs = computed<Agenda[]>(() => {
  const out: Agenda[] = []
  if (auth.canWrite('purchase_invoices')) out.push('purchase')
  if (cashMode.value && auth.canWrite('cash.document.write')) out.push('cash')
  if (cashMode.value && auth.canWrite('other_items')) out.push('other_receivable', 'other_payable')
  if (mode.value === 'double_entry' && auth.hasCommercialFeatures && auth.canWrite('accounting.journal.write')) out.push('internal')
  return out
})

const agenda = computed<Agenda>(() => {
  const wanted = String(route.query.agenda ?? 'purchase') as Agenda
  return tabs.value.includes(wanted) ? wanted : (tabs.value[0] ?? 'purchase')
})

function selectTab(tab: Agenda): void {
  void router.replace({ query: { ...route.query, agenda: tab === 'purchase' ? undefined : tab } })
}

const now = new Date()
const period = ref(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`)
const periodTo = ref('')
const seriesSelection = ref<number | 'all' | null>(null)
const seriesOptions = ref<(NumberSeriesOption & { doc_kind: NumberSeriesKind; cashIncome: boolean })[]>([])
const seriesChoices = computed(() => {
  const labelCounts = new Map<string, number>()
  const choices = seriesOptions.value.map(series => {
    const name = numberSeriesLabel(t, series)
    const template = series.template.replace('{PREFIX}', series.prefix ?? '').trim()
    const example = series.next_preview?.trim()
    const label = example
      ? t('purchase_invoice.renumber.series_example', { name, number: example })
      : (template ? `${name} (${template})` : name)
    labelCounts.set(label, (labelCounts.get(label) ?? 0) + 1)
    return { id: series.id, label }
  })
  return choices.map(choice => ({
    id: choice.id,
    label: labelCounts.get(choice.label) === 1 ? choice.label : `${choice.label} · #${choice.id}`,
  }))
})
const internalReceipts = ref(false)
const plan = ref<ViewPlan | null>(null)
const loading = ref(false)
const running = ref(false)
const keptOpen = ref(false)
const dateBasis = ref<PurchaseRenumberBasis | null>(null)
const bases: PurchaseRenumberBasis[] = ['issue', 'received', 'tax']

type DateCol = 'issued' | 'received' | 'taxDate'
const dateColLabel: Record<DateCol, string> = { issued: 'col_date', received: 'col_received', taxDate: 'col_tax_date' }
const basisCol = computed<DateCol>(() => dateBasis.value === 'received' ? 'received' : dateBasis.value === 'tax' ? 'taxDate' : 'issued')
const dateCols = computed<DateCol[]>(() => dateBasis.value === 'tax' ? ['issued', 'received', 'taxDate'] : ['issued', 'received'])

const registers = ref<CashRegister[]>([])
const registerId = ref<number | null>(null)
const registersLoaded = ref(false)

/** Server odmítl potvrzení, protože se náhled mezitím změnil; přečíslovat jde až po novém náhledu. */
const stalePlan = ref(false)
const moves = computed(() => (plan.value?.changes ?? []).filter(c => c.changed))
const canRun = computed(() => !!plan.value && !stalePlan.value && moves.value.length > 0 && plan.value.blocked.length === 0 && !auth.isClientRole)
const isPurchase = computed(() => agenda.value === 'purchase')
/**
 * Přijaté doklady mají dva algoritmy (viz RenumberPurchaseInvoicesAction): výchozí přečíslování
 * jednoho měsíce a přečíslování podle řad, které server zvolí, jakmile je zadaný konec období
 * nebo číselná řada (stejná podmínka jako `selection()`). Texty pravidel se řídí aktivním režimem.
 */
const purchaseSeriesMode = computed(() => isPurchase.value && (!!periodTo.value || seriesSelection.value !== null))
const hasNativeKept = computed(() => isPurchase.value && !purchaseSeriesMode.value
  && (plan.value?.kept ?? []).some(k => k.reason === 'native_series'))
const showKind = computed(() => agenda.value === 'purchase' || agenda.value === 'cash')
const agendaGroup = computed(() => agenda.value === 'other_receivable' || agenda.value === 'other_payable' ? 'other' : agenda.value)
const canSelectSeries = computed(() => isPurchase.value || agenda.value === 'cash' || agenda.value === 'internal')
const cashIncome = computed(() => agenda.value === 'cash' && seriesOptions.value.some(option => option.id === seriesSelection.value && option.cashIncome))
const validRange = computed(() => /^\d{4}-\d{2}$/.test(period.value)
  && (!periodTo.value || (/^\d{4}-\d{2}$/.test(periodTo.value) && periodTo.value >= period.value)))

function docLink(id: number): string {
  switch (agenda.value) {
    case 'cash': return `/accounting/cash?document_id=${id}`
    case 'other_receivable':
    case 'other_payable': return `/other-items/${id}`
    case 'internal': return `/accounting/internal-documents/${id}`
    default: return `/purchase-invoices/${id}`
  }
}

function fromPurchase(p: PurchaseRenumberPlan): ViewPlan {
  const map = (rows: PurchaseRenumberPlan['changes']): ViewRow[] => rows.map(r => ({
    id: r.id, date: r.issue_date, party: r.vendor_name, detail: r.vendor_invoice_number,
    kind: t(`purchase_invoice.document_kind.${r.document_kind}`), number: r.varsymbol,
    newNumber: r.new_varsymbol ?? '', changed: !!r.changed, reason: r.reason ?? '',
    issued: r.issue_date, received: r.received_at, taxDate: r.tax_date, fallback: !!r.date_fallback,
    fromPeriod: r.from_period ?? null,
    filedKhSection: r.filed_kh_section,
    filedKhAggregatePeriod: r.filed_kh_aggregate_period,
  }))
  dateBasis.value = p.date_basis
  return { changes: map(p.changes), kept: map(p.kept), blocked: map(p.blocked), hash: p.plan_hash }
}

/** Období čísla jiného měsíce: 209907 → 07/2099, u roční řady jen rok. */
function periodLabel(p: string): string {
  return p.length === 6 ? `${p.slice(4)}/${p.slice(0, 4)}` : p
}

function movedNote(r: ViewRow): string {
  const notes = []
  if (r.fromPeriod != null && r.changed) notes.push(t('purchase_invoice.renumber.moved_from', { period: periodLabel(r.fromPeriod) }))
  if (r.filedKhSection) notes.push(t('purchase_invoice.renumber.filed_kh', { section: r.filedKhSection }))
  else if (r.filedKhAggregatePeriod) notes.push(t('purchase_invoice.renumber.filed_kh_aggregate'))
  return notes.join(' · ')
}

const hasMoves = computed(() => isPurchase.value && (plan.value?.changes ?? []).some(c => movedNote(c) !== ''))

function fromAgenda(p: AgendaRenumberPlan): ViewPlan {
  const map = (rows: AgendaRenumberPlan['changes']): ViewRow[] => rows.map(r => ({
    id: r.id, date: r.date, party: r.partner, detail: r.description,
    kind: r.doc_type ? t(`cash.type.${r.doc_type}_short`) : '', number: r.number,
    newNumber: r.new_number ?? '', changed: !!r.changed, reason: r.reason ?? '',
  }))
  return { changes: map(p.changes), kept: map(p.kept), blocked: map(p.blocked), hash: p.plan_hash }
}

let seriesRequest = 0
async function loadSeriesOptions() {
  const request = ++seriesRequest
  seriesOptions.value = []
  const scopes: NumberSeriesScope[] = []
  if (agenda.value === 'purchase') scopes.push({ module: 'purchase-invoices' })
  if (agenda.value === 'internal') scopes.push({ module: 'internal-documents' })
  if (agenda.value === 'cash' && registerId.value !== null) {
    scopes.push({ module: 'cash-documents', docType: 'out', registerId: registerId.value },
      { module: 'cash-documents', docType: 'in', registerId: registerId.value })
  }
  try {
    const options = await Promise.all(scopes.map(async scope => {
      const { kind, series } = await numberSeriesApi.options(scope, true)
      const cashIncome = scope.module === 'cash-documents' && scope.docType === 'in'
      return series.map(row => ({ ...row, doc_kind: kind, cashIncome }))
    }))
    if (request === seriesRequest) seriesOptions.value = options.flat()
  } catch (e) {
    if (request === seriesRequest) toast.error(apiErrorMessage(e))
  }
}

function selection(hash?: string): RenumberSelection | undefined {
  if (!periodTo.value && seriesSelection.value === null) return undefined
  return {
    period_to: periodTo.value || period.value,
    number_series_id: typeof seriesSelection.value === 'number' ? seriesSelection.value : undefined,
    plan_hash: hash,
  }
}

function agendaScope(hash?: string) {
  return { register_id: registerId.value ?? undefined, ...selection(hash), plan_hash: hash,
    internal_receipts: cashIncome.value && internalReceipts.value ? 1 as const : undefined }
}

async function ensureRegisters(): Promise<void> {
  if (registersLoaded.value) return
  try {
    registers.value = await cashApi.listRegisters()
    registersLoaded.value = true
    registerId.value = (registers.value.find(r => r.is_default) ?? registers.value[0])?.id ?? null
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

async function fetchPlan(): Promise<ViewPlan | null> {
  const a = agenda.value
  if (a === 'purchase') {
    const scope = selection()
    return fromPurchase(scope
      ? await purchaseInvoicesApi.renumberPreview(period.value, dateBasis.value ?? undefined, scope)
      : await purchaseInvoicesApi.renumberPreview(period.value, dateBasis.value ?? undefined))
  }
  if (a === 'cash' && registerId.value === null) return null
  return fromAgenda(await renumberApi.preview(a, period.value, agendaScope()))
}

let seq = 0
async function load(): Promise<void> {
  const mine = ++seq
  stalePlan.value = false
  plan.value = null
  loading.value = false
  if (!validRange.value || !tabs.value.length) return
  loading.value = true
  try {
    if (agenda.value === 'cash') await ensureRegisters()
    const result = await fetchPlan()
    if (mine === seq) plan.value = result
  } catch (e) {
    if (mine === seq) {
      plan.value = null
      toast.error(apiErrorMessage(e))
    }
  } finally {
    if (mine === seq) loading.value = false
  }
}

async function run(): Promise<void> {
  if (!canRun.value || running.value) return
  const range = periodTo.value && periodTo.value !== period.value ? `${period.value} – ${periodTo.value}` : period.value
  if (!confirm(t('purchase_invoice.renumber.confirm', { count: moves.value.length, period: range }))) return
  running.value = true
  try {
    const a = agenda.value
    const scope = selection(plan.value?.hash) ?? (plan.value?.hash ? { plan_hash: plan.value.hash } : undefined)
    const result = a === 'purchase'
      ? (scope ? await purchaseInvoicesApi.renumber(period.value, dateBasis.value ?? undefined, scope)
        : await purchaseInvoicesApi.renumber(period.value, dateBasis.value ?? undefined))
      : await renumberApi.renumber(a, period.value, agendaScope(plan.value?.hash))
    toast.success(t('purchase_invoice.renumber.done', { count: result.renumbered }))
    plan.value = await fetchPlan()
  } catch (e) {
    if (apiErrorCode(e) === 'renumber_plan_stale') {
      stalePlan.value = true
      return
    }
    toast.error(apiErrorMessage(e))
    void load()
  } finally {
    running.value = false
  }
}

watch([agenda, registerId, () => supplierStore.currentSupplier?.id], () => {
  seriesSelection.value = null
  internalReceipts.value = false
  void loadSeriesOptions()
}, { immediate: true })
watch(seriesSelection, () => { internalReceipts.value = false })
watch([period, periodTo, agenda, registerId, seriesSelection, internalReceipts], () => { void load() }, { immediate: true })
</script>

<template>
  <div>
    <div class="flex items-center justify-between mb-4 gap-3 flex-wrap">
      <div>
        <h1 class="text-2xl font-semibold">{{ tabs.length <= 1 && isPurchase ? t('purchase_invoice.renumber.title') : t('purchase_invoice.renumber.page_title') }}</h1>
      </div>
    </div>

    <label v-if="tabs.length > 1" class="renumber-agenda-picker mb-4 min-w-0 space-y-1 text-sm font-medium">
      <span class="block">{{ t('purchase_invoice.renumber.tabs.label') }}</span>
      <select :value="agenda" class="h-10 w-full rounded-md border border-neutral-300 bg-surface px-3" data-test="renumber-agenda-picker"
        @change="selectTab(($event.target as HTMLSelectElement).value as Agenda)">
        <option v-for="tab in tabs" :key="tab" :value="tab">{{ t(`purchase_invoice.renumber.tabs.${tab}`) }}</option>
      </select>
    </label>
    <nav v-if="tabs.length > 1" class="renumber-tabs flex flex-wrap gap-1 border-b border-neutral-200 mb-4" role="tablist"
      :aria-label="t('purchase_invoice.renumber.tabs.label')" data-test="renumber-tabs">
      <button v-for="tab in tabs" :key="tab" type="button" role="tab" :aria-selected="agenda === tab"
        :data-test="`renumber-tab-${tab}`"
        class="-mb-px cursor-pointer whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium transition-colors"
        :class="agenda === tab
          ? 'border-primary-600 text-primary-700'
          : 'border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900'"
        @click="selectTab(tab)">
        {{ t(`purchase_invoice.renumber.tabs.${tab}`) }}
      </button>
    </nav>

    <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm mb-4 p-4 space-y-3">
      <div class="flex flex-wrap items-end gap-3">
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1" for="renumber-period">
            {{ isPurchase ? t(`purchase_invoice.renumber.period_by_basis.${dateBasis ?? 'issue'}`) : t(`purchase_invoice.renumber.period_by.${agendaGroup}`) }}
          </label>
          <input id="renumber-period" v-model="period" type="month" data-test="renumber-period"
            :disabled="running" class="h-10 max-w-full px-3 border border-neutral-300 rounded-md text-sm bg-surface" />
        </div>
        <div>
          <label for="renumber-period-to" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('purchase_invoice.renumber.period_to') }}</label>
          <input id="renumber-period-to" v-model="periodTo" type="month" :min="period" :disabled="running" data-test="renumber-period-to"
            class="h-10 max-w-full px-3 border border-neutral-300 rounded-md text-sm bg-surface" />
        </div>
        <div v-if="isPurchase">
          <label class="block text-sm font-medium text-neutral-700 mb-1" for="renumber-basis">{{ t('purchase_invoice.renumber.basis') }}</label>
          <select id="renumber-basis" v-model="dateBasis" data-test="renumber-basis" :disabled="dateBasis === null || running"
            class="h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface min-w-48" @change="load()">
            <option v-for="b in bases" :key="b" :value="b">{{ t(`purchase_invoice.renumber.basis_option.${b}`) }}</option>
          </select>
        </div>
        <div v-if="agenda === 'cash'" class="min-w-0 max-w-full">
          <label class="block text-sm font-medium text-neutral-700 mb-1" for="renumber-register">{{ t('purchase_invoice.renumber.register') }}</label>
          <select id="renumber-register" v-model="registerId" data-test="renumber-register" :disabled="running"
            class="h-10 min-w-0 max-w-full px-3 border border-neutral-300 rounded-md text-sm bg-surface sm:min-w-48">
            <option v-for="r in registers" :key="r.id" :value="r.id">{{ r.name }}</option>
          </select>
        </div>
        <div v-if="canSelectSeries" class="min-w-0 max-w-full">
          <label for="renumber-series" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('purchase_invoice.renumber.series_label') }}</label>
          <select id="renumber-series" v-model="seriesSelection" :disabled="running" data-test="renumber-series"
            class="h-10 max-w-full px-3 border border-neutral-300 rounded-md text-sm bg-surface">
            <option :value="null">{{ t('purchase_invoice.renumber.series_default') }}</option>
            <option value="all">{{ t('purchase_invoice.renumber.series_all') }}</option>
            <optgroup v-if="seriesChoices.length" :label="t('purchase_invoice.renumber.series_specific')">
              <option v-for="s in seriesChoices" :key="s.id" :value="s.id">{{ s.label }}</option>
            </optgroup>
          </select>
        </div>
        <button type="button" :class="btnFilled('warning')" class="whitespace-nowrap" data-test="renumber-run"
          :disabled="!canRun || running" :title="disabledTitle(auth.isClientRole, t('purchase_invoice.extraction_review.readonly_client'))"
          @click="run">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
          {{ t('purchase_invoice.renumber.run', { count: moves.length }) }}
        </button>
      </div>
      <p v-if="!validRange && periodTo" class="text-sm text-danger-700" role="status">{{ t('purchase_invoice.renumber.period_invalid') }}</p>
      <label v-if="cashIncome" class="flex cursor-pointer items-start gap-2 text-sm text-neutral-700">
        <input v-model="internalReceipts" type="checkbox" :disabled="running" class="mt-0.5 shrink-0 rounded" data-test="renumber-internal-receipts" />
        {{ t('purchase_invoice.renumber.internal_receipts') }}
      </label>
      <details class="border-t border-neutral-200 pt-2 text-sm text-neutral-600">
        <summary class="w-fit cursor-pointer py-1 font-medium">{{ t('purchase_invoice.renumber.rules') }}</summary>
        <div class="mt-1 max-w-prose space-y-2">
          <p data-test="renumber-intro">{{ purchaseSeriesMode ? t('purchase_invoice.renumber.intro_series')
            : isPurchase ? t('purchase_invoice.renumber.intro') : t(`purchase_invoice.renumber.agenda_intro.${agenda}`) }}</p>
          <p v-if="isPurchase" data-test="renumber-basis-hint">{{ purchaseSeriesMode ? t('purchase_invoice.renumber.basis_hint_series') : t('purchase_invoice.renumber.basis_hint') }}</p>
          <p>{{ isPurchase ? t('purchase_invoice.renumber.tax_note') : t(`purchase_invoice.renumber.agenda_note.${agendaGroup}`) }}</p>
          <p>{{ t('purchase_invoice.renumber.not_offered') }}</p>
        </div>
      </details>
    </div>

    <p v-if="agenda === 'cash' && registersLoaded && !registers.length" class="text-sm text-neutral-500 mb-4">
      {{ t('purchase_invoice.renumber.no_register') }}
    </p>

    <div v-if="loading && !plan" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

    <template v-else-if="plan">
      <div v-if="stalePlan" class="mb-4 p-3 rounded-md border border-warning-500/40 bg-warning-50 text-sm text-warning-700 flex flex-wrap items-center justify-between gap-3"
        role="status" data-test="renumber-stale">
        <p class="max-w-prose">{{ t('purchase_invoice.renumber.stale_plan') }}</p>
        <button type="button" :class="btnOutline('warning')" class="whitespace-nowrap" data-test="renumber-stale-reload" @click="load()">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
          {{ t('purchase_invoice.renumber.stale_reload') }}
        </button>
      </div>

      <div v-if="hasNativeKept" class="mb-4 p-3 rounded-md border border-neutral-200 bg-neutral-50 text-sm text-neutral-700 flex flex-wrap items-center justify-between gap-3"
        data-test="renumber-native-hint">
        <p class="max-w-prose">{{ t('purchase_invoice.renumber.native_series_hint') }}</p>
        <button type="button" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="renumber-switch-series"
          :disabled="running" @click="seriesSelection = 'all'">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.swap" /></svg>
          {{ t('purchase_invoice.renumber.switch_to_series') }}
        </button>
      </div>

      <div v-if="plan.blocked.length" class="mb-4 p-3 rounded-md border border-danger-500/40 bg-danger-50 text-sm text-danger-700" data-test="renumber-blocked">
        <p class="font-medium">{{ t('purchase_invoice.renumber.blocked_title') }}</p>
        <p class="mt-1">{{ t('purchase_invoice.renumber.blocked_hint') }}</p>
        <ul class="mt-1 space-y-0.5">
          <li v-for="b in plan.blocked" :key="b.id">
            <RouterLink :to="docLink(b.id)" class="font-mono hover:underline">{{ b.number }}</RouterLink>
            · {{ formatDate(b.date) }} · {{ t(`purchase_invoice.renumber.reason.${b.reason}`) }}
          </li>
        </ul>
      </div>

      <p v-if="!plan.changes.length" class="text-sm text-neutral-500 mb-4">{{ t('purchase_invoice.renumber.nothing') }}</p>
      <p v-else-if="!moves.length" class="text-sm text-success-600 mb-4">
        {{ isPurchase ? t('purchase_invoice.renumber.in_order') : t('purchase_invoice.renumber.in_order_agenda') }}
      </p>
      <p v-else class="text-sm text-neutral-700 mb-2">{{ t('purchase_invoice.renumber.changes_count', { count: moves.length }) }}</p>

      <div v-if="plan.changes.length" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto mb-4">
        <table class="hidden md:table w-full text-sm" data-test="renumber-table">
          <thead class="bg-neutral-50 text-neutral-500 text-xs">
            <tr>
              <template v-if="isPurchase">
                <th v-for="col in dateCols" :key="col" class="text-left font-medium px-3 py-2" :data-test="`renumber-col-${col}`">{{ t(`purchase_invoice.renumber.${dateColLabel[col]}`) }}</th>
              </template>
              <th v-else class="text-left font-medium px-3 py-2">{{ t(`purchase_invoice.renumber.col_date_by.${agendaGroup}`) }}</th>
              <th class="text-left font-medium px-3 py-2">{{ isPurchase ? t('purchase_invoice.renumber.col_vendor') : t('purchase_invoice.renumber.col_partner') }}</th>
              <th class="text-left font-medium px-3 py-2">{{ isPurchase ? t('purchase_invoice.renumber.col_vendor_number') : t('purchase_invoice.renumber.col_description') }}</th>
              <th v-if="showKind" class="text-left font-medium px-3 py-2">{{ t('purchase_invoice.renumber.col_kind') }}</th>
              <th class="text-left font-medium px-3 py-2">{{ t('purchase_invoice.renumber.col_old') }}</th>
              <th class="text-left font-medium px-3 py-2">{{ t('purchase_invoice.renumber.col_new') }}</th>
              <th v-if="hasMoves" class="text-left font-medium px-3 py-2" data-test="renumber-col-note">{{ t('purchase_invoice.renumber.col_note') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in plan.changes" :key="c.id" class="border-t border-neutral-100" :class="c.changed ? '' : 'text-neutral-400'">
              <template v-if="isPurchase">
                <td v-for="col in dateCols" :key="col" class="px-3 py-2 whitespace-nowrap" :class="col === basisCol ? 'font-medium' : ''">
                  <template v-if="c.fallback && col === basisCol">
                    <span>—</span>
                    <span class="block text-xs font-normal text-warning-700" data-test="renumber-fallback">{{ t(`purchase_invoice.renumber.fallback.${dateBasis}`) }}</span>
                  </template>
                  <template v-else>{{ c[col] ? formatDate(c[col]) : '—' }}</template>
                </td>
              </template>
              <td v-else class="px-3 py-2 whitespace-nowrap">{{ formatDate(c.date) }}</td>
              <td class="px-3 py-2">{{ c.party }}</td>
              <td class="px-3 py-2" :class="isPurchase ? 'font-mono' : ''">{{ c.detail }}</td>
              <td v-if="showKind" class="px-3 py-2">{{ c.kind }}</td>
              <td class="px-3 py-2 font-mono">
                <RouterLink :to="docLink(c.id)" class="hover:underline">{{ c.number }}</RouterLink>
              </td>
              <td class="px-3 py-2 font-mono" :class="c.changed ? 'font-semibold text-warning-700' : ''">
                {{ c.changed ? c.newNumber : t('purchase_invoice.renumber.unchanged') }}
              </td>
              <td v-if="hasMoves" class="px-3 py-2 text-xs text-neutral-600" :data-test="`renumber-moved-${c.id}`">{{ movedNote(c) }}</td>
            </tr>
          </tbody>
        </table>
        <ul class="md:hidden divide-y divide-neutral-100 [overflow-wrap:anywhere]">
          <li v-for="c in plan.changes" :key="c.id" class="p-3 text-sm" :class="c.changed ? '' : 'text-neutral-400'">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
              <span class="font-medium">{{ c.party }}</span>
              <span class="text-xs">{{ formatDate(c.date) }}</span>
            </div>
            <div class="text-xs text-neutral-500">{{ [c.kind, c.detail].filter(Boolean).join(' · ') }}</div>
            <div v-if="isPurchase && c.fallback" class="text-xs text-warning-700">{{ t(`purchase_invoice.renumber.fallback.${dateBasis}`) }}</div>
            <div v-if="movedNote(c)" class="text-xs text-neutral-600">{{ movedNote(c) }}</div>
            <div class="mt-1 font-mono text-xs">
              {{ c.number }} → <span :class="c.changed ? 'font-semibold text-warning-700' : ''">{{ c.changed ? c.newNumber : t('purchase_invoice.renumber.unchanged') }}</span>
            </div>
          </li>
        </ul>
      </div>

      <div v-if="plan.kept.length" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-x-auto" data-test="renumber-kept">
        <button type="button" class="w-full flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-left hover:bg-neutral-50"
          :aria-expanded="keptOpen" @click="keptOpen = !keptOpen">
          <span>
            <span class="block text-sm font-medium text-neutral-700">{{ t('purchase_invoice.renumber.kept_title', { count: plan.kept.length }) }}</span>
            <span class="block text-xs text-neutral-500">{{ purchaseSeriesMode ? t('purchase_invoice.renumber.kept_hint_series')
              : isPurchase ? t('purchase_invoice.renumber.kept_hint') : t('purchase_invoice.renumber.kept_hint_agenda') }}</span>
          </span>
          <svg class="w-4 h-4 text-neutral-400 transition-transform shrink-0" :class="keptOpen ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevron" /></svg>
        </button>
        <template v-if="keptOpen">
          <table class="hidden md:table w-full text-sm border-t border-neutral-200">
            <thead class="bg-neutral-50 text-neutral-500 text-xs">
              <tr>
                <template v-if="isPurchase">
                <th v-for="col in dateCols" :key="col" class="text-left font-medium px-3 py-2" :data-test="`renumber-col-${col}`">{{ t(`purchase_invoice.renumber.${dateColLabel[col]}`) }}</th>
              </template>
              <th v-else class="text-left font-medium px-3 py-2">{{ t(`purchase_invoice.renumber.col_date_by.${agendaGroup}`) }}</th>
                <th class="text-left font-medium px-3 py-2">{{ isPurchase ? t('purchase_invoice.renumber.col_vendor') : t('purchase_invoice.renumber.col_partner') }}</th>
                <th class="text-left font-medium px-3 py-2">{{ isPurchase ? t('purchase_invoice.renumber.col_vendor_number') : t('purchase_invoice.renumber.col_description') }}</th>
                <th v-if="showKind" class="text-left font-medium px-3 py-2">{{ t('purchase_invoice.renumber.col_kind') }}</th>
                <th class="text-left font-medium px-3 py-2">{{ t('purchase_invoice.renumber.col_old') }}</th>
                <th class="text-left font-medium px-3 py-2">{{ t('purchase_invoice.renumber.col_reason') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="k in plan.kept" :key="k.id" class="border-t border-neutral-100 text-neutral-600">
                <template v-if="isPurchase">
                  <td v-for="col in dateCols" :key="col" class="px-3 py-2 whitespace-nowrap">{{ k[col] && !(k.fallback && col === basisCol) ? formatDate(k[col]) : '—' }}</td>
                </template>
                <td v-else class="px-3 py-2 whitespace-nowrap">{{ formatDate(k.date) }}</td>
                <td class="px-3 py-2">{{ k.party }}</td>
                <td class="px-3 py-2" :class="isPurchase ? 'font-mono' : ''">{{ k.detail }}</td>
                <td v-if="showKind" class="px-3 py-2">{{ k.kind }}</td>
                <td class="px-3 py-2 font-mono">
                  <RouterLink :to="docLink(k.id)" class="hover:underline">{{ k.number }}</RouterLink>
                </td>
                <td class="px-3 py-2" :data-test="`renumber-kept-reason-${k.id}`">{{ t(`purchase_invoice.renumber.reason.${k.reason}`) }}</td>
              </tr>
            </tbody>
          </table>
          <ul class="md:hidden divide-y divide-neutral-100 border-t border-neutral-200 [overflow-wrap:anywhere]">
            <li v-for="k in plan.kept" :key="k.id" class="p-3 text-sm text-neutral-600">
              <div class="flex flex-wrap items-baseline justify-between gap-2">
                <span class="font-medium">{{ k.party }}</span>
                <span class="text-xs">{{ formatDate(k.date) }}</span>
              </div>
              <RouterLink :to="docLink(k.id)" class="font-mono text-xs hover:underline">{{ k.number }}</RouterLink>
              <span class="text-xs"> · {{ t(`purchase_invoice.renumber.reason.${k.reason}`) }}</span>
            </li>
          </ul>
        </template>
      </div>
    </template>
  </div>
</template>

<style scoped>
.renumber-agenda-picker { display: none; }
@container workspace (max-width: 45rem) {
  .renumber-tabs { display: none; }
  .renumber-agenda-picker { display: block; }
}
</style>
