<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollTimeEntry, type PayrollTimeMonthState, type PayrollTimeOverviewItem } from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'
import { formatDate, formatMoneyMinor } from '@/composables/useFormat'
import { payrollIsoToWallTime, payrollWallTimeToIso } from '@/pages/payroll/payrollTime'
import { formatPayrollDuration } from '@/pages/payroll/payrollDuration'

const props = defineProps<{ item: PayrollTimeOverviewItem; period: string; disabled: boolean; hourlyRateMinor?: number | null }>()
const emit = defineEmits<{ saved: [month: PayrollTimeMonthState] }>()
const { t } = useI18n()
const date = ref('')
const start = ref('')
const end = ref('')
const overnight = ref(false)
const breakMinutes = ref<number | ''>(0)
const category = ref<'regular' | 'overtime'>('regular')
const selection = ref<PayrollTimeEntry | null>(null)
const saving = ref(false)
const error = ref('')
const saved = ref(false)
const firstDay = computed(() => {
  const starts = props.item.employment.start_date
  return starts?.startsWith(`${props.period}-`) ? starts : `${props.period}-01`
})
const lastDay = computed(() => {
  const ends = props.item.employment.end_date
  if (ends?.startsWith(`${props.period}-`)) return ends
  const [year, month] = props.period.split('-').map(Number)
  return `${props.period}-${new Date(Date.UTC(year, month, 0)).getUTCDate()}`
})
const timezone = computed(() => selection.value?.timezone_name ?? props.item.calendar?.timezone_name ?? 'Europe/Prague')
const entries = computed(() => props.item.entries.filter(entry => entry.category === 'regular' || entry.category === 'overtime'))
const dirty = computed(() => start.value !== '' || end.value !== '' || selection.value !== null)
const entryRange = computed(() => {
  const pause = Number(breakMinutes.value)
  if (date.value < firstDay.value || date.value > lastDay.value || !start.value || !end.value
    || !Number.isInteger(pause) || pause < 0) return null
  const begins = clockTime(start.value)
  const finishes = clockTime(end.value)
  if (!begins || !finishes) return null
  const startsAt = payrollWallTimeToIso(`${date.value}T${begins}`, timezone.value)
  const endsAt = payrollWallTimeToIso(`${overnight.value ? nextDay(date.value) : date.value}T${finishes}`, timezone.value)
  if (!startsAt || !endsAt) return null
  const minutes = (Date.parse(endsAt) - Date.parse(startsAt)) / 60_000 - pause
  return minutes > 0 ? { startsAt, endsAt, pause, minutes } : null
})
const baseEstimate = computed(() => entryRange.value && props.hourlyRateMinor != null
  ? Math.round(entryRange.value.minutes * props.hourlyRateMinor / 60) : null)
defineExpose({ dirty, saving })

function wall(value: string, zone: string): string {
  return payrollIsoToWallTime(value, zone)
}

function clockTime(value: string): string | null {
  const match = /^(\d{1,2}):([0-5]\d)$/.exec(value.trim())
  return match && Number(match[1]) < 24 ? `${match[1].padStart(2, '0')}:${match[2]}` : null
}

function nextDay(day: string): string {
  const value = new Date(`${day}T00:00:00Z`)
  value.setUTCDate(value.getUTCDate() + 1)
  return value.toISOString().slice(0, 10)
}

function reset(): void {
  selection.value = null
  start.value = ''
  end.value = ''
  overnight.value = false
  breakMinutes.value = 0
  category.value = 'regular'
  error.value = ''
}

function edit(entry: PayrollTimeEntry): void {
  if (dirty.value && !window.confirm(t('payroll.quick_inputs.hours_view.discard'))) return
  const begins = wall(entry.starts_at, entry.timezone_name)
  const finishes = wall(entry.ends_at, entry.timezone_name)
  selection.value = entry
  date.value = begins.slice(0, 10)
  start.value = begins.slice(11, 16)
  end.value = finishes.slice(11, 16)
  overnight.value = begins.slice(0, 10) !== finishes.slice(0, 10)
  breakMinutes.value = entry.break_minutes
  category.value = entry.category === 'overtime' ? 'overtime' : 'regular'
  saved.value = false
  error.value = ''
}

watch(firstDay, day => { if (!dirty.value) date.value = day }, { immediate: true })
watch([date, start, end, overnight, breakMinutes, category], () => { error.value = '' })

