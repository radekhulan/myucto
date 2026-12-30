<script setup lang="ts">
/**
 * MZ-23 — podání zdravotním pojišťovnám.
 *
 * Obrazovka stojí na jednom rozhodnutí: **co modul neumí, se říká nahoře, ne
 * až v chybové hlášce.** Portálové API bez doložené obálky nevolá; u
 * pojišťoven s doloženým formátem přílohy ale umí předat PPZ do obecné ISDS
 * fronty, kde odeslání vždy potvrzuje uživatel. HOZ umí za období a
 * pojišťovnu sestavit i stáhnout XML ověřené proti připnutému XSD, ale do
 * ISDS fronty ho nezařazuje — odeslání zůstává ruční (viz
 * `HealthInsuranceSubmissionService`, bod 5 docblocku třídy).
 *
 * Filtry i stránkování jsou serverové. Půl na půl (filtr u sebe, stránka na
 * serveru) by znamenalo, že počet nahoře popisuje jiný seznam než tabulka.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { usePayrollServerMessage } from './payrollServerMessage'
import { healthOverviewRemediation } from './payrollRemediation'
import { apiErrorCode } from '@/api/errors'
import { dataBoxApi, type GatewayStart } from '@/api/dataBox'
import {
  payrollHealthNotificationApi,
  type HealthCapability,
  type HealthDutyItem,
  type HealthDutyKind,
  type HealthDutySummary,
  type HealthInsurerChannel,
  type HealthIsdsAttachmentFormat,
  type HealthPreparedOverview,
  type HealthPreparedBulkNotification,
  type HealthIsdsEnqueueResult,
  type HealthIsdsTarget,
  type HealthUnresolvedEmployment,
} from '@/api/payrollHealthNotifications'
import {
  payrollApi,
  type PayrollRun,
  type PayrollSubmissionDetail,
} from '@/api/payroll'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { navigateFullPage } from '@/workspace/fullPageNavigation'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import IsdsSendMethods from '@/components/submission/IsdsSendMethods.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { formatDate, formatPeriod } from '@/composables/useFormat'
import { employmentDistinctionLabel } from './employmentLifecycleUi'
import { payrollWorkingPeriod } from './payrollComponentsUi'
import { appIsoDate } from '@/utils/date'
import { usePayrollLabels } from '@/composables/usePayrollLabels'
import ProductionSendConfirmDialog from '@/components/payroll/ProductionSendConfirmDialog.vue'
import { useProductionSendConfirm } from '@/composables/useProductionSendConfirm'
import { useSubmissionEnvironment } from '@/composables/useSubmissionEnvironment'
import EnvironmentSwitch from '@/components/ui/EnvironmentSwitch.vue'

const DUTY_KINDS: HealthDutyKind[] = [
  'employment_start',
  'employment_end',
  'single_day_employment',
  'employee_data_change',
  'insurer_change',
  'maternity_leave_start',
  'parental_leave_start',
  'maternity_or_parental_leave_end',
  'state_category_other',
]

const COLUMNS: ColumnDef[] = [
  { key: 'employee', labelKey: 'payroll.health_notifications.table.employee', required: true },
  { key: 'duty', labelKey: 'payroll.health_notifications.table.duty', required: true },
  { key: 'insurer', labelKey: 'payroll.health_notifications.table.insurer' },
  { key: 'occurred_on', labelKey: 'payroll.health_notifications.table.occurred_on' },
  { key: 'deadline', labelKey: 'payroll.health_notifications.table.deadline', required: true },
  { key: 'change_code', labelKey: 'payroll.health_notifications.table.change_code' },
  { key: 'source', labelKey: 'payroll.health_notifications.table.source', defaultHidden: true },
  { key: 'state', labelKey: 'payroll.health_notifications.table.state', required: true },
]

const PAGE_SIZE = 50

const { t } = useI18n()
defineProps<{ embedded?: boolean }>()
const { errorMessage: serverErrorMessage, reasonText } = usePayrollServerMessage()
const { submissionStatusLabel } = usePayrollLabels()
const auth = useAuthStore()
const supplier = useSupplierStore()
const supplierId = computed(() => supplier.currentSupplierId)
const tbl = useTablePrefs('payroll-health-notifications', COLUMNS)
const {
  request: sendConfirmRequest,
  confirmProductionSend,
  settle: settleSendConfirm,
} = useProductionSendConfirm()

const canWrite = computed(() => auth.canWrite('payroll.submissions'))

/*
 * Období lze předat v URL (`?period=RRRR-MM`): karta osoby tak u změny
 * pojišťovny odkáže rovnou na měsíc, ve kterém se přestup hlásí.
 */
const route = useRoute() as ReturnType<typeof useRoute> | undefined
const routedPeriod = route?.query?.period
// Záložka ZP předává období sdílené s přehledem o platbě a hlášeními.
const period = defineModel<string>('period', { default: '' })
/*
 * Prostředí podání pojišťovně sdílené se zbytkem stránky podání. Oznámení
 * a přehled se dřív sestavovaly natvrdo do ostrého provozu, i když účetní
 * na vývojové instalaci pracovala v Testu, a ve frontě pak čekaly s aktivním
 * „Odeslat". Výběr hlídá `SubmissionEnvironmentPolicy` (mimo vývoj produkce).
 */
const environment = defineModel<'production' | 'test'>('environment', { default: 'production' })
useSubmissionEnvironment(environment)
if (period.value === '') {
  period.value = typeof routedPeriod === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(routedPeriod)
    ? routedPeriod
    : payrollWorkingPeriod()
}
const routedInsurer = route?.query?.insurer
const routedEmployment = route?.query?.employment
const routedEmployee = route?.query?.employee
const routedKind = route?.query?.kind
const filterInsurer = ref<string | null>(typeof routedInsurer === 'string' && /^\d{3}$/.test(routedInsurer) ? routedInsurer : null)
const filterKind = ref<HealthDutyKind | null>(typeof routedKind === 'string' && DUTY_KINDS.includes(routedKind as HealthDutyKind) ? routedKind as HealthDutyKind : null)
const filterEmployment = ref<number | undefined>(typeof routedEmployment === 'string' && /^[1-9]\d{0,14}$/.test(routedEmployment) ? Number(routedEmployment) : undefined)
const filterEmployee = ref<number | undefined>(typeof routedEmployee === 'string' && /^[1-9]\d{0,14}$/.test(routedEmployee) ? Number(routedEmployee) : undefined)
let preselectEmployment = route?.query?.hoz === '1' && (filterEmployment.value !== undefined || filterEmployee.value !== undefined)
const filterReported = ref<'all' | 'employer' | 'insured'>('all')
const filterUndocumented = ref(false)

const loading = ref(true)
/*
 * `loadFailed` je samostatný stav vedle `items`. V `catch` se kolekce
 * NEVYNULUJE — prázdná tabulka po výpadku by tvrdila „nic se nehlásí", a to
 * je u osmidenní lhůty nejdražší možná lež.
 */
const loadFailed = ref(false)
const error = ref('')
const items = ref<HealthDutyItem[]>([])
const total = ref(0)
const offset = ref(0)
const summary = ref<HealthDutySummary | null>(null)
const unresolved = ref<HealthUnresolvedEmployment[]>([])

const capability = ref<HealthCapability | null>(null)
const capabilityFailed = ref(false)

const runs = ref<PayrollRun[]>([])
const prepareRevisionId = ref<number | null>(null)
const prepareInsurer = ref<string | null>(null)
const preparing = ref(false)
const prepared = ref<HealthPreparedOverview | null>(null)
const prepareError = ref('')
const payerFix = ref<ReturnType<typeof healthOverviewRemediation>>(null)
const bulkPayerFix = ref<ReturnType<typeof healthOverviewRemediation>>(null)
const dutiesSection = ref<HTMLElement | null>(null)
const downloading = ref(false)
const downloadError = ref('')
const isdsBusy = ref(false)
const isdsError = ref('')
const isdsResult = ref<HealthIsdsEnqueueResult | null>(null)
const isdsGateway = ref<GatewayStart | null>(null)
const isdsMobileKeySent = ref(false)
const syncingObligations = ref(false)
const obligationSyncError = ref('')
const synchronizedObligationCount = ref<number | null>(null)

const prepareBulkInsurer = ref<string | null>(filterInsurer.value)
const selectedDuties = ref<Map<string, HealthDutyItem>>(new Map())
const bulkAddressReview = ref<{ correction: boolean } | null>(null)

function isSelectable(item: HealthDutyItem) {
  return item.reported_by_employer && item.change_code.documented && Boolean(item.change_code.code)
    && !item.handled_by_predecessor && item.notification_status !== 'sent' && item.notification_status !== 'accepted'
    && (prepareBulkInsurer.value === null || item.insurer_code === prepareBulkInsurer.value)
}

/** Přestup mezi pojišťovnami je věc osoby, ne jednoho z jejích vztahů. */
function dutyEmployment(item: HealthDutyItem): string {
  return item.kind === 'insurer_change'
    ? ''
    : employmentDistinctionLabel(t, item.relation_type, item.employment_code)
}

function dutySubject(item: HealthDutyItem): string {
  return [item.full_name, dutyEmployment(item)].filter(part => part !== '').join(', ')
}

