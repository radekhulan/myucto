<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { apiErrorMessage } from '@/api/errors'
import { posShiftsApi, type PosShiftScope, type PosShiftState } from '@/api/posShifts'
import { moneyInput } from './posModel'

const props = defineProps<{ scope: PosShiftScope, userId: number, register: string, outboxCount: number }>()
defineEmits<{ close: [] }>()
const { t, locale } = useI18n()

const state = ref<PosShiftState>()
const busy = ref(false)
const loading = ref(true)
const error = ref('')
const mode = ref<'move' | 'close'>()
const amount = ref('')
const note = ref('')
const direction = ref<'in' | 'out'>('in')
interface ShiftOperation {
  key: string
  mode?: 'move' | 'close'
  shiftId?: number
  amount: string
  note: string
  direction: 'in' | 'out'
  expectedAmount?: string
}

const pending = ref<ShiftOperation>()
const operationKey = `myucto.pos.shift.${props.userId}.${props.scope.supplierId}.${props.scope.registerId}.${props.scope.deviceId ?? 0}`

const controller = new AbortController()

const active = computed(() => state.value?.active)
const summary = computed(() => active.value ?? state.value?.latest_closed)
const cents = computed(() => moneyInput(amount.value))
const amountValid = computed(() => cents.value !== null && (mode.value !== 'move' || cents.value > 0))
const difference = computed(() => {
  const expected = active.value ? moneyInput(active.value.expected_amount) : null
  return cents.value === null || expected === null ? null : (cents.value - expected) / 100
})

function currency(value: string | number) {
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(Number(value))
}

async function refresh() {
  error.value = ''
  loading.value = true
  try {
    state.value = await posShiftsApi.status(props.scope, controller.signal)
    const saved = pending.value
    if (saved && ((!saved.mode && state.value.active?.opened_by === props.userId)
      || (saved.mode === 'close' && state.value.latest_closed && state.value.latest_closed.id === saved.shiftId
        && moneyInput(state.value.latest_closed.counted_amount ?? '') === moneyInput(saved.amount)))) {
      clearPending()
      selectMode()
    }
  }
  catch (issue) { if (!controller.signal.aborted) error.value = apiErrorMessage(issue, t('pos.shift.load_failed')) }
  finally { loading.value = false }
}

onMounted(() => {
  try {
    const saved = localStorage.getItem(operationKey)
    if (saved) {
      const entry = JSON.parse(saved) as ShiftOperation
      if (typeof entry.key === 'string' && moneyInput(entry.amount) !== null) {
        pending.value = entry
        mode.value = entry.mode
        amount.value = entry.amount
        note.value = entry.note
        direction.value = entry.direction
      }
    }
  } catch {
    error.value = t('pos.storage_error')
  }
  void refresh()
})
onUnmounted(() => controller.abort())

function selectMode(next?: 'move' | 'close') {
  mode.value = next
  amount.value = ''
  note.value = ''
  error.value = ''
}

function clearPending() {
  localStorage.removeItem(operationKey)
  pending.value = undefined
}
async function submit() {
  if (busy.value || !amountValid.value || cents.value === null) return
  const shift = active.value
  const stateBefore = state.value
  const next = mode.value
  const value = (cents.value / 100).toFixed(2)
  const text = note.value.trim()
  const choice = direction.value
  const attempt = pending.value ?? {
    key: crypto.randomUUID(), mode: next, shiftId: shift?.id, amount: value, note: text, direction: choice,
    expectedAmount: shift?.expected_amount,
  }
  if (attempt.mode !== next || attempt.shiftId !== shift?.id) {
    error.value = t('pos.shift.retry_original')
    return
  }
  if ((next === 'close' && (!shift || !stateBefore?.can_close || props.outboxCount || (difference.value !== 0 && !text))) ||
      (next === 'move' && (!shift || !stateBefore?.can_move)) || (!next && !stateBefore?.can_open)) return
  busy.value = true
  error.value = ''
  try {
    localStorage.setItem(operationKey, JSON.stringify(attempt))
  } catch {
    busy.value = false
    error.value = t('pos.storage_error')
    return
  }
  pending.value = attempt
  try {
    if (shift && next === 'close') {
      await posShiftsApi.close(props.scope, shift.id, {
        counted_amount: attempt.amount, expected_amount: attempt.expectedAmount ?? shift.expected_amount, note: attempt.note,
      })
    } else if (shift && next === 'move') {
      await posShiftsApi.move(props.scope, shift.id, {
        amount: attempt.amount, direction: attempt.direction, note: attempt.note,
      }, attempt.key)
    } else {
      await posShiftsApi.open(props.scope, attempt.amount, attempt.key)
    }
    clearPending()
    selectMode()
    await refresh()
  } catch (issue) {
    const status = (issue as { response?: { status?: number } })?.response?.status
    if (status !== undefined && status >= 400 && status < 500 && status !== 408) {
      clearPending()
      if (status === 409) await refresh()
    }
    error.value = apiErrorMessage(issue, t('pos.shift.save_failed'))
  } finally { busy.value = false }
}
</script>

