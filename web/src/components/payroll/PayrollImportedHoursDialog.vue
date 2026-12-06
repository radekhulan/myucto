<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { apiErrorCode, apiErrorMessage, yearClosedTarget } from '@/api/errors'
import { payrollApi, type PayrollImportedHoursPayload, type PayrollImportedHoursPreview } from '@/api/payroll'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formatDate, formatMoneyMinor, formatPeriod } from '@/composables/useFormat'
import { parsePayrollAmountToMinor, payrollMinorToInput } from '@/pages/payroll/payrollComponentsUi'
import { formatPayrollDuration, parsePayrollDurationDraft } from '@/pages/payroll/payrollDuration'

const props = defineProps<{ period: string; employmentId: number; employeeId: number; name: string; hasNext: boolean; waiting: boolean }>()
const emit = defineEmits<{ close: []; next: []; converted: [payableMinor: number, advance: boolean] }>()
const { t } = useI18n()
const key = 'payroll.quick_inputs.conversion.'
const formId = useId()
const preview = ref<PayrollImportedHoursPreview | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const errorCode = ref('')
const yearTarget = ref<ReturnType<typeof yearClosedTarget>>(null)
const rate = ref('')
const basis = ref('')
const hours = ref('')
const days = ref('')
const focus = ref<HTMLElement | null>(null)
const message = ref<HTMLElement | null>(null)
let mounted = true
const daysValue = computed(() => days.value.trim() === '' ? null : Number(days.value))
const units = computed(() => parsePayrollDurationDraft(hours.value, preview.value?.worked_duration_units))
const rateMinor = computed(() => preview.value?.needs_terms ? parsePayrollAmountToMinor(rate.value) : preview.value?.hourly_rate_minor ?? null)
const validDays = computed(() => daysValue.value === null || (/^\d+$/.test(days.value.trim()) && daysValue.value <= 31))
const estimate = computed(() => {
  if (units.value === null || units.value > 31 * 24 * 3000 || rateMinor.value === null || rateMinor.value <= 0) return null
  return Math.round(rateMinor.value * units.value / 3000)
})
const canSubmit = computed(() => !props.waiting && !loading.value && !saving.value && preview.value !== null && estimate.value !== null && validDays.value
  && (daysValue.value === null || (daysValue.value === 0) === (units.value === 0))
  && (!preview.value.needs_terms || basis.value.trim() !== ''))
const locked = computed(() => errorCode.value === 'payroll_time_locked')

function showError(failure: unknown) {
  error.value = apiErrorMessage(failure, t(`${key}failed`))
  errorCode.value = apiErrorCode(failure)
  yearTarget.value = yearClosedTarget(failure)
  void nextTick(() => message.value?.focus({ preventScroll: true }))
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  errorCode.value = ''
  yearTarget.value = null
  preview.value = null
  try {
    const data = await payrollApi.importedHoursPreview(props.period, props.employmentId)
    if (!mounted) return
    preview.value = data
    rate.value = data.suggested_rate_minor === null ? '' : payrollMinorToInput(data.suggested_rate_minor)
    basis.value = data.basis || t(`${key}agreement_${data.relation_type}`)
    hours.value = formatPayrollDuration(data.worked_duration_units)
    days.value = data.worked_days === null ? '' : String(data.worked_days)
  } catch (failure) {
    if (mounted) showError(failure)
  } finally {
    if (mounted) loading.value = false
  }
}

async function submit(advance: boolean): Promise<void> {
  const data = preview.value
  if (!canSubmit.value || !data || units.value === null || rateMinor.value === null) return
  error.value = ''
  errorCode.value = ''
  saving.value = true
  const payload: PayrollImportedHoursPayload = {
    token: data.token,
    confirm_ordinary_month: true,
    worked_duration_units: units.value,
    worked_days: daysValue.value,
    ...(data.needs_terms ? { hourly_rate_minor: rateMinor.value, basis: basis.value.trim() } : {}),
  }
  try {
    const result = await payrollApi.convertImportedHours(props.period, props.employmentId, payload)
    if (mounted) emit('converted', result.payable_total_minor, advance)
  } catch (failure) {
    if (mounted) {
      showError(failure)
      if (errorCode.value === 'row_version_conflict' || locked.value || yearTarget.value) preview.value = null
    }
  } finally {
    if (mounted) saving.value = false
  }
}

onMounted(() => {
  focus.value?.focus({ preventScroll: true })
  void load()
})
onBeforeUnmount(() => { mounted = false })
</script>