function toggleDuty(item: HealthDutyItem) {
  if (!isSelectable(item)) return
  if (selectedDuties.value.has(item.id)) {
    selectedDuties.value.delete(item.id)
  } else {
    prepareBulkInsurer.value ??= item.insurer_code
    selectedDuties.value.set(item.id, item)
  }
}

const selectionInsurer = computed(() => {
  if (prepareBulkInsurer.value || filterInsurer.value) return prepareBulkInsurer.value ?? filterInsurer.value
  const visible = new Set(items.value.filter(isSelectable).map(item => item.insurer_code))
  return visible.size === 1 ? [...visible][0] : null
})

function selectVisibleDuties(direction: 'all' | 'registration' | 'deregistration') {
  const insurer = selectionInsurer.value
  if (!insurer) return
  const matching = items.value.filter(item => {
    if (!isSelectable(item) || item.insurer_code !== insurer) return false
    const code = item.change_code.code ?? ''
    if (direction === 'registration') return ['P', 'A', 'E', 'C'].includes(code)
    if (direction === 'deregistration') return ['O', 'Q'].includes(code)
    return true
  })
  prepareBulkInsurer.value = insurer
  selectedDuties.value = new Map(matching.map(item => [item.id, item]))
}

function dutyState(item: HealthDutyItem): string {
  if (item.handled_by_predecessor) return t('payroll.health_notifications.state.predecessor')
  if (item.notification_status) return t('payroll.health_notifications.prepare_bulk.duty_' + item.notification_status)
  if (!item.reported_by_employer) return t('payroll.health_notifications.state.insured_reports')
  return t(item.obligation_id !== null
    ? 'payroll.health_notifications.state.obligation_registered'
    : 'payroll.health_notifications.state.needs_sync')
}
const preparingBulk = ref(false)
const preparedBulk = ref<HealthPreparedBulkNotification | null>(null)
const prepareBulkError = ref('')
const bulkCorrectionAvailable = ref(false)
const downloadingBulk = ref(false)
const downloadBulkError = ref('')
const isdsBulkBusy = ref(false)
const isdsBulkError = ref('')
const isdsBulkResult = ref<HealthIsdsEnqueueResult | null>(null)
const isdsBulkGateway = ref<GatewayStart | null>(null)
const isdsBulkMobileKeySent = ref(false)

const currentPage = computed(() => Math.floor(offset.value / PAGE_SIZE) + 1)

const insurerOptions = computed(() =>
  Object.values(capability.value?.channels ?? {}).map(channel => ({
    value: channel.insurer_code,
    label: `${channel.insurer_code} - ${channel.insurer_name ?? channel.insurer_code}`,
  })),
)

const kindOptions = computed(() => DUTY_KINDS.map(kind => ({
  value: kind,
  label: t(`payroll.health_notifications.kind.${kind}`),
})))

const reportedOptions = computed(() => ([
  { value: 'all' as const, label: t('payroll.health_notifications.filter.reported_all') },
  { value: 'employer' as const, label: t('payroll.health_notifications.filter.reported_employer') },
  { value: 'insured' as const, label: t('payroll.health_notifications.filter.reported_insured') },
]))

const approvedRunOptions = computed(() =>
  runs.value
    .filter(run => run.revision_status === 'approved' && run.revision_id !== null)
    .map(run => ({
      value: run.revision_id as number,
      label: t('payroll.health_notifications.prepare.run_option', {
        period: formatPeriod(run.period_start.slice(0, 7)),
        revision: run.revision_no,
      }),
    })),
)

/** Druhy povinnosti, ke kterým schéma kód změny NEURČUJE. */
const undocumentedKinds = computed(() => {
  const documented = capability.value?.change_codes.mapping_from_duty_documented ?? []
  if (!capability.value) return []
  return DUTY_KINDS.filter(kind => !documented.includes(kind))
})

const filtersActive = computed(() =>
  filterInsurer.value !== null
  || filterEmployment.value !== undefined
  || filterEmployee.value !== undefined
  || filterKind.value !== null
  || filterReported.value !== 'all'
  || filterUndocumented.value,
)

const canPrepare = computed(() =>
  canWrite.value
  && prepareRevisionId.value !== null
  && prepareInsurer.value !== null
  && !preparing.value,
)

const canPrepareBulk = computed(() =>
  canWrite.value
  && prepareBulkInsurer.value !== null
  && selectedDuties.value.size > 0
  && !loading.value
  && !loadFailed.value
  && !preparingBulk.value,
)

const preparedChannel = computed(() => {
  const insurerCode = prepared.value?.insurer_code
  return insurerCode
    ? capability.value?.channels[insurerCode] ?? null
    : null
})

const canQueueIsds = computed(() => Boolean(
  canWrite.value
  && prepared.value?.environment === 'production'
  && prepared.value.schema_validated
  && prepared.value.status === 'ready'
  && preparedChannel.value
  && preparedChannel.value.isds_attachment_format !== 'none'
  && preparedChannel.value.data_box_id
  && !isdsBusy.value
  && isdsResult.value === null
))

const preparedBulkChannel = computed(() => {
  return preparedBulk.value?.dispatch?.channel ?? null
})

/**
 * Stejná podmínka jako {@link canQueueIsds} u PPZ: bez doloženého formátu
 * přílohy a ID schránky by tlačítko slibovalo odeslání, které nemá kam jít.
 */
const canQueueBulkIsds = computed(() => Boolean(
  canWrite.value
  && preparedBulk.value?.environment === 'production'
  && preparedBulk.value.schema_validated
  && preparedBulk.value.status === 'ready'
  && preparedBulkChannel.value
  && preparedBulkChannel.value.isds_attachment_format !== 'none'
  && preparedBulkChannel.value.data_box_id
  && !isdsBulkBusy.value
  && isdsBulkResult.value === null
))

function deadlineClass(item: HealthDutyItem): string {
  if (item.handled_by_predecessor) return 'bg-success-50 text-success-700'
  if (!item.reported_by_employer) return 'bg-neutral-100 text-neutral-600'
  const dueOn = item.deadline?.due_on
  if (!dueOn) return 'bg-neutral-100 text-neutral-600'
  const today = appIsoDate()
  if (dueOn < today) return 'bg-danger-50 text-danger-700'
  return 'bg-payroll-50 text-payroll-700'
}

let loadSequence = 0
async function load() {
  const sequence = ++loadSequence
  loading.value = true
  error.value = ''
  try {
    const page = await payrollHealthNotificationApi.duties(period.value, {
      insurer_code: filterInsurer.value,
      kind: filterKind.value,
      employment_id: filterEmployment.value,
      ...(filterEmployee.value === undefined ? {} : { employee_id: filterEmployee.value }),
      environment: environment.value,
      reported: filterReported.value === 'all'
        ? null
        : filterReported.value === 'employer',
      undocumented_code_only: filterUndocumented.value,
      limit: PAGE_SIZE,
      offset: offset.value,
    })
    if (sequence !== loadSequence) return
    items.value = page.items
    if (preselectEmployment) {
      preselectEmployment = false
      if (canWrite.value) selectVisibleDuties('all')
      void nextTick(() => dutiesSection.value?.scrollIntoView?.({ block: 'center' }))
    }
    total.value = page.total
    summary.value = page.summary
    unresolved.value = page.unresolved_employments
    loadFailed.value = false
  } catch (exception) {
    if (sequence !== loadSequence) return
    loadFailed.value = true
    error.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.load_failed'),
    )
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}

let capabilitySequence = 0
async function loadCapability() {
  const sequence = ++capabilitySequence
  try {
    const result = await payrollHealthNotificationApi.capability()
    if (sequence !== capabilitySequence) return
    capability.value = result
    capabilityFailed.value = false
  } catch {
    if (sequence !== capabilitySequence) return
    // Přiznání „tohle modul neumí" se nesmí ztratit jen proto, že se
    // nenačetlo. Bez kapability se panel omezení NESCHOVÁ, jen řekne,
    // že je nedokázal načíst.
    capabilityFailed.value = true
  }
}

let runSequence = 0
async function loadRuns() {
  const sequence = ++runSequence
  try {
    const result = await payrollApi.runs(period.value)
    if (sequence !== runSequence) return
    runs.value = result
  } catch {
    if (sequence !== runSequence) return
    runs.value = []
  }
  // Ruční sestavení se otevírá s NEJNOVĚJŠÍ schválenou revizí období —
  // dřív se musela vybírat ze seznamu, i když jiná přicházela v úvahu zřídka.
  if (prepareRevisionId.value === null) {
    const newest = runs.value
      .filter(run => run.revision_status === 'approved' && run.revision_id !== null)
      .sort((a, b) => (b.revision_no ?? 0) - (a.revision_no ?? 0))[0]
    prepareRevisionId.value = newest?.revision_id ?? null
  }
}

function goToPage(nextPage: number) {
  offset.value = Math.max(0, (nextPage - 1) * PAGE_SIZE)
  void load()
}

function resetFilters() {
  filterInsurer.value = null
  filterEmployment.value = undefined
  filterEmployee.value = undefined
  filterKind.value = null
  filterReported.value = 'all'
  filterUndocumented.value = false
}

let overviewSequence = 0
let bulkSequence = 0

function targetFor(result: HealthPreparedOverview | HealthPreparedBulkNotification): HealthIsdsTarget {
  const { supplier_id, environment, period, agenda_code, revision_id } = result
  return { supplier_id, environment, period, agenda_code, ...(revision_id === undefined ? {} : { revision_id }) }
}

