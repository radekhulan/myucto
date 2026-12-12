<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { PaymentQrResponse } from '@/api/purchaseInvoices'
import { formatMoney } from '@/composables/useFormat'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'

defineProps<{ result: PaymentQrResponse }>()
defineEmits<{ confirm: [fingerprint: string] }>()
const { t } = useI18n()
</script>

<template>
  <div v-if="result.vat_risk" role="alert" data-test="vat-qr-review"
    class="w-full min-w-0 max-w-md space-y-2 rounded-md border border-warning-500/50 bg-warning-50 p-3 text-sm">
    <p class="font-semibold">{{ t(`payment_order.verified.${result.vat_risk.status}`) }}</p>
    <p class="break-words">{{ t('payment_order.vat_review.qr_warning', { amount: formatMoney(result.amount, result.currency) }) }}</p>
    <button type="button" :class="btnOutline('warning')" @click="$emit('confirm', result.vat_risk.fingerprint)">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.qr" />
      </svg>
      {{ t('payment_order.vat_review.qr_confirm') }}
    </button>
  </div>
  <p v-else-if="result.vat_split_ordered" role="alert" data-test="vat-qr-split-ordered"
    class="w-full max-w-md rounded-md border border-warning-500/50 bg-warning-50 p-3 text-sm">
    {{ t('payment_order.vat_review.qr_split_ordered') }}
  </p>
</template>
