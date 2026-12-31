<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { promptDialog } from '@/composables/useConfirmDialog'
import { useMediaQuery } from '@vueuse/core'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { HEALTH_INSURERS } from '@/utils/healthInsurers'
import { dataBoxApi, type MobileKeyBatchItemResult } from '@/api/dataBox'
import {
  payrollHealthNotificationApi,
  type HealthIsdsEnqueueResult,
  type HealthIsdsTarget,
  type HealthPreparedOverview,
} from '@/api/payrollHealthNotifications'
import {
  payrollApi,
  type PayrollHealthPaymentOverview,
  type PayrollJmhzPreparationGate,
  type PayrollJmhzPvpojOffice,
  type PayrollJmhzPvpojPreview,
  type PayrollRegzelEnvironment,
  type PayrollRun,
  type PayrollSubmissionAgendaGroup,
  type PayrollSubmissionDeadlinePhase,
  type PayrollSubmissionDetail,
  type PayrollSubmissionOverviewItem,
} from '@/api/payroll'
import DateInput from '@/components/ui/DateInput.vue'
import PayrollSubmissionSubject from '@/components/payroll/PayrollSubmissionSubject.vue'
import PayrollSubmissionManualAcceptance from '@/components/payroll/PayrollSubmissionManualAcceptance.vue'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { navigateFullPage } from '@/workspace/fullPageNavigation'
import EnvironmentSwitch from '@/components/ui/EnvironmentSwitch.vue'
import { useSubmissionEnvironment } from '@/composables/useSubmissionEnvironment'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import IsdsSendMethods from '@/components/submission/IsdsSendMethods.vue'
import IsdsBatchSendMethods from '@/components/submission/IsdsBatchSendMethods.vue'
import PayrollJmhzOrdinaryEvidencePanel from './PayrollJmhzOrdinaryEvidencePanel.vue'
import PayrollJmhzXmlDryRunPanel from './PayrollJmhzXmlDryRunPanel.vue'
import PayrollJmhzDispatchPanel from './PayrollJmhzDispatchPanel.vue'
import { btnFilledSm, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
// Formátování je sdílené (useFormat) — místní kopie se rozcházely v locale i tvaru.
import { formatDate, formatDateTime, formatPeriod, formatUtcDate } from '@/composables/useFormat'
import { payrollWorkingPeriod } from './payrollComponentsUi'
import { healthOverviewRemediation } from './payrollRemediation'
import ColumnPicker from '@/components/ui/ColumnPicker.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useTablePrefs, type ColumnDef } from '@/composables/useTablePrefs'
import { usePayrollLabels } from '@/composables/usePayrollLabels'
import ProductionSendConfirmDialog from '@/components/payroll/ProductionSendConfirmDialog.vue'
import { useProductionSendConfirm } from '@/composables/useProductionSendConfirm'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { healthPaymentStatus, localToday } from './healthPaymentStatus'

/*
 * `mode` je zároveň `agenda_group` pro server. Skupina `other` je záchytná:
 * `agenda_code` povinnosti je volný text, takže se do přehledu může dostat
 * kód, který katalog agend nezná. Panel pro ni ukáže jen holou tabulku —
 * nástavby (náhledy JMHZ, přehledy plateb ZP) patří konkrétní agendě.
 */
const props = defineProps<{
  mode: PayrollSubmissionAgendaGroup
  submissionId?: number | null
  focusOrdinaryEvidence?: boolean
  embedded?: boolean
}>()
const emit = defineEmits<{ 'close-submission': [] }>()

const { locale, t } = useI18n()
const {
  artifactKindLabel,
  issueSeverityLabel,
  submissionAgendaLabel,
  submissionChannelLabel,
  submissionIssueMessage,
  submissionIssueRemediation,
  submissionKindLabel,
  submissionStatusLabel,
  validationStageLabel,
  verificationStatusLabel,
} = usePayrollLabels()
const {
  request: sendConfirmRequest,
  confirmProductionSend,
  settle: settleSendConfirm,
} = useProductionSendConfirm()
const loading = ref(true)
const error = ref('')
const healthError = ref('')
// Proklik k chybě přípravy přehledu ZP (číslo plátce, platební účet pojišťovny).
const healthErrorCode = ref<string | null>(null)
const healthErrorRemediation = computed(() =>
  healthError.value === '' ? null : healthOverviewRemediation(healthErrorCode.value))

/**
 * Nadpis karty je název pojišťovny, ne její kód — „111" účetní s pojišťovnou
 * nespojí. Kód se nezahazuje, přesouvá se na řádek pod nadpis: pod ním se
 * pojišťovna eviduje v platebních účtech institucí. Kód, který číselník nezná,
 * zůstane v nadpisu holý, ať je vidět, že je něco špatně.
 */
function healthInsurerTitle(code: string): string {
  const insurer = HEALTH_INSURERS.find(candidate => candidate.code === code)

  return insurer?.name ?? t('payroll.submissions.overview.health_insurer', { code })
}
// Záložka ZP předává sdílené období; jinde si panel drží vlastní.
const period = defineModel<string>('period', { default: () => payrollWorkingPeriod() })
const environment = defineModel<PayrollRegzelEnvironment>('environment', {
  default: 'production',
})
const { testAllowed: submissionTestAllowed } = useSubmissionEnvironment(environment)
const auth = useAuthStore()
const supplier = useSupplierStore()
const canWriteSubmissions = computed(() => auth.canWrite('payroll.submissions'))
// Server filtruje podle `agenda_group`, takže `items` je rovnou to, co panel
// ukazuje — žádné doufiltrovávání na klientovi.
const items = ref<PayrollSubmissionOverviewItem[]>([])
const pageSize = 50
const total = ref(0)
const offset = ref(0)
const currentPage = computed(() => Math.floor(offset.value / pageSize) + 1)
const EMPTY_DEADLINE_SUMMARY: Record<PayrollSubmissionDeadlinePhase, number> = {
  not_open: 0,
  open: 0,
  due_soon: 0,
  due_today: 0,
  overdue: 0,
  awaiting_result: 0,
  fulfilled: 0,
  action_required: 0,
  cancelled: 0,
}
const deadlineSummary = ref<Record<PayrollSubmissionDeadlinePhase, number>>({
  ...EMPTY_DEADLINE_SUMMARY,
})
/** Povinnosti období, které ještě nemají řádek v evidenci (měsíční přehled je hlásí „Nepřipraveno"). */
const unpreparedSummary = ref<Record<PayrollSubmissionDeadlinePhase, number>>({
  ...EMPTY_DEADLINE_SUMMARY,
})
/** Proč hlášení JMHZ za zvolené období teď nejde zmrazit ani odeslat (ze serveru). */
const jmhzPreparationGate = ref<PayrollJmhzPreparationGate | null>(null)
const healthOverviews = ref<PayrollHealthPaymentOverview[]>([])
const jmhzPreviews = ref<PayrollJmhzPvpojPreview[]>([])
const jmhzApprovedRuns = ref<PayrollRun[]>([])
const downloadingHealthKey = ref<string | null>(null)
const sendingHealthKey = ref<string | null>(null)
/** Naposled zařazený výsledek pro kartu — určuje, jakou akci (brána/mobilní klíč/ručně) karta nabídne. */
const healthQueuedByKey = ref<Record<string, HealthIsdsEnqueueResult>>({})
const healthMobileKeySentKey = ref<string | null>(null)
/**
 * Hromadné odeslání: vybrané přehledy se zařadí do fronty datové schránky
 * a odešlou jedním přihlášením zvoleným způsobem (`IsdsBatchSendMethods`) —
 * stejný výběr jako u jedné karty, jen brána schvaluje každý koncept zvlášť.
 */
const selectedHealthKeys = ref<Set<string>>(new Set())
const healthBatchBusy = ref(false)
const healthBatchError = ref('')
const healthBatchQueuedIds = ref<number[]>([])
const healthBatchNeedsReview = ref(false)
let healthScopeVersion = 0
const healthBatchTransport = ref<HealthIsdsEnqueueResult['transport'] | null>(null)
const healthBatchSentResults = ref<MobileKeyBatchItemResult[] | null>(null)
const downloadingJmhzKey = ref<string | null>(null)
const jmhzError = ref('')
/**
 * Registrace u OSSZ, za které přehled sestavit NELZE. Držíme je zvlášť
 * a adresně: dokud se všechny chyby slévaly do jednoho banneru, uživatel se
 * nedozvěděl, KTERÉ účtárně chybí variabilní symbol — a ani to, že ostatní
 * přehledy jsou v pořádku.
 */
const jmhzBlockedOffices = ref<Array<{
  key: string
  runId: number
  revisionId: number
  office: PayrollJmhzPvpojOffice
  message: string
}>>([])
const detail = ref<PayrollSubmissionDetail | null>(null)
const detailPanel = ref<HTMLElement | null>(null)
const detailLoadingId = ref<number | null>(null)
const detailError = ref('')
/* Detail se kreslí u svého řádku, takže je potřeba vědět, který to je. */
const expandedId = ref<number | null>(null)
/* Úkoly pojišťoven ukazuje přehled měsíce a karty nad seznamem, evidence podání je proto sbalená. */
const listOpen = ref(false)
function onListToggle(event: Event) {
  if (event.target === event.currentTarget) listOpen.value = (event.currentTarget as HTMLDetailsElement).open
}
watch(expandedId, id => { if (id !== null) listOpen.value = true })
const downloadingArtifactId = ref<number | null>(null)
const artifactDownloadError = ref('')

const COLUMNS: ColumnDef[] = [
  { key: 'agenda', labelKey: 'payroll.submissions.overview.agenda', required: true },
  { key: 'subject', labelKey: 'payroll.submissions.overview.subject' },
  { key: 'due_on', labelKey: 'payroll.submissions.overview.due_on' },
  { key: 'channel', labelKey: 'payroll.submissions.overview.channel_label' },
  { key: 'status', labelKey: 'payroll.submissions.overview.status_label' },
  { key: 'actions', labelKey: 'common.actions', required: true },
]
const tbl = useTablePrefs('payroll-submission-overview', COLUMNS)
const detailColspan = computed(() => COLUMNS.filter(column => tbl.isVisible(column.key)).length)
/*
 * Detail patří pod rozkliknutý řádek, ne za celou stránkovanou tabulku — u řádku
 * uprostřed seznamu by se otevřel pod ohybem stránky. Panel je jeden, takže se
 * přenáší do hostitele toho rozvržení, které je právě vidět: v tabulce
 * rozbalovací řádek, na mobilu vnitřek karty. Práh 768 px = Tailwind `md`.
 */
const desktopLayout = useMediaQuery('(min-width: 768px)')
const desktopDetailHost = ref<HTMLElement[]>([])
const mobileDetailHost = ref<HTMLElement[]>([])
const detailHost = computed<HTMLElement | null>(
  () => (desktopLayout.value ? desktopDetailHost.value[0] : mobileDetailHost.value[0]) ?? null,
)

/*
 * Karty stojí na serverovém `deadline_summary`, ne na načtené stránce — souhrn
 * platí za celé období a (díky `agenda_group`) právě za agendu tohohle panelu.
 */
const counts = computed(() => {
  const phases = deadlineSummary.value
  const unprepared = unpreparedSummary.value
  // Nepřipravená povinnost (bez řádku v evidenci) je taky povinnost období.
  // Bez ní souhrn ukazoval „Celkem 0", zatímco řádek nad ním hlásil měsíc
  // jako „Nepřipraveno".
  const unpreparedOpen = unprepared.not_open + unprepared.open + unprepared.due_soon + unprepared.due_today
  const unpreparedAttention = unprepared.overdue + unprepared.action_required
  return {
    total: total.value + unpreparedOpen + unpreparedAttention,
    open: phases.not_open + phases.open + phases.due_soon + phases.due_today + unpreparedOpen,
    submitted: phases.awaiting_result,
    fulfilled: phases.fulfilled,
    attention: phases.overdue + phases.action_required + unpreparedAttention,
  }
})

// Souhrn po termínu platí za celé období, stránka nese jen 50 řádků.
function unpreparedOverdue(item: PayrollSubmissionOverviewItem): boolean {
  return item.latest_submission === null
    && (item.deadline?.is_overdue === true || item.deadline?.phase === 'overdue')
}

const unpreparedOverdueCount = computed(() => {
  const onPage = items.value.filter(unpreparedOverdue).length
  return onPage === 0 ? 0 : Math.max(deadlineSummary.value.overdue, onPage)
})

function statusClass(status: string): string {
  if (status === 'fulfilled') return 'bg-success-50 text-success-700'
  if (status === 'submitted') return 'bg-primary-50 text-primary-700'
  if (['overdue', 'manual_review'].includes(status)) {
    return 'bg-warning-50 text-warning-700'
  }
  if (status === 'cancelled') return 'bg-neutral-100 text-neutral-600'
  return 'bg-payroll-50 text-payroll-700'
}

function deadlineClass(item: PayrollSubmissionOverviewItem): string {
  if (item.deadline.phase === 'fulfilled') return 'bg-success-50 text-success-700'
  if (item.deadline.phase === 'cancelled') return 'bg-neutral-100 text-neutral-600'
  if (['overdue', 'action_required'].includes(item.deadline.phase)) {
    return 'bg-danger-50 text-danger-700'
  }
  if (item.deadline.phase === 'due_today') return 'bg-warning-50 text-warning-700'
  if (item.deadline.phase === 'due_soon') return 'bg-payroll-50 text-payroll-700'
  if (item.deadline.phase === 'awaiting_result') return 'bg-primary-50 text-primary-700'
  return 'bg-neutral-100 text-neutral-700'
}

function deadlineLabel(item: PayrollSubmissionOverviewItem): string {
  return t(
    `payroll.submissions.overview.deadline_phase.${item.deadline.phase}`,
    { count: Math.abs(item.deadline.days_to_due) },
    Math.abs(item.deadline.days_to_due),
  )
}

const settlingId = ref<number | null>(null)
const settleError = ref('')

/**
 * Řádek čeká na výsledek, který NIKDY nepřijde.
 *
 * Zdravotní pojišťovna na přehled o platbě pojistného neodpovídá ničím, co by
 * šlo strojově přečíst. Štítek „Čeká na výsledek podání" je tedy sám o sobě
 * pravdivý jen napůl — a bez téhle věty pod ním účetní hledá odpověď, která
 * nikde není.
 */
function awaitsMissingResult(item: PayrollSubmissionOverviewItem): boolean {
  return item.settlement?.authority_reports_result === false
    && item.deadline.phase === 'awaiting_result'
}

/**
 * Účetní potvrdí, že je povinnost vyřízená. Poznámka je povinná a jde do
 * historie, aby bylo později poznat, že měsíc uzavřel člověk a o co se opřel.
 *
 * Posílá se verze POVINNOSTI (`item.row_version`): mění se ona, ne stav
 * podání. To zůstane „odesláno", protože úřad se nevyjádřil.
 */
async function settle(item: PayrollSubmissionOverviewItem) {
  const latest = item.latest_submission
  if (!latest || settlingId.value !== null) return

  const note = await promptDialog({
    title: t('payroll.submissions.overview.settle_action'),
    message: t('payroll.submissions.overview.settle_prompt'),
    inputLabel: t('payroll.submissions.overview.settle_note'),
    inputValue: t('payroll.submissions.overview.settle_prompt_default'),
    confirmLabel: t('payroll.submissions.overview.settle_action'),
  })
  if (note === null || settlingId.value !== null) return

  settlingId.value = item.id
  settleError.value = ''
  try {
    await payrollApi.settleSubmission(
      environment.value,
      latest.id,
      item.row_version,
      note.trim(),
    )
    await load()
  } catch (e) {
    settleError.value = apiErrorMessage(
      e,
      t('payroll.submissions.overview.settle_failed'),
    )
  } finally {
    settlingId.value = null
  }
}

/**
 * Účetní podala hlášení na portálu úřadu (typicky ČSSZ) a dává to vědět.
 *
 * Odlišené od „uzavřít povinnost" schválně: běžné uzavření je pro agendy, kde
 * úřad výsledek NEPOSÍLÁ. Tady ho posílá, jenom na podání, které aplikace nikdy
 * neodeslala, nemá kam. V historii proto zůstane výslovně „podáno mimo
 * aplikaci" i s dnem podání, ať z přehledu nejde usoudit, že odeslala aplikace.
 */
const externalFilingItem = ref<PayrollSubmissionOverviewItem | null>(null)
const externalFiledOn = ref('')
const externalNote = ref('')
const externalSaving = ref(false)
const externalError = ref('')

function openExternalFiling(item: PayrollSubmissionOverviewItem) {
  externalFilingItem.value = item
  externalFiledOn.value = new Date().toISOString().slice(0, 10)
  externalNote.value = ''
  externalError.value = ''
}

function closeExternalFiling() {
  externalFilingItem.value = null
  externalError.value = ''
}

async function confirmExternalFiling() {
  const item = externalFilingItem.value
  const latest = item?.latest_submission
  if (!item || !latest || externalSaving.value) return
  if (externalNote.value.trim() === '' || externalFiledOn.value === '') return

  externalSaving.value = true
  externalError.value = ''
  try {
    await payrollApi.markSubmissionFiledExternally(
      environment.value,
      latest.id,
      item.row_version,
      externalFiledOn.value,
      externalNote.value.trim(),
    )
    closeExternalFiling()
    await load()
  } catch (e) {
    externalError.value = apiErrorMessage(
      e,
      t('payroll.submissions.overview.external_failed'),
    )
  } finally {
    externalSaving.value = false
  }
}

function formatMinor(value: number): string {
  return new Intl.NumberFormat(locale.value === 'en' ? 'en-US' : 'cs-CZ', {
    style: 'currency',
    currency: 'CZK',
    maximumFractionDigits: 2,
  }).format(value / 100)
}

function formatCzk(value: number): string {
  return new Intl.NumberFormat(locale.value === 'en' ? 'en-US' : 'cs-CZ', {
    style: 'currency',
    currency: 'CZK',
    maximumFractionDigits: 0,
  }).format(value)
}

function healthOverviewKey(overview: PayrollHealthPaymentOverview): string {
  return `${overview.revision_id}:${overview.insurer.code}`
}

/**
 * Povinnost PPZ ke kartě pojišťovny (stejný předmět jako u přípravy:
 * `payroll_run:{běh}:{pojišťovna}`). Když už je podaná, karta nenabízí
 * „Podat datovkou" znovu — druhé podání by u pojišťovny založilo duplicitu.
 */
function healthFiling(overview: PayrollHealthPaymentOverview): { fulfilled: boolean; submittedAt: string | null } | null {
  const subject = `payroll_run:${overview.run_id}:${overview.insurer.code}`
  const item = items.value.find(candidate =>
    candidate.agenda_code === 'PPZ_2026' && candidate.subject_reference === subject,
  )
  if (!item) return null
  const latest = item.latest_submission
  const sent = latest !== null
    && ['submitted', 'processing', 'accepted', 'partially_accepted'].includes(latest.status)
  if (item.status !== 'fulfilled' && !sent) return null
  return { fulfilled: item.status === 'fulfilled', submittedAt: latest?.submitted_at ?? null }
}

const today = localToday()

function readableBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} kB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

