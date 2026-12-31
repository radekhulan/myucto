<script setup lang="ts">
/*
 * Fronta odchozích mzdových podání.
 *
 * ─── Co to řeší ─────────────────────────────────────────────────────────────
 * „Co mám připravené a ještě to neodešlo?" — napříč VŠEMI agendami a všemi
 * zaměstnanci, bez ohledu na období. Období je důvod, proč to není další režim
 * přehledu podání: podání po lhůtě je typicky ze STARŠÍHO měsíce, než jaký má
 * účetní nastavený, takže by ho v přehledu nenašla.
 *
 * ─── Proč je jádrem HROMADNÉ odeslání ───────────────────────────────────────
 * Při stovce zaměstnanců a změnách skoro každý den je odesílání po jednom
 * nepoužitelné — účetní by za každou událostí musela projít kartu vztahu.
 * Fronta proto umí vybrat víc položek (i všechny připravené na stránce)
 * a odeslat je jedním úkonem.
 *
 * ─── Proč se dávka posílá po PORCÍCH ────────────────────────────────────────
 * Sto podání v jednom požadavku by běželo minuty a spadlo by na timeoutu
 * serveru nebo proxy — a nikdo by nevěděl, co z toho odešlo. Klient proto
 * posílá porce po `PAYROLL_QUEUE_BATCH_SIZE` a mezi nimi překresluje průběh:
 * prohlížeč zůstane responzivní, výsledek je vidět postupně a výpadek uprostřed
 * nechá už odeslané odeslané. Fronta na pozadí by uměla totéž, ale výsledek by
 * přestal být synchronní — a „nevím, jestli to odešlo" je přesně ten problém,
 * který tahle obrazovka řeší.
 *
 * ─── Proč se ukazuje i to, co odeslat nejde ─────────────────────────────────
 * Mlčky vynechaná položka je horší než položka s důvodem: uživatel neví,
 * jestli na ni zapomněl, nebo ji aplikace neumí.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { promptDialog } from '@/composables/useConfirmDialog'
import { useI18n } from 'vue-i18n'
import EnvironmentSwitch from '@/components/ui/EnvironmentSwitch.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { btnFilled, btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { apiErrorMessage } from '@/api/errors'
import {
  PAYROLL_QUEUE_BATCH_SIZE,
  payrollApi,
  type PayrollRegzelEnvironment,
  type PayrollSubmissionDispatchMode,
  type PayrollSubmissionDetail,
  type PayrollSubmissionQueueBatchItemResult,
  type PayrollSubmissionQueueItem,
  type PayrollSubmissionQueueSort,
} from '@/api/payroll'
import { usePayrollLabels } from '@/composables/usePayrollLabels'
// Formátování je sdílené (useFormat) — místní kopie se rozcházely v locale i tvaru.
import { formatDate, formatDateTime, formatPeriod, formatUtcDateTime } from '@/composables/useFormat'
import ProductionSendConfirmDialog from '@/components/payroll/ProductionSendConfirmDialog.vue'
import PayrollPossiblyDeliveredNotice from '@/components/payroll/PayrollPossiblyDeliveredNotice.vue'
import { useProductionSendConfirm } from '@/composables/useProductionSendConfirm'
import PayrollDispatchModeSelect from '@/components/payroll/PayrollDispatchModeSelect.vue'
import IsdsBatchSendMethods from '@/components/submission/IsdsBatchSendMethods.vue'
import PayrollRegzecA1PreviewDialog from './PayrollRegzecA1PreviewDialog.vue'
import { dataBoxApi, type MobileKeyBatchItemResult } from '@/api/dataBox'
import { useWindowRefresh } from '@/composables/useWindowRefresh'

const props = defineProps<{ environment: PayrollRegzelEnvironment; targetSubmission?: number | null }>()
const emit = defineEmits<{ 'update:environment': [PayrollRegzelEnvironment]; 'clear-target': [] }>()
let loadSequence = 0
let contextVersion = 0

const { t } = useI18n()
/*
 * Fronta nabízí odeslání i zahození bez dalšího rozlišení práv: záložka je
 * přístupná jen s právem zápisu k podáním a server ho u každé akce ověřuje.
 * Potvrzení opakování se chová stejně.
 */
const canWrite = true
const {
  artifactKindLabel,
  submissionAgendaLabel,
  submissionStatusLabel,
  submissionKindLabel,
} = usePayrollLabels()
const {
  request: sendConfirmRequest,
  confirmProductionSend,
  settle: settleSendConfirm,
} = useProductionSendConfirm()

/*
 * Stránka je velká schválně: při stovce zaměstnanců je „vybrat vše" nad
 * padesátkou k ničemu. Strop drží server (200), takže se sem nedá vyžádat
 * neomezený seznam.
 */
const PAGE_SIZE = 100

const items = ref<PayrollSubmissionQueueItem[]>([])
const total = ref(0)
const offset = ref(0)
const agendaFilter = ref<string | null>(null)
const sort = ref<PayrollSubmissionQueueSort>('due')
const agendas = ref<{ agenda_code: string; count: number }[]>([])
const summary = ref({ total: 0, ready: 0, waiting: 0, blocked: 0, overdue: 0 })
const loading = ref(true)
const error = ref('')
const selected = ref<Set<number>>(new Set())

/** Průběh dávky. `null` = žádná neběží. */
const batch = ref<{ done: number; totalCount: number } | null>(null)
/*
 * Výsledek poslední dávky zůstává na obrazovce, dokud uživatel nespustí
 * další. Kdyby zmizel s reloadem seznamu, účetní by po odeslání viděla jen to,
 * že řádky zmizely — a přesně to je situace „nevím, jestli to odešlo".
 */
const batchResult = ref<{
  sent: number
  failed: number
  failures: PayrollSubmissionQueueBatchItemResult[]
} | null>(null)
const sweepResult = ref<string | null>(null)
const sweeping = ref(false)

/*
 * Volba kanálu u řádku, kde jsou připravené oba (JMHZ: VREP i datovka).
 * Bez volby platí `default_mode` ze serveru.
 */
