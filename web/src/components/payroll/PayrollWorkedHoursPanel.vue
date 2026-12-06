<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { payrollApi, type PayrollManualTimeSegment, type PayrollManualTimeSummaryRevision, type PayrollWorkedTime, type PayrollHourlyWagePreview, type PayrollTimeOverviewItem } from '@/api/payroll'
import PayrollHourlyEvidencePanel from './PayrollHourlyEvidencePanel.vue'
import PayrollHourlyWagePreviewView from './PayrollHourlyWagePreview.vue'
import { useToast } from '@/composables/useToast'
import { apiErrorMessage } from '@/api/errors'
import { formatPayrollDuration, parsePayrollDuration, parsePayrollDurationDraft } from '@/pages/payroll/payrollDuration'
import { formatDate, formatDateTime, formatMoneyMinor } from '@/composables/useFormat'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import PayrollSwitchToEntriesButton from './PayrollSwitchToEntriesButton.vue'

const props = defineProps<{
  employmentId: number
  fullName: string
  period: string
  hourlyPreview?: PayrollHourlyWagePreview | null
  hourlyEnabled?: boolean
  agreement?: boolean
  settlementOnly?: boolean
  canReadEvidence?: boolean
  value: PayrollWorkedTime
  closed: boolean
  canWrite: boolean
  canApprove: boolean
  canReopen: boolean
  /** Právo na zápis mzdových vstupů — „Počítat ze směn" ruší vstupy z importu. */
  canWriteInputs?: boolean
  drawer?: boolean
  canAdvance?: boolean
}>()
const emit = defineEmits<{ updated: []; advance: [] }>()
const { t } = useI18n()
const toast = useToast()
interface SegmentDraft {
  date_from: string
  date_to: string
  worked: string
  overtime: string
  days: string
  original: PayrollManualTimeSegment | null
}
const current = ref<PayrollWorkedTime>(props.value)
// Neschválený ruční souhrn server ve výpočtu nebere, uložené hodiny ale účetní vidět musí.
const displayedWorked = computed(() => current.value.worked_duration_units
  ?? (current.value.manual_summary?.segments.length
    ? current.value.manual_summary.segments.reduce((sum, segment) => sum + segment.worked_duration_units, 0)
    : null))
const segments = ref<SegmentDraft[]>([])
const segmentationChanged = ref(false)
const reason = ref('')
const replaceSource = ref(false)
const reopenReason = ref('')
const restoreReason = ref('')
const restoreSource = ref<'entries' | 'import_summary'>('entries')
const restoreConfirmed = ref(false)
const busy = ref(false)
const error = ref('')
const baseline = ref('')
const adoptedImportHash = ref<string | null>(null)
const historyOpen = ref(false)
const historyLoading = ref(false)
const history = ref<PayrollManualTimeSummaryRevision[] | null>(null)
const historyTruncated = ref(false)
const historyOffset = ref(0)
const historyError = ref('')
const inputClass = 'mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm disabled:bg-neutral-100 disabled:text-neutral-500'
const editable = computed(() => props.canWrite && !props.closed && current.value.month?.status !== 'approved')
const replacementRequired = computed(() => current.value.month?.id != null && current.value.month.work_source !== 'manual_summary')
/*
 * Důvod chce server jen u změny: při nahrazení jiného zdroje hodin a při
 * přepsání uloženého souhrnu. První zadání bez předchozí revize ho nepotřebuje,
 * server si doplní výchozí text a historie ho ukáže jako „Prvotní zadání".
 */
const reasonRequired = computed(() => replacementRequired.value || current.value.manual_summary !== null)
/** Chyba konkrétního úseku: hláška stojí u něj a vadné pole se zvýrazní. */
const segmentError = ref<{ index: number; field: 'worked' | 'overtime' | 'days'; message: string } | null>(null)
const approvalAvailable = computed(() => props.canApprove && !props.closed && current.value.month?.status === 'open' && current.value.month.work_source === 'manual_summary' && current.value.manual_summary !== null)
const reopenAvailable = computed(() => props.canReopen && !props.closed && current.value.month?.status === 'approved')
const dirty = computed(() => JSON.stringify([segments.value, reason.value, replaceSource.value]) !== baseline.value)
const premiumsPanel = ref<InstanceType<typeof PayrollHourlyEvidencePanel> | null>(null)
const pendingPremiums = computed(() => Boolean(premiumsPanel.value?.dirty || premiumsPanel.value?.saving))
defineExpose({
  dirty: computed(() => dirty.value || premiumsPanel.value?.dirty || reopenReason.value !== '' || restoreReason.value !== ''),
  busy: computed(() => busy.value || premiumsPanel.value?.saving),
})
const simpleApproval = computed(() => props.agreement && props.canReadEvidence && approvalAvailable.value)
const singleSegmentAgreement = computed(() => props.agreement && props.hourlyEnabled && !segmentationChanged.value && segments.value.length === 1)
const compactAgreement = computed(() => singleSegmentAgreement.value && !replacementRequired.value)
const extraHoursOpen = ref(false)
const baseEstimate = computed(() => {
  const rate = props.value.hourly_rate_minor
  const segment = segments.value[0]
  if ((!compactAgreement.value && !ordinaryImportedAgreement.value) || rate == null || !segment) return null
  const hours = parsePayrollDurationDraft(segment.worked, segment.original?.worked_duration_units)
  const overtime = parsePayrollDurationDraft(segment.overtime, segment.original?.overtime_duration_units)
  return hours === null || hours > 31 * 24 * 3000 || overtime !== 0 ? null : Math.round(rate * hours / 3000)
})
const showOvertime = computed(() => !compactAgreement.value || extraHoursOpen.value || parsePayrollDuration(segments.value[0].overtime) !== 0)
const premiumsNeedAttention = ref(false)
const finishingQuickApproval = ref(false)
const approvalItem = ref<PayrollTimeOverviewItem | null>(null)
const approvalLoading = ref(false)
const approvalError = ref('')
const savedBeforeApprovalError = ref(false)
const approvalDetailOpen = ref(false)
const absenceFreeConfirmed = ref(false)
const approvalFields = [
  { key: 'standard_fund_hours', label: 'standard_fund' },
  { key: 'agreed_fund_hours', label: 'agreed_fund' },
  { key: 'weekly_work_hours', label: 'weekly_work' },
  { key: 'worked_hours', label: 'worked' },
] as const
const approvalHours = ref({ standard_fund_hours: '', agreed_fund_hours: '', weekly_work_hours: '', worked_hours: '' })
const approvalPreview = computed(() => approvalItem.value?.jmhz_work_summary.preview ?? null)
function hasNoAbsenceExceptions(preview: typeof approvalPreview.value): boolean {
  return preview != null && preview.issues.length === 0 && preview.absence_types.length === 0
    && preview.suggestions.unworked_hours_occurred !== true && preview.suggestions.work_obstacles_occurred !== true
}
const approvalWithoutAbsences = computed(() => hasNoAbsenceExceptions(approvalPreview.value))
const approvalNeedsDetail = computed(() => approvalPreview.value !== null && !approvalWithoutAbsences.value)
const quickApprovalAvailable = computed(() => editable.value && props.canApprove && props.canReadEvidence
  && (compactAgreement.value || (ordinaryImportedAgreement.value && replaceSource.value))
  && !approvalNeedsDetail.value && !premiumsNeedAttention.value && parsePayrollDuration(segments.value[0].overtime) === 0)
