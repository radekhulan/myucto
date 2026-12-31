<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { personalNumberLabel } from './employmentLifecycleUi'
import { onBeforeRouteLeave, RouterLink, useRoute, useRouter } from 'vue-router'
import {
  payrollApi,
  type PayrollQuickHoursFilter,
  type PayrollQuickInputSort,
  type PayrollQuickInputSortKey,
  type PayrollQuickInputFailure,
  type PayrollQuickInputRef,
  type PayrollQuickInputRow,
  type PayrollQuickInputSavePayload,
  type PayrollQuickSurchargeKind,
  type PayrollQuickSurchargeState,
  type PayrollQuickComponentCell,
  type PayrollQuickComponentColumn,
  type PayrollQuickInputTotals,
  type PayrollRecurringMaterialization,
} from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { btnFilled, btnFilledSm, btnOutline, btnOutlineSm, disabledTitle, BTN_DISABLED_NOTE, ICONS } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import Drawer from '@/components/ui/Drawer.vue'
import Modal from '@/components/ui/Modal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import PayrollFocusNotice from '@/components/payroll/PayrollFocusNotice.vue'
import PayrollPeriodScopePicker from '@/components/payroll/PayrollPeriodScopePicker.vue'
import PayrollInputHistory from '@/components/payroll/PayrollInputHistory.vue'
import PayrollWorkedHoursSummary from '@/components/payroll/PayrollWorkedHoursSummary.vue'
import PayrollHourlyWagePreview from '@/components/payroll/PayrollHourlyWagePreview.vue'
import { uniqueBy } from './payrollFieldFeedback'
import { payrollQuickInputBlockerMessage } from './payrollQuickInputBlockerMessage'
import { averageEarningsTarget } from './payrollRemediation'
import PayrollWorkedHoursPanel from '@/components/payroll/PayrollWorkedHoursPanel.vue'
import PayrollImportedHoursDialog from '@/components/payroll/PayrollImportedHoursDialog.vue'
import {
  payrollPeriodRange,
  payrollPeriodScopeFromQuery,
  payrollPeriodScopeToQuery,
  type PayrollPeriodScope,
} from '@/pages/payroll/payrollPeriodScope'
import PayrollQuickFieldState from '@/components/payroll/PayrollQuickFieldState.vue'
import PayrollQuickColumnMenu from '@/components/payroll/PayrollQuickColumnMenu.vue'
import type { PayrollQuickColumnGroup } from '@/components/payroll/payrollQuickColumns'
import { payrollQueryId, payrollQueryValue } from '@/pages/payroll/payrollAgendaLinks'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import {
  parsePayrollAmountToMinor,
  parsePayrollHoursToMilli,
  payrollInputEditable,
  payrollMinorToInput,
  payrollQueryPeriod,
} from '@/pages/payroll/payrollComponentsUi'
// Formátování je sdílené (useFormat) — místní kopie se rozcházely v locale i tvaru.
import { formatMoneyMinor, formatPeriod, formatPeriodNumeric } from '@/composables/useFormat'
import { addMonthsIso } from '@/utils/date'
import { formatPayrollDuration } from './payrollDuration'

interface UiRow extends PayrollQuickInputRow {
  baseAmount: string
  overtimeHours: string
  overtimeAmount: string
  bonusAmount: string
  /** Rozepsané hodiny a počty vlivů příplatků, klíč = druh. */
  surchargeHours: Record<PayrollQuickSurchargeKind, string>
  surchargeFactors: Record<PayrollQuickSurchargeKind, string>
  /** Rozepsané částky buněk sloupců mzdových složek, klíč = kód složky. */
  componentAmounts: Record<string, string>
  /** Buňky, na které uživatel sáhl — jen ty odcházejí na server. */
  componentDirty: Record<string, boolean>
  /** Buňky, u kterých uživatel požádal o návrat na hodnotu z importu. */
  componentRevert: Record<string, boolean>
}

/**
 * Pořadí sloupců příplatků. Věcné, ne podle čísla paragrafu: noční a víkend
 * vyplňuje směnný provoz každý měsíc, svátek přijde párkrát do roka a ztížené
 * prostředí se týká menšiny pracovišť. Musí odpovídat serveru
 * (`PayrollSurchargeKind::quickManualEntry()`).
 */
const SURCHARGE_KINDS: PayrollQuickSurchargeKind[] = [
  'night',
  'weekend',
  'holiday',
  'difficult_environment',
]

/**
 * Přepínač příplatkových sloupců si pamatujeme na uživateli.
 *
 * Směnný provoz ho má trvale zapnutý, běžná kancelář ho nikdy neuvidí. Kdyby se
 * stav neukládal, mzdová účetní by ho odklikávala každý měsíc znovu — a to je
 * přesně ten druh drobného tření, kvůli kterému se pak příplatky „radši" zadají
 * jako volná odměna a zákonný rozpad se ztratí.
 *
 * Stav se ukládá do preferencí tabulky (`table.payroll-quick-inputs`, příznak
 * `surcharges`), stejně jako volba sloupců složek. Samostatný klíč
 * `payroll.quick_inputs.surcharges` server nikdy nepřijal — není mezi
 * povolenými klíči preferencí — takže se přepínač ve skutečnosti nepamatoval.
 */
const SURCHARGE_FLAG = 'surcharges'

type ValidationCode =
  | 'amount_required'
  | 'amount_format'
  | 'amount_non_negative'
  | 'amount_limit'
  | 'hours_required'
  | 'hours_format'
  | 'hours_non_negative'
  | 'hours_limit'
  | 'surcharge_hours_limit'
  | 'factors_required'
  | 'factors_range'

const MAX_AMOUNT_MINOR = 1_000_000_000_000
const MAX_OVERTIME_HOURS_MILLI = 1_000_000
/**
 * Strop hodin jednoho příplatku za měsíc — 744 h je nejdelší kalendářní měsíc.
 * Shodný s `PayrollQuickSurchargeCalculator::MAX_HOURS_MILLI`; větší číslo je
 * vždycky překlep, ne směna.
 */
const MAX_SURCHARGE_HOURS_MILLI = 744_000
const { t, te, locale } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const route = useRoute()
const router = useRouter()
const period = ref(payrollQueryPeriod(route.query))
const loading = ref(false)
/*
 * Selhalo načtení? Pak o obsahu nevíme NIC — a to je něco jiného než „nic tu
 * není". Toast s chybou za pár vteřin zmizí a bez tohohle příznaku by na
 * obrazovce zůstal prázdný stav, který lže.
 */
const loadFailed = ref(false)
const saving = ref(false)
const rows = ref<UiRow[]>([])
const loadedPeriod = ref<string | null>(null)
const saveError = ref<string | null>(null)
const saveConflict = ref(false)
let loadGeneration = 0

/*
 * Rozepsané řádky napříč stránkami.
 *
 * `rows` drží jen zobrazenou stránku, takže „Uložit vše" ukládalo dvacetinu
 * práce a u 500 lidí to bylo dvacet uložení a dvacet šancí na konflikt verzí.
 * Editované řádky proto přežívají přelistování tady a odcházejí spolu s tou
 * stránkou, na které uživatel právě stojí.
 *
 * Posílají se JEN skutečně změněné řádky (plus aktuální stránka) — nasypat
 * serveru všech 500 vztahů při každém uložení by z toho udělalo jiný problém.
 */
const pending = ref(new Map<number, UiRow>())
/** Co server odmítl uložit, klíč `employment_id:pole`. */
const fieldErrors = ref<Record<string, string>>({})
/** Sloupce mzdových složek, které server v měsíci nabízí, a součty za celé období. */
const componentColumns = ref<PayrollQuickComponentColumn[]>([])
const periodTotals = ref<PayrollQuickInputTotals | null>(null)
/*
 * Měsíc před prvním mzdovým obdobím firmy.
 *
 * Po převodu mezd z předchozího programu se tu dá listovat i do měsíců, které
 * MyÚčto vůbec nepočítá. Rychlé zadání je tam k ničemu, ale zakázat ho nemá
 * smysl — stačí, aby to uživatel věděl dřív, než začne vyplňovat.
 */
const historicalMonth = ref(false)
const payrollStartPeriod = ref<string | null>(null)
const columnsMenuOpen = ref(false)
/** Strop jedné dávky na serveru (PayrollQuickInputValidator). */
const SAVE_CHUNK = 500

const COLUMNS: ColumnDef[] = [
  { key: 'person', labelKey: 'payroll.quick_inputs.person', required: true },
  { key: 'income_amount', labelKey: 'payroll.quick_inputs.income_amount', required: true },
  { key: 'overtime', labelKey: 'payroll.quick_inputs.overtime' },
  { key: 'bonus_amount', labelKey: 'payroll.quick_inputs.bonus_amount' },
  { key: 'gross_preview', labelKey: 'payroll.quick_inputs.gross_preview' },
]
const tbl = useTablePrefs('payroll-quick-inputs', COLUMNS)

const pageSize = 25
const total = ref(0)
let resumeHours = payrollQueryId(route.query, 'resume_hours')
const resumePage = payrollQueryId(route.query, 'hours_page') ?? 1
const offset = ref(resumeHours !== null && resumePage <= 10_000 ? (resumePage - 1) * pageSize : 0)
const currentPage = computed(() => Math.floor(offset.value / pageSize) + 1)
const simpleView = ref(payrollQueryValue(route.query, 'view') === 'hours')
const hoursFilters = ['hourly', 'missing', 'review', 'approved', 'closed', 'imported'] as const
const hoursFilter = ref<PayrollQuickHoursFilter>(hoursFilters.find(filter => filter === payrollQueryValue(route.query, 'hours_status')) ?? 'all')
const effectiveHoursFilter = computed(() => simpleView.value && hoursFilter.value === 'all' ? 'hourly' : hoursFilter.value)
const hoursCounts = ref<Awaited<ReturnType<typeof payrollApi.quickInputs>>['hours_counts']>()
const importedHoursCount = ref(0)
const showHours = computed(() => (hoursCounts.value?.hourly ?? 0) > 0 || rows.value.some(hasHourlyRow))
const hoursArgs = (): [] | [PayrollQuickHoursFilter] => effectiveHoursFilter.value === 'all' ? [] : [effectiveHoursFilter.value]
const QUICK_SORT_KEYS: PayrollQuickInputSortKey[] = ['last_name', 'code', 'start_date']
const listSort = computed<PayrollQuickInputSort>(() => {
  const saved = tbl.sort.value
  const key = QUICK_SORT_KEYS.find(candidate => candidate === saved?.key)
  return key === undefined ? { key: 'last_name', dir: 'asc' } : { key, dir: saved?.dir === 'desc' ? 'desc' : 'asc' }
})
const listSortKey = computed(() => `${listSort.value.key}:${listSort.value.dir}`)
let requestedSortKey = listSortKey.value
const listArgs = (): [PayrollQuickHoursFilter?, PayrollQuickInputSort?] =>
  listSortKey.value === 'last_name:asc' ? hoursArgs() : [hoursArgs()[0], listSort.value]
function sortBy(key: PayrollQuickInputSortKey): void {
  if (!leaveHours()) return
  const dir = listSort.value.key === key && listSort.value.dir === 'asc' ? 'desc' : 'asc'
  tbl.setSort(key === 'last_name' && dir === 'asc' ? null : { key, dir })
}
function sortState(key: PayrollQuickInputSortKey): 'ascending' | 'descending' | 'none' {
  return listSort.value.key !== key ? 'none' : listSort.value.dir === 'asc' ? 'ascending' : 'descending'
}

/**
 * Zúžení na jeden vztah z odkazu na kartě zaměstnance (`?employment=12`).
 *
 * Zužuje SERVER (`quick-inputs?employment_id=`), a to do téhož dotazu jako
 * stránkování — dokud filtroval prohlížeč nad načtenou stránkou, vztah z jiné
 * strany se tiše neprojevil. Ukládání dostává zúžení taky: `payload()` posílá
 * právě to, co je v `rows`, takže nezúžená odpověď by po uložení nasypala do
 * formuláře lidi, které uživatel nevidí.
 */
const focusEmploymentId = ref<number | null>(payrollQueryId(route.query, 'employment'))

/*
 * Rozsah období — jen při zúžení na jeden vztah.
 *
 * Mřížka je ze své podstaty MĚSÍČNÍ: ukládá se `period` + řádky a server na ni
 * váže zámek měsíce i kontroly. Rozsah ji proto nerozšiřuje, ale VYSTŘÍDÁ
 * historií, která je ke čtení. Kdo přijde z karty zaměstnance, se totiž
 * neptá „co zadám za srpen", ale „co tenhle člověk bral" — a na to měsíční
 * mřížka odpovědět neumí, ani kdyby se v ní listovalo měsíc po měsíci.
 */
const scope = ref<PayrollPeriodScope>(
  payrollQueryId(route.query, 'employment') === null
    ? 'month'
    : payrollPeriodScopeFromQuery(route.query),
)
const scopeRange = computed(() => payrollPeriodRange(scope.value, period.value))
const historyMode = computed(() =>
  focusEmploymentId.value !== null && scopeRange.value !== null)

function changeScope(next: PayrollPeriodScope): void {
  if (scope.value === next) return
  if (!leaveHours()) return
  scope.value = next
  void router.replace({ query: payrollPeriodScopeToQuery(route.query, next) })
}

/** Proklik z historie zpět do editovatelného měsíce. */
function openHistoryPeriod(next: string): void {
  if (next !== period.value && !leaveQuickInputsPeriod()) return
  period.value = next
  scope.value = 'month'
  void router.replace({
    query: { ...payrollPeriodScopeToQuery(route.query, 'month'), period: next },
  })
  offset.value = 0
  void load()
}

/*
 * Lišta se zúžením musí být vidět i tehdy, když zúžení nedalo nic. Bez ní zůstane
 * prázdná tabulka a uživatel nemá jak poznat, že se dívá na zúžený seznam — ani
 * jak se ze zúžení dostat.
 *
 * Slepé zúžení jméno neunese: zužuje se na VZTAH a jeho jméno chodí jen se
 * řádky, které tentokrát nepřišly. Dotáhnout ho zvlášť by stálo dva požadavky
 * (vztah → osoba), takže lišta radši mluví obecně, než aby ukazovala id.
 */
const focusName = computed(() => {
  if (focusEmploymentId.value === null) return null
  return rows.value.length > 0
    ? rows.value[0].full_name
    : effectiveHoursFilter.value === 'all' ? t('payroll.agendas.focus.unknown_person') : null
})
/**
 * Server zúžení uplatnil a nezbylo nic — prázdno se musí pojmenovat, ne mlčet.
 *
 * V historii se ale mlčí schválně: ta se ptá na rozsah, ne na vybraný měsíc,
 * a „v tomhle měsíci nic není" by pod tabulkou plnou měsíců znělo jako chyba.
 */
const focusMissing = computed(() =>
  focusEmploymentId.value !== null && !loading.value && !loadFailed.value
  && !historyMode.value && effectiveHoursFilter.value === 'all'
  && loadedPeriod.value === period.value && rows.value.length === 0)

function clearFocus(): void {
  if (!leaveHours()) return
  focusEmploymentId.value = null
  // Historie bez zúžení nedává smysl — byla by to historie celé firmy.
  scope.value = 'month'
  const query = payrollPeriodScopeToQuery(route.query, 'month')
  delete query.employment
  void router.replace({ query })
  reload()
}

/*
 * Hledání podle jména nebo osobního čísla.
 *
 * Stránka je stránkovaná SERVEREM, takže hledat v načtených 25 řádcích by
 * našlo jen toho, kdo je náhodou na zobrazené stránce. Hledá proto server,
 * v celém měsíci a se stránkováním i počtem za výsledek. Rozepsané změny
 * hledání neruší: `pending` drží řádky napříč stránkami i výsledky hledání
 * a uložení je pošle, i když je aktuální hledání nevrací.
 */
const SEARCH_DEBOUNCE_MS = 300
const initialSearch = typeof route.query.q === 'string' ? route.query.q.trim() : ''
const searchQuery = ref(initialSearch)
const appliedSearch = ref(initialSearch)
let searchTimer: ReturnType<typeof setTimeout> | null = null

function cancelSearchTimer(): void {
  if (searchTimer !== null) {
    clearTimeout(searchTimer)
    searchTimer = null
  }
}

function onSearchInput(): void {
  cancelSearchTimer()
  searchTimer = setTimeout(applySearch, SEARCH_DEBOUNCE_MS)
}

function applySearch(): void {
  cancelSearchTimer()
  const next = searchQuery.value.trim()
  if (next === appliedSearch.value) return
  if (!leaveHours()) {
    searchQuery.value = appliedSearch.value
    return
  }
  appliedSearch.value = next
  const query = { ...route.query }
  if (next === '') delete query.q
  else query.q = next
  void router.replace({ query })
  reload()
}

function clearSearch(): void {
  searchQuery.value = ''
  applySearch()
}

onBeforeUnmount(cancelSearchTimer)

function goToPage(nextPage: number): void {
  if (!leaveHours()) return
  offset.value = Math.max(0, (nextPage - 1) * pageSize)
  void load()
}

/** Změna období mění obsah seznamu, takže stránka musí zpět na začátek. */
function reload(): void {
  offset.value = 0
  void load()
}

/*
 * Jiný měsíc = jiná data. Rozepsané řádky se zahazují spolu s ním, jinak by se
 * do nového období přelilo, co uživatel psal do starého.
 */
function changePeriod(event: Event): void {
  const input = event.target as HTMLInputElement
  if (input.value === period.value) return
  if (!leaveQuickInputsPeriod()) {
    input.value = period.value
    return
  }
  period.value = input.value
  void router.replace({ query: { ...route.query, period: period.value } })
  reload()
}

const canWrite = computed(() => auth.canWrite('payroll.inputs.write'))
/*
 * Právo schvalovat mění to, co uložení znamená: server takovému uživateli
 * uloží vstup rovnou jako schválený, takže mzdový běh nedrží blokátor
 * `draft_inputs_present` a schvalovat na jiné obrazovce se nemusí nic.
 */
const canApprove = computed(() => auth.canWrite('payroll.approve'))
const canWriteTime = computed(() => auth.canWrite('payroll.time.write'))
function hasHourlyEvidence(row: PayrollQuickInputRow): boolean {
  return row.hourly_remuneration_in_period === true || row.hourly_wage_preview?.settlement_only === true
}
const canReopenTime = computed(() => auth.canWrite('payroll.reopen'))
const canConvertHours = computed(() => canWrite.value && canWriteTime.value && canApprove.value)
const conversion = ref<{ row: UiRow; period: string; position: number; inQueue: boolean } | null>(null)
const hasNextConversion = computed(() => conversion.value?.inQueue === true && conversion.value.position + 1 < total.value)
const hoursFilterControl = ref<HTMLSelectElement | null>(null)
let conversionTrigger: HTMLElement | null = null

function showConversion(row: UiRow): boolean {
  return canConvertHours.value && !historicalMonth.value && row.imported_hours_conversion === true
    && (row.imported_hours_status !== 'approved' || canReopenTime.value)
    && (row.hourly_remuneration_in_period === true || auth.canWrite('payroll.employment.write'))
}

function openConversion(row: UiRow): void {
  if (!showConversion(row) || loading.value || saving.value || loadedPeriod.value !== period.value) return
  if (pending.value.has(row.employment_id)) {
    toast.warning(t('payroll.quick_inputs.conversion.pending_row'))
    return
  }
  conversionTrigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
  conversion.value = { row, period: period.value, position: offset.value + rows.value.findIndex(item => item.employment_id === row.employment_id), inQueue: effectiveHoursFilter.value === 'imported' }
}

function closeConversion(restoreFocus = true): void {
  conversion.value = null
  const trigger = conversionTrigger
  conversionTrigger = null
  if (restoreFocus) void nextTick(() => (trigger?.isConnected ? trigger : hoursFilterControl.value)?.focus({ preventScroll: true }))
}

async function showConversionAt(position: number): Promise<void> {
  const old = conversion.value
  if (!old || old.period !== period.value || effectiveHoursFilter.value !== 'imported' || position >= total.value) {
    closeConversion()
    return
  }
  const pageOffset = Math.floor(position / pageSize) * pageSize
  if (pageOffset !== offset.value) {
    offset.value = pageOffset
    if (!await load(true, position - pageOffset) || conversion.value !== old) return
  }
  const row = rows.value[position - pageOffset]
  if (!row || !showConversion(row) || pending.value.has(row.employment_id)) {
    closeConversion()
    if (row && pending.value.has(row.employment_id)) toast.warning(t('payroll.quick_inputs.conversion.pending_row'))
    return
  }
  if (simpleView.value) workedEmploymentId.value = row.employment_id
  conversion.value = { ...old, row, position }
}

async function finishConversion(payableMinor: number, advance: boolean): Promise<void> {
  const old = conversion.value
  toast.success(t('payroll.quick_inputs.conversion.done', { amount: formatMoney(payableMinor) }))
  if (!old || old.period !== period.value) return
  if (!advance) closeConversion()
  if (!await load(true)) {
    if (conversion.value === old) closeConversion()
    return
  }
  if (old.inQueue && rows.value.length === 0 && total.value > 0) {
    offset.value = Math.floor((total.value - 1) / pageSize) * pageSize
    await load(true)
  }
  if (advance && conversion.value === old) {
    await showConversionAt(old.position)
  } else if (simpleView.value && !activeWorkedRow.value) {
    workedEmploymentId.value = rows.value[0]?.employment_id ?? null
  }
}

const workedEmploymentId = ref<number | null>(null)
const workedPanel = ref<InstanceType<typeof PayrollWorkedHoursPanel> | null>(null)
const activeWorkedRow = computed(() => rows.value.find(row => row.employment_id === workedEmploymentId.value) ?? null)
const InlineAbsence = defineAsyncComponent(() => import('./AbsenceManagement.vue'))
const InlineRecurring = defineAsyncComponent(() => import('./PayrollComponents.vue'))
const absenceFormId = useId()
const recurringFormId = useId()
const absenceEntry = ref<{ employmentId: number; period: string; name: string; formId: string } | null>(null)
const absenceEditor = ref<{ busy: boolean; dirty: boolean; showSubmit: boolean; canSubmit: boolean } | null>(null)
const workedRefreshFailed = ref<'absence' | 'recurring' | null>(null)
const recurringEntry = ref<{ employmentId: number; period: string; name: string; formId: string } | null>(null)
const recurringEditor = ref<{ busy: boolean; dirty: boolean; showSubmit: boolean } | null>(null)
let absenceTrigger: HTMLElement | null = null
let absenceChanged = false
let recurringTrigger: HTMLElement | null = null
let recurringChanged = false

function openAbsence(row: UiRow, event: MouseEvent): void {
  absenceTrigger = event.currentTarget as HTMLElement
  absenceChanged = false
  absenceEntry.value = { employmentId: row.employment_id, period: period.value, name: row.full_name, formId: absenceFormId }
}

async function refreshWorkedRow(source: 'absence' | 'recurring'): Promise<void> {
  const employmentId = workedEmploymentId.value
  const requestedPeriod = period.value
  if (employmentId === null) return
  workedRefreshFailed.value = null
  try {
    const result = await payrollApi.quickInputs(requestedPeriod, { limit: 1, offset: 0 }, employmentId)
    if (period.value !== requestedPeriod || workedEmploymentId.value !== employmentId) return
    const rowIndex = rows.value.findIndex(row => row.employment_id === employmentId)
    const fresh = result.items.find(row => row.employment_id === employmentId)
    if (rowIndex < 0 || !fresh) {
      workedRefreshFailed.value = source
      return
    }
    rows.value[rowIndex] = applyPending(fresh)
    await nextTick()
    if (source === 'absence') workedPanel.value?.refreshAfterAbsence()
  } catch {
    if (period.value === requestedPeriod && workedEmploymentId.value === employmentId) workedRefreshFailed.value = source
  }
}

async function closeAbsence(): Promise<void> {
  if (absenceEditor.value?.busy) return
  if (absenceEditor.value?.dirty && !window.confirm(t('payroll.quick_inputs.person_month.discard_absence'))) return
  const refresh = absenceChanged
  const trigger = absenceTrigger
  absenceEntry.value = null
  absenceTrigger = null
  await nextTick()
  trigger?.focus({ preventScroll: true })
  if (refresh) await refreshWorkedRow('absence')
}

