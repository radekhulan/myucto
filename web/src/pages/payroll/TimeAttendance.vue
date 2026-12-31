<script setup lang="ts">
import Drawer from '@/components/ui/Drawer.vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { groupWorkSummaryIssues, workSummaryRemediation } from './payrollRemediation'
import { bulkConditionalBlocker, conditionalPayload, suggestedConditional, supportsHolidayTimeOff } from './timeApprovalConditional'
import { revealField } from '@/utils/revealField'
import { formatDate, formatPeriod, formatPeriodNumeric } from '@/composables/useFormat'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import { safeReturnPath } from './jmhzFreezeBlockers'
import {
  payrollApi,
  type PayrollDailyPlanPayload,
  type PayrollDailyPlanPreview,
  type PayrollDailyPlanResult,
  type PayrollOvertimeAveragingBasis,
  type PayrollOvertimeAveragingPeriod,
  type PayrollOvertimeProtectionKind,
  type PayrollTimeCategory,
  type PayrollTimeEntry,
  type PayrollTimeHistory,
  type PayrollTimeHistoryItem,
  type PayrollTimeImportPreview,
  type PayrollTimeOverview,
  type PayrollTimeOverviewItem,
} from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import { payrollAbsenceApi, type PayrollAbsence } from '@/api/payrollAbsences'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import {
  buildPayrollGridBatch,
  formatPayrollGridHours,
  isWorkedCategory,
  parsePayrollGridHours,
  payrollAbsenceDays,
  payrollDayOutsideEmployment,
  payrollDayPlans,
  payrollPlannedShifts,
  payrollEditorNextWorkday,
  payrollGridCellKey,
  payrollGridCellState,
  payrollGridFlags,
  payrollGridNextPosition,
  payrollGridWorkedMinutes,
  payrollMonthDays,
  type PayrollGridCellProblem,
  type PayrollGridMoveKey,
  type PayrollPlannedShift,
} from '@/pages/payroll/payrollTimeGrid'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import PayrollTimeSourceNotice from '@/components/payroll/PayrollTimeSourceNotice.vue'
import PayrollSwitchToEntriesButton from '@/components/payroll/PayrollSwitchToEntriesButton.vue'
import { formatPayrollDuration } from './payrollDuration'
import PayrollFocusNotice from '@/components/payroll/PayrollFocusNotice.vue'
import { payrollQueryId, payrollQueryValue } from '@/pages/payroll/payrollAgendaLinks'
import PayrollPeriodScopePicker from '@/components/payroll/PayrollPeriodScopePicker.vue'
import {
  payrollPeriodRange,
  payrollPeriodScopeFromQuery,
  payrollPeriodScopeToQuery,
  type PayrollPeriodScope,
} from '@/pages/payroll/payrollPeriodScope'
import PayrollFileDropzone, {
  type PayrollFileRejectReason,
} from '@/components/payroll/PayrollFileDropzone.vue'
import Modal from '@/components/ui/Modal.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { btnFilled, btnFilledSm, btnOutline, btnOutlineSm, disabledTitle, BTN_DISABLED_NOTE, ICONS } from '@/components/ui/buttonStyles'
import EmptyState from '@/components/ui/EmptyState.vue'
import {
  formatPayrollMinutes,
  payrollIsoToWallTime,
  payrollMonthCoversFund,
  payrollTimeDifferenceMinutes,
  payrollWallTimeToIso,
} from '@/pages/payroll/payrollTime'
import { localPayrollPeriod, payrollQueryPeriod } from '@/pages/payroll/payrollComponentsUi'
import { isHistoricalPayrollPeriod } from '@/pages/payroll/payrollHistoricalPeriod'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { isApplePlatform } from '@/utils/clientPlatform'
import DateInput from '@/components/ui/DateInput.vue'
import EmploymentCalendarEditor from './EmploymentCalendarEditor.vue'

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const route = useRoute()
const router = useRouter()
const quickInputsReturn = computed(() => {
  const target = safeReturnPath(route.query.return)
  return target?.startsWith('/payroll/quick-inputs?') ? target : null
})
const pageRoot = ref<HTMLElement | null>(null)
const primaryModifierLabel = isApplePlatform() ? 'Cmd' : 'Ctrl'
// Období z odkazu má přednost: kdo sem přijde z přípravy mzdového běhu za
// srpen, musí vidět srpen. Stránka, která období zahodí a otevře se na
// zpracovávaném měsíci, ho tiše přepne jinam a docházka pak sedí na cizí měsíc.
const period = ref(payrollQueryPeriod(route.query))
const incompleteOnly = ref(false)
const loading = ref(false)
/*
 * Selhalo načtení? Pak o obsahu nevíme NIC — a to je něco jiného než „nic tu
 * není". Toast s chybou za pár vteřin zmizí a bez tohohle příznaku by na
 * obrazovce zůstal prázdný stav, který lže.
 */
const loadFailed = ref(false)
const saving = ref(false)
const overview = ref<PayrollTimeOverview | null>(null)
const COLUMNS: ColumnDef[] = [
  { key: 'select', labelKey: 'payroll.time.bulk.select_all', required: true },
  { key: 'employee', labelKey: 'payroll.time.columns.employee', required: true },
  { key: 'fund', labelKey: 'payroll.time.columns.fund' },
  { key: 'plan', labelKey: 'payroll.time.columns.plan' },
  { key: 'actual', labelKey: 'payroll.time.columns.actual' },
  { key: 'difference', labelKey: 'payroll.time.columns.difference' },
  { key: 'status', labelKey: 'payroll.time.columns.status' },
  { key: 'actions', labelKey: 'payroll.time.columns.actions', required: true },
]
const tbl = useTablePrefs('payroll-time', COLUMNS)
// Detailní řádek přesčasů se roztahuje pod zbytek tabulky, takže colspan musí
// dopočítat skryté sloupce — natvrdo zapsané číslo by se po skrytí sloupce
// rozjelo o buňku.
const detailColspan = computed(
  () => COLUMNS.filter(column => column.key !== 'select' && tbl.isVisible(column.key)).length,
)
const pageSize = 25
const total = ref(0)
const offset = ref(0)
const currentPage = computed(() => Math.floor(offset.value / pageSize) + 1)
const editorOpen = ref(false)
let editorTrigger: HTMLElement | null = null
const importOpen = ref(false)
const recordType = ref<'entry' | 'shift'>('entry')
const employmentId = ref<number | null>(null)
const category = ref<PayrollTimeCategory>('regular')
/**
 * § 117 — počet ztěžujících vlivů PRÁVĚ TOHOTO zápisu.
 *
 * Prázdno není nula: znamená „u tohoto dne se od obvyklého stavu pracoviště nic
 * neliší", takže se posílá `null` a rozhoduje obvyklý počet ze zásady vztahu.
 * Pole se nabízí jen u ztíženého prostředí — násobit noční nebo víkendový
 * příplatek počtem vlivů zákon nedovoluje a server takový zápis odmítne.
 */
const difficultyFactorCount = ref<number | ''>('')
const difficultyFactorsVisible = computed(() =>
  recordType.value === 'entry' && category.value === 'difficult_environment')
const difficultyFactorsValid = computed(() => {
  if (!difficultyFactorsVisible.value) return true
  const raw = difficultyFactorCount.value
  if (raw === '') return true
  return Number.isInteger(raw) && raw >= 1 && raw <= 255
})
// Přepnutím kategorie pole zmizí; kdyby si hodnotu drželo, „uložit a další den"
// by ji po návratu ke ztíženému prostředí tiše obnovilo u jiného dne.
watch([category, recordType], () => { difficultyFactorCount.value = '' })
/*
 * Proč nejde uložit záznam docházky, resp. použít import. Obojí vrací `null`,
 * když akce jde spustit — zašedlé tlačítko bez věty je slepá ulička.
 */
const recordBlockedReason = computed<string | null>(() => {
  if (!selected.value) return t('payroll.time.editor.blocked_no_employment')
  if (recordType.value === 'entry' && !usesDailyEntries(selected.value)) return t('payroll.worked_hours.daily_source_locked')
  if (!startsAt.value || !endsAt.value) return t('payroll.time.editor.blocked_no_range')
  const minutes = recordWallMinutes.value
  if (minutes !== null && minutes <= 0) return t('payroll.time.editor.blocked_end_before_start')
  if (minutes !== null && minutes > 24 * 60) return t('payroll.time.editor.blocked_too_long')
  if (!difficultyFactorsValid.value) return t('payroll.time.editor.blocked_difficulty_factors')
  return null
})
/** Délka zápisu podle nástěnného času — stačí na hlídání překlepu v datu. */
const recordWallMinutes = computed<number | null>(() => {
  const start = Date.parse(`${startsAt.value}:00Z`)
  const end = Date.parse(`${endsAt.value}:00Z`)
  if (Number.isNaN(start) || Number.isNaN(end)) return null
  return Math.round((end - start) / 60_000)
})
const recordLongWarning = computed<string | null>(() => {
  const minutes = recordWallMinutes.value
  if (minutes === null || minutes <= 12 * 60 || minutes > 24 * 60) return null
  return t('payroll.time.editor.long_warning', { hours: formatPayrollMinutes(minutes) })
})
const importBlockedReason = computed<string | null>(() => {
  if (!importPreview.value) return null
  if (!importPreview.value.supported) return t('payroll.time.import.blocked_unsupported')
  if (importKind.value === 'daily_plan' && !importPreview.value.accepted_rows && !importPreview.value.duplicate_rows) {
    return t('payroll.time.import.daily.blocked')
  }
  return null
})

const startsAt = ref('')
const endsAt = ref('')
const breakMinutes = ref(0)
const remoteWork = ref(false)
const standbyMinutes = ref(0)
const publish = ref(true)
/**
 * Časové pásmo zápisu docházky — VÝBĚR, ne volný text.
 *
 * Hodnota se posílá na server a přepočítává „nástěnný" čas na okamžik
 * (`payrollWallTimeToIso`). Dokud to bylo volné textové pole, prošel překlep
 * („Europe/Praha") i prázdno a zápis skončil chybou až na serveru, případně se
 * čas posunul o hodinu. Nabídka jede z `Intl.supportedValuesOf('timeZone')`,
 * takže se nemusí nikde udržovat seznam; když ho prohlížeč nemá (starší
 * WebKit), zůstane krátký seznam běžných pásem, aby pole nebylo prázdné.
 * Uloženou hodnotu mimo nabídku doplní `selectedTimezone`, aby ji výběr
 * nezahodil.
 */
const TIMEZONE_FALLBACK = [
  'Europe/Prague', 'Europe/Bratislava', 'Europe/Vienna', 'Europe/Berlin',
  'Europe/Warsaw', 'Europe/London', 'UTC',
]

function supportedTimezones(): string[] {
  const supported = (Intl as unknown as {
    supportedValuesOf?: (key: string) => string[]
  }).supportedValuesOf
  if (typeof supported !== 'function') return TIMEZONE_FALLBACK
  try {
    const values = supported('timeZone')
    return values.length > 0 ? values : TIMEZONE_FALLBACK
  } catch {
    return TIMEZONE_FALLBACK
  }
}

const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone
  || 'Europe/Prague'
const timezone = ref(browserTimezone)
const timezoneOptions = computed(() => supportedTimezones()
  .map(zone => ({ value: zone, label: zone })))
/**
 * Vlastní hodnota mimo nabídku (jiný prohlížeč, starší zápis) se do výběru
 * propašuje jako vybraná položka — jinak by ji `SearchableSelect` ukázal jako
 * prázdno a první uložení by ji tiše přepsalo.
 */
const selectedTimezone = computed(() => ({
  value: timezone.value,
  label: timezone.value,
}))
const importKind = ref<'entries' | 'daily_plan'>('entries')
const dailyPublishShifts = ref(false)
const dailyApproveAbsences = ref(false)
const dailyInsuranceConfirmed = ref(false)
const dailyBenefitExcluded = ref(false)
const dailyReport = ref<PayrollDailyPlanResult | null>(null)
let importFileSequence = 0
const importName = ref('')
const importFormat = ref<'csv' | 'xlsx'>('csv')
const importContent = ref('')
const importFileError = ref('')
const importPreview = ref<PayrollTimeImportPreview | PayrollDailyPlanPreview | null>(null)
const dailyPreview = computed(() => importPreview.value && 'preview_token' in importPreview.value
  ? importPreview.value : null)
watch([period, dailyPublishShifts, dailyApproveAbsences, dailyInsuranceConfirmed, dailyBenefitExcluded], () => {
  if (importKind.value === 'daily_plan') {
    importPreview.value = null
    dailyReport.value = null
  }
})
const IMPORT_MAX_BYTES = 5_000_000
const selectedEmploymentIds = ref<number[]>([])
const approvalItem = ref<PayrollTimeOverviewItem | null>(null)
const approvalStandardFund = ref('')
const approvalAgreedFund = ref('')
const approvalWeeklyWork = ref('')
const approvalWorked = ref('')
const approvalUnworkedOccurred = ref<boolean | null>(null)
const approvalObstaclesOccurred = ref<boolean | null>(null)
const approvalUnworkedTotal = ref('')
const approvalUnworkedPaid = ref('')
const approvalDpnWithoutCompensation = ref('')
const approvalDpnWithCompensation = ref('')
const approvalVacation = ref('')
const approvalCare = ref('')
const approvalEmployeeObstacle = ref('')
const approvalEmployerObstacle = ref('')
/*
 * Hodiny nepřítomností BEZ atributu měsíčního hlášení.
 *
 * PPM, otcovská, rodičovská, neplacené volno a neomluvená absence se ČSSZ
 * hlásí po DNECH v evidenčním listu; hodiny slouží k doložení těch dnů
 * a k tomu, aby v úhrnu 10275 nechyběly. Jsou to vzácné případy, takže
 * pole existuje jen tehdy, když daná nepřítomnost v měsíci opravdu je —
 * běžný měsíc žádné pole navíc nevidí.
 */
const approvalRareAbsences = ref<Record<string, string>>({
  maternity: '',
  paternity: '',
  parental: '',
  unpaid_leave: '',
  unexcused: '',
  compensatory_time_off: '',
  holiday_time_off: '',
})
/*
 * Pracovní volno bez náhrady mzdy (výkon veřejné funkce, neplacená překážka)
 * stojí v souhrnu na bloku neplaceného volna — server ho tam navrhuje
 * (PayrollJmhzAbsenceHoursDeriver), takže ho dialog musí i ukázat.
 */
const RARE_ABSENCE_BLOCKS = [
  { key: 'maternity', absenceTypes: ['ppm'], suggestion: 'maternity_hours' },
  { key: 'paternity', absenceTypes: ['paternity'], suggestion: 'paternity_hours' },
  { key: 'parental', absenceTypes: ['parental'], suggestion: 'parental_hours' },
  {
    key: 'unpaid_leave',
    absenceTypes: ['unpaid_leave', 'public_function', 'employee_obstacle_unpaid', 'invalid_termination'],
    suggestion: 'unpaid_leave_hours',
  },
  { key: 'unexcused', absenceTypes: ['unexcused'], suggestion: 'unexcused_hours' },
  { key: 'compensatory_time_off', absenceTypes: ['compensatory_time_off'], suggestion: 'compensatory_time_off_hours' },
  { key: 'holiday_time_off', absenceTypes: ['holiday_compensatory_time_off'], suggestion: 'holiday_time_off_hours' },
] as const
const approvalNote = ref('')
const reopenItem = ref<PayrollTimeOverviewItem | null>(null)
const reopenReason = ref('')
const reopenError = ref('')

const canWrite = computed(() => auth.canWrite('payroll.time.write'))
const canApprove = computed(() => auth.canWrite('payroll.approve'))
const canReopen = computed(() => auth.canWrite('payroll.reopen'))
const selected = computed(() =>
  overview.value?.items.find(item => item.employment.id === employmentId.value) ?? null,
)
/**
 * Zúžení na jeden vztah z odkazu na kartě zaměstnance (`?employment=12`).
 *
 * Why: bez toho vedlo tlačítko „Docházka" na docházku celé firmy a uživatel
 * v ní člověka hledal znovu.
 *
 * Zúžení dělá SERVER (`employment_id`), ne prohlížeč. Dokud filtroval prohlížeč
 * nad načtenou stránkou, vztah ležící na jiné straně se tiše neprojevil: seznam
 * zůstal celý a lišta zmizela, což vypadá jako prázdný výsledek, ne jako
 * nefunkční filtr. Cizí ani neexistující id teď nedá řádek — a je to vidět
 * větou, ne prázdnem.
 */
const focusEmploymentId = ref<number | null>(payrollQueryId(route.query, 'employment'))
const visibleItems = computed(() => overview.value?.items ?? [])

type TimeSourceItem = Pick<PayrollTimeOverviewItem, 'summary' | 'month' | 'hourly_remuneration_in_period'>
function timeSource(item: TimeSourceItem) {
  return item.summary.work_source ?? item.month.work_source ?? 'entries'
}
/*
 * Importovaný měsíc měsíčně odměňovaného vztahu zůstává v docházce beze
 * změny; souhrn importu jako vybraný zdroj hodin platí jen pro hodinový výpočet.
 */
function usesDailyEntries(item: TimeSourceItem): boolean {
  const source = timeSource(item)
  return source === 'entries' || (source === 'import_summary' && item.hourly_remuneration_in_period !== true)
}
/*
 * Importovaný měsíc vztahu bez hodinového odměňování nemá upozornění na zdroj
 * (přehled zůstává beze změny), server ale zápis směny odmítne a zdroj hodin
 * přepnout nedovolí (krácení měsíční mzdy). Bez pokynu by účetní nevěděla,
 * že má nejdřív nastavit hodinovou sazbu; pak se nabídne „Počítat ze směn".
 */
function importNeedsHourlyRate(item: TimeSourceItem): boolean {
  return timeSource(item) === 'import_summary'
    && usesDailyEntries(item)
    && item.month.status === 'open'
    && canWrite.value
}
/** Publikované směny měsíce; při přechodu z importu je jde převzít jako odpracovaný čas. */
function publishedShiftCount(item: PayrollTimeOverviewItem): number {
  return (item.shifts ?? []).filter(shift => shift.status === 'published').length
}
/*
 * Měsíc přešel z importu na směny. Rozdíl proti původnímu souhrnu jen
 * upozorní na chybějící nebo navíc zapsanou směnu, schválení neblokuje.
 */
function importComparisonText(item: PayrollTimeOverviewItem): string {
  const comparison = item.import_summary_comparison
  if (!comparison) return ''
  return t('payroll.time.import_comparison', {
    entries: formatPayrollDuration(comparison.entries_worked_duration_units),
    imported: formatPayrollDuration(comparison.import_worked_duration_units),
  })
}
function workedTimeLabel(item: TimeSourceItem): string {
  if (item.summary.worked_duration_units != null) return formatPayrollDuration(item.summary.worked_duration_units)
  if (!usesDailyEntries(item) || item.summary.actual_minutes === null) return t('payroll.worked_hours.unknown')
  return formatPayrollMinutes(item.summary.actual_minutes)
}
function differenceLabel(summary: PayrollTimeOverviewItem['summary']): string {
  if (summary.fund_minutes === 0 && summary.planned_minutes === 0) return '–'
  const minutes = payrollTimeDifferenceMinutes(summary)
  return minutes === null ? t('payroll.worked_hours.unknown') : formatPayrollMinutes(minutes)
}

/*
 * Zobrazený měsíc zpracoval předchozí program.
 *
 * Po převodu mezd tu visely stovky neschválených měsíců jako rozdělaná práce,
 * i když mzdový běh za ně nejde založit. Docházka se proto jen OZNAČÍ:
 * záznamy zůstávají, protože jsou podkladem pro srovnávací sestavu a pro
 * počáteční stavy kumulací, jen se nečtou jako nedodělek.
 */
const historicalMonth = computed(() => overview.value?.historical === true)
const payrollStartPeriod = computed(() => overview.value?.payroll_start_period ?? null)

function monthStatusKey(
  item: PayrollTimeOverviewItem,
): 'approved' | 'historical' | 'incomplete' | 'to_approve' | 'open' {
  if (item.month.status === 'approved') return 'approved'
  if (historicalMonth.value) return 'historical'
  if (!item.summary.incomplete) return 'open'
  return (item.summary.actual_minutes ?? 0) > 0 && item.calendar ? 'to_approve' : 'incomplete'
}

function differenceClass(item: PayrollTimeOverviewItem): string {
  const { summary } = item
  if (summary.fund_minutes === 0 && summary.planned_minutes === 0) return 'text-neutral-500'
  if (payrollTimeDifferenceMinutes(summary) === 0
    || (item.employment.relation_type === 'employment' && summary.planned_minutes === 0 && payrollMonthCoversFund(item))) return 'text-success-600'
  return item.month.status === 'approved' ? 'text-neutral-700' : 'text-warning-700'
}

function monthStatusClass(item: PayrollTimeOverviewItem): string {
  const key = monthStatusKey(item)
  if (key === 'approved') return 'bg-success-50 text-success-600'
  if (key === 'historical') return 'bg-neutral-100 text-neutral-600'
  return key === 'incomplete' ? 'bg-warning-50 text-warning-700' : 'bg-payroll-50 text-payroll-600'
}
const employmentOptions = computed(() => visibleItems.value.map(item => ({
  value: item.employment.id,
  label: item.employment.full_name,
  secondary: `${relationLabel(item.employment.relation_type)} · ${item.employment.code}`,
})))
const focusMissing = computed(() =>
  focusEmploymentId.value !== null
  && overview.value !== null
  && overview.value.employment_id === focusEmploymentId.value
  && overview.value.total === 0,
)
const focusName = computed(() =>
  focusEmploymentId.value === null || visibleItems.value.length !== 1
    ? null
    : visibleItems.value[0].employment.full_name,
)
function clearFocus() {
  focusEmploymentId.value = null
  // Historie bez zúžení nedává smysl — byl by to součin lidí a měsíců. Zrušení
  // filtru proto vrací rozsah na měsíc, jinak by na obrazovce zůstal výpis,
  // ke kterému už není čí.
  scope.value = 'month'
  const query = payrollPeriodScopeToQuery(route.query, 'month')
  delete query.employment
  void router.replace({ query })
  offset.value = 0
  void load()
}

/**
 * Rozsah výpisu: měsíc (zadávání), rok nebo celá historie (čtení).
 *
 * Rozsah, jeho klíč v adrese i převod na meze měsíců žijí ve sdíleném
 * `payrollPeriodScope` — stejný přepínač používají i ostatní mzdové agendy
 * zúžené na jeden vztah a dvě vlastní definice „co je rok" by se rozešly.
 */
const HISTORY_PAGE_SIZE = 12

const scope = ref(payrollPeriodScopeFromQuery(route.query))
const history = ref<PayrollTimeHistory | null>(null)
const historyLoading = ref(false)
// Stejný důvod jako u `loadFailed`: nenačtená historie a prázdná historie
// vypadají na obrazovce stejně, dokud se nerozliší.
const historyFailed = ref(false)
const historyOffset = ref(0)
const historyPage = computed(() => Math.floor(historyOffset.value / HISTORY_PAGE_SIZE) + 1)
/** Rozsah jde nabídnout jen tehdy, když je jasné, čí historii ukázat. */
const scopeAvailable = computed(() => focusEmploymentId.value !== null)
const historyVisible = computed(() => scopeAvailable.value && scope.value !== 'month')
/** Rok volby „Rok" se bere z vybraného období, ne z kalendáře. */
const scopeYear = computed(() => period.value.slice(0, 4))

function setScope(next: PayrollPeriodScope) {
  if (scope.value === next) return
  scope.value = next
  historyOffset.value = 0
  void router.replace({ query: payrollPeriodScopeToQuery(route.query, next) })
  if (next !== 'month') void loadHistory()
}

async function loadHistory() {
  const employmentId = focusEmploymentId.value
  if (employmentId === null) return
  const range = payrollPeriodRange(scope.value, period.value)
  historyLoading.value = true
  historyFailed.value = false
  try {
    history.value = await payrollApi.timeHistory(employmentId, {
      ...(range === null ? {} : { from: range.from, to: range.to }),
      limit: HISTORY_PAGE_SIZE,
      offset: historyOffset.value,
    })
  } catch (error: any) {
    historyFailed.value = true
    toast.error(error?.response?.data?.error?.message || t('payroll.time.history.load_failed'))
  } finally {
    historyLoading.value = false
  }
}

function goToHistoryPage(nextPage: number) {
  historyOffset.value = Math.max(0, (nextPage - 1) * HISTORY_PAGE_SIZE)
  void loadHistory()
}

/**
 * Stav měsíce v historii se čte STEJNĚ jako v přehledu: schválený, nedokončený,
 * jinak otevřený. Kdyby si historie pořadí prohodila, tentýž měsíc by měl na
 * dvou obrazovkách jiný odznak.
 */
function historyStatusKey(
  month: PayrollTimeHistoryItem,
): 'approved' | 'historical' | 'incomplete' | 'to_approve' | 'open' {
  if (month.month.status === 'approved') return 'approved'
  // Historie jde přes víc měsíců naráz, takže se hranice porovnává řádek po
  // řádku. Před prvním mzdovým obdobím není neschválený měsíc nedodělek.
  if (isHistoricalPayrollPeriod(month.period, history.value?.payroll_start_period)) {
    return 'historical'
  }
  return month.summary.incomplete ? 'incomplete' : 'open'
}

function historyStatusClass(month: PayrollTimeHistoryItem): string {
  const key = historyStatusKey(month)
  if (key === 'approved') return 'bg-success-50 text-success-600'
  if (key === 'historical') return 'bg-neutral-100 text-neutral-600'
  return key === 'incomplete' ? 'bg-warning-50 text-warning-700' : 'bg-payroll-50 text-payroll-600'
}

/** Řádek historie vede zpátky do zadávání — na TEN měsíc, ne na dnešek. */
function openHistoryMonth(monthPeriod: string) {
  period.value = monthPeriod
  scope.value = 'month'
  historyOffset.value = 0
  const query = payrollPeriodScopeToQuery(route.query, 'month')
  query.period = monthPeriod
  void router.replace({ query })
  reload()
}
// Hromadné schválení pracuje s tím, co je na obrazovce — se zúžením tedy
// s jedním člověkem, ne se všemi, které schovává filtr.
const selectableItems = computed(() =>
  visibleItems.value.filter(item => item.month.status === 'open'),
)
/*
 * „Schválit měsíc všem" pracuje s CELÝM výběrem podle filtru, ne se stránkou.
 * Dřív vzalo 25 viditelných řádků, ač kontrola běhu hlásila desítky vztahů;
 * zbytek byl na dalších stránkách a tlačítko „všem" lhalo. Počet dává server
 * (`open_total`), řádky ostatních stránek se načtou až po kliknutí.
 */