const modeChoice = ref<Record<number, PayrollSubmissionDispatchMode>>({})

function modeOf(item: PayrollSubmissionQueueItem): PayrollSubmissionDispatchMode {
  return modeChoice.value[item.submission_id] ?? item.dispatch.default_mode
}

function setMode(item: PayrollSubmissionQueueItem, mode: PayrollSubmissionDispatchMode | null): void {
  if (mode === null) return
  modeChoice.value = { ...modeChoice.value, [item.submission_id]: mode }
}

/*
 * Zprávy zařazené do odchozí fronty datové schránky, které ještě čekají na
 * přihlášení. Zařazení samo nic neodešle — bez tohohle panelu by účetní
 * musela hledat zprávu v Datové schránce.
 */
const isdsPending = ref<{
  ids: number[]
  transport: { automatic: boolean; channel: string; reason: string | null } | null
} | null>(null)
const isdsSentSummary = ref('')

function continueIsds(item: PayrollSubmissionQueueItem): void {
  if (!item.outbox) return
  isdsSentSummary.value = ''
  isdsPending.value = { ids: [item.outbox.id], transport: null }
}

function canContinueIsds(item: PayrollSubmissionQueueItem): boolean {
  return item.outbox !== null && item.outbox.dispatch_state === 'ready'
}

async function onIsdsSent(results: MobileKeyBatchItemResult[]): Promise<void> {
  isdsPending.value = null
  isdsSentSummary.value = t('databox.send.batch.sentSummary', {
    dispatched: results.filter(result => result.dispatched).length,
    total: results.length,
  })
  await load()
}

const page = computed(() => Math.floor(offset.value / PAGE_SIZE) + 1)
const dispatchable = computed(() => items.value.filter(item => item.dispatch.dispatchable))
const selectedCount = computed(() => selected.value.size)
const allDispatchableSelected = computed(() =>
  dispatchable.value.length > 0
  && dispatchable.value.every(item => selected.value.has(item.submission_id)))

const environmentModel = computed({
  get: () => props.environment,
  set: (value: PayrollRegzelEnvironment) => emit('update:environment', value),
})

/**
 * `silent` = obnova na pozadí po změně v jiném okně: seznam zůstane vidět
 * a chyba se jen předá dál, ať se obnova zkusí při dalším návratu.
 */
async function load(silent = false): Promise<void> {
  if (silent && loading.value) return
  const request = ++loadSequence
  if (!silent) {
    loading.value = true
    error.value = ''
  }
  try {
    const response = await payrollApi.submissionQueue(props.environment, {
      limit: PAGE_SIZE,
      offset: offset.value,
      agenda_code: agendaFilter.value,
      sort: sort.value,
      ...(props.targetSubmission ? { submission_id: props.targetSubmission } : {}),
    })
    if (request !== loadSequence) return
    items.value = response.items
    total.value = response.total
    summary.value = response.summary
    agendas.value = response.agendas
    // Výběr se ořízne na to, co je po načtení pořád ve frontě a pořád
    // odeslatelné — jinak by dávka nesla ID, která už odešla.
    const stillSelectable = new Set(
      response.items.filter(item => item.dispatch.dispatchable)
        .map(item => item.submission_id),
    )
    selected.value = new Set(
      [...selected.value].filter(id => stillSelectable.has(id)),
    )
  } catch (exception) {
    if (request !== loadSequence) return
    if (silent) throw exception
    error.value = apiErrorMessage(exception, t('payroll.submissions.queue.load_failed'))
    items.value = []
    total.value = 0
  } finally {
    if (!silent && request === loadSequence) loading.value = false
  }
}

/*
 * Co přesně odchází, musí jít ověřit přímo ve frontě: rozbalený řádek ukáže
 * soubory podání (XML) ke stažení, jméno vede na kartu zaměstnance.
 */
const expandedId = ref<number | null>(null)
const expandedDetail = ref<PayrollSubmissionDetail | null>(null)
const expandedLoading = ref(false)
const expandedError = ref('')
const downloadingArtifactId = ref<number | null>(null)
const registrationPreview = ref<{
  submission: PayrollSubmissionDetail['submission']
  artifact: PayrollSubmissionDetail['artifacts'][number]
  employmentId: number | null
} | null>(null)
const registrationArtifact = computed(() => expandedDetail.value?.artifacts.find(artifact => artifact.artifact_kind === 'outbound_xml'))

function openRegistrationPreview(item: PayrollSubmissionQueueItem): void {
  const submission = expandedDetail.value?.submission
  const artifact = registrationArtifact.value
  if (!submission || !artifact || submission.id !== item.submission_id || item.registration_action !== 'A1') return
  const reference = /^payroll_employment:([1-9]\d*)$/u.exec(submission.subject_reference)
  registrationPreview.value = { submission, artifact, employmentId: reference ? Number(reference[1]) : null }
}

async function toggleDetail(item: PayrollSubmissionQueueItem): Promise<void> {
  if (expandedId.value === item.submission_id) {
    expandedId.value = null
    return
  }
  expandedId.value = item.submission_id
  expandedDetail.value = null
  expandedError.value = ''
  expandedLoading.value = true
  try {
    const detail = await payrollApi.submissionDetail(item.submission_id)
    if (expandedId.value === item.submission_id && detail.submission.environment === props.environment) {
      expandedDetail.value = detail
    }
  } catch (exception) {
    if (expandedId.value !== item.submission_id) return
    expandedError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.detail_load_failed'),
    )
  } finally {
    if (expandedId.value === item.submission_id) expandedLoading.value = false
  }
}

async function downloadArtifact(
  artifact: PayrollSubmissionDetail['artifacts'][number],
): Promise<void> {
  if (!expandedDetail.value || downloadingArtifactId.value !== null) return
  expandedError.value = ''
  downloadingArtifactId.value = artifact.id
  try {
    await payrollApi.downloadSubmissionArtifact(expandedDetail.value.submission.id, artifact)
  } catch (exception) {
    expandedError.value = apiErrorMessage(
      exception,
      t('payroll.submissions.overview.artifact_download_failed'),
    )
  } finally {
    downloadingArtifactId.value = null
  }
}

