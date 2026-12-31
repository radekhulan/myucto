<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { cashApi, type CashRegister } from '@/api/cash'
import { payrollPaymentsApi, type PayrollCashPayoutResult, type PayrollPaymentBatch } from '@/api/payrollPayments'
import { apiErrorMessage } from '@/api/errors'
import { formatMoneyMinor } from '@/composables/useFormat'
import { cashWarningMessage } from '@/api/cashErrors'
import { batchDescription, todayIso } from './payrollPaymentDate'

const props = defineProps<{ batch: PayrollPaymentBatch; today?: string }>()
const emit = defineEmits<{ close: []; paid: [] }>()

const { t } = useI18n()
const today = computed(() => props.today ?? todayIso())
const registers = ref<CashRegister[]>([])
const registerId = ref<number | null>(null)
const paidOn = ref(today.value)
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const result = ref<PayrollCashPayoutResult | null>(null)

const remaining = computed(() => props.batch.declared_total_minor - props.batch.settled_minor)
const register = computed(() => registers.value.find(item => item.id === registerId.value) ?? null)
const missingMinor = computed(() => register.value === null
  ? 0
  : Math.max(0, remaining.value - Math.round(register.value.balance * 100)))
const dateError = computed(() => paidOn.value === '' || paidOn.value > today.value)

onMounted(async () => {
  try {
    registers.value = (await cashApi.listRegisters())
      .filter(item => item.is_active && item.currency_code === 'CZK')
    registerId.value = (registers.value.find(item => item.is_default) ?? registers.value[0])?.id ?? null
  } catch (caught) {
    error.value = apiErrorMessage(caught, t('payroll.payments.cash_payout.load_failed'))
  } finally {
    loading.value = false
  }
})

async function submit(): Promise<void> {
  if (busy.value || registerId.value === null || dateError.value) return
  busy.value = true
  error.value = ''
  try {
    result.value = await payrollPaymentsApi.cashPayout(props.batch.id, {
      register_id: registerId.value,
      paid_on: paidOn.value,
    })
    emit('paid')
  } catch (caught) {
    error.value = apiErrorMessage(caught, t('payroll.payments.cash_payout.failed'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal :title="t('payroll.payments.cash_payout.title')" width-class="max-w-2xl" @close="!busy && emit('close')">
    <div class="space-y-4 text-sm" data-test="cash-payout-dialog">
      <p class="font-medium text-neutral-900">{{ batchDescription(batch, t) }}</p>

      <template v-if="result">
        <p v-if="result.documents.length" class="text-success-700" role="status">
          {{ t('payroll.payments.cash_payout.done', { count: result.documents.length }, result.documents.length) }}
        </p>
        <p v-if="result.skipped.length" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-900" role="alert" data-test="cash-payout-skipped">
          {{ t('payroll.payments.cash_payout.skipped', { names: result.skipped.join(', ') }) }}
        </p>
        <p v-for="warning in result.warnings" :key="warning" class="text-warning-700">{{ cashWarningMessage(warning, t) }}</p>
        <ul v-if="result.documents.length" class="divide-y divide-neutral-100 rounded-lg border border-neutral-200">
          <li v-for="item in result.documents" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
            <span class="min-w-0 truncate text-neutral-900">{{ item.employee_name }}</span>
            <span class="flex items-center gap-3">
              <span class="whitespace-nowrap font-medium">{{ formatMoneyMinor(item.amount_minor, 'CZK') }}</span>
              <a :href="cashApi.documentPdfUrl(item.id)" target="_blank" rel="noopener" class="whitespace-nowrap" :class="btnOutlineSm('neutral')">
                <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
                {{ item.doc_number }}
              </a>
            </span>
          </li>
        </ul>
      </template>

      <template v-else>
        <p class="text-neutral-600">{{ t('payroll.payments.cash_payout.hint') }}</p>
        <p v-if="loading" class="text-neutral-500">{{ t('common.loading') }}</p>
        <div v-else-if="registers.length === 0 && !error" class="space-y-3 rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-900" data-test="cash-payout-no-register">
          <p>{{ t('payroll.payments.cash_payout.no_register') }}</p>
          <RouterLink :to="{ name: 'accounting-cash' }" class="whitespace-nowrap" :class="btnOutline('neutral')">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('payroll.payments.cash_payout.open_registers') }}
          </RouterLink>
        </div>
        <div v-else-if="registers.length" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <label class="block">
            <span class="mb-1 block font-medium text-neutral-700">{{ t('payroll.payments.cash_payout.register') }}</span>
            <select v-model="registerId" class="h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 focus:border-payroll-500 focus:ring-payroll-500/20" :disabled="busy" data-test="cash-payout-register">
              <option v-for="item in registers" :key="item.id" :value="item.id">{{ item.name }}</option>
            </select>
          </label>
          <label class="block">
            <span class="mb-1 block font-medium text-neutral-700">{{ t('payroll.payments.cash_payout.paid_on') }}</span>
            <DateInput v-model="paidOn" :disabled="busy" data-test="cash-payout-date" />
          </label>
          <p v-if="dateError" class="text-warning-700 sm:col-span-2" data-test="cash-payout-date-error">
            {{ t('payroll.payments.cash_payout.date_error') }}
          </p>
          <p v-if="missingMinor > 0" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-900 sm:col-span-2" data-test="cash-payout-missing">
            {{ t('payroll.payments.cash_payout.missing_cash', { amount: formatMoneyMinor(missingMinor, 'CZK') }) }}
          </p>
        </div>
      </template>
      <p v-if="error" class="text-danger-700" role="alert">{{ error }}</p>
    </div>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="busy" @click="emit('close')">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t(result ? 'common.close' : 'common.cancel') }}
        </button>
        <button
          v-if="!result && registers.length"
          type="button"
          class="whitespace-nowrap"
          :class="btnFilled('success')"
          :disabled="busy || registerId === null || dateError"
          data-test="cash-payout-submit"
          @click="submit"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ busy ? t('common.loading') : t('payroll.payments.cash_payout.submit', { amount: formatMoneyMinor(remaining, 'CZK') }) }}
        </button>
      </div>
    </template>
  </Modal>
</template>