const openTotal = computed(() => overview.value?.open_total ?? selectableItems.value.length)
const bulkAllItems = ref<PayrollTimeOverviewItem[] | null>(null)
const bulkPool = computed(() => bulkAllItems.value ?? selectableItems.value)

async function loadAllOpenItems(): Promise<PayrollTimeOverviewItem[]> {
  const found: PayrollTimeOverviewItem[] = []
  const requestedPeriod = period.value
  const incomplete = incompleteOnly.value
  const employment = focusEmploymentId.value
  const search = searchArgs()
  for (let cursor = 0, page = 0; page < 20; page += 1) {
    const result = await payrollApi.timeMonth(
      requestedPeriod,
      incomplete,
      { limit: 200, offset: cursor },
      employment,
      ...search,
    )
    found.push(...result.items.filter(item => item.month.status === 'open'))
    cursor += result.items.length
    if (result.items.length === 0 || cursor >= result.total) break
  }
  return found
}
const allSelectableSelected = computed(() =>
  selectableItems.value.length > 0
  && selectableItems.value.every(item => selectedEmploymentIds.value.includes(item.employment.id)),
)
/*
 * Svátky v jinak pracovní dny z náhledu souhrnu. Účetní je nezadává — server
 * je při schválení přičte k 10275 a 10276 — dialog je jen ukáže, aby nebylo
 * záhadou, proč v hlášení neodpracované hodiny jsou.
 */
const approvalHolidayHours = computed<string | null>(() => {
  const millihours = approvalItem.value?.jmhz_work_summary.preview?.holiday_millihours
  if (typeof millihours !== 'number' || millihours <= 0) return null
  return String(millihours / 1000)
})
const approvalConditionalComplete = computed(() =>
  approvalUnworkedOccurred.value !== null
  && approvalObstaclesOccurred.value !== null
  && (!approvalUnworkedOccurred.value || Boolean(approvalUnworkedTotal.value.trim()))
  && (!approvalObstaclesOccurred.value
    || Boolean(
      approvalEmployeeObstacle.value.trim()
      || approvalEmployerObstacle.value.trim(),
    )),
)

/**
 * Čtyři pole fondu pracovní doby, bez kterých souhrn nevznikne.
 *
 * Why: `required` na `<input>` v tomhle dialogu nic nevynutí — potvrzuje se
 * kliknutím, ne odesláním formuláře, takže prázdné pole odešlo na server
 * a vrátilo se jako „standard_fund_hours musí být nezáporné desetinné číslo".
 * Účetní z takové hlášky nepozná ani které pole to je, ani co tam patří.
 *
 * `standard_fund_hours` server NENAVRHUJE nikdy (vždy `null`, viz
 * `PayrollJmhzWorkMonthSummaryBuilder`), takže prázdné je při každém otevření
 * dialogu — bez téhle brány je to past, do které se spadne pokaždé.
 */
const APPROVAL_REQUIRED_FIELDS = [
  ['standard_fund', () => approvalStandardFund.value],
  ['agreed_fund', () => approvalAgreedFund.value],
  ['weekly_work', () => approvalWeeklyWork.value],
  ['worked', () => approvalWorked.value],
] as const

/*
 * Dohoda, člen orgánu a společník se do povinného podílu OZP nezapočítávají;
 * stanovenou týdenní dobu (10261) mají podle pokynů MPSV „missingovou hodnotu
 * 99" a server jinou nepřijme. Pole s číslem 99 vypadalo jako týdenní úvazek
 * 99 h, proto se místo něj ukáže vysvětlení a hodnota se jen odešle.
 */
const WEEKLY_WORK_NOT_STATED_RELATIONS = ['dpp', 'dpc', 'partner_dependent', 'statutory_body']

const approvalWeeklyWorkNotStated = computed(() =>
  WEEKLY_WORK_NOT_STATED_RELATIONS.includes(approvalItem.value?.employment.relation_type ?? '')
  && approvalItem.value?.jmhz_work_summary.preview?.suggestions.weekly_work_hours === '99')

const approvalIsAgreement = computed(() =>
  ['dpp', 'dpc'].includes(approvalItem.value?.employment.relation_type ?? ''))

const agreementFund = computed(() => approvalItem.value?.jmhz_work_summary.preview?.agreement_fund)
const agreementSource = computed(() => {
  const preview = approvalItem.value?.jmhz_work_summary.preview
  if (approvalAgreedFund.value === preview?.suggestions.agreed_fund_hours) return agreementFund.value?.source
  if (approvalAgreedFund.value === agreementFund.value?.weekly_estimate_hours) return 'weekly'
  return 'manual'
})

const approvalRoundedHours = computed(() =>
  approvalItem.value?.jmhz_work_summary.preview?.rounded_suggestions?.includes('worked_hours') ?? false)

const approvalMissingField = computed(
  () => APPROVAL_REQUIRED_FIELDS.find(([, read]) => read().trim() === '')?.[0] ?? null,
)

const approvalBlockedReason = computed<string | null>(() => {
  const missing = approvalMissingField.value
  if (missing !== null) {
    return t('payroll.time.jmhz.required_missing', {
      field: t(`payroll.time.jmhz.${missing}`),
    })
  }
  if (!approvalConditionalComplete.value) {
    return t('payroll.time.jmhz.conditional_missing')
  }
  // Nálezy ze serveru tlačítko zamykaly taky, ale věta pod ním o nich mlčela:
  // účetní vyplnila všechna pole, tlačítko zůstalo šedé a nic neřeklo proč.
  // Seznam nálezů stojí kousek nad tlačítkem, takže stačí na něj ukázat.
  const issues = approvalItem.value?.jmhz_work_summary.preview?.issues.length ?? 0
  if (issues > 0) return t('payroll.time.jmhz.issues_blocked', { count: issues })
  return null
})

const categories: PayrollTimeCategory[] = [
  'regular',
  'overtime',
  'night',
  'weekend',
  'holiday',
  'difficult_environment',
]

// V docházce se vypisuje název vztahu, ne jeho technický kód — dva vztahy téhož
// člověka se jinak lišily jen řetězci typu „legacy" a „ZAM-2".
function relationLabel(type: string): string {
  return t(`payroll.people.relations.${type}`)
}

/*
 * Hledání podle jména nebo kódu (Q8-18). Mřížka má 25 řádků na stránku
 * a firma stovky vztahů — konkrétního člověka šlo dosud najít jen proklikem
 * z karty. Hledá server, ať se najde i člověk z jiné stránky.
 */
const nameSearch = ref('')
let nameSearchTimer: ReturnType<typeof setTimeout> | null = null

function searchArgs(): [] | [string] {
  const value = nameSearch.value.trim()
  return value === '' ? [] : [value]
}

const overviewKey = computed(() => JSON.stringify([period.value, incompleteOnly.value, offset.value, focusEmploymentId.value, nameSearch.value.trim()]))
const loadedOverviewKey = ref<string | null>(null)
const currentOverview = computed(() => loadedOverviewKey.value === overviewKey.value)
let overviewSequence = 0

watch(nameSearch, () => {
  if (nameSearchTimer) clearTimeout(nameSearchTimer)
  nameSearchTimer = setTimeout(() => {
    offset.value = 0
    void load()
  }, 300)
})

async function load() {
  const sequence = ++overviewSequence
  const requestedKey = overviewKey.value
  loading.value = true
  loadFailed.value = false
  try {
    const data = await payrollApi.timeMonth(
      period.value,
      incompleteOnly.value,
      { limit: pageSize, offset: offset.value },
      focusEmploymentId.value,
      ...searchArgs(),
    )
    if (sequence !== overviewSequence || requestedKey !== overviewKey.value) return
    overview.value = data
    total.value = data.total
    const selectable = currentOverview.value ? new Set(data.items.filter(item => item.month.status === 'open').map(item => item.employment.id)) : null
    selectedEmploymentIds.value = selectable === null ? [] : selectedEmploymentIds.value.filter(id => selectable.has(id))
    loadedOverviewKey.value = requestedKey
    // Proklik z mzdového běhu („Otevřít docházku a schválit měsíc") rovnou
    // nabídne hromadné schválení všech otevřených měsíců.
    if (payrollQueryValue(route.query, 'approve') === 'all') {
      const { approve: _approve, ...query } = route.query
      void router.replace({ query })
      if (canApprove.value && openTotal.value > 0) void approveAllOpen()
    }
    if (payrollQueryValue(route.query, 'confirm_jmhz') === '1' && focusEmploymentId.value !== null) {
      const focusedMonth = overview.value.items.find(item => item.employment.id === focusEmploymentId.value)
      if (canApprove.value && focusedMonth?.month.status === 'open') {
        const { confirm_jmhz: _confirmation, ...query } = route.query
        void router.replace({ query })
        openApproval(focusedMonth)
      }
    }
    // Předvybraný vztah má přednost před prvním v seznamu — jinak by odkaz
    // z karty zúžil tabulku, ale editor otevřel někoho jiného.
    const focused = focusEmploymentId.value !== null
      && overview.value.items.some(item => item.employment.id === focusEmploymentId.value)
      ? focusEmploymentId.value
      : null
    if (focused !== null) {
      employmentId.value = focused
    } else if (!employmentId.value && overview.value.items.length > 0) {
      employmentId.value = overview.value.items[0].employment.id
    }
  } catch (error: any) {
    if (sequence !== overviewSequence || requestedKey !== overviewKey.value) return
    // `overview` zůstává, jak bylo — prázdná docházka a nenačtená docházka
    // vypadaly na obrazovce stejně.
    loadFailed.value = true
    toast.error(error?.response?.data?.error?.message || t('payroll.time.load_failed'))
  } finally {
    if (sequence === overviewSequence) loading.value = false
  }
}

function goToPage(nextPage: number) {
  offset.value = Math.max(0, (nextPage - 1) * pageSize)
  void load()
}

// Změna období nebo zúžení mění obsah seznamu, takže stránka musí na začátek —
// jinak by se uživatel po přepnutí měsíce ocitl na prázdné páté straně.
function reload() {
  offset.value = 0
  void load()
  // V rozsahu „Rok" určuje vybrané období, o který rok jde — přepnutí měsíce
  // proto musí přenačíst i historii, jinak by hlavička hlásila jiný rok, než
  // jaký je ve výpisu.
  if (historyVisible.value) {
    historyOffset.value = 0
    void loadHistory()
  }
}

function changePeriod() {
  if (route.query.period !== period.value) void router.replace({ query: { ...route.query, period: period.value } })
  reload()
}

watch(() => route.query.period, () => {
  const next = payrollQueryPeriod(route.query, period.value)
  if (period.value === next) return
  period.value = next
  reload()
})

/*
 * Editor si drží POSLEDNÍ zadaný den, ne první den měsíce.
 *
 * Why: dokud se datum po každém otevření přepsalo na `${period}-01`, znamenal
 * zápis dvanácti dnů čtyřiadvacet ručních přepsání data. Běžný případ teď řeší
 * mřížka; tenhle editor zůstává na výjimky (směna přes půlnoc, přestávky,
 * příplatkové kategorie), ale ani u výjimek nemá smysl datum zahazovat.
 */
const lastEditorTimes = ref<{ date: string; start: string; end: string } | null>(null)

function setDefaultTimes() {
  const remembered = lastEditorTimes.value
  const day = remembered && remembered.date.startsWith(`${period.value}-`)
    ? remembered.date
    : `${period.value}-01`
  startsAt.value = `${day}T${remembered?.start ?? '08:00'}`
  endsAt.value = `${day}T${remembered?.end ?? '16:30'}`
}

function openEditor(item?: PayrollTimeOverviewItem) {
  if (item) employmentId.value = item.employment.id
  editingRecord.value = null
  setDefaultTimes()
  editorTrigger = document.activeElement instanceof HTMLElement ? document.activeElement : null
  editorOpen.value = true
}

function closeEditor(): void {
  editorOpen.value = false
  const trigger = editorTrigger
  editorTrigger = null
  void nextTick(() => trigger?.focus({ preventScroll: true }))
}

/**
 * Konec už posunul někdo jiný (Uložit a další den, úprava zápisu) — watcher
 * níž ho nesmí posunout podruhé, jinak směna 08:00–16:30 skončí o den později.
 */
let endAlreadyShifted = false

function setEditorRange(start: string, end: string) {
  if (start !== startsAt.value) endAlreadyShifted = true
  startsAt.value = start
  endsAt.value = end
}

/*
 * Zápisy vybraného vztahu v měsíci — aby šla chybná směna najít, opravit
 * (nová revize přes `supersedes_id`) nebo zrušit. Dřív stránka ukazovala jen
 * souhrn a počet směn, takže 32hodinová směna šla opravit jen v databázi.
 */
type TimeRecordKind = 'shift' | 'entry'
interface TimeRecordRow {
  kind: TimeRecordKind
  id: number
  rowVersion: number
  startsAt: string
  endsAt: string
  timezone: string
  netMinutes: number
  label: string
  tooLong: boolean
  inactive: boolean
}
const editingRecord = ref<{ kind: TimeRecordKind; id: number; rowVersion: number } | null>(null)
const cancelCandidate = ref<{
  row: Pick<TimeRecordRow, 'kind' | 'id' | 'rowVersion' | 'startsAt' | 'endsAt' | 'timezone' | 'label'>
  employmentId: number
  monthRowVersion: number
  gridDate?: string
} | null>(null)

const selectedRecords = computed<TimeRecordRow[]>(() => {
  const item = selected.value
  if (!item) return []
  const span = (start: string, end: string) => (Date.parse(end) - Date.parse(start)) / 60_000
  const rows: TimeRecordRow[] = [
    ...(item.shifts ?? []).map(shift => ({
      kind: 'shift' as const,
      inactive: false,
      id: shift.id,
      rowVersion: shift.row_version,
      startsAt: shift.starts_at,
      endsAt: shift.ends_at,
      timezone: shift.timezone_name,
      netMinutes: shift.net_minutes,
      label: t('payroll.time.records.shift'),
      tooLong: span(shift.starts_at, shift.ends_at) > 12 * 60,
    })),
    ...(item.entries ?? []).map(entry => ({
      kind: 'entry' as const,
      inactive: !usesDailyEntries(item),
      id: entry.id,
      rowVersion: entry.row_version,
      startsAt: entry.starts_at,
      endsAt: entry.ends_at,
      timezone: entry.timezone_name,
      netMinutes: entry.net_minutes,
      label: t(`payroll.time.category.${entry.category}`),
      tooLong: span(entry.starts_at, entry.ends_at) > 12 * 60,
    })),
  ]
  return rows.sort((left, right) => Date.parse(left.startsAt) - Date.parse(right.startsAt))
})

function formatRecordRange(row: Pick<TimeRecordRow, 'startsAt' | 'endsAt' | 'timezone'>): string {
  const start = payrollIsoToWallTime(row.startsAt, row.timezone)
  const end = payrollIsoToWallTime(row.endsAt, row.timezone)
  const day = (value: string) => `${Number(value.slice(8, 10))}. ${Number(value.slice(5, 7))}.`
  return start.slice(0, 10) === end.slice(0, 10)
    ? `${day(start)} ${start.slice(11)}–${end.slice(11)}`
    : `${day(start)} ${start.slice(11)} – ${day(end)} ${end.slice(11)}`
}

function editRecord(row: TimeRecordRow) {
  const item = selected.value
  if (!item || row.inactive) return
  recordType.value = row.kind
  timezone.value = row.timezone
  if (row.kind === 'shift') {
    const shift = item.shifts.find(candidate => candidate.id === row.id)
    if (!shift) return
    breakMinutes.value = shift.break_minutes
    remoteWork.value = shift.remote_work
    standbyMinutes.value = shift.standby_minutes
    publish.value = shift.status === 'published'
  } else {
    const entry = item.entries.find(candidate => candidate.id === row.id)
    if (!entry) return
    breakMinutes.value = entry.break_minutes
    category.value = entry.category
  }
  setEditorRange(
    payrollIsoToWallTime(row.startsAt, row.timezone),
    payrollIsoToWallTime(row.endsAt, row.timezone),
  )
  editingRecord.value = { kind: row.kind, id: row.id, rowVersion: row.rowVersion }
}

async function unpublishShifts(item: PayrollTimeOverviewItem) {
  const count = publishedShiftCount(item)
  if (saving.value || !canWrite.value || item.month.status !== 'open' || count === 0) return
  const month = period.value
  if (!window.confirm(t('payroll.time.unpublish_shifts.confirm', {
    name: item.employment.full_name,
    period: month,
    count,
  }))) return

  saving.value = true
  try {
    const result = await payrollApi.unpublishTimeShifts(month, {
      employment_id: item.employment.id,
      row_version: item.month.row_version,
    })
    toast.success(t('payroll.time.unpublish_shifts.done', { count: result.unpublished_shift_ids.length }))
    if (selected.value?.employment.id === item.employment.id
      && editingRecord.value?.kind === 'shift'
      && result.unpublished_shift_ids.includes(editingRecord.value.id)) {
      editingRecord.value = null
    }
    await load()
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.time.unpublish_shifts.failed')))
  } finally {
    saving.value = false
  }
}

function openRecordCancellation(row: TimeRecordRow) {
  const item = selected.value
  if (!item || row.inactive) return
  cancelCandidate.value = { row, employmentId: item.employment.id, monthRowVersion: item.month.row_version }
}

async function confirmCancelRecord() {
  const candidate = cancelCandidate.value
  if (!candidate || !canWrite.value) return
  const { row, employmentId, monthRowVersion, gridDate } = candidate
  saving.value = true
  try {
    await payrollApi.cancelTimeRecord(row.kind === 'shift' ? 'shifts' : 'entries', row.id, {
      employment_id: employmentId,
      row_version: row.rowVersion,
      month_row_version: monthRowVersion,
    })
    toast.success(t('payroll.time.records.cancelled'))
    if (editingRecord.value?.id === row.id && editingRecord.value.kind === row.kind) {
      editingRecord.value = null
    }
    cancelCandidate.value = null
    if (gridDate) {
      const key = gridKey(employmentId, gridDate)
      delete gridDrafts.value[key]
      delete gridCellErrors.value[key]
    }
    await load()
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.time.records.cancel_failed'))
  } finally {
    saving.value = false
  }
}

/**
 * Změna dne u začátku přesune i konec.
 *
 * Why: směna přes půlnoc je výjimka, jeden den je pravidlo — jenže datum se
 * zadává dvakrát a druhé zůstávalo na původním dni. Vznikl tak zápis od 5. 8.
 * do 1. 8., tedy záporná délka, kterou musel odchytit až server. Kdo směnu
 * přes půlnoc opravdu píše, přepíše si datum konce po svém; tohle jen srovná
 * výchozí stav.
 *
 * Posouvá se o TOLIK DNÍ, o kolik se posunul začátek, ne na tentýž den —
 * u noční směny se tím zachová, že konec je den po začátku.
 */
watch(startsAt, (nove, stare) => {
  const novyDen = nove.slice(0, 10)
  const staryDen = stare?.slice(0, 10) ?? ''
  if (endAlreadyShifted) {
    endAlreadyShifted = false
    return
  }
  if (novyDen === '' || novyDen === staryDen || endsAt.value === '') return
  const posun = dayDifference(staryDen, novyDen)
  if (posun === null) return
  endsAt.value = `${shiftDay(endsAt.value.slice(0, 10), posun)}T${endsAt.value.slice(11)}`
})

function dayDifference(from: string, to: string): number | null {
  const left = Date.parse(`${from}T00:00:00Z`)
  const right = Date.parse(`${to}T00:00:00Z`)
  if (Number.isNaN(left) || Number.isNaN(right)) return null
  return Math.round((right - left) / 86_400_000)
}

function shiftDay(day: string, days: number): string {
  const base = Date.parse(`${day}T00:00:00Z`)
  if (Number.isNaN(base)) return day
  return new Date(base + days * 86_400_000).toISOString().slice(0, 10)
}

/**
 * „Uložit a další den" — zápis se uloží, editor zůstane otevřený a posune se
 * o den. Bez toho stálo pět výjimek v měsíci pět otevření editoru.
 */
async function saveRecordAndContinue() {
  const beforeStart = startsAt.value
  const beforeEnd = endsAt.value
  // Neuložený den se nepřeskakuje: chyba by jinak zmizela spolu s ním.
  if (!await saveRecord(true)) return
  if (editorOpen.value && selected.value) {
    const next = payrollEditorNextWorkday(
      beforeStart,
      beforeEnd,
      period.value,
      payrollDayPlans(selected.value, payrollMonthDays(period.value), GRID_FALLBACK_MINUTES),
    )
    setEditorRange(next.startsAt, next.endsAt)
  }
}

async function saveRecord(keepOpen = false): Promise<boolean> {
  if (!selected.value) return false
  // Oprava existujícího zápisu je nová revize téhož druhu; při přepnutí druhu
  // (směna ↔ skutečnost) jde o nový zápis a původní zůstává.
  const editing = editingRecord.value?.kind === recordType.value ? editingRecord.value : null
  const common = {
    employment_id: selected.value.employment.id,
    starts_at: payrollWallTimeToIso(startsAt.value, timezone.value),
    ends_at: payrollWallTimeToIso(endsAt.value, timezone.value),
    timezone: timezone.value,
    break_minutes: breakMinutes.value,
    row_version: editing?.rowVersion ?? 0,
    month_row_version: selected.value.month.row_version,
    supersedes_id: editing?.id ?? null,
  }
  saving.value = true
  try {
    if (recordType.value === 'shift') {
      await payrollApi.saveShift({
        ...common,
        calendar_id: selected.value.calendar?.id ?? null,
        remote_work: remoteWork.value,
        standby_minutes: standbyMinutes.value,
        publish: publish.value,
      })
    } else {
      await payrollApi.saveTimeEntry({
        ...common,
        category: category.value,
        // Prázdno se posílá jako `null`, ne jako nula: dosavadní chování
        // (rozhoduje obvyklý počet vlivů na zásadě vztahu) tím zůstává beze změny.
        difficulty_factor_count: difficultyFactorsVisible.value && difficultyFactorCount.value !== ''
          ? difficultyFactorCount.value
          : null,
      })
    }
    toast.success(t('payroll.time.saved'))
    editingRecord.value = null
    lastEditorTimes.value = {
      date: startsAt.value.slice(0, 10),
      start: startsAt.value.slice(11, 16),
      end: endsAt.value.slice(11, 16),
    }
    if (!keepOpen) closeEditor()
    await load()
    return true
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.time.save_failed'))
    return false
  } finally {
    saving.value = false
  }
}

async function createCalendar(item: PayrollTimeOverviewItem) {
  saving.value = true
  try {
    // Bez kalendáře ho server složí z týdenní pracovní doby v podmínkách vztahu
    // od prvního dne vztahu v měsíci; pevný rozvrh 5 × 8 h dával zaměstnání
    // malého rozsahu fond plného úvazku a nástup uprostřed měsíce nepokryl.
    await payrollApi.saveTimeCalendar(item.employment.id, {
      from_terms: true,
      period: period.value,
      ...(item.calendar ? {
        new_version: true,
        row_version: item.calendar.row_version,
        month_row_version: item.month.row_version,
      } : {}),
    })
    toast.success(t('payroll.time.calendar.saved'))
    await load()
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.time.calendar.failed'))
  } finally {
    saving.value = false
  }
}

/** Shodné s PayrollEmploymentCalendarProvisioner: dohody a orgány kalendář z úvazku nedostávají. */
const CALENDAR_FROM_TERMS_RELATIONS = ['employment', 'small_scale_employment']
function missingCalendar(item: PayrollTimeOverviewItem): boolean {
  return !item.calendar
    && item.month.status === 'open'
    && CALENDAR_FROM_TERMS_RELATIONS.includes(item.employment.relation_type)
}
const missingCalendarItems = computed(() => visibleItems.value.filter(missingCalendar))
const missingCalendarHasMore = computed(() => total.value > visibleItems.value.length)
const calendarFailures = ref<Array<{ id: number; name: string; message: string }>>([])

async function createMissingCalendars() {
  if (saving.value) return
  saving.value = true
  calendarFailures.value = []
  const requestedPeriod = period.value
  const failures: Array<{ id: number; name: string; message: string }> = []
  let created = 0
  try {
    const items = missingCalendarHasMore.value
      ? (await loadAllOpenItems()).filter(missingCalendar)
      : missingCalendarItems.value
    for (const item of items) {
      try {
        await payrollApi.saveTimeCalendar(item.employment.id, { from_terms: true, period: requestedPeriod })
        created += 1
      } catch (error: any) {
        failures.push({
          id: item.employment.id,
          name: item.employment.full_name,
          message: error?.response?.data?.error?.message || t('payroll.time.calendar.failed'),
        })
      }
    }
    if (created > 0) toast.success(t('payroll.time.calendar.bulk_created', { count: created }))
    if (requestedPeriod !== period.value) return
    calendarFailures.value = failures
    await load()
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.time.load_failed'))
  } finally {
    saving.value = false
  }
}
watch(period, () => { calendarFailures.value = [] })

function openApproval(item: PayrollTimeOverviewItem) {
  const preview = item.jmhz_work_summary.preview
  const suggestions = preview?.suggestions
  approvalItem.value = item
  approvalStandardFund.value = suggestions?.standard_fund_hours ?? ''
  approvalAgreedFund.value = suggestions?.agreed_fund_hours ?? ''
  approvalWeeklyWork.value = suggestions?.weekly_work_hours ?? ''
  approvalWorked.value = suggestions?.worked_hours ?? ''
  /*
   * Předvyplňuje se jen to, co SERVER umí doložit z evidence.
   *
   * Měsíc bez absencí: obě otázky „ne", čtyři čísla z návrhu — jeden klik.
   *
   * Měsíc s dovolenou, nemocí, ošetřovným nebo překážkou v práci: server
   * hodiny dopočítá z týchž publikovaných směn, ze kterých vznikla náhrada
   * mzdy, a pošle je v návrhu. Dřív tu účetní osm čísel opisovala ručně a
   * když je nechala prázdná, shodila tím měsíční hlášení celé firmy.
   * Potvrzení se NEPŘESKAKUJE — hodnoty jsou předvyplněné, odeslat je musí
   * pořád člověk.
   *
   * Zůstane-li návrh nezodpovězený (`unworked_hours_occurred === null`),
   * měsíc obsahuje absenci, kterou modul neumí doložit; pak se nevyplňuje
   * nic a rozhodnutí je na účetní jako dosud. Bezabsenční měsíc má odpověď
   * „ne" i tehdy, když návrh interakce vůbec nepřišel — plyne rovnou
   * z `requires_unworked_hours_followup`.
   */
  // Stejné předvyplnění jako hromadné schválení (timeApprovalConditional).
  const conditional = suggestedConditional(preview)
  clearConditionalValues()
  approvalUnworkedOccurred.value = conditional.unworkedOccurred
  approvalObstaclesOccurred.value = conditional.obstaclesOccurred
  approvalUnworkedTotal.value = conditional.hours.unworked_total_hours ?? ''
  approvalUnworkedPaid.value = conditional.hours.unworked_paid_hours ?? ''
  approvalDpnWithoutCompensation.value = conditional.hours.dpn_without_employer_compensation_hours ?? ''
  approvalDpnWithCompensation.value = conditional.hours.dpn_with_employer_compensation_hours ?? ''
  approvalVacation.value = conditional.hours.vacation_hours ?? ''
  approvalCare.value = conditional.hours.care_hours ?? ''
  for (const block of RARE_ABSENCE_BLOCKS) {
    approvalRareAbsences.value[block.key] = conditional.hours[block.suggestion] ?? ''
  }
  approvalEmployeeObstacle.value = conditional.hours.employee_obstacle_paid_hours ?? ''
  approvalEmployerObstacle.value = conditional.hours.employer_obstacle_hours ?? ''
  approvalNote.value = ''
}

