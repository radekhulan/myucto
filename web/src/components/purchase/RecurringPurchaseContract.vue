<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import {
  purchaseRecurringContractsApi,
  type RecurringPurchaseContract,
  type RecurringPurchasePolicy,
  type RecurringPurchasePolicyDraft,
} from '@/api/purchaseRecurringContracts'
import { ICONS, btnFilled, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import { formatDate, formatDateTime, formatMoney, formatUtcDateTime } from '@/composables/useFormat'
import { addDaysIso } from '@/utils/date'
import { useDemoMode } from '@/composables/useDemoMode'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ invoiceId: number }>()
const { t } = useI18n()
const supplier = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const open = ref(false)
const result = ref<RecurringPurchaseContract | null>(null)
const busy = ref(false)
const error = ref('')
const draft = ref<RecurringPurchasePolicyDraft | null>(null)
const policyChoice = ref<number | null>(null)
const periodDate = ref('')
const decision = ref<'pause' | 'resume' | 'remove' | 'exception' | null>(null)
const reason = ref('')
let generation = 0

const policy = computed(() => result.value?.policies.find(item => item.id === policyChoice.value) ?? null)
const amountFields = ['amount_min', 'amount_max', 'period_limit'] as const
const periods = ['month', 'quarter', 'year'] as const

watch([() => props.invoiceId, () => supplier.currentSupplierId], () => {
  generation++
  open.value = false
  result.value = null
  clearForms()
  busy.value = false
  error.value = ''
})

function clearForms() {
  draft.value = null
  decision.value = null
  reason.value = ''
}

async function run(action: () => Promise<RecurringPurchaseContract>, mutation = true) {
  if (busy.value || (mutation && blockDemoMutation())) return
  const version = ++generation
  error.value = ''
  busy.value = true
  open.value = true
  try {
    const data = await action()
    if (version !== generation) return
    result.value = data
    policyChoice.value = data.saved_policy_id ?? data.assignment?.policy_id ?? data.selected_policy?.id ?? data.policies[0]?.id ?? null
    periodDate.value = data.assignment?.period_start ?? data.issue_date
    clearForms()
  } catch (e) {
    if (version === generation) error.value = apiErrorMessage(e)
  } finally {
    if (version === generation) busy.value = false
  }
}

function refreshContract() {
  return run(() => purchaseRecurringContractsApi.get(props.invoiceId), false)
}

function edit(policy?: RecurringPurchasePolicy) {
  const saved = result.value
  if (!saved) return
  decision.value = null
  draft.value = policy ? { ...policy, account_mode: 'keep', reason: '' } : {
    name: '', contract_reference: '', period_unit: 'month', valid_from: saved.issue_date, valid_to: null,
    amount_min: null, amount_max: null, period_limit: null, prevent_duplicates: true, account_mode: 'keep',
  }
}

function setAmount(field: typeof amountFields[number], event: Event) {
  if (!draft.value) return
  const input = event.target as HTMLInputElement
  draft.value[field] = input.value || null
}

function save() {
  if (!draft.value) return
  const {
    id, revision, name, contract_reference, period_unit, valid_from, valid_to, amount_min, amount_max,
    period_limit, prevent_duplicates, account_mode, reason,
  } = draft.value
  void run(() => purchaseRecurringContractsApi.save(props.invoiceId, {
    id, revision, name, contract_reference, period_unit, valid_from, valid_to, amount_min, amount_max,
    period_limit, prevent_duplicates, account_mode, reason,
  }))
}

function assign() {
  if (!policy.value?.active) return
  void run(() => purchaseRecurringContractsApi.assign(props.invoiceId, policy.value!.id, periodDate.value || null, reason.value.trim()))
}

function completeDecision() {
  if (!reason.value.trim()) return
  const selected = policy.value
  if (decision.value === 'exception' && result.value?.check?.fingerprint) {
    const fingerprint = result.value.check.fingerprint
    void run(() => purchaseRecurringContractsApi.exception(props.invoiceId, fingerprint, reason.value.trim()))
  } else if (decision.value === 'remove') {
    void run(() => purchaseRecurringContractsApi.assign(props.invoiceId, null, null, reason.value.trim()))
  } else if (selected && (decision.value === 'pause' || decision.value === 'resume')) {
    const active = decision.value === 'resume'
    void run(() => purchaseRecurringContractsApi.state(props.invoiceId, selected, active, reason.value.trim()))
  }
}
</script>