function personLink(item: PayrollSubmissionQueueItem): { path: string; query: { person: string } } | null {
  return item.subject_employee_id
    ? { path: '/payroll/people', query: { person: String(item.subject_employee_id) } }
    : null
}

function toggle(item: PayrollSubmissionQueueItem): void {
  const next = new Set(selected.value)
  if (next.has(item.submission_id)) {
    next.delete(item.submission_id)
  } else if (item.dispatch.dispatchable) {
    next.add(item.submission_id)
  }
  selected.value = next
}

function toggleAll(): void {
  selected.value = allDispatchableSelected.value
    ? new Set()
    : new Set(dispatchable.value.map(item => item.submission_id))
}

function chunk<T>(list: T[], size: number): T[][] {
  const chunks: T[][] = []
  for (let index = 0; index < list.length; index += size) {
    chunks.push(list.slice(index, index + size))
  }
  return chunks
}

/** Odeslání jedné položky je dávka o velikosti jedna — jedna cesta, ne dvě. */
async function sendOne(item: PayrollSubmissionQueueItem): Promise<void> {
  await sendMany([item.submission_id])
}

/*
 * Zahození rozdělaného odeslání.
 *
 * Úřad zprávu převezme, ale zpracovat ji odmítne — třeba proto, že certifikát,
 * kterým je e-podání podepsané, není u OSSZ zapsaný v registru podávajících.
 * Odeslané pak nic není, ale podání uvízne ve stavu, ze kterého nevede cesta zpět,
 * a povinnost je z aplikace trvale nepodatelná.
 *
 * Aplikace o tom NEROZHODUJE sama: důvodů, proč úřad podání nepřijme, je víc, než
 * kolik jich jde z protokolu spolehlivě rozpoznat. Ukáže tedy, co úřad odpověděl,
 * a rozhodne účetní — proto to potvrzení i předvyplněný důvod.
 */
const abandoning = ref<number | null>(null)
const refreezeNotice = ref('')

/** Zahodit smí jen podání, které úřad nepřijal — přijaté se opravuje opravným podáním. */
const ABANDONABLE_STATUSES = ['submitted', 'processing', 'waiting_for_identity', 'rejected']

function canAbandon(item: PayrollSubmissionQueueItem): boolean {
  return !item.dispatch.dispatchable
    && ABANDONABLE_STATUSES.includes(item.submission_status)
}

async function abandon(item: PayrollSubmissionQueueItem): Promise<void> {
  if (abandoning.value !== null || batch.value !== null) return

  // Do důvodu se předvyplní přesně to, co úřad odpověděl — je to jediné, co
  // o odmítnutí víme, a v historii pokusu to má zůstat čitelné.
  const suggested = item.attempt?.error_message
    ?? item.dispatch.blocked_reason
    ?? ''
  const reason = await promptDialog({
    title: t('payroll.submissions.queue.abandon'),
    message: t('payroll.submissions.queue.abandon_prompt'),
    inputLabel: t('common.reason_label'),
    inputValue: suggested,
    confirmLabel: t('payroll.submissions.queue.abandon'),
    variant: 'danger',
  })
  if (reason === null || abandoning.value !== null || batch.value !== null) return

  abandoning.value = item.submission_id
  error.value = ''
  refreezeNotice.value = ''
  try {
    const result = await payrollApi.abandonSubmissionInQueue(
      props.environment,
      item.submission_id,
      item.submission_row_version,
      reason.trim(),
    )
    // Řádné podání zamítnuté zpracováním dostalo nový GUID; účetní to musí
    // vidět, jinak by protokol k novému odeslání nepárovala s původním.
    if (result.refreeze?.refrozen) {
      refreezeNotice.value = t('payroll.transport_delivery.refrozen', {
        guid: result.refreeze.submission_guid,
        previous: result.refreeze.previous_submission_guid,
      })
    }
    await load()
  } catch (e) {
    error.value = apiErrorMessage(e, t('payroll.submissions.queue.abandon_failed'))
  } finally {
    abandoning.value = null
  }
}

/**
 * „Zrušit přípravu": řádné měsíční hlášení je zmrazené, ale ještě se
 * neodesílalo. Po opravě mzdy ho účetní zruší a připraví znovu z opravené
 * revize; bez toho by musela odeslat hlášení se starými částkami a hned po
 * přijetí poslat opravné. Odeslané hlášení se tudy zrušit nedá (server to
 * hlídá znovu).
 */
const withdrawing = ref<number | null>(null)

function canWithdraw(item: PayrollSubmissionQueueItem): boolean {
  return item.can_withdraw === true
}

async function withdraw(item: PayrollSubmissionQueueItem): Promise<void> {
  if (withdrawing.value !== null || abandoning.value !== null || batch.value !== null) return
  // Potvrzení i důvod v jednom kroku: věta říká, co účetní potvrzuje.
  const reason = await promptDialog({
    title: t('payroll.submissions.queue.withdraw'),
    message: t('payroll.submissions.queue.withdraw_prompt'),
    inputLabel: t('common.reason_label'),
    confirmLabel: t('payroll.submissions.queue.withdraw'),
    cancelLabel: t('common.close'),
    variant: 'danger',
  })
  if (reason === null || withdrawing.value !== null || abandoning.value !== null || batch.value !== null) return

  withdrawing.value = item.submission_id
  error.value = ''
  try {
    await payrollApi.withdrawUnsentSubmissionInQueue(
      props.environment,
      item.submission_id,
      item.submission_row_version,
      reason.trim(),
    )
    await load()
  } catch (e) {
    error.value = apiErrorMessage(e, t('payroll.submissions.queue.withdraw_failed'))
  } finally {
    withdrawing.value = null
  }
}

async function sendSelected(): Promise<void> {
  await sendMany([...selected.value])
}