/**
 * „Odpracoval přesně předepsaný fond."
 *
 * Why: u vztahu, kde se docházka nesleduje — typicky jednatel-společník —
 * účetní nemá co opisovat. Odpracované hodiny se rovnají sjednanému fondu,
 * neodpracované hodiny žádné nejsou a překážky v práci taky ne. Vyplňovat to
 * ručně po jednom poli znamená přepisovat číslo, které aplikace už zná,
 * a u čtyř polí plus dvou otázek se to plete.
 *
 * Zákonný fond (10259) tlačítko neřeší — ten předvyplňuje server ze zákonné
 * týdenní doby a svátků, takže v poli už stojí.
 */
function fillWorkedAsAgreed() {
  approvalWorked.value = approvalAgreedFund.value
  approvalUnworkedOccurred.value = false
  approvalObstaclesOccurred.value = false
  clearConditionalValues()
}

/**
 * Které z vzácných bloků dialog vůbec ukáže.
 *
 * Rozhoduje evidence měsíce, ne domněnka: server v náhledu posílá druhy
 * nepřítomnosti, které v měsíci skutečně jsou. Firma bez rodičovské ani
 * neplaceného volna tak nevidí o pole víc než dřív.
 */
const visibleRareAbsenceBlocks = computed(() => {
  const types = approvalItem.value?.jmhz_work_summary.preview?.absence_types ?? []
  return RARE_ABSENCE_BLOCKS.filter(block =>
    (block.key !== 'holiday_time_off' || supportsHolidayTimeOff(approvalItem.value?.jmhz_work_summary.preview))
    && block.absenceTypes.some(type => types.includes(type)))
})

function clearConditionalValues() {
  approvalUnworkedTotal.value = ''
  approvalUnworkedPaid.value = ''
  approvalDpnWithoutCompensation.value = ''
  approvalDpnWithCompensation.value = ''
  approvalVacation.value = ''
  approvalCare.value = ''
  approvalEmployeeObstacle.value = ''
  approvalEmployerObstacle.value = ''
  for (const block of RARE_ABSENCE_BLOCKS) {
    approvalRareAbsences.value[block.key] = ''
  }
}

function setUnworkedOccurred(value: boolean) {
  const previous = approvalUnworkedOccurred.value
  approvalUnworkedOccurred.value = value
  if (!value) {
    approvalObstaclesOccurred.value = false
    clearConditionalValues()
  } else if (previous === false) {
    approvalObstaclesOccurred.value = null
  }
}

function setObstaclesOccurred(value: boolean) {
  approvalObstaclesOccurred.value = value
  if (!value) {
    approvalEmployeeObstacle.value = ''
    approvalEmployerObstacle.value = ''
  }
}

function optionalHours(value: string): string | null {
  const normalized = value.trim()
  return normalized === '' ? null : normalized
}

/*
 * ─── Limity přesčasu podle § 93 zákoníku práce ──────────────────────────────
 *
 * Věty pro uživatele skládá backend (`overtime_limits.findings[].message`),
 * protože nesou konkrétní čísla a odkaz na odstavec zákona — překládat je přes
 * `t()` by znamenalo držet právní text na dvou místech. Tady zůstává jen rámec
 * kolem nich: nadpis, souhrn čerpání a evidence souhlasu.
 */
const consentItem = ref<PayrollTimeOverviewItem | null>(null)
const consentValidFrom = ref('')
const consentValidTo = ref('')
const consentReference = ref('')
const consentNote = ref('')
const consentError = ref('')

const consentBlockedReason = computed<string | null>(() =>
  consentValidFrom.value === '' ? t('payroll.time.overtime.consent_blocked_no_date') : null,
)

/**
 * Upozornění na PŘEDVYPLNĚNÉ datum účinnosti.
 *
 * Souhlas, zákaz, náhradní volno i vyrovnávací období se předvyplňují prvním
 * dnem PROHLÍŽENÉHO měsíce. To je pohodlné (nejčastěji se zapisuje k měsíci,
 * který mám na obrazovce) a stálo by to jinak jedno kliknutí navíc u každého
 * člověka, ale u souhlasu podle § 93 odst. 3 to není kosmetika: dny, které
 * souhlas nekryje, se poměřují s NAŘÍZENÝM přesčasem (8 h/týden, 150 h/rok)
 * místo dohodnutého. Kdo souhlas dopisuje zpětně a jen odklepne předvyplněnou
 * hodnotu, oreže si vlastní evidenci o měsíce, aniž by to viděl.
 *
 * Datum se proto NEMAŽE (to by přidalo krok všem), ale dokud drží
 * předvyplněnou hodnotu, je pod polem věta, co ta hodnota znamená. Když se
 * navíc prohlíží jiný měsíc než ten aktuální — právě ta situace, kdy past
 * kousne — je věta důraznější.
 */
const browsingOtherMonth = computed(() => period.value !== localPayrollPeriod())

function prefilledDateNotice(value: string): string | null {
  if (value !== `${period.value}-01`) return null
  return browsingOtherMonth.value
    ? t('payroll.time.overtime.prefilled_date_other_month', { period: period.value })
    : t('payroll.time.overtime.prefilled_date')
}

function prefilledDateClass(value: string): string {
  return value === `${period.value}-01` && browsingOtherMonth.value
    ? 'mt-1 block text-xs text-warning-700'
    : 'mt-1 block text-xs text-neutral-500'
}

function overtimeWarnings(item: PayrollTimeOverviewItem) {
  return item.overtime_limits?.findings.filter(finding => finding.severity === 'warning') ?? []
}

/*
 * Porušený zákaz (mladistvý, těhotenství, péče o dítě do 1 roku, kratší
 * pracovní doba) není totéž co překročený limit — bez ruční výjimky se běh
 * neschválí, takže se panel obarvuje jinak než u pouhého varování.
 */
function overtimeProhibitions(item: PayrollTimeOverviewItem) {
  return item.overtime_limits?.findings.filter(finding => finding.requires_override && finding.actual_minutes !== null) ?? []
}

function overtimePanelClass(item: PayrollTimeOverviewItem): string {
  if (overtimeProhibitions(item).length) {
    return 'border-danger-500/50 bg-danger-50 text-danger-700'
  }
  if (overtimeWarnings(item).length) {
    return 'border-warning-500/40 bg-warning-50 text-warning-700'
  }
  return 'border-neutral-200 bg-neutral-50 text-neutral-600'
}

function overtimeVisible(item: PayrollTimeOverviewItem): boolean {
  const limits = item.overtime_limits
  if (!limits) return false
  return limits.findings.length > 0
    || (limits.ordered_year_minutes !== null && limits.ordered_year_minutes > 0)
    || (limits.agreed_year_minutes !== null && limits.agreed_year_minutes > 0)
}

/** § 93 odst. 4 a 5 — stav klouzavého okna včetně vyňatého náhradního volna. */
function overtimeAveragingSummary(item: PayrollTimeOverviewItem): string {
  const limits = item.overtime_limits
  if (!limits || limits.averaging_from === null || limits.averaging_to === null) return ''
  if (limits.averaging_minutes === null) return t('payroll.time.overtime.averaging_unknown')
  const parts = [t('payroll.time.overtime.averaging_summary', {
    weeks: limits.averaging_weeks,
    from: formatDate(limits.averaging_from),
    to: formatDate(limits.averaging_to),
    used: formatPayrollMinutes(limits.averaging_minutes),
    limit: formatPayrollMinutes(limits.averaging_limit_minutes),
  })]
  if (limits.averaging_compensated_minutes !== null && limits.averaging_compensated_minutes > 0) {
    parts.push(t('payroll.time.overtime.averaging_compensated', {
      minutes: formatPayrollMinutes(limits.averaging_compensated_minutes),
    }))
  }
  parts.push(limits.averaging_basis === 'collective_agreement'
    ? t('payroll.time.overtime.averaging_collective', {
      reference: limits.averaging_reference ?? '',
    })
    : t('payroll.time.overtime.averaging_statutory'))
  return parts.join(' ')
}

function overtimeYearSummary(item: PayrollTimeOverviewItem): string {
  const limits = item.overtime_limits
  if (!limits) return ''
  if (limits.ordered_year_minutes === null) return t('payroll.time.overtime.year_unknown')
  return t('payroll.time.overtime.year_summary', {
    used: formatPayrollMinutes(limits.ordered_year_minutes),
    limit: formatPayrollMinutes(limits.ordered_year_limit_minutes),
  })
}

function overtimeConsentSummary(item: PayrollTimeOverviewItem): string {
  const consents = item.overtime_consents
  if (!consents.length) return t('payroll.time.overtime.consent_missing')
  const open = consents.find(consent => consent.valid_to === null)
  return open
    ? t('payroll.time.overtime.consent_open', { from: formatDate(open.valid_from) })
    : t('payroll.time.overtime.consent_until', {
      from: formatDate(consents[consents.length - 1].valid_from),
      to: formatDate(consents[consents.length - 1].valid_to),
    })
}

function openConsent(item: PayrollTimeOverviewItem) {
  consentItem.value = item
  consentValidFrom.value = `${period.value}-01`
  consentValidTo.value = ''
  consentReference.value = ''
  consentNote.value = ''
  consentError.value = ''
}

function closeConsent() {
  consentItem.value = null
  consentError.value = ''
}

async function saveConsent() {
  const item = consentItem.value
  if (!item || consentBlockedReason.value) return
  saving.value = true
  consentError.value = ''
  try {
    await payrollApi.saveOvertimeConsent({
      employment_id: item.employment.id,
      valid_from: consentValidFrom.value,
      valid_to: consentValidTo.value === '' ? null : consentValidTo.value,
      document_reference: consentReference.value.trim() === '' ? null : consentReference.value.trim(),
      note: consentNote.value.trim() === '' ? null : consentNote.value.trim(),
      row_version: 0,
    })
    toast.success(t('payroll.time.overtime.consent_saved'))
    closeConsent()
    await load()
  } catch (error: any) {
    consentError.value = error?.response?.data?.error?.message
      || t('payroll.time.overtime.consent_failed')
  } finally {
    saving.value = false
  }
}

/*
 * ─── Zákazy práce přesčas (§ 240 odst. 3) ───────────────────────────────────
 *
 * Mladistvost se nezapisuje — plyne z data narození (§ 350 odst. 2). Zapisuje
 * se jen to, co modul odjinud nezná: těhotenství a péče o dítě mladší 1 roku.
 */
const protectionItem = ref<PayrollTimeOverviewItem | null>(null)
const protectionKind = ref<PayrollOvertimeProtectionKind>('pregnancy')
const protectionValidFrom = ref('')
const protectionValidTo = ref('')
const protectionReference = ref('')
const protectionNote = ref('')
const protectionError = ref('')

const protectionBlockedReason = computed<string | null>(() =>
  protectionValidFrom.value === '' ? t('payroll.time.overtime.protection_blocked_no_date') : null,
)

function openProtection(item: PayrollTimeOverviewItem) {
  protectionItem.value = item
  protectionKind.value = 'pregnancy'
  protectionValidFrom.value = `${period.value}-01`
  protectionValidTo.value = ''
  protectionReference.value = ''
  protectionNote.value = ''
  protectionError.value = ''
}

function closeProtection() {
  protectionItem.value = null
  protectionError.value = ''
}

async function saveProtection() {
  const item = protectionItem.value
  if (!item || protectionBlockedReason.value) return
  saving.value = true
  protectionError.value = ''
  try {
    await payrollApi.saveOvertimeProtection({
      employment_id: item.employment.id,
      protection: protectionKind.value,
      valid_from: protectionValidFrom.value,
      valid_to: protectionValidTo.value === '' ? null : protectionValidTo.value,
      document_reference: protectionReference.value.trim() === '' ? null : protectionReference.value.trim(),
      note: protectionNote.value.trim() === '' ? null : protectionNote.value.trim(),
      row_version: 0,
    })
    toast.success(t('payroll.time.overtime.protection_saved'))
    closeProtection()
    await load()
  } catch (error: any) {
    protectionError.value = error?.response?.data?.error?.message
      || t('payroll.time.overtime.protection_failed')
  } finally {
    saving.value = false
  }
}

/*
 * ─── Náhradní volno za přesčas (§ 93 odst. 5) ───────────────────────────────
 *
 * Klíčem je den PŘESČASU, ne den čerpání volna — z vyrovnávacího okna vypadává
 * odpracovaný přesčas, ne volno.
 */
const compensationItem = ref<PayrollTimeOverviewItem | null>(null)
const compensationDate = ref('')
const compensationMinutes = ref('')
const compensationGrantedOn = ref('')
const compensationReference = ref('')
const compensationNote = ref('')
const compensationError = ref('')

const compensationBlockedReason = computed<string | null>(() => {
  if (compensationDate.value === '') return t('payroll.time.overtime.compensation_blocked_no_date')
  const minutes = Number(compensationMinutes.value)
  if (!Number.isInteger(minutes) || minutes <= 0) {
    return t('payroll.time.overtime.compensation_blocked_no_minutes')
  }
  return null
})

function openCompensation(item: PayrollTimeOverviewItem) {
  compensationItem.value = item
  compensationDate.value = `${period.value}-01`
  compensationMinutes.value = ''
  compensationGrantedOn.value = ''
  compensationReference.value = ''
  compensationNote.value = ''
  compensationError.value = ''
}

function closeCompensation() {
  compensationItem.value = null
  compensationError.value = ''
}

async function saveCompensation() {
  const item = compensationItem.value
  if (!item || compensationBlockedReason.value) return
  saving.value = true
  compensationError.value = ''
  try {
    await payrollApi.saveOvertimeCompensation({
      employment_id: item.employment.id,
      overtime_date: compensationDate.value,
      minutes: Number(compensationMinutes.value),
      granted_on: compensationGrantedOn.value === '' ? null : compensationGrantedOn.value,
      document_reference: compensationReference.value.trim() === '' ? null : compensationReference.value.trim(),
      note: compensationNote.value.trim() === '' ? null : compensationNote.value.trim(),
      row_version: 0,
    })
    toast.success(t('payroll.time.overtime.compensation_saved'))
    closeCompensation()
    await load()
  } catch (error: any) {
    compensationError.value = error?.response?.data?.error?.message
      || t('payroll.time.overtime.compensation_failed')
  } finally {
    saving.value = false
  }
}

/*
 * ─── Vyrovnávací období (§ 93 odst. 4) ──────────────────────────────────────
 *
 * Firemní údaj, ne konstanta: nad 26 týdnů se smí jít „jen kolektivní
 * smlouvou", proto se u prodloužení vyžaduje odkaz na ni.
 */
const averagingOpen = ref(false)
const averagingPeriods = ref<PayrollOvertimeAveragingPeriod[]>([])
const averagingValidFrom = ref('')
const averagingValidTo = ref('')
const averagingWeeks = ref('26')
const averagingBasis = ref<PayrollOvertimeAveragingBasis>('statutory')
const averagingReference = ref('')
const averagingNote = ref('')
const averagingError = ref('')

const averagingBlockedReason = computed<string | null>(() => {
  if (averagingValidFrom.value === '') return t('payroll.time.overtime.averaging_blocked_no_date')
  const weeks = Number(averagingWeeks.value)
  if (!Number.isInteger(weeks) || weeks < 1) {
    return t('payroll.time.overtime.averaging_blocked_no_weeks')
  }
  if (averagingBasis.value === 'statutory' && weeks > 26) {
    return t('payroll.time.overtime.averaging_blocked_statutory_max')
  }
  if (averagingBasis.value === 'collective_agreement') {
    if (weeks > 52) return t('payroll.time.overtime.averaging_blocked_collective_max')
    if (averagingReference.value.trim() === '') {
      return t('payroll.time.overtime.averaging_blocked_no_reference')
    }
  }
  return null
})

async function openAveraging() {
  averagingOpen.value = true
  averagingError.value = ''
  averagingValidFrom.value = `${period.value}-01`
  averagingValidTo.value = ''
  averagingWeeks.value = '26'
  averagingBasis.value = 'statutory'
  averagingReference.value = ''
  averagingNote.value = ''
  try {
    averagingPeriods.value = await payrollApi.listOvertimeAveragingPeriods()
  } catch {
    averagingPeriods.value = []
    averagingError.value = t('payroll.time.overtime.averaging_load_failed')
  }
}

function closeAveraging() {
  averagingOpen.value = false
  averagingError.value = ''
}

async function saveAveraging() {
  if (averagingBlockedReason.value) return
  saving.value = true
  averagingError.value = ''
  try {
    await payrollApi.saveOvertimeAveragingPeriod({
      valid_from: averagingValidFrom.value,
      valid_to: averagingValidTo.value === '' ? null : averagingValidTo.value,
      weeks: Number(averagingWeeks.value),
      basis: averagingBasis.value,
      collective_agreement_reference: averagingBasis.value === 'collective_agreement'
        ? averagingReference.value.trim()
        : null,
      note: averagingNote.value.trim() === '' ? null : averagingNote.value.trim(),
      row_version: 0,
    })
    toast.success(t('payroll.time.overtime.averaging_saved'))
    closeAveraging()
    await load()
  } catch (error: any) {
    averagingError.value = error?.response?.data?.error?.message
      || t('payroll.time.overtime.averaging_failed')
  } finally {
    saving.value = false
  }
}

async function showWorkSource(item: PayrollTimeOverviewItem, target: string): Promise<void> {
  closeApproval()
  await nextTick()
  const selector = `[data-work-${target}="${item.employment.id}"]`
  const candidates = [...(pageRoot.value?.querySelectorAll<HTMLElement>(selector) ?? [])]
  const visible = candidates.find(element => element.getClientRects().length > 0)
  if (visible?.parentElement) revealField(selector, visible.parentElement)
}

function closeApproval() {
  approvalItem.value = null
  approvalStandardFund.value = ''
  approvalAgreedFund.value = ''
  approvalWeeklyWork.value = ''
  approvalWorked.value = ''
  approvalUnworkedOccurred.value = null
  approvalObstaclesOccurred.value = null
  clearConditionalValues()
  approvalNote.value = ''
}

async function approve() {
  const item = approvalItem.value
  const preview = item?.jmhz_work_summary.preview
  if (!item || !preview) return
  if (approvalBlockedReason.value !== null
    || approvalUnworkedOccurred.value === null
    || approvalObstaclesOccurred.value === null
  ) return
  saving.value = true
  try {
    await payrollApi.approveTimeMonth(period.value, {
      employment_id: item.employment.id,
      row_version: item.month.row_version,
      jmhz_work_summary: {
        source_snapshot_sha256: preview.source_snapshot_sha256,
        standard_fund_hours: approvalStandardFund.value.trim(),
        agreed_fund_hours: approvalAgreedFund.value.trim(),
        weekly_work_hours: approvalWeeklyWork.value.trim(),
        worked_hours: approvalWorked.value.trim(),
        unworked_hours_occurred: approvalUnworkedOccurred.value,
        work_obstacles_occurred: approvalObstaclesOccurred.value,
        unworked_total_hours: optionalHours(approvalUnworkedTotal.value),
        unworked_paid_hours: optionalHours(approvalUnworkedPaid.value),
        dpn_without_employer_compensation_hours:
          optionalHours(approvalDpnWithoutCompensation.value),
        dpn_with_employer_compensation_hours:
          optionalHours(approvalDpnWithCompensation.value),
        vacation_hours: optionalHours(approvalVacation.value),
        care_hours: optionalHours(approvalCare.value),
        employee_obstacle_paid_hours: optionalHours(approvalEmployeeObstacle.value),
        employer_obstacle_hours: optionalHours(approvalEmployerObstacle.value),
        maternity_hours: optionalHours(approvalRareAbsences.value.maternity),
        paternity_hours: optionalHours(approvalRareAbsences.value.paternity),
        parental_hours: optionalHours(approvalRareAbsences.value.parental),
        unpaid_leave_hours: optionalHours(approvalRareAbsences.value.unpaid_leave),
        unexcused_hours: optionalHours(approvalRareAbsences.value.unexcused),
        compensatory_time_off_hours: optionalHours(approvalRareAbsences.value.compensatory_time_off),
        ...(supportsHolidayTimeOff(item.jmhz_work_summary.preview)
          ? { holiday_time_off_hours: optionalHours(approvalRareAbsences.value.holiday_time_off) }
          : {}),
        confirmation_note: approvalNote.value.trim(),
      },
    })
    toast.success(t('payroll.time.approved'))
    approveFailures.value = []
    closeApproval()
    await load()
  } catch (error: any) {
    const failure = describeApproveFailure(error, item)
    approveFailures.value = [failure]
    toast.error(failure.message)
  } finally {
    saving.value = false
  }
}

/**
 * Schválení materializuje příplatky, takže selhává i na chybějícím PODKLADU,
 * ne jen na verzi. Kód z odpovědi se překlopí na větu „co chybí" a na cíl, kde
 * se to doplní — jinak uživatel vidí jen 409 a neví, kam jít.
 */
function describeApproveFailure(error: any, item: PayrollTimeOverviewItem) {
  const raw = error?.response?.data?.error?.code
  const code = APPROVE_ERROR_CODES.find(known => known === raw) ?? null
  return {
    code,
    message: code === null
      ? (error?.response?.data?.error?.message || t('payroll.time.approve_failed'))
      : t(`payroll.time.approve_errors.${code}`, { name: item.employment.full_name }),
    name: item.employment.full_name,
    employmentId: item.employment.id,
  }
}

function toggleSelection(employmentId: number) {
  selectedEmploymentIds.value = selectedEmploymentIds.value.includes(employmentId)
    ? selectedEmploymentIds.value.filter(id => id !== employmentId)
    : [...selectedEmploymentIds.value, employmentId]
}

function toggleAllVisible() {
  selectedEmploymentIds.value = allSelectableSelected.value
    ? []
    : selectableItems.value.map(item => item.employment.id)
}

/*
 * ─── Hromadné schválení docházky ────────────────────────────────────────────
 *
 * Dřív posílalo `approveTimeMonth` BEZ souhrnu JMHZ, zatímco schválení jednoho
 * vztahu jde přes modal s dvanácti poli. Měsíc se tak dal schválit dvěma
 * různě úplnými způsoby podle toho, kolik lidí bylo zaškrtnutých — a hromadná
 * cesta si tiše vybrala tu chudší.
 *
 * Souhrn se proto skládá i v dávce, ale JEN z toho, co je odvozené:
 *   · `agreed_fund_hours`, `weekly_work_hours`, `worked_hours` — návrh serveru
 *     pro TEN řádek (`preview.suggestions`),
 *   · IN07/IN08 (neodpracované hodiny, překážky) — server je odvozuje z toho,
 *     jestli měsíc obsahuje absence (`requires_unworked_hours_followup`).
 *     Řádek s absencí se do dávky NEVEZME: tam je odpověď lidské rozhodnutí,
 *     ne údaj z evidence, a odhadnout ji by znamenalo vyplnit hlášení ČSSZ za
 *     uživatele.
 *   · `standard_fund_hours` — zákonný měsíční fond. Server ho navrhuje
 *     (počítá se ze zákonné týdenní doby a svátků, takže je pro všechny
 *     v dávce stejný); dávka ho předvyplní a nechá přepsat jednou pro celou
 *     dávku, ne 500×.
 *
 * Nezpůsobilé řádky se nezahazují ani nezamlčí: vypíšou se jménem i důvodem,
 * aby bylo jasné, koho zbývá odbavit ručně.
 */
const bulkApprovalOpen = ref(false)
const bulkStandardFund = ref('')
const bulkNote = ref('')

type BulkExclusion = { name: string; employmentId: number; reason: string; fix: { to: RouteLocationRaw; label: string } | null }

const bulkSelectedItems = computed(() => bulkPool.value.filter(item =>
  selectedEmploymentIds.value.includes(item.employment.id),
))

function bulkExclusionReason(item: PayrollTimeOverviewItem): string | null {
  const preview = item.jmhz_work_summary?.preview
  if (!preview) return t('payroll.time.bulk.excluded.no_preview')
  // Náhled s nálezy server odmítne; dávka by jen vyrobila 422 za každý řádek.
  if (preview.issues.length > 0) {
    return [...new Set(groupWorkSummaryIssues(preview.issues)
      .map(issue => t(workSummaryRemediation(issue.code, item.employment.id, period.value).problemKey)))].join(' ')
  }
  // Měsíc s nepřítomností jde dávkou, když z návrhu serveru vznikne stejně
  // úplný souhrn jako v dialogu jednoho vztahu (timeApprovalConditional).
  const conditional = bulkConditionalBlocker(preview)
  if (conditional !== null) {
    return conditional === 'undetermined'
      ? t('payroll.time.bulk.excluded.absences_undetermined')
      : t('payroll.time.bulk.excluded.absences_incomplete')
  }
  const suggestions = preview.suggestions
  if (!suggestions.agreed_fund_hours
    || !suggestions.weekly_work_hours
    || !suggestions.worked_hours
  ) {
    return t('payroll.time.bulk.excluded.incomplete_suggestions')
  }
  return null
}

const bulkCandidates = computed(() =>
  bulkSelectedItems.value.filter(item => bulkExclusionReason(item) === null))

/**
 * Kam vede náprava vyřazeného měsíce: první nález s cílem nápravy, u absence,
 * kterou návrh neumí doložit, evidence nepřítomností. Jinak zůstává jen
 * schválení jednotlivě přímo z dialogu.
 */
function bulkExclusionFix(item: PayrollTimeOverviewItem): BulkExclusion['fix'] {
  const preview = item.jmhz_work_summary?.preview
  if (!preview) return null
  for (const issue of groupWorkSummaryIssues(preview.issues)) {
    const remediation = workSummaryRemediation(issue.code, item.employment.id, period.value)
    if (remediation.path) return { to: remediation.path, label: t(remediation.actionKey) }
  }
  // Práce ve dni celodenní nepřítomnosti: zápis práce smaže řádek mřížky na této
  // stránce, chybnou nepřítomnost oprava v evidenci nepřítomností.
  if (preview.issues.some(issue => issue.code === 'work_on_absence_day')
    || (preview.issues.length === 0 && bulkConditionalBlocker(preview) !== null)) {
    return { to: absenceRoute(item), label: t('payroll.time.guide.absence_action') }
  }
  return null
}