function matchesTarget(result: HealthPreparedOverview | HealthPreparedBulkNotification, target: HealthIsdsTarget, insurer: string) {
  return result.supplier_id === target.supplier_id && result.environment === target.environment
    && result.period === target.period && result.agenda_code === target.agenda_code
    && result.revision_id === target.revision_id && result.insurer_code === insurer
}

async function prepare() {
  const revision = prepareRevisionId.value
  const insurer = prepareInsurer.value
  if (!canPrepare.value || revision === null || insurer === null) return
  const run = runs.value.find(item => item.revision_id === revision)
  if (!run) return
  const sequence = ++overviewSequence
  const target: HealthIsdsTarget = {
    supplier_id: supplierId.value,
    environment: environment.value,
    period: run.period_start.slice(0, 7),
    agenda_code: 'PPZ_2026',
    revision_id: revision,
  }
  prepareError.value = ''
  downloadError.value = ''
  isdsError.value = ''
  isdsResult.value = null
  isdsGateway.value = null
  isdsBusy.value = false
  isdsMobileKeySent.value = false
  prepared.value = null
  preparing.value = true
  try {
    const result = await payrollHealthNotificationApi.preparePaymentOverview(revision, insurer, target.environment)
    if (sequence !== overviewSequence) return
    if (!matchesTarget(result, target, insurer)) {
      prepareError.value = t('payroll.health_notifications.prepare.scope_mismatch')
      return
    }
    prepared.value = result
  } catch (exception) {
    if (sequence !== overviewSequence) return
    // Konkrétní věta ze serveru, ne „nepodařilo se". Doména jich vydává celou
    // řadu (haléře v pojistném, chybějící IČO, neznámý kód pojišťovny) a
    // každá vede k jinému kroku.
    payerFix.value = healthOverviewRemediation(apiErrorCode(exception))
    prepareError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.prepare.failed'),
    )
  } finally {
    if (sequence === overviewSequence) preparing.value = false
  }
}

async function prepareBulk(correction = false, confirmAddressReview = false) {
  const insurer = prepareBulkInsurer.value
  if (!canPrepareBulk.value || insurer === null) return
  const sequence = ++bulkSequence
  const target: HealthIsdsTarget = {
    supplier_id: supplierId.value,
    environment: environment.value,
    period: period.value,
    agenda_code: 'HOZ_2026',
  }
  const ids = [...selectedDuties.value.keys()]
  prepareBulkError.value = ''
  bulkCorrectionAvailable.value = false
  bulkAddressReview.value = null
  downloadBulkError.value = ''
  isdsBulkError.value = ''
  isdsBulkResult.value = null
  isdsBulkGateway.value = null
  isdsBulkBusy.value = false
  isdsBulkMobileKeySent.value = false
  preparedBulk.value = null
  preparingBulk.value = true
  try {
    const result = await payrollHealthNotificationApi.prepareBulkNotification(
      target.period,
      insurer,
      target.environment,
      correction,
      ids,
      confirmAddressReview,
    )
    if (sequence !== bulkSequence) return
    if (!matchesTarget(result, target, insurer)) {
      prepareBulkError.value = t('payroll.health_notifications.prepare.scope_mismatch')
      return
    }
    preparedBulk.value = result
    void load()
  } catch (exception) {
    if (sequence !== bulkSequence) return
    // HOZ za období už odešlo s jiným číslem pojištěnce: opravné HOZ (X + P)
    // se sestaví až na výslovné potvrzení účetní.
    const code = apiErrorCode(exception)
    bulkPayerFix.value = healthOverviewRemediation(code)
    bulkCorrectionAvailable.value = code === 'zp_bulk_notification_correction_x_available'
    if (code === 'zp_bulk_notification_address_review_required') {
      bulkAddressReview.value = { correction }
    }
    prepareBulkError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.prepare_bulk.failed'),
    )
  } finally {
    if (sequence === bulkSequence) preparingBulk.value = false
  }
}

async function downloadBulk(format: 'xml' | 'pdf' = 'xml') {
  const result = preparedBulk.value
  if (!result) return
  downloadBulkError.value = ''
  downloadingBulk.value = true
  try {
    const artifactId = format === 'pdf' ? result.pdf_artifact_id : result.artifact_id
    const detail = await payrollApi.submissionDetail(result.submission_id)
    if (preparedBulk.value !== result) return
    const artifact = detail.artifacts.find(candidate => candidate.id === artifactId)
    if (!artifact) {
      downloadBulkError.value = t('payroll.health_notifications.prepare.artifact_missing')
      return
    }
    await payrollApi.downloadSubmissionArtifact(result.submission_id, artifact)
  } catch (exception) {
    if (preparedBulk.value !== result) return
    downloadBulkError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.prepare_bulk.download_failed'),
    )
  } finally {
    downloadingBulk.value = false
  }
}

async function enqueueIsds() {
  const result = prepared.value
  if (!result || !canQueueIsds.value) return
  const sequence = overviewSequence
  const target = targetFor(result)
  const confirmed = await confirmProductionSend(
    target.environment,
    t('payroll.production_send.health_overview', { insurer: result.insurer_code, period: formatPeriod(result.period) }),
  )
  if (!confirmed || sequence !== overviewSequence || !canQueueIsds.value) return
  isdsError.value = ''
  isdsResult.value = null
  isdsGateway.value = null
  isdsBusy.value = true
  try {
    const queued = await payrollHealthNotificationApi.enqueuePaymentOverviewIsds(
      result.submission_id,
      result.insurer_code,
      target,
    )
    if (sequence !== overviewSequence) return
    isdsResult.value = queued
    if (queued.transport.automatic) {
      try {
        const gateway = await dataBoxApi.gatewayStartPayroll(queued.outbox_id)
        if (sequence === overviewSequence) isdsGateway.value = gateway
      } catch (exception) {
        if (sequence !== overviewSequence) return
        isdsError.value = serverErrorMessage(
          exception,
          t('payroll.health_notifications.prepare.gateway_failed'),
        )
      }
    }
  } catch (exception) {
    if (sequence !== overviewSequence) return
    isdsError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.prepare.isds_failed'),
    )
  } finally {
    if (sequence === overviewSequence) isdsBusy.value = false
  }
}

async function enqueueBulkIsds() {
  const result = preparedBulk.value
  if (!result || !canQueueBulkIsds.value) return
  const sequence = bulkSequence
  const target = targetFor(result)
  const confirmed = await confirmProductionSend(
    target.environment,
    t('payroll.production_send.health_bulk', { insurer: result.insurer_code, period: formatPeriod(result.period) }),
  )
  if (!confirmed || sequence !== bulkSequence || !canQueueBulkIsds.value) return
  isdsBulkError.value = ''
  isdsBulkResult.value = null
  isdsBulkGateway.value = null
  isdsBulkMobileKeySent.value = false
  isdsBulkBusy.value = true
  try {
    const queued = await payrollHealthNotificationApi.enqueueBulkNotificationIsds(
      result.submission_id,
      result.insurer_code,
      target,
    )
    if (sequence !== bulkSequence) return
    isdsBulkResult.value = queued
    if (queued.transport.automatic) {
      try {
        const gateway = await dataBoxApi.gatewayStartPayroll(queued.outbox_id)
        if (sequence === bulkSequence) isdsBulkGateway.value = gateway
      } catch (exception) {
        if (sequence !== bulkSequence) return
        isdsBulkError.value = serverErrorMessage(
          exception,
          t('payroll.health_notifications.prepare.gateway_failed'),
        )
      }
    }
  } catch (exception) {
    if (sequence !== bulkSequence) return
    isdsBulkError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.prepare.isds_failed'),
    )
  } finally {
    if (sequence === bulkSequence) isdsBulkBusy.value = false
  }
}

function continueIsdsBulkGateway() {
  if (isdsBulkGateway.value) {
    navigateFullPage(isdsBulkGateway.value.redirect_url)
  }
}

function bulkMobileKeySent(dispatched: boolean) {
  if (dispatched) isdsBulkMobileKeySent.value = true
}

function mobileKeySent(dispatched: boolean) {
  if (dispatched) isdsMobileKeySent.value = true
}

async function synchronizeObligations() {
  if (!canWrite.value || syncingObligations.value) return
  syncingObligations.value = true
  obligationSyncError.value = ''
  synchronizedObligationCount.value = null
  try {
    const result = await payrollHealthNotificationApi
      .registerPeriodObligations(period.value)
    synchronizedObligationCount.value = result.total
    await load()
  } catch (exception) {
    obligationSyncError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.hoz_sync.failed'),
    )
  } finally {
    syncingObligations.value = false
  }
}

function continueIsdsGateway() {
  if (isdsGateway.value) {
    navigateFullPage(isdsGateway.value.redirect_url)
  }
}

/**
 * Stažení podkladu se NESCHOVÁVÁ za `schema_validated`. XML i PDF vznikají,
 * když podání zůstalo v `draft` s blokující výhradou — a právě tam ho účetní
 * potřebuje vidět, aby poznala, co se vyrobilo a proč to neprošlo.
 */