async function openDetail(item: PayrollSubmissionOverviewItem) {
  if (!item.latest_submission || detailLoadingId.value !== null) return
  if (expandedId.value === item.id) {
    closeDetail(true)
    return
  }
  await openSubmission(item.latest_submission.id, item.id)
}

async function openSubmission(submissionId: number, obligationId: number | null = null) {
  detailError.value = ''
  artifactDownloadError.value = ''
  expandedId.value = obligationId
  detail.value = null
  detailLoadingId.value = submissionId
  try {
    detail.value = await payrollApi.submissionDetail(submissionId)
    expandedId.value = detail.value.submission.obligation_id
    if (obligationId === null) {
      await nextTick()
      detailPanel.value?.scrollIntoView?.({ block: 'start' })
    }
  } catch (exception) {
    detail.value = null
    detailError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.detail_load_failed'),
    )
  } finally {
    detailLoadingId.value = null
  }
}

/** Detail podání po ručním přijetí: přenačte se seznam i otevřený detail. */
async function afterManualAcceptance(item: PayrollSubmissionOverviewItem | undefined) {
  await load()
  if (item && expandedId.value !== item.id) await openDetail(item)
}

function closeDetail(clearRequest = false) {
  if (clearRequest) emit('close-submission')
  expandedId.value = null
  detail.value = null
  detailError.value = ''
  artifactDownloadError.value = ''
}