async function sendMany(ids: number[]): Promise<void> {
  if (ids.length === 0 || batch.value !== null) {
    return
  }
  const environment = props.environment
  const context = contextVersion
  const confirmed = await confirmProductionSend(
    environment,
    t('payroll.production_send.queue', { count: ids.length }),
  )
  if (!confirmed || batch.value !== null || context !== contextVersion) return
  batchResult.value = null
  isdsPending.value = null
  isdsSentSummary.value = ''
  batch.value = { done: 0, totalCount: ids.length }
  let sent = 0
  let failed = 0
  const failures: PayrollSubmissionQueueBatchItemResult[] = []
  const outboxIds: number[] = []
  let transport: { automatic: boolean; channel: string; reason: string | null } | null = null
  const byId = new Map(items.value.map(item => [item.submission_id, item]))

  try {
    for (const part of chunk(ids, PAYROLL_QUEUE_BATCH_SIZE)) {
      if (context !== contextVersion) break
      try {
        const response = await payrollApi.dispatchSubmissionBatch(
          environment,
          part.map(id => {
            const item = byId.get(id)
            return {
              submission_id: id,
              // Klíč je vázaný na JEDNU položku a jedno kliknutí. Kdyby ho
              // sdílela celá dávka, druhá položka by se transportu jevila jako
              // opakování první a tiše by se neodeslala.
              idempotency_key: crypto.randomUUID(),
              ...(item ? { mode: modeOf(item) } : {}),
            }
          }),
        )
        sent += response.summary.sent
        failed += response.summary.failed
        failures.push(...response.results.filter(result => !result.ok))
        for (const result of response.results) {
          if (result.ok && result.outbox) {
            outboxIds.push(result.outbox.id)
            transport = result.outbox.transport
          }
        }
      } catch (exception) {
        // Spadlá PORCE nesmí zastavit zbytek dávky. Její položky se počítají
        // jako neúspěšné a zůstanou ve frontě k dalšímu pokusu.
        failed += part.length
        const message = apiErrorMessage(
          exception,
          t('payroll.submissions.queue.send_failed'),
        )
        failures.push(...part.map(id => ({
          ok: false,
          submission_id: id,
          dispatched: false,
          message,
        })))
      }
      batch.value = { done: batch.value.done + part.length, totalCount: ids.length }
    }
  } finally {
    batch.value = null
    if (context === contextVersion) {
      batchResult.value = { sent, failed, failures }
      selected.value = new Set()
      modeChoice.value = {}
      if (outboxIds.length > 0) isdsPending.value = { ids: outboxIds, transport }
      await load()
    }
  }
}

async function detectChanges(): Promise<void> {
  const context = contextVersion
  sweeping.value = true
  sweepResult.value = null
  try {
    const result = await payrollApi.detectPayrollChangesForCompany(props.environment)
    if (context !== contextVersion) return
    sweepResult.value = result.has_more
      ? t('payroll.submissions.queue.sweep_partial', {
        scanned: result.scanned,
        changed: result.changed,
      })
      : t('payroll.submissions.queue.sweep_done', {
        scanned: result.scanned,
        changed: result.changed,
      })
    await load()
  } catch (exception) {
    if (context !== contextVersion) return
    sweepResult.value = apiErrorMessage(
      exception,
      t('payroll.submissions.queue.sweep_failed'),
    )
  } finally {
    if (context === contextVersion) sweeping.value = false
  }
}

function deadlineClass(item: PayrollSubmissionQueueItem): string {
  if (item.deadline.is_overdue) {
    return 'bg-danger-100 text-danger-800'
  }
  if (item.deadline.phase === 'due_today' || item.deadline.phase === 'due_soon') {
    return 'bg-amber-100 text-amber-800'
  }
  return 'bg-neutral-100 text-neutral-700'
}

function dueLabel(item: PayrollSubmissionQueueItem): string {
  const days = item.deadline.days_to_due
  if (item.deadline.is_overdue) {
    return t('payroll.submissions.queue.overdue_by', { days: Math.abs(days) })
  }
  if (days === 0) {
    return t('payroll.submissions.queue.due_today')
  }
  return t('payroll.submissions.queue.due_in', { days })
}

onBeforeUnmount(() => {
  contextVersion++
  loadSequence++
})

watch([() => props.environment, () => props.targetSubmission], () => {
  contextVersion++
  sweeping.value = false
  items.value = []
  total.value = 0
  summary.value = { total: 0, ready: 0, waiting: 0, blocked: 0, overdue: 0 }
  isdsPending.value = null
  isdsSentSummary.value = ''
  batchResult.value = null
  sweepResult.value = null
  modeChoice.value = {}
  registrationPreview.value = null
  expandedId.value = null
  expandedDetail.value = null
  offset.value = 0
  selected.value = new Set()
  if (agendaFilter.value !== null) {
    agendaFilter.value = null
    return
  }
  void load()
})

watch([agendaFilter, sort], () => {
  offset.value = 0
  void load()
})

void load()
// Podání připravené nebo odeslané v jiném okně (měsíční přehled, datová
// schránka) mění frontu; dávka a zahazování se nepřepisují pod rukama.
useWindowRefresh(() => load(true), () => !loading.value && batch.value === null
  && abandoning.value === null && !sweeping.value && isdsPending.value === null, { partial: true })
</script>