const bulkExclusions = computed<BulkExclusion[]>(() => bulkSelectedItems.value
  .map(item => ({ item, reason: bulkExclusionReason(item) }))
  .filter((row): row is { item: PayrollTimeOverviewItem; reason: string } =>
    row.reason !== null)
  .map(row => ({
    name: row.item.employment.full_name,
    employmentId: row.item.employment.id,
    reason: row.reason,
    fix: bulkExclusionFix(row.item),
  })))

const bulkBlockedReason = computed<string | null>(() => {
  if (bulkCandidates.value.length === 0) {
    return t('payroll.time.bulk.blocked_no_candidates')
  }
  if (bulkStandardFund.value.trim() === '') {
    return t('payroll.time.bulk.blocked_no_standard_fund')
  }
  return null
})

/*
 * Člen orgánu a společník (formulář cinnostKS) mají podle pokynů MPSV
 * stanovený fond 10259 nulový. Společné pole hromadného schválení je fond
 * plného úvazku pro ostatní vztahy; u nich se bere vlastní návrh serveru.
 */
const CORPORATE_BODY_RELATIONS = ['partner_dependent', 'statutory_body']

function isCorporateBodyRelation(relationType: string | null | undefined): boolean {
  return CORPORATE_BODY_RELATIONS.includes(relationType ?? '')
}

/*
 * Stanovený fond navrhuje server PODLE VZTAHU (stanovená týdenní doba 37,5
 * až 40 h), takže v dávce nemusí být pro všechny stejný. Dávka dřív vzala
 * návrh prvního řádku a vnutila ho všem: lidem na 40 h tak zapsala fond
 * vztahu na 37,5 h (C-11). Nezměněné pole teď znamená „návrh každého vztahu";
 * přepsaná hodnota platí pro celou dávku.
 */
const bulkStandardFundSuggested = ref('')

const bulkDistinctFunds = computed(() => [...new Set(bulkCandidates.value
  .filter(item => !isCorporateBodyRelation(item.employment.relation_type))
  .map(item => item.jmhz_work_summary?.preview?.suggestions.standard_fund_hours ?? '')
  .filter(value => value !== ''))])

function bulkStandardFundFor(item: PayrollTimeOverviewItem, override: string): string {
  const own = item.jmhz_work_summary?.preview?.suggestions.standard_fund_hours ?? null
  if (isCorporateBodyRelation(item.employment.relation_type)) return own ?? '0'
  return override === bulkStandardFundSuggested.value.trim() && own !== null ? own : override
}

function openBulkApproval() {
  if (bulkSelectedItems.value.length === 0) return
  // Návrh serveru je pro celý měsíc stejný, takže stačí vzít ho z prvního
  // způsobilého řádku. Prázdné pole tu dřív znamenalo opsat totéž číslo ručně.
  const fundSource = bulkCandidates.value.find(item => !isCorporateBodyRelation(item.employment.relation_type))
    ?? bulkCandidates.value[0]
  bulkStandardFund.value = fundSource
    ?.jmhz_work_summary?.preview?.suggestions.standard_fund_hours ?? ''
  bulkStandardFundSuggested.value = bulkStandardFund.value
  bulkNote.value = ''
  approveFailures.value = []
  bulkApprovalOpen.value = true
}

function closeBulkApproval() {
  bulkApprovalOpen.value = false
  bulkAllItems.value = null
}

/**
 * „Schválit měsíc všem" — výběr všech otevřených měsíců na stránce a rovnou
 * dávkový dialog. Dřív se hromadné schválení objevilo až po zaškrtnutí
 * řádků, takže účetní měsíc schvalovala člověka po člověku.
 */
async function approveAllOpen() {
  const requestedKey = overviewKey.value
  bulkAllItems.value = null
  if (openTotal.value > selectableItems.value.length) {
    saving.value = true
    try {
      const items = await loadAllOpenItems()
      if (requestedKey !== overviewKey.value) return
      bulkAllItems.value = items
    } catch (error: any) {
      toast.error(error?.response?.data?.error?.message || t('payroll.time.load_failed'))
      return
    } finally {
      saving.value = false
    }
  }
  selectedEmploymentIds.value = bulkPool.value.map(item => item.employment.id)
  openBulkApproval()
}

/*
 * Pracovní poměr, kde zapsaná práce spolu s nepřítomnostmi a svátky
 * nepokrývá fond (payrollMonthCoversFund). Hromadné schválení by do hlášení
 * ČSSZ poslalo méně odpracovaných hodin bez vysvětlení. Neblokuje se: dialog
 * to ukáže a nabídne doplnit chybějící dny podle kalendáře jedním klikem.
 * Dohody (DPP, DPČ) sem nepatří - jejich „fond" je jen sjednaný rozsah.
 */
const bulkUnderFund = computed(() => bulkCandidates.value.filter(item =>
  item.employment.relation_type === 'employment'
  && !payrollMonthCoversFund(item)))

/** Dohoda bez jediné zapsané hodiny odejde do měsíčního hlášení s nulou, i když má odměnu. */
const bulkAgreementsWithoutHours = computed(() => bulkCandidates.value.filter(item =>
  ['dpp', 'dpc'].includes(item.employment.relation_type)
  && item.summary.actual_minutes === 0
  && usesDailyEntries(item)))

async function fillUnderFundAndReturn() {
  const ids = new Set(bulkUnderFund.value.map(item => item.employment.id))
  if (ids.size === 0) return
  const selection = [...selectedEmploymentIds.value]
  closeBulkApproval()
  await fillWorkdays(ids)
  if (gridDirtyCount.value > 0) await saveGrid()
  if (gridCellErrorCount.value > 0 || gridSaveError.value) return
  selectedEmploymentIds.value = selection.filter(id =>
    selectableItems.value.some(item => item.employment.id === id))
  openBulkApproval()
}

/** Řádek, který dávka nevezme, se odbaví jednotlivě — rovnou z dialogu. */
function approveExcludedSingly(employmentId: number) {
  const item = bulkPool.value.find(candidate => candidate.employment.id === employmentId)
    ?? visibleItems.value.find(candidate => candidate.employment.id === employmentId)
  if (!item) return
  closeBulkApproval()
  openApproval(item)
}

function absenceRoute(item?: PayrollTimeOverviewItem) {
  return {
    name: 'payroll-absences',
    query: {
      tab: 'absences',
      period: period.value,
      ...(item ? { employment: String(item.employment.id) } : {}),
    },
  }
}

async function approveSelected() {
  const items = bulkCandidates.value
  if (items.length === 0 || bulkBlockedReason.value !== null) return
  const standardFund = bulkStandardFund.value.trim()
  const note = bulkNote.value.trim()
  const requestedPeriod = period.value
  saving.value = true
  // Nesbírá se PRVNÍ důvod, ale VŠECHNY: „nepodařilo se schválit 3 vztahy"
  // znamená otevřít tři řádky a hádat, který na čem spadl.
  const failures: ApproveFailure[] = []
  let approved = 0
  for (const item of items) {
    const preview = item.jmhz_work_summary?.preview
    if (!preview) continue
    try {
      await payrollApi.approveTimeMonth(requestedPeriod, {
        employment_id: item.employment.id,
        row_version: item.month.row_version,
        jmhz_work_summary: {
          source_snapshot_sha256: preview.source_snapshot_sha256,
          standard_fund_hours: bulkStandardFundFor(item, standardFund),
          agreed_fund_hours: preview.suggestions.agreed_fund_hours ?? '',
          weekly_work_hours: preview.suggestions.weekly_work_hours ?? '',
          worked_hours: preview.suggestions.worked_hours ?? '',
          // Podmíněné bloky odvozuje server z evidence (i u měsíce s dovolenou
          // nebo DPN); dávka bere jen měsíce, kde je návrh úplný.
          ...conditionalPayload(preview, suggestedConditional(preview)),
          confirmation_note: note,
        },
      })
      approved += 1
    } catch (error: any) {
      failures.push(describeApproveFailure(error, item))
    }
  }
  if (requestedPeriod !== period.value) {
    closeBulkApproval()
    saving.value = false
    return
  }
  approveFailures.value = failures
  if (approved > 0) toast.success(t('payroll.time.bulk.approved', { count: approved }))
  // Dialog se zavírá jen tehdy, když opravdu všechno prošlo. Když neprošlo nic,
  // zavření vzalo s sebou i ručně přepsaný zákonný fond a poznámku — účetní je
  // po znovuotevření psala celé znovu, aby narazila na tutéž chybu.
  const wholeSelection = bulkAllItems.value !== null
  if (failures.length === 0) closeBulkApproval()
  await load()
  // Načtení výběr vynuluje; neschválené řádky v dialogu zůstanou, ať je vidět,
  // u koho co chybí, a ne „Schválí se 0 vztahů".
  const failedIds = new Set(failures.map(failure => failure.employmentId))
  if (failures.length > 0 && wholeSelection) {
    try {
      bulkAllItems.value = await loadAllOpenItems()
    } catch {
      bulkAllItems.value = null
    }
  }
  selectedEmploymentIds.value = bulkPool.value
    .map(row => row.employment.id)
    .filter(id => failedIds.has(id))
  saving.value = false
}

function openReopen(item: PayrollTimeOverviewItem) {
  reopenItem.value = item
  reopenReason.value = ''
  reopenError.value = ''
}

function closeReopen() {
  reopenItem.value = null
  reopenReason.value = ''
  reopenError.value = ''
}

async function reopen() {
  const item = reopenItem.value
  const reason = reopenReason.value.trim()
  if (!item || !reason) return
  reopenError.value = ''
  saving.value = true
  try {
    await payrollApi.reopenTimeMonth(period.value, {
      employment_id: item.employment.id,
      row_version: item.month.row_version,
      reason,
    })
    toast.success(t('payroll.time.reopened'))
    closeReopen()
    await load()
  } catch (error: any) {
    reopenError.value = error?.response?.data?.error?.message || t('payroll.time.reopen_failed')
  } finally {
    saving.value = false
  }
}

function selectImportKind(kind: 'entries' | 'daily_plan') {
  if (kind === importKind.value) return
  importKind.value = kind
  clearImportSelection()
  importFileError.value = ''
}

async function downloadImportTemplate() {
  try {
    await payrollApi.downloadTimeImportTemplate(importKind.value)
  } catch (error) {
    toast.error(apiErrorMessage(error, t('payroll.time.import.daily.template_failed')))
  }
}

function dailyImportPayload(): PayrollDailyPlanPayload {
  return {
    kind: 'daily_plan',
    period: period.value,
    format: 'xlsx',
    original_name: importName.value,
    content: importContent.value,
    publish_shifts: dailyPublishShifts.value,
    approve_absences: dailyApproveAbsences.value,
    insurance_eligibility_confirmed: dailyApproveAbsences.value && dailyInsuranceConfirmed.value,
    conflicting_benefit_excluded: dailyApproveAbsences.value && dailyBenefitExcluded.value,
  }
}

function clearImportSelection() {
  importFileSequence++
  dailyReport.value = null
  importName.value = ''
  importContent.value = ''
  importPreview.value = null
}

async function loadImportFile(file: File) {
  if (file.size > IMPORT_MAX_BYTES) {
    rejectImportFile('file_too_large')
    return
  }
  const sequence = ++importFileSequence
  importFileError.value = ''
  importName.value = file.name
  dailyReport.value = null
  importFormat.value = file.name.toLowerCase().endsWith('.xlsx') ? 'xlsx' : 'csv'
  importContent.value = ''
  importPreview.value = null
  try {
    if (importFormat.value === 'csv') {
      const content = await file.text()
      if (sequence === importFileSequence) importContent.value = content
    } else {
      const buffer = await new Promise<ArrayBuffer>((resolve, reject) => {
        const reader = new FileReader()
        reader.onerror = () => reject(reader.error ?? new Error('file_read_failed'))
        reader.onload = () => {
          if (reader.result instanceof ArrayBuffer) resolve(reader.result)
          else reject(new Error('file_read_failed'))
        }
        reader.readAsArrayBuffer(file)
      })
      const bytes = new Uint8Array(buffer)
      const chunks: string[] = []
      for (let offset = 0; offset < bytes.length; offset += 32_768) {
        chunks.push(String.fromCharCode(...bytes.subarray(offset, offset + 32_768)))
      }
      if (sequence === importFileSequence) importContent.value = btoa(chunks.join(''))
    }
  } catch {
    if (sequence !== importFileSequence) return
    clearImportSelection()
    importFileError.value = t('payroll.time.import.read_failed')
    toast.error(importFileError.value)
  }
}

function rejectImportFile(reason: PayrollFileRejectReason) {
  clearImportSelection()
  importFileError.value = t(`payroll.time.import.${reason}`)
  toast.error(importFileError.value)
}

async function previewImport() {
  saving.value = true
  try {
    if (importKind.value === 'daily_plan') {
      dailyReport.value = null
      const payload = dailyImportPayload()
      const preview = await payrollApi.previewDailyPlanImport(payload)
      if (payload.period === period.value) importPreview.value = preview
      return
    }
    importPreview.value = await payrollApi.previewTimeImport({
      period: period.value,
      format: importFormat.value,
      original_name: importName.value,
      content: importContent.value,
    })
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.time.import.preview_failed'))
  } finally {
    saving.value = false
  }
}

async function applyImport() {
  if (!canWrite.value || saving.value || importBlockedReason.value !== null || !importPreview.value) return
  saving.value = true
  try {
    if (dailyPreview.value) {
      dailyReport.value = await payrollApi.importDailyPlan({ ...dailyImportPayload(), preview_token: dailyPreview.value.preview_token })
      importPreview.value = null
      await load()
      return
    }
    await payrollApi.importTime({
      period: period.value,
      format: importFormat.value,
      original_name: importName.value,
      content: importContent.value,
    })
    toast.success(t('payroll.time.import.saved'))
    importOpen.value = false
    importPreview.value = null
    await load()
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.time.import.failed'))
  } finally {
    saving.value = false
  }
}

/*
 * ─── Měsíční mřížka: zaměstnanci × dny ──────────────────────────────────────
 *
 * Why: docházku šlo dosud zadat jen po JEDNOM intervalu v editoru, který se po
 * uložení zavíral. Dvacet lidí za měsíc = několik tisíc úkonů, pět set lidí je
 * mimo lidské možnosti — a jediná průchodná cesta (import CSV/XLSX) nebyla na
 * stránce nikde vidět.
 *
 * Mřížka edituje VŽDY JEDNU kategorii. Není to zjednodušení: `night`,
 * `weekend`, `holiday` a `difficult_environment` jsou příznaky nad týmiž
 * hodinami, ne hodiny navíc (odpracovaná doba = `regular + overtime`). Kdyby
 * mřížka nabídla „součet všech kategorií", měsíc s nočními by tvrdil dvakrát
 * tolik. Sloupec „odpracováno" proto sčítá jen dvě hodinové kategorie a
 * příznaky se v buňce ukazují jen jako značka.
 */
const gridCategory = ref<PayrollTimeCategory>('regular')
const gridStartTime = ref('08:00')
const gridBreakMinutes = ref(0)
/** Jen políčka, kterých se uživatel dotkl. Klíč je `employmentId|YYYY-MM-DD`. */
const gridDrafts = ref<Record<string, string>>({})
/** Věta, PROČ se konkrétní buňka neuložila. Nezmizí sama, na rozdíl od toastu. */
const gridCellErrors = ref<Record<string, string>>({})
const gridSaving = ref(false)
const gridSaveError = ref<string | null>(null)
const gridNote = ref<string | null>(null)
const gridBody = ref<HTMLElement | null>(null)
const GRID_FALLBACK_MINUTES = 480
/** Musí sedět na `PayrollTimeService::BATCH_MAX_CELLS` — server víc nevezme. */
const GRID_BATCH_MAX = 500

const gridDays = computed(() => payrollMonthDays(period.value))
const gridEditableCategory = computed(() => isWorkedCategory(gridCategory.value))
/*
 * Stav buněk se počítá JEDNOU na načtení, ne při každém překreslení.
 *
 * Why: stránka mřížky má 775 buněk a každý stisk klávesy překreslí celou
 * komponentu. Kdyby si buňka svůj stav filtrovala ze seznamu zápisů sama, stálo
 * by jedno písmeno 775 × (počet zápisů měsíce) průchodů polem — u plného měsíce
 * dvacet tisíc. Takhle je to O(1) lookup v mapě.
 */
const gridRows = computed(() => visibleItems.value.map(item => {
  const entries = usesDailyEntries(item) ? (item.entries ?? []) : []
  const cells = new Map<string, {
    entry: ReturnType<typeof payrollGridCellState>['entry']
    minutes: number
    locked: boolean
    outside: boolean
    worked: number
    flags: string
    holidayName: string | null
    workday: boolean
  }>()
  const plans = payrollDayPlans(item, gridDays.value, GRID_FALLBACK_MINUTES)
  for (const day of gridDays.value) {
    const state = payrollGridCellState(entries, day.date, gridCategory.value)
    const plan = plans.get(day.date)
    cells.set(day.date, {
      entry: state.entry,
      minutes: state.minutes,
      locked: !usesDailyEntries(item) || state.locked,
      outside: payrollDayOutsideEmployment(item.employment, day.date)
        && state.entry === null && state.minutes === 0,
      worked: payrollGridWorkedMinutes(entries, day.date),
      flags: payrollGridFlags(entries, day.date)
        .map(flag => t(`payroll.time.category.${flag}`))
        .join(', '),
      holidayName: plan?.holidayName ?? null,
      workday: plan?.kind === 'workday',
    })
  }
  return {
    item,
    entries,
    plans,
    cells,
    plannedMinutes: (date: string) => plans.get(date)?.plannedMinutes ?? 0,
    workedTotal: gridDays.value.reduce(
      (sum, day) => sum + (cells.get(day.date)?.worked ?? 0),
      0,
    ),
  }
}))
type PayrollGridRow = (typeof gridRows)['value'][number]
const gridDirtyKeys = computed(() => Object.keys(gridDrafts.value))
/*
 * Čítač na tlačítku počítá jen buňky, které se od uloženého stavu opravdu
 * liší. Smazaná rozepsaná hodnota už změna není — dřív tlačítko hlásilo
 * „Uložit (21)" i po vymazání všech jednadvaceti buněk.
 */
const gridRowsById = computed(() => new Map(gridRows.value.map(row => [row.item.employment.id, row])))
const gridDirtyCount = computed(() => Object.entries(gridDrafts.value).filter(([key, value]) => {
  const [employmentId, date] = key.split('|')
  const saved = gridRowsById.value.get(Number(employmentId))?.cells.get(date)?.minutes ?? 0
  return value.trim() !== formatPayrollGridHours(saved)
}).length)

/** Odpracováno v řádku včetně rozepsaných buněk — ať součet sedí hned, ne až po uložení. */
function gridRowWorked(row: PayrollGridRow): number {
  if (!gridEditableCategory.value) return row.workedTotal
  let total = row.workedTotal
  for (const day of gridDays.value) {
    const draft = gridDrafts.value[gridKey(row.item.employment.id, day.date)]
    if (draft === undefined) continue
    const parsed = parsePayrollGridHours(draft)
    const saved = row.cells.get(day.date)?.minutes ?? 0
    // Nečitelný zápis ani vymazání uloženého dne se neuloží, součet je nemění.
    if (parsed === false || ((parsed === null || parsed === 0) && saved > 0)) continue
    total += (parsed ?? 0) - saved
  }
  return total
}
const gridBlockedReason = computed<string | null>(() => {
  if (!canWrite.value) return t('payroll.time.grid.blocked_no_permission')
  if (gridDirtyCount.value === 0) return t('payroll.time.grid.blocked_nothing_changed')
  return null
})
const gridFillBlockedReason = computed<string | null>(() => {
  if (!canWrite.value) return t('payroll.time.grid.blocked_no_permission')
  if (!gridEditableCategory.value) return t('payroll.time.grid.blocked_flag_category')
  return null
})

function gridKey(employmentId: number, date: string): string {
  return payrollGridCellKey(employmentId, date)
}

/**
 * Rozepsané buňky patří k JEDNÉ kategorii a k JEDNOMU období.
 *
 * Klíč je `vztah|den`, takže bez tohohle úklidu by se osm hodin napsaných do
 * běžné práce po přepnutí na přesčas ukázalo jako osm hodin přesčasu — a při
 * uložení by se tak i zapsalo.
 */
function resetGridDrafts() {
  gridDrafts.value = {}
  gridCellErrors.value = {}
  gridSaveError.value = null
  gridNote.value = null
}

watch([gridCategory, period], resetGridDrafts)

/** Co je v políčku vidět: rozepsaná hodnota, jinak to, co je uložené. */
function gridValue(row: PayrollGridRow, date: string): string {
  const draft = gridDrafts.value[gridKey(row.item.employment.id, date)]
  if (draft !== undefined) return draft
  return formatPayrollGridHours(row.cells.get(date)?.minutes ?? 0)
}

function gridCellLocked(row: PayrollGridRow, date: string): boolean {
  return row.cells.get(date)?.locked ?? false
}

function openGridCancellation(gridRow: PayrollGridRow, date: string) {
  const entry = gridRow.cells.get(date)?.entry
  if (!entry || !canWrite.value || gridRow.item.month.status !== 'open') return
  cancelCandidate.value = {
    row: {
      kind: 'entry', id: entry.id, rowVersion: entry.row_version,
      startsAt: entry.starts_at, endsAt: entry.ends_at, timezone: entry.timezone_name,
      label: `${gridRow.item.employment.full_name} · ${t(`payroll.time.category.${entry.category}`)}`,
    },
    employmentId: gridRow.item.employment.id,
    monthRowVersion: gridRow.item.month.row_version,
    gridDate: date,
  }
}

function gridCellFlags(row: PayrollGridRow, date: string): string {
  return row.cells.get(date)?.flags ?? ''
}

function setGridValue(employmentId: number, date: string, value: string) {
  const key = gridKey(employmentId, date)
  gridDrafts.value = { ...gridDrafts.value, [key]: value }
  if (gridCellErrors.value[key]) {
    const next = { ...gridCellErrors.value }
    delete next[key]
    gridCellErrors.value = next
  }
}

/**
 * Tooltip buňky. Skládá se ze všeho, co o dni víme a co by jinak zůstalo
 * neviditelné: chyba uložení, důvod zamčení, svátek a příznaky nad hodinami.
 */
function gridCellTitle(row: PayrollGridRow, date: string): string {
  const cell = row.cells.get(date)
  const parts: string[] = []
  const error = gridCellErrors.value[gridKey(row.item.employment.id, date)]
  if (error) parts.push(error)
  if (!usesDailyEntries(row.item)) parts.push(t('payroll.worked_hours.daily_source_locked'))
  if (row.item.month.status !== 'open') parts.push(t('payroll.time.grid.month_approved'))
  if (cell?.locked) parts.push(t('payroll.time.grid.problems.locked'))
  if (cell?.outside) parts.push(t('payroll.time.grid.outside_employment'))
  if (cell?.holidayName) parts.push(cell.holidayName)
  if (cell?.flags) parts.push(t('payroll.time.grid.cell_flags', { flags: cell.flags }))
  return parts.join(' ')
}

/** Prvních deset vadných buněk s větou — víc by z panelu udělalo výpis. */
const gridCellErrorList = computed(() => Object.entries(gridCellErrors.value)
  .slice(0, 10)
  .map(([key, message]) => {
    const [employmentId, date] = key.split('|')
    const row = gridRows.value.find(candidate =>
      candidate.item.employment.id === Number(employmentId))
    return { key, date, name: row?.item.employment.full_name ?? employmentId, message }
  }))
const gridCellErrorCount = computed(() => Object.keys(gridCellErrors.value).length)

function gridCellClass(row: PayrollGridRow, date: string): string {
  const key = gridKey(row.item.employment.id, date)
  if (gridCellErrors.value[key]) return 'border-danger-500 bg-danger-50'
  if (gridDrafts.value[key] !== undefined) return 'border-payroll-500 bg-payroll-50'
  return 'border-neutral-200'
}

/*
 * Pohyb po mřížce klávesnicí.
 *
 * Enter skáče o řádek níž (ne „uložit"): u sedmi set políček by odeslání
 * formuláře prostředním Enterem uložilo rozdělanou práci. Uložení má
 * Ctrl+Enter a tlačítko. Šipky vlevo/vpravo se chovají jako v tabulkovém
 * procesoru — přeskočí na sousední buňku jen tehdy, když je kurzor na kraji
 * textu; jinak by se v políčku nedalo opravit prostřední znak.
 */
function onGridKeydown(event: KeyboardEvent, rowIndex: number, columnIndex: number) {
  if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
    event.preventDefault()
    void saveGrid()
    return
  }
  const input = event.target as HTMLInputElement
  if (event.key === 'ArrowLeft' && (input.selectionStart ?? 0) > 0) return
  if (event.key === 'ArrowRight' && (input.selectionEnd ?? 0) < input.value.length) return
  const keys = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter', 'Home', 'End']
  if (!keys.includes(event.key)) return
  const next = payrollGridNextPosition(
    { row: rowIndex, column: columnIndex },
    event.key as PayrollGridMoveKey,
    gridRows.value.length,
    gridDays.value.length,
  )
  event.preventDefault()
  if (next) focusGridCell(next.row, next.column)
}

function focusGridCell(row: number, column: number) {
  const target = gridBody.value?.querySelector<HTMLInputElement>(
    `[data-grid-pos="${row}-${column}"]`,
  )
  if (!target) return
  target.focus({ preventScroll: false })
  target.select()
}

/**
 * Vyplnit pracovní dny podle kalendáře vztahu.
 *
 * Přepisují se JEN prázdné buňky. Kdo si den ručně zkrátil, o to kliknutím na
 * hromadnou akci nepřijde — a svátky ani víkendy se neplní vůbec, protože je
 * kalendář (a v něm `CzechHolidayCalendar`) označuje jako nepracovní.
 */