async function downloadArtifact(
  artifact: PayrollSubmissionDetail['artifacts'][number],
) {
  if (!detail.value || downloadingArtifactId.value !== null) return
  artifactDownloadError.value = ''
  downloadingArtifactId.value = artifact.id
  try {
    await payrollApi.downloadSubmissionArtifact(
      detail.value.submission.id,
      artifact,
    )
  } catch (exception) {
    artifactDownloadError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.artifact_download_failed'),
    )
  } finally {
    downloadingArtifactId.value = null
  }
}

async function loadHealthOverviews() {
  const version = healthScopeVersion
  healthOverviews.value = []
  healthError.value = ''
  healthErrorCode.value = null
  if (props.mode !== 'health') return
  try {
    const runs = await payrollApi.runs(period.value)
    if (version !== healthScopeVersion) return
    const approved = runs.filter(run =>
      run.revision_status === 'approved' && run.revision_id !== null,
    )
    const responses = await Promise.all(approved.map(run =>
      payrollApi.healthPaymentOverviews(run.revision_id!),
    ))
    if (version !== healthScopeVersion) return
    healthOverviews.value = responses.flatMap(response => response.items)
    // Nesestavitelná pojišťovna nezastaví výpis ostatních, jen se ohlásí.
    healthError.value = responses
      .flatMap(response => response.failures ?? [])
      .map(failure => t('payroll.submissions.overview.health_insurer_failed', {
        insurer: failure.insurer_code,
        message: failure.message,
      }))
      .join(' ')
  } catch (exception) {
    if (version !== healthScopeVersion) return
    healthError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.health_load_failed'),
    )
  }
}

/**
 * Přehled o výši pojistného se podává ZA REGISTRACI u OSSZ, ne za mzdový běh.
 * Revize přes víc mzdových účtáren proto dá víc přehledů a každý se musí
 * vyžádat se svou účtárnou.
 */
async function loadJmhzPreviews() {
  jmhzPreviews.value = []
  jmhzBlockedOffices.value = []
  jmhzApprovedRuns.value = []
  jmhzError.value = ''
  if (props.mode !== 'jmhz') return
  try {
    const runs = await payrollApi.runs(period.value)
    const approved = runs.filter(run =>
      run.revision_status === 'approved' && run.revision_id !== null,
    )
    jmhzApprovedRuns.value = approved
    const officeLists = await Promise.allSettled(approved.map(run =>
      payrollApi.jmhzPvpojOffices(run.revision_id!),
    ))
    const wanted: Array<{ run: PayrollRun; office: PayrollJmhzPvpojOffice }> = []
    officeLists.forEach((response, index) => {
      const run = approved[index]!
      if (response.status === 'rejected') {
        jmhzError.value = apiErrorMessage(
          response.reason,
          t('payroll.submissions.overview.jmhz_load_failed'),
        )
        return
      }
      response.value.forEach(office => {
        if (office.submittable) {
          wanted.push({ run, office })
          return
        }
        jmhzBlockedOffices.value.push({
          key: `${run.revision_id}-${office.office_id}`,
          runId: run.id,
          revisionId: run.revision_id!,
          office,
          message: t(
            'payroll.submissions.overview.jmhz_office_variable_symbol_missing',
          ),
        })
      })
    })
    const responses = await Promise.allSettled(wanted.map(entry =>
      payrollApi.jmhzPvpojPreview(entry.run.revision_id!, entry.office.office_id),
    ))
    responses.forEach((response, index) => {
      const entry = wanted[index]!
      if (response.status === 'fulfilled') {
        jmhzPreviews.value.push(response.value)
        return
      }
      jmhzBlockedOffices.value.push({
        key: `${entry.run.revision_id}-${entry.office.office_id}`,
        runId: entry.run.id,
        revisionId: entry.run.revision_id!,
        office: entry.office,
        message: apiErrorMessage(
          response.reason,
          t('payroll.submissions.overview.jmhz_load_failed'),
        ),
      })
    })
  } catch (exception) {
    jmhzError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.jmhz_load_failed'),
    )
  }
}

function jmhzPreviewBase(preview: PayrollJmhzPvpojPreview): number {
  const contributions = preview.pvpoj.pojistne
  return (contributions.zakladZamestnavateleA ?? 0)
    + (contributions.zakladZamestnavateleB ?? 0)
    + (contributions.zakladZamestnavateleC ?? 0)
}

function jmhzPreviewKey(preview: PayrollJmhzPvpojPreview): string {
  return `${preview.revision_id}-${preview.office.office_id}`
}

async function downloadJmhz(preview: PayrollJmhzPvpojPreview) {
  jmhzError.value = ''
  downloadingJmhzKey.value = jmhzPreviewKey(preview)
  try {
    await payrollApi.downloadJmhzPvpojPreview(preview)
  } catch (exception) {
    jmhzError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.jmhz_download_failed'),
    )
  } finally {
    downloadingJmhzKey.value = null
  }
}

function healthErrorCodeOf(exception: unknown): string | null {
  const code = (exception as { response?: { data?: { error?: { code?: unknown } } } })?.response?.data?.error?.code
  return typeof code === 'string' ? code : null
}

function healthTarget(overview: PayrollHealthPaymentOverview): HealthIsdsTarget {
  return {
    supplier_id: supplier.currentSupplierId,
    environment: environment.value,
    agenda_code: 'PPZ_2026',
    period: overview.period,
    revision_id: overview.revision_id,
  }
}

async function prepareHealth(overview: PayrollHealthPaymentOverview, target: HealthIsdsTarget): Promise<HealthPreparedOverview> {
  const result = await payrollHealthNotificationApi.preparePaymentOverview(
    overview.revision_id,
    overview.insurer.code,
    target.environment,
  )
  if (result.supplier_id !== target.supplier_id || result.environment !== target.environment
    || result.agenda_code !== target.agenda_code || result.period !== target.period
    || result.revision_id !== target.revision_id || result.insurer_code !== overview.insurer.code) {
    throw new Error(t('payroll.health_notifications.prepare.scope_mismatch'))
  }
  return result
}

async function officialHealthArtifacts(prepared: HealthPreparedOverview) {
  const format = prepared.attachment_format ?? prepared.dispatch.channel.isds_attachment_format
  const detail = await payrollApi.submissionDetail(prepared.submission_id)
  const pick = (artifactId: number | undefined, mimeType: string) => {
    const artifact = (artifactId !== undefined
      ? detail.artifacts.find(candidate => candidate.id === artifactId)
      : undefined)
      ?? detail.artifacts.find(candidate => candidate.mime_type === mimeType)
    if (!artifact) throw new Error('health_submission_artifact_missing')
    return artifact
  }
  return [
    ...(format === 'text_pdf' || format === 'text_pdf_and_xml' ? [pick(prepared.pdf_artifact_id, 'application/pdf')] : []),
    ...(format !== 'text_pdf' ? [pick(prepared.artifact_id, 'application/xml')] : []),
  ]
}

async function downloadHealth(overview: PayrollHealthPaymentOverview) {
  const version = healthScopeVersion
  healthError.value = ''
  healthErrorCode.value = null
  healthBatchError.value = ''
  downloadingHealthKey.value = healthOverviewKey(overview)
  try {
    const prepared = await prepareHealth(overview, healthTarget(overview))
    if (version !== healthScopeVersion) return
    const artifacts = await officialHealthArtifacts(prepared)
    for (const artifact of artifacts) {
      if (version !== healthScopeVersion) return
      await payrollApi.downloadSubmissionArtifact(prepared.submission_id, artifact)
    }
  } catch (exception) {
    if (version !== healthScopeVersion) return
    healthError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.health_download_failed'),
    )
    healthErrorCode.value = healthErrorCodeOf(exception)
  } finally {
    if (version === healthScopeVersion) downloadingHealthKey.value = null
  }
}