<template>
  <section class="space-y-4">
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-lg font-semibold text-neutral-900">
          {{ t('payroll.submissions.queue.title') }}
        </h2>
        <p v-if="!targetSubmission" class="mt-1 max-w-2xl text-sm text-neutral-600">
          {{ t('payroll.submissions.queue.subtitle') }}
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <EnvironmentSwitch v-model="environmentModel" />
        <!--
          Bez tohohle běhu se hlásitelná změna zjistí jen tehdy, když někdo
          otevře kartu konkrétního zaměstnance — a osmidenní lhůta mezitím
          tiše uteče.
        -->
        <button
          type="button"
          :class="btnOutlineSm('neutral')"
          :disabled="sweeping || loading"
          data-test="queue-detect-changes"
          @click="detectChanges"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.search" />
          </svg>
          <span class="whitespace-nowrap">
            {{ sweeping
              ? t('payroll.submissions.queue.sweep_running')
              : t('payroll.submissions.queue.sweep') }}
          </span>
        </button>
        <button type="button" :class="btnOutlineSm('neutral')" :disabled="loading" @click="load()">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.cycle" />
          </svg>
          <span class="whitespace-nowrap">{{ t('common.refresh') }}</span>
        </button>
      </div>
    </header>

    <div v-if="error" class="rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-800">
      {{ error }}
    </div>
    <div
      v-if="refreezeNotice"
      class="rounded-lg border border-success-500/30 bg-success-50 p-3 text-sm text-success-800"
      data-test="queue-refreeze-notice"
      role="status"
    >
      {{ refreezeNotice }}
    </div>

    <div
      v-if="sweepResult"
      class="rounded-lg border border-neutral-200 bg-neutral-50 p-3 text-sm text-neutral-800"
      data-test="queue-sweep-result"
    >
      {{ sweepResult }}
    </div>

    <!-- Průběh dávky. Mrtvý spinner bez čísel je při stovce položek k ničemu. -->
    <div
      v-if="batch"
      class="rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm text-primary-900"
      data-test="queue-batch-progress"
    >
      {{ t('payroll.submissions.queue.batch_progress', {
        done: batch.done,
        total: batch.totalCount,
      }) }}
      <div class="mt-2 h-1.5 w-full overflow-hidden rounded bg-primary-100">
        <div
          class="h-full bg-primary-600 transition-all"
          :style="{ width: `${Math.round((batch.done / batch.totalCount) * 100)}%` }"
        />
      </div>
    </div>

    <div
      v-if="batchResult && !batch"
      :class="[
        'rounded-lg border p-3 text-sm',
        batchResult.failed === 0
          ? 'border-success-200 bg-success-50 text-success-800'
          : 'border-amber-200 bg-amber-50 text-amber-900',
      ]"
      data-test="queue-batch-result"
    >
      <p class="font-medium">
        {{ t('payroll.submissions.queue.batch_summary', {
          sent: batchResult.sent,
          failed: batchResult.failed,
        }) }}
      </p>
      <!--
        Co selhalo, se vypisuje jmenovitě i s důvodem. Souhrn „3 selhala" bez
        seznamu by účetní nechal hledat, která tři to byla.
      -->
      <ul v-if="batchResult.failures.length > 0" class="mt-2 space-y-1">
        <li v-for="failure in batchResult.failures" :key="failure.submission_id" class="text-xs">
          <span class="font-medium">#{{ failure.submission_id }}</span>
          - {{ failure.message }}
        </li>
      </ul>
    </div>

    <div
      v-if="isdsPending && !batch"
      class="rounded-lg border border-primary-200 bg-primary-50/40 p-3"
      data-test="queue-isds-pending"
    >
      <h3 class="mb-2 text-sm font-semibold text-neutral-900">
        {{ t('payroll.submissions.queue.isds_pending_title') }}
      </h3>
      <IsdsBatchSendMethods
        :key="isdsPending.ids.join(',')"
        :outbox-ids="isdsPending.ids"
        :environment="environment"
        :transport="isdsPending.transport"
        :gateway-start="dataBoxApi.gatewayStartPayroll"
        @sent="onIsdsSent"
      />
    </div>
    <div
      v-if="isdsSentSummary"
      class="rounded-lg border border-success-500/30 bg-success-50 p-3 text-sm text-success-800"
      data-test="queue-isds-sent"
    >
      {{ isdsSentSummary }}
    </div>

    <div v-if="!targetSubmission" class="grid grid-cols-2 gap-3 sm:grid-cols-5">
      <div class="rounded-xl border border-neutral-200 bg-surface p-3">
        <div class="text-xs uppercase text-neutral-500">
          {{ t('payroll.submissions.queue.summary_total') }}
        </div>
        <div class="mt-1 text-2xl font-semibold text-neutral-900">{{ summary.total }}</div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-surface p-3">
        <div class="text-xs uppercase text-neutral-500">
          {{ t('payroll.submissions.queue.summary_ready') }}
        </div>
        <div class="mt-1 text-2xl font-semibold text-success-800">{{ summary.ready }}</div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-surface p-3">
        <div class="text-xs uppercase text-neutral-500">
          {{ t('payroll.submissions.queue.summary_waiting') }}
        </div>
        <div class="mt-1 text-2xl font-semibold text-neutral-700" data-test="queue-summary-waiting">{{ summary.waiting }}</div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-surface p-3">
        <div class="text-xs uppercase text-neutral-500">
          {{ t('payroll.submissions.queue.summary_blocked') }}
        </div>
        <div class="mt-1 text-2xl font-semibold text-neutral-700">{{ summary.blocked }}</div>
      </div>
      <div class="rounded-xl border border-neutral-200 bg-surface p-3">
        <div class="text-xs uppercase text-neutral-500">
          {{ t('payroll.submissions.queue.summary_overdue') }}
        </div>
        <div class="mt-1 text-2xl font-semibold text-danger-700">{{ summary.overdue }}</div>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-3 rounded-xl border border-neutral-200 bg-surface p-3">
      <button v-if="targetSubmission" type="button" :class="btnOutlineSm('neutral')"
        data-test="queue-clear-target" :disabled="batch !== null" @click="emit('clear-target')">
        {{ t('payroll.submissions.queue.show_all_for_target', { id: targetSubmission }) }}
      </button>
      <label v-else class="flex items-center gap-2 text-sm">
        <span class="text-neutral-600">{{ t('payroll.submissions.queue.filter_agenda') }}</span>
        <select v-model="agendaFilter" class="rounded border-neutral-300 text-sm" data-test="queue-filter-agenda">
          <option :value="null">{{ t('payroll.submissions.queue.filter_all') }}</option>
          <option v-for="facet in agendas" :key="facet.agenda_code" :value="facet.agenda_code">
            {{ submissionAgendaLabel(facet.agenda_code) }} ({{ facet.count }})
          </option>
        </select>
      </label>
      <label v-if="!targetSubmission" class="flex items-center gap-2 text-sm">
        <span class="text-neutral-600">{{ t('payroll.submissions.queue.sort') }}</span>
        <select v-model="sort" class="rounded border-neutral-300 text-sm" data-test="queue-sort">
          <option value="due">{{ t('payroll.submissions.queue.sort_due') }}</option>
          <option value="agenda">{{ t('payroll.submissions.queue.sort_agenda') }}</option>
        </select>
      </label>

      <div class="ml-auto flex flex-wrap items-center gap-2">
        <span v-if="selectedCount > 0" class="text-sm text-neutral-600">
          {{ t('payroll.submissions.queue.selected', { count: selectedCount }) }}
        </span>
        <button
          type="button"
          :class="btnFilled('primary')"
          :disabled="selectedCount === 0 || batch !== null"
          data-test="queue-send-selected"
          @click="sendSelected"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path :d="ICONS.send" />
          </svg>
          <span class="whitespace-nowrap">
            {{ t('payroll.submissions.queue.send_selected', { count: selectedCount }) }}
          </span>
        </button>
      </div>
    </div>

    <div v-if="loading" class="space-y-2">
      <div class="h-16 animate-pulse rounded-xl bg-neutral-100" />
      <div class="h-16 animate-pulse rounded-xl bg-neutral-100" />
    </div>

    <EmptyState
      v-else-if="items.length === 0"
      :title="targetSubmission ? t('payroll.submissions.queue.target_missing', { id: targetSubmission }) : t('payroll.submissions.queue.empty_title')"
      :message="targetSubmission ? '' : t('payroll.submissions.queue.empty_description')"
    />

    <template v-else>
      <div class="hidden overflow-x-auto md:block">
        <table class="min-w-full divide-y divide-neutral-200 text-sm">
          <thead class="bg-neutral-50 text-left text-xs uppercase text-neutral-500">
            <tr>
              <th class="px-3 py-2">
                <input
                  type="checkbox"
                  :checked="allDispatchableSelected"
                  :disabled="dispatchable.length === 0 || batch !== null"
                  :aria-label="t('payroll.submissions.queue.select_all')"
                  data-test="queue-select-all"
                  @change="toggleAll"
                >
              </th>
              <th class="px-3 py-2">{{ t('payroll.submissions.queue.col_agenda') }}</th>
              <th class="px-3 py-2">{{ t('payroll.submissions.queue.col_subject') }}</th>
              <th class="px-3 py-2">{{ t('payroll.submissions.queue.col_period') }}</th>
              <th class="px-3 py-2">{{ t('payroll.submissions.queue.col_due') }}</th>
              <th class="px-3 py-2">{{ t('payroll.submissions.queue.col_status') }}</th>
              <th class="px-3 py-2 text-right">{{ t('payroll.submissions.queue.col_actions') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <template v-for="item in items" :key="item.submission_id">
            <tr
              :class="item.deadline.is_overdue ? 'bg-danger-50/50' : ''"
              data-test="queue-row"
            >
              <td class="px-3 py-2 align-top">
                <input
                  type="checkbox"
                  :checked="selected.has(item.submission_id)"
                  :disabled="!item.dispatch.dispatchable || batch !== null"
                  :title="item.dispatch.blocked_reason ?? undefined"
                  :aria-label="t('payroll.submissions.queue.select_row')"
                  data-test="queue-select-row"
                  @change="toggle(item)"
                >
              </td>
              <td class="px-3 py-2 align-top">
                <div class="font-medium text-neutral-900">
                  {{ submissionAgendaLabel(item.agenda_code) }}
                </div>
                <div
                  v-if="item.registration_action"
                  class="text-xs font-medium text-neutral-700"
                  data-test="queue-registration-action"
                >
                  {{ t(`payroll.submissions.queue.registration_action.${item.registration_action}`) }}
                </div>
                <div v-if="item.submission_kind !== 'regular'" class="text-xs text-neutral-500">
                  {{ submissionKindLabel(item.submission_kind) }}
                </div>
              </td>
              <td class="px-3 py-2 align-top text-neutral-700">
                <RouterLink
                  v-if="personLink(item)"
                  :to="personLink(item)!"
                  class="text-primary-700 hover:underline"
                  data-test="queue-subject-link"
                >
                  {{ item.subject_label ?? t('payroll.submissions.queue.open_person') }}
                </RouterLink>
                <template v-else>{{ item.subject_label ?? '—' }}</template>
              </td>
              <td class="px-3 py-2 align-top whitespace-nowrap text-neutral-700">
                <!-- Registrace nemá mzdové období: `period_start` je první den,
                     kdy jde podat (u nástupu 1. 9. to byl „srpen"). Rozhoduje
                     den události. -->
                {{ item.registration_action
                  ? formatDate(item.period_end)
                  : formatPeriod(item.period_start.slice(0, 7)) }}
              </td>
              <td class="px-3 py-2 align-top whitespace-nowrap">
                <div>{{ formatDate(item.due_on) }}</div>
                <span
                  v-if="!item.awaiting_response"
                  data-test="queue-due-label"
                  :class="['mt-1 inline-block rounded px-1.5 py-0.5 text-xs', deadlineClass(item)]"
                >
                  {{ dueLabel(item) }}
                </span>
              </td>
              <td class="px-3 py-2 align-top">
                <div class="text-neutral-800">
                  {{ submissionStatusLabel(item.submission_status) }}
                </div>
                <!--
                  Důvod, proč to nejde odeslat, stojí přímo u řádku — ne za
                  ikonkou a ne v tooltipu. Je to ta informace, kvůli které se
                  účetní na frontu dívá.
                -->
                <p
                  v-if="item.dispatch.blocked_reason"
                  class="mt-1 max-w-md text-xs text-neutral-600"
                  data-test="queue-blocked-reason"
                >
                  {{ item.dispatch.blocked_reason }}
                </p>
                <p
                  v-if="item.attempt?.error_message"
                  class="mt-1 max-w-md text-xs text-danger-700"
                  data-test="queue-attempt-error"
                >
                  {{ t('payroll.submissions.queue.last_attempt_failed', {
                    when: item.attempt.sent_at
                      ? formatUtcDateTime(item.attempt.sent_at)
                      : formatDateTime(item.created_at),
                    reason: item.attempt.error_message,
                  }) }}
                </p>
                <PayrollPossiblyDeliveredNotice
                  v-if="item.attempt?.status === 'possibly_delivered'"
                  class="mt-2 max-w-xl"
                  :environment="environment"
                  :submission-id="item.submission_id"
                  :error-code="item.attempt.error_code"
                  :correlation-reference="item.attempt.correlation_reference"
                  :can-write="canWrite"
                  import-mode="link"
                  @confirmed="load()"
                />
              </td>
              <td class="px-3 py-2 align-top text-right">
                <div class="flex flex-wrap items-center justify-end gap-2">
                  <PayrollDispatchModeSelect
                    v-if="item.dispatch.dispatchable"
                    :model-value="modeOf(item)"
                    :modes="item.dispatch.modes"
                    :primary-mode="item.dispatch.mode"
                    :disabled="batch !== null"
                    @update:model-value="mode => setMode(item, mode)"
                  />
                  <button
                    v-if="canContinueIsds(item)"
                    type="button"
                    :class="btnFilledSm('primary')"
                    :disabled="batch !== null"
                    data-test="queue-isds-continue"
                    @click="continueIsds(item)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.send" />
                    </svg>
                    <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.isds_continue') }}</span>
                  </button>
                  <button
                    v-else-if="!item.awaiting_response"
                    type="button"
                    :class="btnFilledSm('primary')"
                    :disabled="!item.dispatch.dispatchable || batch !== null"
                    :title="item.dispatch.blocked_reason ?? undefined"
                    data-test="queue-send"
                    @click="sendOne(item)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.send" />
                    </svg>
                    <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.send') }}</span>
                  </button>
                  <button
                    type="button"
                    :class="btnOutlineSm('neutral')"
                    :aria-expanded="expandedId === item.submission_id"
                    data-test="queue-detail-toggle"
                    @click="toggleDetail(item)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.eye" />
                    </svg>
                    <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.show_detail') }}</span>
                  </button>
                  <!--
                    Cesta ven z podání, které úřad nepřijal. Bez ní zůstane
                    povinnost trvale nepodatelná: odeslat nejde a nové podání
                    za totéž období databáze nepustí.
                  -->
                  <button
                    v-if="canAbandon(item)"
                    type="button"
                    :class="btnOutlineSm('danger')"
                    :disabled="abandoning !== null || batch !== null"
                    :title="t('payroll.submissions.queue.abandon_hint')"
                    data-test="queue-abandon"
                    @click="abandon(item)"
                  >
                    <span class="whitespace-nowrap">
                      {{ abandoning === item.submission_id
                        ? t('payroll.submissions.queue.abandoning')
                        : t('payroll.submissions.queue.abandon') }}
                    </span>
                  </button>
                  <button
                    v-if="canWithdraw(item)"
                    type="button"
                    :class="btnOutlineSm('danger')"
                    :disabled="withdrawing !== null || abandoning !== null || batch !== null"
                    :title="t('payroll.submissions.queue.withdraw_hint')"
                    data-test="queue-withdraw"
                    @click="withdraw(item)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.x" />
                    </svg>
                    <span class="whitespace-nowrap">
                      {{ withdrawing === item.submission_id
                        ? t('payroll.submissions.queue.withdrawing')
                        : t('payroll.submissions.queue.withdraw') }}
                    </span>
                  </button>
                </div>
              </td>
            </tr>
            <tr v-if="expandedId === item.submission_id" data-test="queue-detail-row">
              <td colspan="7" class="bg-neutral-50 px-3 py-3">
                <p v-if="expandedLoading" class="text-sm text-neutral-500">
                  {{ t('common.loading') }}
                </p>
                <p
                  v-if="expandedError"
                  class="mb-2 rounded-lg border border-danger-500/30 bg-danger-50 p-3 text-sm text-danger-700"
                  role="alert"
                  data-test="queue-detail-error"
                >
                  {{ expandedError }}
                </p>
                <template v-if="expandedDetail">
                  <h4 class="text-sm font-semibold text-neutral-900">
                    {{ t('payroll.submissions.overview.detail_artifacts', { count: expandedDetail.artifacts.length }) }}
                  </h4>
                  <button
                    v-if="item.registration_action === 'A1' && registrationArtifact"
                    type="button"
                    :class="[btnOutlineSm('primary'), 'mt-2']"
                    data-test="queue-regzec-preview"
                    @click="openRegistrationPreview(item)"
                  >
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                      <path :d="ICONS.eye" />
                    </svg>
                    <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.regzec_preview.open') }}</span>
                  </button>
                  <p v-if="expandedDetail.artifacts.length === 0" class="mt-2 text-sm text-neutral-500">
                    {{ t('payroll.submissions.overview.detail_none') }}
                  </p>
                  <ul v-else class="mt-2 flex flex-wrap gap-2">
                    <li v-for="artifact in expandedDetail.artifacts" :key="artifact.id">
                      <button
                        type="button"
                        :class="btnOutlineSm('neutral')"
                        :disabled="downloadingArtifactId !== null"
                        data-test="queue-artifact-download"
                        @click="downloadArtifact(artifact)"
                      >
                        <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                          <path :d="ICONS.download" />
                        </svg>
                        <span class="whitespace-nowrap">{{ artifactKindLabel(artifact.artifact_kind) }}</span>
                      </button>
                    </li>
                  </ul>
                </template>
              </td>
            </tr>
            </template>
          </tbody>
        </table>
      </div>

      <div class="grid gap-3 md:hidden">
        <article
          v-for="item in items"
          :key="item.submission_id"
          class="rounded-xl border border-neutral-200 bg-surface p-3"
        >
          <div class="flex items-start justify-between gap-2">
            <label class="flex items-start gap-2">
              <input
                type="checkbox"
                class="mt-1"
                :checked="selected.has(item.submission_id)"
                :disabled="!item.dispatch.dispatchable || batch !== null"
                @change="toggle(item)"
              >
              <span class="font-medium text-neutral-900">
                {{ submissionAgendaLabel(item.agenda_code) }}
              </span>
            </label>
            <span v-if="!item.awaiting_response" :class="['rounded px-1.5 py-0.5 text-xs', deadlineClass(item)]">
              {{ dueLabel(item) }}
            </span>
          </div>
          <dl class="mt-2 space-y-1 text-sm text-neutral-700">
            <div v-if="item.subject_label">
              <dt class="inline text-neutral-500">
                {{ t('payroll.submissions.queue.col_subject') }}:
              </dt>
              <dd class="inline">
                <RouterLink
                  v-if="personLink(item)"
                  :to="personLink(item)!"
                  class="text-primary-700 hover:underline"
                >
                  {{ item.subject_label }}
                </RouterLink>
                <template v-else>{{ item.subject_label }}</template>
              </dd>
            </div>
            <div>
              <dt class="inline text-neutral-500">
                {{ t('payroll.submissions.queue.col_due') }}:
              </dt>
              <dd class="inline"> {{ formatDate(item.due_on) }}</dd>
            </div>
            <div>
              <dt class="inline text-neutral-500">
                {{ t('payroll.submissions.queue.col_status') }}:
              </dt>
              <dd class="inline"> {{ submissionStatusLabel(item.submission_status) }}</dd>
            </div>
          </dl>
          <p v-if="item.dispatch.blocked_reason" class="mt-2 text-xs text-neutral-600">
            {{ item.dispatch.blocked_reason }}
          </p>
          <PayrollPossiblyDeliveredNotice
            v-if="item.attempt?.status === 'possibly_delivered'"
            class="mt-2"
            :environment="environment"
            :submission-id="item.submission_id"
            :error-code="item.attempt.error_code"
            :correlation-reference="item.attempt.correlation_reference"
            :can-write="canWrite"
            import-mode="link"
            @confirmed="load()"
          />
          <PayrollDispatchModeSelect
            v-if="item.dispatch.dispatchable"
            class="mt-2"
            :model-value="modeOf(item)"
            :modes="item.dispatch.modes"
            :primary-mode="item.dispatch.mode"
            :disabled="batch !== null"
            @update:model-value="mode => setMode(item, mode)"
          />
          <button
            v-if="canContinueIsds(item)"
            type="button"
            :class="[btnFilledSm('primary'), 'mt-3 w-full justify-center']"
            :disabled="batch !== null"
            @click="continueIsds(item)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.send" />
            </svg>
            <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.isds_continue') }}</span>
          </button>
          <button
            v-else-if="!item.awaiting_response"
            type="button"
            :class="[btnFilledSm('primary'), 'mt-3 w-full justify-center']"
            :disabled="!item.dispatch.dispatchable || batch !== null"
            @click="sendOne(item)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.send" />
            </svg>
            <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.send') }}</span>
          </button>
          <button
            type="button"
            :class="[btnOutlineSm('neutral'), 'mt-2 w-full justify-center']"
            :aria-expanded="expandedId === item.submission_id"
            @click="toggleDetail(item)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.eye" />
            </svg>
            <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.show_detail') }}</span>
          </button>
          <div v-if="expandedId === item.submission_id" class="mt-2 text-sm">
            <p v-if="expandedLoading" class="text-neutral-500">{{ t('common.loading') }}</p>
            <p v-if="expandedError" class="text-danger-700" role="alert">{{ expandedError }}</p>
            <div v-if="expandedDetail" class="flex flex-wrap gap-2">
              <button
                v-if="item.registration_action === 'A1' && registrationArtifact"
                type="button"
                :class="btnOutlineSm('primary')"
                @click="openRegistrationPreview(item)"
              >
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.eye" />
                </svg>
                <span class="whitespace-nowrap">{{ t('payroll.submissions.queue.regzec_preview.open') }}</span>
              </button>
              <button
                v-for="artifact in expandedDetail.artifacts"
                :key="artifact.id"
                type="button"
                :class="btnOutlineSm('neutral')"
                :disabled="downloadingArtifactId !== null"
                @click="downloadArtifact(artifact)"
              >
                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path :d="ICONS.download" />
                </svg>
                <span class="whitespace-nowrap">{{ artifactKindLabel(artifact.artifact_kind) }}</span>
              </button>
              <span v-if="expandedDetail.artifacts.length === 0" class="text-neutral-500">
                {{ t('payroll.submissions.overview.detail_none') }}
              </span>
            </div>
          </div>
          <button
            v-if="canAbandon(item)"
            type="button"
            :class="[btnOutlineSm('danger'), 'mt-2 w-full justify-center']"
            :disabled="abandoning !== null || batch !== null"
            @click="abandon(item)"
          >
            <span class="whitespace-nowrap">
              {{ abandoning === item.submission_id
                ? t('payroll.submissions.queue.abandoning')
                : t('payroll.submissions.queue.abandon') }}
            </span>
          </button>
          <button
            v-if="canWithdraw(item)"
            type="button"
            :class="[btnOutlineSm('danger'), 'mt-2 w-full justify-center']"
            :disabled="withdrawing !== null || abandoning !== null || batch !== null"
            :title="t('payroll.submissions.queue.withdraw_hint')"
            @click="withdraw(item)"
          >
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path :d="ICONS.x" />
            </svg>
            <span class="whitespace-nowrap">
              {{ withdrawing === item.submission_id
                ? t('payroll.submissions.queue.withdrawing')
                : t('payroll.submissions.queue.withdraw') }}
            </span>
          </button>
        </article>
      </div>

      <PaginationBar
        embedded
        :page="page"
        :per-page="PAGE_SIZE"
        :total="total"
        @update:page="(value: number) => { offset = (value - 1) * PAGE_SIZE; void load() }"
      />
    </template>
    <ProductionSendConfirmDialog
      v-if="sendConfirmRequest"
      :message="sendConfirmRequest.message"
      @confirm="settleSendConfirm(true)"
      @cancel="settleSendConfirm(false)"
    />
    <PayrollRegzecA1PreviewDialog
      v-if="registrationPreview"
      :submission="registrationPreview.submission"
      :artifact="registrationPreview.artifact"
      :employment-id="registrationPreview.employmentId"
      @close="registrationPreview = null"
    />
  </section>
</template>