async function fillWorkdays(onlyEmploymentIds?: Set<number>) {
  if (gridFillBlockedReason.value) return
  // Dny schválené i čekající nepřítomnosti (DPN, ošetřovné, dovolená…) se neplní — jinak
  // by v tentýž den vznikla práce i nemoc. Nepřítomnosti se čtou až tady, ať
  // přehled docházky kvůli nim nezpomalí.
  let absenceDays = new Map<number, Set<string>>()
  try {
    absenceDays = payrollAbsenceDays(await loadMonthAbsences(), period.value)
  } catch {
    gridSaveError.value = t('payroll.time.grid.absences_failed')
    return
  }
  let filled = 0
  let skippedAbsence = 0
  let withoutCalendar = 0
  let withoutSchedule = 0
  const drafts = { ...gridDrafts.value }
  for (const row of gridRows.value) {
    if (row.item.month.status !== 'open' || !usesDailyEntries(row.item)) continue
    if (onlyEmploymentIds && !onlyEmploymentIds.has(row.item.employment.id)) continue
    if (!row.item.calendar) {
      if (missingCalendar(row.item)) withoutCalendar += 1
      else withoutSchedule += 1
      continue
    }
    const absent = absenceDays.get(row.item.employment.id)
    for (const day of gridDays.value) {
      const cell = row.cells.get(day.date)
      if (!cell?.workday) continue
      const key = gridKey(row.item.employment.id, day.date)
      const current = drafts[key] ?? formatPayrollGridHours(cell.minutes)
      if (current !== '') continue
      if (absent?.has(day.date)) {
        skippedAbsence += 1
        continue
      }
      drafts[key] = formatPayrollGridHours(row.plannedMinutes(day.date))
      filled += 1
    }
  }
  gridDrafts.value = drafts
  gridNote.value = [
    t('payroll.time.grid.filled', { count: filled }),
    withoutCalendar > 0 ? t('payroll.time.grid.skipped_without_calendar', { count: withoutCalendar }) : '',
    withoutSchedule > 0 ? t('payroll.time.grid.skipped_without_schedule', { count: withoutSchedule }) : '',
    skippedAbsence > 0 ? t('payroll.time.grid.skipped_absence', { count: skippedAbsence }) : '',
  ].filter(Boolean).join(' ')
}

/** Schválené i neschválené nepřítomnosti měsíce, po stránkách po dvou stech. */
async function loadMonthAbsences(): Promise<PayrollAbsence[]> {
  const from = `${period.value}-01`
  const to = payrollMonthDays(period.value).at(-1)?.date ?? from
  const all: PayrollAbsence[] = []
  for (let offset = 0, page = 0; page < 10; page += 1) {
    const result = await payrollAbsenceApi.absencesPage(from, to, focusEmploymentId.value ?? undefined, { limit: 200, offset })
    all.push(...result.absences)
    offset += result.absences.length
    if (result.absences.length === 0 || offset >= result.total) break
  }
  return all
}

const bulkShiftPlan = ref<{ period: string; items: PayrollTimeOverviewItem[]; skipExisting: boolean } | null>(null)
const shiftPlanStart = ref('08:00')
const shiftPlanFailures = ref<Array<{ name: string; message: string }>>([])
const shiftPlanStartValid = computed(() => /^([01]\d|2[0-3]):[0-5]\d$/.test(shiftPlanStart.value))

type CalendarPlannedShift = PayrollPlannedShift & { calendarId: number; timezone: string }

function shiftsFromCalendar(item: PayrollTimeOverviewItem, startTime: string): CalendarPlannedShift[] {
  const calendar = item.calendar
  if (!calendar) return []
  const from = item.employment.actual_start_date ?? item.employment.start_date
  const to = item.employment.end_date
  const calendarDays = calendar.days.filter(day => (!from || day.date >= from) && (!to || day.date <= to))
  const plans = new Map(calendarDays.map(day => [day.date, {
    kind: day.day_kind,
    plannedMinutes: day.planned_minutes,
    holidayName: day.holiday_name,
  }]))
  const existing = new Set((item.shifts ?? []).map(shift =>
    payrollIsoToWallTime(shift.starts_at, shift.timezone_name).slice(0, 10)))
  return payrollPlannedShifts(plans, existing, startTime).flatMap(shift => {
    const version = (calendar.versions ?? [calendar]).find(cal =>
      cal.valid_from <= shift.date && (cal.valid_to === null || cal.valid_to >= shift.date))
    if (!version) return []
    return [{ ...shift, calendarId: version.id, timezone: version.timezone_name ?? calendar.timezone_name }]
  })
}

const shiftPlanPreview = computed(() => (bulkShiftPlan.value?.items ?? []).map(item => {
  const reason = bulkShiftPlan.value?.skipExisting && item.shifts?.length ? 'existing_plan' : !item.calendar ? 'missing_calendar' : null
  const shifts = reason ? [] : shiftsFromCalendar(item, shiftPlanStart.value)
  return { item, shifts, reason: reason ?? (shifts.length === 0 ? 'nothing' : null) }
}))
const shiftPlanCount = computed(() =>
  shiftPlanPreview.value.reduce((sum, row) => sum + row.shifts.length, 0))

function openBulkShiftPlan() {
  openShiftPlan(bulkSelectedItems.value, true)
}

function openShiftPlan(items: PayrollTimeOverviewItem[], skipExisting: boolean) {
  if (!canWrite.value || items.length === 0 || items.some(item => item.month.status !== 'open')) return
  shiftPlanStart.value = '08:00'
  shiftPlanFailures.value = []
  bulkShiftPlan.value = { period: period.value, items, skipExisting }
}

async function savePlannedShifts(item: PayrollTimeOverviewItem, shifts: CalendarPlannedShift[]) {
  let monthVersion = item.month.row_version
  let created = 0
  try {
    for (const shift of shifts) {
      const startsAt = payrollWallTimeToIso(shift.startsAt, shift.timezone)
      const endsAt = payrollWallTimeToIso(shift.endsAt, shift.timezone)
      const result = await payrollApi.saveShift({
        employment_id: item.employment.id,
        calendar_id: shift.calendarId,
        starts_at: startsAt,
        ends_at: endsAt,
        timezone: shift.timezone,
        break_minutes: shift.breakMinutes,
        remote_work: false,
        standby_minutes: 0,
        publish: true,
        row_version: 0,
        month_row_version: monthVersion,
        supersedes_id: null,
      })
      monthVersion = result.month.row_version
      created++
    }
    return { created, error: null }
  } catch (error) {
    return { created, error: apiErrorMessage(error, t('payroll.time.save_failed')) }
  }
}

async function confirmBulkShiftPlan() {
  if (!canWrite.value || saving.value || !shiftPlanStartValid.value || shiftPlanCount.value === 0
    || bulkShiftPlan.value?.period !== period.value) return
  saving.value = true
  const rows = shiftPlanPreview.value
  const failures = []
  let created = 0
  try {
    for (const row of rows) {
      if (row.shifts.length === 0) continue
      const result = await savePlannedShifts(row.item, row.shifts)
      created += result.created
      if (result.error) {
        failures.push({
          name: row.item.employment.full_name,
          message: t('payroll.time.plan_shifts.failed', { count: result.created, message: result.error }),
        })
      }
    }
    shiftPlanFailures.value = failures
    bulkShiftPlan.value = null
    if (created > 0) toast.success(t('payroll.time.plan_shifts.bulk_done', { count: created }))
  } finally {
    saving.value = false
    await load()
  }
}

function previousPeriod(value: string): string {
  const match = /^(\d{4})-(\d{2})$/.exec(value)
  if (!match) return value
  const year = Number(match[1])
  const month = Number(match[2])
  const previous = month === 1 ? { year: year - 1, month: 12 } : { year, month: month - 1 }
  return `${previous.year}-${String(previous.month).padStart(2, '0')}`
}

/**
 * Zkopírovat minulý měsíc.
 *
 * Minulý měsíc se stránkuje jinak než tenhle (někdo nastoupil, někdo odešel),
 * takže se `offset` použít nedá — dohledává se podle `employment_id`, po
 * stránkách po dvou stech a nejvýše pěti požadavcích. Kdo se ve stropě nevešel,
 * se neututlá: řekne se to větou i s počtem.
 */
async function copyPreviousMonth() {
  if (!canWrite.value) return
  const needed = new Set(gridRows.value
    .filter(row => row.item.month.status === 'open' && usesDailyEntries(row.item))
    .map(row => row.item.employment.id))
  if (needed.size === 0) return
  gridSaving.value = true
  gridNote.value = null
  gridSaveError.value = null
  const source = previousPeriod(period.value)
  try {
    const found = new Map<number, PayrollTimeEntry[]>()
    let cursor = 0
    let known = Number.POSITIVE_INFINITY
    for (let page = 0; page < 5 && cursor < known && found.size < needed.size; page += 1) {
      const previous = await payrollApi.timeMonth(source, false, { limit: 200, offset: cursor })
      known = previous.total
      for (const item of previous.items) {
        if (needed.has(item.employment.id)) found.set(item.employment.id, usesDailyEntries(item) ? (item.entries ?? []) : [])
      }
      cursor += previous.items.length
      if (previous.items.length === 0) break
    }
    const sourceDays = payrollMonthDays(source)
    const drafts = { ...gridDrafts.value }
    let copied = 0
    let skippedDays = 0
    for (const row of gridRows.value) {
      const entries = found.get(row.item.employment.id)
      if (!entries) continue
      for (const day of sourceDays) {
        const minutes = payrollGridCellState(entries, day.date, gridCategory.value).minutes
        if (minutes === 0) continue
        const target = gridDays.value.find(candidate => candidate.day === day.day)
        if (!target) {
          skippedDays += 1
          continue
        }
        const key = gridKey(row.item.employment.id, target.date)
        const current = drafts[key]
          ?? formatPayrollGridHours(row.cells.get(target.date)?.minutes ?? 0)
        if (current !== '') continue
        drafts[key] = formatPayrollGridHours(minutes)
        copied += 1
      }
    }
    gridDrafts.value = drafts
    gridNote.value = t('payroll.time.grid.copied', {
      count: copied,
      people: found.size,
      period: source,
      missing: needed.size - found.size,
      skipped: skippedDays,
    })
  } catch (error: any) {
    gridSaveError.value = error?.response?.data?.error?.message
      || t('payroll.time.grid.copy_failed')
  } finally {
    gridSaving.value = false
  }
}

function gridProblemMessage(problem: PayrollGridCellProblem): string {
  return t(`payroll.time.grid.problems.${problem}`)
}

/**
 * Uložení mřížky.
 *
 * Jeden požadavek na dávku, ne jeden na buňku — a dávka se skládá ZNOVU po
 * každém kole, protože každý uložený den zvedne verzi měsíce a druhá dávka by
 * s původními verzemi celá spadla na optimistický zámek. Odpověď nese už
 * přenačtenou TÚTÉŽ stránku přehledu, takže uložení stojí přesně tolik
 * požadavků, kolik je dávek.
 */
async function saveGrid() {
  if (gridBlockedReason.value) return
  gridSaving.value = true
  gridSaveError.value = null
  gridNote.value = null
  const errors: Record<string, string> = {}
  const remaining = new Set(gridDirtyKeys.value)
  let saved = 0
  let failed = 0
  try {
    for (let round = 0; round < 5 && remaining.size > 0; round += 1) {
      const context = new Map(gridRows.value.map(row => [row.item.employment.id, {
        entries: row.entries,
        monthRowVersion: row.item.month.row_version,
        open: row.item.month.status === 'open' && usesDailyEntries(row.item),
      }]))
      const drafts = [...remaining].flatMap(key => {
        const [employmentId, date] = key.split('|')
        return context.has(Number(employmentId))
          ? [{ employmentId: Number(employmentId), date, raw: gridDrafts.value[key] ?? '' }]
          : []
      })
      const build = buildPayrollGridBatch({
        drafts,
        category: gridCategory.value,
        startTime: gridStartTime.value,
        breakMinutes: gridBreakMinutes.value,
        timezone: timezone.value,
        context,
      })
      // Buňka, která se neposílá, je vyřízená v tomhle kole: buď je vadná
      // (a zůstane rozepsaná i s větou proč), nebo se od uloženého stavu neliší.
      const sent = new Set(build.keys)
      const nextDrafts = { ...gridDrafts.value }
      for (const key of [...remaining]) {
        if (sent.has(key)) continue
        remaining.delete(key)
        const problem = build.problems.get(key)
        if (problem) {
          errors[key] = gridProblemMessage(problem)
          failed += 1
        } else {
          delete nextDrafts[key]
        }
      }
      gridDrafts.value = nextDrafts
      if (build.cells.length === 0) break

      const chunk = build.cells.slice(0, GRID_BATCH_MAX)
      const chunkKeys = build.keys.slice(0, GRID_BATCH_MAX)
      const result = await payrollApi.saveTimeEntryBatch(
        { period: period.value, timezone: timezone.value, cells: chunk },
        { limit: pageSize, offset: offset.value },
        focusEmploymentId.value,
        incompleteOnly.value,
        ...searchArgs(),
      )
      // Odpověď dávky nese jen přehled, ne hranici historie — ta se drží
      // z načtení stránky, jinak by značka „historické" po uložení zmizela.
      overview.value = {
        payroll_start_period: payrollStartPeriod.value,
        historical: historicalMonth.value,
        ...result.month,
      }
      total.value = result.month.total
      const failures = new Map(result.failures.map(failure => [failure.index, failure]))
      const afterRound = { ...gridDrafts.value }
      chunkKeys.forEach((key, index) => {
        remaining.delete(key)
        const failure = failures.get(index)
        if (failure) {
          errors[key] = failure.message
          failed += 1
          return
        }
        delete afterRound[key]
        saved += 1
      })
      gridDrafts.value = afterRound
    }
    gridCellErrors.value = errors
    if (failed === 0) {
      toast.success(t('payroll.time.grid.saved', { count: saved }))
      return
    }
    // Částečný výsledek se nesmí tvářit ani jako úspěch, ani jako selhání —
    // uživatel musí vědět, kolik dnů prošlo a kolik na něj ještě čeká.
    gridSaveError.value = t('payroll.time.grid.saved_partially', { saved, failed })
    toast.error(gridSaveError.value)
  } catch (error: any) {
    gridCellErrors.value = errors
    const message: string = error?.response?.data?.error?.message
      || t('payroll.time.grid.save_failed')
    gridSaveError.value = message
    toast.error(message)
  } finally {
    gridSaving.value = false
  }
}

const gridActions = computed<ActionItem[]>(() => [
  {
    key: 'fill',
    label: t('payroll.time.grid.fill_workdays'),
    icon: 'calendar',
    tier: 'primary',
    variant: 'primary',
    show: canWrite.value,
    disabled: gridFillBlockedReason.value !== null || gridSaving.value,
    disabledReason: gridFillBlockedReason.value ?? undefined,
    run: fillWorkdays,
  },
  {
    key: 'copy',
    label: t('payroll.time.grid.copy_previous'),
    icon: 'cycle',
    tier: 'secondary',
    show: canWrite.value,
    disabled: gridSaving.value,
    run: () => void copyPreviousMonth(),
  },
  {
    key: 'import',
    label: t('payroll.time.grid.import'),
    icon: 'upload',
    tier: 'secondary',
    show: canWrite.value,
    run: () => { importOpen.value = true },
  },
])

/*
 * Schválení měsíce dnes materializuje zákonné příplatky ve stejné transakci,
 * takže může spadnout na chybějícím podkladu. Toast, který za pět vteřin
 * zmizí, je u téhle chyby k ničemu: uživatel musí vidět, CO chybí a KAM pro to
 * jít. Odtud panel s odkazem místo pouhé hlášky.
 */
type PayrollApproveErrorCode =
  | 'holiday_arrangement_missing'
  | 'difficulty_factors_missing'
  | 'average_earning_missing'
  | 'inputs_locked'
  | 'overtime_conflict'

const APPROVE_ERROR_CODES: PayrollApproveErrorCode[] = [
  'holiday_arrangement_missing',
  'difficulty_factors_missing',
  'average_earning_missing',
  'inputs_locked',
  'overtime_conflict',
]

/**
 * SEZNAM selhání, ne jedno.
 *
 * Hromadné schválení dřív hlásilo jen počet („nepodařilo se schválit 3") plus
 * první konkrétní důvod. Pro 500 lidí je to nepoužitelné: zbylé řádky se musí
 * dohledat ručně. Panel proto drží každý neúspěšný řádek zvlášť — jméno,
 * důvod a odkaz, kam pro chybějící podklad jít.
 */
type ApproveFailure = {
  code: PayrollApproveErrorCode | null
  message: string
  name: string
  employmentId: number
}

const approveFailures = ref<ApproveFailure[]>([])

function approveFailureTarget(failure: ApproveFailure): RouteLocationRaw | null {
  if (failure.code === null) return null
  const employment = String(failure.employmentId)
  switch (failure.code) {
    case 'holiday_arrangement_missing':
    case 'difficulty_factors_missing':
      // Zásada příplatků visí na pracovním vztahu, tedy na kartě zaměstnance.
      return { name: 'payroll-people', query: { employment } }
    case 'average_earning_missing':
      return { name: 'payroll-absences', query: { employment, tab: 'averages' } }
    case 'overtime_conflict':
      return { name: 'payroll-quick-inputs', query: { employment } }
    case 'inputs_locked':
      return { name: 'payroll-runs', query: { period: period.value } }
  }
}

function clearApproveError() {
  approveFailures.value = []
}

/*
 * Proklik z karty (`?employment=…` bez měsíce) otevíral zpracovávaný měsíc.
 * U člověka, který nastoupí až později, tak stránka hlásila „vztah k firmě
 * nepatří". Vztah se proto dohledá: začíná-li až po zobrazeném měsíci, otevře
 * se měsíc nástupu; jinak se prázdno pojmenuje jménem, bez obvinění odkazu.
 */
const focusKnownName = ref<string | null>(null)

async function resolveFocusMissing() {
  focusKnownName.value = null
  if (!focusMissing.value || focusEmploymentId.value === null) return
  try {
    const history = await payrollApi.timeHistory(focusEmploymentId.value, { limit: 1 })
    focusKnownName.value = history.employment.full_name
    const start = history.employment.actual_start_date ?? history.employment.start_date
    const hasExplicitPeriod = payrollQueryValue(route.query, 'period') !== null
    if (!hasExplicitPeriod && start && start.slice(0, 7) > period.value) {
      period.value = start.slice(0, 7)
      void router.replace({ query: { ...route.query, period: period.value } })
      await load()
    }
  } catch {
    // Vztah se nenašel ani v historii — zůstává hláška o slepém zúžení.
  }
}

onMounted(async () => {
  // Rozsah z adresy platí hned při otevření — sdílený odkaz na historii nesmí
  // skončit u měsíční mřížky.
  if (historyVisible.value) void loadHistory()
  await load()
  await resolveFocusMissing()
})
</script>

