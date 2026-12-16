<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollRun, type PayrollRunEmploymentRepair } from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import Drawer from '@/components/ui/Drawer.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { parsePayrollAmountToMinor, payrollMinorToInput } from '@/pages/payroll/payrollComponentsUi'

const props = defineProps<{
  run: PayrollRun
  target: { employmentId: number, label: string } | null
}>()

const emit = defineEmits<{
  changed: []
  closeTarget: []
}>()

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const drawerOpen = ref(false)
const repair = ref<PayrollRunEmploymentRepair | null>(null)
const values = ref<Record<number, string>>({})
const reason = ref('')
const error = ref('')
const busy = ref(false)
const acceptedVersion = ref<number | null>(null)
const canMutate = computed(() => auth.canWrite('payroll.reopen') && auth.canWrite('payroll.inputs.write'))
const canRecalculate = computed(() => canMutate.value && auth.canWrite('payroll.calculate') && auth.canWrite('payroll.approve'))
const amounts = computed(() => (repair.value?.inputs ?? []).map(input => ({
  id: input.id,
  row_version: input.row_version,
  amount_minor: parsePayrollAmountToMinor(values.value[input.id] ?? ''),
  previous: input.amount_minor,
})))
const dirty = computed(() => repair.value
  ? amounts.value.some(item => item.amount_minor !== item.previous)
  : reason.value.trim() !== '')
const validAmounts = computed(() => amounts.value.length > 0
  && amounts.value.every(item => item.amount_minor !== null && item.amount_minor >= 0))

watch(() => props.target, target => {
  if (!target || !canMutate.value) return
  repair.value = null
  error.value = ''
  reason.value = ''
  drawerOpen.value = true
}, { immediate: true })

function fill(value: PayrollRunEmploymentRepair) {
  repair.value = value
  values.value = Object.fromEntries(value.inputs.map(input => [input.id, payrollMinorToInput(input.amount_minor)]))
}

function close() {
  if (busy.value) return
  drawerOpen.value = false
  error.value = ''
  emit('closeTarget')
}

async function resume() {
  if (busy.value || !canMutate.value) return
  drawerOpen.value = true
  busy.value = true
  error.value = ''
  try {
    const value = await payrollApi.runEmploymentRepair(props.run.id)
    if (value) fill(value)
    else {
      emit('changed')
      error.value = t('payroll.runs.employment_repair.stale')
    }
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.runs.employment_repair.failed'))
  } finally {
    busy.value = false
  }
}

async function release() {
  if (!props.target || busy.value || !canMutate.value || reason.value.trim() === '') return
  busy.value = true
  error.value = ''
  try {
    const result = await payrollApi.repairRunEmployment(props.run.id, 'release', {
      row_version: props.run.row_version,
      employment_id: props.target.employmentId,
      reason: reason.value.trim(),
    })
    acceptedVersion.value = result.run.row_version
    if (result.repair) fill(result.repair)
    emit('changed')
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.runs.employment_repair.failed'))
  } finally {
    busy.value = false
  }
}

async function complete(operation: 'recalculate' | 'discard') {
  if (busy.value || !repair.value || !canMutate.value) return
  if (operation === 'discard' && !window.confirm(t('payroll.runs.employment_repair.discard_confirm'))) return
  if (operation === 'recalculate' && (!dirty.value || !validAmounts.value || !canRecalculate.value)) return
  busy.value = true
  error.value = ''
  try {
    await payrollApi.repairRunEmployment(props.run.id, operation, {
      row_version: Math.max(props.run.row_version, acceptedVersion.value ?? 0),
      ...(operation === 'recalculate' ? {
        inputs: amounts.value
          .filter(item => item.amount_minor !== item.previous)
          .map(({ id, row_version, amount_minor }) => ({ id, row_version, amount_minor: amount_minor! })),
      } : {}),
    })
    repair.value = null
    drawerOpen.value = false
    emit('closeTarget')
    emit('changed')
    toast.success(t(operation === 'recalculate' ? 'payroll.runs.employment_repair.done' : 'payroll.runs.employment_repair.discarded'))
  } catch (failure) {
    error.value = apiErrorMessage(failure, t('payroll.runs.employment_repair.failed'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="run.employment_repair" class="my-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-warning-200 bg-warning-50 p-3 text-sm text-warning-800">
    <p>{{ t('payroll.runs.employment_repair.pending') }}</p>
    <button v-if="canMutate" data-testid="payroll-run-repair-resume" type="button" :class="[btnOutline('warning'), 'whitespace-nowrap']" :disabled="busy" @click="resume">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
      {{ t('payroll.runs.employment_repair.resume') }}
    </button>
  </div>

  <Drawer v-if="drawerOpen" :title="t('payroll.runs.employment_repair.title')" :subtitle="target?.label" :dirty="dirty && !busy" @close="close">
    <div class="space-y-4 p-4">
      <p v-if="error" class="rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700" role="alert">{{ error }}</p>
      <p v-if="busy && !repair && !target" class="text-sm text-neutral-500" role="status">{{ t('common.loading') }}</p>
      <form v-else-if="!repair && target" class="space-y-4" @submit.prevent="release">
        <p class="text-sm text-neutral-700">{{ t('payroll.runs.employment_repair.release_hint') }}</p>
        <label class="block text-sm">
          <span class="mb-1 block font-medium">{{ t('payroll.runs.employment_repair.reason') }}</span>
          <textarea v-model="reason" data-testid="payroll-run-repair-reason" required maxlength="500" rows="3" class="w-full rounded-md border border-neutral-300 bg-surface px-3 py-2" />
        </label>
        <button type="submit" data-testid="payroll-run-repair-release" :class="[btnFilled('warning'), 'whitespace-nowrap']" :disabled="busy || reason.trim() === ''">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
          {{ t('payroll.runs.employment_repair.release') }}
        </button>
      </form>
      <form v-else-if="repair" class="space-y-4" @submit.prevent="complete('recalculate')">
        <p class="text-sm text-neutral-700">{{ t('payroll.runs.employment_repair.amounts_hint') }}</p>
        <label v-for="input in repair.inputs" :key="input.id" class="block text-sm">
          <span class="mb-1 block font-medium">{{ input.component_name }}</span>
          <input v-model="values[input.id]" :data-testid="`payroll-run-repair-amount-${input.id}`" :disabled="busy || !canRecalculate" inputmode="decimal" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm" required>
        </label>
        <div class="flex flex-wrap gap-2">
          <button v-if="canRecalculate" type="submit" data-testid="payroll-run-repair-recalculate" :class="[btnFilled('primary'), 'whitespace-nowrap']" :disabled="busy || !dirty || !validAmounts">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
            {{ t('payroll.runs.employment_repair.recalculate') }}
          </button>
          <button type="button" data-testid="payroll-run-repair-discard" :class="[btnOutline('danger'), 'whitespace-nowrap']" :disabled="busy" @click="complete('discard')">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('payroll.runs.employment_repair.discard') }}
          </button>
        </div>
      </form>
    </div>
  </Drawer>
</template>