const inlineApprovalReady = computed(() => approvalWithoutAbsences.value && absenceFreeConfirmed.value
  && approvalFields.every(({ key }) => approvalHours.value[key].trim() !== '')
  && !dirty.value && !busy.value && !pendingPremiums.value)
const importSuggestion = computed(() => editable.value && current.value.month?.work_source === 'import_summary'
  && segments.value.length === 1 ? current.value.import_suggestion ?? null : null)
const ordinaryImportedAgreement = computed(() => singleSegmentAgreement.value && adoptedImportHash.value !== null
  && importSuggestion.value?.ordinary_month_candidate === true)
const attendanceLink = computed(() => ({ name: 'payroll-time', query: { period: props.period, employment: String(props.employmentId), confirm_jmhz: '1' } }))
// Evidence příplatků se váže na otisk zdroje hodin; po změně hodin se musí načíst znovu.
const evidenceKey = computed(() => `${current.value.month?.revision_no ?? 0}:${current.value.month?.row_version ?? 0}:${current.value.manual_summary?.content_sha256 ?? ''}`)
const REASON_MAX_LENGTH = 450

/** Desetinný zápis (7.30 = 7,3 h) se snadno splete s H:MM, proto se ukazuje převod. */
function durationPreview(raw: string): string | null {
  const value = raw.trim()
  if (value === '' || value.includes(':')) return null
  const units = parsePayrollDuration(value)
  if (units === null) return null
  const minutes = units % 50 === 0 ? formatPayrollDuration(units) : null
  return minutes === null ? null : t('payroll.worked_hours.duration_preview', { value: minutes })
}

function hydrate(value: PayrollWorkedTime): void {
  current.value = value
  const savedSegments = value.manual_summary?.segments ?? []
  const savedRangesValid = savedSegments.length > 0 && savedSegments.every(saved =>
    value.suggested_segments.some(range => saved.date_from >= range.date_from && saved.date_to <= range.date_to),
  )
  // Jemnější, stále platné členění se nesmí při otevření panelu slít ani
  // vyprázdnit. Změněné hranice podmínek vyžadují nové lidské rozdělení.
  segmentationChanged.value = savedSegments.length > 0 && !savedRangesValid && value.suggested_segments.length > 0
  const ranges = savedRangesValid || value.suggested_segments.length === 0 ? savedSegments : value.suggested_segments
  const defaultOvertime = props.agreement && value.month?.id == null && value.manual_summary === null ? 0 : null
  segments.value = ranges.map(range => {
    const saved = value.manual_summary?.segments.find(segment => segment.date_from === range.date_from && segment.date_to === range.date_to) ?? null
    return { ...range, worked: formatPayrollDuration(saved?.worked_duration_units ?? null), overtime: formatPayrollDuration(saved ? saved.overtime_duration_units : defaultOvertime), days: saved?.worked_days == null ? '' : String(saved.worked_days), original: saved }
  })
  reason.value = ''
  replaceSource.value = false
  adoptedImportHash.value = null
  reopenReason.value = ''
  restoreReason.value = ''
  restoreConfirmed.value = false
  error.value = ''
  segmentError.value = null
  history.value = null
  historyOpen.value = false
  historyError.value = ''
  baseline.value = JSON.stringify([segments.value, reason.value, replaceSource.value])
}
hydrate(props.value)
watch(() => props.value, value => { if (!dirty.value && !busy.value) hydrate(value) })
watch(segments, () => { segmentError.value = null }, { deep: true })
watch(() => simpleApproval.value ? current.value.month?.row_version : null, (version) => {
  approvalItem.value = null
  approvalError.value = ''
  absenceFreeConfirmed.value = false
  if (version != null && !finishingQuickApproval.value) void loadApproval()
}, { immediate: true })

async function loadApproval(): Promise<PayrollTimeOverviewItem | null> {
  const version = current.value.month?.row_version
  if (!simpleApproval.value || version == null) return null
  approvalLoading.value = true
  approvalError.value = ''
  approvalItem.value = null
  absenceFreeConfirmed.value = false
  try {
    const result = await payrollApi.timeMonth(props.period, false, { limit: 1 }, props.employmentId)
    if (version !== current.value.month?.row_version) return null
    const item = result.items.find(row => row.employment.id === props.employmentId)
    if (!item || item.month.row_version !== version || item.month.status !== 'open' || item.month.work_source !== 'manual_summary') {
      approvalError.value = t('payroll.worked_hours.inline.changed')
      return null
    }
    approvalItem.value = item
    for (const { key } of approvalFields) approvalHours.value[key] = item.jmhz_work_summary.preview?.suggestions[key] ?? ''
    if (approvalNeedsDetail.value) approvalDetailOpen.value = true
    return item
  } catch (failure) {
    if (version === current.value.month?.row_version) approvalError.value = apiErrorMessage(failure, t('payroll.time.load_failed'))
    return null
  } finally {
    if (version === current.value.month?.row_version) approvalLoading.value = false
  }
}

