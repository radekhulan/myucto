<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useToast } from '@/composables/useToast'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { payrollAbsenceApi, type LeaveCarryoverCandidate } from '@/api/payrollAbsences'
import { personalNumberLabel } from './employmentLifecycleUi'

const props = defineProps<{ year: number, canWrite: boolean, reloadKey?: number }>()
const emit = defineEmits<{ changed: [], openYear: [year: number] }>()

/** Nejvíc vztahů v jednom požadavku (server: PayrollLeaveCarryoverService::MAX_BATCH). */
const CARRYOVER_CHUNK = 500

const { t } = useI18n()
const toast = useToast()

const items = ref<LeaveCarryoverCandidate[]>([])
const selected = ref<number[]>([])
const saving = ref(false)
const error = ref('')
let sequence = 0

const ready = computed(() => items.value.filter(item => item.state === 'ready'))
const pending = computed(() => items.value.filter(item => item.state !== 'done'))

function hours(value: number): string {
  const absolute = Math.abs(value)
  return `${value < 0 ? '−' : ''}${Math.floor(absolute / 60)}:${String(absolute % 60).padStart(2, '0')}`
}

function message(cause: any): string {
  return cause?.response?.data?.error?.message || t('payroll_absence.messages.load_failed')
}

async function load() {
  const current = ++sequence
  error.value = ''
  if (!Number.isInteger(props.year) || props.year < 2001 || props.year > 2100) {
    items.value = []
    return
  }
  try {
    const loaded = await payrollAbsenceApi.leaveCarryover(props.year)
    if (current !== sequence) return
    items.value = loaded
    selected.value = ready.value.map(item => item.employment_id)
  } catch (cause) {
    if (current !== sequence) return
    items.value = []
    error.value = message(cause)
  }
}

async function apply() {
  const chosen = ready.value.filter(item => selected.value.includes(item.employment_id))
  if (chosen.length === 0) return
  saving.value = true
  error.value = ''
  let created = 0
  try {
    for (let index = 0; index < chosen.length; index += CARRYOVER_CHUNK) {
      created += await payrollAbsenceApi.createLeaveCarryover({
        year: props.year,
        items: chosen.slice(index, index + CARRYOVER_CHUNK)
          .map(item => ({ employment_id: item.employment_id, minutes: item.minutes })),
      })
    }
    toast.success(t('payroll_absence.leave.carryover.created', { count: created }, created))
    await load()
    emit('changed')
  } catch (cause) {
    const text = message(cause)
    await load()
    error.value = text
    if (created > 0) emit('changed')
  } finally {
    saving.value = false
  }
}

watch(() => [props.year, props.reloadKey], () => { void load() }, { immediate: true })
</script>

<template>
  <section
    v-if="items.length > 0 || error"
    class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
    data-test="leave-carryover"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="font-semibold text-neutral-900">{{ t('payroll_absence.leave.carryover.title', { from: year - 1, to: year }) }}</h2>
        <p class="mt-1 text-sm text-neutral-500">
          {{ t(pending.length > 0 ? 'payroll_absence.leave.carryover.hint' : 'payroll_absence.leave.carryover.all_done', { from: year - 1, to: year }) }}
        </p>
      </div>
      <button
        v-if="canWrite && ready.length > 0"
        type="button"
        :class="btnFilled('primary')"
        :disabled="saving || selected.length === 0"
        data-test="leave-carryover-apply"
        @click="apply"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.check" /></svg>
        {{ t('payroll_absence.leave.carryover.apply', { count: selected.length }) }}
      </button>
    </div>
    <p v-if="error" class="mt-3 rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700" role="alert">{{ error }}</p>
    <ul v-if="items.length > 0" class="mt-4 max-h-96 divide-y divide-neutral-200 overflow-y-auto rounded-lg border border-neutral-200">
      <li v-for="item in items" :key="item.employment_id" class="flex flex-wrap items-center gap-3 p-3" :data-test="`leave-carryover-${item.employment_id}`">
        <input
          v-if="canWrite"
          v-model="selected"
          type="checkbox"
          :value="item.employment_id"
          :disabled="item.state !== 'ready'"
          :aria-label="item.employee_name"
          class="h-4 w-4 rounded border-neutral-300 text-payroll-600 focus:ring-payroll-500"
        >
        <span class="min-w-0 flex-1">
          <span class="block font-medium text-neutral-900">{{ item.employee_name }}<template v-if="personalNumberLabel(t, item.employment_code)"> · {{ personalNumberLabel(t, item.employment_code) }}</template></span>
          <span class="mt-1 block text-xs" :class="item.state === 'ready' || item.state === 'done' ? 'text-neutral-500' : 'text-warning-700'">
            {{ t(`payroll_absence.leave.carryover.state.${item.state}`, { from: year - 1, hours: hours(item.state === 'ready' || item.state === 'done' ? item.minutes : Math.abs(item.minutes)) }) }}
          </span>
        </span>
        <button
          v-if="item.state === 'entitlement_missing' || item.state === 'overdrawn'"
          type="button"
          :class="btnOutline('neutral')"
          @click="emit('openYear', year - 1)"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path :d="ICONS.calendar" /></svg>
          {{ t('payroll_absence.leave.carryover.open_year', { from: year - 1 }) }}
        </button>
      </li>
    </ul>
  </section>
</template>