<template>
  <section class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-3" data-test="recurring-purchase-contract">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 class="font-semibold">{{ t('flow_contract.title') }}</h3>
      <button type="button" :class="btnOutlineSm('neutral')" :disabled="busy" @click="refreshContract">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="open ? ICONS.cycle : ICONS.search" /></svg>
        {{ open ? t('common.refresh') : t('flow_contract.check') }}
      </button>
    </div>

    <p v-if="busy" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>

    <template v-if="result">
      <p v-if="!result.selected_policy" class="text-sm text-neutral-600">{{ t('flow_contract.no_policy') }}</p>
      <div v-else-if="result.check" class="space-y-2 text-sm">
        <p class="font-semibold">{{ result.selected_policy.name }}<span v-if="result.selected_policy.contract_reference"> · {{ result.selected_policy.contract_reference }}</span></p>
        <p v-if="result.check.document_cancelled" class="text-neutral-600">{{ t('flow_contract.document_cancelled') }}</p>
        <p v-else-if="result.check.status === 'paused'" class="text-warning-800">{{ t('flow_contract.paused') }}</p>
        <template v-else>
          <p>
            {{ t('flow_contract.period_total', {
              from: formatDate(result.check.period_start),
              to: formatDate(addDaysIso(result.check.period_end_exclusive, -1)),
              n: result.check.document_count,
              amount: formatMoney(result.check.period_total ?? 0, result.currency),
            }) }}
          </p>
          <p v-if="result.selected_policy.period_limit !== null">{{ t('flow_contract.current_limit', { amount: formatMoney(Number(result.selected_policy.period_limit), result.currency) }) }}</p>
          <p v-if="result.selected_policy.expected_account">{{ t('flow_contract.account_snapshot', { account: result.selected_policy.expected_account }) }}</p>
          <ul v-if="result.check.issues.length" class="space-y-1 rounded-md bg-warning-50 p-2 text-warning-800">
            <li v-for="issue in result.check.issues" :key="issue">{{ t(`flow_contract.issue_${issue}`) }}</li>
          </ul>
          <p v-else class="text-success-700">{{ t('flow_contract.clear') }}</p>
          <ul v-if="result.check.possible_duplicates.length" class="space-y-1">
            <li v-for="item in result.check.possible_duplicates" :key="item.id">
              <RouterLink :to="`/purchase-invoices/${item.id}`" class="text-primary-700 hover:underline">{{ item.document_number || `#${item.id}` }}</RouterLink>
              · {{ formatDate(item.issue_date) }} · {{ formatMoney(item.total_with_vat, result.currency) }}
            </li>
          </ul>
          <p v-if="result.assignment?.exception_reason" class="rounded-md border border-neutral-200 p-2">
            {{ t(result.check.exception_active ? 'flow_contract.exception_active' : 'flow_contract.exception_stale', {
              reason: result.assignment.exception_reason, date: formatUtcDateTime(result.assignment.exception_at),
            }) }}
          </p>
        </template>
      </div>

      <fieldset v-if="result.can_manage" :disabled="busy" class="space-y-3 border-t border-neutral-200 pt-3">
        <div class="flex flex-wrap gap-2">
          <button type="button" :class="btnOutlineSm('primary')" @click="edit()">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('flow_contract.add') }}
          </button>
          <button v-if="policy" type="button" :class="btnOutlineSm('neutral')" @click="edit(policy)">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.edit" /></svg>
            {{ t('flow_contract.edit') }}
          </button>
          <button v-if="policy" type="button" :class="btnOutlineSm('warning')" @click="draft = null; decision = policy.active ? 'pause' : 'resume'">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="policy.active ? ICONS.x : ICONS.play" /></svg>
            {{ t(policy.active ? 'flow_contract.pause' : 'flow_contract.resume') }}
          </button>
          <button v-if="result.assignment" type="button" :class="btnOutlineSm('neutral')" @click="draft = null; decision = 'remove'">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('flow_contract.remove') }}
          </button>
          <button v-if="result.assignment && result.check?.status === 'review' && !result.check.exception_active" type="button" :class="btnOutlineSm('warning')"
            @click="draft = null; decision = 'exception'">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
            {{ t('flow_contract.exception') }}
          </button>
        </div>

        <form v-if="draft" class="space-y-3 rounded-md border border-neutral-200 p-3" @submit.prevent="save">
          <p class="text-sm text-neutral-600">{{ t('flow_contract.policy_scope') }}</p>
          <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label :class="formLabel">{{ t('flow_contract.name') }}<input v-model.trim="draft.name" required maxlength="120" :class="formInput" /></label>
            <label :class="formLabel">{{ t('flow_contract.reference') }}<input v-model.trim="draft.contract_reference" maxlength="120" :class="formInput" /></label>
            <label :class="formLabel">{{ t('flow_contract.period') }}
              <select v-model="draft.period_unit" :class="formInput">
                <option v-for="unit in periods" :key="unit" :value="unit">{{ t(`flow_contract.period_${unit}`) }}</option>
              </select>
            </label>
            <label :class="formLabel">{{ t('flow_contract.valid_from') }}<input v-model="draft.valid_from" required type="date" :class="formInput" /></label>
            <label :class="formLabel">{{ t('flow_contract.valid_to') }}<input :value="draft.valid_to ?? ''" :min="draft.valid_from" type="date" :class="formInput"
              @input="draft.valid_to = ($event.target as HTMLInputElement).value || null" /></label>
            <label v-for="field in amountFields" :key="field" :class="formLabel">
              {{ t(`flow_contract.field_${field}`, { currency: result.currency }) }}
              <input :value="draft[field] ?? ''" type="number" step="0.01" min="0" max="999999999999.99" :class="formInput" @input="setAmount(field, $event)" />
            </label>
            <label :class="formLabel">{{ t('flow_contract.expected_account') }}
              <select v-model="draft.account_mode" :class="formInput">
                <option value="keep">{{ t(draft.id ? 'flow_contract.account_keep' : 'flow_contract.account_clear') }}</option>
                <option v-if="result.current_account" value="capture">{{ t('flow_contract.account_capture', { account: result.current_account }) }}</option>
                <option v-if="draft.id" value="clear">{{ t('flow_contract.account_clear') }}</option>
              </select>
            </label>
          </div>
          <label class="flex items-center gap-2 text-sm">
            <input v-model="draft.prevent_duplicates" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
            {{ t('flow_contract.duplicate_check') }}
          </label>
          <label v-if="draft.id" :class="formLabel">{{ t('flow_contract.reason') }}
            <textarea v-model.trim="draft.reason" required maxlength="1000" :class="formInput" rows="2" />
          </label>
          <div class="flex flex-wrap gap-2">
            <button type="submit" :class="btnFilled('primary')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('flow_contract.save') }}
            </button>
            <button type="button" :class="btnOutlineSm('neutral')" @click="clearForms">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
          </div>
        </form>

        <form v-else-if="decision" class="space-y-2 rounded-md border border-neutral-200 p-3" @submit.prevent="completeDecision">
          <h4 class="text-sm font-semibold">{{ t(`flow_contract.${decision}`) }}</h4>
          <label :class="formLabel">{{ t('flow_contract.reason') }}
            <textarea v-model.trim="reason" required maxlength="1000" :class="formInput" rows="2" />
          </label>
          <div class="flex flex-wrap gap-2">
            <button type="submit" :class="btnFilled('warning')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('flow_contract.confirm') }}
            </button>
            <button type="button" :class="btnOutlineSm('neutral')" @click="clearForms">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
              {{ t('common.cancel') }}
            </button>
          </div>
        </form>

        <form v-else-if="result.policies.length && result.invoice_status !== 'cancelled'" class="space-y-2 rounded-md border border-neutral-200 p-3" @submit.prevent="assign">
          <div class="grid gap-3 sm:grid-cols-2">
            <label :class="formLabel">{{ t('flow_contract.invoice_policy') }}
              <select v-model="policyChoice" :class="formInput">
                <option v-for="item in result.policies" :key="item.id" :value="item.id">
                  {{ item.name }}{{ item.contract_reference ? ` · ${item.contract_reference}` : '' }}{{ item.active ? '' : ` · ${t('flow_contract.paused')}` }}
                </option>
              </select>
            </label>
            <label :class="formLabel">{{ t('flow_contract.period_date') }}<input v-model="periodDate" type="date" required :class="formInput" /></label>
          </div>
          <label :class="formLabel">{{ t('flow_contract.reason') }}
            <textarea v-model.trim="reason" required maxlength="1000" :class="formInput" rows="2" />
          </label>
          <button type="submit" :class="btnOutlineSm('primary')" :disabled="!policy?.active || !reason.trim()">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
            {{ t('flow_contract.assign') }}
          </button>
        </form>
      </fieldset>

      <details v-if="result.history.length" class="space-y-2 border-t border-neutral-200 pt-3 text-sm">
        <summary class="cursor-pointer font-medium">{{ t('flow_contract.history') }}</summary>
        <ul class="mt-2 space-y-2">
          <li v-for="event in result.history" :key="event.id">
            {{ t(`flow_contract.event_${event.event}`) }} · {{ formatDateTime(event.created_at) }}
            <span v-if="event.user_name"> · {{ event.user_name }}</span>
            <p v-if="event.reason" class="text-neutral-600">{{ event.reason }}</p>
          </li>
        </ul>
      </details>
    </template>
  </section>
</template>