async function approveInline(): Promise<void> {
  const item = approvalItem.value
  const preview = approvalPreview.value
  if (!simpleApproval.value || !item || !preview || !inlineApprovalReady.value) return
  busy.value = true
  approvalError.value = ''
  try {
    await approveMonth(item, preview)
    emit('updated')
  } catch (failure) {
    approvalError.value = apiErrorMessage(failure, t('payroll.time.approve_failed'))
  } finally {
    busy.value = false
  }
}

async function approveMonth(item: PayrollTimeOverviewItem, preview: NonNullable<typeof approvalPreview.value>): Promise<void> {
  const month = await payrollApi.approveTimeMonth(props.period, {
      employment_id: props.employmentId,
      row_version: item.month.row_version,
      jmhz_work_summary: {
        source_snapshot_sha256: preview.source_snapshot_sha256,
        standard_fund_hours: approvalHours.value.standard_fund_hours.trim(),
        agreed_fund_hours: approvalHours.value.agreed_fund_hours.trim(),
        weekly_work_hours: approvalHours.value.weekly_work_hours.trim(),
        worked_hours: approvalHours.value.worked_hours.trim(),
        unworked_hours_occurred: false,
        work_obstacles_occurred: false,
        unworked_total_hours: null,
        unworked_paid_hours: null,
        dpn_without_employer_compensation_hours: null,
        dpn_with_employer_compensation_hours: null,
        vacation_hours: null,
        care_hours: null,
        employee_obstacle_paid_hours: null,
        employer_obstacle_hours: null,
        maternity_hours: null,
        paternity_hours: null,
        parental_hours: null,
        unpaid_leave_hours: null,
        unexcused_hours: null,
        compensatory_time_off_hours: null,
      },
    })
  hydrate({ ...current.value, month: { ...month, work_source: 'manual_summary' }, jmhz_confirmed: true })
  savedBeforeApprovalError.value = false
  toast.success(t('payroll.time.approved'))
}

function adoptImportedHours(): void {
  const suggestion = importSuggestion.value
  const segment = segments.value[0]
  if (!suggestion || !segment || dirty.value || busy.value) return
  segment.worked = formatPayrollDuration(suggestion.worked_duration_units)
  segment.overtime = formatPayrollDuration(suggestion.overtime_duration_units)
  segment.days = suggestion.worked_days === null ? '' : String(suggestion.worked_days)
  adoptedImportHash.value = suggestion.content_sha256
  reason.value = t('payroll.worked_hours.import_reason')
}


async function loadHistory(offset = 0): Promise<void> {
  if (historyLoading.value) return
  historyLoading.value = true
  historyError.value = ''
  try {
    const response = await payrollApi.timeHistory(props.employmentId, { from: props.period, to: props.period, limit: 1, manual_summary_offset: offset })
    const month = response.items.find(item => item.period === props.period)
    history.value = month?.manual_summary_history ?? []
    historyTruncated.value = month?.manual_summary_history_truncated === true
    historyOffset.value = month?.manual_summary_history_offset ?? offset
  } catch (failure) { historyError.value = apiErrorMessage(failure, t('payroll.worked_hours.history_failed')) }
  finally { historyLoading.value = false }
}
function toggleHistory(): void {
  historyOpen.value = !historyOpen.value
  if (historyOpen.value && history.value === null) void loadHistory()
}

function rejectSegment(index: number, field: 'worked' | 'overtime' | 'days', message: string): void {
  segmentError.value = { index, field, message }
  void nextTick(() => document.querySelector<HTMLElement>(`[data-test="worked-hours-${field === 'worked' ? 'duration' : field}-${index}"]`)?.focus())
}
function segmentInputClass(index: number, field: 'worked' | 'overtime' | 'days'): string[] {
  return [inputClass, segmentError.value?.index === index && segmentError.value.field === field ? 'border-danger-500' : '']
}

async function saveHours(): Promise<boolean> {
  error.value = ''
  segmentError.value = null
  if (reasonRequired.value && reason.value.trim() === '') { error.value = t('payroll.worked_hours.reason_required'); return false }
  if (replacementRequired.value && !replaceSource.value) { error.value = t('payroll.worked_hours.replace_required'); return false }
  const payload: PayrollManualTimeSegment[] = []
  for (const [index, segment] of segments.value.entries()) {
    const worked = parsePayrollDurationDraft(segment.worked, segment.original?.worked_duration_units)
    const overtime = segment.overtime.trim() === '' ? null : parsePayrollDurationDraft(segment.overtime, segment.original?.overtime_duration_units)
    const days = segment.days.trim() === '' ? null : Number(segment.days)
    const span = (Date.parse(`${segment.date_to}T00:00:00Z`) - Date.parse(`${segment.date_from}T00:00:00Z`)) / 86400000 + 1
    if (worked === null || worked > span * 24 * 3000) { rejectSegment(index, 'worked', t('payroll.worked_hours.duration_invalid')); return false }
    if ((segment.overtime.trim() !== '' && overtime === null) || (overtime !== null && overtime > worked)) { rejectSegment(index, 'overtime', t('payroll.worked_hours.duration_invalid')); return false }
    if (days !== null && (!/^\d+$/.test(segment.days.trim()) || !Number.isSafeInteger(days) || days > span || ((worked === 0) !== (days === 0)))) { rejectSegment(index, 'days', t('payroll.worked_hours.days_invalid')); return false }
    payload.push({ date_from: segment.date_from, date_to: segment.date_to, worked_duration_units: worked, overtime_duration_units: overtime, worked_days: days })
  }
  if (payload.length === 0) { error.value = t('payroll.worked_hours.segments_missing'); return false }
  try {
    const result = await payrollApi.saveManualTimeSummary(props.period, {
      employment_id: props.employmentId, row_version: current.value.month?.row_version ?? 0,
      reason: reason.value.trim() === '' ? null : reason.value.trim(), replace_source: replacementRequired.value && replaceSource.value, segments: payload,
      ...(adoptedImportHash.value === null ? {} : { import_source_sha256: adoptedImportHash.value }),
    })
    hydrate({ ...current.value, month: { ...result.month, work_source: 'manual_summary' }, manual_summary: result.manual_summary, jmhz_confirmed: false,
      worked_duration_units: payload.reduce((sum, segment) => sum + segment.worked_duration_units, 0),
      overtime_duration_units: payload.some(segment => segment.overtime_duration_units === null) ? null : payload.reduce((sum, segment) => sum + (segment.overtime_duration_units ?? 0), 0),
      worked_days: payload.some(segment => segment.worked_days === null) ? null : payload.reduce((sum, segment) => sum + (segment.worked_days ?? 0), 0),
    })
    return true
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.worked_hours.save_failed'))
    return false
  }
}

