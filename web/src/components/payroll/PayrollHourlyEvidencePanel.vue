<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollHourlyAutomaticKey, type PayrollHourlyEvidenceResponse, type PayrollHourlyPremiumSegment, type PayrollHourlyHolidayEvidence } from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import { formatPayrollDuration, parsePayrollDurationDraft } from '@/pages/payroll/payrollDuration'
import { formatDate, formatDateTime } from '@/composables/useFormat'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'
const props = defineProps<{ employmentId: number; period: string; canWrite: boolean; quickNoPremiums?: boolean; compact?: boolean }>()
const emit = defineEmits<{ updated: []; attention: [required: boolean] }>()
const { t } = useI18n()
interface SegmentDraft {
  from: string; to: string; night: string; weekend: string; holiday: string
  holidayDays: Array<{ date: string; hours: string; original: number | null }>
  overtimeDays: Array<{ date: string; hours: string; original: number | null }>
  overtimeRequired: boolean
  overtimeUnits: number | null
  difficultyConfirmed: boolean
  exposures: Array<{ hours: string; factors: string; original: number | null }>
  original: PayrollHourlyPremiumSegment | null
}
const state = ref<PayrollHourlyEvidenceResponse | null>(null)
const segments = ref<SegmentDraft[]>([])
const editable = computed(() => props.canWrite && state.value?.can_write !== false)
// Server posoudil výslovnou nulu sám: nárok v měsíci objektivně vzniknout nemůže.
const automatic = computed<Partial<Record<PayrollHourlyAutomaticKey, string>>>(() => {
  const value = state.value?.automatic_assessment
  return !value || Array.isArray(value) ? {} : value
})
function isAutomatic(key: PayrollHourlyAutomaticKey): boolean {
  const rows = key === 'nonworked_holidays' ? holidays.value : key === 'holiday_time_off_grants' ? grants.value : overtimeAllocations.value
  return automatic.value[key] !== undefined && rows.length === 0
}
function automaticText(key: PayrollHourlyAutomaticKey): string {
  return t('payroll.hourly_evidence.automatic', { rule: t(`payroll.hourly_evidence.automatic_rules.${automatic.value[key]}`) })
}
const automaticSections = computed(() => ([
  { key: 'nonworked_holidays', test: 'holidays' },
  { key: 'holiday_time_off_grants', test: 'grants' },
  { key: 'overtime_time_off_allocations', test: 'overtime' },
] as const).filter(({ key }) => isAutomatic(key)))
const reasonRequired = computed(() => (state.value?.row_version ?? 0) > 0)
const reason = ref('')
const segmentationChanged = ref(false)
const holidaysConfirmed = ref(false)
const grantsConfirmed = ref(false)
const overtimeConfirmed = ref(false)
const holidays = ref<Array<{ date: string; hours: string; original: number | null }>>([])
const grants = ref<Array<{ entitlement: string; absence: string; hours: string; original: number | null }>>([])
const overtimeAllocations = ref<Array<{ workDate: string; absence: string; hours: string; reference: string; original: number | null }>>([])
function absenceKey(id: number, date: string): string { return `${id}:${date}` }
function absenceOptions(kind: 'holiday' | 'overtime') { return (state.value?.options.time_off_absences ?? []).filter(item => item.kind === kind) }
function requiredUnits(raw: string, original: number | null, available?: number): number {
  const units = optionalDuration(raw, original)
  if (units == null || units <= 0 || available == null || units > available) throw new Error(t('payroll.hourly_evidence.allocation_invalid'))
  return units
}
const error = ref('')
const loading = ref(false)
const saving = ref(false)
const draftSnapshot = computed(() => JSON.stringify([
  segments.value, holidaysConfirmed.value, grantsConfirmed.value, overtimeConfirmed.value,
  holidays.value, grants.value, overtimeAllocations.value,
]))
const savedSnapshot = ref(draftSnapshot.value)
const dirty = computed(() => draftSnapshot.value !== savedSnapshot.value)
const historyOpen = ref(false)
const expanded = ref(false)
const root = ref<HTMLElement | null>(null)
let focusWhenLoaded = false
function openEditor(): void {
  expanded.value = true
  focusWhenLoaded = loading.value || state.value === null
  focusEditor()
}
function focusEditor(): void {
  void nextTick(() => {
    const target = root.value?.querySelector<HTMLElement>('form input:not(:disabled), form select:not(:disabled)')
      ?? root.value?.querySelector<HTMLElement>('[data-test="hourly-evidence-expand"]')
    target?.focus()
  })
}
watch(loading, active => {
  if (active || !focusWhenLoaded) return
  focusWhenLoaded = false
  focusEditor()
})
defineExpose({
  dirty: computed(() => dirty.value || reason.value.trim() !== ''),
  saving,
  openEditor,
  refreshIfClean() {
    if (!dirty.value && !reason.value.trim() && !saving.value) void load()
  },
})
const needsAttention = computed(() => {
  const saved = state.value?.evidence
  return Boolean(error.value || segmentationChanged.value || state.value?.options.time_off_absences?.length
    || (saved && 'work_source_hash' in saved && saved.work_source_hash !== state.value?.work_source_hash)
    || saved?.nonworked_holidays?.length || saved?.holiday_time_off_grants?.length || saved?.overtime_time_off_allocations?.length
    || saved?.premium_segments.some(segment => (segment.night_duration_units ?? 0) > 0 || (segment.weekend_duration_units ?? 0) > 0
      || (segment.holiday_work_duration_units ?? 0) > 0 || segment.holiday_work_days.length || segment.overtime_work_days.length
      || segment.difficult_exposures?.length))
})
watch(needsAttention, required => {
  if (required && props.canWrite) expanded.value = true
  emit('attention', required)
}, { immediate: true })
let requestId = 0
const inputClass = 'mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2 text-sm disabled:bg-neutral-100'
function hydrate(response: PayrollHourlyEvidenceResponse) {
  const evidence = response.evidence
  holidaysConfirmed.value = Array.isArray(evidence?.nonworked_holidays)
  grantsConfirmed.value = Array.isArray(evidence?.holiday_time_off_grants)
  overtimeConfirmed.value = Array.isArray(evidence?.overtime_time_off_allocations)
  holidays.value = (evidence?.nonworked_holidays ?? []).map(item => ({ date: item.date, hours: formatPayrollDuration(item.duration_units), original: item.duration_units }))
  grants.value = (evidence?.holiday_time_off_grants ?? []).map(item => ({ entitlement: String(item.entitlement_id), absence: absenceKey(item.absence_id, item.granted_on), hours: formatPayrollDuration(item.duration_units), original: item.duration_units }))
  overtimeAllocations.value = (evidence?.overtime_time_off_allocations ?? []).map(item => ({ workDate: item.work_date, absence: absenceKey(item.absence_id, item.granted_on), hours: formatPayrollDuration(item.duration_units), reference: item.reference, original: item.duration_units }))
  const saved = response.evidence?.premium_segments ?? []
  // Uložené jemnější členění se zachovává; server znovu ověří hranice zásad.
  segmentationChanged.value = saved.length > 0 && !saved.every(item => response.segments_suggested.some(range => item.date_from >= range.date_from && item.date_to <= range.date_to))
  const ranges = saved.length && !segmentationChanged.value ? saved : response.segments_suggested
  segments.value = ranges.map(range => {
    const item = saved.find(item => item.date_from === range.date_from && item.date_to === range.date_to) ?? null
    const scope = response.segments_suggested.find(scope => range.date_from >= scope.date_from && range.date_to <= scope.date_to)
    return { overtimeUnits: scope?.date_from === range.date_from && scope?.date_to === range.date_to ? scope.overtime_duration_units : null, overtimeRequired: scope?.overtime_mode === 'compensatory_time_off', overtimeDays: (item?.overtime_work_days ?? []).map(day => ({ date: day.date, hours: formatPayrollDuration(day.duration_units), original: day.duration_units })), from: range.date_from, to: range.date_to, night: formatPayrollDuration(item?.night_duration_units ?? null), weekend: formatPayrollDuration(item?.weekend_duration_units ?? null), holiday: formatPayrollDuration(item?.holiday_work_duration_units ?? null), holidayDays: (item?.holiday_work_days ?? []).map(day => ({ date: day.date, hours: formatPayrollDuration(day.duration_units), original: day.duration_units })), difficultyConfirmed: item?.difficult_exposures != null, exposures: (item?.difficult_exposures ?? []).map(exposure => ({ hours: formatPayrollDuration(exposure.duration_units), factors: String(exposure.factors), original: exposure.duration_units })), original: item }
  })
  savedSnapshot.value = draftSnapshot.value
}
async function load(offset = 0, historyOnly = false) {
  const request = ++requestId
  loading.value = true; error.value = ''
  try {
    const response = await payrollApi.hourlyEvidence(props.employmentId, props.period, offset)
    if (request !== requestId) return
    if (historyOnly && state.value) {
      state.value = { ...state.value, history: response.history, history_offset: response.history_offset, history_has_more: response.history_has_more }
    } else { state.value = response; hydrate(response) }
  } catch (failure) { if (request === requestId) error.value = apiErrorMessage(failure, t('payroll.hourly_evidence.load_failed')) }
  finally { if (request === requestId) loading.value = false }
}
onMounted(() => load())
onBeforeUnmount(() => { ++requestId })
function optionalDuration(raw: string, original?: number | null): number | null {
  if (!raw.trim()) return null
  const result = parsePayrollDurationDraft(raw, original)
  if (result == null) throw new Error(t('payroll.worked_hours.duration_invalid'))
  return result
}
/*
 * „V měsíci žádné příplatky": výslovná nula u noci, víkendu a práce ve svátku
 * a potvrzené ztížené prostředí bez expozic u všech úseků. Jen vyplní
 * formulář — uloží až účetní, aby viděla, co se potvrzuje.
 */