async function sendHealthViaDataBox(overview: PayrollHealthPaymentOverview) {
  if (sendingHealthKey.value !== null || healthBatchBusy.value) return
  const version = healthScopeVersion
  const target = healthTarget(overview)
  const isCurrent = () => version === healthScopeVersion && healthOverviews.value.includes(overview)
  if (target.environment !== 'production' || overview.supplier_id !== target.supplier_id) return
  const confirmed = await confirmProductionSend(
    target.environment,
    t('payroll.production_send.health_overview', { insurer: overview.insurer.code, period: formatPeriod(target.period) }),
  )
  if (!confirmed || !isCurrent()) return
  // Jednotlivé a dávkové odeslání jsou dvě větve téhož; kdyby si každá držela
  // vlastní hlášku, zůstaly by na stránce viset dvě identické červené lišty.
  healthError.value = ''
  healthErrorCode.value = null
  healthBatchError.value = ''
  const key = healthOverviewKey(overview)
  sendingHealthKey.value = key
  healthMobileKeySentKey.value = null
  try {
    const prepared = await prepareHealth(overview, target)
    if (!isCurrent()) return
    if (!prepared.schema_validated || prepared.status !== 'ready') {
      throw new Error('health_submission_not_ready')
    }
    const queued = await payrollHealthNotificationApi.enqueuePaymentOverviewIsds(
      prepared.submission_id,
      prepared.insurer_code,
      target,
    )
    if (!isCurrent()) return
    if (queued.transport.automatic && !queued.attachment.review_required) {
      const gateway = await dataBoxApi.gatewayStartPayroll(queued.outbox_id)
      if (isCurrent()) navigateFullPage(gateway.redirect_url)
      return
    }
    // Způsoby odeslání se nabídnou rovnou tady, ne jen přesměrováním do fronty,
    // kde by účetní musela hledat, co dál.
    healthQueuedByKey.value = { ...healthQueuedByKey.value, [key]: queued }
  } catch (exception) {
    if (!isCurrent()) return
    healthError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.health_send_failed'),
    )
    healthErrorCode.value = healthErrorCodeOf(exception)
  } finally {
    if (version === healthScopeVersion) sendingHealthKey.value = null
  }
}

function healthMobileKeySent(overview: PayrollHealthPaymentOverview, dispatched: boolean) {
  if (dispatched) healthMobileKeySentKey.value = healthOverviewKey(overview)
}

function toggleHealthSelection(overview: PayrollHealthPaymentOverview) {
  const key = healthOverviewKey(overview)
  const next = new Set(selectedHealthKeys.value)
  if (next.has(key)) next.delete(key)
  else next.add(key)
  selectedHealthKeys.value = next
}

/**
 * Zařadí do fronty všechny vybrané přehledy a nabídne jejich odeslání jedním
 * přihlášením (viz komentář u `selectedHealthKeys`).
 */
async function sendSelectedHealthViaDataBox() {
  if (environment.value !== 'production' || sendingHealthKey.value !== null || healthBatchBusy.value) return
  const version = healthScopeVersion
  const selected = healthOverviews.value.filter(overview =>
    selectedHealthKeys.value.has(healthOverviewKey(overview)),
  )
  if (selected.length === 0 || selected.some(overview => overview.supplier_id !== supplier.currentSupplierId)) return
  const isCurrent = () => version === healthScopeVersion
    && selected.length === selectedHealthKeys.value.size
    && selected.every(overview => healthOverviews.value.includes(overview) && selectedHealthKeys.value.has(healthOverviewKey(overview)))
  const confirmed = await confirmProductionSend(
    environment.value,
    t('payroll.production_send.health_batch', { count: selected.length }),
  )
  if (!confirmed || !isCurrent()) return
  healthBatchError.value = ''
  healthError.value = ''
  healthErrorCode.value = null
  healthBatchQueuedIds.value = []
  healthBatchNeedsReview.value = false
  healthBatchTransport.value = null
  healthBatchSentResults.value = null
  healthBatchBusy.value = true
  try {
    const queued: HealthIsdsEnqueueResult[] = []
    for (const overview of selected) {
      if (!isCurrent()) return
      const target = healthTarget(overview)
      const prepared = await prepareHealth(overview, target)
      if (!isCurrent()) return
      if (!prepared.schema_validated || prepared.status !== 'ready') continue
      queued.push(await payrollHealthNotificationApi.enqueuePaymentOverviewIsds(
        prepared.submission_id,
        prepared.insurer_code,
        target,
      ))
    }
    if (!isCurrent()) return
    if (queued.length === 0) {
      throw new Error('health_batch_nothing_ready')
    }
    healthBatchNeedsReview.value = queued.some(item => item.attachment.review_required)
    healthBatchTransport.value = queued[0]!.transport
    healthBatchQueuedIds.value = queued.map(item => item.outbox_id)
  } catch (exception) {
    if (!isCurrent()) return
    healthBatchError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.health_send_failed'),
    )
  } finally {
    if (version === healthScopeVersion) healthBatchBusy.value = false
  }
}

function healthBatchSent(results: MobileKeyBatchItemResult[]) {
  healthBatchSentResults.value = results
  healthBatchQueuedIds.value = []
  selectedHealthKeys.value = new Set()
}

/*
 * Kostra se ukazuje jen při PRVNÍM načtení. Při přepnutí prostředí nebo
 * měsíce zůstává obsah stát (zašedlý), jinak se stránka na okamžik zkrátí
 * na výšku kostry a prohlížeč uživatele odscrolluje nahoru (Q8-49).
 */
const loadedOnce = ref(false)

async function load() {
  const version = healthScopeVersion
  loading.value = true
  error.value = ''
  closeDetail()
  try {
    const response = await payrollApi.submissionOverview(
      environment.value,
      period.value,
      { agenda_group: props.mode, limit: pageSize, offset: offset.value },
    )
    if (version !== healthScopeVersion) return
    items.value = response.items
    total.value = response.total
    deadlineSummary.value = response.deadline_summary
    unpreparedSummary.value = { ...EMPTY_DEADLINE_SUMMARY, ...(response.unprepared_deadline_summary ?? {}) }
    jmhzPreparationGate.value = response.jmhz_preparation_gate ?? null
    await Promise.all([
      loadHealthOverviews(),
      loadJmhzPreviews(),
    ])
  } catch (exception) {
    if (version !== healthScopeVersion) return
    items.value = []
    total.value = 0
    deadlineSummary.value = { ...EMPTY_DEADLINE_SUMMARY }
    unpreparedSummary.value = { ...EMPTY_DEADLINE_SUMMARY }
    jmhzPreparationGate.value = null
    healthOverviews.value = []
    jmhzPreviews.value = []
    jmhzApprovedRuns.value = []
    error.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.load_failed'),
    )
  } finally {
    if (version === healthScopeVersion) {
      loading.value = false
      loadedOnce.value = true
    }
  }
  if (version === healthScopeVersion && props.submissionId) await openSubmission(props.submissionId)
}

function goToPage(nextPage: number) {
  offset.value = Math.max(0, (nextPage - 1) * pageSize)
  void load()
}

// Změna filtru mění obsah seznamu, takže stránka musí zpět na začátek.
const overviewScope = [environment, period, () => props.mode, () => supplier.currentSupplierId] as const
watch(overviewScope, () => {
  healthScopeVersion++
  healthOverviews.value = []
  selectedHealthKeys.value = new Set()
  sendingHealthKey.value = null
  downloadingHealthKey.value = null
  healthQueuedByKey.value = {}
  healthMobileKeySentKey.value = null
  healthBatchBusy.value = false
  healthBatchQueuedIds.value = []
  healthBatchNeedsReview.value = false
  healthBatchTransport.value = null
  healthBatchSentResults.value = null
  healthBatchError.value = ''
}, { flush: 'sync' })
watch(overviewScope, () => {
  offset.value = 0
  void load()
})
watch(() => props.submissionId, id => {
  if (id && !loading.value) void openSubmission(id)
})
onBeforeUnmount(() => {
  healthScopeVersion++
  settleSendConfirm(false)
})
onMounted(load)
// Po odeslání v jiném okně (datová schránka, fronta) se obsah jen zašedne
// a přepíše; rozbalený detail ani rozdělaná akce se nezavírají.
useWindowRefresh(load, () => !loading.value && expandedId.value === null && settlingId.value === null
  && sendingHealthKey.value === null && !healthBatchBusy.value && externalFilingItem.value === null
  && healthBatchTransport.value === null, { partial: true })
</script>