async function save(approveOrdinary = false, advance = false): Promise<void> {
  if (!editable.value || busy.value || pendingPremiums.value || (approveOrdinary && !quickApprovalAvailable.value)) return
  busy.value = true
  finishingQuickApproval.value = approveOrdinary
  savedBeforeApprovalError.value = false
  approvalError.value = ''
  let updated = false
  let successful = false
  try {
    if (!approveOrdinary || dirty.value || current.value.manual_summary === null) {
      if (!await saveHours()) return
      updated = true
    }
    successful = true
    if (approveOrdinary) {
      await approveOrdinaryMonth()
      updated = true
    }
  } catch (failure) {
    approvalError.value = apiErrorMessage(failure, t('payroll.worked_hours.inline.quick_failed'))
    savedBeforeApprovalError.value = current.value.manual_summary !== null
    approvalDetailOpen.value = true
  } finally {
    finishingQuickApproval.value = false
    busy.value = false
    if (updated && successful && advance) emit('advance')
    else if (updated) emit('updated')
  }
}

async function approveOrdinaryMonth(): Promise<void> {
  const item = await loadApproval()
  const preview = item?.jmhz_work_summary.preview
  if (!item || !preview || !hasNoAbsenceExceptions(preview)
    || approvalFields.some(({ key }) => approvalHours.value[key].trim() === '')) {
    throw new Error(approvalError.value || t('payroll.worked_hours.inline.quick_needs_detail'))
  }
  const state = await payrollApi.hourlyEvidence(props.employmentId, props.period)
  const segment = state.segments_suggested[0]
  const stored = state.evidence?.premium_segments[0]
  if (state.work_source !== 'manual_summary' || !state.can_write || !state.work_source_hash
    || state.segments_suggested.length !== 1 || segment.overtime_duration_units !== 0
    || state.options.time_off_absences.length > 0) {
    throw new Error(t('payroll.worked_hours.inline.quick_needs_detail'))
  }
  if (state.row_version === 0) {
    await payrollApi.saveHourlyEvidence(props.employmentId, {
      period: props.period,
      row_version: 0,
      work_source_hash: state.work_source_hash,
      premium_segments: [{ date_from: segment.date_from, date_to: segment.date_to, night_duration_units: 0,
        weekend_duration_units: 0, holiday_work_duration_units: 0, holiday_work_days: [], overtime_work_days: [], difficult_exposures: [] }],
      nonworked_holidays: null,
      holiday_time_off_grants: null,
      overtime_time_off_allocations: null,
    })
  } else if (state.evidence?.premium_segments.length !== 1 || !stored
    || ('work_source_hash' in state.evidence && state.evidence.work_source_hash !== state.work_source_hash)
    || stored.date_from !== segment.date_from || stored.date_to !== segment.date_to
    || stored.night_duration_units !== 0 || stored.weekend_duration_units !== 0 || stored.holiday_work_duration_units !== 0
    || stored.difficult_exposures?.length !== 0 || stored.holiday_work_days.length > 0 || stored.overtime_work_days.length > 0
    || state.evidence.nonworked_holidays?.length || state.evidence.holiday_time_off_grants?.length
    || state.evidence.overtime_time_off_allocations?.length) {
    throw new Error(t('payroll.worked_hours.inline.quick_needs_detail'))
  }
  await approveMonth(item, preview)
}

async function restore(): Promise<void> {
  if (!editable.value || busy.value || !current.value.month || current.value.month.work_source === 'entries') return
  if (!restoreReason.value.trim()) { error.value = t('payroll.worked_hours.reason_required'); return }
  if (!restoreConfirmed.value) { error.value = t('payroll.worked_hours.replace_required'); return }
  busy.value = true
  error.value = ''
  try {
    const result = await payrollApi.restoreTimeWorkSource(props.period, {
      employment_id: props.employmentId, row_version: current.value.month.row_version,
      reason: restoreReason.value.trim(), replace_source: true, source: restoreSource.value,
    })
    hydrate({ ...current.value, month: { ...result.month, work_source: restoreSource.value }, manual_summary: null, worked_duration_units: null, overtime_duration_units: null, worked_days: null, jmhz_confirmed: false })
    emit('updated')
  } catch (failure) { error.value = apiErrorMessage(failure, t('payroll.worked_hours.save_failed')) }
  finally { busy.value = false }
}

async function reopen(): Promise<void> {
  if (!reopenAvailable.value || busy.value) return
  if (reopenReason.value.trim() === '') { error.value = t('payroll.worked_hours.reason_required'); return }
  busy.value = true
  error.value = ''
  try {
    const month = await payrollApi.reopenTimeMonth(props.period, { employment_id: props.employmentId, row_version: current.value.month!.row_version, reason: reopenReason.value.trim() })
    hydrate({ ...current.value, month: { ...month, work_source: current.value.month!.work_source }, jmhz_confirmed: false })
    emit('updated')
  } catch (failure) { error.value = apiErrorMessage(failure, t('payroll.worked_hours.reopen_failed')) }
  finally { busy.value = false }
}
</script>