const premiumSegmentsEditable = computed(() => state.value?.work_source === 'manual_summary' && segments.value.length > 0)
const hasEvidenceFields = computed(() => state.value !== null && (premiumSegmentsEditable.value || automaticSections.value.length < 3))
const canSaveNoPremiums = computed(() => props.quickNoPremiums && state.value?.row_version === 0 && Boolean(state.value.work_source_hash)
  && segments.value.every(segment => segment.night === '' && segment.weekend === '' && segment.holiday === '' && !segment.difficultyConfirmed)
  && !holidaysConfirmed.value && !grantsConfirmed.value && !overtimeConfirmed.value)
const hasUnsetPremiums = computed(() => segments.value.some(segment => !segment.night.trim()
  || !segment.weekend.trim() || !segment.holiday.trim() || !segment.difficultyConfirmed))
function fillNoPremiums(): void {
  const saveImmediately = canSaveNoPremiums.value
  for (const segment of segments.value) {
    if (!segment.night.trim()) segment.night = '0'
    if (!segment.weekend.trim()) segment.weekend = '0'
    if (!segment.holiday.trim()) segment.holiday = '0'
    if (!segment.difficultyConfirmed) {
      segment.difficultyConfirmed = true
      segment.exposures = []
    }
  }
  error.value = ''
  if (saveImmediately) void save()
}

