<script setup lang="ts">
import { computed, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import type { VatPaymentDecisions, VatPaymentRiskRow } from '@/api/paymentOrders'
import { formatMoney } from '@/composables/useFormat'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import Modal from '@/components/ui/Modal.vue'

const props = defineProps<{ rows: VatPaymentRiskRow[]; busy: boolean }>()
const emit = defineEmits<{ close: []; confirm: [decisions: VatPaymentDecisions] }>()
const { t } = useI18n()
const groupId = useId()
const choices = ref<Partial<Record<number, 'pay' | 'split'>>>({})

function close() {
  if (!props.busy) emit('close')
}

function confirm() {
  const decisions: VatPaymentDecisions = {}
  for (const row of props.rows) {
    const choice = choices.value[row.id]
    if (!choice || (choice === 'split' && !row.split)) return
    decisions[row.id] = { choice, fingerprint: row.fingerprint }
  }
  emit('confirm', decisions)
}

const actions = computed<DialogAction[]>(() => [
  { key: 'cancel', icon: 'x', label: t('common.cancel'), disabled: props.busy, run: close },
  {
    key: 'confirm-vat-payments', icon: 'checkCircle', label: t('payment_order.vat_review.confirm'),
    tier: 'primary', variant: 'primary', loading: props.busy,
    disabled: props.busy || props.rows.some(row => !choices.value[row.id]), run: confirm,
  },
])
</script>

<template>
  <Modal :title="t('payment_order.vat_review.title')" width-class="max-w-2xl" @close="close">
    <div class="space-y-4" data-test="vat-payment-review">
      <p class="text-sm text-neutral-700">{{ t('payment_order.vat_review.description') }}</p>
      <fieldset v-for="row in rows" :key="row.id" :aria-labelledby="`${groupId}-${row.id}`" :disabled="busy" class="min-w-0 space-y-3 rounded-lg border border-neutral-200 p-3">
        <h3 :id="`${groupId}-${row.id}`" class="break-words text-sm font-semibold text-neutral-800">{{ row.document_number }} · {{ row.vendor }}</h3>
        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
          <strong :class="row.status === 'unreliable' ? 'text-danger-700' : 'text-warning-700'">
            {{ t(`payment_order.verified.${row.status}`) }}
          </strong>
          <span class="flex min-w-0 flex-wrap gap-x-1 text-neutral-700">
            <span v-if="row.account" class="min-w-0 break-words">{{ row.account }} ·</span>
            <span class="whitespace-nowrap">{{ formatMoney(row.amount, row.currency) }}</span>
          </span>
        </div>
        <label v-if="row.split" class="flex min-w-0 cursor-pointer items-start gap-2 rounded-md border border-neutral-200 p-2 text-sm">
          <input v-model="choices[row.id]" type="radio" :name="`vat-payment-${row.id}`" value="split" class="mt-1 shrink-0">
          <span class="min-w-0 space-y-1">
            <strong class="block">{{ t('payment_order.vat_review.split') }}</strong>
            <span class="block break-words text-neutral-700">{{ t('payment_order.vat_review.split_details', {
              supplierAmount: formatMoney(row.split.supplier_amount, row.currency),
              taxAmount: formatMoney(row.split.tax_amount, row.currency),
              office: row.split.tax_office, account: row.split.tax_account,
            }) }}</span>
          </span>
        </label>
        <p v-else class="text-xs text-neutral-600">{{ t('payment_order.vat_review.split_unavailable') }}</p>
        <label class="flex cursor-pointer items-center gap-2 rounded-md border border-neutral-200 p-2 text-sm">
          <input v-model="choices[row.id]" type="radio" :name="`vat-payment-${row.id}`" value="pay" class="shrink-0">
          <span>{{ t('payment_order.vat_review.pay_full') }}</span>
        </label>
      </fieldset>
    </div>
    <DialogActions :actions="actions" />
  </Modal>
</template>
