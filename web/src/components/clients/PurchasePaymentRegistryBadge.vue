<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PurchasePaymentRegistryCheck } from '@/api/purchaseInvoices'
import { formatDateTime } from '@/composables/useFormat'
import { ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ check: PurchasePaymentRegistryCheck | null | undefined }>()
const { t } = useI18n()
const label = computed(() => {
  if (!props.check || !['unreliable', 'not_listed'].includes(props.check.status)) return ''
  return `${t(`purchase_invoice.account_registry.${props.check.status}`)} · ${t('purchase_invoice.account_registry.checked_at', { time: formatDateTime(props.check.checked_at) })}`
})
</script>

<template>
  <span v-if="label" role="img" :aria-label="label" :title="label" data-test="purchase-payment-registry-warning"
    class="inline-flex size-5 shrink-0 items-center justify-center rounded-full"
    :class="check?.status === 'unreliable' ? 'bg-danger-50 text-danger-700' : 'bg-warning-50 text-warning-700'">
    <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.bell" /></svg>
  </span>
</template>