<template>
  <section :class="drawer ? '' : 'max-w-4xl p-4 sm:p-5'" tabindex="-1" data-test="worked-hours-panel">
    <div v-if="!drawer" class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="font-semibold text-neutral-900">{{ settlementOnly ? t('payroll.hourly_preview.settlement_title') : t('payroll.worked_hours.title', { name: fullName }) }}<span v-if="settlementOnly"> · {{ fullName }}</span></h3>
      <span v-if="value.hourly_rate_minor != null" class="text-sm font-medium text-neutral-700">{{ t('payroll.quick_inputs.hours_view.rate', { amount: formatMoneyMinor(value.hourly_rate_minor) }) }}</span>
    </div>
    <PayrollHourlyWagePreviewView v-if="settlementOnly && hourlyPreview" :value="hourlyPreview" />
    <template v-if="!settlementOnly">
    <p v-if="!compactAgreement && !closed" class="mt-2 text-xs text-neutral-600">{{ t('payroll.worked_hours.scope_hint') }}</p>
    <p v-if="!closed" class="mt-2 text-xs font-medium text-neutral-700" data-test="worked-hours-current">
      {{ t(!current.month?.id ? 'payroll.worked_hours.source_none' : current.month.work_source === 'manual_summary' ? 'payroll.worked_hours.source_manual' : current.month.work_source === 'import_summary' ? 'payroll.worked_hours.source_import' : 'payroll.worked_hours.source_attendance') }} ·
      {{ t(current.month?.status === 'approved' ? 'payroll.worked_hours.approved' : 'payroll.worked_hours.unapproved') }} ·
      {{ t('payroll.worked_hours.worked') }}: {{ displayedWorked === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(displayedWorked) }}
      <span v-if="current.month && !compactAgreement"> · {{ t('payroll.worked_hours.revision', { number: current.month.revision_no }) }}</span>
    </p>
    <p v-if="!closed && !current.jmhz_confirmed && !simpleApproval && !compactAgreement" class="mt-2 text-xs text-warning-800" data-test="worked-hours-jmhz-pending">{{ t('payroll.worked_hours.jmhz_pending_hint') }}</p>
    <RouterLink v-if="(!closed || !current.manual_summary) && !simpleApproval && !compactAgreement" :to="attendanceLink" class="mt-1 inline-block text-xs font-medium text-payroll-700 underline" data-test="worked-hours-jmhz-link">{{ t('payroll.worked_hours.jmhz_link') }}</RouterLink>
    <div v-if="closed" class="mt-3 flex flex-wrap items-baseline gap-x-6 gap-y-1 text-sm text-neutral-700">
      <span class="font-medium text-neutral-900" data-test="worked-hours-current">{{ t('payroll.worked_hours.worked_short') }} · {{ displayedWorked === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(displayedWorked) }}</span>
      <span class="text-xs">{{ t('payroll.worked_hours.closed') }}</span>
    </div>
    <p v-else-if="current.month?.status === 'approved'" class="mt-2 text-xs text-neutral-600">{{ t('payroll.worked_hours.reopen_hint') }}</p>
    <details v-if="!editable && current.manual_summary" class="mt-3 rounded-lg border border-neutral-200 p-3 text-xs" data-test="worked-hours-saved-segments">
      <summary class="cursor-pointer font-medium">{{ t('payroll.worked_hours.saved_details') }}</summary>
      <div v-for="segment in current.manual_summary.segments" :key="`${segment.date_from}:${segment.date_to}`" class="mt-2 text-neutral-700">
        <p class="font-medium">{{ formatDate(segment.date_from) }} — {{ formatDate(segment.date_to) }}</p>
        <p>{{ t('payroll.worked_hours.worked') }}: {{ formatPayrollDuration(segment.worked_duration_units) }}</p>
        <p>{{ t('payroll.worked_hours.overtime') }}: {{ segment.overtime_duration_units === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(segment.overtime_duration_units) }}</p>
        <p>{{ t('payroll.worked_hours.days') }}: {{ segment.worked_days ?? t('payroll.worked_hours.unknown') }}</p>
      </div>
      <p class="mt-2 break-words">{{ t('payroll.worked_hours.reason') }}: {{ current.manual_summary.reason || t('payroll.worked_hours.initial_reason') }}</p>
      <RouterLink v-if="closed && !compactAgreement" :to="attendanceLink" class="mt-2 inline-block font-medium text-payroll-700 underline" data-test="worked-hours-jmhz-link">{{ t('payroll.worked_hours.jmhz_link') }}</RouterLink>
    </details>
    <div v-if="editable" class="mt-3 space-y-3">
      <p v-if="!compactAgreement" class="text-xs text-neutral-600">{{ t('payroll.worked_hours.input_hint') }}</p>
      <div v-if="importSuggestion" class="flex flex-wrap items-center gap-2">
        <button type="button" :class="btnOutlineSm('primary')" data-test="worked-hours-prefill-import" :disabled="dirty || busy" @click="adoptImportedHours">{{ t('payroll.worked_hours.import_prefill') }}</button>
        <p class="text-xs text-neutral-600">{{ t('payroll.worked_hours.import_prefill_hint') }}</p>
        <p v-if="canWriteInputs" class="basis-full text-xs text-neutral-600">
          {{ t('payroll.worked_hours.import_cancel_hint') }}
          <RouterLink
            :to="{ name: 'payroll-components', query: { tab: 'inputs', period, employment: String(employmentId) } }"
            class="ml-1 font-medium text-payroll-700 underline"
            data-test="worked-hours-import-inputs"
          >{{ t('payroll.quick_inputs.managed_summary_link') }}</RouterLink>
        </p>
      </div>
      <div v-if="segmentationChanged" class="rounded-lg border border-warning-200 bg-warning-50 p-3 text-xs text-warning-800" data-test="worked-hours-segmentation-warning">
        <p>{{ t('payroll.worked_hours.segmentation_changed') }}</p>
        <ul class="mt-2 space-y-1">
          <li v-for="segment in current.manual_summary?.segments ?? []" :key="`${segment.date_from}:${segment.date_to}`">{{ formatDate(segment.date_from) }} — {{ formatDate(segment.date_to) }}: {{ formatPayrollDuration(segment.worked_duration_units) }}</li>
        </ul>
      </div>

      <div v-for="(segment, index) in segments" :key="`${segment.date_from}:${segment.date_to}`" class="rounded-lg border border-neutral-200 bg-surface p-3" data-test="worked-hours-segment">
        <p class="text-xs font-medium text-neutral-700">{{ formatDate(segment.date_from) }} — {{ formatDate(segment.date_to) }}</p>
        <div class="mt-2 grid gap-3" :class="showOvertime ? 'sm:grid-cols-3' : 'sm:max-w-lg sm:grid-cols-2'">
          <label class="leading-5" :class="compactAgreement ? 'text-sm font-semibold text-neutral-900' : 'text-xs text-neutral-600'">{{ t('payroll.worked_hours.worked') }}
            <input v-model="segment.worked" inputmode="decimal" :class="segmentInputClass(index, 'worked')" :placeholder="compactAgreement ? t('payroll.worked_hours.example_hours') : undefined" :aria-invalid="segmentError?.index === index && segmentError.field === 'worked'" :disabled="busy" :data-test="`worked-hours-duration-${index}`">
            <span v-if="durationPreview(segment.worked)" class="mt-1 block text-neutral-500" :data-test="`worked-hours-duration-preview-${index}`">{{ durationPreview(segment.worked) }}</span>
          </label>
          <div v-show="showOvertime" class="text-xs leading-5 text-neutral-600">
            <label class="block">{{ t('payroll.worked_hours.overtime') }}
              <input v-model="segment.overtime" inputmode="decimal" :class="segmentInputClass(index, 'overtime')" :aria-invalid="segmentError?.index === index && segmentError.field === 'overtime'" :disabled="busy" :data-test="`worked-hours-overtime-${index}`">
              <span v-if="durationPreview(segment.overtime)" class="mt-1 block text-neutral-500">{{ durationPreview(segment.overtime) }}</span>
              <span v-if="hourlyEnabled && !ordinaryImportedAgreement && segment.overtime.trim() === ''" class="mt-1 block text-neutral-500">{{ t('payroll.worked_hours.overtime_zero_hint') }}</span>
            </label>
            <button v-if="ordinaryImportedAgreement && segment.overtime.trim() === ''" type="button" class="mt-1 text-payroll-700 underline" :disabled="busy" data-test="worked-hours-confirm-zero-overtime" @click="segment.overtime = '0:00'">{{ t('payroll.worked_hours.no_overtime') }}</button>
          </div>
          <label class="text-xs leading-5 text-neutral-600">{{ t('payroll.worked_hours.days') }}
            <input v-model="segment.days" inputmode="numeric" :class="segmentInputClass(index, 'days')" :aria-invalid="segmentError?.index === index && segmentError.field === 'days'" :disabled="busy" :data-test="`worked-hours-days-${index}`">
          </label>
        </div>
        <p v-if="segmentError?.index === index" role="alert" class="mt-2 text-xs text-danger-700" :data-test="`worked-hours-segment-error-${index}`">{{ segmentError.message }}</p>
      </div>
      <p v-if="baseEstimate !== null" class="text-sm text-neutral-700" data-test="worked-hours-base-estimate">{{ t('payroll.worked_hours.base_estimate', { amount: formatMoneyMinor(baseEstimate) }) }}</p>
      <label v-if="replacementRequired" class="flex items-start gap-2 text-xs text-warning-800"><input v-model="replaceSource" type="checkbox" class="mt-0.5 rounded border-neutral-300 text-warning-600" :disabled="busy" data-test="worked-hours-replace">{{ t('payroll.worked_hours.replace_hint') }}</label>
      <button v-if="compactAgreement" type="button" class="inline-flex items-center gap-1 text-xs font-medium text-payroll-700" :aria-expanded="extraHoursOpen" data-test="worked-hours-extra" @click="extraHoursOpen = !extraHoursOpen">
        <svg class="h-3.5 w-3.5" :class="{ 'rotate-180': extraHoursOpen }" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
        {{ t('payroll.worked_hours.extra') }}
      </button>
      <label v-show="!compactAgreement || extraHoursOpen || (reasonRequired && dirty)" class="block text-xs text-neutral-600">{{ t('payroll.worked_hours.reason') }}<RequiredMark v-if="reasonRequired" />
        <input v-model="reason" :maxlength="REASON_MAX_LENGTH" :class="inputClass" :disabled="busy" data-test="worked-hours-reason">
        <span v-if="!reasonRequired" class="mt-1 block text-neutral-500" data-test="worked-hours-reason-optional">{{ t('payroll.worked_hours.reason_optional_first') }}</span>
      </label>
      <div class="flex flex-wrap items-center gap-2">
        <button v-if="quickApprovalAvailable || finishingQuickApproval" type="button" :class="btnFilledSm('success')" :disabled="busy || pendingPremiums" :aria-describedby="`worked-hours-quick-hint-${employmentId}`" data-test="worked-hours-save-and-approve" @click="save(true)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t(finishingQuickApproval ? 'payroll.worked_hours.inline.quick_saving' : savedBeforeApprovalError && !dirty ? 'payroll.worked_hours.inline.quick_retry' : 'payroll.worked_hours.inline.quick_approve') }}</button>
        <button type="button" :class="quickApprovalAvailable || finishingQuickApproval ? btnOutlineSm('neutral') : btnFilledSm('primary')" :disabled="busy || pendingPremiums || (compactAgreement && current.manual_summary !== null && !dirty)" data-test="worked-hours-save" @click="save()"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t(compactAgreement ? 'payroll.worked_hours.save_only' : 'payroll.worked_hours.save') }}</button>
        <button v-if="canAdvance" type="button" :class="btnOutlineSm('neutral')" :disabled="busy || pendingPremiums || (!quickApprovalAvailable && current.manual_summary !== null && !dirty)" data-test="worked-hours-save-next" @click="save(quickApprovalAvailable, true)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>{{ t(quickApprovalAvailable ? 'payroll.worked_hours.approve_next' : 'payroll.worked_hours.save_next') }}</button>
      </div>
      <p v-if="pendingPremiums || quickApprovalAvailable || finishingQuickApproval" :id="`worked-hours-quick-hint-${employmentId}`" class="text-xs text-neutral-600">{{ t(pendingPremiums ? 'payroll.worked_hours.pending_premiums' : 'payroll.worked_hours.inline.quick_hint') }}</p>
    </div>
    <div v-if="approvalError" class="mt-3 space-y-1 rounded-md border border-warning-200 bg-warning-50 p-3 text-xs text-warning-900" role="alert" data-test="worked-hours-approval-error">
      <p v-if="savedBeforeApprovalError" class="font-semibold">{{ t('payroll.worked_hours.inline.saved_pending') }}</p>
      <p>{{ approvalError }}</p>
      <button v-if="!savedBeforeApprovalError" type="button" class="font-medium underline" :disabled="busy || approvalLoading" @click="loadApproval">{{ t('payroll.worked_hours.history_retry') }}</button>
    </div>
    <p v-if="premiumsNeedAttention && editable && compactAgreement" class="mt-3 text-xs font-medium text-warning-800" data-test="worked-hours-premium-attention">{{ t('payroll.worked_hours.inline.premium_attention') }}</p>
    </template>
    <PayrollHourlyEvidencePanel v-if="hourlyEnabled && canReadEvidence" :key="evidenceKey" ref="premiumsPanel" :employment-id="employmentId" :period="period" :can-write="canWrite && !closed" :compact="closed || (compactAgreement && !settlementOnly)" :quick-no-premiums="agreement && current.month?.status === 'open' && current.month.work_source === 'manual_summary'" @attention="premiumsNeedAttention = $event" @updated="emit('updated')" />
    <template v-if="!settlementOnly">
    <!--
      Import → směny jedním krokem: zruší neschválené vstupy z importu a přepne
      zdroj. Obecná změna zdroje níž by na těch vstupech spadla. Vztah bez
      hodinové odměny a měsíční mzdy může vstupy ponechat.
    -->
    <div v-if="editable && current.month?.id != null && current.month.work_source === 'import_summary' && (canWriteInputs || current.import_amounts_keepable)" class="mt-3 flex flex-wrap items-center gap-2 rounded-lg border border-warning-200 bg-warning-50 p-3" data-test="worked-hours-switch-to-entries">
      <p class="min-w-0 flex-1 text-xs text-warning-800">{{ t(current.import_amounts_keepable ? 'payroll.worked_hours.switch_to_entries.keep.hint' : 'payroll.worked_hours.switch_to_entries.hint') }}</p>
      <PayrollSwitchToEntriesButton
        v-if="current.import_amounts_keepable"
        keep-import-inputs
        :employment-id="employmentId"
        :period="period"
        :month-row-version="current.month.row_version"
        :name="fullName"
        :published-shift-count="current.published_shift_count ?? 0"
        :entry-count="0"
        @switched="emit('updated')"
      />
      <PayrollSwitchToEntriesButton
        v-else-if="canWriteInputs"
        :employment-id="employmentId"
        :period="period"
        :month-row-version="current.month.row_version"
        :name="fullName"
        :published-shift-count="current.published_shift_count ?? 0"
        :entry-count="0"
        @switched="emit('updated')"
      />
    </div>
    <details v-if="editable && current.month && current.month.work_source !== 'entries'" class="mt-3 rounded-lg border border-warning-200 p-3" data-test="worked-hours-restore-panel">
      <summary class="cursor-pointer text-xs font-medium text-warning-800">{{ t('payroll.worked_hours.restore_title') }}</summary>
      <div class="mt-2 grid gap-3 sm:grid-cols-2">
        <label class="text-xs text-neutral-600">{{ t('payroll.worked_hours.restore_source') }}
          <select v-model="restoreSource" :class="inputClass" :disabled="busy" data-test="worked-hours-restore-source">
            <option v-for="source in (current.available_sources ?? ['entries']).filter(source => source !== current.month?.work_source)" :key="source" :value="source">{{ t(source === 'import_summary' ? 'payroll.worked_hours.source_import' : 'payroll.worked_hours.source_attendance') }}</option>
          </select>
        </label>
        <label class="text-xs text-neutral-600">{{ t('payroll.worked_hours.reason') }}<input v-model="restoreReason" :maxlength="REASON_MAX_LENGTH" :class="inputClass" :disabled="busy" data-test="worked-hours-restore-reason"></label>
      </div>
      <label class="mt-2 flex items-start gap-2 text-xs text-warning-800"><input v-model="restoreConfirmed" type="checkbox" :disabled="busy" class="mt-0.5 rounded border-neutral-300 text-warning-600" data-test="worked-hours-restore-confirm">{{ t('payroll.worked_hours.restore_hint') }}</label>
      <button type="button" :class="[btnOutlineSm('warning'), 'mt-2 whitespace-nowrap']" :disabled="busy" data-test="worked-hours-restore" @click="restore"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('payroll.worked_hours.restore') }}</button>
    </details>
    <details v-if="simpleApproval" :open="!compactAgreement || approvalDetailOpen" class="mt-3 rounded-lg border border-neutral-200 bg-surface p-3" data-test="worked-hours-approval-details" @toggle="approvalDetailOpen = ($event.target as HTMLDetailsElement).open">
      <summary class="cursor-pointer text-sm font-semibold text-neutral-900">{{ t('payroll.worked_hours.inline.title') }}</summary>
      <form class="mt-3 space-y-3" data-test="worked-hours-inline-approval" @submit.prevent="approveInline">
      <p v-if="approvalLoading" class="text-xs text-neutral-600" role="status">{{ t('common.loading') }}</p>
      <template v-else-if="approvalWithoutAbsences">
        <p class="text-xs text-neutral-600">{{ t('payroll.time.jmhz.hint') }}</p>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <label v-for="field in approvalFields" :key="field.key" class="text-xs text-neutral-700">
            {{ t(`payroll.time.jmhz.${field.label}`) }}
            <span v-if="field.key === 'weekly_work_hours' && approvalHours[field.key] === '99'" class="mt-1 block">{{ t('payroll.time.jmhz.weekly_work_not_stated') }}</span>
            <input v-else v-model="approvalHours[field.key]" :class="inputClass" inputmode="decimal" :disabled="busy || dirty" :data-test="`worked-hours-approval-${field.key}`">
          </label>
        </div>
        <label class="flex items-start gap-2 text-xs text-neutral-700">
          <input v-model="absenceFreeConfirmed" type="checkbox" class="mt-0.5 rounded border-neutral-300" :disabled="busy || dirty" data-test="worked-hours-no-absences">
          {{ t('payroll.worked_hours.inline.no_absences') }}
        </label>
        <button type="submit" :class="quickApprovalAvailable ? btnOutlineSm('success') : btnFilledSm('success')" :disabled="!inlineApprovalReady" data-test="worked-hours-approve-inline"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('payroll.worked_hours.inline.approve') }}</button>
      </template>
      <template v-else-if="!approvalError || approvalNeedsDetail">
        <p class="text-xs text-warning-800">{{ t('payroll.worked_hours.inline.needs_detail') }}</p>
        <ul v-if="approvalPreview?.issues.length" class="list-inside list-disc text-xs text-warning-800" data-test="worked-hours-approval-issues">
          <li v-for="(issue, index) in approvalPreview.issues" :key="index">{{ issue.message }}</li>
        </ul>
      </template>
      <RouterLink :to="attendanceLink" class="inline-block text-xs font-medium text-payroll-700 underline">{{ t('payroll.worked_hours.inline.open_details') }}</RouterLink>
      </form>
    </details>
    <div v-else-if="approvalAvailable" class="mt-3 flex flex-wrap items-center gap-2">
      <RouterLink :to="attendanceLink" :class="[btnFilledSm('success'), 'whitespace-nowrap', busy || dirty ? 'pointer-events-none opacity-50' : '']" :aria-disabled="busy || dirty" data-test="worked-hours-approve"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('payroll.worked_hours.approve') }}</RouterLink>
      <p class="text-xs text-neutral-500">{{ t('payroll.worked_hours.approve_hint') }}</p>
    </div>
    <details v-if="reopenAvailable" class="mt-3 rounded-lg border border-neutral-200 p-3">
      <summary class="cursor-pointer text-xs font-medium text-neutral-700">{{ t('payroll.worked_hours.reopen') }}</summary>
      <div class="mt-2 flex flex-wrap items-end gap-2">
      <label class="min-w-48 flex-1 text-xs text-neutral-600">{{ t('payroll.worked_hours.reopen_reason') }}<input v-model="reopenReason" maxlength="500" :class="inputClass" :disabled="busy" data-test="worked-hours-reopen-reason"></label>
      <button type="button" :class="[btnOutlineSm('warning'), 'whitespace-nowrap']" :disabled="busy" data-test="worked-hours-reopen" @click="reopen"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('payroll.worked_hours.reopen') }}</button>
      </div>
    </details>
    <details v-if="hourlyPreview && (compactAgreement || closed || drawer)" :open="!closed && !hourlyPreview.complete && current.month?.id != null" class="mt-3 rounded-lg border border-neutral-200 bg-surface p-3" data-test="worked-hours-wage-preview">
      <summary class="cursor-pointer text-xs font-medium text-neutral-800">
        {{ t('payroll.hourly_preview.title') }}
        <span v-if="hourlyPreview.payable_total_minor !== null" class="ml-1 font-semibold tabular-nums" data-test="hourly-preview-total">· {{ formatMoneyMinor(hourlyPreview.payable_total_minor) }}</span>
      </summary>
      <p v-if="dirty" class="mt-2 text-xs text-neutral-600">{{ t('payroll.hourly_preview.saved_evidence') }}</p>
      <PayrollHourlyWagePreviewView :value="hourlyPreview" embedded />
    </details>
    <PayrollHourlyWagePreviewView v-else-if="hourlyPreview" :value="hourlyPreview" />
    <div class="mt-3 border-t border-neutral-200 pt-3">
      <button type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" :disabled="historyLoading" data-test="worked-hours-history-open" @click="toggleHistory"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.doc" /></svg>{{ t('payroll.worked_hours.history') }}</button>
      <div v-if="historyOpen" class="mt-2 space-y-2" data-test="worked-hours-history">
        <p v-if="historyLoading" class="text-xs text-neutral-500">{{ t('common.loading') }}</p>
        <p v-if="historyError" role="alert" class="text-xs text-danger-700">{{ historyError }} <button type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" @click="loadHistory(historyOffset)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('payroll.worked_hours.history_retry') }}</button></p>
        <p v-if="history?.length === 0" class="text-xs text-neutral-500">{{ t('payroll.worked_hours.history_empty') }}</p>
        <p v-if="historyTruncated" class="text-xs text-warning-800">{{ t('payroll.worked_hours.history_truncated') }}</p>
        <details v-for="revision in history ?? []" :key="revision.id" class="rounded-lg border border-neutral-200 bg-surface p-3 text-xs" data-test="worked-hours-history-revision">
          <summary class="cursor-pointer font-medium text-neutral-700">{{ t('payroll.worked_hours.revision', { number: revision.time_month_revision_no }) }} · {{ formatDateTime(revision.created_at) }} · {{ revision.created_by_name ?? t('payroll.worked_hours.unknown') }}</summary>
          <p class="mt-2 break-words">{{ t('payroll.worked_hours.reason') }}: {{ revision.reason || t('payroll.worked_hours.initial_reason') }}</p>
          <div v-for="segment in revision.segments" :key="`${segment.date_from}:${segment.date_to}`" class="mt-2 border-t border-neutral-100 pt-2">
            <p>{{ formatDate(segment.date_from) }} — {{ formatDate(segment.date_to) }}</p>
            <p>{{ t('payroll.worked_hours.worked') }}: {{ formatPayrollDuration(segment.worked_duration_units) }}</p>
            <p>{{ t('payroll.worked_hours.overtime') }}: {{ segment.overtime_duration_units === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(segment.overtime_duration_units) }}</p>
            <p>{{ t('payroll.worked_hours.days') }}: {{ segment.worked_days ?? t('payroll.worked_hours.unknown') }}</p>
          </div>
        </details>
        <div v-if="historyOffset > 0 || historyTruncated" class="flex flex-wrap gap-2">
          <button v-if="historyOffset > 0" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" :disabled="historyLoading" data-test="worked-hours-history-newer" @click="loadHistory(Math.max(0, historyOffset - 20))"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>{{ t('payroll.worked_hours.history_newer') }}</button>
          <button v-if="historyTruncated" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" :disabled="historyLoading" data-test="worked-hours-history-older" @click="loadHistory(historyOffset + 20)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>{{ t('payroll.worked_hours.history_older') }}</button>
        </div>
      </div>
    </div>
    <p v-if="error" role="alert" class="mt-3 rounded-md border border-danger-200 bg-danger-50 p-3 text-xs text-danger-700" data-test="worked-hours-error">{{ error }}</p>
    </template>
  </section>
</template>