async function save(): Promise<void> {
  if (saving.value || props.disabled || props.item.month.status !== 'open') return
  error.value = ''
  saved.value = false
  if (!entryRange.value) {
    error.value = t('payroll.worked_hours.daily_invalid')
    return
  }
  const { startsAt, endsAt, pause } = entryRange.value
  saving.value = true
  try {
    const { month } = await payrollApi.saveTimeEntry({
      employment_id: props.item.employment.id,
      category: category.value,
      starts_at: startsAt,
      ends_at: endsAt,
      timezone: timezone.value,
      break_minutes: pause,
      supersedes_id: selection.value?.id ?? null,
      row_version: selection.value?.row_version ?? 0,
      month_row_version: props.item.month.row_version,
    })
    reset()
    saved.value = true
    emit('saved', month)
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.time.save_failed'))
  } finally { saving.value = false }
}
</script>

<template>
  <div class="mt-4 max-w-3xl" data-test="daily-hours-inline">
    <form class="space-y-3" @submit.prevent="save">
      <fieldset :disabled="saving || disabled" class="space-y-3">
        <legend class="text-sm font-semibold text-neutral-900">{{ t(selection ? 'payroll.worked_hours.daily_edit' : 'payroll.worked_hours.daily_add') }}</legend>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <label class="col-span-2 text-sm sm:col-span-1"><span class="block">{{ t('payroll.worked_hours.daily_date') }}</span><DateInput v-model="date" :min="firstDay" :max="lastDay" :disabled="saving || disabled" required data-test="daily-hours-date" class="mt-1" /></label>
          <label class="text-sm">{{ t('payroll.worked_hours.daily_start') }}<input v-model="start" type="text" placeholder="09:00" autocomplete="off" required class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-2 py-2" data-test="daily-hours-start"></label>
          <label class="text-sm">{{ t('payroll.worked_hours.daily_end') }}<input v-model="end" type="text" placeholder="12:00" autocomplete="off" required class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-2 py-2" data-test="daily-hours-end"></label>
          <label class="text-sm">{{ t('payroll.worked_hours.daily_break') }}<input v-model.number="breakMinutes" type="number" min="0" max="1439" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-2 py-2" data-test="daily-hours-break"></label>
        </div>
        <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm text-neutral-700">
          <label class="inline-flex items-center gap-2"><input v-model="overnight" type="checkbox">{{ t('payroll.worked_hours.daily_overnight') }}</label>
          <label class="inline-flex items-center gap-2"><input type="checkbox" :checked="category === 'overtime'" @change="category = ($event.target as HTMLInputElement).checked ? 'overtime' : 'regular'">{{ t('payroll.worked_hours.daily_overtime') }}</label>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <button type="submit" :class="btnFilledSm('primary')" :disabled="!start || !end" data-test="daily-hours-save">{{ t('payroll.worked_hours.daily_save') }}</button>
          <button v-if="selection" type="button" :class="btnOutlineSm('neutral')" @click="reset">{{ t('common.cancel') }}</button>
          <span v-if="saved && !start && !end" role="status" class="text-sm text-success-800">{{ t('payroll.time.saved') }}</span>
          <span v-else-if="entryRange" class="text-sm font-medium tabular-nums text-neutral-700" data-test="daily-hours-estimate">
            {{ formatPayrollDuration(entryRange.minutes * 50) }}<template v-if="baseEstimate !== null"> · {{ t('payroll.worked_hours.base_estimate', { amount: formatMoneyMinor(baseEstimate) }) }}</template>
          </span>
        </div>
      </fieldset>
      <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    </form>
    <details v-if="entries.length" class="mt-4 border-t border-neutral-200 pt-2">
      <summary class="cursor-pointer text-sm font-medium text-neutral-800">{{ t('payroll.worked_hours.daily_records', { count: entries.length }) }}</summary>
      <ul class="mt-2 divide-y divide-neutral-200">
        <li v-for="entry in entries" :key="entry.id" class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
          <span>{{ formatDate(wall(entry.starts_at, entry.timezone_name).slice(0, 10)) }} · {{ wall(entry.starts_at, entry.timezone_name).slice(11, 16) }}–{{ wall(entry.ends_at, entry.timezone_name).slice(11, 16) }}<template v-if="entry.category === 'overtime'"> · {{ t('payroll.worked_hours.daily_overtime') }}</template></span>
          <button type="button" :class="btnOutlineSm('neutral')" :disabled="saving || disabled" @click="edit(entry)">{{ t('payroll.worked_hours.daily_edit') }}</button>
        </li>
      </ul>
    </details>
  </div>
</template>