async function save() {
  if (!editable.value || !hasEvidenceFields.value || !dirty.value || !state.value || saving.value) return
  error.value = ''
  try {
    if (reasonRequired.value && !reason.value.trim()) throw new Error(t('payroll.worked_hours.reason_required'))
    const payload: PayrollHourlyPremiumSegment[] = state.value.work_source !== 'manual_summary' ? [] : segments.value.map(segment => {
      const holiday = optionalDuration(segment.holiday, segment.original?.holiday_work_duration_units)
      const days = holiday != null && holiday > 0 ? segment.holidayDays.map(day => {
        const units = optionalDuration(day.hours, day.original)
        if (!day.date || units == null || units <= 0) throw new Error(t('payroll.hourly_evidence.holiday_days_required'))
        return { date: day.date, duration_units: units }
      }) : []
      if (holiday != null && holiday > 0 && (days.length === 0 || days.reduce((sum, day) => sum + day.duration_units, 0) !== holiday)) throw new Error(t('payroll.hourly_evidence.holiday_days_required'))
      const overtimeDays = segment.overtimeRequired ? segment.overtimeDays.map(day => {
        const units = optionalDuration(day.hours, day.original)
        if (!day.date || units == null || units <= 0) throw new Error(t('payroll.hourly_evidence.overtime_days_required'))
        return { date: day.date, duration_units: units }
      }) : []
      if (segment.overtimeRequired && segment.overtimeUnits != null && segment.overtimeUnits > 0 && (overtimeDays.length === 0 || overtimeDays.reduce((sum, day) => sum + day.duration_units, 0) !== segment.overtimeUnits)) throw new Error(t('payroll.hourly_evidence.overtime_days_required'))
      const exposures = segment.difficultyConfirmed ? segment.exposures.map(exposure => {
        const units = optionalDuration(exposure.hours, exposure.original)
        const factors = Number(exposure.factors)
        if (units == null || units <= 0 || !/^\d+$/.test(exposure.factors) || !Number.isSafeInteger(factors) || factors <= 0) throw new Error(t('payroll.hourly_evidence.exposure_invalid'))
        return { duration_units: units, factors }
      }) : null
      return { date_from: segment.from, date_to: segment.to, night_duration_units: optionalDuration(segment.night, segment.original?.night_duration_units), weekend_duration_units: optionalDuration(segment.weekend, segment.original?.weekend_duration_units), holiday_work_duration_units: holiday, holiday_work_days: days, overtime_work_days: overtimeDays, difficult_exposures: exposures }
    })
    /*
     * Automaticky posouzená ani nepotvrzená skupina se neukládá jako nula:
     * `null` server vyhodnotí sám při každém výpočtu. Potvrzení je pro účetní
     * cesta, jak nárok doložit, ne podmínka, bez které by nešlo uložit.
     */
    const holidayPayload: PayrollHourlyHolidayEvidence = {
      nonworked_holidays: isAutomatic('nonworked_holidays') || !holidaysConfirmed.value ? null : holidays.value.map(item => {
        const option = state.value!.options.nonworked_holidays.find(option => option.date === item.date)
        if (option?.valid === false) throw new Error(option.reason || t('payroll.hourly_evidence.allocation_invalid'))
        return { date: item.date, duration_units: requiredUnits(item.hours, item.original, option?.available_duration_units) }
      }),
      holiday_time_off_grants: isAutomatic('holiday_time_off_grants') || !grantsConfirmed.value ? null : grants.value.map(item => {
        const option = state.value!.options.holiday_time_off_entitlements.find(option => String(option.entitlement_id) === item.entitlement)
        const absence = absenceOptions('holiday').find(absence => absenceKey(absence.absence_id, absence.date) === item.absence)
        if (!option || !absence || option.valid === false || absence.valid === false) throw new Error(t('payroll.hourly_evidence.allocation_invalid'))
        return { entitlement_id: option.entitlement_id, entitlement_revision: option.entitlement_revision, granted_on: absence.date, absence_id: absence.absence_id, duration_units: requiredUnits(item.hours, item.original, Math.min(option.available_duration_units, absence.available_duration_units)) }
      }),
      overtime_time_off_allocations: isAutomatic('overtime_time_off_allocations') || !overtimeConfirmed.value ? null : overtimeAllocations.value.map(item => {
        const option = state.value!.options.overtime_time_off_entitlements?.find(option => option.work_date === item.workDate)
        const absence = absenceOptions('overtime').find(absence => absenceKey(absence.absence_id, absence.date) === item.absence)
        if (!option || !absence || option.valid === false || absence.valid === false || !item.reference.trim()) throw new Error(t('payroll.hourly_evidence.allocation_invalid'))
        return { work_date: option.work_date, granted_on: absence.date, absence_id: absence.absence_id, reference: item.reference.trim(), duration_units: requiredUnits(item.hours, item.original, Math.min(option.available_duration_units, absence.available_duration_units)) }
      }),
    }
    saving.value = true
    await payrollApi.saveHourlyEvidence(props.employmentId, { period: props.period, row_version: state.value.row_version, work_source_hash: state.value.work_source_hash, ...(reason.value.trim() ? { reason: reason.value.trim() } : {}), premium_segments: payload, ...holidayPayload })
    reason.value = ''
    savedSnapshot.value = draftSnapshot.value
    emit('updated')
    await load()
  } catch (failure) { error.value = apiErrorMessage(failure, failure instanceof Error ? failure.message : t('payroll.hourly_evidence.save_failed')) }
  finally { saving.value = false }
}
</script>