<template>
  <Modal :title="t(`${key}title`)" width-class="max-w-lg" @close="!saving && !waiting && emit('close')">
    <div ref="focus" tabindex="-1" class="outline-none" data-test="imported-hours-dialog">
      <div class="text-sm font-semibold text-neutral-900">{{ name }}</div>
      <div class="mb-4 text-sm text-neutral-600">{{ formatPeriod(period) }}</div>
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <div v-if="error" ref="message" role="alert" tabindex="-1" class="mb-4 rounded-md border border-warning-200 bg-warning-50 p-3 text-sm text-warning-800" data-test="imported-hours-error">
        {{ error }}
        <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1">
          <RouterLink v-if="yearTarget" :to="yearTarget" class="underline" @click="emit('close')">{{ t('payroll.year_close.open_action') }}</RouterLink>
          <RouterLink v-else-if="locked" :to="{ name: 'payroll-runs', query: { period } }" class="underline" @click="emit('close')">{{ t(`${key}open_run`) }}</RouterLink>
          <template v-else>
            <RouterLink :to="{ name: 'payroll-time', query: { period, employment: String(employmentId) } }" class="underline" @click="emit('close')">{{ t(`${key}open_time`) }}</RouterLink>
            <RouterLink :to="{ name: 'payroll-components', query: { tab: 'inputs', period, employment: String(employmentId) } }" class="underline" @click="emit('close')">{{ t(`${key}open_inputs`) }}</RouterLink>
            <RouterLink :to="{ name: 'payroll-people', query: { person: String(employeeId), employment: String(employmentId) } }" class="underline" @click="emit('close')">{{ t(`${key}open_agreement`) }}</RouterLink>
          </template>
        </div>
      </div>
      <form v-if="preview" :id="formId" class="space-y-4" @submit.prevent="submit(hasNext)">
        <dl class="grid grid-cols-2 gap-3 rounded-lg bg-neutral-50 p-3 text-sm">
          <div>
            <dt class="text-neutral-600">{{ t(`${key}original`) }}</dt>
            <dd class="mt-1 font-semibold tabular-nums">{{ preview.imported_wage_minor === null ? t(`${key}no_amount`) : formatMoneyMinor(preview.imported_wage_minor) }}</dd>
          </div>
          <div>
            <dt class="text-neutral-600">{{ t(`${key}estimate`) }}</dt>
            <dd class="mt-1 font-semibold tabular-nums" data-test="imported-hours-estimate">{{ estimate === null ? '—' : formatMoneyMinor(estimate) }}</dd>
          </div>
        </dl>
        <div class="grid grid-cols-2 gap-3">
          <label class="text-sm text-neutral-700">{{ t(`${key}hours`) }}
            <input v-model="hours" inputmode="decimal" required :disabled="saving" data-test="imported-hours-hours" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2">
            <span v-if="units === null || units > 31 * 24 * 3000" class="mt-1 block text-xs text-warning-800">{{ t(`${key}hours_hint`) }}</span>
          </label>
          <label class="text-sm text-neutral-700">{{ t(`${key}days`) }}
            <input v-model="days" inputmode="numeric" :disabled="saving" data-test="imported-hours-days" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2">
            <span v-if="!validDays || (daysValue !== null && (daysValue === 0) !== (units === 0))" class="mt-1 block text-xs text-warning-800">{{ t(`${key}days_hint`) }}</span>
          </label>
        </div>
        <div v-if="preview.needs_terms" class="grid gap-3 border-t border-neutral-200 pt-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
          <label class="text-sm text-neutral-700">{{ t(`${key}rate`) }}
            <input v-model="rate" inputmode="decimal" required :disabled="saving" data-test="imported-hours-rate" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2">
          </label>
          <label class="text-sm text-neutral-700">{{ t(`${key}basis`) }}
            <input v-model="basis" maxlength="255" required :disabled="saving" data-test="imported-hours-basis" class="mt-1 w-full rounded-md border border-neutral-300 bg-surface px-3 py-2">
          </label>
          <p class="text-xs text-neutral-600 sm:col-span-2">{{ t(`${key}rate_effective`, { date: formatDate(preview.effective_from) }) }} {{ preview.suggested_rate_minor !== null ? t(`${key}inferred_rate`) : '' }}</p>
        </div>
        <p v-else class="text-sm text-neutral-600">{{ t(`${key}saved_rate`, { rate: formatMoneyMinor(preview.hourly_rate_minor ?? 0) }) }}</p>
        <p class="text-sm text-neutral-700">{{ t(`${key}confirmation`) }}</p>
      </form>
    </div>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="btnOutline('neutral')" :disabled="saving || waiting" @click="emit('close')">{{ t('common.cancel') }}</button>
        <button v-if="hasNext" type="button" :class="btnOutline('neutral')" :disabled="loading || saving || waiting" data-test="imported-hours-skip" @click="emit('next')">{{ t(`${key}skip`) }}</button>
        <button v-if="error && !preview && !locked && !yearTarget" type="button" :class="btnOutline('primary')" :disabled="loading || saving || waiting" @click="load()">{{ t(`${key}reload`) }}</button>
        <button v-if="preview" type="submit" :form="formId" :class="btnFilled('primary')" :disabled="!canSubmit" data-test="imported-hours-submit">
          {{ saving ? t('common.loading') : t(`${key}${hasNext ? 'submit_next' : 'submit'}`) }}
        </button>
      </div>
    </template>
  </Modal>
</template>