function openRecurring(row: UiRow, event: MouseEvent): void {
  recurringTrigger = event.currentTarget as HTMLElement
  recurringChanged = false
  recurringEntry.value = { employmentId: row.employment_id, period: period.value, name: row.full_name, formId: recurringFormId }
}

async function closeRecurring(): Promise<void> {
  if (recurringEditor.value?.busy) return
  if (recurringEditor.value?.dirty && !window.confirm(t('payroll.components.recurring.discard_edit'))) return
  const refresh = recurringChanged
  const trigger = recurringTrigger
  recurringEntry.value = null
  recurringTrigger = null
  await nextTick()
  trigger?.focus({ preventScroll: true })
  if (refresh) await refreshWorkedRow('recurring')
}

const workedReturnTo = computed(() => {
  if (!activeWorkedRow.value) return null
  const query = new URLSearchParams({ period: period.value, resume_hours: String(activeWorkedRow.value.employment_id) })
  if (simpleView.value) query.set('view', 'hours')
  if (hoursFilter.value !== 'all') query.set('hours_status', hoursFilter.value)
  if (currentPage.value > 1) query.set('hours_page', String(currentPage.value))
  if (focusEmploymentId.value !== null) query.set('employment', String(focusEmploymentId.value))
  if (appliedSearch.value) query.set('q', appliedSearch.value)
  return `/payroll/quick-inputs?${query}`
})
const priorPeriod = computed(() => addMonthsIso(`${period.value}-01`, -1).slice(0, 7))
const priorMonth = ref<{ state: 'idle' | 'loading' | 'ready' | 'failed'; row: PayrollQuickInputRow | null }>({ state: 'idle', row: null })
let priorRequest = 0
watch([period, workedEmploymentId], () => {
  priorRequest++
  workedRefreshFailed.value = null
  priorMonth.value = { state: 'idle', row: null }
})
async function loadPriorMonth(event: Event): Promise<void> {
  const employmentId = workedEmploymentId.value
  if (!(event.currentTarget as HTMLDetailsElement).open || employmentId === null
    || priorMonth.value.state === 'loading' || priorMonth.value.state === 'ready') return
  const request = ++priorRequest
  priorMonth.value = { state: 'loading', row: null }
  try {
    const result = await payrollApi.quickInputs(priorPeriod.value, { limit: 1, offset: 0 }, employmentId)
    if (request === priorRequest) {
      priorMonth.value = { state: 'ready', row: result.items.find(row => row.employment_id === employmentId) ?? null }
    }
  } catch {
    if (request === priorRequest) priorMonth.value = { state: 'failed', row: null }
  }
}

const hoursPosition = computed(() => offset.value + rows.value.findIndex(row => row.employment_id === workedEmploymentId.value))
const hoursSubtitle = computed(() => {
  const rate = activeWorkedRow.value?.worked_time?.hourly_rate_minor
  const month = formatPeriod(period.value)
  return rate == null ? month : `${month} · ${t('payroll.quick_inputs.hours_view.rate', { amount: formatMoney(rate) })}`
})
let hoursTrigger: HTMLElement | null = null

function leaveHours(restoreFocus = false): boolean {
  if (absenceEntry.value || recurringEntry.value) return false
  if (workedPanel.value?.busy) return false
  if (workedPanel.value?.dirty && !window.confirm(t('payroll.quick_inputs.hours_view.discard'))) return false
  clearHoursSelection(restoreFocus)
  return true
}

function clearHoursSelection(restoreFocus = false): void {
  workedEmploymentId.value = null
  if (restoreFocus) {
    const trigger = hoursTrigger
    void nextTick(() => trigger?.focus({ preventScroll: true }))
  }
  hoursTrigger = null
}

function hasQuickInputDraft(): boolean {
  return Boolean(pending.value.size || workedPanel.value?.dirty || absenceEditor.value?.dirty || recurringEditor.value?.dirty)
}
const quickRelatedLinkAttrs = computed(() => hasQuickInputDraft()
  ? { target: '_blank', rel: 'noopener', title: t('payroll.worked_hours.related_new_tab') }
  : {})

function canLeaveQuickInputs(): boolean {
  if (saving.value || workedPanel.value?.busy || absenceEditor.value?.busy || recurringEditor.value?.busy) return false
  return !hasQuickInputDraft() || window.confirm(t('payroll.quick_inputs.discard_changes'))
}

function leaveQuickInputsPeriod(): boolean {
  if (absenceEntry.value || recurringEntry.value || !canLeaveQuickInputs()) return false
  clearHoursSelection()
  pending.value.clear()
  fieldErrors.value = {}
  return true
}

function onQuickInputsBeforeUnload(event: BeforeUnloadEvent): void {
  if (!hasQuickInputDraft()) return
  event.preventDefault()
  event.returnValue = ''
}

onBeforeRouteLeave(canLeaveQuickInputs)
onMounted(() => window.addEventListener('beforeunload', onQuickInputsBeforeUnload))
onBeforeUnmount(() => window.removeEventListener('beforeunload', onQuickInputsBeforeUnload))

async function openWorkedHours(row: PayrollQuickInputRow, fromTable = false): Promise<void> {
  if (workedEmploymentId.value === row.employment_id) return
  if (!leaveHours()) return
  hoursTrigger = fromTable && document.activeElement instanceof HTMLElement ? document.activeElement : null
  workedEmploymentId.value = row.employment_id
  if (fromTable) {
    await nextTick()
    const panel = workedPanel.value?.$el as HTMLElement | undefined
    const first = panel?.querySelector<HTMLElement>('[data-test="worked-hours-duration-0"]') ?? panel
    first?.focus({ preventScroll: true })
  }
}

function setHoursView(simple: boolean): void {
  if (simple === simpleView.value || !leaveHours()) return
  simpleView.value = simple
  reload()
}

function setHoursFilter(filter: PayrollQuickHoursFilter): void {
  if (filter === hoursFilter.value || !leaveHours()) return
  hoursFilter.value = filter
  const query = { ...route.query }
  if (filter === 'all') delete query.hours_status
  else query.hours_status = filter
  void router.replace({ query })
  reload()
}

function pickHoursFilter(event: Event): void {
  const select = event.target as HTMLSelectElement
  setHoursFilter(select.value as PayrollQuickHoursFilter)
  select.value = effectiveHoursFilter.value
}

function pickHoursPerson(event: Event): void {
  const select = event.target as HTMLSelectElement
  const row = rows.value.find(item => item.employment_id === Number(select.value))
  if (row) void openWorkedHours(row)
  select.value = String(workedEmploymentId.value ?? '')
}

async function selectHoursAt(position: number): Promise<void> {
  if (position < 0 || position >= total.value) return
  const pageOffset = Math.floor(position / pageSize) * pageSize
  if (pageOffset !== offset.value) {
    offset.value = pageOffset
    await load(false, position - pageOffset)
    return
  }
  const row = rows.value[position - pageOffset]
  if (row?.worked_time || row?.imported_hours_conversion) workedEmploymentId.value = row.employment_id
}

async function moveHours(direction: -1 | 1): Promise<void> {
  const position = hoursPosition.value
  if (leaveHours()) await selectHoursAt(position + direction)
}

async function refreshHours(advance = false): Promise<void> {
  const oldPosition = hoursPosition.value
  const employmentId = workedEmploymentId.value
  if (!await load(true)) return
  const stillVisible = activeWorkedRow.value !== null
  if (!advance && !stillVisible && employmentId !== null && effectiveHoursFilter.value !== 'all') {
    hoursFilter.value = 'hourly'
    resumeHours = employmentId
    void router.replace({ query: { ...route.query, hours_status: 'hourly' } })
    await load(true)
    return
  }
  if (advance || !stillVisible) {
    const position = stillVisible ? hoursPosition.value + 1 : oldPosition
    if (simpleView.value && total.value > 0) await selectHoursAt(Math.min(position, total.value - 1))
    else if (!stillVisible) leaveHours(true)
  }
}
/*
 * Konflikt s jiným vstupem NEBLOKUJE uložení celé stránky.
 *
 * Jeden zaměstnanec s duplicitně zadaným základem dřív zamkl tlačítko a s ním
 * i dalších 24 vyplněných řádků. Server dnes ukládá po polích a vrací, co
 * neuložil a proč — vadné pole se obarví, zbytek se uloží.
 */
const conflictRowCount = computed(() => rows.value.filter(row =>
  row.base_conflict || row.overtime_conflict || row.bonus_conflict).length)

function fieldErrorKey(employmentId: number, field: string): string {
  return `${employmentId}:${field}`
}

function serverError(row: UiRow, field: string): string | null {
  return fieldErrors.value[fieldErrorKey(row.employment_id, field)] ?? null
}

/** Zapamatuje si rozepsaný řádek, ať přežije přelistování na jinou stránku. */
function markDirty(row: UiRow): void {
  pending.value.set(row.employment_id, row)
  clearSaveError()
  for (const field of [
    'row',
    'base',
    'overtime',
    'bonus',
    ...SURCHARGE_KINDS.map(kind => `surcharge_${kind}`),
  ]) {
    delete fieldErrors.value[fieldErrorKey(row.employment_id, field)]
  }
  for (const code of Object.keys(row.componentAmounts)) {
    delete fieldErrors.value[fieldErrorKey(row.employment_id, `component:${code}`)]
  }
}

/** Rozepsané řádky mimo právě zobrazenou stránku. */
const pendingElsewhere = computed(() => {
  const onPage = new Set(rows.value.map(row => row.employment_id))
  return pendingInHoursFilter.value.filter(row => !onPage.has(row.employment_id))
})

const pendingInHoursFilter = computed(() => {
  const filter = effectiveHoursFilter.value
  const entries = Array.from(pending.value.values())
  if (filter === 'all') return entries
  if (filter === 'imported') return entries.filter(row => row.imported_hours_conversion)
  return entries.filter(row => filter === 'hourly' ? row.hours_status != null : row.hours_status === filter)
})

function emptyByKind(): Record<PayrollQuickSurchargeKind, string> {
  return { night: '', weekend: '', holiday: '', difficult_environment: '' }
}

function toUi(row: PayrollQuickInputRow): UiRow {
  const surchargeHours = emptyByKind()
  const surchargeFactors = emptyByKind()
  for (const kind of SURCHARGE_KINDS) {
    const state = row.surcharges?.[kind]
    surchargeHours[kind] = state?.hours_milli == null ? '' : String(state.hours_milli / 1000)
    surchargeFactors[kind] = state?.factors == null ? '' : String(state.factors)
  }
  return {
    ...row,
    overtime_mode: row.overtime_hours_relation_supported ? row.overtime_mode : 'amount',
    baseAmount: row.base_requires_entry ? '' : payrollMinorToInput(row.base_amount_minor),
    overtimeHours: row.overtime_hours_milli === null
      ? ''
      : String(row.overtime_hours_milli / 1000),
    overtimeAmount: payrollMinorToInput(row.overtime_amount_minor),
    bonusAmount: payrollMinorToInput(row.bonus_amount_minor),
    surchargeHours,
    surchargeFactors,
    componentAmounts: Object.fromEntries(Object.entries(row.components ?? {})
      .map(([code, cell]) => [code, payrollMinorToInput(cell.amount_minor)])),
    componentDirty: {},
    componentRevert: {},
  }
}

function surchargeState(row: UiRow, kind: PayrollQuickSurchargeKind): PayrollQuickSurchargeState | null {
  return row.surcharges?.[kind] ?? null
}

/** Editovatelné je pole jen tehdy, když to dovolí SERVER. Neodvozujeme to tu. */
/** Mzda vztahu za měsíc je uzavřená: řádek je jen ke čtení a neposílá se. */
function rowClosed(row: PayrollQuickInputRow): boolean {
  return row.closed_run != null
}

function surchargeEditable(row: UiRow, kind: PayrollQuickSurchargeKind): boolean {
  if (rowClosed(row)) return false
  const state = surchargeState(row, kind)
  if (row.hourly_remuneration_in_period && state?.row_version == null) return false
  if (state === null || !state.entry_available) return false
  return state.status === null || state.status === 'draft'
    || (state.status === 'approved' && canApprove.value)
}

function surchargeHoursError(row: UiRow, kind: PayrollQuickSurchargeKind): ValidationCode | null {
  if (!surchargeEditable(row, kind)) return null
  const value = row.surchargeHours[kind].trim()
  // Prázdné pole je legitimní stav („tenhle příplatek neřeším"), ne chyba.
  if (value === '') return null
  if (value.startsWith('-')) return 'hours_non_negative'
  const parsed = parsePayrollHoursToMilli(value)
  if (parsed === null) return 'hours_format'
  if (parsed > MAX_SURCHARGE_HOURS_MILLI) return 'surcharge_hours_limit'
  return null
}

function surchargeFactorsError(row: UiRow, kind: PayrollQuickSurchargeKind): ValidationCode | null {
  const state = surchargeState(row, kind)
  if (state === null || !state.requires_factors || !surchargeEditable(row, kind)) return null
  const hours = row.surchargeHours[kind].trim()
  if (hours === '' || hours === '0') return null
  const value = row.surchargeFactors[kind].trim()
  // § 117 přiznává příplatek ZA KAŽDÝ ztěžující vliv, takže bez jejich počtu
  // není co počítat. Odhadnout jedničku by byl tichý nedoplatek.
  if (value === '') return 'factors_required'
  const parsed = Number(value)
  if (!Number.isInteger(parsed) || parsed < 1 || parsed > 255) return 'factors_range'
  return null
}

/**
 * Dopočtená částka vedle pole — účetní musí vidět, co z hodin vyjde, ještě než
 * uloží. Počítá se TÝMŽ zlomkem jako server (jeden podíl, žádné mezikroky):
 * `základ × sazba × milihodiny × vlivy / (10 000 × 1 000)`.
 */
function surchargePreview(row: UiRow, kind: PayrollQuickSurchargeKind): number {
  const state = surchargeState(row, kind)
  if (state === null) return 0
  const hours = parsePayrollHoursToMilli(row.surchargeHours[kind].trim())
  if (hours === null || hours <= 0 || hours > MAX_SURCHARGE_HOURS_MILLI) {
    return state.hours_milli === null ? 0 : state.amount_minor
  }
  // Beze změny hodin i vlivů ukazujeme ULOŽENOU částku, ne přepočet: server ji
  // taky nepřepočítává, aby se už zadaná mzda neměnila podle toho, co se
  // mezitím stalo s průměrným výdělkem.
  const factors = state.requires_factors
    ? Number(row.surchargeFactors[kind].trim() || state.default_factors || 0)
    : 1
  if (state.hours_milli === hours
    && (!state.requires_factors || state.factors === factors)) {
    return state.amount_minor
  }
  if (!state.basis_hourly_minor || !state.rate_basis_points || factors < 1) return 0
  return Math.round(
    (state.basis_hourly_minor * state.rate_basis_points * hours * factors) / 10_000_000,
  )
}

function surchargeTotal(row: UiRow): number {
  return SURCHARGE_KINDS.reduce(
    (sum, kind) => sum + surchargePreview(row, kind)
      + (surchargeState(row, kind)?.managed_amount_minor ?? 0),
    0,
  )
}

/*
 * ── Sloupce mzdových složek ─────────────────────────────────────────────────
 *
 * Co s buňkou jde udělat (`mode`, `entry_available`), rozhoduje server. Prohlížeč
 * přidává jen to, co server předem neví: jestli přihlášený smí měnit schválený
 * vstup. Buňka z importu se upravuje RUČNÍM PŘEPISEM — importní hodnota zůstává
 * jako doklad a lze se k ní vrátit.
 */
function componentCell(row: UiRow, code: string): PayrollQuickComponentCell | null {
  return row.components?.[code] ?? null
}

function componentEditable(row: UiRow, column: PayrollQuickComponentColumn): boolean {
  if (!canWrite.value || rowClosed(row)) return false
  const cell = componentCell(row, column.code)
  if (cell === null) return column.editable_in_quick
  if (!cell.entry_available) return false
  return payrollInputEditable(cell.status, canApprove.value)
}

function componentServerAmount(row: UiRow, code: string): number {
  return componentCell(row, code)?.amount_minor ?? 0
}

type ComponentValidationCode = ValidationCode | 'component_amount_required'

function componentError(row: UiRow, column: PayrollQuickComponentColumn): ComponentValidationCode | null {
  const code = column.code
  if (!row.componentDirty[code] || !componentEditable(row, column)) return null
  const value = (row.componentAmounts[code] ?? '').trim()
  if (value === '') {
    // Importovanou hodnotu prázdné pole nesmaže — nula je výslovná a návrat
    // k importu má vlastní tlačítko.
    const mode = componentCell(row, code)?.mode
    return mode === 'import' || mode === 'override' ? 'component_amount_required' : null
  }
  const parsed = parsedAmount(value)
  if (parsed === null) return 'amount_format'
  if (parsed < 0) return 'amount_non_negative'
  if (parsed > MAX_AMOUNT_MINOR) return 'amount_limit'
  return null
}

function componentErrorMessage(code: ComponentValidationCode | null): string {
  if (code === 'component_amount_required') {
    return t('payroll.quick_inputs.component_validation.amount_required')
  }
  return validationMessage(code)
}

function componentTouchedCodes(row: UiRow): string[] {
  return [...new Set([
    ...Object.keys(row.componentDirty).filter(code => row.componentDirty[code]),
    ...Object.keys(row.componentRevert).filter(code => row.componentRevert[code]),
  ])]
}

/** Částka, se kterou buňka po uložení počítá (rozepsaná, vrácená, nebo uložená). */
function componentPreview(row: UiRow, code: string): number {
  const cell = componentCell(row, code)
  if (row.componentRevert[code] && cell?.override_of) return cell.override_of.amount_minor
  if (!row.componentDirty[code]) return componentServerAmount(row, code)
  return validAmount(row.componentAmounts[code] ?? '')
}

const componentColumnByCode = computed(() =>
  new Map(componentColumns.value.map(column => [column.code, column])))

/**
 * O kolik rozepsané buňky řádku posouvají hrubý náhled. Hodnota složky už je
 * v uloženém náhledu (v poli nebo v „dalších vstupech"), takže se přičítá jen
 * rozdíl proti uložené částce — a jen u složky, kterou hrubý náhled sčítá.
 */
function componentGrossDelta(row: UiRow): number {
  let delta = 0
  for (const code of componentTouchedCodes(row)) {
    if (componentColumnByCode.value.get(code)?.counts_in_gross === false) continue
    delta += componentPreview(row, code) - componentServerAmount(row, code)
  }
  return delta
}

function onComponentInput(row: UiRow, code: string): void {
  row.componentDirty[code] = true
  row.componentRevert[code] = false
  markDirty(row)
}

/** Návrat k importu se provede při uložení, stejně jako každá jiná změna v tabulce. */
function requestRevert(row: UiRow, code: string): void {
  const cell = componentCell(row, code)
  if (!cell?.override_of) return
  row.componentRevert[code] = true
  row.componentDirty[code] = false
  row.componentAmounts[code] = payrollMinorToInput(cell.override_of.amount_minor)
  markDirty(row)
}

function cancelRevert(row: UiRow, code: string): void {
  row.componentRevert[code] = false
  row.componentAmounts[code] = payrollMinorToInput(componentServerAmount(row, code))
  markDirty(row)
}

/** Popisek ikony zdroje: odkud hodnota je a proč s ní jde, nebo nejde, hýbat. */
function componentSourceTitle(row: UiRow, column: PayrollQuickComponentColumn): string {
  const cell = componentCell(row, column.code)
  if (cell === null) {
    return column.editable_in_quick ? '' : t('payroll.quick_inputs.component_cell.not_enterable')
  }
  if (cell.mode === 'override' && cell.override_of) {
    return t('payroll.quick_inputs.component_cell.override_title', {
      import: formatMoney(cell.override_of.amount_minor),
      value: formatMoney(cell.amount_minor),
    })
  }
  if (cell.status === 'locked') return t('payroll.quick_inputs.component_cell.locked')
  if (cell.mode === 'managed') return t('payroll.quick_inputs.component_cell.managed')
  if (cell.status === 'approved' && !canApprove.value) {
    return t('payroll.quick_inputs.component_cell.approved')
  }
  if (cell.mode === 'import') return t('payroll.quick_inputs.component_cell.import_hint')
  return t(`payroll.quick_inputs.component_cell.source.${cell.source}`)
}

/** Import ⇩, ruční přepis ✎, jiný vstup 🔗; vlastní zadání ikonu nepotřebuje. */
function componentSourceIcon(row: UiRow, code: string): string | null {
  const mode = componentCell(row, code)?.mode
  if (mode === 'override') return ICONS.edit
  if (mode === 'import') return ICONS.download
  if (mode === 'managed') return ICONS.link
  return null
}

function componentDisplay(row: UiRow, code: string): string {
  const cell = componentCell(row, code)
  return cell === null ? '—' : formatMoney(cell.amount_minor)
}

function componentRevertable(row: UiRow, column: PayrollQuickComponentColumn): boolean {
  return componentCell(row, column.code)?.mode === 'override'
    && componentEditable(row, column)
    && !row.componentRevert[column.code]
}

/*
 * Příplatky § 115–118 jsou ve výchozím stavu zapnuté (tak to bylo vždy), sloupce
 * složek vypnuté. Volba je per uživatel v preferencích tabulky pod klíči
 * `surcharge:<druh>` a `component:<KÓD>`.
 */
function surchargeColumnKey(kind: PayrollQuickSurchargeKind): string {
  return `surcharge:${kind}`
}

function componentColumnKey(code: string): string {
  return `component:${code}`
}

const selectedSurchargeKinds = computed(() =>
  SURCHARGE_KINDS.filter(kind => tbl.isDynamicShown(surchargeColumnKey(kind), true)))
const selectedComponentColumns = computed(() => componentColumns.value
  .filter(column => tbl.isDynamicShown(componentColumnKey(column.code), false)))
const visibleSurchargeKinds = computed(() => surchargesVisible.value ? selectedSurchargeKinds.value : [])
const visibleComponentColumns = computed(() => surchargesVisible.value ? selectedComponentColumns.value : [])
const selectedColumnKeys = computed(() => [
  ...selectedSurchargeKinds.value.map(surchargeColumnKey),
  ...selectedComponentColumns.value.map(column => componentColumnKey(column.code)),
])

const columnGroups = computed<PayrollQuickColumnGroup[]>(() => {
  const groups: PayrollQuickColumnGroup[] = [{
    key: 'surcharges',
    label: t('payroll.quick_inputs.columns_menu.group_surcharges'),
    options: SURCHARGE_KINDS.map(kind => ({
      key: surchargeColumnKey(kind),
      label: `${t(`payroll.quick_inputs.surcharges.kinds.${kind}`)} ${t(`payroll.quick_inputs.surcharges.sections.${kind}`)}`,
      rowsWithValue: 0,
      summaryOnly: false,
    })),
  }]
  const byKind = new Map<string, PayrollQuickColumnGroup>()
  for (const column of componentColumns.value) {
    let group = byKind.get(column.kind)
    if (!group) {
      group = {
        key: column.kind,
        label: t(`payroll.quick_inputs.component_kinds.${column.kind}`),
        options: [],
      }
      byKind.set(column.kind, group)
      groups.push(group)
    }
    group.options.push({
      key: componentColumnKey(column.code),
      label: column.name,
      code: column.code,
      rowsWithValue: column.rows_with_value,
      summaryOnly: !column.editable_in_quick,
    })
  }
  return groups
})

function onColumnChange(key: string, checked: boolean): void {
  tbl.setDynamicShown({ [key]: checked })
  if (checked && !surchargesVisible.value) setSurchargesVisible(true)
}

/**
 * „Kompaktní" = výchozí stav (jen zákonné příplatky), „Kompletní přehled" =
 * příplatky a každá složka, která má v období hodnotu.
 */