<template>
  <section v-if="!compact || expanded || loading || error || hasEvidenceFields || state?.history.length" ref="root" class="mt-3 rounded-md border border-neutral-200 bg-surface p-3 text-xs" data-test="hourly-evidence-panel">
    <button v-if="compact" type="button" class="inline-flex items-center gap-1 font-semibold text-neutral-800" :aria-expanded="expanded" data-test="hourly-evidence-expand" @click="expanded = !expanded">
      <svg class="h-3.5 w-3.5" :class="{ 'rotate-180': expanded }" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevron" /></svg>
      {{ t('payroll.hourly_evidence.short_title') }}
    </button>
    <h4 v-else class="font-semibold">{{ t('payroll.hourly_evidence.title') }}</h4>
    <div v-show="!compact || expanded || Boolean(error)" data-test="hourly-evidence-content">
    <details v-if="editable && hasEvidenceFields" class="mt-2 text-neutral-600">
      <summary class="cursor-pointer font-medium">{{ t('payroll.hourly_evidence.help') }}</summary>
      <p class="mt-1">{{ t('payroll.hourly_evidence.hint') }}</p>
    </details>
    <p v-if="loading" class="mt-2 text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" class="mt-2 text-danger-700" role="alert" data-test="hourly-evidence-error">{{ error }} <button v-if="!state" type="button" class="font-medium underline" :disabled="loading" @click="load()">{{ t('payroll.worked_hours.history_retry') }}</button></p>
    <form v-if="state" class="mt-3 space-y-3" @submit.prevent="save">
      <div v-if="segmentationChanged" class="rounded-md bg-warning-50 p-3 text-warning-800" data-test="hourly-evidence-boundaries-changed">
        <p>{{ t('payroll.hourly_evidence.boundaries_changed') }}</p>
        <p v-for="(item, index) in state.evidence?.premium_segments ?? []" :key="index" class="mt-1">{{ formatDate(item.date_from) }} – {{ formatDate(item.date_to) }} · {{ t('payroll.people.surcharge_policy.kinds.night') }}: {{ item.night_duration_units === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(item.night_duration_units) }} · {{ t('payroll.people.surcharge_policy.kinds.weekend') }}: {{ item.weekend_duration_units === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(item.weekend_duration_units) }} · {{ t('payroll.hourly_evidence.holiday_work') }}: {{ item.holiday_work_duration_units === null ? t('payroll.worked_hours.unknown') : formatPayrollDuration(item.holiday_work_duration_units) }}</p>
      </div>
      <fieldset :disabled="!editable || saving || loading" class="space-y-3">
        <div v-if="editable && premiumSegmentsEditable && hasUnsetPremiums" class="flex flex-wrap items-center gap-2" data-test="hourly-evidence-no-premiums-bar">
          <button type="button" :class="[btnOutlineSm('success'), 'whitespace-nowrap']" data-test="hourly-evidence-no-premiums" @click="fillNoPremiums">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.checkCircle" /></svg>
            {{ t(canSaveNoPremiums ? 'payroll.hourly_evidence.save_no_premiums' : 'payroll.hourly_evidence.fill_remaining_premiums') }}
          </button>
        </div>
        <div v-for="(segment, index) in state.work_source === 'manual_summary' ? segments : []" :key="index" class="rounded-md border border-neutral-200 p-3" data-test="hourly-evidence-segment">
          <p class="font-medium">{{ formatDate(segment.from) }} – {{ formatDate(segment.to) }}</p>
          <div class="mt-2 grid gap-3 sm:grid-cols-3">
            <label>{{ t('payroll.people.surcharge_policy.kinds.night') }}<input v-model="segment.night" :class="inputClass" :data-test="`hourly-evidence-night-${index}`"></label>
            <label>{{ t('payroll.people.surcharge_policy.kinds.weekend') }}<input v-model="segment.weekend" :class="inputClass" :data-test="`hourly-evidence-weekend-${index}`"></label>
            <label>{{ t('payroll.hourly_evidence.holiday_work') }}<input v-model="segment.holiday" :class="inputClass" :data-test="`hourly-evidence-holiday-${index}`"></label>
          </div>
          <div v-if="(parsePayrollDurationDraft(segment.holiday, segment.original?.holiday_work_duration_units) ?? 0) > 0" class="mt-3 space-y-2">
            <p>{{ t('payroll.hourly_evidence.holiday_days_hint') }}</p>
            <div v-for="(day, dayIndex) in segment.holidayDays" :key="dayIndex" class="flex flex-wrap items-end gap-2">
              <label>{{ t('common.date') }}<DateInput v-model="day.date" :class="inputClass" /></label>
              <label>{{ t('payroll.hourly_evidence.hours') }}<input v-model="day.hours" :class="inputClass"></label>
              <button v-if="editable" type="button" :class="btnOutlineSm('danger')" @click="segment.holidayDays.splice(dayIndex, 1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.trash" /></svg>{{ t('common.remove') }}</button>
            </div>
            <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" @click="segment.holidayDays.push({ date: '', hours: '', original: null })"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.hourly_evidence.add_holiday_day') }}</button>
          </div>
          <div v-if="segment.overtimeRequired" class="mt-3 space-y-2">
            <p>{{ t('payroll.hourly_evidence.overtime_days_hint') }}</p>
            <div v-for="(day, dayIndex) in segment.overtimeDays" :key="dayIndex" class="flex flex-wrap items-end gap-2">
              <label>{{ t('common.date') }}<DateInput v-model="day.date" :class="inputClass" /></label>
              <label>{{ t('payroll.hourly_evidence.hours') }}<input v-model="day.hours" :class="inputClass"></label>
              <button v-if="editable" type="button" :class="btnOutlineSm('danger')" @click="segment.overtimeDays.splice(dayIndex, 1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.trash" /></svg>{{ t('common.remove') }}</button>
            </div>
            <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" @click="segment.overtimeDays.push({ date: '', hours: '', original: null })"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.hourly_evidence.add_overtime_day') }}</button>
          </div>
          <label v-if="editable || segment.exposures.length" class="mt-3 flex items-center gap-2"><input v-model="segment.difficultyConfirmed" type="checkbox" :data-test="`hourly-evidence-difficulty-${index}`">{{ t('payroll.hourly_evidence.difficulty_confirmed') }}</label>
          <div v-if="segment.difficultyConfirmed" class="mt-2 space-y-2">
            <div v-for="(exposure, exposureIndex) in segment.exposures" :key="exposureIndex" class="flex flex-wrap items-end gap-2">
              <label>{{ t('payroll.hourly_evidence.hours') }}<input v-model="exposure.hours" :class="inputClass"></label>
              <label>{{ t('payroll.people.surcharge_policy.factors') }}<input v-model="exposure.factors" :class="inputClass" inputmode="numeric"></label>
              <button v-if="editable" type="button" :class="btnOutlineSm('danger')" @click="segment.exposures.splice(exposureIndex, 1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.trash" /></svg>{{ t('common.remove') }}</button>
            </div>
            <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" @click="segment.exposures.push({ hours: '', factors: '', original: null })"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.hourly_evidence.add_exposure') }}</button>
          </div>
        </div>
        <section v-if="!isAutomatic('nonworked_holidays')" class="space-y-2 rounded-md border border-neutral-200 p-3" data-test="hourly-evidence-holidays">
          <label class="flex items-center gap-2"><input v-model="holidaysConfirmed" type="checkbox" data-test="hourly-evidence-confirm-holidays">{{ t('payroll.hourly_evidence.confirm_nonworked') }}</label>
          <p v-if="!holidaysConfirmed" class="text-neutral-500" data-test="hourly-evidence-unconfirmed-holidays">{{ t('payroll.hourly_evidence.unconfirmed_automatic') }}</p>
          <template v-if="holidaysConfirmed">
            <div v-for="(item, index) in holidays" :key="index" class="flex flex-wrap items-end gap-2" data-test="hourly-evidence-nonworked-row">
              <label>{{ t('common.date') }}<select v-model="item.date" :class="inputClass"><option value="">{{ t('payroll.hourly_evidence.choose_evidence') }}</option><option v-for="option in state.options.nonworked_holidays" :key="option.date" :value="option.date" :disabled="option.valid === false">{{ formatDate(option.date) }} · {{ formatPayrollDuration(option.available_duration_units) }}<template v-if="option.reason"> · {{ option.reason }}</template></option></select></label>
              <label>{{ t('payroll.hourly_evidence.hours') }}<input v-model="item.hours" :class="inputClass"></label>
              <button v-if="editable" type="button" :class="btnOutlineSm('danger')" @click="holidays.splice(index, 1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.trash" /></svg>{{ t('common.remove') }}</button>
            </div>
            <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" data-test="hourly-evidence-add-nonworked" @click="holidays.push({ date: '', hours: '', original: null })"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.hourly_evidence.add_nonworked') }}</button>
          </template>
        </section>
        <section v-if="!isAutomatic('holiday_time_off_grants')" class="space-y-2 rounded-md border border-neutral-200 p-3" data-test="hourly-evidence-holiday-grants">
          <label class="flex items-center gap-2"><input v-model="grantsConfirmed" type="checkbox" data-test="hourly-evidence-confirm-grants">{{ t('payroll.hourly_evidence.confirm_grants') }}</label>
          <p v-if="!grantsConfirmed" class="text-neutral-500">{{ t('payroll.hourly_evidence.unconfirmed_automatic') }}</p>
          <template v-if="grantsConfirmed">
            <div v-for="(item, index) in grants" :key="index" class="grid gap-2 rounded-md border border-neutral-200 p-2 sm:grid-cols-3" data-test="hourly-evidence-grant-row">
              <label>{{ t('payroll.hourly_evidence.entitlement') }}<select v-model="item.entitlement" :class="inputClass"><option value="">{{ t('payroll.hourly_evidence.choose_evidence') }}</option><option v-for="option in state.options.holiday_time_off_entitlements" :key="option.entitlement_id" :value="String(option.entitlement_id)" :disabled="option.valid === false">{{ option.work_date ? formatDate(option.work_date) : t('payroll.worked_hours.unknown') }} · {{ formatPayrollDuration(option.available_duration_units) }}<template v-if="option.due_on"> · {{ t('payroll.hourly_evidence.due_on', { date: formatDate(option.due_on) }) }}</template><template v-if="option.reason"> · {{ option.reason }}</template></option></select></label>
              <label>{{ t('payroll.hourly_evidence.absence') }}<select v-model="item.absence" :class="inputClass"><option value="">{{ t('payroll.hourly_evidence.choose_evidence') }}</option><option v-for="option in absenceOptions('holiday')" :key="absenceKey(option.absence_id, option.date)" :value="absenceKey(option.absence_id, option.date)" :disabled="option.valid === false">{{ formatDate(option.date) }} · {{ formatPayrollDuration(option.available_duration_units) }}<template v-if="option.reason"> · {{ option.reason }}</template></option></select></label>
              <label>{{ t('payroll.hourly_evidence.hours') }}<input v-model="item.hours" :class="inputClass"></label>
              <div class="flex flex-wrap gap-2"><button v-if="editable" type="button" :class="btnOutlineSm('danger')" @click="grants.splice(index, 1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.trash" /></svg>{{ t('common.remove') }}</button></div>
            </div>
            <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" data-test="hourly-evidence-add-grant" @click="grants.push({ entitlement: '', absence: '', hours: '', original: null })"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.hourly_evidence.add_grant') }}</button>
          </template>
        </section>
        <section v-if="!isAutomatic('overtime_time_off_allocations')" class="space-y-2 rounded-md border border-neutral-200 p-3" data-test="hourly-evidence-overtime-grants">
          <label class="flex items-center gap-2"><input v-model="overtimeConfirmed" type="checkbox" data-test="hourly-evidence-confirm-overtime">{{ t('payroll.hourly_evidence.confirm_overtime') }}</label>
          <p v-if="!overtimeConfirmed" class="text-neutral-500">{{ t('payroll.hourly_evidence.unconfirmed_automatic') }}</p>
          <template v-if="overtimeConfirmed">
            <div v-for="(item, index) in overtimeAllocations" :key="index" class="grid gap-2 rounded-md border border-neutral-200 p-2 sm:grid-cols-2" data-test="hourly-evidence-overtime-row">
              <label>{{ t('payroll.hourly_evidence.entitlement') }}<select v-model="item.workDate" :class="inputClass"><option value="">{{ t('payroll.hourly_evidence.choose_evidence') }}</option><option v-for="option in state.options.overtime_time_off_entitlements ?? []" :key="option.work_date" :value="option.work_date" :disabled="option.valid === false">{{ formatDate(option.work_date) }} · {{ formatPayrollDuration(option.available_duration_units) }}<template v-if="option.due_on"> · {{ t('payroll.hourly_evidence.due_on', { date: formatDate(option.due_on) }) }}</template><template v-if="option.reason"> · {{ option.reason }}</template></option></select></label>
              <label>{{ t('payroll.hourly_evidence.absence') }}<select v-model="item.absence" :class="inputClass"><option value="">{{ t('payroll.hourly_evidence.choose_evidence') }}</option><option v-for="option in absenceOptions('overtime')" :key="absenceKey(option.absence_id, option.date)" :value="absenceKey(option.absence_id, option.date)" :disabled="option.valid === false">{{ formatDate(option.date) }} · {{ formatPayrollDuration(option.available_duration_units) }}<template v-if="option.reason"> · {{ option.reason }}</template></option></select></label>
              <label>{{ t('payroll.hourly_evidence.hours') }}<input v-model="item.hours" :class="inputClass"></label>
              <label>{{ t('payroll.hourly_policy.agreement_reference') }}<input v-model="item.reference" :class="inputClass" maxlength="255"></label>
              <div class="flex flex-wrap gap-2"><button v-if="editable" type="button" :class="btnOutlineSm('danger')" @click="overtimeAllocations.splice(index, 1)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.trash" /></svg>{{ t('common.remove') }}</button></div>
            </div>
            <button v-if="editable" type="button" :class="btnOutlineSm('neutral')" data-test="hourly-evidence-add-overtime" @click="overtimeAllocations.push({ workDate: '', absence: '', hours: '', reference: '', original: null })"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.plus" /></svg>{{ t('payroll.hourly_evidence.add_overtime_grant') }}</button>
          </template>
        </section>
        <label v-if="editable && hasEvidenceFields" class="block">{{ t(reasonRequired ? 'payroll.worked_hours.reason' : 'payroll.worked_hours.optional_note') }}<input v-model="reason" :class="inputClass" data-test="hourly-evidence-reason"></label>
        <div v-if="editable && hasEvidenceFields" class="flex flex-wrap gap-2"><button type="submit" :class="btnFilledSm('primary')" :disabled="saving || loading || !state.work_source_hash || !dirty" data-test="hourly-evidence-save"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>{{ t('common.save') }}</button></div>
      </fieldset>
    </form>
    <p v-if="state && !hasEvidenceFields" class="mt-2 text-neutral-600" data-test="hourly-evidence-automatic-only">{{ t('payroll.hourly_evidence.automatic_only') }}</p>
    <details v-if="automaticSections.length" class="mt-3 text-neutral-600" data-test="hourly-evidence-automatic-details">
      <summary class="cursor-pointer font-medium">{{ t('payroll.hourly_evidence.automatic_details') }}</summary>
      <ul class="mt-2 list-disc space-y-1 pl-4">
        <li v-for="section in automaticSections" :key="section.key" :data-test="`hourly-evidence-automatic-${section.test}`">{{ automaticText(section.key) }}</li>
      </ul>
    </details>
    <button v-if="state?.history.length || state?.history_offset || state?.history_has_more" type="button" :class="[btnOutlineSm('neutral'), 'mt-3']" @click="historyOpen = !historyOpen"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.table" /></svg>{{ t('payroll.hourly_evidence.history') }}</button>
    <div v-if="historyOpen && state" class="mt-2 space-y-2">
      <p v-for="item in state.history" :key="item.id">{{ t('payroll.worked_hours.revision', { number: item.revision_no }) }} · {{ item.created_by_name ?? t('payroll.worked_hours.unknown') }} · {{ formatDateTime(item.created_at) }} · {{ item.reason ?? t('payroll.hourly_evidence.initial_revision') }}</p>
      <div v-if="state.history_offset > 0 || state.history_has_more" class="flex flex-wrap gap-2"><button v-if="state.history_offset > 0" type="button" :class="btnOutlineSm('neutral')" :disabled="loading" @click="load(Math.max(0, state.history_offset - 20), true)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.chevronLeft" /></svg>{{ t('common.previous') }}</button><button v-if="state.history_has_more" type="button" :class="btnOutlineSm('neutral')" :disabled="loading" @click="load(state.history_offset + 20, true)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.chevronRight" /></svg>{{ t('common.next') }}</button></div>
    </div>
    </div>
  </section>
</template>
