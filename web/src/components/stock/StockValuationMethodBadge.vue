<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StockValuationMethod } from '@/api/stock'
import { formatDate } from '@/composables/useFormat'

const props = defineProps<{ valuationMethod: StockValuationMethod }>()
const { t } = useI18n()
const label = computed(() => {
  const date = formatDate(props.valuationMethod.fifo_from)
  switch (props.valuationMethod.method) {
    case 'fifo':
      return t('stock.reports.stock_valuation_method.fifo', { date })
    case 'mixed':
      return t('stock.reports.stock_valuation_method.mixed', { date })
    default:
      return t('stock.reports.stock_valuation_method.weighted_average')
  }
})
</script>

<template>
  <span data-test="stock-accounting-valuation-method"
    class="inline-flex max-w-full items-center rounded-md bg-neutral-100 px-2 py-1 text-xs font-medium text-neutral-700">
    {{ label }}
  </span>
</template>