function applyColumnPreset(name: 'compact' | 'full'): void {
  const changes: Record<string, boolean> = {}
  for (const kind of SURCHARGE_KINDS) changes[surchargeColumnKey(kind)] = true
  for (const column of componentColumns.value) {
    changes[componentColumnKey(column.code)] = name === 'full' && column.rows_with_value > 0
  }
  tbl.setDynamicShown(changes)
  if (!surchargesVisible.value) setSurchargesVisible(true)
}

/*
 * Součtový řádek je za CELÉ období (server), posunutý o rozepsané změny ze
 * všech stránek. Kontrolní součet, který by se měnil s listováním, nic
 * nekontroluje.
 */
const totalsView = computed(() => {
  const totals = periodTotals.value
  if (totals === null) return null
  const pendingRows = pendingInHoursFilter.value
  const sumPending = (delta: (row: UiRow) => number): number =>
    pendingRows.reduce((sum, row) => sum + delta(row), 0)
  const surcharges = {} as Record<PayrollQuickSurchargeKind, number>
  for (const kind of SURCHARGE_KINDS) {
    surcharges[kind] = (totals.surcharges[kind] ?? 0)
      + sumPending(row => surchargePreview(row, kind) - (surchargeState(row, kind)?.amount_minor ?? 0))
  }
  const components: Record<string, number> = {}
  for (const column of componentColumns.value) {
    components[column.code] = (totals.components[column.code]?.amount_minor ?? 0)
      + sumPending(row => componentPreview(row, column.code) - componentServerAmount(row, column.code))
  }
  return {
    rows: totals.rows,
    base: totals.base_amount_minor
      + sumPending(row => validAmount(row.baseAmount) - row.base_amount_minor),
    overtime: totals.overtime_amount_minor
      + sumPending(row => overtimePreview(row) - row.overtime_amount_minor),
    bonus: totals.bonus_amount_minor
      + sumPending(row => validAmount(row.bonusAmount) - row.bonus_amount_minor),
    surcharges,
    components,
    gross: totals.gross_preview_minor
      + sumPending(row => grossPreview(row) - row.gross_preview_minor),
  }
})

/**
 * Proč druh příplatku u řádku nejde zadat — klíč do
 * `payroll.quick_inputs.surcharges.unavailable.*`, nebo `null`, když jde.
 *
 * Chybějící stav se čte jako `basis_missing`: server ho posílá u každého řádku,
 * takže jeho nepřítomnost znamená „podklad nemáme", ne „všechno je v pořádku".
 */
function surchargeUnavailableKey(row: UiRow, kind: PayrollQuickSurchargeKind): string | null {
  if (row.hourly_remuneration_in_period) return 'hourly_attendance'
  const state = surchargeState(row, kind)
  if (state?.entry_available && !state.clear_only) return null
  return state?.clear_only ? 'clear_only' : (state?.unavailable_reason ?? 'basis_missing')
}

function surchargeUnavailableText(row: UiRow, kind: PayrollQuickSurchargeKind): string {
  const key = surchargeUnavailableKey(row, kind)
  return key === null ? '' : t(`payroll.quick_inputs.surcharges.unavailable.${key}`)
}

/**
 * Nedostupné pole říká „Nedostupné" placeholderem, ne značkou pod sebou —
 * řádek pak zůstane na výšku jednoho pole. Důvod nese `title` a `sr-only`.
 */
function surchargePlaceholder(row: UiRow, kind: PayrollQuickSurchargeKind): string | undefined {
  return surchargeUnavailableKey(row, kind) === null
    ? undefined
    : t('payroll.quick_inputs.surcharges.unavailable_placeholder')
}

/**
 * Kam vede náprava konkrétního důvodu: průměr se zadává v nepřítomnostech,
 * zásady příplatků na kartě vztahu, docházka v docházce. Bez cíle (druh, který
 * se tu nezadává) zůstane jen jméno.
 */
function surchargeFixTarget(row: UiRow, key: string): string | null {
  if (key === 'basis_missing' || key === 'clear_only') {
    const [year, month] = period.value.split('-').map(Number)
    return averageEarningsTarget(row.employment_id, year, Math.ceil(month! / 3))
  }
  if (['holiday_arrangement_missing', 'holiday_compensatory_time_off', 'wage_includes_surcharge'].includes(key)) {
    return `/payroll/people?person=${row.employee_id}&employment=${row.employment_id}&period=${period.value}`
  }
  if (key === 'claimed_by_attendance') return `/payroll/time?period=${period.value}&employment=${row.employment_id}`
  if (key === 'managed_elsewhere') return `/payroll/components?tab=inputs&period=${period.value}&employment=${row.employment_id}`
  return null
}

const surchargeNotes = computed(() => {
  const groups = new Map<string, { kinds: Set<PayrollQuickSurchargeKind>; people: Map<number, { row: UiRow; kinds: PayrollQuickSurchargeKind[] }> }>()
  const affected = new Set<number>()
  for (const row of rows.value) {
    if (rowClosed(row) || row.hourly_remuneration_in_period) continue
    for (const kind of visibleSurchargeKinds.value) {
      const key = surchargeUnavailableKey(row, kind)
      if (key === null) continue
      let group = groups.get(key)
      if (!group) {
        group = { kinds: new Set(), people: new Map() }
        groups.set(key, group)
      }
      group.kinds.add(kind)
      const person = group.people.get(row.employment_id) ?? { row, kinds: [] }
      person.kinds.push(kind)
      group.people.set(row.employment_id, person)
      affected.add(row.employment_id)
    }
  }
  return {
    count: affected.size,
    groups: [...groups].map(([key, group]) => ({
      key,
      kinds: [...group.kinds].map(surchargeKindLabel).join(', '),
      text: t(`payroll.quick_inputs.surcharges.unavailable.${key}`),
      action: t(`payroll.quick_inputs.surcharge_fix.${key}`),
      people: [...group.people.values()].map(({ row, kinds }) => ({
        id: row.employment_id,
        name: row.full_name,
        number: personMeta(row),
        kinds: kinds.length < group.kinds.size ? kinds.map(surchargeKindLabel).join(', ') : null,
        to: surchargeFixTarget(row, key),
      })),
    })),
  }
})

function surchargeKindLabel(kind: PayrollQuickSurchargeKind): string {
  return t(`payroll.quick_inputs.surcharges.kinds.${kind}`)
}

function formatMoney(value: number): string {
  return formatMoneyMinor(value)
}

/** Přesčas v hodinách leží na příplatkové složce, celková částka na sběrné. */
function overtimeInput(row: UiRow): PayrollQuickInputRef | null {
  return row.inputs.overtime_premium ?? row.inputs.overtime ?? null
}

/** Pravidlo žije v `payrollComponentsUi.ts` — sdílí ho i karty zaměstnanců. */
function editable(input: PayrollQuickInputRef | null): boolean {
  return payrollInputEditable(input?.status ?? null, canApprove.value)
}

/**
 * Rozpad přesčasu na dosaženou mzdu a příplatek (§ 114 odst. 1 ZP).
 *
 * Ve formuláři je pole jedno, ale mzdový list musí doložit, KTERÝ zákonný
 * nárok byl uspokojen (§ 142 odst. 5 ZP) — dosažená mzda za odpracovanou
 * hodinu a příplatek nejméně 25 % průměrného výdělku jsou dva různé nároky.
 * Při náhradním volnu je příplatek nula a dosažená mzda se platí; i to je
 * informace, kterou musí být z pásky vidět, takže se rozpad ukáže i tehdy.
 *
 * Nulová dvojice se neukazuje: řádek bez přesčasu nemá co dokládat.
 */
function overtimeSplit(row: UiRow): { wage: number; premium: number } | null {
  const hours = row.overtime_mode === 'hours' ? parsedHoursMilli(row) : null
  if (hours !== null && (hours !== row.overtime_hours_milli || pending.value.has(row.employment_id))) {
    return hours > MAX_OVERTIME_HOURS_MILLI ? null : overtimeEstimate(row, hours)
  }
  const wage = row.overtime_wage_minor
  const premium = row.overtime_premium_minor
  if (typeof wage !== 'number' || typeof premium !== 'number') return null
  if (wage === 0 && premium === 0) return null

  return { wage, premium }
}

function relationLabel(row: UiRow): string {
  return t(`payroll.people.relations.${row.relation_type}`)
}

function incomeLabel(row: UiRow): string {
  if (row.relation_type === 'statutory_body') {
    return t('payroll.quick_inputs.income_labels.statutory_body')
  }
  if (row.relation_type === 'partner_dependent') {
    return t('payroll.quick_inputs.income_labels.partner_dependent')
  }
  if (row.relation_type === 'dpp' || row.relation_type === 'dpc') {
    return t('payroll.quick_inputs.income_labels.agreement')
  }
  return t('payroll.quick_inputs.income_labels.employment')
}

/**
 * Doklad ke krácení měsíční mzdy za absence. Vidět musí být fond i nahrazené
 * hodiny — bez nich je v poli jen nižší číslo, ke kterému účetní nedohledá,
 * proč je nižší.
 */
function prorationHint(row: UiRow): string | null {
  const proration = row.base_proration
  if (!proration || proration.replaced_minutes <= 0) return null
  return t('payroll.quick_inputs.base_proration', {
    replaced: minutesToHours(proration.replaced_minutes),
    fund: minutesToHours(proration.fund_minutes),
  })
}

/**
 * Uložená základní mzda, která vznikla dřív než nepřítomnost: náhrada už se
 * počítá, ale základ zůstal celý, takže by se tytéž hodiny zaplatily dvakrát.
 */
function unreducedBase(row: UiRow): number | null {
  const reduced = row.base_proration?.amount_minor
  if (typeof reduced !== 'number' || row.inputs.base === null || rowClosed(row)) return null
  const amount = parsedAmount(row.baseAmount)
  const agreed = row.agreed_monthly_gross_minor
  if (amount === null || !agreed || amount > agreed) return null
  return amount - reduced > 100 ? reduced : null
}

function applyReducedBase(row: UiRow, amountMinor: number): void {
  row.baseAmount = payrollMinorToInput(amountMinor)
  markDirty(row)
}

function minutesToHours(minutes: number): string {
  return (minutes / 60).toLocaleString(locale.value, { maximumFractionDigits: 2 })
}

function additionalIncomeLabel(row: UiRow): string {
  return row.overtime_hours_relation_supported
    ? t('payroll.quick_inputs.overtime')
    : t('payroll.quick_inputs.additional_reward')
}

function employmentStatusLabel(row: UiRow): string {
  if (row.suspended_in_month) {
    return t('payroll.quick_inputs.suspended_in_month')
  }
  return t(`payroll.people.employment_status.${row.effective_status}`)
}

function fieldState(
  row: UiRow,
  kind: 'base' | 'overtime' | 'bonus',
): 'draft' | 'approved' | 'locked' | 'managed' | null {
  const managed = kind === 'base'
    ? row.base_managed_elsewhere
    : kind === 'overtime'
      ? row.overtime_managed_elsewhere
      : row.bonus_managed_elsewhere
  if (managed) return 'managed'
  const input = kind === 'overtime' ? overtimeInput(row) : row.inputs[kind]
  if (input?.status === 'draft' || input?.status === 'approved' || input?.status === 'locked') {
    return input.status
  }
  return null
}

function fieldStateMessage(row: UiRow, kind: 'base' | 'overtime' | 'bonus'): string {
  const state = fieldState(row, kind)
  if (state === null) return ''
  return t(`payroll.quick_inputs.field_state.${state === 'approved' && canWrite.value && canApprove.value && !rowClosed(row) ? 'approved_editable' : state}`)
}

function fieldStateShort(row: UiRow, kind: 'base' | 'overtime' | 'bonus'): string {
  const state = fieldState(row, kind)
  return state === null ? '' : t(`payroll.quick_inputs.field_state_short.${state}`)
}

function fieldManaged(row: UiRow, kind: 'base' | 'overtime' | 'bonus'): boolean {
  return fieldState(row, kind) === 'managed'
}

/** Předpis spravovaného pole bydlí v Mzdových složkách u téhož vztahu. */
function componentsLink(row: UiRow): { name: string; query: Record<string, string> } {
  return { name: 'payroll-components', query: { period: period.value, employment: String(row.employment_id) } }
}

/** Hodnota spravovaného pole jen ke čtení — tentýž tvar, jaký by stál v poli. */
function managedDisplay(row: UiRow, kind: 'base' | 'overtime' | 'bonus'): string {
  const value = kind === 'base'
    ? row.baseAmount
    : kind === 'bonus'
      ? row.bonusAmount
      : row.overtime_mode === 'hours' && row.overtimeHours !== ''
        ? `${row.overtimeHours} h`
        : row.overtimeAmount
  return value === '' ? '—' : value
}

/*
 * „Spravuje jiný vstup" je vlastnost POLE, ne člověka.
 *
 * Blokátor `*_managed_elsewhere` stál v buňce Osoba a tatáž věta ještě jednou
 * pod polem; po importu docházky to měl skoro každý řádek. U pole zůstává
 * ikona se zdrojem a nad tabulkou jeden souhrn, v buňce Osoba jen to, co se
 * konkrétního pole netýká (částečný měsíc, ruční kontrola jiné složky…).
 */
const MANAGED_BLOCKER_SUFFIX = '_managed_elsewhere'

/** Text blokace podle kódu v jazyce aplikace; serverová zpráva je jen záloha. */
function blockerMessage(row: UiRow, code: string): string {
  return payrollQuickInputBlockerMessage(
    t, te, code,
    row.hourly_wage_preview?.blockers.find(blocker => blocker.code === code)?.message,
  )
}

/*
 * Blokace řádku bez spravovaných polí a bez těch, které už říká náhled
 * hodinové mzdy v podkladech hodin. Stejná věta pod různými kódy se ukáže
 * jen jednou — dřív stála „Doložte příplatkové vrstvy" u člověka čtyřikrát.
 */
function personBlockers(row: UiRow): string[] {
  const shownInPreview = new Set((row.hourly_wage_preview?.blockers ?? []).map(blocker => blockerMessage(row, blocker.code)))
  return uniqueBy(
    row.blockers.filter(blocker => !blocker.endsWith(MANAGED_BLOCKER_SUFFIX) && !(row.hourly_wage_preview && shownInPreview.has(blockerMessage(row, blocker)))),
    blocker => blockerMessage(row, blocker),
  )
}

function hasHourlyRow(row: UiRow): boolean {
  return Boolean((row.worked_time && hasHourlyEvidence(row)) || row.hourly_wage_preview)
}

function rowManagedElsewhere(row: UiRow): boolean {
  return row.base_managed_elsewhere || row.overtime_managed_elsewhere
    || row.bonus_managed_elsewhere
    || row.blockers.some(blocker => blocker.endsWith(MANAGED_BLOCKER_SUFFIX))
}

const managedRowCount = computed(() => rows.value.filter(rowManagedElsewhere).length)

const managedInputsLink = computed(() => ({
  name: 'payroll-components',
  query: { tab: 'inputs', period: loadedPeriod.value ?? period.value, status: 'draft' },
}))

/** Chybějící rodné číslo se hlásí jednou nad tabulkou, ne v každém řádku. */
const IDENTIFIER_SUMMARY_LIMIT = 8
const missingIdentifierRows = computed(() => rows.value.filter(row => row.birth_number_masked === null))

/** Vztahy, u kterých by šel přesčas v hodinách, kdyby byl schválený průměr. */
const hoursUnavailableCount = computed(() => rows.value.filter(row =>
  row.overtime_hours_relation_supported && !row.overtime_hours_available
  && !row.overtime_managed_elsewhere).length)

const hasRowNotes = computed(() => surchargeNotes.value.count > 0 || managedRowCount.value > 0
  || missingIdentifierRows.value.length > 0 || (hoursUnavailableCount.value > 0 && !wholeListClosed.value))

/** Běžný pracovní poměr je výchozí stav; štítek nese jen vztah, který se liší. */
function showRelationBadge(row: UiRow): boolean {
  return row.relation_type !== 'employment'
}

/** Popisek u pole jen tam, kde se liší od hlavičky sloupce (jiný druh příjmu). */
function incomeLabelDiffers(row: UiRow): boolean {
  return row.relation_type !== 'employment' && row.relation_type !== 'small_scale_employment'
}

function personMeta(row: UiRow): string {
  return [personalNumberLabel(t, row.employment_code), row.birth_number_masked]
    .filter((part): part is string => typeof part === 'string' && part !== '')
    .join(' · ')
}

function parsedAmount(value: string): number | null {
  return parsePayrollAmountToMinor(value)
}

function parsedHoursMilli(row: UiRow): number | null {
  return parsePayrollHoursToMilli(row.overtimeHours)
}

function amountError(value: string): ValidationCode | null {
  if (value.trim() === '') return 'amount_required'
  const parsed = parsedAmount(value)
  if (parsed === null) return 'amount_format'
  if (parsed < 0) return 'amount_non_negative'
  if (parsed > MAX_AMOUNT_MINOR) return 'amount_limit'
  return null
}

function hoursError(value: string): ValidationCode | null {
  const normalized = value.trim()
  if (normalized === '') return 'hours_required'
  if (normalized.startsWith('-')) return 'hours_non_negative'
  const parsed = parsePayrollHoursToMilli(normalized)
  if (parsed === null) return 'hours_format'
  if (parsed > MAX_OVERTIME_HOURS_MILLI) return 'hours_limit'
  return null
}

// U základní mzdy je prázdné pole legitimní stav, ne chyba: znamená „základ
// v tomto měsíci neřeším". Zadaná nula je něco jiného — ta se uloží jako nulový
// základ a v částečném nebo přerušeném měsíci je to plnohodnotný údaj. Kdyby
// prázdné pole zůstalo chybou, uživatel by nulu neměl jak od nevyplnění odlišit.
function baseError(row: UiRow): ValidationCode | null {
  if (row.base_managed_elsewhere || !editable(row.inputs.base)) return null
  if (baseIsBlank(row)) return null
  return amountError(row.baseAmount)
}

function baseIsBlank(row: UiRow): boolean {
  return row.baseAmount.trim() === ''
}

function bonusError(row: UiRow): ValidationCode | null {
  return row.bonus_managed_elsewhere || !editable(row.inputs.bonus)
    ? null
    : amountError(row.bonusAmount)
}

function overtimeError(row: UiRow): ValidationCode | null {
  if (row.overtime_managed_elsewhere || !editable(overtimeInput(row))) return null
  return row.overtime_mode === 'hours'
    ? hoursError(row.overtimeHours)
    : amountError(row.overtimeAmount)
}

function rowInvalid(row: UiRow): boolean {
  return baseError(row) !== null
    || overtimeError(row) !== null
    || bonusError(row) !== null
    || SURCHARGE_KINDS.some(kind => surchargeHoursError(row, kind) !== null
      || surchargeFactorsError(row, kind) !== null)
    || componentColumns.value.some(column => componentError(row, column) !== null)
}

/*
 * Příplatkové sloupce se odkrývají pro CELOU TABULKU jedním přepínačem, ne
 * rozbalováním u řádku.
 *
 * Rozbalovací sekce u jednotlivce vypadá úsporně, ale při 500 zaměstnancích je
 * to 500 rozkliknutí — přesně ten vzorec, kvůli kterému rychlý měsíční vstup
 * vznikl. Sloupec navíc dovolí vyplňovat sloupcově a tabulátorem, což je jak
 * mzdová účetní doopravdy pracuje.
 */
const surchargesVisible = ref(false)
/*
 * Uložená volba se přečte, až budou preference tabulky načtené. Do té doby se
 * přepínač neukládá — přepsal by uloženou volbu výchozím stavem.
 */
watch(() => tbl.ready.value, (ready) => {
  if (ready && tbl.flag(SURCHARGE_FLAG)) surchargesVisible.value = true
}, { immediate: true })
watch(listSortKey, (key) => {
  if (key !== requestedSortKey) reload()
})

/** Řádek, který příplatek už drží (zadaný ručně i promítnutý z docházky). */
function rowHasSurcharge(row: PayrollQuickInputRow): boolean {
  return SURCHARGE_KINDS.some((kind) => {
    const state = row.surcharges?.[kind]
    return state != null
      && (state.hours_milli !== null || state.amount_minor !== 0
        || state.managed_amount_minor !== 0)
  })
}

function setSurchargesVisible(visible: boolean): void {
  surchargesVisible.value = visible
  if (tbl.ready.value) tbl.setFlag(SURCHARGE_FLAG, visible)
}

function toggleSurcharges(): void {
  setSurchargesVisible(!surchargesVisible.value)
  columnsMenuOpen.value = false
}

const hasInvalidRows = computed(() => rows.value.some(rowInvalid))

/*
 * Co se pošle na server: celá zobrazená stránka plus rozepsané řádky odjinud.
 *
 * Řádek, který je vadný už v prohlížeči (nepřečitatelná částka), se neposílá —
 * server by kvůli němu odmítl celý požadavek. Zůstane červený na místě a
 * ostatní se uloží.
 */
const savableRows = computed(() => [...rows.value, ...pendingElsewhere.value]
  .filter(row => effectiveHoursFilter.value === 'all' || pending.value.has(row.employment_id))
  .filter(row => !rowInvalid(row) && !rowClosed(row)))

/** Řádky stránky s uzavřenou mzdou za měsíc. */
const closedRows = computed(() => rows.value.filter(rowClosed))
const wholeListClosed = computed(() => closedRows.value.length > 0 && closedRows.value.length === total.value
  && effectiveHoursFilter.value === 'all' && !appliedSearch.value && focusEmploymentId.value === null)
const canImportAttendance = computed(() => canWrite.value && canWriteTime.value && !historyMode.value
  && !historicalMonth.value && loadedPeriod.value === period.value
  && (closedRows.value.length === 0 || total.value > closedRows.value.length))

/*
 * Proč nejde „Uložit vše". Blokací je několik a liší se tím, co má uživatel
 * udělat, takže obecné „akce není dostupná" by mu nepomohlo ani jednou.
 * Pořadí odpovídá tomu, co musí vyřešit dřív.
 *
 * Vadný ani konfliktní řádek už tlačítko nezamyká — jen se neuloží on. Věta
 * pod tlačítkem proto říká, kolik řádků zůstane stranou, ne „nejde uložit".
 */
const saveBlockedReason = computed<string | null>(() => {
  if (loading.value || loadedPeriod.value !== period.value) {
    return t('payroll.quick_inputs.save_blocked_loading')
  }
  if (rows.value.length === 0) return t('payroll.quick_inputs.save_blocked_empty')
  if (effectiveHoursFilter.value !== 'all' && pendingInHoursFilter.value.length === 0) return null
  if (closedRows.value.length === rows.value.length && pendingElsewhere.value.length === 0) {
    return t('payroll.quick_inputs.closed_run.save_blocked')
  }
  if (savableRows.value.length === 0) return t('payroll.quick_inputs.save_blocked_invalid')
  return null
})

/** Poznámka pod tlačítkem: co se tímhle uložením NEuloží a proč. */
const savePartialNote = computed<string | null>(() => {
  if (saveBlockedReason.value !== null) return null
  const skipped = rows.value.filter(rowInvalid).length
  if (skipped > 0) return t('payroll.quick_inputs.save_partial_invalid', { count: skipped })
  if (conflictRowCount.value > 0) {
    return t('payroll.quick_inputs.save_partial_conflict', { count: conflictRowCount.value }, conflictRowCount.value)
  }
  if (pendingElsewhere.value.length > 0) {
    return t('payroll.quick_inputs.save_pending_pages', { count: pendingElsewhere.value.length })
  }
  return null
})
const invalidFieldCount = computed(() => rows.value.reduce(
  (count, row) => count
    + Number(baseError(row) !== null)
    + Number(overtimeError(row) !== null)
    + Number(bonusError(row) !== null)
    + SURCHARGE_KINDS.reduce(
      (sum, kind) => sum
        + Number(surchargeHoursError(row, kind) !== null)
        + Number(surchargeFactorsError(row, kind) !== null),
      0,
    )
    + componentColumns.value.reduce(
      (sum, column) => sum + Number(componentError(row, column) !== null),
      0,
    ),
  0,
))

function validationMessage(code: ValidationCode | null): string {
  return code === null ? '' : t(`payroll.quick_inputs.validation.${code}`)
}