async function downloadArtifact(format: 'xml' | 'text_pdf') {
  // Výsledek se čte JEDNOU do lokální proměnné. Změna období `prepared`
  // vynuluje, a kdyby se ref četl znovu až po `await`, spadlo by stahování
  // na null uprostřed běhu.
  const result = prepared.value
  if (!result) return
  const artifactId = format === 'text_pdf'
    ? result.pdf_artifact_id
    : result.artifact_id
  const mimeType = format === 'text_pdf'
    ? 'application/pdf'
    : 'application/xml'
  downloadError.value = ''
  downloading.value = true
  try {
    const detail: PayrollSubmissionDetail = await payrollApi.submissionDetail(
      result.submission_id,
    )
    if (prepared.value !== result) return
    const artifact = (artifactId !== undefined
      ? detail.artifacts.find(candidate => candidate.id === artifactId)
      : undefined)
      ?? detail.artifacts.find(
        candidate => candidate.mime_type === mimeType,
      )
    if (!artifact) {
      downloadError.value = t('payroll.health_notifications.prepare.artifact_missing')
      return
    }
    await payrollApi.downloadSubmissionArtifact(
      result.submission_id,
      artifact,
    )
  } catch (exception) {
    if (prepared.value !== result) return
    downloadError.value = serverErrorMessage(
      exception,
      t('payroll.health_notifications.prepare.download_failed'),
    )
  } finally {
    downloading.value = false
  }
}

const FORMAT_LABELS: Record<HealthIsdsAttachmentFormat, string> = {
  xml: 'payroll.health_notifications.isds_xml_supported',
  text_pdf: 'payroll.health_notifications.isds_pdf_supported',
  text_pdf_and_xml: 'payroll.health_notifications.isds_both_supported',
  none: 'payroll.health_notifications.alternative_route',
}

const savingFormat = ref<string | null>(null)
const formatError = ref<{ insurer: string; message: string } | null>(null)
const formatSaved = ref<string | null>(null)

function formatOptions(channel: HealthInsurerChannel) {
  return (channel.isds_attachment_options ?? []).map(value => ({
    value,
    label: t(`payroll.health_notifications.isds_format.${value}`)
      + (value === channel.isds_attachment_default
        ? ` ${t('payroll.health_notifications.isds_format.default_suffix')}`
        : ''),
  }))
}

async function saveIsdsFormat(channel: HealthInsurerChannel, format: HealthIsdsAttachmentFormat | null) {
  if (!format || format === channel.isds_attachment_format || savingFormat.value !== null) return
  const code = channel.insurer_code
  const source = capability.value
  savingFormat.value = code
  formatError.value = null
  formatSaved.value = null
  try {
    const saved = await payrollHealthNotificationApi.saveIsdsFormat(code, format)
    if (capability.value !== source || !source) return
    source.channels[code] = saved
    formatSaved.value = code
  } catch (exception) {
    if (capability.value !== source) return
    formatError.value = {
      insurer: code,
      message: serverErrorMessage(exception, t('payroll.health_notifications.isds_format.failed')),
    }
  } finally {
    savingFormat.value = null
  }
}

const actions = computed<ActionItem[]>(() => [
  {
    key: 'prepare',
    label: t('payroll.health_notifications.prepare.action'),
    icon: 'doc',
    tier: 'primary',
    variant: 'primary',
    disabled: !canPrepare.value,
    disabledReason: canWrite.value
      ? t('payroll.health_notifications.prepare.pick_first')
      : t('payroll.health_notifications.read_only'),
    loading: preparing.value,
    run: () => void prepare(),
  },
  {
    key: 'sync-obligations',
    label: t('payroll.health_notifications.hoz_sync.action'),
    icon: 'cycle',
    tier: 'secondary',
    variant: 'neutral',
    disabled: !canWrite.value || loading.value || syncingObligations.value,
    disabledReason: canWrite.value
      ? t('payroll.health_notifications.hoz_sync.wait_for_load')
      : t('payroll.health_notifications.read_only'),
    loading: syncingObligations.value,
    run: () => void synchronizeObligations(),
  },
  {
    key: 'reload',
    label: t('common.refresh'),
    icon: 'cycle',
    tier: 'secondary',
    variant: 'neutral',
    disabled: loading.value,
    run: () => void load(),
  },
  {
    key: 'clear-filters',
    label: t('payroll.health_notifications.filter.reset'),
    icon: 'x',
    tier: 'overflow',
    variant: 'neutral',
    show: filtersActive.value,
    run: resetFilters,
  },
])

// Změna období nebo filtru mění obsah seznamu, takže stránka musí zpět na
// začátek — jinak by se na straně 3 zobrazilo prázdno u seznamu o dvou
// stránkách a vypadalo by to jako „nic k podání".
watch([period, filterInsurer, filterKind, filterReported, filterUndocumented, filterEmployment, filterEmployee, environment, supplierId], () => {
  offset.value = 0
  void load()
})

watch([period, supplierId], () => {
  runs.value = []
  prepareRevisionId.value = null
  synchronizedObligationCount.value = null
  obligationSyncError.value = ''
  void loadRuns()
}, { flush: 'sync' })
watch(supplierId, () => {
  capability.value = null
  items.value = []
  void loadCapability()
}, { flush: 'sync' })
watch([period, environment, supplierId], () => selectedDuties.value.clear(), { flush: 'sync' })
watch(prepareBulkInsurer, insurer => {
  for (const [id, item] of selectedDuties.value) {
    if (item.insurer_code !== insurer) selectedDuties.value.delete(id)
  }
}, { flush: 'sync' })
watch([period, environment, supplierId, prepareRevisionId, prepareInsurer], () => {
  overviewSequence++
  prepared.value = null
  preparing.value = false
  isdsBusy.value = false
  isdsResult.value = null
  isdsGateway.value = null
  isdsMobileKeySent.value = false
  prepareError.value = ''
  downloadError.value = ''
  isdsError.value = ''
  payerFix.value = null
}, { flush: 'sync' })
watch([period, environment, supplierId, prepareBulkInsurer, () => [...selectedDuties.value.keys()]], () => {
  bulkSequence++
  preparedBulk.value = null
  preparingBulk.value = false
  isdsBulkBusy.value = false
  isdsBulkResult.value = null
  isdsBulkGateway.value = null
  isdsBulkMobileKeySent.value = false
  bulkAddressReview.value = null
  bulkCorrectionAvailable.value = false
  prepareBulkError.value = ''
  downloadBulkError.value = ''
  isdsBulkError.value = ''
  bulkPayerFix.value = null
}, { flush: 'sync' })

onBeforeUnmount(() => {
  settleSendConfirm(false)
  overviewSequence++
  bulkSequence++
  loadSequence++
  runSequence++
  capabilitySequence++
})

const bulkSection = ref<HTMLElement | null>(null)
const detailsOpen = ref(filtersActive.value)

async function showBulkSection() {
  detailsOpen.value = true
  await nextTick()
  bulkSection.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
}

onMounted(() => {
  void load()
  void loadCapability()
  void loadRuns()
})
</script>