<template>
  <div ref="pageRoot" class="space-y-6">
    <RouterLink v-if="quickInputsReturn" :to="quickInputsReturn" :class="btnOutlineSm('neutral')" data-test="time-back-to-quick-inputs">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
      {{ t('payroll.worked_hours.back_to_quick_input') }}
    </RouterLink>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('payroll.time.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.time.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <button v-if="canWrite" data-test="overtime-averaging-open" :class="btnOutline('neutral')" @click="openAveraging()">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
          {{ t('payroll.time.overtime.averaging_action') }}
        </button>
        <!--
          Import i řádkové zadání pracují s JEDNÍM měsícem, takže v historii
          nemají co nabídnout — tlačítko bez cílového měsíce je past.
        -->
        <button v-if="canWrite && !historyVisible" :class="btnOutline('neutral')" @click="importOpen = !importOpen">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.upload" /></svg>
          {{ t('payroll.time.import.button') }}
        </button>
        <button v-if="canWrite && !historyVisible" :class="btnFilled('primary')" @click="openEditor()">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>
          {{ t('payroll.time.add') }}
        </button>
      </div>
    </header>

    <!--
      Měsíc před začátkem vedení mezd v MyÚčtu. Data zůstávají na obrazovce,
      jen se nečtou jako nedodělek — mzdový běh za takové období nejde založit.
    -->
    <section
      v-if="!historyVisible && historicalMonth"
      data-testid="payroll-time-historical-notice"
      class="rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-700"
    >
      <p class="font-medium text-neutral-900">{{ t('payroll.historical.title') }}</p>
      <p class="mt-1">
        {{ t('payroll.historical.attendance', { period: formatPeriodNumeric(payrollStartPeriod ?? '') }) }}
      </p>
    </section>

    <!--
      Průvodce měsícem. Obrazovka má hodně nástrojů (mřížka, směny, kalendáře,
      přesčasy), ale běžný měsíc jsou tři kroky - a ty musí být vidět dřív
      než nástroje. Nepřítomnost se zadává v agendě Nepřítomnosti, mřížka ji
      pak sama vynechá; dřív na ni odtud nevedla žádná cesta.
    -->
    <section
      v-if="!historicalMonth && !historyVisible"
      class="rounded-xl border border-payroll-200 bg-payroll-50 p-4 text-sm text-neutral-800"
      data-test="payroll-time-guide"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <details class="min-w-0 flex-1">
          <summary class="cursor-pointer font-semibold text-neutral-900">{{ t('payroll.time.guide.title') }}</summary>
          <ol class="mt-2 max-w-prose list-inside list-decimal space-y-1">
            <li>{{ t('payroll.time.guide.work') }}</li>
            <li>{{ t('payroll.time.guide.absence') }}</li>
            <li>{{ t('payroll.time.guide.approve') }}</li>
          </ol>
        </details>
        <div class="flex flex-wrap items-center gap-2">
          <RouterLink :to="absenceRoute()" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="payroll-time-guide-absence">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>{{ t('payroll.time.guide.absence_action') }}
          </RouterLink>
          <button
            v-if="canApprove && currentOverview && !loadFailed && openTotal > 0"
            type="button"
            :class="[btnFilledSm('success'), 'whitespace-nowrap']"
            :disabled="saving || loading"
            data-test="payroll-time-approve-all"
            @click="approveAllOpen"
          >
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>{{ t('payroll.time.guide.approve_action', { count: openTotal }) }}
          </button>
          <span v-else-if="currentOverview && !loadFailed && openTotal > 0" class="text-xs text-warning-800" data-test="payroll-time-approval-pending">{{ t('payroll.time.guide.open_count', { count: openTotal }) }}</span>
          <template v-else-if="currentOverview && !loading && !loadFailed && openTotal === 0 && visibleItems.length > 0">
            <span class="text-xs text-success-700">{{ t('payroll.time.guide.all_approved') }}</span>
            <RouterLink
              :to="{ name: 'payroll-runs', query: { period } }"
              :class="[btnFilledSm('primary'), 'whitespace-nowrap']"
              data-test="payroll-time-guide-runs"
            >
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.chevronRight" /></svg>{{ t('payroll.time.guide.to_runs') }}
            </RouterLink>
          </template>
        </div>
      </div>
    </section>

    <section class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm">
      <div class="flex flex-wrap items-end gap-4">
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.period') }}</span>
          <input v-model="period" type="month" class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm" :disabled="saving" @change="changePeriod">
        </label>
        <!--
          Rozsah se nabízí jen u zúžení na jeden vztah: historie celé firmy je
          součin lidí a měsíců, který nikdo nepřečte. Přepínač je sdílený se
          zbytkem mzdových agend, ne vlastní kopie téhož.
        -->
        <div v-if="scopeAvailable" class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.agendas.scope.label') }}</span>
          <PayrollPeriodScopePicker
            :model-value="scope"
            :year="scopeYear"
            @update:model-value="setScope"
          />
        </div>
        <button v-if="historyVisible" :class="btnOutline('neutral')" :disabled="historyLoading" @click="loadHistory">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
          {{ t('payroll.time.reload') }}
        </button>
        <label v-if="!historyVisible && focusEmploymentId === null" class="relative block">
          <span class="sr-only">{{ t('payroll.time.search_label') }}</span>
          <svg class="pointer-events-none absolute left-2.5 top-2.5 h-4 w-4 text-neutral-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
          <input
            v-model="nameSearch"
            type="search"
            data-test="payroll-time-search"
            :placeholder="t('payroll.time.search_placeholder')"
            class="h-9 w-56 rounded-md border border-neutral-300 bg-surface pl-8 pr-3 text-sm"
          >
        </label>
        <label v-if="!historyVisible" class="inline-flex h-9 items-center gap-2 text-sm text-neutral-700">
          <input v-model="incompleteOnly" type="checkbox" class="rounded border-neutral-300 text-payroll-600" @change="reload">
          {{ t('payroll.time.incomplete_only') }}
        </label>
        <button v-if="!historyVisible" :class="btnOutline('neutral')" :disabled="loading" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>
          {{ t('payroll.time.reload') }}
        </button>
        <button v-if="!historyVisible && canWrite && bulkSelectedItems.length"
          type="button" :class="btnOutline('primary')" :disabled="saving || loading"
          data-test="bulk-plan-shifts-open" @click="openBulkShiftPlan">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
          {{ t('payroll.time.plan_shifts.action') }}
        </button>
        <EmploymentCalendarEditor
          v-if="!historyVisible && canWrite && focusEmploymentId && visibleItems[0]?.month.status === 'open'"
          :employment-id="focusEmploymentId"
          :start-date="visibleItems[0].employment.actual_start_date ?? visibleItems[0].employment.start_date"
          :end-date="visibleItems[0].employment.end_date"
          :date="payrollQueryValue(route.query, 'calendar_on') ?? `${period}-01`"
          :label="t(visibleItems[0].calendar ? 'payroll.time.calendar.edit_schedule' : 'payroll.time.calendar.create')"
          @saved="load"
        />
        <button
          v-if="!historyVisible && canApprove && selectedEmploymentIds.length > 0"
          data-test="bulk-approve-open"
          :class="btnFilled('success')"
          :disabled="saving"
          @click="openBulkApproval"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>
          {{ t('payroll.time.bulk.approve', { count: selectedEmploymentIds.length }) }}
        </button>
      </div>
    </section>

    <Modal v-if="bulkShiftPlan" :title="t('payroll.time.plan_shifts.action')" width-class="max-w-2xl"
      @close="!saving && (bulkShiftPlan = null)">
      <p class="text-sm text-neutral-700">{{ t('payroll.time.plan_shifts.preview', { period: formatPeriod(bulkShiftPlan.period) }) }}</p>
      <label class="mt-3 block text-sm font-medium text-neutral-700">
        {{ t('payroll.time.plan_shifts.start_time') }}
        <input v-model="shiftPlanStart" type="time" required :disabled="saving" data-test="bulk-plan-shifts-time"
          class="ml-2 h-9 rounded-md border border-neutral-300 bg-surface px-2">
      </label>
      <ul class="mt-4 max-h-80 divide-y divide-neutral-200 overflow-auto rounded-md border border-neutral-200 text-sm">
        <li v-for="row in shiftPlanPreview" :key="row.item.employment.id" class="px-3 py-2" data-test="bulk-plan-shifts-row">
          <p class="font-medium">{{ row.item.employment.full_name }} · {{ row.item.employment.code }}</p>
          <p v-if="row.reason" class="text-neutral-600">{{ t(`payroll.time.plan_shifts.${row.reason}`) }}</p>
          <details v-else>
            <summary class="cursor-pointer text-neutral-700">{{ t('payroll.time.plan_shifts.count', { count: row.shifts.length }) }}</summary>
            <ul class="mt-1 grid grid-cols-2 gap-1">
              <li v-for="shift in row.shifts" :key="shift.date" class="tabular-nums">
                {{ shift.date }} · {{ shift.startsAt.slice(11) }}–{{ shift.endsAt.slice(11) }}
              </li>
            </ul>
          </details>
        </li>
      </ul>
      <p class="mt-3 text-xs text-neutral-600">{{ t('payroll.time.plan_shifts.confirm_hint') }}</p>
      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="bulkShiftPlan = null">{{ t('common.cancel') }}</button>
        <button type="button" :class="btnFilled('primary')" :disabled="saving || !shiftPlanStartValid || !shiftPlanCount"
          data-test="bulk-plan-shifts-confirm" @click="confirmBulkShiftPlan">
          {{ t('payroll.time.plan_shifts.confirm', { count: shiftPlanCount }) }}
        </button>
      </div>
    </Modal>

    <section v-if="!historyVisible && currentOverview && !loadFailed && (missingCalendarItems.length || calendarFailures.length)"
      class="space-y-2 rounded-xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-800" data-test="missing-calendars">
      <div v-if="missingCalendarItems.length" class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-prose">
          <p class="font-medium">{{ t('payroll.time.calendar.missing_title', { count: missingCalendarItems.length }) }}</p>
          <p class="mt-1">{{ t('payroll.time.calendar.missing_hint') }}</p>
        </div>
        <button v-if="canWrite" type="button" :class="btnFilled('primary')" :disabled="saving || loading" data-test="create-missing-calendars" @click="createMissingCalendars">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
          {{ missingCalendarHasMore ? t('payroll.time.calendar.create_missing_all') : t('payroll.time.calendar.create_missing', { count: missingCalendarItems.length }) }}
        </button>
      </div>
      <ul v-if="calendarFailures.length" role="alert" class="space-y-1 text-danger-700">
        <li v-for="failure in calendarFailures" :key="failure.id"><strong>{{ failure.name }}</strong> · {{ failure.message }}</li>
      </ul>
    </section>

    <ul v-if="shiftPlanFailures.length" role="alert" class="space-y-1 rounded-xl border border-danger-200 bg-danger-50 p-4 text-sm text-danger-700">
      <li v-for="failure in shiftPlanFailures" :key="failure.name"><strong>{{ failure.name }}</strong> · {{ failure.message }}</li>
    </ul>

    <!--
      Schválení materializuje zákonné příplatky, takže spadne i na chybějícím
      podkladu. Panel místo toastu: uživatel musí vidět, CO chybí a KAM jít.
    -->
    <section
      v-if="approveFailures.length"
      class="rounded-xl border border-danger-500/40 bg-danger-50 p-4 text-sm text-danger-700"
      data-test="approve-error"
    >
      <div class="flex flex-wrap items-start justify-between gap-3">
        <p class="font-semibold">
          {{ approveFailures.length === 1
            ? t('payroll.time.approve_failed')
            : t('payroll.time.bulk.failed', { count: approveFailures.length }) }}
        </p>
        <button :class="btnOutline('neutral')" @click="clearApproveError">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
          {{ t('common.close') }}
        </button>
      </div>
      <ul class="mt-2 space-y-2">
        <li
          v-for="failure in approveFailures"
          :key="failure.employmentId"
          data-test="approve-error-row"
          class="border-t border-danger-500/20 pt-2 first:border-t-0 first:pt-0"
        >
          <p class="font-medium">{{ failure.name }}</p>
          <p class="mt-0.5 max-w-prose leading-snug">{{ failure.message }}</p>
          <RouterLink
            v-if="approveFailureTarget(failure)"
            :to="approveFailureTarget(failure)!"
            class="mt-1 inline-flex text-sm font-medium underline"
            data-test="approve-error-link"
          >{{ t(`payroll.time.approve_errors.link.${failure.code}`) }}</RouterLink>
        </li>
      </ul>
    </section>

    <Drawer v-if="editorOpen" :title="editingRecord ? t('payroll.time.records.editing_title') : t('payroll.time.editor.title')" width-class="max-w-2xl" @close="!saving && closeEditor()">
      <!--
        Editor je `<form>` schválně: dokud jím nebyl, Enter v poli nedělal nic
        a záznam se dal uložit jen myší. Enter teď formulář odešle.
      -->
      <form data-test="time-record-form" @submit.prevent="saveRecord()">
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.employment') }}</span>
          <SearchableSelect
            v-model="employmentId"
            :options="employmentOptions"
            :clearable="false"
            accent="payroll"
            data-test="payroll-time-employment"
            :aria-label="t('payroll.time.editor.employment')"
          />
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.type') }}</span>
          <select v-model="recordType" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            <option value="entry">{{ t('payroll.time.editor.actual') }}</option>
            <option value="shift">{{ t('payroll.time.editor.shift') }}</option>
          </select>
        </label>
        <label v-if="recordType === 'entry'" class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.category') }}</span>
          <select v-model="category" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            <option v-for="item in categories" :key="item" :value="item">{{ t(`payroll.time.category.${item}`) }}</option>
          </select>
        </label>
        <div class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.timezone') }}</span>
          <SearchableSelect
            v-model="timezone"
            data-test="time-editor-timezone"
            :options="timezoneOptions"
            :selected-option="selectedTimezone"
            :clearable="false"
            accent="payroll"
          />
        </div>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.starts') }}</span>
          <input v-model="startsAt" type="datetime-local" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.ends') }}</span>
          <input v-model="endsAt" type="datetime-local" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.break') }}</span>
          <input v-model.number="breakMinutes" type="number" min="0" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
        </label>
        <label v-if="recordType === 'shift'" class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.standby') }}</span>
          <input v-model.number="standbyMinutes" type="number" min="0" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
        </label>
        <!--
          § 117 se nabízí JEN u ztíženého prostředí. U noční práce ani o víkendu
          zákon násobení příplatku počtem vlivů nezná, takže pole, které by tam
          šlo vyplnit, by vedlo jen na odmítnutí ze serveru.
        -->
        <label v-if="difficultyFactorsVisible" class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.editor.difficulty_factors') }}</span>
          <input
            v-model.number="difficultyFactorCount"
            data-test="time-editor-difficulty-factors"
            type="number"
            min="1"
            max="255"
            step="1"
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm"
          >
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.time.editor.difficulty_factors_hint') }}</span>
        </label>
      </div>
      <div v-if="recordType === 'shift'" class="mt-4 flex flex-wrap gap-5">
        <label class="inline-flex items-center gap-2 text-sm"><input v-model="remoteWork" type="checkbox"> {{ t('payroll.time.editor.remote') }}</label>
        <label class="inline-flex items-center gap-2 text-sm"><input v-model="publish" type="checkbox"> {{ t('payroll.time.editor.publish') }}</label>
      </div>
      <div class="mt-5 flex flex-wrap justify-end gap-2">
        <div class="flex flex-col items-end gap-1.5">
          <div class="flex flex-wrap justify-end gap-2">
            <button
              type="button"
              :class="btnOutline('neutral')"
              :disabled="saving || recordBlockedReason !== null"
              :title="disabledTitle(recordBlockedReason !== null, recordBlockedReason)"
              data-test="time-record-save-next"
              @click="saveRecordAndContinue"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>
              {{ t('payroll.time.editor.save_and_next') }}
            </button>
            <button
              type="submit"
              :class="btnFilled('primary')"
              :disabled="saving || recordBlockedReason !== null"
              :title="disabledTitle(recordBlockedReason !== null, recordBlockedReason)"
              data-test="time-record-save"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
          </div>
          <p v-if="recordBlockedReason" :class="BTN_DISABLED_NOTE" data-test="time-record-save-blocked">
            {{ recordBlockedReason }}
          </p>
          <p v-else-if="recordLongWarning" class="text-xs text-warning-700" data-test="time-record-long-warning">
            {{ recordLongWarning }}
          </p>
        </div>
      </div>
      </form>

      <details :open="editingRecord !== null" class="mt-4 border-t border-neutral-200 pt-3" data-test="time-records">
        <summary class="cursor-pointer text-sm font-medium text-neutral-900">
          {{ t('payroll.time.records.title', { name: selected?.employment.full_name ?? '' }) }}
        </summary>
        <p class="mt-1 max-w-prose text-xs text-neutral-600">{{ t('payroll.time.records.hint') }}</p>
        <p v-if="selected && !usesDailyEntries(selected)" class="mt-2 rounded-md border border-warning-200 bg-warning-50 p-3 text-xs text-warning-800" data-test="time-inactive-records-hint">{{ t('payroll.worked_hours.inactive_entries_hint') }}</p>
        <p v-if="selectedRecords.length === 0" class="mt-3 text-sm text-neutral-500">{{ t('payroll.time.records.empty') }}</p>
        <ul v-else class="mt-3 divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-surface">
          <li
            v-for="row in selectedRecords"
            :key="`${row.kind}-${row.id}`"
            class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
            :class="editingRecord?.id === row.id && editingRecord?.kind === row.kind ? 'bg-payroll-50' : ''"
            :data-test="`time-record-${row.kind}-${row.id}`"
          >
            <span class="min-w-0">
              <span class="font-medium text-neutral-900">{{ formatRecordRange(row) }}</span>
              <span class="text-neutral-600"> · {{ row.label }} · {{ formatPayrollMinutes(row.netMinutes) }} h</span>
              <span v-if="row.inactive" class="ml-2 rounded bg-neutral-100 px-1.5 py-0.5 text-xs text-neutral-600" data-test="time-inactive-entry">{{ t('payroll.worked_hours.inactive_entry') }}</span>
              <span v-if="row.tooLong" class="ml-2 inline-flex rounded-full bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-700" data-test="time-record-too-long">
                {{ t('payroll.time.records.too_long') }}
              </span>
            </span>
            <span v-if="canWrite && selected?.month.status === 'open' && !row.inactive" class="flex flex-wrap gap-2">
              <button type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" :disabled="saving" data-test="time-record-edit" @click="editRecord(row)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                {{ t('payroll.time.records.edit') }}
              </button>
              <button type="button" :class="[btnOutline('danger'), 'whitespace-nowrap']" :disabled="saving" data-test="time-record-cancel" @click="openRecordCancellation(row)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                {{ t('payroll.time.records.cancel') }}
              </button>
            </span>
          </li>
        </ul>
        <p v-if="selected && selected.month.status !== 'open' && selectedRecords.length > 0" class="mt-2 text-xs text-neutral-500">
          {{ t('payroll.time.records.month_locked') }}
        </p>
      </details>
    </Drawer>

    <Modal
      v-if="cancelCandidate"
      :title="t('payroll.time.records.cancel_title')"
      width-class="max-w-md"
      @close="cancelCandidate = null"
    >
      <p class="text-sm text-neutral-700" data-test="time-record-cancel-text">
        {{ t('payroll.time.records.cancel_text', { range: formatRecordRange(cancelCandidate.row), kind: cancelCandidate.row.label }) }}
      </p>
      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="cancelCandidate = null">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="button" :class="btnFilled('danger')" :disabled="saving" data-test="time-record-cancel-confirm" @click="confirmCancelRecord">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
          {{ t('payroll.time.records.cancel_confirm') }}
        </button>
      </div>
    </Modal>

    <section v-if="importOpen" class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
      <h2 class="text-lg font-semibold text-neutral-900">{{ t('payroll.time.import.title') }}</h2>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <button v-for="kind in (['entries', 'daily_plan'] as const)" :key="kind" type="button"
          :class="importKind === kind ? btnFilled('primary') : btnOutline('neutral')"
          :aria-pressed="importKind === kind" :disabled="saving" :data-test="`time-import-kind-${kind}`"
          @click="selectImportKind(kind)">
          {{ t(`payroll.time.import.daily.tab_${kind}`) }}
        </button>
        <button type="button" :class="btnOutline('neutral')" data-test="time-import-template" @click="downloadImportTemplate">
          {{ t(importKind === 'daily_plan' ? 'payroll.time.import.daily.template_xlsx' : 'payroll.time.import.daily.template_csv') }}
        </button>
      </div>
      <p class="mt-3 text-sm text-neutral-600">{{ t(importKind === 'daily_plan' ? 'payroll.time.import.daily.hint' : 'payroll.time.import.hint') }}</p>
      <fieldset v-if="importKind === 'daily_plan'" :disabled="saving" class="mt-3 space-y-2 text-sm text-neutral-700">
        <label class="flex items-center gap-2"><input v-model="dailyPublishShifts" type="checkbox" data-test="time-import-publish-shifts"> {{ t('payroll.time.import.daily.publish') }}</label>
        <label class="flex items-center gap-2"><input v-model="dailyApproveAbsences" type="checkbox" data-test="time-import-approve-absences"> {{ t('payroll.time.import.daily.approve') }}</label>
        <div v-if="dailyApproveAbsences" class="ml-5 space-y-2">
          <label class="flex items-center gap-2"><input v-model="dailyInsuranceConfirmed" type="checkbox"> {{ t('payroll.time.import.daily.insurance_confirmed') }}</label>
          <label class="flex items-center gap-2"><input v-model="dailyBenefitExcluded" type="checkbox"> {{ t('payroll.time.import.daily.benefit_excluded') }}</label>
        </div>
      </fieldset>
      <div class="mt-4 space-y-4">
        <PayrollFileDropzone
          :key="importKind"
          :accept="importKind === 'daily_plan' ? '.xlsx' : '.csv,.xlsx'"
          :allowed-extensions="importKind === 'daily_plan' ? ['xlsx'] : ['csv', 'xlsx']"
          dropzone-test-id="payroll-time-import-dropzone"
          input-test-id="payroll-time-import-file"
          selected-test-id="payroll-time-import-selected"
          :disabled="saving"
          :selected-file-name="importName"
          :error="importFileError"
          :drop-hint="t(importKind === 'daily_plan' ? 'payroll.time.import.daily.drop_hint' : 'payroll.time.import.drop_hint')"
          :drop-active-hint="t('payroll.time.import.drop_active')"
          :file-hint="t('payroll.time.import.file_limit')"
          :choose-file-text="t('payroll.time.import.choose_file')"
          :selected-text="importName ? t('payroll.time.import.selected_file', { name: importName }) : ''"
          @selected="loadImportFile"
          @rejected="rejectImportFile"
        />
        <div class="flex flex-wrap items-center gap-3">
          <button :class="btnOutline('neutral')" :disabled="saving || !importContent" @click="previewImport">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.search" /></svg>
            {{ t('payroll.time.import.preview') }}
          </button>
          <div v-if="importPreview" class="flex flex-col gap-1.5">
            <button
              :class="btnFilled('primary')"
              :disabled="saving || importBlockedReason !== null"
              :title="disabledTitle(importBlockedReason !== null, importBlockedReason)"
              data-test="time-import-apply"
              @click="applyImport"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.upload" /></svg>
              {{ t('payroll.time.import.apply') }}
            </button>
            <p v-if="importBlockedReason" :class="BTN_DISABLED_NOTE" data-test="time-import-apply-blocked">
              {{ importBlockedReason }}
            </p>
          </div>
        </div>
      </div>
      <div v-if="importPreview || dailyReport" class="mt-4 rounded-lg bg-neutral-50 p-4 text-sm" role="status">
        <p v-if="dailyReport" class="font-medium" data-test="time-import-daily-result">
          {{ t('payroll.time.import.daily.report', { id: dailyReport.id }) }}
          <span v-if="dailyReport.replayed">{{ t('payroll.time.import.daily.replayed') }}</span>
        </p>
        <p>{{ t('payroll.time.import.summary', { ...dailyReport, ...importPreview }) }}</p>
        <p v-if="importPreview && importFormat === 'xlsx'" class="mt-2 text-neutral-600">{{ t('payroll.time.import.xlsx_security') }}</p>
        <ul v-if="dailyPreview?.rows.length || dailyReport?.rows?.length" class="mt-3 max-h-72 divide-y divide-neutral-200 overflow-auto">
          <li v-for="row in (dailyPreview?.rows ?? dailyReport?.rows ?? [])" :key="row.row_number" class="flex flex-wrap gap-x-3 gap-y-1 py-2" data-test="time-import-daily-row">
            <span class="font-medium">{{ row.row_number }} · {{ row.code }}</span>
            <span>{{ row.date }}</span>
            <span>{{ t(`payroll.time.import.daily.type.${row.type}`) }}</span>
            <span v-if="row.starts_at && row.ends_at">{{ row.starts_at.slice(11, 16) }}–{{ row.ends_at.slice(11, 16) }}</span>
            <span>{{ t(`payroll.time.import.daily.status.${row.status}`) }}</span>
          </li>
        </ul>
        <ul v-if="importPreview?.errors.length || dailyReport?.errors.length" class="mt-3 max-h-72 space-y-1 overflow-auto text-danger-600">
          <li v-for="error in (importPreview?.errors ?? dailyReport?.errors ?? [])" :key="`${error.row_number}-${error.error_code}`">
            {{ t('payroll.time.import.row_error', { row: error.row_number, message: error.error_message }) }}
          </li>
        </ul>
      </div>
    </section>

    <!--
      Zúžení dělá server, takže lišta už nemá co „ořezávat" — buď vztah v období
      docházku má, nebo ho seznam nemá vůbec a řekne to větou.
    -->
    <PayrollFocusNotice
      v-if="focusName"
      :name="focusName"
      @clear="clearFocus"
    />
    <PayrollFocusNotice
      v-else-if="focusMissing && focusKnownName"
      :name="focusKnownName"
      named
      empty
      @clear="clearFocus"
    />
    <PayrollFocusNotice
      v-else-if="focusMissing"
      :name="String(focusEmploymentId)"
      missing
      @clear="clearFocus"
    />

    <!--
      ─── Měsíční mřížka ────────────────────────────────────────────────────
      Od tabletu výš. Jedenatřicet sloupců se na telefon nevejde ani ve scrollu:
      buňka by byla užší než prst a zadání dne by skončilo překlepem, který se
      pozná až na výplatní pásce. Na mobilu proto zůstává řádkové zadání
      (editor + karty níž) a mřížka se nabídne větou.
    -->
    <section
      v-if="!historyVisible && currentOverview && !loadFailed && gridRows.length > 0"
      class="hidden rounded-xl border border-neutral-200 bg-surface shadow-sm md:block"
      data-test="payroll-time-grid"
    >
      <div class="flex flex-wrap items-start justify-between gap-3 border-b border-neutral-200 p-4">
        <div>
          <h2 class="font-semibold text-neutral-900">{{ t('payroll.time.grid.title') }}</h2>
          <p class="mt-1 max-w-prose text-sm text-neutral-500">{{ t('payroll.time.grid.subtitle') }}</p>
        </div>
        <ActionBar :actions="gridActions" />
      </div>

      <div class="flex flex-wrap items-end gap-4 border-b border-neutral-200 px-4 py-3">
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.grid.category') }}</span>
          <select
            v-model="gridCategory"
            class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
            data-test="grid-category"
          >
            <option v-for="item in categories" :key="item" :value="item">{{ t(`payroll.time.category.${item}`) }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.grid.start_time') }}</span>
          <input v-model="gridStartTime" type="time" class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm" data-test="grid-start-time">
        </label>
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.time.grid.break') }}</span>
          <input v-model.number="gridBreakMinutes" type="number" min="0" class="h-9 w-24 rounded-md border border-neutral-300 bg-surface px-3 text-sm" data-test="grid-break">
        </label>
        <p class="max-w-prose text-xs text-neutral-500">{{ t('payroll.time.grid.hours_hint') }}</p>
      </div>

      <!--
        Příznaky nad hodinami se nesčítají do odpracované doby. Věta tu není
        pro parádu: bez ní by uživatel čekal, že „noční 8h" přidá osm hodin.
      -->
      <p
        v-if="!gridEditableCategory"
        class="border-b border-warning-200 bg-warning-50 px-4 py-2 text-xs text-warning-800"
        data-test="grid-flag-notice"
      >{{ t('payroll.time.grid.flag_notice') }}</p>

      <p v-if="gridNote" class="border-b border-neutral-200 bg-neutral-50 px-4 py-2 text-sm text-neutral-700" data-test="grid-note">
        {{ gridNote }}
      </p>
      <div
        v-if="gridSaveError"
        class="border-b border-danger-200 bg-danger-50 px-4 py-3 text-sm text-danger-700"
        data-test="grid-save-error"
      >
        <p class="font-medium">{{ gridSaveError }}</p>
        <ul v-if="gridCellErrorList.length" class="mt-2 space-y-1 text-xs">
          <li v-for="failure in gridCellErrorList" :key="failure.key">
            {{ failure.name }} · {{ failure.date }} - {{ failure.message }}
          </li>
        </ul>
        <p v-if="gridCellErrorCount > gridCellErrorList.length" class="mt-1 text-xs">
          {{ t('payroll.time.grid.more_errors', { count: gridCellErrorCount - gridCellErrorList.length }) }}
        </p>
      </div>

      <div ref="gridBody" class="overflow-x-auto">
        <table class="min-w-full border-separate border-spacing-0 text-xs">
          <thead>
            <tr class="text-neutral-500">
              <th scope="col" class="sticky left-0 z-10 bg-surface px-3 py-2 text-left font-medium">
                {{ t('payroll.time.columns.employee') }}
              </th>
              <th
                v-for="day in gridDays"
                :key="day.date"
                scope="col"
                class="px-1 py-2 text-center font-medium"
                :class="day.weekend ? 'bg-neutral-50 text-neutral-400' : ''"
              >
                <span class="block">{{ day.day }}</span>
                <span class="block text-[10px] uppercase">{{ t(`payroll.time.grid.weekdays.${day.weekday}`) }}</span>
              </th>
              <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('payroll.time.grid.worked') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, rowIndex) in gridRows" :key="row.item.employment.id" class="border-t border-neutral-100">
              <th scope="row" class="sticky left-0 z-10 max-w-[16rem] bg-surface px-3 py-1 text-left font-normal">
                <span class="block truncate font-medium text-neutral-900">{{ row.item.employment.full_name }}</span>
                <span class="block font-mono text-[10px] text-neutral-400">{{ row.item.employment.code }}</span>
                <span v-if="!usesDailyEntries(row.item)" class="block text-[10px] text-payroll-700" data-test="grid-summary-source">{{ t(timeSource(row.item) === 'manual_summary' ? 'payroll.worked_hours.source_manual' : 'payroll.worked_hours.source_import') }}</span>
              </th>
              <td
                v-for="(day, dayIndex) in gridDays"
                :key="day.date"
                class="px-0.5 py-1 text-center"
                :class="!row.cells.get(day.date)?.workday ? 'bg-neutral-50' : ''"
              >
                <input
                  :data-grid-pos="`${rowIndex}-${dayIndex}`"
                  :data-test="`grid-cell-${row.item.employment.id}-${day.date}`"
                  :data-work-entries="day.date === gridDays[0]?.date ? row.item.employment.id : undefined"
                  :value="gridValue(row, day.date)"
                  :disabled="!canWrite || row.item.month.status !== 'open' || gridCellLocked(row, day.date) || row.cells.get(day.date)?.outside || gridSaving"
                  :title="gridCellTitle(row, day.date)"
                  :aria-label="t('payroll.time.grid.cell_label', { name: row.item.employment.full_name, date: day.date })"
                  :aria-invalid="Boolean(gridCellErrors[gridKey(row.item.employment.id, day.date)])"
                  class="h-8 w-12 rounded border bg-surface px-1 text-center disabled:bg-neutral-100 disabled:text-neutral-400"
                  :class="gridCellClass(row, day.date)"
                  inputmode="decimal"
                  autocomplete="off"
                  @input="setGridValue(row.item.employment.id, day.date, ($event.target as HTMLInputElement).value)"
                  @keydown="onGridKeydown($event, rowIndex, dayIndex)"
                >
                <button
                  v-if="canWrite && row.item.month.status === 'open' && row.cells.get(day.date)?.entry"
                  type="button"
                  :class="[btnOutlineSm('danger'), 'mt-0.5 !h-6 !px-1']"
                  :data-test="`grid-cancel-${row.item.employment.id}-${day.date}`"
                  :aria-label="t('payroll.time.records.cancel')"
                  :title="t('payroll.time.records.cancel')"
                  :disabled="saving || gridSaving"
                  @click="openGridCancellation(row, day.date)"
                >
                  <svg class="h-3 w-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
                </button>
                <span
                  v-if="gridCellFlags(row, day.date)"
                  class="mt-0.5 block text-[9px] leading-none text-payroll-600"
                  aria-hidden="true"
                >•</span>
              </td>
              <td class="px-3 py-1 text-right font-medium text-neutral-700" :data-test="`grid-worked-total-${row.item.employment.id}`">
                {{ usesDailyEntries(row.item) ? formatPayrollMinutes(gridRowWorked(row)) : workedTimeLabel(row.item) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!--
        Jedno společné Uložit dole, ne tlačítko u každého řádku — mřížka je
        jeden formulář o sedmi stech políčkách, ne dvacet pět formulářů.
      -->
      <div class="sticky z-20 bottom-[var(--app-footer-height,0px)] flex flex-wrap items-center justify-end gap-3 border-t border-neutral-200 bg-surface/95 px-4 py-3">
        <p class="mr-auto text-xs text-neutral-500">{{ t('payroll.time.grid.keyboard_hint', { primary: primaryModifierLabel }) }}</p>
        <div class="flex flex-col items-end gap-1.5">
          <button
            :class="btnFilled('primary')"
            :disabled="gridBlockedReason !== null || gridSaving"
            :title="disabledTitle(gridBlockedReason !== null, gridBlockedReason)"
            data-test="grid-save"
            @click="saveGrid"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
            {{ t('payroll.time.grid.save', { count: gridDirtyCount }) }}
          </button>
          <p v-if="gridBlockedReason" :class="BTN_DISABLED_NOTE" data-test="grid-save-blocked">
            {{ gridBlockedReason }}
          </p>
        </div>
      </div>
    </section>
    <p
      v-if="!historyVisible && currentOverview && !loadFailed && gridRows.length > 0"
      class="rounded-lg border border-neutral-200 bg-neutral-50 px-4 py-3 text-sm text-neutral-600 md:hidden"
      data-test="grid-mobile-note"
    >{{ t('payroll.time.grid.mobile_note') }}</p>

    <!--
      ─── Historie po měsících ──────────────────────────────────────────────
      Čtení, ne zadávání: řádek je celý měsíc se stejnými součty, jaké ukazuje
      spodní tabulka v rozsahu „Měsíc". Zpátky k zadávání vede „Otevřít měsíc".
    -->
    <section
      v-if="historyVisible"
      class="rounded-xl border border-neutral-200 bg-surface shadow-sm"
      data-test="payroll-time-history"
    >
      <div class="flex flex-wrap items-start justify-between gap-3 border-b border-neutral-200 p-4">
        <div>
          <h2 class="font-semibold text-neutral-900">{{ t('payroll.time.history.title') }}</h2>
          <p class="mt-1 max-w-prose text-sm text-neutral-500">{{ t('payroll.time.history.subtitle') }}</p>
        </div>
        <p v-if="history" class="text-xs text-neutral-500" data-test="history-range">
          {{ t('payroll.time.history.range', {
            from: formatPeriod(history.range.from),
            to: formatPeriod(history.range.to),
          }) }}
        </p>
      </div>

      <div v-if="historyLoading" class="space-y-3 p-4">
        <div v-for="index in 4" :key="index" class="h-12 animate-pulse rounded-lg bg-neutral-100" />
      </div>
      <EmptyState
        v-else-if="historyFailed"
        variant="failed"
        data-test="history-failed"
        :message="t('payroll.time.history.load_failed')"
        @action="loadHistory"
      />
      <div v-else-if="!history?.items.length" class="p-8 text-center">
        <h3 class="font-semibold text-neutral-900">{{ t('payroll.time.history.empty') }}</h3>
        <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.time.history.empty_hint') }}</p>
      </div>
      <template v-else>
        <div class="hidden overflow-x-auto md:block">
          <table data-test="payroll-time-history-table" class="min-w-full divide-y divide-neutral-200 text-sm">
            <thead><tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
              <th class="px-4 py-3">{{ t('payroll.time.history.period') }}</th>
              <th class="px-4 py-3">{{ t('payroll.time.columns.fund') }}</th>
              <th class="px-4 py-3">{{ t('payroll.time.columns.plan') }}</th>
              <th class="px-4 py-3">{{ t('payroll.time.columns.actual') }}</th>
              <th class="px-4 py-3">{{ t('payroll.time.columns.difference') }}</th>
              <th class="px-4 py-3">{{ t('payroll.time.columns.status') }}</th>
              <th class="px-4 py-3">{{ t('payroll.time.history.records') }}</th>
              <th class="px-4 py-3 text-right">{{ t('payroll.time.columns.actions') }}</th>
            </tr></thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="month in history.items" :key="month.period" :data-test="`history-row-${month.period}`">
                <td class="px-4 py-3 font-medium text-neutral-900">{{ formatPeriod(month.period) }}<PayrollTimeSourceNotice v-if="!usesDailyEntries(month)" :source="timeSource(month)" :manual-summary="month.manual_summary" :employment-id="history.employment.id" :period="month.period" /></td>
                <td class="px-4 py-3">{{ formatPayrollMinutes(month.summary.fund_minutes) }}</td>
                <td class="px-4 py-3">{{ formatPayrollMinutes(month.summary.planned_minutes) }}</td>
                <td class="px-4 py-3" :data-test="`history-actual-${month.period}`">{{ workedTimeLabel(month) }}</td>
                <td class="px-4 py-3" :class="payrollTimeDifferenceMinutes(month.summary) === 0 ? 'text-success-600' : 'text-warning-700'">{{ differenceLabel(month.summary) }}</td>
                <td class="px-4 py-3"><span class="rounded-full px-2 py-1 text-xs font-medium" :class="historyStatusClass(month)">{{ t(`payroll.time.status.${historyStatusKey(month)}`) }}</span></td>
                <td class="px-4 py-3 text-xs text-neutral-500">{{ t(usesDailyEntries(month) ? 'payroll.time.history.records_value' : 'payroll.worked_hours.inactive_record_counts', { shifts: month.shift_count, entries: month.entry_count }) }}</td>
                <td class="px-4 py-3">
                  <div class="flex flex-wrap justify-end gap-2">
                    <button
                      :class="btnOutline('neutral')"
                      :data-test="`history-open-${month.period}`"
                      @click="openHistoryMonth(month.period)"
                    >
                      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.search" /></svg>
                      {{ t('payroll.time.history.open_month') }}
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="space-y-3 p-4 md:hidden">
          <article v-for="month in history.items" :key="month.period" class="rounded-lg border border-neutral-200 p-4">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <h3 class="font-semibold text-neutral-900">{{ formatPeriod(month.period) }}</h3>
              <PayrollTimeSourceNotice v-if="!usesDailyEntries(month)" :source="timeSource(month)" :manual-summary="month.manual_summary" :employment-id="history.employment.id" :period="month.period" />
              <span class="rounded-full px-2 py-1 text-xs font-medium" :class="historyStatusClass(month)">{{ t(`payroll.time.status.${historyStatusKey(month)}`) }}</span>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
              <div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.fund') }}</dt><dd>{{ formatPayrollMinutes(month.summary.fund_minutes) }}</dd></div>
              <div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.plan') }}</dt><dd>{{ formatPayrollMinutes(month.summary.planned_minutes) }}</dd></div>
              <div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.actual') }}</dt><dd>{{ workedTimeLabel(month) }}</dd></div>
              <div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.difference') }}</dt><dd>{{ differenceLabel(month.summary) }}</dd></div>
            </dl>
            <div class="mt-4 flex flex-wrap gap-2">
              <button :class="btnOutline('neutral')" @click="openHistoryMonth(month.period)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.search" /></svg>
                {{ t('payroll.time.history.open_month') }}
              </button>
            </div>
          </article>
        </div>
        <PaginationBar
          embedded
          :page="historyPage"
          :per-page="12"
          :total="history.total"
          @update:page="goToHistoryPage"
        />
      </template>
    </section>

    <div v-else-if="loading && !currentOverview" class="space-y-3">
      <div v-for="index in 4" :key="index" class="h-28 animate-pulse rounded-xl bg-neutral-100" />
    </div>
    <EmptyState
      v-else-if="loadFailed"
      variant="failed"
      boxed
      data-test="load-failed"
      :message="t('payroll.time.load_failed_hint')"
      @action="load"
    />
    <section v-else-if="!overview?.items.length" class="rounded-xl border border-neutral-200 bg-surface p-8 text-center">
      <h2 class="font-semibold text-neutral-900">{{ t('payroll.time.empty') }}</h2>
      <p class="mt-1 text-sm text-neutral-500">{{ t('payroll.time.empty_hint') }}</p>
    </section>
    <section v-else class="rounded-xl border border-neutral-200 bg-surface shadow-sm">
      <div class="hidden flex-wrap items-center justify-end gap-2 border-b border-neutral-200 px-4 py-2 md:flex">
        <ColumnPicker :ctrl="tbl" />
        <DensityToggle :ctrl="tbl" />
      </div>
      <div class="hidden overflow-x-auto md:block">
        <table v-column-labels="tbl" data-test="payroll-time-summary" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
          <thead><tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
            <th class="w-10 px-4 py-3">
              <input
                type="checkbox"
                :checked="allSelectableSelected"
                :aria-label="t('payroll.time.bulk.select_all')"
                @change="toggleAllVisible"
              >
            </th>
            <th class="px-4 py-3">{{ t('payroll.time.columns.employee') }}</th>
            <th v-if="tbl.isVisible('fund')" class="px-4 py-3">{{ t('payroll.time.columns.fund') }}</th>
            <th v-if="tbl.isVisible('plan')" class="px-4 py-3">{{ t('payroll.time.columns.plan') }}</th>
            <th v-if="tbl.isVisible('actual')" class="px-4 py-3">{{ t('payroll.time.columns.actual') }}</th>
            <th v-if="tbl.isVisible('difference')" class="px-4 py-3">{{ t('payroll.time.columns.difference') }}</th>
            <th v-if="tbl.isVisible('status')" class="px-4 py-3">{{ t('payroll.time.columns.status') }}</th>
            <th class="px-4 py-3 text-right">{{ t('payroll.time.columns.actions') }}</th>
          </tr></thead>
          <tbody class="divide-y divide-neutral-100">
            <template v-for="item in visibleItems" :key="item.employment.id">
            <tr>
              <td class="px-4 py-3">
                <input
                  v-if="item.month.status === 'open'"
                  type="checkbox"
                  :checked="selectedEmploymentIds.includes(item.employment.id)"
                  :aria-label="t('payroll.time.bulk.select', { name: item.employment.full_name })"
                  @change="toggleSelection(item.employment.id)"
                >
              </td>
              <td class="px-4 py-3"><p class="font-medium text-neutral-900">{{ item.employment.full_name }}</p><p class="text-xs text-neutral-500">{{ relationLabel(item.employment.relation_type) }}</p><p class="font-mono text-[11px] text-neutral-400">{{ item.employment.code }}</p><PayrollTimeSourceNotice v-if="!usesDailyEntries(item)" :source="timeSource(item)" :manual-summary="item.manual_summary" :employment-id="item.employment.id" :period="period" :month-row-version="item.month.status === 'open' ? item.month.row_version : null" :can-switch="canWrite && auth.canWrite('payroll.inputs.write')" :name="item.employment.full_name" :published-shift-count="publishedShiftCount(item)" @switched="load()" /><div v-if="importNeedsHourlyRate(item)" class="mt-2 space-y-1" :data-test="`time-import-needs-rate-${item.employment.id}`"><p class="max-w-xs text-xs text-warning-800">{{ t('payroll.worked_hours.switch_to_entries.needs_rate') }}</p><RouterLink :to="{ name: 'payroll-people', query: { person: String(item.employment.employee_id) } }" :class="[btnOutlineSm('warning'), 'whitespace-nowrap']"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('payroll.worked_hours.switch_to_entries.open_card') }}</RouterLink><template v-if="item.import_amounts_keepable"><p class="max-w-xs pt-1 text-xs text-neutral-600">{{ t('payroll.worked_hours.switch_to_entries.keep.hint') }}</p><PayrollSwitchToEntriesButton keep-import-inputs :employment-id="item.employment.id" :period="period" :month-row-version="item.month.row_version" :name="item.employment.full_name" :published-shift-count="publishedShiftCount(item)" :entry-count="item.entries.length" @switched="load()" /></template><p v-else class="max-w-xs pt-1 text-xs text-neutral-600" :data-test="`time-import-keep-blocked-${item.employment.id}`">{{ t('payroll.worked_hours.switch_to_entries.keep.blocked') }}</p></div><p v-if="item.import_summary_comparison?.differs" class="mt-2 max-w-xs text-xs text-neutral-500" :data-test="`time-import-comparison-${item.employment.id}`">{{ importComparisonText(item) }}</p></td>
              <td v-if="tbl.isVisible('fund')" class="px-4 py-3">{{ formatPayrollMinutes(item.summary.fund_minutes) }}</td>
              <td v-if="tbl.isVisible('plan')" class="px-4 py-3">{{ formatPayrollMinutes(item.summary.planned_minutes) }}</td>
              <td v-if="tbl.isVisible('actual')" class="px-4 py-3" :data-test="`time-actual-${item.employment.id}`">{{ workedTimeLabel(item) }}</td>
              <td v-if="tbl.isVisible('difference')" class="px-4 py-3" :class="differenceClass(item)">{{ differenceLabel(item.summary) }}</td>
              <td v-if="tbl.isVisible('status')" class="px-4 py-3"><span class="rounded-full px-2 py-1 text-xs font-medium" :class="monthStatusClass(item)">{{ t(`payroll.time.status.${monthStatusKey(item)}`) }}</span></td>
              <td class="px-4 py-3"><div class="flex flex-wrap justify-end gap-2">
                <button v-if="canWrite && item.month.status === 'open'" :class="btnOutline('neutral')" :data-work-entries="item.employment.id" @click="openEditor(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.time.add') }}</button>
                <RouterLink v-if="canWrite && item.month.status === 'open'" :to="absenceRoute(item)" :class="[btnOutline('neutral'), 'whitespace-nowrap']" :data-test="`time-absence-${item.employment.id}`"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>{{ t('payroll.time.absence_action') }}</RouterLink>
                <button v-if="canApprove && item.month.status === 'open'" :class="btnOutline('success')" :disabled="saving" @click="openApproval(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>{{ t('payroll.time.approve') }}</button>
                <button v-if="canReopen && item.month.status === 'approved'" :class="btnOutline('warning')" :disabled="saving" @click="openReopen(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.uturn" /></svg>{{ t('payroll.time.reopen') }}</button>
                <details v-if="canWrite" class="relative" :data-test="`time-more-${item.employment.id}`">
                  <summary :class="[btnOutline('neutral'), 'list-none cursor-pointer whitespace-nowrap']"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.chevron" /></svg>{{ t('payroll.time.more_actions') }}</summary>
                  <div class="absolute right-0 z-20 mt-1 flex w-72 flex-col gap-1 rounded-lg border border-neutral-200 bg-surface p-2 text-left shadow-lg">
                    <button v-if="item.month.status === 'open' && publishedShiftCount(item) > 0" type="button" class="flex items-start gap-2 rounded-md px-2 py-1.5 text-left text-sm text-danger-700 hover:bg-danger-50" :disabled="saving" :data-test="`time-unpublish-shifts-${item.employment.id}`" @click="unpublishShifts(item)">
                      <svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.uturn" /></svg>
                      {{ t('payroll.time.unpublish_shifts.action') }}
                    </button>
                    <button v-if="item.month.status === 'open'" type="button" class="flex items-start gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-neutral-100" :disabled="saving" :title="t('payroll.time.plan_shifts.hint')" :data-test="`plan-shifts-${item.employment.id}`" @click="openShiftPlan([item], false)"><svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg><span><span class="block font-medium">{{ t('payroll.time.plan_shifts.action') }}</span><span class="block text-xs text-neutral-500">{{ t('payroll.time.plan_shifts.short_hint') }}</span></span></button>
                    <button v-if="item.month.status === 'open'" type="button" class="flex items-start gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-neutral-100" :disabled="saving" :data-work-calendar="item.employment.id" @click="createCalendar(item)"><svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg><span><span class="block font-medium">{{ t(item.calendar ? 'payroll.time.calendar.new_version' : 'payroll.time.calendar.create') }}</span><span class="block text-xs" :class="item.calendar ? 'text-warning-700' : 'text-neutral-500'">{{ t(item.calendar ? 'payroll.time.calendar.new_version_hint' : 'payroll.time.calendar.short_hint') }}</span></span></button>
                    <button type="button" class="flex items-start gap-2 rounded-md px-2 py-1.5 text-left text-sm hover:bg-neutral-100" :disabled="saving" @click="openConsent(item)"><svg class="mt-0.5 h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.doc" /></svg><span class="font-medium">{{ t('payroll.time.overtime.consent_action') }}</span></button>
                  </div>
                </details>
              </div></td>
            </tr>
            <tr v-if="overtimeVisible(item)" :data-test="`overtime-limits-${item.employment.id}`">
              <td />
              <td :colspan="detailColspan" class="px-4 pb-4">
                <div class="rounded-lg border px-3 py-2 text-sm" :class="overtimePanelClass(item)">
                  <p class="text-xs font-semibold uppercase tracking-wide">{{ t('payroll.time.overtime.title') }}</p>
                  <p
                    v-if="overtimeProhibitions(item).length"
                    data-test="overtime-prohibition-banner"
                    class="mt-1 max-w-prose text-xs font-semibold leading-snug"
                  >{{ t('payroll.time.overtime.prohibition_banner') }}</p>
                  <p
                    v-for="finding in item.overtime_limits?.findings ?? []"
                    :key="finding.code + finding.scope_from"
                    class="mt-1 max-w-prose leading-snug"
                    :data-test="`overtime-finding-${finding.code}`"
                  >
                    <span class="mr-2 rounded bg-surface/70 px-1.5 py-0.5 text-[11px] font-medium">{{ finding.provision }}</span>
                    {{ finding.code === 'overtime_manual_summary_review_required' ? t('payroll.time.overtime.manual_review') : finding.message }}
                  </p>
                  <p class="mt-1 text-xs">{{ overtimeYearSummary(item) }} {{ overtimeConsentSummary(item) }}</p>
                  <p
                    v-if="overtimeAveragingSummary(item)"
                    class="mt-1 text-xs"
                    :data-test="`overtime-averaging-${item.employment.id}`"
                  >{{ overtimeAveragingSummary(item) }}</p>
                  <!--
                    Náhradní volno se eviduje na dvou místech (absence = den
                    čerpání, kompenzace = den přesčasu). Jednostranný zápis je
                    tichá vada, tak se pojmenuje místo aby se nechal být.
                  -->
                  <p
                    v-for="code in item.compensatory_time_off_check?.findings ?? []"
                    :key="code"
                    class="mt-1 max-w-prose text-xs font-medium leading-snug text-warning-800"
                    :data-test="`compensatory-time-off-${code}`"
                  >{{ t(`payroll.time.overtime.compensatory_check.${code}`) }}</p>
                  <div v-if="canWrite" class="mt-2 flex flex-wrap gap-2">
                    <button :class="btnOutline('neutral')" :disabled="saving" @click="openProtection(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.lock" /></svg>{{ t('payroll.time.overtime.protection_action') }}</button>
                    <button :class="btnOutline('neutral')" :disabled="saving" @click="openCompensation(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>{{ t('payroll.time.overtime.compensation_action') }}</button>
                  </div>
                </div>
              </td>
            </tr>
            <tr v-if="item.juvenile_work_time?.length" :data-test="`juvenile-work-time-${item.employment.id}`">
              <td />
              <td :colspan="detailColspan" class="px-4 pb-4">
                <div class="rounded-lg border border-warning-500/40 bg-warning-50 px-3 py-2 text-sm text-warning-700">
                  <p class="text-xs font-semibold uppercase tracking-wide">{{ t('payroll.time.juvenile.title') }}</p>
                  <p class="mt-1 max-w-prose text-xs leading-snug">{{ t('payroll.time.juvenile.hint') }}</p>
                  <p
                    v-for="finding in item.juvenile_work_time"
                    :key="finding.code + finding.scope_from"
                    class="mt-1 max-w-prose leading-snug"
                    :data-test="`juvenile-finding-${finding.code}`"
                  >
                    <span class="mr-2 rounded bg-surface/70 px-1.5 py-0.5 text-[11px] font-medium">{{ finding.provision }}</span>
                    {{ finding.message }}
                  </p>
                </div>
              </td>
            </tr>
            </template>
          </tbody>
        </table>
      </div>
      <div class="space-y-3 p-4 md:hidden">
        <article v-for="item in visibleItems" :key="item.employment.id" class="rounded-lg border border-neutral-200 p-4">
          <div class="flex flex-wrap items-start justify-between gap-2"><div class="flex items-start gap-3"><input v-if="item.month.status === 'open'" type="checkbox" class="mt-1" :checked="selectedEmploymentIds.includes(item.employment.id)" :aria-label="t('payroll.time.bulk.select', { name: item.employment.full_name })" @change="toggleSelection(item.employment.id)"><div><h2 class="font-semibold text-neutral-900">{{ item.employment.full_name }}</h2><p class="text-xs text-neutral-500">{{ relationLabel(item.employment.relation_type) }}</p><p class="font-mono text-[11px] text-neutral-400">{{ item.employment.code }}</p></div></div><span class="rounded-full px-2 py-1 text-xs font-medium" :class="monthStatusClass(item)">{{ t(`payroll.time.status.${monthStatusKey(item)}`) }}</span></div>
          <PayrollTimeSourceNotice v-if="!usesDailyEntries(item)" :source="timeSource(item)" :manual-summary="item.manual_summary" :employment-id="item.employment.id" :period="period" :month-row-version="item.month.status === 'open' ? item.month.row_version : null" :can-switch="canWrite && auth.canWrite('payroll.inputs.write')" :name="item.employment.full_name" :published-shift-count="publishedShiftCount(item)" @switched="load()" />
          <div v-if="importNeedsHourlyRate(item)" class="mt-3 space-y-1"><p class="text-xs text-warning-800">{{ t('payroll.worked_hours.switch_to_entries.needs_rate') }}</p><RouterLink :to="{ name: 'payroll-people', query: { person: String(item.employment.employee_id) } }" :class="[btnOutlineSm('warning'), 'whitespace-nowrap']"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('payroll.worked_hours.switch_to_entries.open_card') }}</RouterLink><template v-if="item.import_amounts_keepable"><p class="pt-1 text-xs text-neutral-600">{{ t('payroll.worked_hours.switch_to_entries.keep.hint') }}</p><PayrollSwitchToEntriesButton keep-import-inputs :employment-id="item.employment.id" :period="period" :month-row-version="item.month.row_version" :name="item.employment.full_name" :published-shift-count="publishedShiftCount(item)" :entry-count="item.entries.length" @switched="load()" /></template><p v-else class="pt-1 text-xs text-neutral-600" :data-test="`time-import-keep-blocked-m-${item.employment.id}`">{{ t('payroll.worked_hours.switch_to_entries.keep.blocked') }}</p></div>
          <p v-if="item.import_summary_comparison?.differs" class="mt-2 text-xs text-neutral-500">{{ importComparisonText(item) }}</p>
          <dl class="mt-4 grid grid-cols-2 gap-3 text-sm"><div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.fund') }}</dt><dd>{{ formatPayrollMinutes(item.summary.fund_minutes) }}</dd></div><div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.plan') }}</dt><dd>{{ formatPayrollMinutes(item.summary.planned_minutes) }}</dd></div><div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.actual') }}</dt><dd>{{ workedTimeLabel(item) }}</dd></div><div><dt class="text-xs text-neutral-500">{{ t('payroll.time.columns.difference') }}</dt><dd>{{ differenceLabel(item.summary) }}</dd></div></dl>
          <div
            v-if="overtimeVisible(item)"
            class="mt-4 rounded-lg border px-3 py-2 text-sm"
            :class="overtimePanelClass(item)"
          >
            <p class="text-xs font-semibold uppercase tracking-wide">{{ t('payroll.time.overtime.title') }}</p>
            <p
              v-if="overtimeProhibitions(item).length"
              class="mt-1 text-xs font-semibold leading-snug"
            >{{ t('payroll.time.overtime.prohibition_banner') }}</p>
            <p
              v-for="finding in item.overtime_limits?.findings ?? []"
              :key="finding.code + finding.scope_from"
              class="mt-1 leading-snug"
            >
              <span class="mr-2 rounded bg-surface/70 px-1.5 py-0.5 text-[11px] font-medium">{{ finding.provision }}</span>
              {{ finding.code === 'overtime_manual_summary_review_required' ? t('payroll.time.overtime.manual_review') : finding.message }}
            </p>
            <p class="mt-1 text-xs">{{ overtimeYearSummary(item) }} {{ overtimeConsentSummary(item) }}</p>
            <p v-if="overtimeAveragingSummary(item)" class="mt-1 text-xs">{{ overtimeAveragingSummary(item) }}</p>
          </div>
          <div v-if="item.juvenile_work_time?.length" class="mt-4 rounded-lg border border-warning-500/40 bg-warning-50 px-3 py-2 text-sm text-warning-700">
            <p class="text-xs font-semibold uppercase tracking-wide">{{ t('payroll.time.juvenile.title') }}</p>
            <p class="mt-1 text-xs leading-snug">{{ t('payroll.time.juvenile.hint') }}</p>
            <p v-for="finding in item.juvenile_work_time" :key="finding.code + finding.scope_from" class="mt-1 leading-snug">
              <span class="mr-2 rounded bg-surface/70 px-1.5 py-0.5 text-[11px] font-medium">{{ finding.provision }}</span>
              {{ finding.message }}
            </p>
          </div>
          <div class="mt-4 flex flex-wrap gap-2">
            <button v-if="canWrite" :class="btnOutline('neutral')" :disabled="saving" @click="openConsent(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.doc" /></svg>{{ t('payroll.time.overtime.consent_action') }}</button>
            <button v-if="canWrite" :class="btnOutline('neutral')" :disabled="saving" @click="openProtection(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.lock" /></svg>{{ t('payroll.time.overtime.protection_action') }}</button>
            <button v-if="canWrite" :class="btnOutline('neutral')" :disabled="saving" @click="openCompensation(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>{{ t('payroll.time.overtime.compensation_action') }}</button>
            <button v-if="canWrite && item.month.status === 'open'" :class="btnOutline('neutral')" :data-work-entries="item.employment.id" @click="openEditor(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.time.add') }}</button>
            <RouterLink v-if="canWrite && item.month.status === 'open'" :to="absenceRoute(item)" :class="[btnOutline('neutral'), 'whitespace-nowrap']"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>{{ t('payroll.time.absence_action') }}</RouterLink>
            <button v-if="canWrite && item.month.status === 'open'" :class="btnOutline('neutral')" :disabled="saving" :data-work-calendar="item.employment.id" @click="createCalendar(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.cycle" /></svg>{{ t(item.calendar ? 'payroll.time.calendar.new_version' : 'payroll.time.calendar.create') }}</button>
            <button v-if="canWrite && item.month.status === 'open'" :class="btnOutline('neutral')" :disabled="saving" :title="t('payroll.time.plan_shifts.hint')" @click="openShiftPlan([item], false)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>{{ t('payroll.time.plan_shifts.action') }}</button>
            <button v-if="canWrite && item.month.status === 'open' && publishedShiftCount(item) > 0" type="button" :class="[btnOutline('danger'), 'whitespace-nowrap']" :disabled="saving" :data-test="`time-unpublish-shifts-mobile-${item.employment.id}`" @click="unpublishShifts(item)">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.uturn" /></svg>
              {{ t('payroll.time.unpublish_shifts.action') }}
            </button>
            <button v-if="canApprove && item.month.status === 'open'" :class="btnOutline('success')" @click="openApproval(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>{{ t('payroll.time.approve') }}</button>
            <button v-if="canReopen && item.month.status === 'approved'" :class="btnOutline('warning')" @click="openReopen(item)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.uturn" /></svg>{{ t('payroll.time.reopen') }}</button>
          </div>
        </article>
      </div>
      <PaginationBar
        embedded
        :page="currentPage"
        :per-page="pageSize"
        :total="total"
        @update:page="goToPage"
      />
    </section>

    <Modal
      v-if="approvalItem"
      :title="t('payroll.time.jmhz.title')"
      width-class="max-w-2xl"
      @close="closeApproval"
    >
      <form data-test="jmhz-work-summary-form" class="space-y-4" @submit.prevent="approve">
        <p class="text-sm text-neutral-600">
          {{ approvalItem.employment.full_name }} · {{ approvalItem.employment.code }}
        </p>
        <p class="rounded-lg border border-payroll-200 bg-payroll-50 p-3 text-sm text-payroll-800">
          {{ t('payroll.time.jmhz.hint') }}
        </p>
        <p v-if="approvalItem.import_summary_comparison?.differs" class="text-xs text-neutral-500" data-test="approval-import-comparison">
          {{ importComparisonText(approvalItem) }}
        </p>
        <p v-if="approvalItem.juvenile_work_time?.length" class="text-xs text-warning-800" data-test="approval-juvenile-work-time">
          {{ t('payroll.time.juvenile.approval_hint', { count: approvalItem.juvenile_work_time.length }) }}
        </p>
        <ul
          v-if="approvalItem.jmhz_work_summary.preview?.issues.length"
          class="space-y-1 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700"
        >
          <li v-for="issue in groupWorkSummaryIssues(approvalItem.jmhz_work_summary.preview.issues)" :key="issue.code">
            <div data-test="work-summary-guidance">
              <p class="font-medium">{{ t(workSummaryRemediation(issue.code, approvalItem.employment.id, period).problemKey) }}</p>
              <p class="mt-1">{{ t(workSummaryRemediation(issue.code, approvalItem.employment.id, period).stepKey) }}</p>
              <RouterLink v-if="workSummaryRemediation(issue.code, approvalItem.employment.id, period).path" :to="workSummaryRemediation(issue.code, approvalItem.employment.id, period).path!" :class="[btnOutline('warning'), 'mt-2 whitespace-nowrap']" @click="closeApproval">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>
                {{ t(workSummaryRemediation(issue.code, approvalItem.employment.id, period).actionKey) }}
              </RouterLink>
              <button v-else type="button" :class="[btnOutline('warning'), 'mt-2 whitespace-nowrap']" @click="showWorkSource(approvalItem, workSummaryRemediation(issue.code, approvalItem.employment.id, period).localTarget)">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>
                {{ t(workSummaryRemediation(issue.code, approvalItem.employment.id, period).actionKey) }}
              </button>
            </div>
            <details class="mt-2 text-xs"><summary>{{ t('payroll.remediation.technical') }}</summary><p>{{ issue.code }}</p><p v-for="message in issue.messages" :key="message">{{ message }}</p></details>
          </li>
        </ul>
        <p
          v-if="approvalItem.jmhz_work_summary.preview?.requires_unworked_hours_followup"
          class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-700"
        >
          {{ t('payroll.time.jmhz.unworked_evidence_hint') }}
        </p>
        <div v-if="approvalAgreedFund.trim() !== ''" class="rounded-lg border border-payroll-500/30 bg-payroll-50 p-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm text-neutral-700">{{ t('payroll.time.jmhz.as_agreed_hint') }}</p>
            <button
              type="button"
              :class="btnOutline('primary')"
              data-test="jmhz-as-agreed"
              @click="fillWorkedAsAgreed"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('payroll.time.jmhz.as_agreed') }}
            </button>
          </div>
        </div>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.standard_fund') }}</span>
            <input v-model="approvalStandardFund" data-test="jmhz-standard-fund" inputmode="decimal" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            <!-- Nápovědy k oběma fondům v překladech existovaly, jen je tenhle
                 dialog nevykresloval — účetní tak u dvou povinných čísel neměla
                 kde zjistit, co se do nich píše. -->
            <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.time.jmhz.standard_fund_hint') }}</span>
          </label>
          <div>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.agreed_fund') }}</span>
              <input v-model="approvalAgreedFund" data-test="jmhz-agreed-fund" inputmode="decimal" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            </label>
            <div v-if="agreementFund" class="mt-1 space-y-1 text-xs">
              <p data-test="jmhz-fund-source">{{ t('payroll.time.jmhz.fund_source_' + agreementSource) }}</p>
              <button v-if="agreementFund.weekly_estimate_hours" type="button" class="text-left font-medium text-payroll-700 underline"
                data-test="jmhz-fund-estimate" @click="approvalAgreedFund = agreementFund.weekly_estimate_hours">
                {{ t('payroll.time.jmhz.use_weekly_estimate', { hours: agreementFund.weekly_estimate_hours, days: agreementFund.weekdays, weekly: agreementFund.weekly_hours }) }}
              </button>
            </div>
            <span class="mt-1 block text-xs text-neutral-500" data-test="jmhz-agreed-fund-hint">{{ t(approvalIsAgreement ? 'payroll.time.jmhz.agreed_fund_hint_agreement' : 'payroll.time.jmhz.agreed_fund_hint') }}</span>
          </div>
          <div v-if="approvalWeeklyWorkNotStated" class="block" data-test="jmhz-weekly-work-not-stated">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.weekly_work') }}</span>
            <p class="flex h-9 items-center text-sm text-neutral-700">{{ t('payroll.time.jmhz.weekly_work_not_stated') }}</p>
            <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.time.jmhz.weekly_work_not_stated_hint') }}</span>
          </div>
          <label v-else class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.weekly_work') }}</span>
            <input v-model="approvalWeeklyWork" data-test="jmhz-weekly-work" inputmode="decimal" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.worked') }}</span>
            <input v-model="approvalWorked" data-test="jmhz-worked" inputmode="decimal" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            <span v-if="approvalRoundedHours" data-test="jmhz-worked-rounded" class="mt-1 block text-xs text-neutral-500">{{ t('payroll.time.jmhz.worked_rounded_hint') }}</span>
          </label>
        </div>
        <p class="text-sm text-neutral-600" data-test="jmhz-evidence-days">
          <template v-if="approvalIsAgreement">{{ t('payroll.time.jmhz.evidence_days_agreement') }}</template>
          <template v-else>{{ t('payroll.time.jmhz.evidence_days', { count: approvalItem.jmhz_work_summary.preview?.suggestions.evidence_days ?? 0 }) }}</template>
        </p>
        <p
          v-if="approvalHolidayHours !== null"
          data-test="jmhz-holiday-hours"
          class="rounded-lg border border-payroll-500/30 bg-payroll-50 p-3 text-sm text-neutral-700"
        >
          {{ t('payroll.time.jmhz.holiday_hours_hint', { hours: approvalHolidayHours }) }}
        </p>
        <fieldset class="space-y-2 rounded-lg border border-neutral-200 p-3">
          <legend class="px-1 text-sm font-medium text-neutral-700">
            {{ t('payroll.time.jmhz.unworked_occurred') }}
          </legend>
          <div class="flex flex-wrap gap-5">
            <label class="inline-flex items-center gap-2 text-sm">
              <input data-test="jmhz-unworked-yes" type="radio" name="jmhz-unworked" :checked="approvalUnworkedOccurred === true" @change="setUnworkedOccurred(true)">
              {{ t('common.yes') }}
            </label>
            <label class="inline-flex items-center gap-2 text-sm">
              <input data-test="jmhz-unworked-no" type="radio" name="jmhz-unworked" :checked="approvalUnworkedOccurred === false" @change="setUnworkedOccurred(false)">
              {{ t('common.no') }}
            </label>
          </div>
        </fieldset>
        <div v-if="approvalUnworkedOccurred === true" class="grid grid-cols-1 gap-4 rounded-lg border border-neutral-200 p-3 sm:grid-cols-2">
          <label class="block sm:col-span-2">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.unworked_total') }}</span>
            <input v-model="approvalUnworkedTotal" data-test="jmhz-unworked-total" inputmode="decimal" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.unworked_paid') }}</span>
            <input v-model="approvalUnworkedPaid" data-test="jmhz-unworked-paid" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.dpn_without_compensation') }}</span>
            <input v-model="approvalDpnWithoutCompensation" data-test="jmhz-dpn-without-compensation" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.dpn_with_compensation') }}</span>
            <input v-model="approvalDpnWithCompensation" data-test="jmhz-dpn-with-compensation" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.vacation') }}</span>
            <input v-model="approvalVacation" data-test="jmhz-vacation" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.care') }}</span>
            <input v-model="approvalCare" data-test="jmhz-care" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label v-for="block in visibleRareAbsenceBlocks" :key="block.key" class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t(`payroll.time.jmhz.${block.key}`) }}</span>
            <input v-model="approvalRareAbsences[block.key]" :data-test="`jmhz-${block.key}`" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
        </div>
        <fieldset class="space-y-2 rounded-lg border border-neutral-200 p-3">
          <legend class="px-1 text-sm font-medium text-neutral-700">
            {{ t('payroll.time.jmhz.obstacles_occurred') }}
          </legend>
          <div class="flex flex-wrap gap-5">
            <label class="inline-flex items-center gap-2 text-sm">
              <input data-test="jmhz-obstacles-yes" type="radio" name="jmhz-obstacles" :disabled="approvalUnworkedOccurred !== true" :checked="approvalObstaclesOccurred === true" @change="setObstaclesOccurred(true)">
              {{ t('common.yes') }}
            </label>
            <label class="inline-flex items-center gap-2 text-sm">
              <input data-test="jmhz-obstacles-no" type="radio" name="jmhz-obstacles" :checked="approvalObstaclesOccurred === false" @change="setObstaclesOccurred(false)">
              {{ t('common.no') }}
            </label>
          </div>
        </fieldset>
        <div v-if="approvalObstaclesOccurred === true" class="grid grid-cols-1 gap-4 rounded-lg border border-neutral-200 p-3 sm:grid-cols-2">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.employee_obstacle') }}</span>
            <input v-model="approvalEmployeeObstacle" data-test="jmhz-employee-obstacle" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.employer_obstacle') }}</span>
            <input v-model="approvalEmployerObstacle" data-test="jmhz-employer-obstacle" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
        </div>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.note') }}</span>
          <textarea v-model="approvalNote" data-test="jmhz-note" maxlength="500" rows="3" class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
        </label>
        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeApproval">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
          <div class="flex flex-col items-end gap-1.5">
            <button
              type="submit"
              :class="btnFilled('success')"
              :disabled="saving || approvalBlockedReason !== null"
              :title="disabledTitle(approvalBlockedReason !== null, approvalBlockedReason)"
              data-test="jmhz-confirm"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>
              {{ t('payroll.time.jmhz.confirm') }}
            </button>
            <p v-if="approvalBlockedReason" :class="BTN_DISABLED_NOTE" data-test="jmhz-confirm-blocked">
              {{ approvalBlockedReason }}
            </p>
          </div>
        </div>
      </form>
    </Modal>

    <!--
      Hromadné schválení se souhrnem JMHZ. Jediné pole je zákonný fond, který
      server nenavrhuje; zbytek se bere z návrhu pro každý řádek zvlášť. Řádky
      s absencí se do dávky neberou a jsou vypsané jménem — tam je odpověď
      na IN07/IN08 lidské rozhodnutí, ne údaj z evidence.
    -->
    <Modal
      v-if="bulkApprovalOpen"
      :title="t('payroll.time.bulk.title')"
      width-class="max-w-xl"
      @close="closeBulkApproval"
    >
      <form data-test="bulk-approve-form" class="space-y-4" @submit.prevent="approveSelected">
        <p class="max-w-prose text-sm text-neutral-600">
          {{ t('payroll.time.bulk.hint', { count: bulkCandidates.length }) }}
        </p>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.standard_fund') }}</span>
          <input
            v-model="bulkStandardFund"
            data-test="bulk-standard-fund"
            inputmode="decimal"
            required
            class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm"
          >
          <span class="mt-1 block text-xs text-neutral-500">{{ t('payroll.time.bulk.standard_fund_hint') }}</span>
          <span
            v-if="bulkDistinctFunds.length > 1"
            class="mt-1 block text-xs text-warning-700"
            data-test="bulk-standard-fund-per-employment"
          >{{ t('payroll.time.bulk.standard_fund_per_employment', { values: bulkDistinctFunds.join(', ') }) }}</span>
        </label>
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.jmhz.note') }}</span>
          <textarea
            v-model="bulkNote"
            data-test="bulk-note"
            maxlength="500"
            rows="2"
            class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm"
          />
        </label>

        <section
          v-if="bulkExclusions.length"
          data-test="bulk-approve-excluded"
          class="rounded-lg border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-700"
        >
          <p class="font-medium">{{ t('payroll.time.bulk.excluded.title', { count: bulkExclusions.length }) }}</p>
          <ul class="mt-2 space-y-2">
            <li v-for="row in bulkExclusions" :key="row.employmentId" class="flex flex-wrap items-center justify-between gap-2">
              <span><span class="font-medium">{{ row.name }}</span> - {{ row.reason }}</span>
              <span class="flex flex-wrap gap-2">
                <RouterLink v-if="row.fix" :to="row.fix.to" data-test="bulk-approve-excluded-fix" :class="[btnOutlineSm('warning'), 'whitespace-nowrap']" @click="closeBulkApproval">
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.edit" /></svg>
                  {{ row.fix.label }}
                </RouterLink>
                <button type="button" :class="[btnOutlineSm('success'), 'whitespace-nowrap']" :disabled="saving" @click="approveExcludedSingly(row.employmentId)">
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>
                  {{ t('payroll.time.bulk.excluded.approve_single') }}
                </button>
              </span>
            </li>
          </ul>
        </section>

        <section
          v-if="approveFailures.length"
          data-test="bulk-approve-failures"
          class="rounded-lg border border-danger-500/40 bg-danger-50 p-3 text-sm text-danger-700"
        >
          <p class="font-medium">{{ t('payroll.time.bulk.failed', { count: approveFailures.length }) }}</p>
          <ul class="mt-2 space-y-2">
            <li v-for="failure in approveFailures" :key="failure.employmentId" data-test="bulk-approve-failure-row">
              <p class="font-medium">{{ failure.name }}</p>
              <p class="mt-0.5 max-w-prose leading-snug">{{ failure.message }}</p>
              <RouterLink
                v-if="approveFailureTarget(failure)"
                :to="approveFailureTarget(failure)!"
                class="mt-1 inline-flex text-sm font-medium underline"
                @click="closeBulkApproval"
              >{{ t(`payroll.time.approve_errors.link.${failure.code}`) }}</RouterLink>
            </li>
          </ul>
        </section>

        <section
          v-if="bulkAgreementsWithoutHours.length"
          data-test="bulk-approve-agreements-without-hours"
          class="rounded-lg border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-800"
        >
          <p class="font-medium">{{ t('payroll.time.bulk.agreements_without_hours.title', { count: bulkAgreementsWithoutHours.length }) }}</p>
          <p class="mt-1">{{ bulkAgreementsWithoutHours.map(item => item.employment.full_name).join(', ') }}</p>
          <p class="mt-2 max-w-prose text-xs">{{ t('payroll.time.bulk.agreements_without_hours.hint') }}</p>
        </section>

        <section
          v-if="bulkUnderFund.length"
          data-test="bulk-approve-under-fund"
          class="rounded-lg border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-800"
        >
          <p class="font-medium">{{ t('payroll.time.bulk.under_fund.title', { count: bulkUnderFund.length }) }}</p>
          <ul class="mt-1 space-y-0.5">
            <li v-for="item in bulkUnderFund" :key="item.employment.id">
              <span class="font-medium">{{ item.employment.full_name }}</span>
              - {{ t('payroll.time.bulk.under_fund.row', {
                worked: workedTimeLabel(item),
                fund: formatPayrollMinutes(item.summary.fund_minutes),
              }) }}
            </li>
          </ul>
          <p class="mt-2 max-w-prose text-xs">{{ t('payroll.time.bulk.under_fund.hint') }}</p>
          <div class="mt-2 flex flex-wrap gap-2">
            <button
              v-if="canWrite"
              type="button"
              :class="[btnOutlineSm('primary'), 'whitespace-nowrap']"
              :disabled="saving || gridSaving"
              data-test="bulk-fill-under-fund"
              @click="fillUnderFundAndReturn"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>
              {{ t('payroll.time.bulk.under_fund.fill') }}
            </button>
            <RouterLink :to="absenceRoute()" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>
              {{ t('payroll.time.guide.absence_action') }}
            </RouterLink>
          </div>
        </section>

        <div class="flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeBulkApproval">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
          <button
            type="submit"
            data-test="bulk-approve-confirm"
            :class="btnFilled('success')"
            :disabled="saving || Boolean(bulkBlockedReason)"
            :title="disabledTitle(Boolean(bulkBlockedReason), bulkBlockedReason)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.badgeCheck" /></svg>
            {{ t('payroll.time.bulk.confirm', { count: bulkCandidates.length }) }}
          </button>
        </div>
        <p v-if="bulkBlockedReason" :class="BTN_DISABLED_NOTE" data-test="bulk-approve-blocked">
          {{ bulkBlockedReason }}
        </p>
      </form>
    </Modal>

    <Modal
      v-if="consentItem"
      :title="t('payroll.time.overtime.consent_title')"
      width-class="max-w-lg"
      @close="closeConsent"
    >
      <div data-test="overtime-consent-modal">
        <p class="mb-2 text-sm text-neutral-600">
          {{ consentItem.employment.full_name }} · {{ consentItem.employment.code }}
        </p>
        <p class="mb-4 max-w-prose text-sm text-neutral-600">
          {{ t('payroll.time.overtime.consent_hint') }}
        </p>
        <form data-test="overtime-consent-form" class="space-y-4" @submit.prevent="saveConsent">
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_valid_from') }}</span>
              <DateInput v-model="consentValidFrom" data-test="overtime-consent-valid-from" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
              <span
                v-if="prefilledDateNotice(consentValidFrom)"
                data-test="overtime-consent-prefilled-date"
                :class="prefilledDateClass(consentValidFrom)"
              >
                {{ prefilledDateNotice(consentValidFrom) }}
              </span>
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_valid_to') }}</span>
              <DateInput v-model="consentValidTo" data-test="overtime-consent-valid-to" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
            </label>
          </div>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_reference') }}</span>
            <input v-model="consentReference" data-test="overtime-consent-reference" maxlength="191" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_note') }}</span>
            <textarea v-model="consentNote" data-test="overtime-consent-note" maxlength="500" rows="3" class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <p v-if="consentError" data-test="overtime-consent-error" class="text-sm text-danger-500">{{ consentError }}</p>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeConsent">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
            <button
              type="submit"
              data-test="overtime-consent-save"
              :class="btnFilled('primary')"
              :disabled="saving || Boolean(consentBlockedReason)"
              :title="disabledTitle(Boolean(consentBlockedReason), consentBlockedReason)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
          </div>
          <p v-if="consentBlockedReason" :class="BTN_DISABLED_NOTE" data-test="overtime-consent-save-blocked">
            {{ consentBlockedReason }}
          </p>
        </form>
      </div>
    </Modal>

    <Modal
      v-if="protectionItem"
      :title="t('payroll.time.overtime.protection_title')"
      width-class="max-w-lg"
      @close="closeProtection"
    >
      <div data-test="overtime-protection-modal">
        <p class="mb-2 text-sm text-neutral-600">
          {{ protectionItem.employment.full_name }} · {{ protectionItem.employment.code }}
        </p>
        <p class="mb-4 max-w-prose text-sm text-neutral-600">
          {{ t('payroll.time.overtime.protection_hint') }}
        </p>
        <form data-test="overtime-protection-form" class="space-y-4" @submit.prevent="saveProtection">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.protection_kind') }}</span>
            <select v-model="protectionKind" data-test="overtime-protection-kind" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
              <option value="pregnancy">{{ t('payroll.time.overtime.protection_pregnancy') }}</option>
              <option value="child_under_one">{{ t('payroll.time.overtime.protection_child_under_one') }}</option>
            </select>
          </label>
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_valid_from') }}</span>
              <DateInput v-model="protectionValidFrom" data-test="overtime-protection-valid-from" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
              <span
                v-if="prefilledDateNotice(protectionValidFrom)"
                data-test="overtime-protection-prefilled-date"
                :class="prefilledDateClass(protectionValidFrom)"
              >
                {{ prefilledDateNotice(protectionValidFrom) }}
              </span>
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_valid_to') }}</span>
              <DateInput v-model="protectionValidTo" data-test="overtime-protection-valid-to" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
            </label>
          </div>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_reference') }}</span>
            <input v-model="protectionReference" data-test="overtime-protection-reference" maxlength="191" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_note') }}</span>
            <textarea v-model="protectionNote" data-test="overtime-protection-note" maxlength="500" rows="3" class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <p v-if="protectionError" data-test="overtime-protection-error" class="text-sm text-danger-500">{{ protectionError }}</p>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeProtection">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
            <button
              type="submit"
              data-test="overtime-protection-save"
              :class="btnFilled('primary')"
              :disabled="saving || Boolean(protectionBlockedReason)"
              :title="disabledTitle(Boolean(protectionBlockedReason), protectionBlockedReason)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
          </div>
          <p v-if="protectionBlockedReason" :class="BTN_DISABLED_NOTE" data-test="overtime-protection-save-blocked">
            {{ protectionBlockedReason }}
          </p>
        </form>
      </div>
    </Modal>

    <Modal
      v-if="compensationItem"
      :title="t('payroll.time.overtime.compensation_title')"
      width-class="max-w-lg"
      @close="closeCompensation"
    >
      <div data-test="overtime-compensation-modal">
        <p class="mb-2 text-sm text-neutral-600">
          {{ compensationItem.employment.full_name }} · {{ compensationItem.employment.code }}
        </p>
        <p class="mb-4 max-w-prose text-sm text-neutral-600">
          {{ t('payroll.time.overtime.compensation_hint') }}
        </p>
        <form data-test="overtime-compensation-form" class="space-y-4" @submit.prevent="saveCompensation">
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.compensation_overtime_date') }}</span>
              <DateInput v-model="compensationDate" data-test="overtime-compensation-date" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
              <span
                v-if="prefilledDateNotice(compensationDate)"
                data-test="overtime-compensation-prefilled-date"
                :class="prefilledDateClass(compensationDate)"
              >
                {{ prefilledDateNotice(compensationDate) }}
              </span>
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.compensation_minutes') }}</span>
              <input v-model="compensationMinutes" data-test="overtime-compensation-minutes" type="number" min="1" max="1440" step="1" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            </label>
          </div>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.compensation_granted_on') }}</span>
            <DateInput v-model="compensationGrantedOn" data-test="overtime-compensation-granted-on" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_reference') }}</span>
            <input v-model="compensationReference" data-test="overtime-compensation-reference" maxlength="191" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_note') }}</span>
            <textarea v-model="compensationNote" data-test="overtime-compensation-note" maxlength="500" rows="3" class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <p v-if="compensationError" data-test="overtime-compensation-error" class="text-sm text-danger-500">{{ compensationError }}</p>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeCompensation">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
            <button
              type="submit"
              data-test="overtime-compensation-save"
              :class="btnFilled('primary')"
              :disabled="saving || Boolean(compensationBlockedReason)"
              :title="disabledTitle(Boolean(compensationBlockedReason), compensationBlockedReason)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
          </div>
          <p v-if="compensationBlockedReason" :class="BTN_DISABLED_NOTE" data-test="overtime-compensation-save-blocked">
            {{ compensationBlockedReason }}
          </p>
        </form>
      </div>
    </Modal>

    <Modal
      v-if="averagingOpen"
      :title="t('payroll.time.overtime.averaging_title')"
      width-class="max-w-2xl"
      @close="closeAveraging"
    >
      <div data-test="overtime-averaging-modal">
        <p class="mb-4 max-w-prose text-sm text-neutral-600">
          {{ t('payroll.time.overtime.averaging_hint') }}
        </p>
        <ul v-if="averagingPeriods.length" class="mb-4 space-y-1 text-sm text-neutral-600" data-test="overtime-averaging-list">
          <li v-for="row in averagingPeriods" :key="row.id">
            {{ t('payroll.time.overtime.averaging_row', {
              from: formatDate(row.valid_from),
              to: formatDate(row.valid_to),
              weeks: row.weeks,
              basis: row.basis === 'collective_agreement'
                ? (row.collective_agreement_reference ?? '')
                : t('payroll.time.overtime.averaging_statutory'),
            }) }}
          </li>
        </ul>
        <form data-test="overtime-averaging-form" class="space-y-4" @submit.prevent="saveAveraging">
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_valid_from') }}</span>
              <DateInput v-model="averagingValidFrom" data-test="overtime-averaging-valid-from" required class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
              <span
                v-if="prefilledDateNotice(averagingValidFrom)"
                data-test="overtime-averaging-prefilled-date"
                :class="prefilledDateClass(averagingValidFrom)"
              >
                {{ prefilledDateNotice(averagingValidFrom) }}
              </span>
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_valid_to') }}</span>
              <DateInput v-model="averagingValidTo" data-test="overtime-averaging-valid-to" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" />
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.averaging_weeks') }}</span>
              <input v-model="averagingWeeks" data-test="overtime-averaging-weeks" type="number" min="1" max="52" step="1" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.averaging_basis') }}</span>
              <select v-model="averagingBasis" data-test="overtime-averaging-basis" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
                <option value="statutory">{{ t('payroll.time.overtime.averaging_statutory') }}</option>
                <option value="collective_agreement">{{ t('payroll.time.overtime.averaging_collective_option') }}</option>
              </select>
            </label>
          </div>
          <label v-if="averagingBasis === 'collective_agreement'" class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.averaging_reference') }}</span>
            <input v-model="averagingReference" data-test="overtime-averaging-reference" maxlength="255" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm">
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">{{ t('payroll.time.overtime.consent_note') }}</span>
            <textarea v-model="averagingNote" data-test="overtime-averaging-note" maxlength="500" rows="3" class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm" />
          </label>
          <p v-if="averagingError" data-test="overtime-averaging-error" class="text-sm text-danger-500">{{ averagingError }}</p>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeAveraging">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
            <button
              type="submit"
              data-test="overtime-averaging-save"
              :class="btnFilled('primary')"
              :disabled="saving || Boolean(averagingBlockedReason)"
              :title="disabledTitle(Boolean(averagingBlockedReason), averagingBlockedReason)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
              {{ t('common.save') }}
            </button>
          </div>
          <p v-if="averagingBlockedReason" :class="BTN_DISABLED_NOTE" data-test="overtime-averaging-save-blocked">
            {{ averagingBlockedReason }}
          </p>
        </form>
      </div>
    </Modal>

    <Modal
      v-if="reopenItem"
      :title="t('payroll.time.reopen')"
      width-class="max-w-lg"
      @close="closeReopen"
    >
      <div data-test="reopen-modal">
        <p data-test="reopen-employee" class="mb-4 text-sm text-neutral-600">
          {{ reopenItem.employment.full_name }} · {{ reopenItem.employment.code }}
        </p>
        <form data-test="reopen-form" class="space-y-4" @submit.prevent="reopen">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-neutral-700">
              {{ t('payroll.time.reopen_reason') }}
            </span>
            <textarea
              v-model="reopenReason"
              data-test="reopen-reason"
              required
              maxlength="1000"
              rows="4"
              class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm text-neutral-900 outline-none focus:border-payroll-500 focus:ring-2 focus:ring-payroll-500/20"
            />
          </label>
          <p
            v-if="reopenError"
            data-test="reopen-error"
            role="alert"
            class="rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700"
          >
            {{ reopenError }}
          </p>
          <div class="flex flex-wrap justify-end gap-2">
            <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="closeReopen">
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
            <button
              type="submit"
              :class="btnFilled('warning')"
              :disabled="saving || !reopenReason.trim()"
              :title="disabledTitle(!reopenReason.trim(), t('payroll.time.reopen_reason_required'))"
              data-test="reopen-confirm"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.uturn" /></svg>
              {{ t('payroll.time.reopen') }}
            </button>
          </div>
          <p v-if="!reopenReason.trim()" :class="[BTN_DISABLED_NOTE, 'text-right']" data-test="reopen-blocked">
            {{ t('payroll.time.reopen_reason_required') }}
          </p>
        </form>
      </div>
    </Modal>
  </div>
</template>