/** `compact` = tabulka: nízký řádek je u 500 lidí rozdíl mezi přehledem a scrollováním. */
function fieldClass(error: ValidationCode | null, alignRight = false, compact = false): string[] {
  return [
    compact ? 'h-8 px-2' : 'h-10 px-3',
    'rounded-md border bg-surface text-sm text-neutral-900 outline-none',
    'focus:ring-2 disabled:cursor-not-allowed disabled:bg-neutral-50 disabled:text-neutral-500',
    alignRight ? 'text-right tabular-nums' : '',
    error === null
      ? 'border-neutral-300 focus:border-payroll-500 focus:ring-payroll-500/20'
      : 'border-danger-400 focus:border-danger-500 focus:ring-danger-500/20',
  ]
}

function modeButtonClass(active: boolean): string[] {
  return [
    'h-9 cursor-pointer rounded-md border px-3 text-xs font-medium transition-colors',
    'disabled:cursor-not-allowed disabled:opacity-50',
    active
      ? 'border-payroll-600 bg-payroll-50 text-payroll-700'
      : 'border-neutral-300 bg-surface text-neutral-600 hover:border-payroll-300 hover:text-payroll-700',
  ]
}

/** Segment „h | Kč" u přesčasu v tabulce — dvě plná tlačítka by řádek zdvojila. */
function modeSegmentClass(active: boolean): string[] {
  return [
    'h-8 min-w-8 cursor-pointer px-2 text-xs font-medium transition-colors',
    'disabled:cursor-not-allowed disabled:opacity-40',
    active
      ? 'bg-payroll-600 text-white'
      : 'bg-surface text-neutral-600 hover:bg-payroll-50 hover:text-payroll-700',
  ]
}

/** Hodnota, kterou spravuje jiný vstup: vypadá jako pole, ale nejde do ní psát. */
const READONLY_VALUE_CLASS = 'inline-flex h-8 items-center justify-end rounded-md border border-dashed border-neutral-300 bg-neutral-50 px-2 text-sm tabular-nums text-neutral-600'

/*
 * Základní mzda předvyplněná ze sjednaných podmínek, za kterou v měsíci ještě
 * žádný vstup neexistuje. Pole vypadalo stejně jako uložená hodnota, ale běh
 * ho nevidí a hlásí „chybí schválená mzdová složka".
 */
const SUGGESTED_FIELD_CLASS = 'border-dashed border-warning-500 bg-warning-50'

function baseSuggested(row: UiRow): boolean {
  return !rowClosed(row)
    && !row.hourly_remuneration_in_period
    && !row.base_managed_elsewhere
    && !row.base_requires_entry
    && row.inputs.base === null
    && row.base_amount_minor > 0
    && !pending.value.has(row.employment_id)
}

const unsavedSuggestions = ref<{ employments: number; amount_minor: number }>({ employments: 0, amount_minor: 0 })

function validAmount(value: string): number {
  const parsed = parsedAmount(value)
  return parsed !== null && parsed >= 0 && parsed <= MAX_AMOUNT_MINOR ? parsed : 0
}

function overtimePreview(row: UiRow): number {
  if (row.overtime_mode === 'amount') return validAmount(row.overtimeAmount)
  const hours = parsedHoursMilli(row)
  if (hours === null || hours > MAX_OVERTIME_HOURS_MILLI) return 0
  if (row.overtime_hours_milli !== null && row.overtime_hours_milli === hours && !pending.value.has(row.employment_id)) {
    return row.overtime_amount_minor
  }
  const split = overtimeEstimate(row, hours)
  return split === null ? 0 : split.wage + split.premium
}

/** § 114 odst. 1 ZP: dosažená mzda z fondu měsíce a příplatek z průměru, každé v celých korunách. */
function overtimeEstimate(row: UiRow, hoursMilli: number | null): { wage: number; premium: number } | null {
  const basis = row.overtime_preview
  if (!basis || !hoursMilli) return null
  const shortened = Boolean(row.base_proration) || row.away_in_month === true || row.partial_month
  const base = shortened && row.agreed_monthly_gross_minor ? row.agreed_monthly_gross_minor : validAmount(row.baseAmount)
  const crowns = (minor: number) => {
    const rounded = Math.round(minor)
    return (basis.rounding === 'ceil' ? Math.ceil(rounded / 100) : Math.round(rounded / 100)) * 100
  }
  return {
    wage: crowns(base * hoursMilli * 60 / (basis.fund_minutes * 1000)),
    premium: crowns(basis.premium_hourly_minor * hoursMilli / 1000),
  }
}

/**
 * Hodinová mzda z úplného náhledu, která ještě není ve vstupech.
 *
 * Vstup vznikne až zamčením podkladů běhu, takže sloupec „Náhled hrubého
 * příjmu" ukazoval jen peněžní vstupy (třeba 500 Kč odměny), i když byl
 * hodinový náhled kompletní. Neúplný náhled se nepřičítá: částka, kterou
 * nelze doložit, by vypadala jako hotová.
 */
function hourlyGrossAddition(row: UiRow): number {
  const preview = row.hourly_wage_preview
  if (!preview || !preview.complete || preview.settlement_only || row.hourly_claims_in_inputs === true) return 0
  return Math.max(0, preview.payable_total_minor ?? 0)
}

function grossPreview(row: UiRow): number {
  return validAmount(row.baseAmount)
    + overtimePreview(row)
    + validAmount(row.bonusAmount)
    + surchargeTotal(row)
    + row.other_amount_minor
    + componentGrossDelta(row)
}

/**
 * Čerstvý řádek ze serveru, přes který se přetáhne rozepsaná hodnota.
 *
 * Verze (a příznaky „spravuje jinde") se berou ze serveru, ne z paměti: jsou
 * to právě ta data, na kterých stojí optimistický zámek. Zapamatovaná zůstává
 * jen ta část, kterou napsal uživatel.
 */
function applyPending(row: PayrollQuickInputRow): UiRow {
  const ui = toUi(row)
  const kept = pending.value.get(row.employment_id)
  if (kept) {
    ui.baseAmount = kept.baseAmount
    ui.overtimeHours = kept.overtimeHours
    ui.overtimeAmount = kept.overtimeAmount
    ui.bonusAmount = kept.bonusAmount
    ui.overtime_mode = kept.overtime_mode
    ui.surchargeHours = { ...kept.surchargeHours }
    ui.surchargeFactors = { ...kept.surchargeFactors }
    // Z buněk složek se přenáší jen to, na co uživatel sáhl; ostatní bere
    // čerstvě ze serveru, stejně jako verze.
    for (const code of componentTouchedCodes(kept)) {
      ui.componentAmounts[code] = kept.componentAmounts[code] ?? ''
      ui.componentDirty[code] = kept.componentDirty[code] === true
      ui.componentRevert[code] = kept.componentRevert[code] === true
    }
    pending.value.set(row.employment_id, ui)
  }
  return ui
}

async function load(preserveCurrent = false, selectAt = 0): Promise<boolean> {
  const requestedPeriod = period.value
  const generation = ++loadGeneration
  const keepRows = preserveCurrent && loadedPeriod.value === requestedPeriod && rows.value.length > 0
  loading.value = true
  loadFailed.value = false
  if (!keepRows) {
    rows.value = []
    loadedPeriod.value = null
  }
  saveError.value = null
  saveConflict.value = false
  try {
    requestedSortKey = listSortKey.value
    const month = await payrollApi.quickInputs(
      requestedPeriod,
      { limit: pageSize, offset: offset.value },
      focusEmploymentId.value ?? undefined,
      appliedSearch.value || undefined,
      ...listArgs(),
    )
    if (generation !== loadGeneration || period.value !== requestedPeriod
      || month.period !== requestedPeriod) return false
    rows.value = month.items.map(applyPending)
    hoursCounts.value = month.hours_counts
    importedHoursCount.value = month.imported_hours_count ?? 0
    if (resumeHours !== null) {
      const employmentId = resumeHours
      resumeHours = null
      const focused = rows.value.find(row => row.employment_id === employmentId && row.worked_time && hasHourlyEvidence(row))
      if (focused) {
        workedEmploymentId.value = focused.employment_id
      } else if (focusEmploymentId.value !== employmentId) {
        focusEmploymentId.value = employmentId
        hoursFilter.value = 'all'
        searchQuery.value = appliedSearch.value = ''
        offset.value = 0
        resumeHours = employmentId
        void router.replace({ query: { period: requestedPeriod, employment: String(employmentId), ...(simpleView.value ? { view: 'hours' } : {}) } })
        return await load()
      }
    }
    if (simpleView.value && !keepRows && !activeWorkedRow.value) {
      workedEmploymentId.value = rows.value[selectAt]?.employment_id ?? null
    }
    if (payrollQueryValue(route.query, 'hours') === '1' && focusEmploymentId.value !== null) {
      const focused = rows.value.find(row => row.employment_id === focusEmploymentId.value && row.worked_time && hasHourlyEvidence(row))
      if (focused) {
        workedEmploymentId.value = focused.employment_id
        const { hours: _hours, ...query } = route.query
        void router.replace({ query })
      }
    }
    // `total` už je zúžené serverem, takže pager mluví o tom, co tabulka ukazuje.
    total.value = month.total
    componentColumns.value = month.columns ?? []
    periodTotals.value = month.totals ?? null
    recurringPending.value = month.recurring_pending ?? { employments: 0, assignments: 0 }
    unsavedSuggestions.value = month.unsaved_suggestions ?? { employments: 0, amount_minor: 0 }
    // Měsíc, který zpracoval předchozí program. Zadávat se v něm dá dál, jen
    // se to nikde nepoužije — mzdový běh za takové období nejde založit.
    historicalMonth.value = month.historical === true
    payrollStartPeriod.value = month.payroll_start_period ?? null
    loadedPeriod.value = requestedPeriod
    // Skrytá sekce se otevře sama, drží-li nějaký řádek příplatek. Data, která
    // v měsíci jsou, se nesmí uživateli ztratit z očí jen proto, že přepínač
    // zůstal z minula vypnutý.
    if (month.items.some(rowHasSurcharge)) surchargesVisible.value = true
    return true
  } catch (error) {
    if (generation === loadGeneration) {
      // Řádky se tady vyčistily už PŘED požadavkem (kvůli přepnutí období),
      // takže po selhání zbyde prázdná tabulka. Bez příznaku by tvrdila, že
      // v období nikdo není — proto ho musíme zvednout.
      loadFailed.value = !keepRows
      toast.error(apiErrorMessage(error, t('payroll.quick_inputs.load_failed')))
    }
    return false
  } finally {
    if (generation === loadGeneration) loading.value = false
  }
}

function payload(batch: UiRow[], requestedPeriod = period.value): PayrollQuickInputSavePayload {
  return {
    period: requestedPeriod,
    rows: batch.map(row => ({
      employment_id: row.employment_id,
      employment_row_version: row.employment_row_version,
      base_amount_minor: baseIsBlank(row) ? null : parsedAmount(row.baseAmount),
      overtime_mode: row.overtime_mode,
      overtime_hours_milli: row.overtime_mode === 'hours' ? parsedHoursMilli(row) : null,
      overtime_amount_minor: row.overtime_mode === 'amount'
        ? parsedAmount(row.overtimeAmount)
        : null,
      overtime_average_snapshot_id: row.overtime_mode === 'hours'
        ? row.overtime_average_snapshot_id
        : null,
      overtime_average_snapshot_version: row.overtime_mode === 'hours'
        ? row.overtime_average_snapshot_version
        : null,
      bonus_amount_minor: parsedAmount(row.bonusAmount) as number,
      ...surchargePayload(row),
      ...componentPayload(row),
      versions: {
        base: row.inputs.base?.row_version ?? null,
        overtime: row.overtime_row_version ?? overtimeInput(row)?.row_version ?? null,
        bonus: row.inputs.bonus?.row_version ?? null,
        surcharges: Object.fromEntries(SURCHARGE_KINDS
          .filter(kind => surchargeEditable(row, kind))
          .map(kind => [kind, surchargeState(row, kind)?.row_version ?? null])),
      },
    })),
  }
}

/**
 * Posílají se JEN druhy, které uživatel opravdu smí měnit.
 *
 * Druh, který v požadavku není, server nechá být. Kdyby se posílaly všechny,
 * uložení z obrazovky se skrytou sekcí by zrušilo příplatky, o kterých
 * uživatel ani nevěděl — a ztráta zákonného nároku bez jediné hlášky je to
 * nejhorší, co tenhle formulář může udělat.
 */
function surchargePayload(row: UiRow): Pick<
  PayrollQuickInputSavePayload['rows'][number], 'surcharges'
> {
  const surcharges: NonNullable<PayrollQuickInputSavePayload['rows'][number]['surcharges']> = {}
  for (const kind of SURCHARGE_KINDS) {
    if (!surchargeEditable(row, kind)) continue
    const raw = row.surchargeHours[kind].trim()
    const hours = raw === '' ? null : parsePayrollHoursToMilli(raw)
    const factors = row.surchargeFactors[kind].trim()
    surcharges[kind] = {
      hours_milli: hours,
      factors: surchargeState(row, kind)?.requires_factors && factors !== ''
        ? Number(factors)
        : null,
    }
  }
  return { surcharges }
}

/**
 * Buňky sloupců mzdových složek: posílají se JEN ty, na které uživatel sáhl,
 * a jen tam, kde je smí měnit. Složka, která v požadavku není, se nemění —
 * uložení tak nikdy nesáhne na hodnotu z importu, kterou nikdo neupravoval.
 */
function componentPayload(row: UiRow): Pick<
  PayrollQuickInputSavePayload['rows'][number], 'components'
> {
  const components: NonNullable<PayrollQuickInputSavePayload['rows'][number]['components']> = {}
  for (const code of componentTouchedCodes(row)) {
    const column = componentColumnByCode.value.get(code)
    if (column === undefined || !componentEditable(row, column)) continue
    const version = componentCell(row, code)?.row_version ?? null
    if (row.componentRevert[code]) {
      components[code] = { revert: true, row_version: version }
      continue
    }
    const raw = (row.componentAmounts[code] ?? '').trim()
    components[code] = { amount_minor: raw === '' ? null : parsedAmount(raw), row_version: version }
  }
  return Object.keys(components).length === 0 ? {} : { components }
}

/**
 * Řádky ostatních stránek téhož zúžení, jak je server právě spočítal.
 *
 * „Uložit měsíční podklady" slibuje celý měsíc (souhrn pod tabulkou mluví
 * o všech vztazích včetně dalších stránek), jenže ukládalo jen zobrazenou
 * stránku a rozepsané řádky. U firmy s osmi stránkami to bylo osm uložení
 * a přelistování. Nepřečtené stránky se proto dotáhnou těsně před uložením
 * (se stejným zúžením a hledáním) a jdou s ním.
 */
async function otherPageRows(requestedPeriod: string): Promise<UiRow[]> {
  if (total.value <= rows.value.length) return []
  const onPage = new Set(rows.value.map(row => row.employment_id))
  const collected: UiRow[] = []
  for (let from = 0; from < total.value; from += FULL_MONTH_PAGE) {
    const month = await payrollApi.quickInputs(
      requestedPeriod,
      { limit: FULL_MONTH_PAGE, offset: from },
      focusEmploymentId.value ?? undefined,
      appliedSearch.value || undefined,
      ...listArgs(),
    )
    for (const row of month.items) {
      if (!onPage.has(row.employment_id)) collected.push(applyPending(row))
    }
    if (month.items.length === 0) break
  }
  return collected
}
/** Strop jedné stránky seznamu na serveru (PayrollQuickInputRepository::LIST_MAX_LIMIT). */
const FULL_MONTH_PAGE = 200

/*
 * Dohody bez příjmu v měsíci: běh u nich chce základní složku 0 Kč, aby se za
 * vztah podalo nulové hlášení. Jednotlivě to jde nulou v poli základní mzdy;
 * tady se totéž uloží vybraným dohodám jednou akcí za všechny stránky.
 */
const zeroIncomeOpen = ref(false)
const zeroIncomeLoading = ref(false)
const zeroIncomeRows = ref<UiRow[]>([])
const zeroIncomeSelected = ref<number[]>([])

function zeroIncomeEligible(row: UiRow): boolean {
  return (row.relation_type === 'dpp' || row.relation_type === 'dpc')
    && row.inputs.base === null && overtimeInput(row) === null && row.inputs.bonus === null
    && !row.base_managed_elsewhere && !rowClosed(row) && !hasHourlyEvidence(row)
    && (row.base_requires_entry || row.base_amount_minor === 0)
    && (row.worked_time?.worked_duration_units ?? 0) === 0
    && !Object.values(row.components ?? {}).some(cell => (cell.amount_minor ?? 0) !== 0)
    && !SURCHARGE_KINDS.some(kind => (row.surcharges?.[kind]?.hours_milli ?? 0) > 0)
    && !pending.value.has(row.employment_id)
}

async function openZeroIncome(): Promise<void> {
  if (loadedPeriod.value !== period.value) return
  zeroIncomeOpen.value = true
  zeroIncomeLoading.value = true
  try {
    const all = [...rows.value, ...await otherPageRows(period.value)]
    zeroIncomeRows.value = all.filter(zeroIncomeEligible)
    zeroIncomeSelected.value = []
  } catch (error) {
    zeroIncomeOpen.value = false
    toast.error(apiErrorMessage(error, t('payroll.quick_inputs.load_failed')))
  } finally {
    zeroIncomeLoading.value = false
  }
}

function toggleZeroIncome(employmentId: number, checked: boolean): void {
  zeroIncomeSelected.value = checked
    ? [...new Set([...zeroIncomeSelected.value, employmentId])]
    : zeroIncomeSelected.value.filter(id => id !== employmentId)
}

async function saveZeroIncome(): Promise<void> {
  const requestedPeriod = period.value
  const selected = new Set(zeroIncomeSelected.value)
  const batch = zeroIncomeRows.value
    .filter(row => selected.has(row.employment_id))
    .map(row => ({ ...row, baseAmount: '0,00' }))
  if (batch.length === 0) return
  saving.value = true
  try {
    const failures: PayrollQuickInputFailure[] = []
    let last: Awaited<ReturnType<typeof payrollApi.saveQuickInputs>> | null = null
    for (let from = 0; from < batch.length; from += SAVE_CHUNK) {
      last = await payrollApi.saveQuickInputs(
        payload(batch.slice(from, from + SAVE_CHUNK), requestedPeriod),
        { limit: pageSize, offset: offset.value },
        focusEmploymentId.value ?? undefined,
        appliedSearch.value || undefined,
      )
      failures.push(...last.failures)
    }
    zeroIncomeOpen.value = false
    if (last !== null && period.value === requestedPeriod && last.month.period === requestedPeriod) {
      rows.value = last.month.items.map(applyPending)
      total.value = last.month.total
      periodTotals.value = last.month.totals ?? null
      unsavedSuggestions.value = last.month.unsaved_suggestions ?? { employments: 0, amount_minor: 0 }
    }
    const failed = new Set(failures.map(failure => failure.employment_id)).size
    if (failed === 0) {
      toast.success(t('payroll.quick_inputs.zero_income.saved', { count: batch.length }))
    } else {
      toast.error(t('payroll.quick_inputs.saved_partially', { saved: batch.length - failed, failed }))
    }
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.quick_inputs.save_failed')))
  } finally {
    saving.value = false
  }
}

async function save(showSuccess = true, selectedRow?: UiRow): Promise<void> {
  if (!canWrite.value || saving.value || loadedPeriod.value !== period.value || rows.value.length === 0) {
    return
  }
  const requestedPeriod = period.value
  const generation = loadGeneration
  const search = appliedSearch.value || undefined
  const hours = hoursArgs()
  const list = listArgs()
  const employmentId = focusEmploymentId.value ?? undefined
  const pagination = { limit: pageSize, offset: offset.value }
  saving.value = true
  saveError.value = null
  saveConflict.value = false
  if (!selectedRow) fieldErrors.value = {}
  else {
    const prefix = `${selectedRow.employment_id}:`
    fieldErrors.value = Object.fromEntries(Object.entries(fieldErrors.value).filter(([key]) => !key.startsWith(prefix)))
  }
  let batch: UiRow[]
  try {
    const others = !selectedRow && hours.length === 0 ? await otherPageRows(requestedPeriod) : []
    const onPage = new Set(rows.value.map(row => row.employment_id))
    const pendingIds = new Set(pendingElsewhere.value.map(row => row.employment_id))
    batch = [
      ...savableRows.value.filter(row => !selectedRow || row.employment_id === selectedRow.employment_id),
      ...others.filter(row => !onPage.has(row.employment_id) && !pendingIds.has(row.employment_id)
        && !rowInvalid(row) && !rowClosed(row)),
    ]
  } catch (error) {
    saving.value = false
    saveError.value = apiErrorMessage(error, t('payroll.quick_inputs.save_failed'))
    toast.error(saveError.value)
    return
  }
  if (batch.length === 0) {
    saving.value = false
    saveError.value = t('payroll.quick_inputs.validation_failed')
    toast.error(saveError.value)
    return
  }
  try {
    // Server bere nejvýše 500 vztahů na požadavek. U větší firmy se dávka
    // rozdělí, ale zůstává to JEDNO uložení z pohledu uživatele — ne dvacet
    // ručních uložení stránku po stránce, kvůli kterým to celé vzniklo.
    const failures: PayrollQuickInputFailure[] = []
    let last: Awaited<ReturnType<typeof payrollApi.saveQuickInputs>> | null = null
    for (let from = 0; from < batch.length; from += SAVE_CHUNK) {
      if (generation !== loadGeneration || period.value !== requestedPeriod) return
      const chunk = batch.slice(from, from + SAVE_CHUNK)
      last = await payrollApi.saveQuickInputs(
        payload(chunk, requestedPeriod), pagination, employmentId, search,
        ...list,
      )
      failures.push(...last.failures)
    }
    if (last === null) return
    if (generation !== loadGeneration || period.value !== requestedPeriod
      || last.month.period !== requestedPeriod) return

    const failed = new Set(failures.map(failure => failure.employment_id))
    for (const row of batch) {
      if (!failed.has(row.employment_id)) pending.value.delete(row.employment_id)
    }
    const newErrors = Object.fromEntries(failures.map(failure =>
      [fieldErrorKey(failure.employment_id, failure.field), failure.message]))
    fieldErrors.value = selectedRow ? { ...fieldErrors.value, ...newErrors } : newErrors

    // Uložení dostalo v query tentýž limit/offset, takže vrací TU stránku,
    // kterou měl uživatel před sebou — jinak by mu tabulka skočila na začátek.
    componentColumns.value = last.month.columns ?? componentColumns.value
    periodTotals.value = last.month.totals ?? null
    unsavedSuggestions.value = last.month.unsaved_suggestions ?? { employments: 0, amount_minor: 0 }
    rows.value = last.month.items.map(applyPending)
    total.value = last.month.total
    hoursCounts.value = last.month.hours_counts
    importedHoursCount.value = last.month.imported_hours_count ?? 0
    if (failures.length === 0) {
      if (showSuccess) toast.success(t('payroll.quick_inputs.saved'))
      return
    }
    // Částečný výsledek se nesmí tvářit ani jako úspěch, ani jako selhání:
    // uživatel musí vědět, kolik řádků prošlo a kolik na něj ještě čeká.
    saveError.value = t('payroll.quick_inputs.saved_partially', {
      saved: batch.length - failed.size,
      failed: failed.size,
    })
    saveConflict.value = failures.some(failure =>
      failure.code === 'employment_row_version_conflict'
      || failure.code === 'row_version_conflict')
    toast.error(saveError.value)
  } catch (error) {
    saveError.value = apiErrorMessage(error, t('payroll.quick_inputs.save_failed'))
    saveConflict.value = errorCode(error) === 'employment_row_version_conflict'
      || errorCode(error) === 'row_version_conflict'
    toast.error(saveError.value)
  } finally {
    saving.value = false
  }
}

function setOvertimeMode(row: UiRow, mode: 'hours' | 'amount'): void {
  if (mode === 'hours'
    && (!row.overtime_hours_relation_supported || !row.overtime_hours_available)) return
  row.overtime_mode = mode
  markDirty(row)
}

