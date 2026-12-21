<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { PosReceiptReturn } from '@/api/pos'
import EetRecordBadge from '@/components/eet/EetRecordBadge.vue'

const props = defineProps<{ refund: PosReceiptReturn }>()
const { t, locale } = useI18n()
const amount = computed(() => props.refund.eet_amount == null ? null : Number(props.refund.eet_amount))
const mismatch = computed(() => amount.value !== null && amount.value !== -Math.abs(Number(props.refund.amount)))
</script>

<template>
  <div v-if="refund.status === 'paid' && refund.eet_status" class="mt-2 flex flex-wrap items-center gap-2 text-sm" role="status">
    <span>{{ t('pos.returns.eet_label') }}</span>
    <EetRecordBadge :status="refund.eet_status" />
    <span v-if="amount !== null" class="tabular-nums">{{ amount.toLocaleString(locale, { style: 'currency', currency: 'CZK' }) }}</span>
    <p v-if="mismatch" class="w-full text-warning-800">{{ t('pos.returns.eet_amount_mismatch') }}</p>
  </div>
  <p v-else-if="refund.status === 'paid' && refund.eet_missing" class="mt-2 text-sm text-warning-800" role="status">
    {{ t('pos.returns.eet_missing') }}
  </p>
</template>