<template>
  <section class="space-y-4" data-test="health-notifications">
    <div class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-3xl">
          <h2 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.health_notifications.title') }}
          </h2>
          <p class="mt-2 text-sm text-neutral-600">
            {{ t('payroll.health_notifications.subtitle_short') }}
          </p>
        </div>
        <ActionBar :actions="actions" />
      </div>
    </div>

    <section
      class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
      data-test="health-hoz-sync"
    >
      <h3 class="text-sm font-semibold text-neutral-900">
        {{ t('payroll.health_notifications.hoz_sync.title') }}
      </h3>
      <p class="mt-1 max-w-3xl text-sm text-neutral-600">
        {{ t('payroll.health_notifications.hoz_sync.description') }}
      </p>
      <p
        v-if="synchronizedObligationCount !== null"
        class="mt-3 rounded-lg border border-success-500/30 bg-success-50 p-3 text-sm text-success-800"
        data-test="health-hoz-sync-result"
      >
        {{ t('payroll.health_notifications.hoz_sync.done', {
          count: synchronizedObligationCount,
        }) }}
      </p>
      <p
        v-if="obligationSyncError"
        class="mt-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
        role="alert"
        data-test="health-hoz-sync-error"
      >
        {{ obligationSyncError }}
      </p>
    </section>

    <!--
      Dlaždice popisují CELÉ období, ne filtrovanou tabulku pod nimi. Je to
      záměr: kdyby souhrn respektoval filtr, dalo by se zúžením filtru schovat
      propadlý termín. Aby to ale nesvádělo k záměně, říká to popisek nahlas —
      a při zapnutém filtru se to zopakuje ještě jednou pod dlaždicemi.
    -->
    <dl v-if="summary" class="grid grid-cols-2 gap-3 lg:grid-cols-4" data-test="health-notifications-summary">
      <div
        v-for="entry in (['total', 'reported_by_employer', 'code_undocumented', 'overdue'] as const)"
        :key="entry"
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm"
      >
        <dt class="text-xs font-medium text-neutral-500">
          {{ t(`payroll.health_notifications.summary.${entry}`) }}
        </dt>
        <dd
          class="mt-1 text-2xl font-semibold"
          :class="entry === 'overdue' && summary[entry] > 0
            ? 'text-danger-600'
            : 'text-neutral-900'"
        >
          {{ summary[entry] }}
        </dd>
      </div>
    </dl>

    <p
      v-if="summary && (summary.handled_by_predecessor ?? 0) > 0"
      class="-mt-2 text-xs text-neutral-600"
      data-test="health-notifications-summary-predecessor"
    >
      {{ t('payroll.health_notifications.summary.predecessor', { count: summary.handled_by_predecessor ?? 0 }) }}
    </p>

    <p
      v-if="summary && filtersActive"
      class="-mt-2 text-xs text-neutral-500"
      data-test="health-notifications-summary-scope"
    >
      {{ t('payroll.health_notifications.summary.scope_note') }}
    </p>

    <section
      v-if="unresolved.length"
      class="rounded-xl border border-danger-500/30 bg-danger-50 p-4 sm:p-6"
      data-test="health-notifications-unresolved"
    >
      <h3 class="text-sm font-semibold text-danger-800">
        {{ t('payroll.health_notifications.unresolved.title', { count: unresolved.length }) }}
      </h3>
      <ul class="mt-3 space-y-1 text-sm text-danger-700">
        <li v-for="row in unresolved" :key="row.employment_id">
          <span class="font-medium">{{ row.full_name }}</span><template v-if="employmentDistinctionLabel(t, row.relation_type, row.employment_code)"> ({{ employmentDistinctionLabel(t, row.relation_type, row.employment_code) }})</template> - {{ reasonText(row.reason_code, row.reason) }}
        </li>
      </ul>
    </section>

    <section ref="dutiesSection" class="overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm">
      <div class="flex flex-wrap items-end gap-3 border-b border-neutral-200 p-4 sm:p-6">
        <label v-if="!embedded" class="block text-sm font-medium text-neutral-700">
          {{ t('payroll.health_notifications.filter.period') }}
          <input
            v-model="period"
            type="month"
            data-test="health-notifications-period"
            class="mt-1 h-10 rounded-md border border-neutral-300 bg-surface px-3 text-sm focus:border-payroll-500 focus:outline-none focus:ring-2 focus:ring-payroll-500/20"
          >
        </label>
        <label class="block min-w-[12rem] text-sm font-medium text-neutral-700">
          {{ t('payroll.health_notifications.filter.insurer') }}
          <SearchableSelect
            v-model="filterInsurer"
            class="mt-1"
            data-test="health-notifications-insurer"
            :options="insurerOptions"
            :placeholder="t('payroll.health_notifications.filter.all')"
            accent="payroll"
          />
        </label>
        <label class="block min-w-[14rem] text-sm font-medium text-neutral-700">
          {{ t('payroll.health_notifications.filter.kind') }}
          <SearchableSelect
            v-model="filterKind"
            class="mt-1"
            data-test="health-notifications-kind"
            :options="kindOptions"
            :placeholder="t('payroll.health_notifications.filter.all')"
            accent="payroll"
          />
        </label>
        <label class="block min-w-[12rem] text-sm font-medium text-neutral-700">
          {{ t('payroll.health_notifications.filter.reported') }}
          <SearchableSelect
            v-model="filterReported"
            class="mt-1"
            :options="reportedOptions"
            :clearable="false"
            accent="payroll"
          />
        </label>
        <label class="flex items-center gap-2 whitespace-nowrap py-2 text-sm text-neutral-700">
          <input
            v-model="filterUndocumented"
            type="checkbox"
            data-test="health-notifications-undocumented"
            class="h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500"
          >
          {{ t('payroll.health_notifications.filter.undocumented_only') }}
        </label>
        <div class="ml-auto flex flex-wrap items-center gap-2">
          <ColumnPicker class="hidden md:block" :ctrl="tbl" />
          <DensityToggle class="hidden md:block" :ctrl="tbl" />
        </div>
      </div>

      <div v-if="loading" class="space-y-3 p-4 sm:p-6">
        <div v-for="index in 4" :key="index" class="h-10 animate-pulse rounded-lg bg-neutral-100" />
      </div>

      <EmptyState
        v-else-if="loadFailed && items.length === 0"
        variant="failed"
        accent="primary"
        :message="error"
        :cta="t('common.refresh')"
        data-test="health-notifications-failed"
        @action="load"
      />

      <EmptyState
        v-else-if="items.length === 0"
        :variant="filtersActive ? 'filtered' : 'empty'"
        accent="primary"
        icon="doc"
        :title="filtersActive
          ? t('payroll.health_notifications.empty_filtered_title')
          : t('payroll.health_notifications.empty_title')"
        :message="filtersActive
          ? t('payroll.health_notifications.empty_filtered')
          : t('payroll.health_notifications.empty')"
        :cta="filtersActive ? t('payroll.health_notifications.filter.reset') : undefined"
        data-test="health-notifications-empty"
        @action="resetFilters"
      />

      <template v-else>
        <p
          v-if="loadFailed"
          class="border-b border-danger-500/30 bg-danger-50 px-4 py-3 text-sm text-danger-700"
          role="alert"
          data-test="health-notifications-stale"
        >
          {{ t('payroll.health_notifications.stale', { message: error }) }}
        </p>

        <div v-if="canWrite" class="flex flex-wrap items-center gap-2 border-b border-neutral-200 px-4 py-3 text-sm">
          <span>
            {{ t('payroll.health_notifications.prepare_bulk.selection_count', { count: selectedDuties.size }) }}
          </span>
          <button
            v-for="selection in (['all', 'registration', 'deregistration'] as const)"
            :key="selection"
            type="button"
            :class="btnOutlineSm('neutral')"
            :disabled="loading || !selectionInsurer"
            :data-test="'health-hoz-select-' + selection"
            @click="selectVisibleDuties(selection)"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.check" />
            </svg>
            {{ t('payroll.health_notifications.prepare_bulk.select_' + selection) }}
          </button>
          <button v-if="selectedDuties.size" type="button" :class="btnOutlineSm('neutral')" @click="selectedDuties.clear()">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.x" />
            </svg>
            {{ t('payroll.health_notifications.prepare_bulk.clear_selection') }}
          </button>
          <button v-if="selectedDuties.size" type="button" :class="btnOutlineSm('primary')" @click="showBulkSection">
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.doc" />
            </svg>
            {{ t('payroll.health_notifications.prepare_bulk.open_preparation') }}
          </button>
        </div>
        <div class="hidden overflow-x-auto md:block">
          <table v-column-labels="tbl" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
            <thead>
              <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                <th v-if="canWrite" scope="col" class="px-4 py-3">
                  {{ t('payroll.health_notifications.prepare_bulk.selected') }}
                </th>
                <th v-if="tbl.isVisible('employee')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.employee') }}
                </th>
                <th v-if="tbl.isVisible('duty')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.duty') }}
                </th>
                <th v-if="tbl.isVisible('insurer')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.insurer') }}
                </th>
                <th v-if="tbl.isVisible('occurred_on')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.occurred_on') }}
                </th>
                <th v-if="tbl.isVisible('deadline')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.deadline') }}
                </th>
                <th v-if="tbl.isVisible('change_code')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.change_code') }}
                </th>
                <th v-if="tbl.isVisible('source')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.source') }}
                </th>
                <th v-if="tbl.isVisible('state')" class="px-4 py-3">
                  {{ t('payroll.health_notifications.table.state') }}
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="item in items" :key="item.id" data-test="health-notification-row">
                <td v-if="canWrite" class="px-4 py-3">
                  <input
                    type="checkbox"
                    data-test="health-hoz-duty"
                    :aria-label="t('payroll.health_notifications.prepare_bulk.select_duty', { name: dutySubject(item), date: formatDate(item.occurred_on) })"
                    :checked="selectedDuties.has(item.id)"
                    :disabled="loading || !isSelectable(item)"
                    @change="toggleDuty(item)"
                  >
                </td>
                <td v-if="tbl.isVisible('employee')" class="px-4 py-3 font-medium text-neutral-900">
                  {{ item.full_name }}
                  <span
                    v-if="dutyEmployment(item)"
                    class="block text-xs font-normal text-neutral-500"
                    data-test="health-notification-employment"
                  >{{ dutyEmployment(item) }}</span>
                </td>
                <td v-if="tbl.isVisible('duty')" class="px-4 py-3 text-neutral-700">
                  {{ t(`payroll.health_notifications.kind.${item.kind}`) }}
                  <span
                    v-if="item.insurer_direction"
                    class="block text-xs text-neutral-500"
                    data-test="health-notification-direction"
                  >{{ t(`payroll.health_notifications.insurer_direction.${item.insurer_direction}`, {
                    date: formatDate(item.reported_change_on ?? item.occurred_on),
                  }) }}</span>
                </td>
                <!-- Nadpis buňky je NÁZEV pojišťovny, kód pod ním. „111"
                     účetní s pojišťovnou nespojí; obráceně to bylo jen na
                     mobilu, kde se druhý řádek vůbec neukazoval. -->
                <td v-if="tbl.isVisible('insurer')" class="px-4 py-3 text-neutral-700">
                  {{ item.channel.insurer_name ?? item.insurer_code }}
                  <span v-if="item.channel.insurer_name" class="block text-xs text-neutral-500">
                    {{ item.insurer_code }}
                  </span>
                </td>
                <td v-if="tbl.isVisible('occurred_on')" class="px-4 py-3 text-neutral-700">
                  {{ formatDate(item.occurred_on) }}
                </td>
                <td v-if="tbl.isVisible('deadline')" class="px-4 py-3">
                  <span v-if="item.deadline" class="block text-neutral-900">
                    {{ formatDate(item.deadline.due_on) }}
                  </span>
                  <!-- Q15-30: 8 dnů u pracovního poměru, 20. den dalšího
                       měsíce u DPP/DPČ. Bez pramene to vypadalo jako dvě
                       různá pravidla pro stejný nástup. -->
                  <span
                    v-if="item.deadline"
                    class="block text-xs text-neutral-500"
                    data-test="health-notification-deadline-source"
                  >{{ item.deadline.source }}</span>
                  <span
                    class="mt-1 inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="deadlineClass(item)"
                    data-test="health-notification-deadline"
                  >
                    {{ item.handled_by_predecessor
                      ? t('payroll.health_notifications.deadline.predecessor')
                      : item.reported_by_employer
                        ? t('payroll.health_notifications.deadline.employer')
                        : t('payroll.health_notifications.deadline.none') }}
                  </span>
                </td>
                <td v-if="tbl.isVisible('change_code')" class="px-4 py-3">
                  <span
                    v-if="item.change_code.documented"
                    class="rounded-full bg-success-50 px-2.5 py-1 text-xs font-semibold text-success-700"
                  >{{ item.change_code.code }}</span>
                  <span
                    v-else
                    class="rounded-full bg-warning-50 px-2.5 py-1 text-xs font-medium text-warning-700"
                    :title="item.change_code.reason ?? ''"
                    data-test="health-notification-code-undocumented"
                  >{{ t('payroll.health_notifications.code_undocumented') }}</span>
                </td>
                <td v-if="tbl.isVisible('source')" class="px-4 py-3 text-xs text-neutral-500">
                  {{ item.rule.source }}
                  <span
                    v-if="item.rule.source_status === 'external_unverified'"
                    class="mt-1 block text-warning-700"
                  >{{ t('payroll.health_notifications.source_unverified') }}</span>
                </td>
                <td v-if="tbl.isVisible('state')" class="px-4 py-3 text-xs text-neutral-600">
                  {{ dutyState(item) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="grid grid-cols-1 gap-3 p-4 md:hidden">
          <article
            v-for="item in items"
            :key="item.id"
            class="rounded-lg border border-neutral-200 p-4"
          >
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div>
                <label v-if="canWrite" class="mb-1 flex items-center gap-2 text-xs">
                  <input
                    type="checkbox"
                    :checked="selectedDuties.has(item.id)"
                    :disabled="loading || !isSelectable(item)"
                    @change="toggleDuty(item)"
                  >
                  {{ t('payroll.health_notifications.prepare_bulk.select_duty', { name: dutySubject(item), date: formatDate(item.occurred_on) }) }}
                </label>
                <h3 class="font-semibold text-neutral-900">{{ item.full_name }}</h3>
                <p v-if="dutyEmployment(item)" class="text-xs text-neutral-500">{{ dutyEmployment(item) }}</p>
                <p class="mt-1 text-xs text-neutral-500">
                  {{ t(`payroll.health_notifications.kind.${item.kind}`) }}
                  <template v-if="item.insurer_direction">
                    · {{ t(`payroll.health_notifications.insurer_direction.${item.insurer_direction}`, {
                      date: formatDate(item.reported_change_on ?? item.occurred_on),
                    }) }}
                  </template>
                </p>
              </div>
              <span
                class="rounded-full px-2.5 py-1 text-xs font-medium"
                :class="deadlineClass(item)"
              >
                {{ item.handled_by_predecessor
                  ? t('payroll.health_notifications.deadline.predecessor')
                  : item.deadline ? formatDate(item.deadline.due_on)
                    : t('payroll.health_notifications.deadline.none') }}
              </span>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-3 text-xs">
              <div>
                <dt class="text-neutral-500">
                  {{ t('payroll.health_notifications.table.insurer') }}
                </dt>
                <dd class="mt-0.5 text-neutral-800">{{ item.channel.insurer_name ?? item.insurer_code }}</dd>
              </div>
              <div>
                <dt class="text-neutral-500">
                  {{ t('payroll.health_notifications.table.occurred_on') }}
                </dt>
                <dd class="mt-0.5 text-neutral-800">{{ formatDate(item.occurred_on) }}</dd>
              </div>
              <div class="col-span-2">
                <dt class="text-neutral-500">
                  {{ t('payroll.health_notifications.table.change_code') }}
                </dt>
                <dd class="mt-0.5 text-neutral-800">
                  {{ item.change_code.documented
                    ? item.change_code.code
                    : (item.change_code.reason
                      ?? t('payroll.health_notifications.code_undocumented')) }}
                </dd>
              </div>
              <div class="col-span-2">
                <dt class="text-neutral-500">
                  {{ t('payroll.health_notifications.table.state') }}
                </dt>
                <dd class="mt-0.5 text-neutral-800">
                  {{ dutyState(item) }}
                </dd>
              </div>
            </dl>
          </article>
        </div>

        <PaginationBar
          embedded
          :page="currentPage"
          :per-page="PAGE_SIZE"
          :total="total"
          @update:page="goToPage"
        />
      </template>
    </section>

    <details
      class="rounded-xl border border-neutral-200 bg-surface shadow-sm"
      :open="detailsOpen"
      data-test="health-details"
      @toggle="detailsOpen = ($event.target as HTMLDetailsElement).open"
    >
      <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-neutral-800 sm:px-6">
        {{ t('payroll.health_notifications.details_title') }}
      </summary>
      <div class="space-y-4 border-t border-neutral-200 p-4 sm:p-6">
        <p class="text-sm text-neutral-600">
          {{ t('payroll.health_notifications.subtitle') }}
        </p>
      <section
        class="rounded-xl border border-warning-500/40 bg-warning-50 p-4 sm:p-6"
        data-test="health-notifications-limits"
      >
        <h3 class="flex items-center gap-2 text-sm font-semibold text-warning-800">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.bell" />
          </svg>
          {{ t('payroll.health_notifications.limits.title') }}
        </h3>
        <ul class="mt-3 space-y-2 text-sm text-warning-800">
          <li class="flex gap-2">
            <span aria-hidden="true">•</span>
            <span>{{ t('payroll.health_notifications.limits.no_transport') }}</span>
          </li>
          <li class="flex gap-2">
            <span aria-hidden="true">•</span>
            <span>{{ t('payroll.health_notifications.limits.manual_delivery') }}</span>
          </li>
          <li v-if="undocumentedKinds.length" class="flex gap-2">
            <span aria-hidden="true">•</span>
            <span>
              {{ t('payroll.health_notifications.limits.undocumented_codes', {
                kinds: undocumentedKinds
                  .map(kind => t(`payroll.health_notifications.kind.${kind}`))
                  .join(', '),
              }) }}
            </span>
          </li>
          <li v-if="capabilityFailed" class="flex gap-2" data-test="health-capability-failed">
            <span aria-hidden="true">•</span>
            <span>{{ t('payroll.health_notifications.limits.capability_failed') }}</span>
          </li>
        </ul>

        <div v-if="capability" class="mt-4 grid grid-cols-1 gap-2 md:grid-cols-2">
          <div
            v-for="channel in Object.values(capability.channels)"
            :key="channel.insurer_code"
            class="rounded-lg border border-warning-500/30 bg-surface/60 p-3 text-xs text-neutral-700"
          >
            <span class="font-semibold text-neutral-900">
              {{ channel.insurer_code }} - {{ channel.insurer_name }}
            </span>
            <span
              class="mt-1 inline-flex rounded-full px-2 py-0.5 text-[11px] font-semibold"
              :class="channel.isds_attachment_format !== 'none'
                ? 'bg-success-100 text-success-800'
                : 'bg-neutral-100 text-neutral-700'"
            >
              {{ t(FORMAT_LABELS[channel.isds_attachment_format]) }}
            </span>
            <span class="mt-1 block text-neutral-500">
              {{ channel.note }}
            </span>
            <span
              v-if="channel.data_box_id"
              class="mt-1 block"
            >
              {{ t('payroll.health_notifications.data_box', { id: channel.data_box_id }) }}
            </span>
            <a
              v-if="channel.portal_url"
              :href="channel.portal_url"
              target="_blank"
              rel="noopener noreferrer"
              class="mt-1 block text-payroll-600 underline"
            >{{ channel.portal_url }}</a>
            <label
              v-if="canWrite && (channel.isds_attachment_options?.length ?? 0) > 1"
              class="mt-2 block font-medium text-neutral-700"
            >
              {{ t('payroll.health_notifications.isds_format.label') }}
              <SearchableSelect
                :model-value="channel.isds_attachment_format"
                class="mt-1"
                :data-test="`health-isds-format-${channel.insurer_code}`"
                :options="formatOptions(channel)"
                :clearable="false"
                :disabled="savingFormat !== null"
                accent="payroll"
                @update:model-value="saveIsdsFormat(channel, $event as HealthIsdsAttachmentFormat | null)"
              />
            </label>
            <span
              v-if="formatSaved === channel.insurer_code"
              class="mt-1 block text-success-700"
              role="status"
            >{{ t('payroll.health_notifications.isds_format.saved') }}</span>
            <span
              v-if="formatError?.insurer === channel.insurer_code"
              class="mt-1 block text-danger-700"
              role="alert"
            >{{ formatError.message }}</span>
          </div>
        </div>
      </section>

      <section
        class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
        data-test="health-notifications-prepare"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <h3 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.health_notifications.prepare.title') }}
          </h3>
          <EnvironmentSwitch
            v-model="environment"
            data-test="health-prepare-environment"
            :aria-label="t('payroll.regzel.environment.label')"
          />
        </div>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">
          {{ t('payroll.health_notifications.prepare.description') }}
        </p>

        <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
          <label class="block text-sm font-medium text-neutral-700">
            {{ t('payroll.health_notifications.prepare.revision') }}
            <SearchableSelect
              v-model="prepareRevisionId"
              class="mt-1"
              data-test="health-prepare-revision"
              :options="approvedRunOptions"
              :placeholder="t('payroll.health_notifications.prepare.revision_placeholder')"
              :no-results-label="t('payroll.health_notifications.prepare.revision_empty')"
              accent="payroll"
            />
          </label>
          <label class="block text-sm font-medium text-neutral-700">
            {{ t('payroll.health_notifications.prepare.insurer') }}
            <SearchableSelect
              v-model="prepareInsurer"
              class="mt-1"
              data-test="health-prepare-insurer"
              :options="insurerOptions"
              :placeholder="t('payroll.health_notifications.prepare.insurer_placeholder')"
              accent="payroll"
            />
          </label>
        </div>

        <p v-if="!canWrite" class="mt-4 text-sm text-neutral-500">
          {{ t('payroll.health_notifications.read_only') }}
        </p>

        <p
          v-if="prepareError"
          class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
          role="alert"
          data-test="health-prepare-error"
        >
          {{ prepareError }}
          <RouterLink v-if="payerFix" :to="payerFix.path" class="mt-2 block font-medium underline">
            {{ t(payerFix.actionKey) }}
          </RouterLink>
        </p>

        <div
          v-if="prepared"
          class="mt-4 rounded-lg border p-4"
          :class="prepared.schema_validated
            ? 'border-success-500/30 bg-success-50'
            : 'border-warning-500/40 bg-warning-50'"
          data-test="health-prepare-result"
        >
          <h4
            class="text-sm font-semibold"
            :class="prepared.schema_validated ? 'text-success-800' : 'text-warning-800'"
          >
            {{ prepared.schema_validated
              ? t('payroll.health_notifications.prepare.valid')
              : t('payroll.health_notifications.prepare.blocked') }}
          </h4>
          <p class="mt-1 text-sm" :class="prepared.schema_validated ? 'text-success-700' : 'text-warning-800'">
            {{ prepared.schema_validated
              ? t('payroll.health_notifications.prepare.valid_hint', {
                insurer: prepared.insurer_code,
                due: formatDate(prepared.deadline.due_on),
              })
              : t('payroll.health_notifications.prepare.blocked_hint') }}
          </p>
          <dl class="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare.status') }}</dt>
              <dd class="mt-0.5 font-medium text-neutral-900">{{ submissionStatusLabel(prepared.status) }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare.period') }}</dt>
              <dd class="mt-0.5 font-medium text-neutral-900">{{ formatPeriod(prepared.period) }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare.due_on') }}</dt>
              <dd class="mt-0.5 font-medium text-neutral-900">
                {{ formatDate(prepared.deadline.due_on) }}
              </dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare.fingerprint') }}</dt>
              <dd class="mt-0.5 break-all font-mono text-[0.7rem] text-neutral-700">
                {{ prepared.artifact_sha256.slice(0, 16) }}…
              </dd>
            </div>
          </dl>
          <p class="mt-3 text-xs text-neutral-600">
            {{ reasonText(prepared.dispatch.reason_code, prepared.dispatch.reason) }}
          </p>
          <p
            v-if="downloadError"
            class="mt-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
            role="alert"
            data-test="health-prepare-download-error"
          >
            {{ downloadError }}
          </p>
          <p
            v-if="isdsError"
            class="mt-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
            role="alert"
            data-test="health-prepare-isds-error"
          >
            {{ isdsError }}
          </p>
          <div
            v-if="isdsResult"
            class="mt-3 rounded-lg border border-success-500/30 bg-success-50 p-3 text-sm text-success-800"
            data-test="health-prepare-isds-result"
          >
            <p class="font-semibold">
              {{ isdsResult.created
                ? t('payroll.health_notifications.prepare.isds_ready')
                : t('payroll.health_notifications.prepare.isds_already_ready') }}
            </p>
            <p class="mt-1">
              {{ t('payroll.health_notifications.prepare.isds_recipient', {
                name: isdsResult.recipient.name,
                id: isdsResult.recipient.box_id,
              }) }}
            </p>
            <p v-if="isdsResult.attachment.review_required" class="mt-2 text-sm text-warning-800 dark:text-warning-200">
              {{ t('databox.outbox.healthOverviewAttachmentReview') }}
            </p>
            <p v-if="isdsMobileKeySent" class="mt-2 font-semibold">
              {{ t('databox.outbox.mobileKey.sent') }}
            </p>
            <IsdsSendMethods
              v-else-if="!isdsResult.transport.automatic"
              class="mt-2 text-neutral-900"
              :outbox-id="isdsResult.outbox_id"
              :environment="environment"
              :transport="isdsResult.transport"
              :gateway-start="dataBoxApi.gatewayStartPayroll"
              @sent="mobileKeySent"
            />
            <a
              v-if="!isdsResult.transport.automatic && !isdsMobileKeySent"
              :href="isdsResult.outbox_url"
              class="mt-2 inline-flex font-semibold underline"
            >
              {{ t('payroll.health_notifications.prepare.open_outbox') }}
            </a>
          </div>
          <div
            v-if="isdsGateway"
            class="mt-3 rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm text-primary-900"
            data-test="health-prepare-isds-gateway"
          >
            <p class="font-semibold">
              {{ t('payroll.health_notifications.prepare.gateway_title') }}
            </p>
            <p class="mt-1">{{ isdsGateway.login_guidance }}</p>
            <p class="mt-2 text-xs">
              {{ t('payroll.health_notifications.prepare.gateway_credentials') }}
            </p>
            <button
              type="button"
              :class="[btnFilledSm('primary'), 'mt-3']"
              data-test="health-prepare-isds-continue"
              @click="continueIsdsGateway"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.send" />
              </svg>
              {{ t('payroll.health_notifications.prepare.gateway_continue') }}
            </button>
          </div>
          <p
            v-if="prepared.schema_validated && !canQueueIsds && !isdsBusy && !isdsResult"
            class="mt-3 text-xs text-neutral-600"
            data-test="health-prepare-isds-unavailable"
          >
            {{ preparedChannel?.data_box_id && preparedChannel?.isds_attachment_format !== 'none'
              ? t('payroll.health_notifications.read_only')
              : t('payroll.health_notifications.prepare.isds_unavailable') }}
          </p>
          <div class="mt-3 flex flex-wrap gap-2">
            <button
              type="button"
              :class="btnOutlineSm('neutral')"
              :disabled="downloading"
              data-test="health-prepare-download"
              @click="downloadArtifact('xml')"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.download" />
              </svg>
              {{ downloading
                ? t('payroll.health_notifications.prepare.downloading')
                : t('payroll.health_notifications.prepare_bulk.download') }}
            </button>
            <button
              type="button"
              :class="btnOutlineSm('neutral')"
              :disabled="downloading"
              data-test="health-prepare-download-pdf"
              @click="downloadArtifact('text_pdf')"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.download" />
              </svg>
              {{ downloading
                ? t('payroll.health_notifications.prepare.downloading')
                : t('payroll.health_notifications.prepare_bulk.download_pdf') }}
            </button>
            <button
              type="button"
              :class="btnFilledSm('primary')"
              :disabled="!canQueueIsds"
              data-test="health-prepare-isds"
              @click="enqueueIsds"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.send" />
              </svg>
              {{ isdsBusy
                ? t('payroll.health_notifications.prepare.isds_preparing')
                : t('payroll.health_notifications.prepare.isds_action') }}
            </button>
          </div>
        </div>
      </section>

      <section
        ref="bulkSection"
        class="scroll-mt-24 rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
        data-test="health-notifications-prepare-bulk"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <h3 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.health_notifications.prepare_bulk.title') }}
          </h3>
          <EnvironmentSwitch
            v-model="environment"
            data-test="health-prepare-bulk-environment"
            :aria-label="t('payroll.regzel.environment.label')"
          />
        </div>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">
          {{ t('payroll.health_notifications.prepare_bulk.description') }}
        </p>

        <details v-if="selectedDuties.size" class="mt-4 rounded-md border border-neutral-200 p-3 text-sm">
          <summary class="cursor-pointer font-medium">{{ t('payroll.health_notifications.prepare_bulk.selection_count', { count: selectedDuties.size }) }}</summary>
          <ul class="mt-2 max-h-48 space-y-1 overflow-y-auto">
            <li v-for="item in selectedDuties.values()" :key="item.id">
              {{ dutySubject(item) }} · {{ item.change_code.code }} · {{ formatDate(item.reported_change_on ?? item.occurred_on) }}
            </li>
          </ul>
        </details>
        <p v-else class="mt-3 text-sm text-neutral-500">
          {{ t('payroll.health_notifications.prepare_bulk.select_hint') }}
        </p>

        <div class="mt-5 max-w-sm">
          <label class="block text-sm font-medium text-neutral-700">
            {{ t('payroll.health_notifications.prepare_bulk.insurer') }}
            <SearchableSelect
              v-model="prepareBulkInsurer"
              class="mt-1"
              data-test="health-prepare-bulk-insurer"
              :options="insurerOptions"
              :placeholder="t('payroll.health_notifications.prepare_bulk.insurer_placeholder')"
              accent="payroll"
            />
          </label>
          <button
            type="button"
            :class="[btnFilledSm('primary'), 'mt-3']"
            :disabled="!canPrepareBulk"
            data-test="health-prepare-bulk-action"
            @click="prepareBulk()"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.doc" />
            </svg>
            {{ preparingBulk
              ? t('payroll.health_notifications.prepare.isds_preparing')
              : t('payroll.health_notifications.prepare_bulk.action') }}
          </button>
        </div>

        <p v-if="!canWrite" class="mt-4 text-sm text-neutral-500">
          {{ t('payroll.health_notifications.read_only') }}
        </p>

        <p
          v-if="prepareBulkError"
          class="mt-4 rounded-lg border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
          role="alert"
          data-test="health-prepare-bulk-error"
        >
          {{ prepareBulkError }}
          <RouterLink v-if="bulkPayerFix" :to="bulkPayerFix.path" class="mt-2 block font-medium underline">
            {{ t(bulkPayerFix.actionKey) }}
          </RouterLink>
        </p>
        <div v-if="bulkAddressReview && canWrite" class="mt-2 flex flex-wrap gap-2">
          <button
            type="button"
            :class="btnFilledSm('warning')"
            :disabled="preparingBulk"
            data-test="health-prepare-bulk-confirm-address"
            @click="prepareBulk(bulkAddressReview.correction, true)"
          >
            {{ t('payroll.health_notifications.prepare_bulk.confirm_address_review') }}
          </button>
        </div>
        <div v-if="bulkCorrectionAvailable && canWrite" class="mt-2 flex flex-wrap gap-2">
          <button
            type="button"
            :class="btnFilledSm('warning')"
            class="whitespace-nowrap"
            :disabled="preparingBulk"
            data-test="health-prepare-bulk-correction"
            @click="prepareBulk(true)"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.edit" />
            </svg>
            {{ t('payroll.health_notifications.prepare_bulk.correction_x') }}
          </button>
        </div>

        <div
          v-if="preparedBulk"
          class="mt-4 rounded-lg border p-4"
          :class="preparedBulk.schema_validated
            ? 'border-success-500/30 bg-success-50'
            : 'border-warning-500/40 bg-warning-50'"
          data-test="health-prepare-bulk-result"
        >
          <h4
            class="text-sm font-semibold"
            :class="preparedBulk.schema_validated ? 'text-success-800' : 'text-warning-800'"
          >
            {{ preparedBulk.schema_validated
              ? t('payroll.health_notifications.prepare_bulk.valid')
              : t('payroll.health_notifications.prepare_bulk.blocked') }}
          </h4>
          <p class="mt-1 text-sm" :class="preparedBulk.schema_validated ? 'text-success-700' : 'text-warning-800'">
            {{ preparedBulk.schema_validated
              ? t('payroll.health_notifications.prepare_bulk.valid_hint', {
                insurer: preparedBulk.insurer_code,
                count: preparedBulk.changes_count,
                due: formatDate(preparedBulk.deadline.due_on),
              })
              : t('payroll.health_notifications.prepare_bulk.blocked_hint') }}
          </p>
          <p v-if="preparedBulk.requires_employer_street" class="mt-2 text-sm text-warning-800">
            {{ t('payroll.health_notifications.prepare_bulk.employer_street_required') }}
          </p>
          <dl class="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare_bulk.status') }}</dt>
              <dd class="mt-0.5 font-medium text-neutral-900">{{ submissionStatusLabel(preparedBulk.status) }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare_bulk.changes_count') }}</dt>
              <dd class="mt-0.5 font-medium text-neutral-900">{{ preparedBulk.changes_count }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare_bulk.due_on') }}</dt>
              <dd class="mt-0.5 font-medium text-neutral-900">
                {{ formatDate(preparedBulk.deadline.due_on) }}
              </dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('payroll.health_notifications.prepare_bulk.fingerprint') }}</dt>
              <dd class="mt-0.5 break-all font-mono text-[0.7rem] text-neutral-700">
                {{ preparedBulk.artifact_sha256.slice(0, 16) }}…
              </dd>
            </div>
          </dl>
          <p
            v-if="preparedBulk.official_form"
            class="mt-3 rounded-lg border border-neutral-300 bg-surface p-3 text-sm text-neutral-700"
            data-test="health-prepare-bulk-official-form"
          >
            <span class="font-medium text-neutral-900">
              {{ preparedBulk.official_form.used
                ? t('payroll.health_notifications.prepare_bulk.official_form_used')
                : t('payroll.health_notifications.prepare_bulk.official_form_own') }}
            </span>
            —
            {{ preparedBulk.official_form.used
              ? t('payroll.health_notifications.prepare_bulk.official_form_used_hint')
              : preparedBulk.official_form.reason }}
          </p>
          <p
            v-if="downloadBulkError"
            class="mt-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
            role="alert"
            data-test="health-prepare-bulk-download-error"
          >
            {{ downloadBulkError }}
          </p>
          <p
            v-if="isdsBulkError"
            class="mt-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
            role="alert"
            data-test="health-prepare-bulk-isds-error"
          >
            {{ isdsBulkError }}
          </p>
          <div
            v-if="isdsBulkResult"
            class="mt-3 rounded-lg border border-success-500/30 bg-success-50 p-3 text-sm text-success-800"
            data-test="health-prepare-bulk-isds-result"
          >
            <p class="font-semibold">
              {{ isdsBulkResult.created
                ? t('payroll.health_notifications.prepare.isds_ready')
                : t('payroll.health_notifications.prepare.isds_already_ready') }}
            </p>
            <p class="mt-1">
              {{ t('payroll.health_notifications.prepare.isds_recipient', {
                name: isdsBulkResult.recipient.name,
                id: isdsBulkResult.recipient.box_id,
              }) }}
            </p>
            <p v-if="isdsBulkMobileKeySent" class="mt-2 font-semibold">
              {{ t('databox.outbox.mobileKey.sent') }}
            </p>
            <IsdsSendMethods
              v-else-if="!isdsBulkResult.transport.automatic"
              class="mt-2 text-neutral-900"
              :outbox-id="isdsBulkResult.outbox_id"
              :environment="environment"
              :transport="isdsBulkResult.transport"
              :gateway-start="dataBoxApi.gatewayStartPayroll"
              @sent="bulkMobileKeySent"
            />
            <a
              v-if="!isdsBulkResult.transport.automatic && !isdsBulkMobileKeySent"
              :href="isdsBulkResult.outbox_url"
              class="mt-2 inline-flex font-semibold underline"
            >
              {{ t('payroll.health_notifications.prepare.open_outbox') }}
            </a>
          </div>
          <div
            v-if="isdsBulkGateway"
            class="mt-3 rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm text-primary-900"
            data-test="health-prepare-bulk-isds-gateway"
          >
            <p class="font-semibold">
              {{ t('payroll.health_notifications.prepare.gateway_title') }}
            </p>
            <p class="mt-1">{{ isdsBulkGateway.login_guidance }}</p>
            <p class="mt-2 text-xs">
              {{ t('payroll.health_notifications.prepare.gateway_credentials') }}
            </p>
            <button
              type="button"
              :class="[btnFilledSm('primary'), 'mt-3']"
              data-test="health-prepare-bulk-isds-continue"
              @click="continueIsdsBulkGateway"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.send" />
              </svg>
              {{ t('payroll.health_notifications.prepare.gateway_continue') }}
            </button>
          </div>
          <p
            v-if="preparedBulk.schema_validated && !canQueueBulkIsds && !isdsBulkBusy && !isdsBulkResult"
            class="mt-3 text-xs text-neutral-600"
            data-test="health-prepare-bulk-isds-unavailable"
          >
            {{ t('payroll.health_notifications.prepare.isds_unavailable') }}
          </p>
          <div class="mt-3 flex flex-wrap gap-2">
            <button
              type="button"
              :class="btnOutlineSm('neutral')"
              :disabled="downloadingBulk"
              data-test="health-prepare-bulk-download"
              @click="downloadBulk('xml')"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.download" />
              </svg>
              {{ downloadingBulk
                ? t('payroll.health_notifications.prepare_bulk.downloading')
                : t('payroll.health_notifications.prepare_bulk.download') }}
            </button>
            <button
              v-if="preparedBulk.pdf_artifact_id"
              type="button"
              :class="btnOutlineSm('neutral')"
              :disabled="downloadingBulk"
              data-test="health-prepare-bulk-download-pdf"
              @click="downloadBulk('pdf')"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.download" />
              </svg>
              {{ t('payroll.health_notifications.prepare_bulk.download_pdf') }}
            </button>
            <button
              type="button"
              :class="btnFilledSm('primary')"
              :disabled="!canQueueBulkIsds"
              data-test="health-prepare-bulk-isds"
              @click="enqueueBulkIsds"
            >
              <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.send" />
              </svg>
              {{ isdsBulkBusy
                ? t('payroll.health_notifications.prepare.isds_preparing')
                : t('payroll.health_notifications.prepare.isds_action') }}
            </button>
          </div>
        </div>
      </section>
      </div>
    </details>
    <ProductionSendConfirmDialog
      v-if="sendConfirmRequest"
      :message="sendConfirmRequest.message"
      @confirm="settleSendConfirm(true)"
      @cancel="settleSendConfirm(false)"
    />
  </section>
</template>