function clearSaveError(): void {
  saveError.value = null
  saveConflict.value = false
}

function errorCode(error: unknown): string {
  return (error as { response?: { data?: { error?: { code?: string } } } })
    ?.response?.data?.error?.code ?? ''
}

/*
 * Pravidelné složky, ze kterých za měsíc ještě nevznikl vstup.
 *
 * Typicky převzatá měsíční mzda z předchozího programu: řádek ji ukazuje jako
 * hodnotu, kterou „spravuje jiný vstup", jenže mzdový běh počítá jen ze
 * schválených vstupů a předpis sám nevidí. Dokud se vstupy nevytvořily, stál
 * běh na „nemá žádnou schválenou mzdovou složku" a cesta z blokátoru vedla do
 * prázdného seznamu. Akce vytvoří vstupy za celý měsíc a s právem schvalovat
 * je rovnou schválí — tatáž práce, kterou jinak dělají dvě jiné obrazovky.
 */
const recurringPending = ref<{ employments: number; assignments: number }>({ employments: 0, assignments: 0 })
const recurringPreviewFiltered = computed(() => focusEmploymentId.value !== null || appliedSearch.value !== '')
const materializingRecurring = ref(false)
const prepareMonthTogether = computed(() => !recurringPreviewFiltered.value
  && unsavedSuggestions.value.employments > 0 && recurringPending.value.employments > 0)
const RECURRING_APPROVE_CHUNK = 200
const recurringManualReview = ref<PayrollRecurringMaterialization['manual_review']>([])
const recurringApprovalErrors = ref<string[]>([])
watch(period, () => {
  if (conversion.value) closeConversion(false)
  recurringManualReview.value = []
  recurringApprovalErrors.value = []
})

async function prepareMonthlyInputs(): Promise<void> {
  if (!prepareMonthTogether.value) return save()
  const requestedPeriod = period.value
  const generation = loadGeneration
  await save(false)
  if (!saveError.value && period.value === requestedPeriod && generation === loadGeneration) {
    await materializeRecurring()
  }
}

async function materializeRecurring(): Promise<void> {
  if (materializingRecurring.value || !canWrite.value) return
  const requestedPeriod = period.value
  materializingRecurring.value = true
  recurringManualReview.value = []
  recurringApprovalErrors.value = []
  try {
    const result = await payrollApi.materializeRecurringComponents(requestedPeriod)
    if (period.value === requestedPeriod) recurringManualReview.value = result.manual_review
    const ids = [...result.created, ...result.replayed].map(item => item.input_id)
    let approved = 0
    const approvalErrors = new Set<string>()
    if (canApprove.value) {
      for (let from = 0; from < ids.length; from += RECURRING_APPROVE_CHUNK) {
        const batch = await payrollApi.approveInputsBatch({ ids: ids.slice(from, from + RECURRING_APPROVE_CHUNK) })
        const alreadyApproved = batch.skipped.filter(item => item.code === 'already_approved')
        approved += batch.approved.length + alreadyApproved.length
        for (const item of [...batch.failed, ...batch.skipped]) {
          if (item.code !== 'already_approved') approvalErrors.add(item.message)
        }
      }
    }
    if (period.value === requestedPeriod) recurringApprovalErrors.value = [...approvalErrors]
    toast.success(t('payroll.quick_inputs.recurring_pending.done', {
      created: result.created_count + result.replayed_count,
      approved,
      manual: result.manual_review_count,
    }))
    if (period.value === requestedPeriod) await load()
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.quick_inputs.recurring_pending.failed')))
  } finally {
    materializingRecurring.value = false
  }
}

onMounted(() => {
  void load()
})
</script>

