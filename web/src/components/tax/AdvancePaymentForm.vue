<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AdvanceSchedule } from '@/api/taxReturn'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { amountProblem } from '@/utils/taxReturnAmounts'
import TaxAmountInput from './TaxAmountInput.vue'
import TaxDateInput from './TaxDateInput.vue'

/** Ruční potvrzení úhrady zálohy: skutečně zaplacená částka a den, předvyplněné předpisem a splatností. */
const props = defineProps<{ schedule: AdvanceSchedule; busy: boolean; /** Chyby polí ze serveru. */ errors?: { amount?: string; paid_on?: string } }>()
const emit = defineEmits<{ confirm: [payment: { amount: number; paidOn: string }]; cancel: [] }>()
const { t } = useI18n()

const amount = ref<number | ''>(props.schedule.amount)
const paidOn = ref(props.schedule.due_date)
const amountUnreadable = ref(false)
const unreadableDates = reactive(new Set<string>())
// Chyba serveru platí jen pro odeslanou hodnotu.
const rejected = reactive<{ amount?: string; paid_on?: string }>({})
watch(() => props.errors, errors => { Object.assign(rejected, { amount: errors?.amount, paid_on: errors?.paid_on }) }, { immediate: true })
watch(amount, () => { rejected.amount = undefined })
watch(paidOn, () => { rejected.paid_on = undefined })

const amountError = computed(() => {
  const key = amountProblem('advance', amount.value, amountUnreadable.value)
    || (Number(amount.value) < 0.005 ? 'taxReturn.amount_error.required_payment' : '')
  return key ? t(key) : rejected.amount ?? ''
})
const dateError = computed(() => unreadableDates.size ? '' : !paidOn.value ? t('taxReturn.advance_paid_on_required') : rejected.paid_on ?? '')

async function submit() {
  // Dvouciferný rok se doplní a nečitelné datum ohlásí až po opuštění pole.
  if (unreadableDates.size) (document.activeElement as HTMLElement | null)?.blur()
  await nextTick()
  if (props.busy || amountError.value || dateError.value || unreadableDates.size) return
  emit('confirm', { amount: Number(amount.value), paidOn: paidOn.value })
}
</script>

<template>
  <form class="rounded-md border border-neutral-200 bg-neutral-50 p-3 flex flex-wrap items-start gap-3 text-left" data-testid="advance-payment-form" @submit.prevent="submit">
    <label class="text-xs w-40">{{ t('taxReturn.advance_paid_amount') }}
      <TaxAmountInput small step="any" v-model="amount" :error="amountError" data-testid="advance-payment-amount" @unreadable="amountUnreadable = $event" /></label>
    <label class="text-xs w-44">{{ t('taxReturn.advance_paid_on') }}
      <TaxDateInput v-model="paidOn" :unreadable="unreadableDates" class="mt-1 w-full h-8 px-2 border border-neutral-300 rounded-md text-sm" data-testid="advance-payment-date" />
      <span v-if="dateError" class="block text-xs text-danger-500 mt-0.5" role="alert" data-testid="advance-payment-date-error">{{ dateError }}</span></label>
    <div class="flex flex-wrap gap-2 pt-5">
      <button type="submit" :disabled="busy || amountError !== ''" :class="[btnFilledSm('success'), 'whitespace-nowrap']" data-testid="advance-payment-submit">
        <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ t('taxReturn.advance_confirm') }}
      </button>
      <button type="button" :disabled="busy" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" @click="emit('cancel')">
        <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
        {{ t('common.cancel') }}
      </button>
    </div>
    <p class="basis-full text-xs text-neutral-500">{{ t('taxReturn.advance_payment_hint') }}</p>
  </form>
</template>