<template>
  <section class="space-y-4">
    <div class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-3xl">
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-lg font-semibold text-neutral-900">
              {{ t(`payroll.submissions.${mode}_title`) }}
            </h2>
            <span
              class="rounded-full px-2.5 py-1 text-xs font-medium"
              :class="mode === 'other'
                ? 'bg-warning-50 text-warning-700'
                : 'bg-primary-50 text-primary-700'"
            >
              {{ mode === 'other'
                ? t('payroll.submissions.overview.transport_unavailable')
                : t('payroll.submissions.overview.transport_available') }}
            </span>
          </div>
          <p class="mt-2 text-sm text-neutral-600">
            {{ t(`payroll.submissions.${mode}_fail_closed`) }}
          </p>
        </div>
        <button type="button" :class="btnOutline('neutral')" :disabled="loading" @click="load">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          {{ t('common.refresh') }}
        </button>
      </div>

      <div v-if="!embedded" class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
        <label class="block text-sm font-medium text-neutral-700">
          {{ t('payroll.submissions.overview.period') }}
          <input
            v-model="period"
            type="month"
            class="mt-1 h-10 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm focus:border-payroll-500 focus:outline-none focus:ring-2 focus:ring-payroll-500/20"
            data-test="submission-overview-period"
          >
        </label>
        <div v-if="submissionTestAllowed" class="block text-sm font-medium text-neutral-700">
          {{ t('payroll.submissions.overview.environment') }}
          <div class="mt-1">
            <EnvironmentSwitch
              v-model="environment"
              :aria-label="t('payroll.submissions.overview.environment')"
              data-test="submission-overview-environment"
            />
          </div>
        </div>
      </div>
    </div>

    <p
      v-if="error"
      class="rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
      role="alert"
      data-test="submission-overview-error"
    >
      {{ error }}
    </p>

    <div v-if="loading && !loadedOnce" class="grid grid-cols-2 gap-3 lg:grid-cols-5">
      <div v-for="index in 5" :key="index" class="h-20 animate-pulse rounded-xl bg-neutral-100" />
    </div>

    <template v-else>
      <!-- Karty pojišťoven (co odeslat) stojí nahoře: jsou to akce měsíce. -->
      <section
        v-if="mode === 'health'"
        class="overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm"
        data-test="health-payment-overviews"
      >
        <div class="border-b border-neutral-200 p-4 sm:p-6">
          <h2 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.submissions.overview.health_title') }}
          </h2>
          <p class="mt-1 text-sm text-neutral-500">
            {{ t('payroll.submissions.overview.health_description') }}
          </p>
        </div>

        <div
          v-if="healthError"
          class="m-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
          role="alert"
          data-test="health-overview-error"
        >
          <p>{{ healthError }}</p>
          <RouterLink
            v-if="healthErrorRemediation"
            :to="healthErrorRemediation.path"
            class="mt-2 whitespace-nowrap"
            :class="btnOutlineSm('warning')"
            data-test="health-overview-error-remediation"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.edit" />
            </svg>
            {{ t(healthErrorRemediation.actionKey) }}
          </RouterLink>
        </div>

        <div v-if="healthOverviews.length === 0 && !healthError" class="p-6 text-sm text-neutral-500">
          {{ t('payroll.submissions.overview.health_empty') }}
        </div>

        <div
          v-if="healthOverviews.length > 1"
          class="flex flex-wrap items-center gap-3 border-b border-neutral-200 bg-neutral-50 px-4 py-3"
          data-test="health-batch-toolbar"
        >
          <span class="text-sm text-neutral-600">
            {{ t('payroll.submissions.overview.mobile_key_batch.selected', { count: selectedHealthKeys.size }) }}
          </span>
          <button
            type="button"
            :class="[btnFilledSm('primary'), 'whitespace-nowrap']"
            :disabled="selectedHealthKeys.size === 0 || healthBatchBusy"
            data-test="health-batch-send"
            @click="sendSelectedHealthViaDataBox"
          >
            <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.send" />
            </svg>
            {{ t('payroll.submissions.overview.mobile_key_batch.send_isds', { count: selectedHealthKeys.size }) }}
          </button>
        </div>
        <p
          v-if="healthBatchError"
          class="m-4 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
          role="alert"
          data-test="health-batch-error"
        >
          {{ healthBatchError }}
        </p>
        <div
          v-if="healthBatchQueuedIds.length"
          class="m-4 rounded-lg border border-primary-200 bg-primary-50/40 p-3"
          data-test="health-batch-databox"
        >
          <p v-if="healthBatchNeedsReview" class="mb-2 text-sm text-warning-800 dark:text-warning-200">
            {{ t('databox.outbox.healthOverviewAttachmentReview') }}
          </p>
          <IsdsBatchSendMethods
            :key="healthBatchQueuedIds.join(',')"
            :outbox-ids="healthBatchQueuedIds"
            environment="production"
            :transport="healthBatchTransport"
            :gateway-start="dataBoxApi.gatewayStartPayroll"
            @sent="healthBatchSent"
          />
        </div>
        <p
          v-if="healthBatchSentResults"
          class="m-4 rounded-lg border border-success-500/30 bg-success-50 p-3 text-sm text-success-800"
          data-test="health-batch-sent-result"
        >
          {{ t('payroll.submissions.overview.mobile_key_batch.sent_summary', {
            dispatched: healthBatchSentResults.filter(item => item.dispatched).length,
            total: healthBatchSentResults.length,
          }) }}
        </p>

        <div v-if="healthOverviews.length" class="grid grid-cols-1 gap-3 p-4 lg:grid-cols-2">
          <article
            v-for="overview in healthOverviews"
            :key="healthOverviewKey(overview)"
            class="rounded-lg border border-neutral-200 p-4"
          >
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div class="flex items-start gap-2">
                <input
                  v-if="healthOverviews.length > 1 && !healthFiling(overview)"
                  type="checkbox"
                  class="mt-1"
                  :checked="selectedHealthKeys.has(healthOverviewKey(overview))"
                  :aria-label="t('payroll.submissions.overview.mobile_key_batch.select')"
                  data-test="health-overview-select"
                  @change="toggleHealthSelection(overview)"
                >
                <div>
                  <h3 class="font-semibold text-neutral-900">
                    {{ healthInsurerTitle(overview.insurer.code) }}
                  </h3>
                  <p class="mt-1 text-xs text-neutral-500">
                    {{ t('payroll.submissions.overview.health_insurer_code', { code: overview.insurer.code }) }} ·
                    {{ formatPeriod(overview.period) }} ·
                    {{ t('payroll.submissions.overview.health_people', { count: overview.totals.person_count }) }} ·
                    {{ t('payroll.submissions.overview.health_run_revision', {
                      run: overview.run_id,
                      revision: overview.revision_no,
                    }) }}
                  </p>
                </div>
              </div>
              <div class="flex flex-wrap items-center justify-end gap-2">
                <button
                  type="button"
                  :class="btnOutlineSm('neutral')"
                  :disabled="downloadingHealthKey === healthOverviewKey(overview) || sendingHealthKey === healthOverviewKey(overview)"
                  data-test="health-overview-download"
                  @click="downloadHealth(overview)"
                >
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.download" />
                  </svg>
                  {{ t('payroll.submissions.overview.health_download_official') }}
                </button>
                <span
                  v-if="healthFiling(overview)"
                  class="inline-flex items-center gap-1 rounded-full bg-success-50 px-2.5 py-1 text-xs font-medium text-success-700"
                  data-test="health-overview-filed"
                >
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.check" />
                  </svg>
                  {{ healthFiling(overview)!.submittedAt
                    ? t('payroll.submissions.overview.health_filed_on', { date: formatUtcDate(healthFiling(overview)!.submittedAt!) })
                    : t('payroll.submissions.overview.health_filed') }}
                </span>
                <button
                  v-else-if="!healthQueuedByKey[healthOverviewKey(overview)] && healthMobileKeySentKey !== healthOverviewKey(overview)"
                  type="button"
                  :class="btnFilledSm('primary')"
                  :disabled="sendingHealthKey === healthOverviewKey(overview) || downloadingHealthKey === healthOverviewKey(overview)"
                  data-test="health-overview-send-isds"
                  @click="sendHealthViaDataBox(overview)"
                >
                  <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path :d="ICONS.send" />
                  </svg>
                  {{ t('payroll.submissions.overview.health_send_isds') }}
                </button>
              </div>
            </div>
            <p v-if="healthQueuedByKey[healthOverviewKey(overview)]?.attachment.review_required"
              class="mt-3 text-sm text-warning-800 dark:text-warning-200">
              {{ t('databox.outbox.healthOverviewAttachmentReview') }}
            </p>
            <p
              v-if="healthMobileKeySentKey === healthOverviewKey(overview)"
              class="mt-3 text-sm font-medium text-success-800"
              data-test="health-overview-mobile-key-sent"
            >
              {{ t('databox.outbox.mobileKey.sent') }}
            </p>
            <IsdsSendMethods
              v-else-if="healthQueuedByKey[healthOverviewKey(overview)]"
              class="mt-3"
              :outbox-id="healthQueuedByKey[healthOverviewKey(overview)]!.outbox_id"
              environment="production"
              :transport="healthQueuedByKey[healthOverviewKey(overview)]!.transport"
              :gateway-start="dataBoxApi.gatewayStartPayroll"
              @sent="(dispatched: boolean) => healthMobileKeySent(overview, dispatched)"
            />
            <dl class="mt-4 grid grid-cols-2 gap-3 text-xs">
              <div>
                <dt class="text-neutral-500">{{ t('payroll.submissions.overview.health_base') }}</dt>
                <dd class="mt-0.5 font-medium text-neutral-900">
                  {{ formatMinor(overview.totals.assessment_base_minor_units) }}
                </dd>
              </div>
              <div>
                <dt class="text-neutral-500">{{ t('payroll.submissions.overview.health_total') }}</dt>
                <dd class="mt-0.5 font-medium text-neutral-900">
                  {{ formatMinor(overview.totals.total_contribution_minor_units) }}
                </dd>
              </div>
              <div
                v-if="healthPaymentStatus(overview.payment_reconciliation, today)"
                class="col-span-2"
                data-test="health-payment-status"
              >
                <dt class="text-neutral-500">{{ t('payroll.submissions.overview.health_payment_state') }}</dt>
                <template v-for="status in [healthPaymentStatus(overview.payment_reconciliation, today)!]" :key="status.kind">
                  <dd v-if="status.kind === 'awaiting'" class="mt-0.5 font-medium text-neutral-800">
                    {{ t('payroll.submissions.overview.health_payment_awaiting', {
                      date: formatDate(status.dueOn),
                      amount: formatMinor(status.amountMinor),
                    }) }}
                  </dd>
                  <dd v-else-if="status.kind === 'overdue'" class="mt-0.5 font-medium text-warning-700">
                    {{ t('payroll.submissions.overview.health_payment_overdue', {
                      date: formatDate(status.dueOn),
                      amount: formatMinor(status.amountMinor),
                    }) }}
                  </dd>
                  <dd v-else-if="status.kind === 'mismatch'" class="mt-0.5 font-medium text-danger-700">
                    {{ t('payroll.submissions.overview.health_payment_mismatch', {
                      settled: formatMinor(status.settledMinor),
                      expected: formatMinor(status.expectedMinor),
                    }) }}
                    <span class="mt-0.5 block text-xs font-normal text-neutral-600">
                      {{ status.liabilityDiffers
                        ? t('payroll.submissions.overview.health_payment_mismatch_liability')
                        : t('payroll.submissions.overview.health_payment_mismatch_bank') }}
                    </span>
                  </dd>
                  <dd v-else class="mt-0.5 font-medium text-success-700">
                    {{ t('payroll.submissions.overview.health_payment_settled') }}
                  </dd>
                </template>
              </div>
            </dl>
          </article>
        </div>
      </section>

      <component
        :is="mode === 'health' ? 'details' : 'div'"
        :open="mode === 'health' ? listOpen : undefined"
        :class="mode === 'health' ? 'rounded-xl border border-neutral-200 bg-surface shadow-sm' : ''"
        data-test="submission-list"
        @toggle="onListToggle"
      >
      <summary
        v-if="mode === 'health'"
        class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-neutral-800 sm:px-6"
        data-test="submission-list-toggle"
      >
        {{ t('payroll.submissions.overview.health_list', { count: counts.total }) }}
      </summary>
      <div class="space-y-4" :class="mode === 'health' ? 'border-t border-neutral-200 p-4 sm:p-6' : ''">
      <dl class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <div
          v-for="entry in (['total', 'open', 'submitted', 'fulfilled', 'attention'] as const)"
          :key="entry"
          class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm"
        >
          <dt class="text-xs font-medium text-neutral-500">
            {{ t(`payroll.submissions.overview.summary.${entry}`) }}
          </dt>
          <dd class="mt-1 text-2xl font-semibold text-neutral-900" :data-test="`submission-summary-${entry}`">
            {{ counts[entry] }}
          </dd>
        </div>
      </dl>

      <!--
        Desítky povinností po termínu bez podání (typicky přihlášky dohod
        podané dřív jiným programem) se po jedné neodškrtávají: hromadné
        „vyřízeno mimo aplikaci" je v panelu Zákonné termíny na přehledu mezd.
      -->
      <p
        v-if="unpreparedOverdueCount > 1"
        class="flex flex-wrap items-center gap-2 rounded-xl border border-warning-500/30 bg-warning-50 p-4 text-sm text-warning-700"
        data-test="submission-bulk-external-hint"
      >
        <span>{{ t('payroll.submissions.overview.bulk_external_hint', { count: unpreparedOverdueCount }) }}</span>
        <RouterLink :to="{ name: 'payroll-dashboard', hash: '#payroll-deadlines' }" :class="btnOutlineSm('neutral')" data-test="submission-bulk-external-link">
          {{ t('payroll.submissions.overview.bulk_external_action') }}
        </RouterLink>
      </p>

      <p
        v-if="settleError"
        class="rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
        role="alert"
        data-test="submission-settle-error"
      >
        {{ settleError }}
      </p>

      <section class="overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm">
        <div v-if="items.length === 0" class="p-6 text-sm text-neutral-500">
          {{ t('payroll.submissions.overview.empty') }}
        </div>

        <template v-else>
          <div class="hidden items-center justify-end gap-2 border-b border-neutral-200 px-4 py-2 md:flex">
            <ColumnPicker :ctrl="tbl" />
            <DensityToggle :ctrl="tbl" />
          </div>
          <div class="hidden overflow-x-auto md:block">
            <table v-column-labels="tbl" class="min-w-full divide-y divide-neutral-200 text-sm" :class="tbl.densityClass.value">
              <thead>
                <tr class="text-left text-xs uppercase tracking-wide text-neutral-500">
                  <th v-if="tbl.isVisible('agenda')" class="px-4 py-3">{{ t('payroll.submissions.overview.agenda') }}</th>
                  <th v-if="tbl.isVisible('subject')" class="px-4 py-3">{{ t('payroll.submissions.overview.subject') }}</th>
                  <th v-if="tbl.isVisible('due_on')" class="px-4 py-3">{{ t('payroll.submissions.overview.due_on') }}</th>
                  <th v-if="tbl.isVisible('channel')" class="px-4 py-3">{{ t('payroll.submissions.overview.channel_label') }}</th>
                  <th v-if="tbl.isVisible('status')" class="px-4 py-3">{{ t('payroll.submissions.overview.status_label') }}</th>
                  <th v-if="tbl.isVisible('actions')" class="px-4 py-3 text-right">{{ t('common.actions') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-neutral-100">
                <template v-for="item in items" :key="item.id">
                <tr :class="expandedId === item.id ? 'bg-payroll-50/50' : ''">
                  <td v-if="tbl.isVisible('agenda')" class="px-4 py-3 font-medium text-neutral-900">{{ submissionAgendaLabel(item.agenda_code) }}</td>
                  <td v-if="tbl.isVisible('subject')" class="px-4 py-3 text-neutral-700">
                    <PayrollSubmissionSubject
                      v-if="item.subject_label || item.subject_employee_id"
                      :label="item.subject_label"
                      :employee-id="item.subject_employee_id"
                    />
                    <template v-else>—</template>
                  </td>
                  <td v-if="tbl.isVisible('due_on')" class="px-4 py-3 text-neutral-700">
                    <span class="block">{{ formatDate(item.due_on) }}</span>
                    <span
                      class="mt-1 inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                      :class="deadlineClass(item)"
                      data-test="submission-deadline-phase"
                    >
                      {{ deadlineLabel(item) }}
                    </span>
                    <span
                      v-if="awaitsMissingResult(item)"
                      class="mt-1 block text-xs text-neutral-500"
                      data-test="submission-no-authority-result"
                    >
                      {{ t('payroll.submissions.overview.no_authority_result') }}
                    </span>
                  </td>
                  <td v-if="tbl.isVisible('channel')" class="px-4 py-3 text-neutral-700">{{ submissionChannelLabel(item.dispatch_channel ?? item.planned_channel ?? item.preferred_channel) }}</td>
                  <td v-if="tbl.isVisible('status')" class="px-4 py-3">
                    <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="statusClass(item.status)">
                      {{ submissionStatusLabel(item.status) }}
                    </span>
                    <div v-if="item.manual_acceptance && item.latest_submission" class="mt-2">
                      <PayrollSubmissionManualAcceptance
                        :environment="environment"
                        :submission-id="item.latest_submission.id"
                        :submission-status="item.latest_submission.status"
                        :agenda-code="item.agenda_code"
                        :summary="item.manual_acceptance"
                      />
                    </div>
                  </td>
                  <td v-if="tbl.isVisible('actions')" class="px-4 py-3 text-right">
                    <div class="flex flex-wrap items-center justify-end gap-2">
                      <button
                        v-if="item.settlement?.can_file_externally && !item.settlement?.can_settle"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        data-test="submission-filed-externally-row"
                        @click="openExternalFiling(item)"
                      >
                        {{ t('payroll.submissions.overview.external_action') }}
                      </button>
                      <button
                        v-if="item.settlement?.can_settle"
                        type="button"
                        :class="btnFilledSm('success')"
                        :disabled="settlingId !== null"
                        data-test="submission-settle"
                        @click="settle(item)"
                      >
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.check" />
                        </svg>
                        {{ settlingId === item.id
                          ? t('payroll.submissions.overview.settling')
                          : t('payroll.submissions.overview.settle_action') }}
                      </button>
                      <button
                        v-if="item.latest_submission"
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="detailLoadingId !== null"
                        data-test="submission-detail-open"
                        @click="openDetail(item)"
                      >
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.doc" />
                        </svg>
                        {{ expandedId === item.id
                          ? t('payroll.submissions.overview.detail_hide')
                          : t('payroll.submissions.overview.detail_action') }}
                      </button>
                      <!--
                        Povinnost bez podání je otevřený úkol, ne prázdné pole.
                        Pomlčka tu byla slepá ulička: řádek říkal „něco se blíží"
                        a nenabízel žádnou cestu dál. Příprava se dělá jinde
                        (JMHZ náhledy, karta zaměstnance, ELDP…), takže sem
                        patří odkaz na měsíční přehled — ten u KAŽDÉ povinnosti
                        ukazuje, kde se úkon reálně provádí.
                      -->
                      <RouterLink
                        v-else
                        :to="{ name: 'payroll-submissions-tab', params: { tab: 'monthly' }, query: { period } }"
                        :class="btnOutlineSm('neutral')"
                        data-test="submission-not-prepared"
                      >
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.clipboardCheck" />
                        </svg>
                        {{ t('payroll.submissions.overview.not_prepared_action') }}
                      </RouterLink>
                    </div>
                  </td>
                </tr>
                <tr v-if="expandedId === item.id">
                  <td :colspan="detailColspan" class="bg-neutral-50 px-4 py-4">
                    <div ref="desktopDetailHost" />
                  </td>
                </tr>
                </template>
              </tbody>
            </table>
          </div>
        </template>

        <div v-if="items.length" class="grid grid-cols-1 gap-3 p-4 md:hidden">
          <article v-for="item in items" :key="item.id" class="rounded-lg border border-neutral-200 p-4" :class="expandedId === item.id ? 'bg-payroll-50/50' : ''">
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div>
                <h3 class="font-semibold text-neutral-900">{{ submissionAgendaLabel(item.agenda_code) }}</h3>
                <p v-if="item.subject_label || item.subject_employee_id" class="mt-1 text-xs text-neutral-500">
                  <PayrollSubmissionSubject :label="item.subject_label" :employee-id="item.subject_employee_id" />
                </p>
              </div>
              <div class="flex flex-wrap items-center justify-end gap-2">
                <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="statusClass(item.status)">
                  {{ submissionStatusLabel(item.status) }}
                </span>
                <PayrollSubmissionManualAcceptance
                  v-if="item.manual_acceptance && item.latest_submission"
                  :environment="environment"
                  :submission-id="item.latest_submission.id"
                  :submission-status="item.latest_submission.status"
                  :agenda-code="item.agenda_code"
                  :summary="item.manual_acceptance"
                />
              </div>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-3 text-xs">
              <div>
                <dt class="text-neutral-500">{{ t('payroll.submissions.overview.due_on') }}</dt>
                <dd class="mt-0.5 text-neutral-800">{{ formatDate(item.due_on) }}</dd>
                <dd
                  class="mt-1 inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                  :class="deadlineClass(item)"
                  data-test="submission-deadline-phase"
                >
                  {{ deadlineLabel(item) }}
                </dd>
                <dd
                  v-if="awaitsMissingResult(item)"
                  class="mt-1 text-xs text-neutral-500"
                  data-test="submission-no-authority-result"
                >
                  {{ t('payroll.submissions.overview.no_authority_result') }}
                </dd>
              </div>
              <div>
                <dt class="text-neutral-500">{{ t('payroll.submissions.overview.channel_label') }}</dt>
                <dd class="mt-0.5 text-neutral-800">{{ submissionChannelLabel(item.dispatch_channel ?? item.planned_channel ?? item.preferred_channel) }}</dd>
              </div>
            </dl>
            <button
              v-if="item.settlement?.can_settle"
              type="button"
              class="cursor-pointer mt-4"
              :class="btnFilledSm('success')"
              :disabled="settlingId !== null"
              data-test="submission-settle"
              @click="settle(item)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.check" />
              </svg>
              {{ settlingId === item.id
                ? t('payroll.submissions.overview.settling')
                : t('payroll.submissions.overview.settle_action') }}
            </button>
            <button
              v-if="item.settlement?.can_file_externally && !item.settlement?.can_settle"
              type="button"
              class="cursor-pointer mt-4"
              :class="btnOutline('neutral')"
              data-test="submission-filed-externally"
              @click="openExternalFiling(item)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.check" />
              </svg>
              {{ t('payroll.submissions.overview.external_action') }}
            </button>
            <button
              v-if="item.latest_submission"
              type="button"
              class="cursor-pointer mt-4"
              :class="btnOutline('neutral')"
              :disabled="detailLoadingId !== null"
              data-test="submission-detail-open"
              @click="openDetail(item)"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.doc" />
              </svg>
              {{ expandedId === item.id
                ? t('payroll.submissions.overview.detail_hide')
                : t('payroll.submissions.overview.detail_action') }}
            </button>
            <RouterLink
              v-else
              :to="{ name: 'payroll-submissions-tab', params: { tab: 'monthly' }, query: { period } }"
              class="mt-4"
              :class="btnOutline('neutral')"
              data-test="submission-not-prepared"
            >
              <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path :d="ICONS.clipboardCheck" />
              </svg>
              {{ t('payroll.submissions.overview.not_prepared_action') }}
            </RouterLink>
            <div v-if="expandedId === item.id" ref="mobileDetailHost" class="-mx-4 -mb-4 mt-4 border-t border-neutral-200 bg-neutral-50 px-4 py-4" />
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
      </div>
      </component>

      <Teleport v-if="detailError || detail" :to="detailHost" :disabled="!detailHost">
      <p
        v-if="detailError"
        class="mb-4 rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700"
        role="alert"
        data-test="submission-detail-error"
      >
        {{ detailError }}
      </p>

      <section
        v-if="detail"
        ref="detailPanel"
        class="overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm"
        data-test="submission-detail"
      >
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-neutral-200 p-4 sm:p-6">
          <div>
            <div class="flex flex-wrap items-center gap-2">
              <h2 class="text-lg font-semibold text-neutral-900">
                {{ t('payroll.submissions.overview.detail_title', {
                  agenda: submissionAgendaLabel(detail.submission.agenda_code),
                  id: detail.submission.id,
                }) }}
              </h2>
              <span
                class="rounded-full px-2.5 py-1 text-xs font-medium"
                :class="statusClass(detail.submission.status)"
              >
                {{ submissionStatusLabel(detail.submission.status) }}
              </span>
            </div>
            <p class="mt-1 text-sm text-neutral-500">
              <template v-if="detail.submission.subject_label || detail.submission.subject_employee_id">
                <PayrollSubmissionSubject
                  :label="detail.submission.subject_label"
                  :employee-id="detail.submission.subject_employee_id"
                /> ·
              </template>
              {{ formatDate(detail.submission.period_start) }} – {{ formatDate(detail.submission.period_end) }}
            </p>
            <div class="mt-2" data-test="submission-detail-manual-acceptance">
              <PayrollSubmissionManualAcceptance
                :environment="environment"
                :submission-id="detail.submission.id"
                :submission-status="detail.submission.status"
                :agenda-code="detail.submission.agenda_code"
                :summary="items.find(row => row.id === expandedId)?.manual_acceptance ?? null"
                :can-write="canWriteSubmissions"
                detailed
                @accepted="afterManualAcceptance(items.find(row => row.id === expandedId))"
              />
            </div>
          </div>
          <button type="button" :class="btnOutline('neutral')" @click="closeDetail(true)">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.x" />
            </svg>
            {{ t('common.close') }}
          </button>
        </div>

        <dl class="grid grid-cols-2 gap-4 border-b border-neutral-200 p-4 text-sm sm:grid-cols-4 sm:p-6">
          <div>
            <dt class="text-neutral-500">{{ t('payroll.submissions.overview.detail_kind') }}</dt>
            <dd class="mt-1 font-medium text-neutral-900">{{ submissionKindLabel(detail.submission.submission_kind) }}</dd>
          </div>
          <div>
            <dt class="text-neutral-500">{{ t('payroll.submissions.overview.channel_label') }}</dt>
            <dd class="mt-1 font-medium text-neutral-900">{{ submissionChannelLabel(detail.submission.channel) }}</dd>
          </div>
          <div>
            <dt class="text-neutral-500">{{ t('payroll.submissions.overview.detail_created') }}</dt>
            <dd class="mt-1 font-medium text-neutral-900">{{ formatDateTime(detail.submission.created_at) }}</dd>
          </div>
          <div>
            <dt class="text-neutral-500">{{ t('payroll.submissions.overview.detail_correlation') }}</dt>
            <dd class="mt-1 break-all font-medium text-neutral-900">
              {{ detail.submission.correlation_reference || '—' }}
            </dd>
          </div>
        </dl>

        <div class="grid grid-cols-1 gap-4 p-4 lg:grid-cols-2 sm:p-6">
          <article class="rounded-lg border border-neutral-200 p-4">
            <h3 class="font-semibold text-neutral-900">
              {{ t('payroll.submissions.overview.detail_parts', { count: detail.parts.length }) }}
            </h3>
            <p v-if="detail.parts.length === 0" class="mt-3 text-sm text-neutral-500">
              {{ t('payroll.submissions.overview.detail_none') }}
            </p>
            <ul v-else class="mt-3 divide-y divide-neutral-100">
              <li v-for="part in detail.parts" :key="part.id" class="py-3 first:pt-0 last:pb-0">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <!-- Lidský název agendy, ne `agenda_code`: „JMHZ25" účetní
                       nikam nezařadí a stejný kód je o řádek výš přeložený. -->
                  <span class="font-medium text-neutral-900">{{ submissionAgendaLabel(part.agenda_code) }} · {{ part.part_reference }}</span>
                  <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusClass(part.status)">
                    {{ submissionStatusLabel(part.status) }}
                  </span>
                </div>
                <p class="mt-1 text-xs text-neutral-500">{{ part.subject_reference }}</p>
              </li>
            </ul>
          </article>

          <article class="rounded-lg border border-neutral-200 p-4">
            <h3 class="font-semibold text-neutral-900">
              {{ t('payroll.submissions.overview.detail_artifacts', { count: detail.artifacts.length }) }}
            </h3>
            <p
              v-if="artifactDownloadError"
              class="mt-3 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
              role="alert"
              data-test="submission-artifact-download-error"
            >
              {{ artifactDownloadError }}
            </p>
            <p v-if="detail.artifacts.length === 0" class="mt-3 text-sm text-neutral-500">
              {{ t('payroll.submissions.overview.detail_none') }}
            </p>
            <ul v-else class="mt-3 divide-y divide-neutral-100">
              <li v-for="artifact in detail.artifacts" :key="artifact.id" class="py-3 first:pt-0 last:pb-0">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <span class="font-medium text-neutral-900">{{ artifactKindLabel(artifact.artifact_kind) }}</span>
                    <span class="ml-2 text-xs text-neutral-500">{{ readableBytes(artifact.byte_size) }}</span>
                  </div>
                  <button
                    type="button"
                    :class="btnOutlineSm('neutral')"
                    :disabled="downloadingArtifactId !== null"
                    data-test="submission-artifact-download"
                    @click="downloadArtifact(artifact)"
                  >
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.download" />
                    </svg>
                    {{
                      downloadingArtifactId === artifact.id
                        ? t('payroll.submissions.overview.artifact_downloading')
                        : t('common.download')
                    }}
                  </button>
                </div>
                <p class="mt-1 text-xs text-neutral-500">
                  {{ artifact.mime_type }}
                  <template v-if="artifact.xsd_version"> · XSD {{ artifact.xsd_version }}</template>
                </p>
              </li>
            </ul>
          </article>

          <article class="rounded-lg border border-neutral-200 p-4">
            <h3 class="font-semibold text-neutral-900">
              {{ t('payroll.submissions.overview.detail_issues', { count: detail.issues.length }) }}
            </h3>
            <p v-if="detail.issues.length === 0" class="mt-3 text-sm text-neutral-500">
              {{ t('payroll.submissions.overview.detail_none') }}
            </p>
            <ul v-else class="mt-3 divide-y divide-neutral-100">
              <li v-for="issue in detail.issues" :key="issue.id" class="py-3 first:pt-0 last:pb-0">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span
                    class="font-medium text-neutral-900"
                    data-test="submission-issue-message"
                  >{{ submissionIssueMessage(issue.issue_code) }}</span>
                  <span
                    class="rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="issue.is_resolved
                      ? 'bg-success-50 text-success-700'
                      : 'bg-warning-50 text-warning-700'"
                  >
                    {{ issue.is_resolved
                      ? t('payroll.submissions.overview.detail_resolved')
                      : issueSeverityLabel(issue.severity) }}
                  </span>
                </div>
                <p class="mt-1 text-xs text-neutral-500">{{ validationStageLabel(issue.validation_stage) }}</p>
                <p
                  class="mt-2 text-xs text-neutral-600"
                  data-test="submission-issue-remediation"
                >
                  {{ submissionIssueRemediation(issue.validation_stage, issue.issue_code) }}
                </p>
                <details class="mt-2 text-xs text-neutral-500" data-test="submission-issue-technical">
                  <summary class="cursor-pointer">{{ t('payroll.submissions.overview.issue_technical') }}</summary>
                  <p class="mt-1 break-all font-mono">{{ issue.issue_code }}</p>
                </details>
              </li>
            </ul>
          </article>

          <article class="rounded-lg border border-neutral-200 p-4">
            <h3 class="font-semibold text-neutral-900">
              {{ t('payroll.submissions.overview.detail_receipts', { count: detail.receipts.length }) }}
            </h3>
            <p v-if="detail.receipts.length === 0" class="mt-3 text-sm text-neutral-500">
              {{ t('payroll.submissions.overview.detail_none') }}
            </p>
            <ul v-else class="mt-3 divide-y divide-neutral-100">
              <li v-for="receipt in detail.receipts" :key="receipt.id" class="py-3 first:pt-0 last:pb-0">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span class="font-medium text-neutral-900">{{ receipt.protocol_code }}</span>
                  <span class="text-xs text-neutral-500">{{ verificationStatusLabel(receipt.verification_status) }}</span>
                </div>
                <p class="mt-1 break-all text-xs text-neutral-500">
                  {{ receipt.receipt_reference }} · {{ receipt.remote_status
                    ? submissionStatusLabel(receipt.remote_status)
                    : '—' }}
                </p>
              </li>
            </ul>
          </article>
        </div>
      </section>
      </Teleport>

      <section
        v-if="mode === 'jmhz'"
        class="overflow-hidden rounded-xl border border-neutral-200 bg-surface shadow-sm"
        data-test="jmhz-pvpoj-previews"
      >
        <div class="border-b border-neutral-200 p-4 sm:p-6">
          <h2 class="text-lg font-semibold text-neutral-900">
            {{ t('payroll.submissions.overview.jmhz_preview_title') }}
          </h2>
          <p class="mt-1 text-sm text-neutral-500">
            {{ t('payroll.submissions.overview.jmhz_preview_description') }}
          </p>
        </div>

        <p
          v-if="jmhzError"
          class="m-4 rounded-lg border border-warning-500/30 bg-warning-50 p-3 text-sm text-warning-700"
          role="alert"
          data-test="jmhz-preview-error"
        >
          {{ jmhzError }}
        </p>

        <ul
          v-if="jmhzBlockedOffices.length"
          class="m-4 space-y-2"
          data-test="jmhz-blocked-offices"
        >
          <li
            v-for="blocked in jmhzBlockedOffices"
            :key="blocked.key"
            class="rounded-lg border border-warning-500/30 bg-warning-50 p-3 text-sm text-warning-700"
          >
            <span class="font-medium">
              {{ blocked.office.code }} · {{ blocked.office.name }}
            </span>
            <span class="ml-1">{{ blocked.message }}</span>
          </li>
        </ul>

        <div
          v-if="jmhzPreviews.length === 0 && !jmhzError && !jmhzBlockedOffices.length"
          class="p-6 text-sm text-neutral-500"
        >
          {{ t('payroll.submissions.overview.jmhz_preview_empty') }}
        </div>

        <div v-if="jmhzPreviews.length" class="grid grid-cols-1 gap-3 p-4 lg:grid-cols-2">
          <article
            v-for="preview in jmhzPreviews"
            :key="jmhzPreviewKey(preview)"
            class="rounded-lg border border-neutral-200 p-4"
          >
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h3 class="font-semibold text-neutral-900">
                  {{ t('payroll.submissions.overview.jmhz_preview_card', {
                    period: formatPeriod(preview.period),
                  }) }}
                </h3>
                <p class="mt-1 text-xs text-neutral-500">
                  {{ t('payroll.submissions.overview.health_run_revision', {
                    run: preview.run_id,
                    revision: preview.revision_no,
                  }) }} · XSD {{ preview.xsd.bundle_version }}
                </p>
                <p class="mt-1 text-xs text-neutral-500" data-test="jmhz-preview-office">
                  {{ t('payroll.submissions.overview.jmhz_preview_office', {
                    code: preview.office.code,
                    name: preview.office.name,
                    symbol: preview.office.variable_symbol,
                  }) }}
                </p>
              </div>
              <button
                type="button"
                :class="btnOutlineSm('neutral')"
                :disabled="downloadingJmhzKey === jmhzPreviewKey(preview)"
                @click="downloadJmhz(preview)"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.download" />
                </svg>
                {{ t('common.download') }}
              </button>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-3 text-xs">
              <div>
                <dt class="text-neutral-500">
                  {{ t('payroll.submissions.overview.jmhz_preview_base') }}
                </dt>
                <dd class="mt-0.5 font-medium text-neutral-900">
                  {{ formatCzk(jmhzPreviewBase(preview)) }}
                </dd>
              </div>
              <div>
                <dt class="text-neutral-500">
                  {{ t('payroll.submissions.overview.jmhz_preview_payable') }}
                </dt>
                <dd class="mt-0.5 font-medium text-neutral-900">
                  {{ formatCzk(preview.pvpoj.pojistneUhrada) }}
                </dd>
              </div>
              <div>
                <dt class="text-neutral-500">
                  {{ t('payroll.submissions.overview.jmhz_preview_people') }}
                </dt>
                <dd class="mt-0.5 font-medium text-neutral-900">
                  {{ preview.reconciliation.length }}
                </dd>
              </div>
              <div>
                <dt class="text-neutral-500">
                  {{ t('payroll.submissions.overview.jmhz_preview_status') }}
                </dt>
                <dd class="mt-0.5 font-medium text-warning-700">
                  {{ t('payroll.submissions.overview.jmhz_preview_only') }}
                </dd>
              </div>
            </dl>
          </article>
        </div>
      </section>

      <PayrollJmhzOrdinaryEvidencePanel
        v-if="mode === 'jmhz'"
        :runs="jmhzApprovedRuns"
        :focus-requested="focusOrdinaryEvidence"
      />

      <PayrollJmhzXmlDryRunPanel
        v-if="mode === 'jmhz'"
        :runs="jmhzApprovedRuns"
        :environment="environment"
      />

      <PayrollJmhzDispatchPanel
        v-if="mode === 'jmhz'"
        :environment="environment"
        :previews="jmhzPreviews"
        :obligations="items"
        :preparation-gate="jmhzPreparationGate"
        @refresh="load"
      />

    </template>
  </section>

    <!--
      Podání mimo aplikaci. Den i poznámka jsou povinné: bez nich by v historii
      zůstalo tvrzení, které nejde ověřit — a právě to je jediný rozdíl proti
      tomu, kdyby aplikace prostě prohlásila povinnost za splněnou.
    -->
    <div
      v-if="externalFilingItem"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      data-test="external-filing-dialog"
    >
      <div class="w-full max-w-md rounded-xl bg-surface p-5 shadow-lg">
        <h3 class="text-lg font-semibold text-neutral-900">
          {{ t('payroll.submissions.overview.external_title') }}
        </h3>
        <p class="mt-1 text-sm text-neutral-500">
          {{ t('payroll.submissions.overview.external_hint') }}
        </p>
        <div class="mt-4 space-y-3">
          <div>
            <label class="mb-1 block text-sm font-medium text-neutral-700">
              {{ t('payroll.submissions.overview.external_filed_on') }}
            </label>
            <DateInput v-model="externalFiledOn" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
          <div>
            <label class="mb-1 block text-sm font-medium text-neutral-700">
              {{ t('payroll.submissions.overview.external_note') }}
            </label>
            <textarea
              v-model="externalNote"
              rows="3"
              :placeholder="t('payroll.submissions.overview.external_note_ph')"
              class="w-full rounded-md border border-neutral-300 px-3 py-2 text-sm"
              data-test="external-filing-note"
            ></textarea>
          </div>
          <p v-if="externalError" class="text-sm text-danger-600">{{ externalError }}</p>
        </div>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
          <button type="button" :class="btnOutline('neutral')" @click="closeExternalFiling()">
            {{ t('common.cancel') }}
          </button>
          <button
            type="button"
            :class="btnFilledSm('success')"
            :disabled="externalSaving || externalNote.trim() === '' || externalFiledOn === ''"
            data-test="external-filing-confirm"
            @click="confirmExternalFiling()"
          >
            {{ externalSaving
              ? t('payroll.submissions.overview.settling')
              : t('payroll.submissions.overview.external_confirm') }}
          </button>
        </div>
      </div>
    </div>
  <ProductionSendConfirmDialog
    v-if="sendConfirmRequest"
    :message="sendConfirmRequest.message"
    @confirm="settleSendConfirm(true)"
    @cancel="settleSendConfirm(false)"
  />
</template>