<template>
  <div class="space-y-4">
    <header class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('payroll.quick_inputs.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.quick_inputs.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <!-- Rozsah se nabízí jen u jednoho člověka; nad celou firmou by „vše"
             znamenalo vypsat roky práce všech zaměstnanců najednou. -->
        <label v-if="focusEmploymentId !== null" class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.agendas.scope.label') }}</span>
          <PayrollPeriodScopePicker
            :model-value="scope"
            :year="period.slice(0, 4)"
            :disabled="loading || saving"
            @update:model-value="changeScope"
          />
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.quick_inputs.period') }}</span>
          <input
            data-testid="quick-payroll-period"
            :value="period"
            type="month"
            class="h-10 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
            :disabled="loading || saving"
            @change="changePeriod"
          >
        </label>
        <button :class="btnOutline('neutral')" :disabled="loading || saving" @click="load(true)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
          {{ t('common.refresh') }}
        </button>
        <RouterLink
          v-if="canImportAttendance"
          :to="{ name: 'payroll-imports', query: { tab: 'attendance', period } }"
          :class="btnOutline('primary')"
          data-testid="quick-payroll-import-attendance"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.upload" /></svg>
          {{ t('payroll.quick_inputs.import_attendance') }}
        </RouterLink>
      </div>
    </header>

    <!--
      Měsíc, který zpracoval předchozí program. Vstupy se tu neschovávají,
      jen se říká, proč je nemá smysl dodělávat.
    -->
    <div
      v-if="historicalMonth"
      data-testid="quick-inputs-historical-notice"
      class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-700"
    >
      <p class="font-medium text-neutral-900">{{ t('payroll.historical.title') }}</p>
      <p class="mt-1">
        {{ t('payroll.historical.quick_inputs', { period: formatPeriodNumeric(payrollStartPeriod ?? '') }) }}
      </p>
    </div>

    <!--
      Mzda za měsíc je u některých vztahů uzavřená. Jejich řádky jsou jen ke
      čtení a neposílají se; změna jde jen opravou mzdového běhu.
    -->
    <div
      v-if="!historyMode && closedRows.length > 0"
      data-testid="quick-closed-run-notice"
      class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-warning-200 bg-warning-50 px-4 py-2 text-sm text-neutral-700"
      role="status"
    >
      <div>
        <p class="font-medium text-warning-900">
          {{ wholeListClosed
            ? t('payroll.quick_inputs.closed_run.title_all', { period: formatPeriod(period) })
            : t('payroll.quick_inputs.closed_run.title_some', { period: formatPeriod(period), count: closedRows.length }) }}
        </p>
        <p v-if="!simpleView">{{ t('payroll.quick_inputs.closed_run.hint') }}</p>
      </div>
      <RouterLink
        :to="{ name: 'payroll-runs', query: { period } }"
        :class="[btnOutline('warning'), 'whitespace-nowrap']"
        data-testid="quick-closed-run-open"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.lock" /></svg>
        {{ t('payroll.quick_inputs.closed_run.open_runs') }}
      </RouterLink>
    </div>

    <div
      v-if="!simpleView && effectiveHoursFilter === 'all' && !historyMode && !historicalMonth && unsavedSuggestions.employments > 0"
      data-testid="quick-unsaved-suggestions"
      class="rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm text-neutral-700"
      role="status"
    >
      <p class="font-medium text-warning-900">
        {{ t('payroll.quick_inputs.unsaved.title', {
          count: unsavedSuggestions.employments,
          amount: formatMoney(unsavedSuggestions.amount_minor),
        }) }}
      </p>
      <p class="mt-1">
        {{ t(canApprove ? 'payroll.quick_inputs.unsaved.hint_approve' : 'payroll.quick_inputs.unsaved.hint_draft') }}
      </p>
      <div v-if="canWrite" class="mt-3 flex flex-wrap items-center gap-2">
        <button
          type="button"
          :class="[btnFilled('success'), 'whitespace-nowrap']"
          :disabled="loading || saving || materializingRecurring || rows.length === 0"
          data-testid="quick-unsaved-save"
          @click="prepareMonthlyInputs"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
          {{ prepareMonthTogether
            ? t(canApprove ? 'payroll.quick_inputs.unsaved.action_prepare_approve' : 'payroll.quick_inputs.unsaved.action_prepare_draft')
            : t(canApprove ? 'payroll.quick_inputs.unsaved.action_approve' : 'payroll.quick_inputs.unsaved.action_draft', { count: unsavedSuggestions.employments }) }}
        </button>
      </div>
    </div>

    <div
      v-if="!simpleView && effectiveHoursFilter === 'all' && !historyMode && !historicalMonth && canWrite && loadedPeriod === period && rows.length > 0 && ((total > rows.length && total !== hoursCounts?.hourly) || rows.some(zeroIncomeEligible))"
      data-testid="quick-zero-income"
      class="rounded-xl border border-neutral-200 bg-surface p-4 text-sm text-neutral-700"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <p>{{ t('payroll.quick_inputs.zero_income.hint') }}</p>
        <button
          v-if="!zeroIncomeOpen"
          type="button"
          :class="[btnOutline('primary'), 'whitespace-nowrap']"
          :disabled="loading || saving"
          data-testid="quick-zero-income-open"
          @click="openZeroIncome"
        >
          {{ t('payroll.quick_inputs.zero_income.open') }}
        </button>
      </div>
      <div v-if="zeroIncomeOpen" class="mt-3">
        <p v-if="zeroIncomeLoading">{{ t('common.loading') }}</p>
        <p v-else-if="zeroIncomeRows.length === 0" data-testid="quick-zero-income-empty">{{ t('payroll.quick_inputs.zero_income.empty') }}</p>
        <template v-else>
          <p class="text-xs text-neutral-500">{{ t('payroll.quick_inputs.zero_income.list_hint') }}</p>
          <ul class="mt-2 max-h-64 space-y-1 overflow-y-auto">
            <li v-for="row in zeroIncomeRows" :key="row.employment_id">
              <label class="inline-flex items-center gap-2">
                <input
                  type="checkbox"
                  :checked="zeroIncomeSelected.includes(row.employment_id)"
                  :data-testid="`quick-zero-income-row-${row.employment_id}`"
                  @change="toggleZeroIncome(row.employment_id, ($event.target as HTMLInputElement).checked)"
                >
                {{ row.full_name }} <span class="text-neutral-500">· {{ relationLabel(row) }} {{ row.employment_code }}</span>
              </label>
            </li>
          </ul>
        </template>
        <div class="mt-3 flex flex-wrap items-center gap-2">
          <button
            v-if="zeroIncomeRows.length > 0"
            type="button"
            :class="[btnFilled('success'), 'whitespace-nowrap']"
            :disabled="saving || zeroIncomeSelected.length === 0"
            data-testid="quick-zero-income-save"
            @click="saveZeroIncome"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
            {{ t(canApprove ? 'payroll.quick_inputs.zero_income.save_approve' : 'payroll.quick_inputs.zero_income.save_draft', { count: zeroIncomeSelected.length }) }}
          </button>
          <button type="button" :class="btnOutline('neutral')" data-testid="quick-zero-income-cancel" @click="zeroIncomeOpen = false">
            {{ t('common.cancel') }}
          </button>
        </div>
      </div>
    </div>

    <div
      v-if="!simpleView && effectiveHoursFilter === 'all' && !historyMode && !historicalMonth && recurringPending.employments > 0"
      data-testid="quick-recurring-pending"
      class="rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm text-neutral-700"
      role="status"
    >
      <p class="font-medium text-warning-900">
        {{ t(recurringPreviewFiltered ? 'payroll.quick_inputs.recurring_pending.filtered_title' : 'payroll.quick_inputs.recurring_pending.title', { count: recurringPending.employments }) }}
      </p>
      <p class="mt-1">
        {{ t(canApprove ? 'payroll.quick_inputs.recurring_pending.hint_approve' : 'payroll.quick_inputs.recurring_pending.hint_draft') }}
      </p>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <button
          v-if="canWrite && !prepareMonthTogether"
          type="button"
          :class="[btnFilled('success'), 'whitespace-nowrap']"
          :disabled="loading || saving || materializingRecurring"
          data-testid="quick-recurring-materialize"
          @click="materializeRecurring"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
          {{ recurringPreviewFiltered
            ? t(canApprove ? 'payroll.quick_inputs.recurring_pending.action_approve_month' : 'payroll.quick_inputs.recurring_pending.action_draft_month')
            : t(canApprove ? 'payroll.quick_inputs.recurring_pending.action_approve' : 'payroll.quick_inputs.recurring_pending.action_draft', { count: recurringPending.assignments }) }}
        </button>
        <RouterLink
          :to="{ name: 'payroll-components', query: { tab: 'recurring', period } }"
          :class="[btnOutline('neutral'), 'whitespace-nowrap']"
          data-testid="quick-recurring-open"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.link" /></svg>
          {{ t('payroll.quick_inputs.recurring_pending.open') }}
        </RouterLink>
      </div>
    </div>

    <div
      v-if="recurringManualReview.length > 0"
      data-testid="quick-recurring-manual-review"
      class="rounded-xl border border-danger-200 bg-danger-50 p-4 text-sm text-danger-800"
      role="alert"
    >
      <p class="font-medium">{{ t('payroll.quick_inputs.recurring_pending.manual_title', { count: recurringManualReview.length }) }}</p>
      <ul class="mt-2 space-y-1">
        <li v-for="item in recurringManualReview" :key="item.recurring_component_id">
          <RouterLink
            v-if="item.employee_id"
            :to="{ name: 'payroll-people', query: { person: String(item.employee_id) } }"
            class="font-medium underline decoration-dotted underline-offset-2"
          >{{ item.full_name }}</RouterLink>
          <span v-else class="font-medium">{{ t('payroll.quick_inputs.recurring_pending.unknown_person') }}</span>:
          {{ item.reason }}
        </li>
      </ul>
    </div>

    <div v-if="recurringApprovalErrors.length > 0" class="rounded-xl border border-danger-200 bg-danger-50 p-4 text-sm text-danger-800" role="alert" data-testid="quick-recurring-approval-errors">
      <p class="font-medium">{{ t('payroll.quick_inputs.recurring_pending.approval_failed') }}</p>
      <ul class="mt-1 list-disc pl-5"><li v-for="message in recurringApprovalErrors" :key="message">{{ message }}</li></ul>
      <RouterLink :to="{ name: 'payroll-components', query: { tab: 'inputs', status: 'draft', period } }" class="mt-2 inline-block font-medium underline">
        {{ t('payroll.runs.continue_steps.inputs_action') }}
      </RouterLink>
    </div>

    <div
      v-if="!canWrite"
      class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-600"
    >
      {{ t('payroll.quick_inputs.readonly_hint') }}
    </div>

    <div
      v-if="saveError"
      class="rounded-xl border border-danger-200 bg-danger-50 p-4"
      role="alert"
      data-testid="quick-payroll-save-error"
    >
      <p class="font-medium text-danger-800">{{ t('payroll.quick_inputs.save_error_title') }}</p>
      <p class="mt-1 text-sm text-danger-700">{{ saveError }}</p>
      <button
        v-if="saveConflict"
        type="button"
        :class="[btnOutline('danger'), 'mt-3']"
        :disabled="loading || saving"
        data-testid="quick-payroll-conflict-refresh"
        @click="load()"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
        {{ t('payroll.quick_inputs.conflict_refresh') }}
      </button>
    </div>

    <div
      v-if="rows.length && hasInvalidRows && !historyMode"
      class="rounded-xl border border-danger-200 bg-danger-50 p-4 text-sm text-danger-800"
      role="alert"
      data-testid="quick-payroll-validation-summary"
    >
      {{ t('payroll.quick_inputs.validation_summary', { count: invalidFieldCount }) }}
    </div>

    <PayrollFocusNotice
      v-if="focusMissing"
      :name="focusName ?? t('payroll.agendas.focus.unknown_person')"
      missing
      named
      @clear="clearFocus"
    />
    <PayrollFocusNotice
      v-else-if="focusName"
      :name="focusName"
      @clear="clearFocus"
    />

    <!--
      Historie VYSTŘÍDÁ mřížku, neschovává se pod ni: mřížka je editace jednoho
      měsíce, historie je čtení mnoha měsíců. Obojí naráz by na obrazovce
      nechalo dvě různá období vedle sebe a částku by šlo zapsat do jiného,
      než na které se člověk dívá.
    -->
    <PayrollInputHistory
      v-if="historyMode && scopeRange && focusEmploymentId !== null"
      :employment-id="focusEmploymentId"
      :range="scopeRange"
      @open="openHistoryPeriod"
    />

    <!--
      Prázdno po zúžení pojmenovává už lišta nad seznamem. Generický prázdný
      stav pod ní by totéž řekl podruhé, a ještě obecněji.
    -->
    <section v-else-if="!focusMissing" class="overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm">
      <!--
        Lišta stojí MIMO přepínání načítání a prázdna: pole hledání se nesmí
        při každém dotazu zničit a vzít uživateli kurzor uprostřed psaní.
        Jeden přepínač odkryje příplatkové sloupce pro VŠECHNY řádky naráz;
        rozbalování u jednotlivce by při 500 lidech znamenalo 500 kliknutí.
      -->
      <div class="flex flex-wrap items-center justify-between gap-2 border-b border-neutral-200 px-4 py-2">
        <div class="flex flex-wrap items-center gap-2">
          <div class="inline-flex overflow-hidden rounded-md border border-neutral-300" role="group" :aria-label="t('payroll.quick_inputs.hours_view.label')">
            <button type="button" class="inline-flex min-h-9 items-center gap-1.5 whitespace-nowrap px-3 text-sm font-medium" :class="!simpleView ? 'bg-payroll-600 text-white' : 'text-neutral-700 hover:bg-payroll-50'" :aria-pressed="!simpleView" :disabled="saving || materializingRecurring" data-testid="quick-view-table" @click="setHoursView(false)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.table" /></svg>
              {{ t('payroll.quick_inputs.hours_view.table') }}
            </button>
            <button type="button" class="inline-flex min-h-9 items-center gap-1.5 whitespace-nowrap px-3 text-sm font-medium" :class="simpleView ? 'bg-payroll-600 text-white' : 'text-neutral-700 hover:bg-payroll-50'" :aria-pressed="simpleView" :disabled="saving || materializingRecurring" data-testid="quick-view-simple" @click="setHoursView(true)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
              {{ t('payroll.quick_inputs.hours_view.simple') }}
            </button>
          </div>
          <label class="relative block max-w-full">
            <span class="sr-only">{{ t('payroll.quick_inputs.search_label') }}</span>
            <svg class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
            <input
              v-model="searchQuery"
              data-testid="quick-payroll-search"
              type="search"
              autocomplete="off"
              maxlength="120"
              :placeholder="t('payroll.quick_inputs.search_placeholder')"
              class="h-9 w-64 max-w-full rounded-md border border-neutral-300 bg-surface pl-8 pr-3 text-sm outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20 disabled:cursor-not-allowed disabled:bg-neutral-50"
              :disabled="saving"
              @input="onSearchInput"
              @keydown.enter.prevent="applySearch"
            >
          </label>
          <label v-if="showHours || (canConvertHours && importedHoursCount > 0) || effectiveHoursFilter !== 'all'" class="flex max-w-full items-center gap-2 text-sm text-neutral-700">
            <span class="sr-only">{{ t('payroll.quick_inputs.hours_view.hours_status') }}</span>
            <select ref="hoursFilterControl" :value="effectiveHoursFilter" class="h-9 max-w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm" data-testid="quick-hours-filter" :disabled="saving || materializingRecurring" @change="pickHoursFilter">
              <option v-if="!simpleView" value="all">{{ t('payroll.quick_inputs.hours_view.all') }}</option>
              <template v-for="filter in hoursFilters" :key="filter">
                <option v-if="filter === 'imported' ? (canConvertHours && importedHoursCount > 0) || effectiveHoursFilter === 'imported' : true" :value="filter">
                  {{ t(`payroll.quick_inputs.hours_view.status.${filter}`) }}{{ filter === 'imported' ? ` (${importedHoursCount})` : hoursCounts ? ` (${hoursCounts[filter]})` : '' }}
                </option>
              </template>
            </select>
          </label>
          <button
            v-if="!simpleView"
            type="button"
            data-testid="quick-surcharges-toggle"
            data-quick-columns-anchor
            class="whitespace-nowrap"
            :class="surchargesVisible ? btnOutline('primary') : btnFilled('primary')"
            :aria-pressed="surchargesVisible"
            aria-controls="quick-surcharge-columns"
            :title="t('payroll.quick_inputs.surcharges.toggle')"
            @click="toggleSurcharges"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="surchargesVisible ? ICONS.x : ICONS.coin" /></svg>
            {{ t(surchargesVisible ? 'payroll.quick_inputs.surcharges.toggle_hide' : 'payroll.quick_inputs.surcharges.toggle_show') }}
          </button>
          <div v-if="!simpleView" class="relative">
            <button
              type="button"
              data-testid="quick-columns-menu-toggle"
              data-quick-columns-anchor
              class="whitespace-nowrap"
              :class="btnOutline('neutral')"
              :aria-expanded="columnsMenuOpen"
              aria-haspopup="dialog"
              @click="columnsMenuOpen = !columnsMenuOpen"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16M9 4v16" /></svg>
              {{ t('payroll.quick_inputs.columns_menu.button') }}
              <span
                v-if="selectedComponentColumns.length"
                class="rounded-full bg-payroll-50 px-1.5 text-[11px] font-medium text-payroll-700"
              >{{ selectedComponentColumns.length }}</span>
            </button>
            <PayrollQuickColumnMenu
              v-if="columnsMenuOpen"
              :groups="columnGroups"
              :selected="selectedColumnKeys"
              @change="onColumnChange"
              @preset="applyColumnPreset"
              @close="columnsMenuOpen = false"
            />
          </div>
        </div>
        <div v-if="!simpleView" class="hidden flex-wrap items-center gap-2 lg:flex">
          <ColumnPicker :ctrl="tbl" />
          <DensityToggle :ctrl="tbl" />
        </div>
      </div>
      <div v-if="loading && rows.length === 0" class="p-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</div>
      <EmptyState
        v-else-if="loadFailed"
        variant="failed"
        dense
        data-test="load-failed"
        :message="t('payroll.quick_inputs.load_failed_hint')"
        @action="load()"
      />
      <div v-else-if="rows.length === 0 && effectiveHoursFilter !== 'all'" class="p-8 text-center text-sm text-neutral-600" data-testid="quick-hours-empty">
        <p>{{ t(effectiveHoursFilter === 'imported' ? 'payroll.quick_inputs.conversion.empty' : simpleView && (hoursCounts?.hourly ?? 0) === 0 ? 'payroll.quick_inputs.hours_view.no_hourly' : 'payroll.quick_inputs.hours_view.no_match') }}</p>
        <button v-if="appliedSearch" type="button" :class="[btnOutline('neutral'), 'mt-3']" @click="clearSearch">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('payroll.quick_inputs.search_clear') }}
        </button>
      </div>
      <!-- Prázdné hledání není prázdný měsíc: jiná věta a cesta zpět. -->
      <div
        v-else-if="rows.length === 0 && appliedSearch"
        class="p-8 text-center"
        data-testid="quick-payroll-search-empty"
      >
        <p class="text-sm text-neutral-600">{{ t('payroll.quick_inputs.search_empty', { q: appliedSearch }) }}</p>
        <button
          type="button"
          :class="[btnOutline('neutral'), 'mt-3']"
          data-testid="quick-payroll-search-clear"
          @click="clearSearch"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
          {{ t('payroll.quick_inputs.search_clear') }}
        </button>
      </div>
      <div v-else-if="rows.length === 0" class="p-8 text-center">
        <h2 class="font-semibold text-neutral-900">{{ t('payroll.quick_inputs.empty') }}</h2>
        <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.quick_inputs.empty_hint') }}</p>
      </div>
      <template v-else-if="simpleView">
        <div v-if="total > 1" class="flex flex-wrap items-end gap-2 border-b border-neutral-200 px-4 py-3">
          <label class="min-w-0 flex-1 sm:max-w-sm">
            <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.quick_inputs.person') }}</span>
            <select :value="workedEmploymentId" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-2 text-sm" data-testid="quick-simple-employment" :disabled="loading || workedPanel?.busy" @change="pickHoursPerson">
              <option v-for="row in rows" :key="row.employment_id" :value="row.employment_id">{{ row.full_name }} · {{ relationLabel(row) }} · {{ row.employment_code }}</option>
            </select>
          </label>
          <div class="flex flex-wrap items-center gap-1">
            <button type="button" :class="btnOutline('neutral')" :disabled="loading || workedPanel?.busy || hoursPosition <= 0" :aria-label="t('payroll.quick_inputs.hours_view.previous')" data-testid="quick-simple-previous" @click="moveHours(-1)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
            </button>
            <span class="px-2 text-sm tabular-nums text-neutral-600">{{ hoursPosition + 1 }} / {{ total }}</span>
            <button type="button" :class="btnOutline('neutral')" :disabled="loading || workedPanel?.busy || hoursPosition >= total - 1" :aria-label="t('payroll.quick_inputs.hours_view.next')" data-testid="quick-simple-next" @click="moveHours(1)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
            </button>
          </div>
        </div>
        <div v-if="activeWorkedRow && showConversion(activeWorkedRow)" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3" data-test="quick-simple-conversion">
          <span class="text-sm font-medium text-neutral-900">{{ activeWorkedRow.full_name }}</span>
          <button type="button" :class="btnFilled('primary')" :disabled="loading" data-test="quick-convert-imported-simple" @click="openConversion(activeWorkedRow)">
            {{ t('payroll.quick_inputs.conversion.title') }}
          </button>
        </div>
      </template>
      <template v-else>
        <details
          v-if="hasRowNotes"
          data-testid="quick-payroll-row-notes"
          class="group/notes border-b border-neutral-200 text-sm text-neutral-700"
        >
          <summary class="flex min-h-10 cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 hover:bg-neutral-50 focus-visible:outline-payroll-600 [&::-webkit-details-marker]:hidden">
            <svg class="h-4 w-4 shrink-0 text-payroll-700 group-open/notes:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
            <span class="font-medium text-neutral-900">{{ t('payroll.quick_inputs.row_notes') }}</span>
            <span v-if="surchargeNotes.count" class="rounded-full bg-warning-50 px-2 py-0.5 text-xs text-warning-800" data-testid="quick-surcharge-count">{{ t('payroll.quick_inputs.surcharges.notes_count', { count: surchargeNotes.count }, surchargeNotes.count) }}</span>
            <span v-if="missingIdentifierRows.length" class="rounded-full bg-warning-50 px-2 py-0.5 text-xs text-warning-800">{{ t('payroll.quick_inputs.missing_ids_count', { count: missingIdentifierRows.length }) }}</span>
          </summary>
          <div class="space-y-2 border-t border-neutral-100 px-4 py-3 text-xs">
            <details
              v-for="group in surchargeNotes.groups"
              :key="group.key"
              :data-testid="`quick-surcharge-note-${group.key}`"
              class="group/reason rounded-lg border border-neutral-200"
            >
              <summary class="flex min-h-9 cursor-pointer list-none flex-wrap items-center gap-x-2 gap-y-1 rounded-lg px-3 py-2 hover:bg-neutral-50 [&::-webkit-details-marker]:hidden">
                <svg class="h-3.5 w-3.5 shrink-0 text-payroll-700 group-open/reason:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
                <span class="font-semibold text-neutral-900">{{ t(`payroll.quick_inputs.surcharges.reasons.${group.key}`, group.action) }}</span>
                <span class="rounded-full bg-neutral-100 px-2 py-0.5 font-medium text-neutral-700">{{ t('payroll.quick_inputs.surcharges.relationship_count', { count: group.people.length }, group.people.length) }}</span>
                <span class="text-neutral-600">{{ group.kinds }}</span>
              </summary>
              <div class="space-y-2 border-t border-neutral-100 p-3">
                <p>{{ group.text }}</p>
                <ul class="max-h-48 divide-y divide-neutral-100 overflow-y-auto" :data-testid="`quick-surcharge-people-${group.key}`">
                  <li v-for="person in group.people" :key="person.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-1.5">
                    <div class="min-w-0">
                      <span class="font-medium text-neutral-900">{{ person.name }}</span>
                      <span v-if="person.number" class="ml-1.5 text-neutral-600">{{ person.number }}</span>
                      <span v-if="person.kinds" class="ml-1.5 text-neutral-600">{{ person.kinds }}</span>
                    </div>
                    <RouterLink v-if="person.to" :to="person.to" v-bind="quickRelatedLinkAttrs" :class="btnOutlineSm('primary')">
                      {{ group.action }}
                      <svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
                    </RouterLink>
                  </li>
                </ul>
              </div>
            </details>
          <p
            v-if="managedRowCount > 0"
            data-testid="quick-managed-summary"
            class="flex flex-wrap items-center gap-x-2 gap-y-1"
          >
            <svg class="h-4 w-4 shrink-0 text-warning-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
            <span>{{ t('payroll.quick_inputs.managed_summary', { count: managedRowCount }) }}</span>
            <RouterLink
              :to="managedInputsLink"
              v-bind="quickRelatedLinkAttrs"
              data-test="quick-managed-summary-link"
              class="whitespace-nowrap font-medium text-warning-800 underline decoration-dotted underline-offset-2 hover:text-warning-900"
            >
              {{ t('payroll.quick_inputs.managed_summary_link') }}
            </RouterLink>
          </p>
          <p
            v-if="missingIdentifierRows.length > 0"
            data-testid="quick-identifier-missing-summary"
            class="flex flex-wrap items-center gap-x-1.5 gap-y-1"
          >
            <svg class="h-4 w-4 shrink-0 text-warning-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.user" /></svg>
            <span class="font-medium text-warning-800">
              {{ t('payroll.quick_inputs.identifier_missing_summary', { count: missingIdentifierRows.length }) }}
            </span>
            <template v-for="(row, index) in missingIdentifierRows.slice(0, IDENTIFIER_SUMMARY_LIMIT)" :key="row.employment_id">
              <RouterLink
                :to="{ name: 'payroll-people', query: { person: String(row.employee_id) } }"
                :data-test="`quick-identifier-missing-link-${row.employment_id}`"
                class="underline decoration-dotted underline-offset-2 hover:text-warning-900"
              >{{ row.full_name }}</RouterLink><span v-if="index < Math.min(missingIdentifierRows.length, IDENTIFIER_SUMMARY_LIMIT) - 1" aria-hidden="true">,</span>
            </template>
            <span v-if="missingIdentifierRows.length > IDENTIFIER_SUMMARY_LIMIT">
              {{ t('payroll.quick_inputs.identifier_missing_more', { count: missingIdentifierRows.length - IDENTIFIER_SUMMARY_LIMIT }) }}
            </span>
          </p>
          <p v-if="hoursUnavailableCount > 0 && !wholeListClosed" data-testid="quick-hours-unavailable-note">
            {{ t('payroll.quick_inputs.hours_unavailable_note', { count: hoursUnavailableCount }) }}
            <span class="sr-only">. {{ t('payroll.quick_inputs.hours_unavailable') }}</span>
          </p>
          </div>
        </details>
        <div id="quick-surcharge-columns" data-layout="desktop" class="hidden overflow-x-auto lg:block">
          <table v-column-labels="tbl" class="min-w-[45rem] w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
            <thead class="sticky top-0 z-20 bg-neutral-50">
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th v-if="tbl.isVisible('person')" class="sticky left-0 z-30 w-52 min-w-52 bg-neutral-50 px-3 py-2" :aria-sort="sortState(listSort.key)">
                  <span class="block">{{ t('payroll.quick_inputs.person') }}</span>
                  <span class="mt-1 flex flex-wrap gap-x-2 gap-y-0.5 normal-case tracking-normal" data-testid="quick-sort">
                    <button
                      v-for="key in QUICK_SORT_KEYS"
                      :key="key"
                      type="button"
                      class="inline-flex items-center gap-0.5 rounded hover:text-neutral-800"
                      :class="listSort.key === key ? 'font-semibold text-neutral-800' : ''"
                      :aria-pressed="listSort.key === key"
                      :data-testid="`quick-sort-${key}`"
                      @click="sortBy(key)"
                    >
                      {{ t(`payroll.quick_inputs.sort.${key}`) }}
                      <span v-if="listSort.key === key" aria-hidden="true" class="text-[10px] text-primary-600 leading-none">{{ listSort.dir === 'asc' ? '▲' : '▼' }}</span>
                    </button>
                  </span>
                </th>
                <th v-if="showHours" class="px-2 py-2">{{ t('payroll.quick_inputs.hours_view.hours') }}</th>
                <th v-if="tbl.isVisible('income_amount')" class="px-2.5 py-2"><span class="block max-w-32">{{ t('payroll.quick_inputs.income_amount') }}</span></th>
                <th v-if="tbl.isVisible('overtime')" class="px-2.5 py-2">{{ t('payroll.quick_inputs.overtime') }}</th>
                <th v-if="tbl.isVisible('bonus_amount')" class="px-2.5 py-2"><span class="block max-w-28">{{ t('payroll.quick_inputs.bonus_amount') }}</span></th>
                <!--
                  Paragraf je druhý řádek hlavičky, ne pokračování názvu:
                  `whitespace-nowrap` ho drží pohromadě, aby se „§ 116"
                  nezlomilo mezi značku a číslo.
                -->
                <th
                  v-for="kind in visibleSurchargeKinds"
                  :key="kind"
                  class="px-2.5 py-2"
                  :data-testid="`quick-surcharge-head-${kind}`"
                >
                  <span class="block">{{ t(`payroll.quick_inputs.surcharges.kinds.${kind}`) }}</span>
                  <span class="block whitespace-nowrap font-normal normal-case text-neutral-500">
                    {{ t(`payroll.quick_inputs.surcharges.sections.${kind}`) }} · {{ t('payroll.quick_inputs.surcharges.hours_short') }}<template v-if="kind === 'difficult_environment'"> × {{ t('payroll.quick_inputs.surcharges.factors_short') }}</template>
                  </span>
                </th>
                <th
                  v-for="column in visibleComponentColumns"
                  :key="`component-${column.code}`"
                  class="px-2.5 py-2"
                  :data-testid="`quick-component-head-${column.code}`"
                >
                  <span class="block max-w-40 truncate" :title="column.name">{{ column.name }}</span>
                  <span class="block whitespace-nowrap font-normal normal-case text-neutral-500">
                    {{ column.code }}<template v-if="!column.editable_in_quick"> · {{ t('payroll.quick_inputs.columns_menu.summary_only') }}</template>
                  </span>
                </th>
                <!--
                  Věta „hrubé podklady před odvody" platí pro celý sloupec,
                  takže stojí v hlavičce. V každém řádku to bylo totéž N-krát.
                -->
                <th v-if="tbl.isVisible('gross_preview')" class="px-3 py-2 text-right">
                  <span class="block">{{ t('payroll.quick_inputs.gross_preview') }}</span>
                  <span class="ml-auto block max-w-36 font-normal normal-case text-neutral-500">
                    {{ t('payroll.quick_inputs.gross_preview_short_hint') }}
                  </span>
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <template v-for="row in rows" :key="row.employment_id">
              <tr :class="{ 'quick-locked-row': rowClosed(row) }">
                <td v-if="tbl.isVisible('person')" class="sticky left-0 z-10 w-52 min-w-52 bg-surface px-3 py-2">
                  <span class="block max-w-52 truncate font-semibold text-neutral-900" :title="row.full_name">{{ row.full_name }}</span>
                  <div class="mt-0.5 flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                    <span
                      v-if="showRelationBadge(row)"
                      :data-testid="`quick-relation-${row.employment_id}`"
                      :title="relationLabel(row)"
                      class="inline-flex max-w-full items-center rounded-full bg-payroll-50 px-1.5 text-[11px] font-medium text-payroll-700"
                    >
                      <template v-if="row.relation_type === 'dpp' || row.relation_type === 'dpc'">
                        <span class="sr-only">{{ relationLabel(row) }}</span>
                        <span aria-hidden="true">{{ t(`payroll.quick_inputs.relation_short.${row.relation_type}`) }}</span>
                      </template>
                      <span v-else class="truncate">{{ relationLabel(row) }}</span>
                    </span>
                    <span
                      v-if="row.effective_status !== 'active' || row.suspended_in_month"
                      :data-testid="`quick-status-${row.employment_id}`"
                      class="inline-flex whitespace-nowrap rounded-full bg-warning-50 px-1.5 text-[11px] font-medium text-warning-700"
                    >
                      {{ employmentStatusLabel(row) }}
                    </span>
                    <span
                      v-if="rowClosed(row) && !wholeListClosed"
                      :data-testid="`quick-closed-${row.employment_id}`"
                      class="inline-flex items-center gap-0.5 whitespace-nowrap rounded-full bg-neutral-100 px-1.5 text-[11px] font-medium text-neutral-700"
                    >
                      <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.lock" /></svg>
                      {{ t('payroll.quick_inputs.closed_run.badge') }}
                    </span>
                    <span v-if="personMeta(row)" class="max-w-52 truncate text-xs text-neutral-500" :title="personMeta(row)">{{ personMeta(row) }}</span>
                  </div>
                  <p v-for="blocker in personBlockers(row)" :key="blocker" class="mt-1 text-xs text-warning-700">
                    {{ blockerMessage(row, blocker) }}
                  </p>
                </td>
                <td v-if="showHours" class="px-2 py-2" :data-testid="`quick-hours-cell-${row.employment_id}`">
                  <PayrollWorkedHoursSummary v-if="row.worked_time && hasHourlyEvidence(row)" :value="row.worked_time" :read-only="!canWriteTime || historicalMonth || rowClosed(row)" :status="row.hours_status" :settlement-only="row.hourly_wage_preview?.settlement_only === true" compact :data-testid="`quick-worked-hours-${row.employment_id}`" @open="openWorkedHours(row, true)" />
                  <PayrollHourlyWagePreview v-else-if="row.hourly_wage_preview" :value="row.hourly_wage_preview" compact />
                  <span v-else class="text-neutral-400">—</span>
                </td>
                <td v-if="tbl.isVisible('income_amount')" class="px-2.5 py-2">
                  <p
                    v-if="incomeLabelDiffers(row)"
                    :data-testid="`quick-income-label-${row.employment_id}`"
                    :title="incomeLabel(row)"
                    class="mb-0.5 max-w-36 truncate text-xs font-medium text-neutral-600"
                  >
                    {{ incomeLabel(row) }}
                  </p>
                  <!--
                    Spravované pole je jen ke čtení a ikona vede tam, kde se
                    předpis mění. U firmy s pevnou měsíční mzdou je to stav
                    každý měsíc, takže cesta dál musí být přímo u hodnoty.
                  -->
                  <div class="flex items-center gap-1.5">
                    <span
                      v-if="row.base_managed_elsewhere"
                      :data-testid="`quick-base-readonly-${row.employment_id}`"
                      :class="[READONLY_VALUE_CLASS, 'w-28 quick-readonly-value']"
                    >{{ managedDisplay(row, 'base') }}</span>
                    <input
                      v-else
                      :data-testid="`quick-base-${row.employment_id}`"
                      v-model="row.baseAmount"
                      type="text"
                      inputmode="decimal"
                      autocomplete="off"
                      :aria-label="incomeLabel(row)"
                      :aria-invalid="baseError(row) !== null"
                      :aria-describedby="baseError(row) ? `quick-base-error-${row.employment_id}` : undefined"
                      :class="[fieldClass(baseError(row), true, true), 'w-28', baseSuggested(row) ? SUGGESTED_FIELD_CLASS : '']"
                      :disabled="loading || saving || !canWrite || rowClosed(row) || row.hourly_remuneration_in_period || !editable(row.inputs.base)"
                      @input="markDirty(row)"
                    >
                    <PayrollQuickFieldState
                      v-if="fieldState(row, 'base') && !(rowClosed(row) && fieldState(row, 'base') === 'locked')"
                      :data-testid="`quick-base-state-${row.employment_id}`"
                      :data-test="fieldManaged(row, 'base') ? `quick-base-managed-link-${row.employment_id}` : undefined"
                      :state="fieldState(row, 'base')!"
                      :message="fieldStateMessage(row, 'base')"
                      :to="fieldManaged(row, 'base') ? componentsLink(row) : null"
                      :link-hint="fieldManaged(row, 'base') ? t('payroll.quick_inputs.blockers.base_managed_elsewhere_link') : null"
                    />
                  </div>
                  <button v-if="showConversion(row)" type="button" :class="[btnOutlineSm('primary'), 'mt-1']" :disabled="loading || saving" :data-testid="`quick-convert-imported-${row.employment_id}`" @click="openConversion(row)">
                    {{ t('payroll.quick_inputs.conversion.title') }}
                  </button>
                  <p
                    v-if="baseSuggested(row)"
                    :data-testid="`quick-base-suggested-${row.employment_id}`"
                    class="mt-1 max-w-40 text-xs text-warning-700"
                  >
                    {{ t('payroll.quick_inputs.unsaved.cell') }}
                  </p>
                  <p
                    v-if="baseError(row)"
                    :id="`quick-base-error-${row.employment_id}`"
                    class="mt-1 max-w-40 text-xs text-danger-700"
                  >
                    {{ validationMessage(baseError(row)) }}
                  </p>
                  <p
                    v-if="serverError(row, 'base') || serverError(row, 'row')"
                    :data-testid="`quick-base-server-error-${row.employment_id}`"
                    class="mt-1 max-w-48 text-xs font-medium text-danger-700"
                  >
                    {{ serverError(row, 'base') ?? serverError(row, 'row') }}
                  </p>
                  <div v-if="unreducedBase(row) !== null" :data-testid="`quick-base-unreduced-${row.employment_id}`" class="mt-1 block max-w-48 text-xs text-warning-700">
                    {{ t('payroll.quick_inputs.base_unreduced', { hours: minutesToHours(row.base_proration!.replaced_minutes) }) }}
                    <button
                      v-if="canWrite && editable(row.inputs.base)"
                      type="button"
                      :class="[btnOutlineSm('warning'), 'mt-1']"
                      :disabled="loading || saving"
                      :data-testid="`quick-base-reduce-${row.employment_id}`"
                      @click="applyReducedBase(row, unreducedBase(row)!)"
                    >
                      {{ t('payroll.quick_inputs.base_unreduced_apply', { amount: formatMoney(unreducedBase(row)!) }) }}
                    </button>
                  </div>
                  <p
                    v-else-if="prorationHint(row)"
                    :data-testid="`quick-base-proration-${row.employment_id}`"
                    class="mt-1 max-w-48 text-xs text-neutral-600"
                  >
                    {{ prorationHint(row) }}
                  </p>
                </td>
                <td v-if="tbl.isVisible('overtime')" class="px-2.5 py-2">
                  <!--
                    U vztahu bez hodinového přesčasu (DPP, DPČ, funkce…) jde
                    o jinou věc než přesčas, takže popisek nese jen tenhle řádek.
                  -->
                  <p
                    v-if="!row.overtime_hours_relation_supported"
                    :title="t('payroll.quick_inputs.amount_only_relation_hint')"
                    class="mb-0.5 text-xs font-medium text-neutral-600"
                  >
                    {{ additionalIncomeLabel(row) }}<span class="sr-only"> ({{ t('payroll.quick_inputs.amount_only_relation_hint') }})</span>
                  </p>
                  <div class="flex items-center gap-1.5">
                    <span
                      v-if="row.overtime_managed_elsewhere"
                      :data-testid="`quick-overtime-readonly-${row.employment_id}`"
                      :class="[READONLY_VALUE_CLASS, 'w-28 quick-readonly-value']"
                    >{{ managedDisplay(row, 'overtime') }}</span>
                    <template v-else>
                      <!--
                        Režim zůstává u řádku: přepnout ho za celý sloupec by
                        měnilo ukládaná data i u řádků, na které uživatel
                        nesáhl (uložená částka by se změnila na prázdné hodiny).
                        Proč nejdou hodiny, říká hlavička sloupce.
                      -->
                      <div
                        v-if="row.overtime_hours_relation_supported && !rowClosed(row)"
                        class="inline-flex shrink-0 divide-x divide-neutral-300 overflow-hidden rounded-md border border-neutral-300"
                        role="group"
                        :aria-label="t('payroll.quick_inputs.overtime_mode')"
                      >
                        <button
                          :data-testid="`overtime-mode-hours-${row.employment_id}`"
                          type="button"
                          :class="modeSegmentClass(row.overtime_mode === 'hours')"
                          :aria-pressed="row.overtime_mode === 'hours'"
                          :aria-label="t('payroll.quick_inputs.hours')"
                          :title="row.overtime_hours_available ? t('payroll.quick_inputs.hours') : t('payroll.quick_inputs.hours_unavailable')"
                          :disabled="loading || saving || !canWrite || !row.overtime_hours_available || !editable(overtimeInput(row))"
                          @click="setOvertimeMode(row, 'hours')"
                        >{{ t('payroll.quick_inputs.mode_hours_short') }}</button>
                        <button
                          :data-testid="`overtime-mode-amount-${row.employment_id}`"
                          type="button"
                          :class="modeSegmentClass(row.overtime_mode === 'amount')"
                          :aria-pressed="row.overtime_mode === 'amount'"
                          :aria-label="t('payroll.quick_inputs.total_amount')"
                          :title="t('payroll.quick_inputs.total_amount')"
                          :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(overtimeInput(row))"
                          @click="setOvertimeMode(row, 'amount')"
                        >{{ t('payroll.quick_inputs.mode_amount_short') }}</button>
                      </div>
                      <input
                        v-if="row.overtime_hours_relation_supported && row.overtime_mode === 'hours'"
                        v-model="row.overtimeHours"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        :aria-label="t('payroll.quick_inputs.overtime_hours')"
                        :aria-invalid="overtimeError(row) !== null"
                        :aria-describedby="overtimeError(row) ? `quick-overtime-error-${row.employment_id}` : undefined"
                        :class="[fieldClass(overtimeError(row), true, true), 'w-24']"
                        :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(overtimeInput(row))"
                        @input="markDirty(row)"
                      >
                      <input
                        v-else
                        v-model="row.overtimeAmount"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        :aria-label="additionalIncomeLabel(row)"
                        :aria-invalid="overtimeError(row) !== null"
                        :aria-describedby="overtimeError(row) ? `quick-overtime-error-${row.employment_id}` : undefined"
                        :class="[fieldClass(overtimeError(row), true, true), row.overtime_hours_relation_supported ? 'w-24' : 'w-28']"
                        :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(overtimeInput(row))"
                        @input="markDirty(row)"
                      >
                      <span v-if="rowClosed(row) && row.overtime_hours_relation_supported" class="shrink-0 text-xs text-neutral-500">
                        {{ t(row.overtime_mode === 'hours' ? 'payroll.quick_inputs.mode_hours_short' : 'payroll.quick_inputs.mode_amount_short') }}
                      </span>
                    </template>
                    <PayrollQuickFieldState
                      v-if="fieldState(row, 'overtime') && !(rowClosed(row) && fieldState(row, 'overtime') === 'locked')"
                      :data-testid="`quick-overtime-state-${row.employment_id}`"
                      :data-test="fieldManaged(row, 'overtime') ? `quick-overtime-managed-link-${row.employment_id}` : undefined"
                      :state="fieldState(row, 'overtime')!"
                      :message="fieldStateMessage(row, 'overtime')"
                      :to="fieldManaged(row, 'overtime') ? componentsLink(row) : null"
                      :link-hint="fieldManaged(row, 'overtime') ? t('payroll.quick_inputs.blockers.base_managed_elsewhere_link') : null"
                    />
                  </div>
                  <p
                    v-if="overtimeError(row)"
                    :id="`quick-overtime-error-${row.employment_id}`"
                    class="mt-1 max-w-56 text-xs text-danger-700"
                  >
                    {{ validationMessage(overtimeError(row)) }}
                  </p>
                  <p v-if="!row.overtime_managed_elsewhere && row.overtime_hours_relation_supported && row.overtime_mode === 'hours' && row.overtime_hourly_rate_minor" class="mt-0.5 text-xs text-neutral-500">
                    {{ t('payroll.quick_inputs.rate_hint', { rate: formatMoney(row.overtime_hourly_rate_minor) }) }}
                  </p>
                  <p
                    v-if="serverError(row, 'overtime')"
                    :data-testid="`quick-overtime-server-error-${row.employment_id}`"
                    class="mt-1 max-w-56 text-xs font-medium text-danger-700"
                  >
                    {{ serverError(row, 'overtime') }}
                  </p>
                  <p
                    v-if="overtimeSplit(row)"
                    :data-testid="`quick-overtime-split-${row.employment_id}`"
                    class="mt-1 max-w-56 text-xs text-neutral-500"
                  >
                    {{ t('payroll.quick_inputs.overtime_split', {
                      wage: formatMoney(overtimeSplit(row)!.wage),
                      premium: formatMoney(overtimeSplit(row)!.premium),
                    }) }}
                  </p>
                </td>
                <td v-if="tbl.isVisible('bonus_amount')" class="px-2.5 py-2">
                  <div class="flex items-center gap-1.5">
                    <span
                      v-if="row.bonus_managed_elsewhere"
                      :data-testid="`quick-bonus-readonly-${row.employment_id}`"
                      :class="[READONLY_VALUE_CLASS, 'w-28 quick-readonly-value']"
                    >{{ managedDisplay(row, 'bonus') }}</span>
                    <input
                      v-else
                      v-model="row.bonusAmount"
                      type="text"
                      inputmode="decimal"
                      autocomplete="off"
                      :data-testid="`quick-bonus-${row.employment_id}`"
                      :aria-label="t('payroll.quick_inputs.bonus_amount')"
                      :aria-invalid="bonusError(row) !== null"
                      :aria-describedby="bonusError(row) ? `quick-bonus-error-${row.employment_id}` : undefined"
                      :class="[fieldClass(bonusError(row), true, true), 'w-28']"
                      :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(row.inputs.bonus)"
                      @input="markDirty(row)"
                    >
                    <PayrollQuickFieldState
                      v-if="fieldState(row, 'bonus') && !(rowClosed(row) && fieldState(row, 'bonus') === 'locked')"
                      :data-testid="`quick-bonus-state-${row.employment_id}`"
                      :data-test="fieldManaged(row, 'bonus') ? `quick-bonus-managed-link-${row.employment_id}` : undefined"
                      :state="fieldState(row, 'bonus')!"
                      :message="fieldStateMessage(row, 'bonus')"
                      :to="fieldManaged(row, 'bonus') ? componentsLink(row) : null"
                      :link-hint="fieldManaged(row, 'bonus') ? t('payroll.quick_inputs.blockers.base_managed_elsewhere_link') : null"
                    />
                  </div>
                  <p
                    v-if="bonusError(row)"
                    :id="`quick-bonus-error-${row.employment_id}`"
                    class="mt-1 max-w-40 text-xs text-danger-700"
                  >
                    {{ validationMessage(bonusError(row)) }}
                  </p>
                  <p
                    v-if="serverError(row, 'bonus')"
                    :data-testid="`quick-bonus-server-error-${row.employment_id}`"
                    class="mt-1 max-w-48 text-xs font-medium text-danger-700"
                  >
                    {{ serverError(row, 'bonus') }}
                  </p>
                </td>
                <td
                  v-for="kind in visibleSurchargeKinds"
                  :key="kind"
                  class="px-2.5 py-2"
                >
                  <!--
                    Hodiny a počet vlivů jsou dvojice vedle sebe. Co které pole
                    znamená, říká hlavička sloupce; popisek nad polem v každém
                    řádku byl tentýž text N-krát. Pole mají `aria-label`.
                  -->
                  <div class="flex items-center gap-1.5">
                    <label class="block">
                      <input
                        :data-testid="`quick-surcharge-${kind}-${row.employment_id}`"
                        v-model="row.surchargeHours[kind]"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        :aria-label="t('payroll.quick_inputs.surcharges.hours_label', {
                          kind: t(`payroll.quick_inputs.surcharges.kinds.${kind}`),
                        })"
                        :aria-invalid="surchargeHoursError(row, kind) !== null"
                        :aria-describedby="surchargeUnavailableKey(row, kind) ? `quick-surcharge-reason-${kind}-${row.employment_id}` : undefined"
                        :placeholder="rowClosed(row) ? '—' : surchargePlaceholder(row, kind)"
                        :title="surchargeUnavailableText(row, kind) || undefined"
                        :class="[fieldClass(surchargeHoursError(row, kind), true, true), 'w-24 placeholder:text-xs placeholder:text-neutral-400']"
                        :disabled="loading || saving || !canWrite || !surchargeEditable(row, kind)"
                        @input="markDirty(row)"
                      >
                    </label>
                    <!--
                      § 117 přiznává příplatek ZA KAŽDÝ ztěžující vliv, takže
                      počet vlivů je součást zadání, ne detail.
                    -->
                    <label v-if="surchargeState(row, kind)?.requires_factors && (!rowClosed(row) || row.surchargeFactors[kind])" class="flex items-center gap-1">
                      <span class="text-xs text-neutral-400" aria-hidden="true">×</span>
                      <input
                        :data-testid="`quick-surcharge-factors-${kind}-${row.employment_id}`"
                        v-model="row.surchargeFactors[kind]"
                        type="text"
                        inputmode="numeric"
                        autocomplete="off"
                        :aria-label="t('payroll.quick_inputs.surcharges.factors')"
                        :aria-invalid="surchargeFactorsError(row, kind) !== null"
                        :class="[fieldClass(surchargeFactorsError(row, kind), true, true), 'w-11']"
                        :disabled="loading || saving || !canWrite || !surchargeEditable(row, kind)"
                        @input="markDirty(row)"
                      >
                    </label>
                  </div>
                  <p
                    v-if="surchargeHoursError(row, kind) || surchargeFactorsError(row, kind)"
                    class="mt-1 max-w-40 text-xs text-danger-700"
                  >
                    {{ validationMessage(surchargeHoursError(row, kind)
                      ?? surchargeFactorsError(row, kind)) }}
                  </p>
                  <!-- Dopočtená částka u pole: účetní musí vidět, co z hodin vyjde. -->
                  <p
                    v-else-if="surchargePreview(row, kind)"
                    :data-testid="`quick-surcharge-preview-${kind}-${row.employment_id}`"
                    class="mt-1 text-xs font-medium tabular-nums text-payroll-700"
                  >
                    {{ formatMoney(surchargePreview(row, kind)) }}
                  </p>
                  <p
                    v-if="serverError(row, `surcharge_${kind}`)"
                    :data-testid="`quick-surcharge-server-error-${kind}-${row.employment_id}`"
                    class="mt-1 max-w-48 text-xs font-medium text-danger-700"
                  >
                    {{ serverError(row, `surcharge_${kind}`) }}
                  </p>
                  <!--
                    Nedostupné pole nemá pod sebou žádnou značku: placeholder
                    „Nedostupné" stačí a důvod je v `title` pole a tady pro
                    odečítače. Společný důvod sloupce stojí jednou nad tabulkou.
                  -->
                  <span
                    v-if="surchargeUnavailableKey(row, kind)"
                    :id="`quick-surcharge-reason-${kind}-${row.employment_id}`"
                    :data-testid="`quick-surcharge-blocked-${kind}-${row.employment_id}`"
                    class="sr-only"
                  >{{ surchargeUnavailableText(row, kind) }}</span>
                </td>
                <!--
                  Buňka složky: částka + ikona zdroje. Hodnota z importu se
                  upravuje ručním přepisem (import zůstane jako doklad), přepis
                  jde vrátit. Co s buňkou jde, rozhoduje server (`mode`).
                -->
                <td
                  v-for="column in visibleComponentColumns"
                  :key="`component-${column.code}`"
                  class="px-2.5 py-2"
                >
                  <div class="flex items-center gap-1.5">
                    <input
                      v-if="componentEditable(row, column)"
                      v-model="row.componentAmounts[column.code]"
                      :data-testid="`quick-component-${column.code}-${row.employment_id}`"
                      type="text"
                      inputmode="decimal"
                      autocomplete="off"
                      :aria-label="t('payroll.quick_inputs.component_cell.label', { name: column.name })"
                      :aria-invalid="componentError(row, column) !== null"
                      :title="componentSourceTitle(row, column) || undefined"
                      :class="[
                        fieldClass(componentError(row, column) === null ? null : 'amount_format', true, true),
                        'w-28',
                        row.componentRevert[column.code] ? 'text-neutral-400 line-through' : '',
                      ]"
                      :disabled="loading || saving"
                      @input="onComponentInput(row, column.code)"
                    >
                    <span
                      v-else
                      :data-testid="`quick-component-readonly-${column.code}-${row.employment_id}`"
                      :title="componentSourceTitle(row, column) || undefined"
                      :class="[READONLY_VALUE_CLASS, 'w-28 quick-readonly-value']"
                    >{{ componentDisplay(row, column.code) }}</span>
                    <span
                      v-if="componentSourceIcon(row, column.code)"
                      :data-testid="`quick-component-source-${column.code}-${row.employment_id}`"
                      :data-source="componentCell(row, column.code)?.mode"
                      :title="componentSourceTitle(row, column)"
                      class="inline-flex shrink-0"
                      :class="componentCell(row, column.code)?.mode === 'override' ? 'text-warning-700' : 'text-neutral-400'"
                    >
                      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="componentSourceIcon(row, column.code)!" /></svg>
                      <span class="sr-only">{{ componentSourceTitle(row, column) }}</span>
                    </span>
                    <button
                      v-if="componentRevertable(row, column)"
                      type="button"
                      :data-testid="`quick-component-revert-${column.code}-${row.employment_id}`"
                      class="inline-flex h-8 w-8 shrink-0 cursor-pointer items-center justify-center rounded-md border border-warning-300 bg-surface text-warning-700 hover:bg-warning-50 disabled:cursor-not-allowed disabled:opacity-50"
                      :title="t('payroll.quick_inputs.component_cell.revert')"
                      :aria-label="t('payroll.quick_inputs.component_cell.revert')"
                      :disabled="loading || saving"
                      @click="requestRevert(row, column.code)"
                    >
                      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
                    </button>
                  </div>
                  <p
                    v-if="row.componentRevert[column.code]"
                    :data-testid="`quick-component-revert-pending-${column.code}-${row.employment_id}`"
                    class="mt-1 max-w-48 text-xs text-warning-700"
                  >
                    {{ t('payroll.quick_inputs.component_cell.revert_pending', {
                      value: formatMoney(componentCell(row, column.code)?.override_of?.amount_minor ?? 0),
                    }) }}
                    <button
                      type="button"
                      class="cursor-pointer font-medium underline decoration-dotted underline-offset-2"
                      @click="cancelRevert(row, column.code)"
                    >{{ t('payroll.quick_inputs.component_cell.revert_cancel') }}</button>
                  </p>
                  <p v-if="componentError(row, column)" class="mt-1 max-w-48 text-xs text-danger-700">
                    {{ componentErrorMessage(componentError(row, column)) }}
                  </p>
                  <p
                    v-if="serverError(row, `component:${column.code}`)"
                    :data-testid="`quick-component-server-error-${column.code}-${row.employment_id}`"
                    class="mt-1 max-w-48 text-xs font-medium text-danger-700"
                  >
                    {{ serverError(row, `component:${column.code}`) }}
                  </p>
                </td>
                <td v-if="tbl.isVisible('gross_preview')" class="px-3 py-2 text-right">
                  <p class="font-semibold tabular-nums text-neutral-900" :data-testid="`quick-gross-${row.employment_id}`">{{ formatMoney(grossPreview(row) + hourlyGrossAddition(row)) }}</p>
                  <p v-if="hourlyGrossAddition(row) > 0" class="mt-1 text-xs text-neutral-500" :data-testid="`quick-gross-hourly-${row.employment_id}`">
                    {{ t('payroll.hourly_preview.includes_preview', { amount: formatMoney(hourlyGrossAddition(row)) }) }}
                  </p>
                  <p v-else-if="hasHourlyEvidence(row)" class="mt-1 text-xs text-neutral-500">{{ t('payroll.hourly_preview.inputs_only') }}</p>
                  <p v-if="row.other_amount_minor" class="mt-1 text-xs text-neutral-500">
                    {{ t('payroll.quick_inputs.other_inputs', { amount: formatMoney(row.other_amount_minor) }) }}
                  </p>
                  <p v-if="row.non_monetary_amount_minor" class="mt-1 text-xs text-neutral-500">
                    {{ t('payroll.quick_inputs.non_monetary_inputs', { amount: formatMoney(row.non_monetary_amount_minor) }) }}
                  </p>
                  <p v-if="row.excluded_from_gross_amount_minor" class="mt-1 text-xs text-neutral-500">
                    {{ t('payroll.quick_inputs.excluded_inputs', { amount: formatMoney(row.excluded_from_gross_amount_minor) }) }}
                  </p>
                </td>
              </tr>
              </template>
            </tbody>
            <!--
              Součet za CELÉ období (server), posunutý o rozepsané změny ze
              všech stránek — kontrolní součet proti podkladu.
            -->
            <tfoot
              v-if="totalsView"
              data-testid="quick-totals-row"
              class="sticky bottom-0 z-20 bg-neutral-50 text-sm font-semibold text-neutral-900 shadow-[0_-1px_0_0_rgba(0,0,0,0.08)]"
            >
              <tr>
                <td v-if="tbl.isVisible('person')" class="sticky left-0 z-30 w-52 min-w-52 whitespace-nowrap bg-neutral-50 px-3 py-2">
                  <span :title="t(effectiveHoursFilter === 'all' ? 'payroll.quick_inputs.totals.hint' : 'payroll.quick_inputs.hours_view.filtered_total_hint', { count: totalsView.rows })">{{ t(effectiveHoursFilter === 'all' ? 'payroll.quick_inputs.totals.label' : 'payroll.quick_inputs.hours_view.filtered_total') }}</span>
                </td>
                <td v-if="showHours"></td>
                <td v-if="tbl.isVisible('income_amount')" data-testid="quick-total-base" class="whitespace-nowrap px-2.5 py-2 text-right tabular-nums">{{ formatMoney(totalsView.base) }}</td>
                <td v-if="tbl.isVisible('overtime')" data-testid="quick-total-overtime" class="whitespace-nowrap px-2.5 py-2 text-right tabular-nums">{{ formatMoney(totalsView.overtime) }}</td>
                <td v-if="tbl.isVisible('bonus_amount')" data-testid="quick-total-bonus" class="whitespace-nowrap px-2.5 py-2 text-right tabular-nums">{{ formatMoney(totalsView.bonus) }}</td>
                <td
                  v-for="kind in visibleSurchargeKinds"
                  :key="`total-${kind}`"
                  :data-testid="`quick-total-surcharge-${kind}`"
                  class="whitespace-nowrap px-2.5 py-2 text-right tabular-nums"
                >{{ formatMoney(totalsView.surcharges[kind]) }}</td>
                <td
                  v-for="column in visibleComponentColumns"
                  :key="`total-${column.code}`"
                  :data-testid="`quick-total-component-${column.code}`"
                  class="whitespace-nowrap px-2.5 py-2 text-right tabular-nums"
                >{{ formatMoney(totalsView.components[column.code] ?? 0) }}</td>
                <td v-if="tbl.isVisible('gross_preview')" data-testid="quick-total-gross" class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ formatMoney(totalsView.gross) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
        <p v-if="totalsView" class="hidden border-t border-neutral-200 px-3 py-1.5 text-xs text-neutral-500 lg:block">
          {{ t(effectiveHoursFilter === 'all' ? 'payroll.quick_inputs.totals.hint' : 'payroll.quick_inputs.hours_view.filtered_total_hint', { count: totalsView.rows }) }}
        </p>

        <div data-layout="mobile" class="space-y-4 p-4 lg:hidden">
          <article v-for="row in rows" :key="row.employment_id" class="rounded-xl border border-neutral-200 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div>
                <h2 class="font-semibold text-neutral-900">{{ row.full_name }}</h2>
                <p v-if="personMeta(row)" class="text-xs text-neutral-500">{{ personMeta(row) }}</p>
                <div
                  v-if="showRelationBadge(row) || row.effective_status !== 'active' || row.suspended_in_month"
                  class="mt-1 flex flex-wrap gap-1"
                >
                  <span
                    v-if="showRelationBadge(row)"
                    :data-testid="`quick-relation-mobile-${row.employment_id}`"
                    class="inline-flex rounded-full bg-payroll-50 px-2 py-0.5 text-xs font-medium text-payroll-700"
                  >
                    {{ relationLabel(row) }}
                  </span>
                  <span
                    v-if="row.effective_status !== 'active' || row.suspended_in_month"
                    class="inline-flex rounded-full bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-700"
                  >
                    {{ employmentStatusLabel(row) }}
                  </span>
                </div>
              </div>
              <div class="text-right">
                <strong class="text-payroll-700">{{ formatMoney(grossPreview(row)) }}</strong>
                <p v-if="hasHourlyEvidence(row)" class="mt-1 text-xs text-neutral-500">{{ t('payroll.hourly_preview.inputs_only') }}</p>
                <p v-if="row.other_amount_minor" class="mt-1 text-xs text-neutral-500">
                  {{ t('payroll.quick_inputs.other_inputs', { amount: formatMoney(row.other_amount_minor) }) }}
                </p>
                <p v-if="row.non_monetary_amount_minor" class="mt-1 text-xs text-neutral-500">
                  {{ t('payroll.quick_inputs.non_monetary_inputs', { amount: formatMoney(row.non_monetary_amount_minor) }) }}
                </p>
                <p v-if="row.excluded_from_gross_amount_minor" class="mt-1 text-xs text-neutral-500">
                  {{ t('payroll.quick_inputs.excluded_inputs', { amount: formatMoney(row.excluded_from_gross_amount_minor) }) }}
                </p>
              </div>
            </div>
            <div v-if="hasHourlyRow(row)" class="mt-2 space-y-2 rounded-lg border border-neutral-200 bg-neutral-50/60 p-2" :data-testid="`quick-hourly-card-${row.employment_id}`">
              <PayrollWorkedHoursSummary v-if="row.worked_time && hasHourlyEvidence(row)" :value="row.worked_time" :read-only="!canWriteTime || historicalMonth || rowClosed(row)" :settlement-only="row.hourly_wage_preview?.settlement_only === true" compact :status="row.hours_status" :data-testid="`quick-worked-hours-mobile-${row.employment_id}`" @open="openWorkedHours(row, true)" />
              <PayrollHourlyWagePreview v-if="row.hourly_wage_preview && !row.worked_time" :value="row.hourly_wage_preview" compact />
            </div>
            <p v-for="blocker in personBlockers(row)" :key="blocker" class="mt-2 text-xs text-warning-700">
              {{ blockerMessage(row, blocker) }}
            </p>
            <!--
              Na mobilu `title` nejde vyvolat, takže stav pole nese vedle ikony
              krátký štítek. Spravované pole je odkaz tam, kde se předpis mění.
            -->
            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <div class="mb-1 flex items-center justify-between gap-2">
                  <span
                    :id="`quick-income-label-mobile-${row.employment_id}`"
                    :data-testid="`quick-income-label-mobile-${row.employment_id}`"
                    class="text-xs font-medium text-neutral-600"
                  >
                    {{ incomeLabel(row) }}
                  </span>
                  <PayrollQuickFieldState
                    v-if="fieldState(row, 'base')"
                    :data-test="fieldManaged(row, 'base') ? `quick-base-managed-link-mobile-${row.employment_id}` : undefined"
                    :state="fieldState(row, 'base')!"
                    :message="fieldStateMessage(row, 'base')"
                    :label="fieldStateShort(row, 'base')"
                    :to="fieldManaged(row, 'base') ? componentsLink(row) : null"
                    :link-hint="fieldManaged(row, 'base') ? t('payroll.quick_inputs.blockers.base_managed_elsewhere_link') : null"
                  />
                </div>
                <span
                  v-if="row.base_managed_elsewhere"
                  :class="[READONLY_VALUE_CLASS, 'h-10 w-full']"
                >{{ managedDisplay(row, 'base') }}</span>
                <input
                  v-else
                  :data-testid="`quick-base-mobile-${row.employment_id}`"
                  v-model="row.baseAmount"
                  type="text"
                  inputmode="decimal"
                  autocomplete="off"
                  :aria-labelledby="`quick-income-label-mobile-${row.employment_id}`"
                  :aria-invalid="baseError(row) !== null"
                  :class="[fieldClass(baseError(row)), 'w-full', baseSuggested(row) ? SUGGESTED_FIELD_CLASS : '']"
                  :disabled="loading || saving || !canWrite || rowClosed(row) || row.hourly_remuneration_in_period || !editable(row.inputs.base)"
                  @input="markDirty(row)"
                >
                <button v-if="showConversion(row)" type="button" :class="[btnOutlineSm('primary'), 'mt-1']" :disabled="loading || saving" :data-testid="`quick-convert-imported-mobile-${row.employment_id}`" @click="openConversion(row)">
                  {{ t('payroll.quick_inputs.conversion.title') }}
                </button>
                <span v-if="baseSuggested(row)" class="mt-1 block text-xs text-warning-700">
                  {{ t('payroll.quick_inputs.unsaved.cell') }}
                </span>
                <span v-if="baseError(row)" class="mt-1 block text-xs text-danger-700">
                  {{ validationMessage(baseError(row)) }}
                </span>
                <span v-if="serverError(row, 'base') || serverError(row, 'row')" class="mt-1 block text-xs font-medium text-danger-700">
                  {{ serverError(row, 'base') ?? serverError(row, 'row') }}
                </span>
                <div v-if="unreducedBase(row) !== null" :data-testid="`quick-base-unreduced-mobile-${row.employment_id}`" class="mt-1 block text-xs text-warning-700">
                  {{ t('payroll.quick_inputs.base_unreduced', { hours: minutesToHours(row.base_proration!.replaced_minutes) }) }}
                  <button
                    v-if="canWrite && editable(row.inputs.base)"
                    type="button"
                    :class="[btnOutlineSm('warning'), 'mt-1']"
                    :disabled="loading || saving"
                    :data-testid="`quick-base-reduce-mobile-${row.employment_id}`"
                    @click="applyReducedBase(row, unreducedBase(row)!)"
                  >
                    {{ t('payroll.quick_inputs.base_unreduced_apply', { amount: formatMoney(unreducedBase(row)!) }) }}
                  </button>
                </div>
                <span
                  v-else-if="prorationHint(row)"
                  :data-testid="`quick-base-proration-mobile-${row.employment_id}`"
                  class="mt-1 block text-xs text-neutral-600"
                >
                  {{ prorationHint(row) }}
                </span>
              </div>
              <div>
                <div class="mb-1 flex items-center justify-between gap-2">
                  <span :id="`quick-bonus-label-mobile-${row.employment_id}`" class="text-xs font-medium text-neutral-600">{{ t('payroll.quick_inputs.bonus_amount') }}</span>
                  <PayrollQuickFieldState
                    v-if="fieldState(row, 'bonus')"
                    :state="fieldState(row, 'bonus')!"
                    :message="fieldStateMessage(row, 'bonus')"
                    :label="fieldStateShort(row, 'bonus')"
                    :to="fieldManaged(row, 'bonus') ? componentsLink(row) : null"
                    :link-hint="fieldManaged(row, 'bonus') ? t('payroll.quick_inputs.blockers.base_managed_elsewhere_link') : null"
                  />
                </div>
                <span
                  v-if="row.bonus_managed_elsewhere"
                  :class="[READONLY_VALUE_CLASS, 'h-10 w-full']"
                >{{ managedDisplay(row, 'bonus') }}</span>
                <input
                  v-else
                  v-model="row.bonusAmount"
                  type="text"
                  inputmode="decimal"
                  autocomplete="off"
                  :aria-labelledby="`quick-bonus-label-mobile-${row.employment_id}`"
                  :aria-invalid="bonusError(row) !== null"
                  :class="[fieldClass(bonusError(row)), 'w-full']"
                  :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(row.inputs.bonus)"
                  @input="markDirty(row)"
                >
                <span v-if="bonusError(row)" class="mt-1 block text-xs text-danger-700">
                  {{ validationMessage(bonusError(row)) }}
                </span>
                <span v-if="serverError(row, 'bonus')" class="mt-1 block text-xs font-medium text-danger-700">
                  {{ serverError(row, 'bonus') }}
                </span>
              </div>
              <div class="sm:col-span-2">
                <div class="mb-1 flex items-center justify-between gap-2">
                  <span class="text-xs font-medium text-neutral-600">{{ additionalIncomeLabel(row) }}</span>
                  <PayrollQuickFieldState
                    v-if="fieldState(row, 'overtime')"
                    :state="fieldState(row, 'overtime')!"
                    :message="fieldStateMessage(row, 'overtime')"
                    :label="fieldStateShort(row, 'overtime')"
                    :to="fieldManaged(row, 'overtime') ? componentsLink(row) : null"
                    :link-hint="fieldManaged(row, 'overtime') ? t('payroll.quick_inputs.blockers.base_managed_elsewhere_link') : null"
                  />
                </div>
                <span
                  v-if="row.overtime_managed_elsewhere"
                  :class="[READONLY_VALUE_CLASS, 'h-10 w-full']"
                >{{ managedDisplay(row, 'overtime') }}</span>
                <div v-else class="flex flex-wrap gap-2" role="group" :aria-label="t('payroll.quick_inputs.overtime_mode')">
                  <template v-if="row.overtime_hours_relation_supported">
                    <button type="button" class="cursor-pointer"
  :class="modeButtonClass(row.overtime_mode === 'hours')" :aria-pressed="row.overtime_mode === 'hours'" :disabled="loading || saving || !canWrite || !row.overtime_hours_available || !editable(overtimeInput(row))" @click="setOvertimeMode(row, 'hours')">{{ t('payroll.quick_inputs.hours') }}</button>
                    <button type="button" class="cursor-pointer"
  :class="modeButtonClass(row.overtime_mode === 'amount')" :aria-pressed="row.overtime_mode === 'amount'" :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(overtimeInput(row))" @click="setOvertimeMode(row, 'amount')">{{ t('payroll.quick_inputs.total_amount') }}</button>
                  </template>
                  <input
                    v-if="row.overtime_hours_relation_supported && row.overtime_mode === 'hours'"
                    v-model="row.overtimeHours"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    :aria-label="t('payroll.quick_inputs.overtime_hours')"
                    :aria-invalid="overtimeError(row) !== null"
                    :class="[fieldClass(overtimeError(row)), 'min-w-0 flex-1']"
                    :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(overtimeInput(row))"
                    @input="markDirty(row)"
                  >
                  <input
                    v-else
                    v-model="row.overtimeAmount"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    :aria-label="additionalIncomeLabel(row)"
                    :aria-invalid="overtimeError(row) !== null"
                    :class="[fieldClass(overtimeError(row)), 'min-w-0 flex-1']"
                    :disabled="loading || saving || !canWrite || rowClosed(row) || !editable(overtimeInput(row))"
                    @input="markDirty(row)"
                  >
                </div>
                <p v-if="overtimeError(row)" class="mt-1 text-xs text-danger-700">
                  {{ validationMessage(overtimeError(row)) }}
                </p>
                <p v-if="serverError(row, 'overtime')" class="mt-1 text-xs font-medium text-danger-700">
                  {{ serverError(row, 'overtime') }}
                </p>
                <p v-else-if="!row.overtime_managed_elsewhere && row.overtime_mode === 'hours' && row.overtime_hourly_rate_minor" class="mt-1 text-xs text-neutral-500">
                  {{ t('payroll.quick_inputs.rate_hint', { rate: formatMoney(row.overtime_hourly_rate_minor) }) }}
                </p>
                <p v-if="!row.overtime_hours_relation_supported" class="mt-1 text-xs text-neutral-500">{{ t('payroll.quick_inputs.amount_only_relation_hint') }}</p>
                <p
                  v-if="overtimeSplit(row)"
                  :data-testid="`quick-overtime-split-mobile-${row.employment_id}`"
                  class="mt-1 text-xs text-neutral-500"
                >
                  {{ t('payroll.quick_inputs.overtime_split', {
                    wage: formatMoney(overtimeSplit(row)!.wage),
                    premium: formatMoney(overtimeSplit(row)!.premium),
                  }) }}
                </p>
              </div>
              <!--
                Na mobilu jsou příplatky PODSEKCÍ karty, ne dalšími sloupci.
                Čtyři sloupce navíc by tabulku poslaly do vodorovného scrollu
                a v něm se vyplňují mzdy mizerně; svislý seznam v kartě je
                stejná informace bez posouvání.
              -->
              <fieldset
                v-if="surchargesVisible"
                class="sm:col-span-2 rounded-lg border border-neutral-200 p-3"
                data-testid="quick-surcharges-mobile"
              >
                <legend class="px-1 text-xs font-medium text-neutral-600">
                  {{ t('payroll.quick_inputs.surcharges.toggle') }}
                </legend>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <label v-for="kind in visibleSurchargeKinds" :key="kind" class="block">
                    <span class="mb-1 block text-xs font-medium text-neutral-600">
                      {{ t(`payroll.quick_inputs.surcharges.kinds.${kind}`) }}
                      <span class="text-neutral-400">{{ t(`payroll.quick_inputs.surcharges.sections.${kind}`) }}</span>
                    </span>
                    <input
                      :data-testid="`quick-surcharge-mobile-${kind}-${row.employment_id}`"
                      v-model="row.surchargeHours[kind]"
                      type="text"
                      inputmode="decimal"
                      autocomplete="off"
                      :aria-label="t('payroll.quick_inputs.surcharges.hours_label', {
                        kind: t(`payroll.quick_inputs.surcharges.kinds.${kind}`),
                      })"
                      :aria-invalid="surchargeHoursError(row, kind) !== null"
                      :aria-describedby="surchargeUnavailableKey(row, kind) ? `quick-surcharge-reason-mobile-${kind}-${row.employment_id}` : undefined"
                      :title="surchargeUnavailableText(row, kind) || undefined"
                      :class="[fieldClass(surchargeHoursError(row, kind)), 'w-full']"
                      :placeholder="surchargePlaceholder(row, kind) ?? t('payroll.quick_inputs.surcharges.hours_placeholder')"
                      :disabled="loading || saving || !canWrite || !surchargeEditable(row, kind)"
                      @input="markDirty(row)"
                    >
                    <span
                      v-if="surchargeState(row, kind)?.requires_factors"
                      class="mt-2 flex items-center justify-between gap-2 text-xs text-neutral-500"
                    >
                      {{ t('payroll.quick_inputs.surcharges.factors') }}
                      <input
                        v-model="row.surchargeFactors[kind]"
                        type="text"
                        inputmode="numeric"
                        autocomplete="off"
                        :aria-label="t('payroll.quick_inputs.surcharges.factors')"
                        :aria-invalid="surchargeFactorsError(row, kind) !== null"
                        :class="[fieldClass(surchargeFactorsError(row, kind), true), 'w-16 shrink-0']"
                        :disabled="loading || saving || !canWrite || !surchargeEditable(row, kind)"
                        @input="markDirty(row)"
                      >
                    </span>
                    <span
                      v-if="surchargeHoursError(row, kind) || surchargeFactorsError(row, kind)"
                      class="mt-1 block text-xs text-danger-700"
                    >
                      {{ validationMessage(surchargeHoursError(row, kind)
                        ?? surchargeFactorsError(row, kind)) }}
                    </span>
                    <span
                      v-else-if="surchargePreview(row, kind)"
                      class="mt-1 block text-xs font-medium text-payroll-700"
                    >
                      {{ formatMoney(surchargePreview(row, kind)) }}
                    </span>
                    <span
                      v-if="serverError(row, `surcharge_${kind}`)"
                      class="mt-1 block text-xs font-medium text-danger-700"
                    >
                      {{ serverError(row, `surcharge_${kind}`) }}
                    </span>
                    <!-- Společný důvod je v pruhu nad kartami, u pole jen pro odečítače. -->
                    <span
                      v-if="surchargeUnavailableKey(row, kind)"
                      :id="`quick-surcharge-reason-mobile-${kind}-${row.employment_id}`"
                      class="sr-only"
                    >{{ surchargeUnavailableText(row, kind) }}</span>
                  </label>
                </div>
              </fieldset>
              <!-- Na mobilu jsou zvolené složky podsekcí karty, stejně jako příplatky. -->
              <fieldset
                v-if="visibleComponentColumns.length"
                class="sm:col-span-2 rounded-lg border border-neutral-200 p-3"
                data-testid="quick-components-mobile"
              >
                <legend class="px-1 text-xs font-medium text-neutral-600">
                  {{ t('payroll.quick_inputs.columns_menu.button') }}
                </legend>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div v-for="column in visibleComponentColumns" :key="column.code">
                    <div class="mb-1 flex items-center justify-between gap-2">
                      <span class="truncate text-xs font-medium text-neutral-600">{{ column.name }}</span>
                      <span
                        v-if="componentSourceIcon(row, column.code)"
                        :title="componentSourceTitle(row, column)"
                        class="inline-flex shrink-0 items-center gap-1 text-xs"
                        :class="componentCell(row, column.code)?.mode === 'override' ? 'text-warning-700' : 'text-neutral-500'"
                      >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="componentSourceIcon(row, column.code)!" /></svg>
                        {{ t(`payroll.quick_inputs.component_cell.source.${componentCell(row, column.code)?.source ?? 'manual'}`) }}
                      </span>
                    </div>
                    <input
                      v-if="componentEditable(row, column)"
                      v-model="row.componentAmounts[column.code]"
                      :data-testid="`quick-component-mobile-${column.code}-${row.employment_id}`"
                      type="text"
                      inputmode="decimal"
                      autocomplete="off"
                      :aria-label="t('payroll.quick_inputs.component_cell.label', { name: column.name })"
                      :aria-invalid="componentError(row, column) !== null"
                      :class="[fieldClass(componentError(row, column) === null ? null : 'amount_format'), 'w-full']"
                      :disabled="loading || saving"
                      @input="onComponentInput(row, column.code)"
                    >
                    <span v-else :class="[READONLY_VALUE_CLASS, 'h-10 w-full']">{{ componentDisplay(row, column.code) }}</span>
                    <span v-if="componentSourceTitle(row, column) && componentCell(row, column.code)?.mode === 'override'" class="mt-1 block text-xs text-neutral-600">
                      {{ componentSourceTitle(row, column) }}
                    </span>
                    <button
                      v-if="componentRevertable(row, column)"
                      type="button"
                      :class="[btnOutline('warning'), 'mt-2 w-full']"
                      :disabled="loading || saving"
                      @click="requestRevert(row, column.code)"
                    >
                      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
                      {{ t('payroll.quick_inputs.component_cell.revert') }}
                    </button>
                    <span v-if="row.componentRevert[column.code]" class="mt-1 block text-xs text-warning-700">
                      {{ t('payroll.quick_inputs.component_cell.revert_pending', {
                        value: formatMoney(componentCell(row, column.code)?.override_of?.amount_minor ?? 0),
                      }) }}
                    </span>
                    <span v-if="componentError(row, column)" class="mt-1 block text-xs text-danger-700">
                      {{ componentErrorMessage(componentError(row, column)) }}
                    </span>
                    <span v-if="serverError(row, `component:${column.code}`)" class="mt-1 block text-xs font-medium text-danger-700">
                      {{ serverError(row, `component:${column.code}`) }}
                    </span>
                  </div>
                </div>
              </fieldset>
            </div>
          </article>
        </div>

        <!-- Zúžení mění i `total`, takže pager mluví o zúženém seznamu. -->
        <PaginationBar
          embedded
          :page="currentPage"
          :per-page="pageSize"
          :total="total"
          @update:page="goToPage"
        />
        <details v-if="!wholeListClosed" class="border-t border-neutral-200 px-4 py-2 text-xs text-neutral-600">
          <summary class="cursor-pointer font-medium text-payroll-700">{{ t('payroll.quick_inputs.entry_help') }}</summary>
          <p class="mt-2">{{ t('payroll.quick_inputs.info') }}</p>
          <p class="mt-1">{{ t('payroll.quick_inputs.gross_preview_hint') }}</p>
          <p v-if="showHours" class="mt-1">{{ t('payroll.hourly_preview.input_totals_hint') }}</p>
          <p v-if="surchargesVisible" class="mt-1">{{ t('payroll.quick_inputs.surcharges.hint') }}</p>
        </details>
      </template>
      <component
        :is="simpleView ? 'div' : Drawer"
        v-if="activeWorkedRow?.worked_time && hasHourlyEvidence(activeWorkedRow)"
        v-bind="simpleView ? { 'data-testid': 'quick-simple-view' } : { title: t('payroll.worked_hours.title', { name: activeWorkedRow.full_name }), subtitle: hoursSubtitle, widthClass: 'max-w-2xl' }"
        @close="leaveHours(true)"
      >
          <PayrollWorkedHoursPanel
            ref="workedPanel"
            :key="`${period}:${activeWorkedRow.employment_id}`"
            :employment-id="activeWorkedRow.employment_id"
            :full-name="activeWorkedRow.full_name"
            :period="period"
            :value="activeWorkedRow.worked_time"
            :hourly-preview="activeWorkedRow.hourly_wage_preview"
            :hourly-enabled="hasHourlyEvidence(activeWorkedRow)"
            :agreement="activeWorkedRow.relation_type === 'dpp' || activeWorkedRow.relation_type === 'dpc'"
            :settlement-only="activeWorkedRow.hourly_wage_preview?.settlement_only === true"
            :can-read-evidence="auth.canRead('payroll')"
            :closed="rowClosed(activeWorkedRow) || historicalMonth"
            :can-write="canWriteTime"
            :can-write-inputs="canWrite"
            :can-approve="canApprove"
            :can-reopen="canReopenTime"
            :return-to="workedReturnTo"
            :has-other-drafts="pending.size > 0"
            :drawer="!simpleView"
            :can-advance="simpleView && hoursPosition < total - 1"
            @updated="refreshHours()"
            @advance="refreshHours(true)"
          >
            <template #person-actions>
              <button
                v-if="canWriteTime && !historicalMonth && !rowClosed(activeWorkedRow)"
                type="button"
                :class="btnOutlineSm('primary')"
                :disabled="workedPanel?.busy"
                data-test="worked-hours-add-absence"
                @click="openAbsence(activeWorkedRow, $event)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
                {{ t('payroll.quick_inputs.person_month.add_absence') }}
              </button>
              <p v-if="workedRefreshFailed" class="text-sm text-warning-800" role="alert">
                {{ t(workedRefreshFailed === 'absence' ? 'payroll.quick_inputs.person_month.absence_refresh_failed' : 'payroll.quick_inputs.person_month.recurring_refresh_failed') }}
                <button type="button" class="font-medium underline" @click="workedRefreshFailed && refreshWorkedRow(workedRefreshFailed)">{{ t('common.refresh') }}</button>
              </p>
            </template>
            <template #monthly="{ guardDeparture, relatedLinkAttrs }">
              <details class="mt-3 rounded-lg border border-neutral-200 p-3" data-test="worked-hours-monthly-inputs">
                <summary class="cursor-pointer text-sm font-medium">{{ t('payroll.quick_inputs.person_month.title') }}</summary>
                <div class="mt-3 space-y-3">
                  <div class="flex flex-wrap items-end gap-2">
                    <label class="min-w-32 text-xs font-medium text-neutral-700">
                      {{ t('payroll.quick_inputs.bonus_amount') }}
                      <input
                        v-model="activeWorkedRow.bonusAmount"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        :class="[fieldClass(bonusError(activeWorkedRow), true, true), 'mt-1 block w-36']"
                        :disabled="loading || saving || !canWrite || historicalMonth || rowClosed(activeWorkedRow) || !editable(activeWorkedRow.inputs.bonus) || activeWorkedRow.bonus_managed_elsewhere"
                        :aria-invalid="Boolean(bonusError(activeWorkedRow) || serverError(activeWorkedRow, 'bonus'))"
                        data-test="worked-hours-monthly-bonus"
                        @input="markDirty(activeWorkedRow)"
                      >
                    </label>
                    <button
                      v-if="canWrite && !historicalMonth && !rowClosed(activeWorkedRow) && editable(activeWorkedRow.inputs.bonus) && !activeWorkedRow.bonus_managed_elsewhere"
                      type="button" :class="btnFilledSm('primary')"
                      :disabled="saving || loading || !pending.has(activeWorkedRow.employment_id) || rowInvalid(activeWorkedRow)"
                      data-test="worked-hours-monthly-save"
                      @click="save(true, activeWorkedRow)"
                    >{{ t('payroll.quick_inputs.person_month.save') }}</button>
                    <RouterLink v-else-if="activeWorkedRow.bonus_managed_elsewhere" :to="componentsLink(activeWorkedRow)" class="text-xs font-medium text-payroll-700 underline" v-bind="relatedLinkAttrs" @click.capture="guardDeparture">{{ t('payroll.quick_inputs.person_month.open_inputs') }}</RouterLink>
                  </div>
                  <p v-if="bonusError(activeWorkedRow)" role="alert" class="text-xs text-danger-700">{{ validationMessage(bonusError(activeWorkedRow)) }}</p>
                  <p v-else-if="serverError(activeWorkedRow, 'bonus') || serverError(activeWorkedRow, 'row')" role="alert" class="text-xs text-danger-700">{{ serverError(activeWorkedRow, 'bonus') || serverError(activeWorkedRow, 'row') }}</p>
                  <div class="flex flex-wrap items-center gap-2">
                    <button
                      type="button"
                      :class="btnOutlineSm('neutral')"
                      :disabled="saving || workedPanel?.busy"
                      data-test="worked-hours-recurring"
                      @click="openRecurring(activeWorkedRow, $event)"
                    >{{ t('payroll.quick_inputs.person_month.recurring') }}</button>
                  </div>
                </div>
              </details>
              <details class="mt-2 rounded-lg border border-neutral-200 p-3" data-test="worked-hours-previous-month" @toggle="loadPriorMonth">
                <summary class="cursor-pointer text-xs font-medium">{{ t('payroll.quick_inputs.person_month.previous', { period: formatPeriod(priorPeriod) }) }}</summary>
                <p v-if="priorMonth.state === 'loading'" class="mt-2 text-xs text-neutral-600" role="status">{{ t('common.loading') }}</p>
                <p v-else-if="priorMonth.state === 'failed'" class="mt-2 text-xs text-danger-700" role="alert">{{ t('payroll.quick_inputs.load_failed') }}</p>
                <dl v-else-if="priorMonth.row" class="mt-2 flex flex-wrap gap-x-6 gap-y-2 text-xs">
                  <div>
                    <dt class="text-neutral-600">{{ t('payroll.worked_hours.worked_short') }}</dt>
                    <dd class="font-medium tabular-nums">{{ priorMonth.row.worked_time?.worked_duration_units == null ? '—' : formatPayrollDuration(priorMonth.row.worked_time.worked_duration_units) }}</dd>
                  </div>
                  <div>
                    <dt class="text-neutral-600">{{ t('payroll.quick_inputs.bonus_amount') }}</dt>
                    <dd class="font-medium tabular-nums">{{ formatMoney(priorMonth.row.bonus_amount_minor) }}</dd>
                  </div>
                  <div v-if="priorMonth.row.hourly_wage_preview?.payable_total_minor != null">
                    <dt class="text-neutral-600">{{ t('payroll.quick_inputs.person_month.hourly_pay') }}</dt>
                    <dd class="font-medium tabular-nums">{{ formatMoney(priorMonth.row.hourly_wage_preview.payable_total_minor) }}</dd>
                  </div>
                </dl>
                <p v-else-if="priorMonth.state === 'ready'" class="mt-2 text-xs text-neutral-600">{{ t('payroll.quick_inputs.person_month.no_previous') }}</p>
              </details>
            </template>
          </PayrollWorkedHoursPanel>
      </component>
    </section>

    <Modal
      v-if="absenceEntry"
      :title="t('payroll.quick_inputs.person_month.absence_title', { name: absenceEntry.name })"
      width-class="max-w-3xl"
      @close="closeAbsence"
    >
      <p class="mb-3 text-sm text-neutral-600">{{ formatPeriod(absenceEntry.period) }}</p>
      <Suspense>
        <InlineAbsence ref="absenceEditor" :inline-entry="absenceEntry" @changed="absenceChanged = true" />
        <template #fallback><p role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p></template>
      </Suspense>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" :disabled="absenceEditor?.busy" data-test="worked-hours-absence-back" @click="closeAbsence">
            {{ t('payroll.quick_inputs.person_month.back_to_hours') }}
          </button>
          <button v-if="absenceEditor?.showSubmit" type="submit" :form="absenceFormId" :class="btnFilled('primary')" :disabled="!absenceEditor.canSubmit" data-test="absence-create">
            {{ t('payroll.quick_inputs.person_month.save_absence') }}
          </button>
        </div>
      </template>
    </Modal>

    <Modal
      v-if="recurringEntry"
      :title="t('payroll.quick_inputs.person_month.recurring_title', { name: recurringEntry.name })"
      @close="closeRecurring"
    >
      <Suspense>
        <InlineRecurring ref="recurringEditor" :inline-recurring="recurringEntry" @recurring-changed="recurringChanged = true" />
        <template #fallback><p role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p></template>
      </Suspense>
      <template #footer>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" :disabled="recurringEditor?.busy" data-test="worked-hours-recurring-back" @click="closeRecurring">
            {{ t('payroll.quick_inputs.person_month.back_to_hours') }}
          </button>
          <button v-if="recurringEditor?.showSubmit" type="submit" :form="recurringFormId" :class="btnFilled('primary')" :disabled="recurringEditor.busy" data-test="worked-hours-recurring-save">
            {{ t('payroll.quick_inputs.person_month.save_recurring') }}
          </button>
        </div>
      </template>
    </Modal>

    <PayrollImportedHoursDialog
      v-if="conversion"
      :key="`${conversion.period}:${conversion.row.employment_id}`"
      :period="conversion.period"
      :employment-id="conversion.row.employment_id"
      :employee-id="conversion.row.employee_id"
      :name="conversion.row.full_name"
      :has-next="hasNextConversion"
      :waiting="loading"
      @close="closeConversion()"
      @next="showConversionAt(conversion.position + 1)"
      @converted="finishConversion"
    />

    <div v-if="rows.length && !historyMode" v-show="!wholeListClosed || !saveBlockedReason" class="flex flex-wrap justify-end gap-2 lg:sticky lg:bottom-4">
      <RouterLink
        :to="{ name: 'payroll-runs', query: { period } }"
        :class="[btnOutline('primary'), 'w-full sm:w-auto']"
        data-testid="quick-payroll-runs"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.chart" /></svg>
        {{ t('payroll.quick_inputs.continue_to_runs') }}
      </RouterLink>
      <!--
        Věta nad tlačítky, ne pod nimi: v přilepené liště je „Uložit vše"
        poslední, co uživatel na obrazovce vidí, takže vysvětlení musí přijít
        dřív než ono. `order-first` + `basis-full` ji drží na vlastním řádku.
      -->
      <p v-if="!simpleView && canWrite && saveBlockedReason" :class="[BTN_DISABLED_NOTE, 'order-first basis-full sm:text-right']" data-testid="quick-payroll-save-blocked">
        {{ saveBlockedReason }}
      </p>
      <!--
        Ne blokace, ale upozornění: uloží se to, co jde, a tohle je zbytek.
        Bez téhle věty by uživatel čekal, že „Uložit vše" uloží úplně všechno.
      -->
      <p v-else-if="!simpleView && canWrite && savePartialNote" :class="[BTN_DISABLED_NOTE, 'order-first basis-full sm:text-right']" data-testid="quick-payroll-save-partial">
        {{ savePartialNote }}
      </p>
      <button v-if="!simpleView && canWrite && (effectiveHoursFilter === 'all' || pendingInHoursFilter.length > 0)" data-testid="quick-payroll-save" :class="[btnFilled('primary'), 'w-full sm:w-auto']" :disabled="saving || loading || materializingRecurring || loadedPeriod !== period || rows.length === 0 || savableRows.length === 0 || saveBlockedReason !== null" :title="disabledTitle(saveBlockedReason !== null, saveBlockedReason)" @click="save()">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
        {{ t('payroll.quick_inputs.save_all') }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.quick-locked-row input:disabled,
.quick-locked-row .quick-readonly-value {
  border-color: transparent;
  background-color: transparent;
  color: var(--color-neutral-700);
}
</style>