<template>
  <Modal :title="t('pos.shift.title')" width-class="max-w-2xl" @close="$emit('close')">
    <div class="space-y-4">
      <p class="text-sm font-semibold text-neutral-700">{{ register }}</p>
      <p v-if="error" role="alert" class="rounded-lg bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <button v-else-if="!state" type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="refresh">{{ t('pos.retry') }}</button>
      <template v-else>
        <section v-if="summary" class="space-y-2 rounded-lg border border-neutral-200 bg-neutral-50 p-3" :aria-label="t('pos.shift.summary')">
          <h3 class="font-semibold">{{ t(active ? 'pos.shift.active' : 'pos.shift.latest_closed') }}</h3>
          <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div v-for="[key, value] in [
              ['opening', summary.opening_amount],
              ['incoming', summary.incoming_amount],
              ['outgoing', summary.outgoing_amount],
              ['expected', summary.expected_amount],
              ['counted', summary.counted_amount],
              ['difference', summary.difference_amount],
            ]" v-show="value !== null" :key="String(key)" class="min-w-0">
              <dt class="text-neutral-600">{{ t('pos.shift.' + key) }}</dt>
              <dd class="font-semibold tabular-nums">{{ value === null ? '' : currency(value) }}</dd>
            </div>
          </dl>
          <p v-if="summary.late_movement_count" role="status" class="text-sm text-warning-800">
            {{ t('pos.shift.late', { count: summary.late_movement_count, amount: currency(summary.late_net_amount ?? 0) }) }}
          </p>
        </section>

        <div v-if="active && !mode" class="flex flex-wrap gap-2">
          <button v-if="state.can_move" type="button" :class="[btnOutline('primary'), 'min-h-11']" @click="selectMode('move')">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
            {{ t('pos.shift.movement') }}
          </button>
          <button v-if="state.can_close" type="button" :class="[btnFilled('primary'), 'min-h-11']"
            :disabled="outboxCount > 0" @click="selectMode('close')">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
            {{ t('pos.shift.close') }}
          </button>
          <p v-if="outboxCount" role="status" class="w-full text-sm text-warning-800">{{ t('pos.shift.sync_before_close') }}</p>
        </div>

        <form v-else-if="mode || (!active && state.can_open)" class="space-y-3" @submit.prevent="submit">
          <label v-if="mode === 'move'" class="grid gap-1 text-sm font-medium">
            {{ t('pos.shift.movement') }}
            <select v-model="direction" :class="[formInput, 'min-h-11']" :disabled="busy || !!pending">
              <option value="in">{{ t('pos.shift.bank_in') }}</option>
              <option value="out">{{ t('pos.shift.bank_out') }}</option>
            </select>
          </label>
          <label class="grid gap-1 text-sm font-medium">
            {{ t(mode === 'move' ? 'pos.shift.movement_amount' : mode === 'close' ? 'pos.shift.counted' : 'pos.shift.opening') }}
            <input v-model="amount" :class="[formInput, 'min-h-11 tabular-nums']" inputmode="decimal" autocomplete="off"
              required :aria-invalid="amount !== '' && !amountValid" :disabled="busy || !!pending" />
          </label>
          <label v-if="mode" class="grid gap-1 text-sm font-medium">
            {{ t('pos.shift.note') }}
            <input v-model="note" :class="[formInput, 'min-h-11']" maxlength="255" :required="mode === 'close' && difference !== 0" :disabled="busy || !!pending" />
          </label>
          <p v-if="mode === 'close' && difference !== null" role="status" class="text-sm font-semibold">
            {{ t('pos.shift.difference') }} {{ currency(difference) }}
          </p>
          <div class="flex flex-wrap justify-end gap-2">
            <button v-if="mode" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || !!pending" @click="selectMode()">
              {{ t('common.cancel') }}
            </button>
            <button type="submit" :class="[btnFilled('primary'), 'min-h-11']"
              :disabled="!amountValid || busy || (mode === 'close' && (outboxCount > 0 || (difference !== 0 && !note.trim())))">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t(mode === 'move' ? 'pos.shift.record_movement' : mode === 'close' ? 'pos.shift.close' : 'pos.shift.open') }}
            </button>
          </div>
        </form>
        <p v-else class="text-sm text-neutral-600">{{ t('pos.shift.no_open') }}</p>
      </template>
    </div>
  </Modal>
</template>
