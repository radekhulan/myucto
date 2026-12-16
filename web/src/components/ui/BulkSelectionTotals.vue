<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { formatMoney } from '@/composables/useFormat'
import type { SelectionTotal } from '@/utils/selectionTotals'

/** Součet vybraných dokladů v liště hromadných akcí: za každou měnu bez DPH a s DPH. */
defineProps<{ totals: SelectionTotal[] }>()
const { t } = useI18n()
</script>

<template>
  <span v-if="totals.length" class="inline-flex flex-wrap items-baseline gap-x-3 gap-y-0.5 text-sm text-neutral-700 tabular-nums"
    data-test="bulk-selection-totals">
    <span class="text-neutral-500">{{ t('common.bulk_total') }}</span>
    <span v-for="total in totals" :key="total.currency" class="whitespace-nowrap font-mono text-xs" data-test="bulk-selection-total">
      <span>{{ t('common.bulk_total_without_vat', { amount: formatMoney(total.without_vat, total.currency) }) }}</span>
      <span class="mx-1 text-neutral-400" aria-hidden="true">·</span>
      <span class="font-semibold text-neutral-900">{{ t('common.bulk_total_with_vat', { amount: formatMoney(total.with_vat, total.currency) }) }}</span>
    </span>
  </span>
</template>
