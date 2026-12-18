<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollCalendarVersionDraft } from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import DateInput from '@/components/ui/DateInput.vue'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { todayIso } from './employmentLifecycleUi'

const props = defineProps<{
  employmentId: number; startDate: string | null; endDate: string | null; date?: string; label?: string
}>()
const emit = defineEmits<{ saved: [] }>()
const { t } = useI18n()
const toast = useToast()
const days = [1, 2, 3, 4, 5, 6, 7]
const open = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const draft = ref<PayrollCalendarVersionDraft | null>(null)
const effectiveOn = ref('')
const blocked = computed(() => {
  if (!draft.value?.month_open) return t('payroll.time.records.month_locked')
  if (draft.value.current_valid_from === effectiveOn.value) return t('payroll.time.calendar.existing_date')
  return ''
})

function show() {
  const today = props.date ?? todayIso()
  effectiveOn.value = props.startDate && props.startDate > today ? props.startDate
    : props.endDate && props.endDate < today ? props.endDate : today
  open.value = true
}

watch([open, effectiveOn], async ([visible, date], _previous, onCleanup) => {
  draft.value = null
  error.value = ''
  loading.value = false
  if (!visible || !date) return
  let current = true
  onCleanup(() => { current = false })
  loading.value = true
  try {
    const response = await payrollApi.timeCalendarDraft(props.employmentId, date)
    if (current) draft.value = response
  } catch (failure) {
    if (current) error.value = apiErrorMessage(failure, t('payroll.time.calendar.load_failed'))
  } finally {
    if (current) loading.value = false
  }
})

async function save() {
  if (!draft.value || saving.value || blocked.value) return
  saving.value = true
  error.value = ''
  try {
    const { month_open, current_valid_from, ...payload } = draft.value
    await payrollApi.saveTimeCalendar(props.employmentId, payload)
    toast.success(t('payroll.time.calendar.saved'))
    open.value = false
    emit('saved')
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.time.calendar.failed'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <button type="button" :class="btnOutline('neutral')" data-test="employment-calendar-editor" @click="show">
    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
    {{ label ?? t('payroll.time.calendar.edit_schedule') }}
  </button>
  <Modal v-if="open" :title="label ?? t('payroll.time.calendar.edit_schedule')" width-class="max-w-lg" @close="!saving && (open = false)">
    <form class="space-y-4" data-test="employment-calendar-form" @submit.prevent="save">
      <label class="block max-w-xs text-sm font-medium text-neutral-700">
        {{ t('payroll.time.calendar.valid_from') }}
        <DateInput v-model="effectiveOn" :min="startDate ?? undefined" :max="endDate ?? undefined" :disabled="saving"
          class="mt-1 h-9 w-full rounded-md border border-neutral-300 bg-surface px-2" />
      </label>
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
      <template v-if="draft">
        <p v-if="blocked" class="text-sm text-warning-700">{{ blocked }}</p>
        <fieldset :disabled="saving || Boolean(blocked)" class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <legend class="mb-2 text-sm text-neutral-600">{{ t('payroll.time.calendar.minutes_per_day') }}</legend>
          <label v-for="day in days" :key="day" class="block text-sm text-neutral-700">
            {{ t(`payroll.time.grid.weekdays.${day}`) }}
            <input v-model.number="draft.week_pattern[String(day)]" type="number" min="0" max="1440" step="1" required
              class="mt-1 h-9 w-full rounded-md border border-neutral-300 bg-surface px-2" :data-test="`employment-calendar-day-${day}`">
          </label>
        </fieldset>
      </template>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="saving" @click="open = false">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="submit" :class="btnFilled('primary')" :disabled="saving || !draft || Boolean(blocked)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('common.save') }}
        </button>
      </div>
    </form>
  </Modal>
</template>
