<script setup lang="ts">
import { isAxiosError } from 'axios'
import { computed, defineComponent, nextTick, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { apiErrorMessage } from '@/api/errors'
import {
  posApi, type PosReturnHistoryItem, type PosReceipt, type PosReceiptHistoryItem, type PosReceiptReturn, type PosReceiptReturnDetail,
  type PosReceiptReturnRequest, type PosReturnChannel,
} from '@/api/pos'
import type { CashRegister } from '@/api/cash'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { formatDateTime } from '@/composables/useFormat'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import PosRefundEet from './PosRefundEet.vue'
import PosReceiptPrintLinks from './PosReceiptPrintLinks.vue'

const props = defineProps<{
  supplierId: number
  deviceId?: number
  cashRegisterId?: number
  fixedRegister?: boolean
  registers: CashRegister[]
  storageKey: string
  recent: PosReceipt[]
  online: boolean
  receiptPaper: 58 | 80
  refundMode?: boolean
  canReturn: boolean
  canReturnCash: boolean
  blocked: boolean
}>()
const emit = defineEmits<{
  close: []
  busy: [value: boolean]
  'open-local': [receipt: PosReceipt]
}>()

const { t, locale } = useI18n()
const control = [formInput, 'min-h-11 text-base']
const query = ref('')
const deviceOnly = ref(false)
const history = ref<PosReceiptHistoryItem[]>([])
const view = ref<'receipts' | 'open' | 'paid'>('receipts')
const PlainHistory = defineComponent({
  inheritAttrs: false,
  setup: (_, { slots }) => () => slots.default?.(),
})
const showTabs = computed(() => !!props.refundMode && props.canReturn)
const tabs = computed(() => [
  { key: 'receipts', icon: 'search', label: t('pos.history_short') },
  { key: 'open', icon: 'clock', label: t('pos.returns.in_progress') },
  { key: 'paid', icon: 'clipboardCheck', label: t('pos.returns.paid_returns') },
] as const)
const returns = ref<PosReturnHistoryItem[]>([])
const moreReturns = ref(false)
const historyLoading = ref(false)
const historyError = ref('')
const detail = ref<PosReceiptReturnDetail>()
const detailId = ref<number>()
const detailLoading = ref(false)
const selected = ref<PosReceiptReturn>()
const quantities = ref<Record<number, string>>({})
const returnChannel = ref<PosReturnChannel | ''>('')
const register = ref<number>()
const confirmed = ref(false)
const busy = ref(false)
const error = ref('')
const outcomeUnknown = ref(false)
const completionAttempted = ref(false)
const manualTerminal = ref(false)
const heading = ref<HTMLElement>()
interface PendingDraft {
  receiptId: number
  key: string
  body: PosReceiptReturnRequest
}
const pendingKey = `${props.storageKey}.refund`
const pending = ref<PendingDraft | null>(null)
try {
  const saved = localStorage.getItem(pendingKey)
  if (saved) pending.value = JSON.parse(saved) as PendingDraft
} catch {
  error.value = t('pos.returns.storage_error')
}

let historyRequest: AbortController | undefined
let detailRequest: AbortController | undefined

const canMutate = computed(() => props.online && props.canReturn && !props.blocked && !busy.value)
const canContactRefund = computed(() => !detail.value?.requires_eet_device
  || (props.deviceId !== undefined && detail.value.may_correct_eet))
const canCash = computed(() => detail.value?.cash_available && props.canReturnCash && (props.fixedRegister
  ? props.cashRegisterId !== undefined : props.registers.length > 0))
const cashUnavailable = computed(() => props.canReturnCash && detail.value?.cash_available === false
  ? t('cash.error.refund_not_enabled') : t('pos.returns.cash_unavailable'))
const channels = computed<PosReturnChannel[]>(() => {
  if (canContactRefund.value && detail.value?.channel === 'cash' && canCash.value) return ['cash', 'bank_transfer']
  if (canContactRefund.value && detail.value?.channel === 'card_terminal') return ['card_terminal', 'bank_transfer']
  return ['bank_transfer']
})
const available = computed(() => detail.value?.items.filter(item => Number(item.available_quantity) > 0) ?? [])
const badQuantity = computed(() => available.value.some(item => {
  const amount = quantity(quantities.value[item.id] ?? '')
  return amount === null || amount > Number(item.available_quantity)
}))
const lines = computed(() => available.value.flatMap(item => {
  const amount = quantity(quantities.value[item.id] ?? '')
  return amount ? [{ id: item.id, quantity: String(amount) }] : []
}))
const canPrepare = computed(() => canMutate.value && !pending.value && detail.value?.allow_return
  && lines.value.length > 0 && !badQuantity.value && returnChannel.value !== '' && channels.value.includes(returnChannel.value)
  && (returnChannel.value !== 'cash' || (canCash.value && register.value !== undefined)))
const payoutAmountValid = computed(() => {
  const amount = Number(selected.value?.amount)
  return Number.isFinite(amount) && Math.abs(amount) > 0
})
const terminalState = computed(() => selected.value?.terminal_reversal)
const useTerminalReversal = computed(() => terminalState.value && terminalState.value !== 'rejected'
  && (terminalState.value !== 'available' || !manualTerminal.value))
const mayStartReversal = computed(() => canMutate.value && !detailLoading.value && payoutAmountValid.value
  && (!detail.value?.requires_eet_device || detail.value.may_correct_eet))
const previousReturns = computed(() => detail.value?.returns.filter(row => row.invoice_id !== selected.value?.invoice_id) ?? [])
const selectedRegister = computed(() => registersById.value.get(selected.value?.cash_register_id ?? 0))
const registersById = computed(() => new Map(props.registers.map(account => [account.id, account])))
const registerMatches = computed(() => !props.fixedRegister || !selected.value?.cash_register_id
  || props.cashRegisterId === selected.value.cash_register_id)
const canCompleteChannel = computed(() => selected.value?.channel === 'bank_transfer'
  || (canContactRefund.value && (selected.value?.channel !== 'cash' || (canCash.value && registerMatches.value))))

watch(channels, (allowed) => {
  if (returnChannel.value && !allowed.includes(returnChannel.value)) returnChannel.value = ''
})

function quantity(value: string): number | null {
  const text = value.trim().replace(',', '.')
  if (!text) return 0
  return /^\d{1,9}(?:\.\d{1,3})?$/.test(text) ? Number(text) : null
}

function money(value: string): string {
  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(Math.abs(Number(value)))
}

function volume(value: string): string {
  return new Intl.NumberFormat(locale.value, { maximumFractionDigits: 3, useGrouping: false }).format(Number(value))
}

function channelLabel(value: PosChannelOrTransfer): string {
  return value === 'bank_transfer' ? t('pos.returns.bank_transfer') : t(`pos.channel.${value}`)
}
type PosChannelOrTransfer = PosReceiptHistoryItem['channel'] | PosReturnChannel

function statusLabel(status: string) {
  switch (status) {
    case 'paid':
    case 'settled':
    case 'operator_confirmed':
      return t('pos.paid')
    case 'draft':
      return t('pos.returns.draft')
    case 'cancelled':
      return t('pos.returns.cancelled')
    default:
      return t('pos.returns.awaiting_payment')
  }
}

function openReturn(value: PosReceiptReturn): boolean {
  return ['draft', 'issued', 'sent', 'reminded'].includes(value.status)
}

function writePending(next: PendingDraft | null) {
  if (next) localStorage.setItem(pendingKey, JSON.stringify(next))
  else localStorage.removeItem(pendingKey)
  pending.value = next
}

function syncPending(event: StorageEvent) {
  if (event.key !== pendingKey) return
  try { pending.value = event.newValue ? JSON.parse(event.newValue) as PendingDraft : null }
  catch { error.value = t('pos.returns.storage_error') }
}
window.addEventListener('storage', syncPending)
onUnmounted(() => {
  window.removeEventListener('storage', syncPending)
  historyRequest?.abort()
  detailRequest?.abort()
})

async function loadHistory(append = false) {
  historyRequest?.abort()
  historyError.value = ''
  if (!props.online) {
    historyLoading.value = false
    return
  }
  const controller = new AbortController()
  historyRequest = controller
  historyLoading.value = true
  try {
    const params = { q: query.value.trim() || undefined, device_id: deviceOnly.value ? props.deviceId : undefined }
    if (view.value === 'receipts') {
      const result = await posApi.receiptHistory(props.supplierId, params, controller.signal)
      if (!controller.signal.aborted) history.value = result
    } else {
      const last = append ? returns.value.at(-1) : undefined
      const result = await posApi.returnHistory(props.supplierId, {
        ...params, return_view: view.value, before_receipt: last?.receipt_id, before_credit: last?.invoice_id,
      }, controller.signal)
      if (controller.signal.aborted) return
      returns.value = last ? [...returns.value, ...result.items] : result.items
      moreReturns.value = result.has_more
    }
  } catch (issue) {
    if (!controller.signal.aborted) {
      history.value = []
      historyError.value = apiErrorMessage(issue, t('pos.returns.history_error'))
    }
  } finally {
    if (historyRequest === controller) historyLoading.value = false
  }
}

watch([showTabs, () => props.canReturn], () => {
  view.value = 'receipts'
  returns.value = []
  moreReturns.value = false
})
watch(view, () => { void loadHistory() })
watch([query, deviceOnly, () => props.deviceId, () => props.online], (_, __, onCleanup) => {
  historyRequest?.abort()
  returns.value = []
  moreReturns.value = false
  const timer = setTimeout(() => { void loadHistory() }, 220)
  onCleanup(() => clearTimeout(timer))
})
void loadHistory()

async function loadDetail(id: number, preserveSelection = false) {
  detailRequest?.abort()
  detailId.value = id
  if (!preserveSelection) {
    detail.value = undefined
    selected.value = undefined
    quantities.value = {}
    outcomeUnknown.value = false
    completionAttempted.value = false
    confirmed.value = false
    error.value = ''
  }
  const controller = new AbortController()
  detailRequest = controller
  detailLoading.value = true
  try {
    const next = await posApi.returnDetail(props.supplierId, id, controller.signal)
    if (controller.signal.aborted) return false
    detail.value = next
    if (preserveSelection && selected.value) {
      selected.value = next.returns.find(row => row.invoice_id === selected.value?.invoice_id) ?? selected.value
    } else {
      register.value = props.cashRegisterId ?? (props.registers.length === 1 ? props.registers[0]?.id : undefined)
      returnChannel.value = channels.value.find(channel => channel !== 'bank_transfer') ?? ''
      await nextTick()
      heading.value?.focus()
    }
    return true
  } catch (issue) {
    if (!controller.signal.aborted) error.value = apiErrorMessage(issue, t('pos.returns.detail_error'))
    return false
  } finally {
    if (detailRequest === controller) detailLoading.value = false
  }
}

async function openRefund(row: PosReturnHistoryItem) {
  if (await loadDetail(row.receipt_id)) {
    const current = detail.value?.returns.find(item => item.invoice_id === row.invoice_id)
    if (current) chooseReturn(current)
    else error.value = t('pos.returns.detail_error')
  }
}

function leaveDetail() {
  if (view.value !== 'receipts') void loadHistory()
  detailRequest?.abort()
  detailId.value = undefined
  detailLoading.value = false
  detail.value = undefined
  error.value = ''
}

function chooseReturn(row: PosReceiptReturn) {
  selected.value = row
  confirmed.value = false
  manualTerminal.value = false
  outcomeUnknown.value = false
  completionAttempted.value = false
  error.value = ''
  try {
    completionAttempted.value = openReturn(row) && localStorage.getItem(completionKey(row.invoice_id)) !== null
    outcomeUnknown.value = completionAttempted.value
  } catch {
    error.value = t('pos.returns.storage_error')
  }
}

function completionKey(invoiceId: number) {
  return `${pendingKey}.complete.${invoiceId}`
}

function fillAvailable() {
  quantities.value = Object.fromEntries(available.value.map(item => [item.id, volume(item.available_quantity)]))
}

function isRejected(issue: unknown) {
  const status = isAxiosError(issue) ? issue.response?.status : undefined
  // Souběžné dokončení stejné vratky ještě běží, výsledek tedy není známý.
  if (isAxiosError(issue) && issue.response?.data?.error?.code === 'pos_return_busy') return false
  return status !== undefined && status >= 400 && status < 500 && ![408, 425, 429].includes(status)
}

async function prepare(draft?: PendingDraft) {
  if (!canMutate.value || (!draft && !canPrepare.value)) return
  if (!navigator.locks || !globalThis.crypto?.randomUUID) {
    error.value = t('pos.lock_unavailable')
    return
  }
  const supposedReceipt = detailId.value
  if (!draft && !supposedReceipt) return

  busy.value = true
  emit('busy', true)
  error.value = ''
  try {
    await navigator.locks.request(pendingKey, { ifAvailable: true }, async lock => {
      if (!lock) {
        error.value = t('pos.returns.other_tab')
        return
      }
      const saved = localStorage.getItem(pendingKey)
      const current = saved ? JSON.parse(saved) as PendingDraft : null
      if (current && !draft) {
        pending.value = current
        return
      }
      if (draft && current?.key !== draft.key) {
        pending.value = current
        error.value = t('pos.returns.other_tab')
        if (detailId.value) await loadDetail(detailId.value, true)
        return
      }
      const channel = current?.body.channel ?? returnChannel.value
      if (!channel || !props.online || !props.canReturn || props.blocked) return
      const attempt: PendingDraft = current ?? {
        receiptId: supposedReceipt as number,
        key: crypto.randomUUID(),
        body: {
          items: lines.value,
          channel,
          ...(channel === 'cash' ? { cash_register_id: register.value } : {}),
          ...(props.deviceId ? { device_id: props.deviceId } : {}),
        },
      }
      writePending(attempt)
      let result: PosReceiptReturn
      try {
        result = await posApi.prepareReturn(props.supplierId, attempt.receiptId, attempt.body, attempt.key)
      } catch (issue) {
        if (isRejected(issue)) {
          writePending(null)
          error.value = apiErrorMessage(issue, t('pos.returns.prepare_error'))
        } else {
          error.value = t('pos.returns.prepare_unknown')
        }
        return
      }
      writePending(null)
      if (await loadDetail(attempt.receiptId)) chooseReturn(result)
    })
  } catch {
    error.value = t('pos.returns.storage_error')
  } finally {
    busy.value = false
    emit('busy', false)
  }
}

async function complete() {
  const id = detailId.value
  const row = selected.value
  if (!id || !row || !openReturn(row) || !canMutate.value || !confirmed.value || useTerminalReversal.value
    || !payoutAmountValid.value || !canCompleteChannel.value) return
  const marker = completionKey(row.invoice_id)
  try { localStorage.setItem(marker, '1') }
  catch { error.value = t('pos.returns.storage_error'); return }
  completionAttempted.value = true
  busy.value = true
  emit('busy', true)
  error.value = ''
  outcomeUnknown.value = false
  try {
    selected.value = await posApi.completeReturn(props.supplierId, id, row.invoice_id, props.deviceId)
    if (!openReturn(selected.value)) localStorage.removeItem(marker)
    await Promise.all([loadDetail(id, true), loadHistory()])
  } catch (issue) {
    outcomeUnknown.value = !isRejected(issue)
    error.value = outcomeUnknown.value
      ? t('pos.returns.complete_unknown') : apiErrorMessage(issue, t('pos.returns.complete_error'))
    confirmed.value = false
    await loadDetail(id, true)
    if (selected.value && !openReturn(selected.value)) {
      error.value = ''
      outcomeUnknown.value = false
    }
  } finally {
    busy.value = false
    emit('busy', false)
  }
}

async function completeTerminal(mode: 'start' | 'verify') {
  const id = detailId.value
  const row = selected.value
  if (!id || !row || !canMutate.value || detailLoading.value || !useTerminalReversal.value
      || (mode === 'start' && !mayStartReversal.value)) return
  busy.value = true
  emit('busy', true)
  error.value = ''
  try {
    selected.value = await posApi.completeReturn(props.supplierId, id, row.invoice_id, undefined, mode)
    await Promise.all([loadDetail(id, true), loadHistory()])
  } catch (issue) {
    await loadDetail(id, true)
    if (selected.value && openReturn(selected.value)) {
      if (isRejected(issue)) {
        error.value = apiErrorMessage(issue, t('pos.terminal_reversal.refresh_error'))
      } else if (!terminalState.value || !['pending', 'confirmed', 'review'].includes(terminalState.value)) {
        error.value = t('pos.terminal_reversal.refresh_error')
      }
    }
  } finally {
    busy.value = false
    emit('busy', false)
  }
}

async function checkStatus() {
  if (!detailId.value) return
  error.value = ''
  if (await loadDetail(detailId.value, true)) outcomeUnknown.value = false
}
</script>

<template>
  <section class="min-w-0 space-y-4 rounded-xl border border-neutral-200 bg-surface p-3 sm:p-4" :aria-label="t(refundMode ? 'pos.returns.title' : 'pos.history')">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="font-semibold">{{ t(refundMode ? 'pos.returns.title' : 'pos.history') }}</h2>
      <button type="button" :class="[btnOutline(), 'min-h-11']" :disabled="busy" @click="emit('close')">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        {{ t('pos.returns.back_to_sale') }}
      </button>
    </div>

    <p v-if="refundMode && !online" role="status" class="text-sm text-warning-800">{{ t('pos.returns.online_required') }}</p>
    <p v-else-if="refundMode && view === 'receipts' && !detailId && !pending && !blocked" class="text-sm text-neutral-700">{{ t('pos.returns.select_receipt') }}</p>
    <div v-if="pending" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-warning-200 bg-warning-50 p-3 text-warning-800">
      <p class="min-w-0 text-sm">{{ t('pos.returns.pending_draft') }}</p>
      <button type="button" :class="[btnOutline(), 'min-h-11']" :disabled="!canMutate" @click="prepare(pending)">
        {{ t('pos.returns.check_preparation') }}
      </button>
    </div>
    <p v-if="error" role="alert" class="break-words rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <p v-if="blocked && canReturn" class="text-sm text-warning-800">{{ t('pos.returns.finish_sale') }}</p>

    <template v-if="detailId !== undefined">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <button type="button" :class="[btnOutline(), 'min-h-11']" :disabled="busy" @click="leaveDetail">
          {{ t('pos.returns.back_to_history') }}
        </button>
        <PosReceiptPrintLinks v-if="detail?.invoice_id && online" :supplier-id="supplierId" :invoice-id="detail.invoice_id"
          :paper="receiptPaper" :thermal="detail.thermal_printable" />
      </div>
      <p v-if="detailLoading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <template v-if="detail">
        <div>
          <h3 ref="heading" tabindex="-1" class="break-words text-lg font-semibold">{{ t('pos.receipt_saved', { number: detail.number ?? detail.receipt_id }) }}</h3>
          <p class="text-sm text-neutral-600">{{ channelLabel(detail.channel) }} · {{ money(detail.amount) }}</p>
          <p v-if="detail.staff_cash_tip" class="text-sm text-neutral-600">
            {{ t('pos.staff_cash_tip.recorded', { amount: money(detail.staff_cash_tip) }) }}
          </p>
        </div>

        <p v-if="(selected ? openReturn(selected) : detail.allow_return && canReturn) && (selected?.channel ?? returnChannel) === 'bank_transfer'"
          class="text-sm text-warning-800" role="status">{{ t('pos.returns.remote_transfer') }}</p>
        <p v-else-if="detail.requires_eet_device && (selected ? openReturn(selected) : detail.allow_return && canReturn && returnChannel)"
          class="text-sm text-neutral-700" role="status">{{ t('pos.returns.eet_correction') }}</p>

        <div v-if="selected" class="rounded-lg border border-neutral-200 bg-neutral-50 p-3 sm:p-4" data-test="pos-return-review">
          <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
            <h4 class="font-semibold">{{ t(openReturn(selected) ? 'pos.returns.to_refund' : 'pos.returns.refunded') }}</h4>
            <strong class="text-xl tabular-nums">{{ money(selected.amount) }}</strong>
          </div>
          <p class="text-sm text-neutral-600">
            {{ channelLabel(selected.channel) }}
            <template v-if="selected.cash_register_id">
              · {{ selectedRegister?.name ?? t('pos.register_id', { id: selected.cash_register_id }) }}
            </template>
          </p>
          <PosRefundEet :refund="selected" />
          <template v-if="openReturn(selected)">
            <div v-if="useTerminalReversal" class="mt-2 space-y-2">
              <p role="status" class="text-sm" :class="terminalState === 'available' ? 'text-neutral-700' : 'text-warning-800'">
                {{ t(`pos.terminal_reversal.${terminalState}`) }}
              </p>
              <p v-if="terminalState === 'available' && detail.requires_eet_device && !detail.may_correct_eet" class="text-sm text-warning-800">
                {{ t('pos.terminal_reversal.eet_permission') }}
              </p>
              <div class="flex flex-wrap gap-2">
                <button v-if="terminalState === 'available'" type="button" :class="[btnFilled('primary'), 'min-h-11']"
                  :disabled="!mayStartReversal" @click="completeTerminal('start')">
                  <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.uturn" /></svg>
                  {{ t('pos.terminal_reversal.start') }}
                </button>
                <button v-else-if="terminalState === 'pending' || terminalState === 'confirmed'" type="button"
                  :class="[btnOutline('primary'), 'min-h-11']" :disabled="!canMutate || detailLoading" @click="completeTerminal('verify')">
                  <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
                  {{ t(terminalState === 'confirmed' ? 'pos.terminal_reversal.finish' : 'pos.terminal_reversal.verify') }}
                </button>
                <button v-if="terminalState === 'available'" type="button" :class="[btnOutline('neutral'), 'min-h-11']"
                  :disabled="!canMutate" @click="manualTerminal = true">
                  <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.edit" /></svg>
                  {{ t('pos.terminal_reversal.manual') }}
                </button>
                <button type="button" :class="[btnOutline(), 'min-h-11']" :disabled="busy" @click="selected = undefined">
                  {{ t('pos.returns.back_to_returns') }}
                </button>
              </div>
            </div>
            <template v-else>
              <p v-if="terminalState === 'rejected'" role="status" class="mt-2 text-sm text-warning-800">{{ t('pos.terminal_reversal.rejected') }}</p>
              <p v-if="completionAttempted" class="mt-2 text-sm text-warning-800">{{ t('pos.returns.do_not_repeat_payout') }}</p>
              <p v-if="!payoutAmountValid" role="status" class="mt-2 text-sm text-warning-800">{{ t('pos.returns.invalid_payout') }}</p>
              <p v-else-if="!canCompleteChannel" role="status" class="mt-2 text-sm text-warning-800">
                {{ !canContactRefund ? t('pos.returns.eet_device_required')
                  : registerMatches ? cashUnavailable : t('pos.returns.cash_register_changed') }}
              </p>
              <label v-else-if="!outcomeUnknown" class="mt-2 flex min-h-11 cursor-pointer items-center gap-3 text-sm">
                <input v-model="confirmed" type="checkbox" class="size-5 shrink-0" :disabled="!canMutate || detailLoading" />
                {{ t(`pos.returns.confirmation.${selected.channel}`) }}
              </label>
              <div class="mt-2 flex flex-wrap gap-2">
                <button v-if="outcomeUnknown" type="button" :class="[btnOutline('primary'), 'min-h-11']" :disabled="detailLoading || !online" @click="checkStatus">
                  {{ t('pos.returns.check_status') }}
                </button>
                <button v-else type="button" :class="[btnFilled('primary'), 'min-h-11']" data-test="pos-return-complete"
                  :disabled="!confirmed || !canMutate || detailLoading || !payoutAmountValid || !canCompleteChannel"
                  @click="complete">{{ t('pos.returns.complete') }}</button>
                <button type="button" :class="[btnOutline(), 'min-h-11']" :disabled="busy" @click="selected = undefined">
                  {{ t('pos.returns.back_to_returns') }}
                </button>
              </div>
            </template>
          </template>
          <div v-else class="mt-2 flex flex-wrap gap-2">
            <PosReceiptPrintLinks v-if="online" refund :supplier-id="supplierId" :invoice-id="selected.invoice_id"
              :paper="receiptPaper" :thermal="selected.status === 'paid'" />
            <button type="button" :class="[btnOutline(), 'min-h-11']" @click="selected = undefined">{{ t('pos.returns.back_to_returns') }}</button>
          </div>
        </div>

        <form v-else-if="detail.allow_return && available.length && canReturn" class="space-y-3" @submit.prevent="prepare()">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h4 class="font-semibold">{{ t('pos.returns.items') }}</h4>
            <button type="button" :class="[btnOutline(), 'min-h-11']" :disabled="busy || !!pending || !online || blocked" @click="fillAvailable">
              {{ t('pos.returns.all_items') }}
            </button>
          </div>
          <fieldset class="min-w-0 space-y-3" :disabled="busy || !!pending || !online || blocked">
            <ul class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
              <li v-for="item in available" :key="item.id" class="grid min-w-0 items-center gap-2 p-3 min-[480px]:grid-cols-[minmax(0,1fr)_8rem]">
                <div class="min-w-0">
                  <p class="break-words text-sm font-medium">{{ item.description }}</p>
                  <p class="mt-0.5 text-xs text-neutral-600">
                    {{ t('pos.returns.available_quantity', { quantity: volume(item.available_quantity), unit: item.unit ?? '' }) }}
                  </p>
                </div>
                <label class="grid gap-1 text-xs text-neutral-700">
                  <span>{{ t('pos.returns.quantity') }}</span>
                  <input v-model="quantities[item.id]" :class="control" inputmode="decimal" placeholder="0"
                    :aria-label="t('pos.returns.line_quantity', { name: item.description })"
                    :aria-invalid="quantity(quantities[item.id] ?? '') === null || Number(quantity(quantities[item.id] ?? '')) > Number(item.available_quantity)" />
                </label>
              </li>
            </ul>
            <p v-if="badQuantity" role="status" class="text-sm text-warning-800">{{ t('pos.returns.invalid_quantity') }}</p>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="grid gap-1 text-sm text-neutral-700">
                <span>{{ t('pos.returns.channel') }}</span>
                <select v-model="returnChannel" :class="control">
                  <option value="" disabled>{{ t('pos.returns.choose_channel') }}</option>
                  <option v-for="option in channels" :key="option" :value="option">{{ channelLabel(option) }}</option>
                </select>
              </label>
              <label v-if="returnChannel === 'cash'" class="grid gap-1 text-sm text-neutral-700">
                <span>{{ t('pos.cash_register') }}</span>
                <select v-if="!fixedRegister" v-model="register" :class="control">
                  <option :value="undefined" disabled>{{ t('pos.register_choose') }}</option>
                  <option v-for="account in registers" :key="account.id" :value="account.id">{{ account.name }}</option>
                </select>
                <span v-else class="py-2">{{ registers.find(account => account.id === cashRegisterId)?.name
                  ?? t('pos.register_id', { id: cashRegisterId }) }}</span>
              </label>
            </div>
          </fieldset>
          <p v-if="detail.channel === 'cash' && !canCash" class="text-sm text-warning-800">
            {{ cashUnavailable }}
          </p>
          <p v-if="!canContactRefund && (detail.channel === 'cash' || detail.channel === 'card_terminal')"
            class="text-sm text-warning-800">{{ t('pos.returns.eet_device_required') }}</p>
          <button type="submit" :class="[btnFilled('primary'), 'min-h-11']" :disabled="!canPrepare" data-test="pos-return-prepare">
            {{ t('pos.returns.prepare') }}
          </button>
        </form>
        <p v-else-if="!selected && detail.returns.length === 0" class="text-sm text-neutral-600">
          {{ t(detail.split_payment ? 'pos.split.return_accounting' : canReturn ? 'pos.returns.unavailable' : 'pos.returns.permission') }}
        </p>

        <div v-if="previousReturns.length" class="space-y-2 border-t border-neutral-200 pt-3">
          <h4 class="text-sm font-semibold">{{ t('pos.returns.previous') }}</h4>
          <ul class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
            <li v-for="row in previousReturns" :key="row.invoice_id" class="flex flex-wrap items-center justify-between gap-2 p-3 text-sm">
              <div class="min-w-0">
                <strong class="break-words">{{ row.number ?? '#' + row.invoice_id }}</strong>
                <span class="ml-2 tabular-nums">{{ money(row.amount) }}</span>
                <p class="text-xs text-neutral-600">{{ channelLabel(row.channel) }} · {{ statusLabel(row.status) }}</p>
                <PosRefundEet :refund="row" />
              </div>
              <button v-if="openReturn(row) && canReturn" type="button" :class="[btnOutline('primary'), 'min-h-11']"
                :disabled="busy || detailLoading" @click="chooseReturn(row)">{{ t('pos.returns.resume') }}</button>
              <PosReceiptPrintLinks v-else-if="!openReturn(row) && online" refund :supplier-id="supplierId" :invoice-id="row.invoice_id"
                :paper="receiptPaper" :thermal="row.status === 'paid'" />
            </li>
          </ul>
        </div>
      </template>
      <button v-else-if="!detailLoading && online" type="button" :class="[btnOutline(), 'min-h-11']" @click="loadDetail(detailId)">
        {{ t('pos.retry') }}
      </button>
    </template>

    <template v-else>
      <form class="flex flex-wrap items-center gap-2" role="search" @submit.prevent="loadHistory()">
        <input v-model="query" type="search" :aria-label="t('pos.returns.search')" :placeholder="t('pos.returns.search')" autocomplete="off"
          :class="[control, 'min-w-0 flex-1']" :disabled="!online" />
        <button type="submit" :class="[btnOutline(), 'min-h-11 min-w-11 justify-center px-2']" :aria-label="t('pos.find')" :disabled="!online">
          <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
        </button>
        <label v-if="deviceId" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
          <input v-model="deviceOnly" type="checkbox" class="size-5" :disabled="!online" />
          {{ t('pos.returns.device_only') }}
        </label>
      </form>
      <component :is="showTabs ? LocalTabs : PlainHistory" v-model="view" :items="tabs" :label="t('pos.returns.title')">
      <p v-if="!online" role="status" class="text-sm text-neutral-600">{{ t('pos.returns.history_offline') }}</p>
      <p v-else-if="historyError" role="alert" class="text-sm text-danger-700">{{ historyError }}</p>
      <p v-else-if="historyLoading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <div v-else-if="view !== 'receipts'" class="mt-3 space-y-3">
        <p v-if="view === 'open'" class="text-sm text-neutral-700">{{ t('pos.returns.recovery_help') }}</p>
        <p v-if="!returns.length" class="text-sm text-neutral-600">{{ t('pos.returns.empty_returns') }}</p>
        <ul v-else class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
          <li v-for="row in returns" :key="row.invoice_id" class="px-3 py-2">
            <button type="button" class="flex min-h-12 w-full flex-wrap items-center justify-between gap-2 text-left" @click="openRefund(row)">
              <span>
                <strong>{{ t('pos.returns.original_receipt', { number: row.receipt_number ?? row.receipt_id }) }}</strong>
                <span class="block text-xs text-neutral-600">{{ formatDateTime(row.receipt_date) }} · {{ row.number || '#' + row.invoice_id }}</span>
              </span>
              <span class="tabular-nums">{{ channelLabel(row.channel) }} · {{ statusLabel(row.status) }} · {{ money(row.amount) }}</span>
            </button>
            <PosRefundEet :refund="row" />
          </li>
        </ul>
        <button v-if="moreReturns" type="button" :class="[btnOutline(), 'min-h-11']" @click="loadHistory(true)">{{ t('pos.returns.more') }}</button>
      </div>
      <p v-else-if="!history.length" class="text-sm text-neutral-600">{{ t('pos.no_history') }}</p>
      <ul v-else class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
        <li v-for="receipt in history" :key="receipt.receipt_id">
          <button type="button" class="flex min-h-14 w-full min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1 px-3 py-2 text-left hover:bg-neutral-50"
            @click="loadDetail(receipt.receipt_id)">
            <div class="min-w-0">
              <strong class="break-words">{{ receipt.number ?? '#' + receipt.receipt_id }}</strong>
              <p class="text-xs text-neutral-600">{{ formatDateTime(receipt.created_at) }} · {{ channelLabel(receipt.channel) }} · {{ statusLabel(receipt.status) }}</p>
            </div>
            <div class="flex min-w-0 items-center gap-2 text-right">
              <div>
                <strong class="tabular-nums">{{ money(receipt.amount) }}</strong>
                <p v-if="Number(receipt.returned_amount) !== 0" class="text-xs text-neutral-600">{{ t('pos.returns.returned_amount', { amount: money(receipt.returned_amount) }) }}</p>
                <p v-if="receipt.staff_cash_tip" class="text-xs text-neutral-600">
                  {{ t('pos.staff_cash_tip.recorded', { amount: money(receipt.staff_cash_tip) }) }}
                </p>
              </div>
              <svg class="size-4 shrink-0 text-neutral-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
            </div>
          </button>
        </li>
      </ul>
      </component>
      <ul v-if="view === 'receipts' && (!online || historyError) && recent.length" class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
        <li v-for="receipt in recent" :key="receipt.receipt_id">
          <button type="button" class="flex min-h-12 w-full flex-wrap items-center justify-between gap-2 px-3 text-left hover:bg-neutral-50"
            @click="emit('open-local', receipt)">
            <span class="min-w-0 break-words">{{ receipt.invoice?.number ?? '#' + receipt.receipt_id }}</span>
            <strong class="tabular-nums">{{ money(receipt.payment.amount) }}</strong>
          </button>
        </li>
      </ul>
      <RouterLink v-if="online" to="/invoices" :class="[btnOutline(), 'min-h-11']">{{ t('pos.invoices') }}</RouterLink>
    </template>
  </section>
</template>
