<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import { purchaseInvoicesApi } from '@/api/purchaseInvoices'
import type { FlowPaymentReview } from '@/api/purchaseApprovalWorkflow'
import { btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { formatMoney } from '@/composables/useFormat'

const props = defineProps<{ invoiceId: number; review: FlowPaymentReview }>()
const emit = defineEmits<{ changed: [] }>()
const auth = useAuthStore()
const { t } = useI18n()
const toast = useToast()
const busy = ref(false)
const confirming = ref(false)
const account = ref('')
const bank = ref('')
const iban = ref('')
watch(() => props.review, () => { confirming.value = false })

async function update(saveAccount = false) {
  if (busy.value) return
  const review = props.review
  busy.value = true
  try {
    if (saveAccount) {
      await purchaseInvoicesApi.updatePaymentAccount(props.invoiceId, {
        account_number: account.value.trim() || null, bank_code: bank.value.trim() || null, iban: iban.value.trim() || null,
      })
    } else {
      await api.post('/purchase-invoices/' + props.invoiceId + '/flow-payment', {
        release: !review.released, run_id: review.run_id, version: review.version,
      })
    }
    toast.success(t('common.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    confirming.value = false
    busy.value = false
    emit('changed')
  }
}
</script>

<template>
  <div class="space-y-2 rounded-md border p-3 text-sm" :class="review.released ? 'border-success-300 bg-success-50' : 'border-warning-300 bg-warning-50'" data-test="flow-payment">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
      <strong>{{ t(review.released ? 'flow_detail.released' : 'flow_detail.held') }}</strong>
      <span class="font-mono font-semibold">{{ formatMoney(review.amount, review.currency) }}</span>
    </div>
    <p v-if="review.changed" role="alert" class="font-medium text-warning-800">{{ t('flow_detail.changed') }}</p>
    <div v-if="review.has_account" class="flex flex-wrap gap-x-4 gap-y-1">
      <span class="break-all font-mono">{{ review.account }}</span>
      <span v-if="review.symbol">VS {{ review.symbol }}</span>
    </div>
    <p v-else>{{ t('flow_detail.missing') }}</p>
    <form v-if="!review.has_account && auth.canWrite('purchase_invoices')" class="grid items-end gap-2 sm:grid-cols-[2fr_1fr_3fr_auto]" @submit.prevent="update(true)">
      <label :class="formLabel">{{ t('flow_detail.account') }}<input v-model="account" :class="formInput" maxlength="34"></label>
      <label :class="formLabel">{{ t('flow_detail.bank') }}<input v-model="bank" :class="formInput" inputmode="numeric" maxlength="4"></label>
      <label :class="formLabel">IBAN<input v-model="iban" :class="formInput" maxlength="42"></label>
      <button type="submit" :class="btnOutlineSm('primary')" :disabled="busy || (!iban.trim() && !(account.trim() && bank.trim()))">{{ t('common.save') }}</button>
    </form>
    <p class="text-neutral-700">{{ t(review.released ? 'flow_detail.released_hint' : 'flow_detail.held_hint') }}</p>
    <div v-if="review.has_account && auth.canWrite('purchase_invoices.payment_orders')" class="flex flex-wrap items-center gap-2">
      <button v-if="!confirming" type="button" :disabled="busy" :class="btnOutlineSm('primary')" @click="confirming = true">
        {{ t(review.released ? 'flow_detail.hold' : 'flow_detail.release') }}
      </button>
      <template v-else>
        <span>{{ t(review.released ? 'flow_detail.confirm_hold' : 'flow_detail.confirm_release') }}</span>
        <button type="button" :disabled="busy" :class="btnFilledSm('primary')" @click="update()">{{ t('common.confirm') }}</button>
        <button type="button" :disabled="busy" :class="btnOutlineSm('neutral')" @click="confirming = false">{{ t('common.cancel') }}</button>
      </template>
    </div>
  </div>
</template>
