<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StockFifoSummary } from '@/api/stock'
import { formatMoney, formatPercent } from '@/composables/useFormat'

const props = defineProps<{ summary: StockFifoSummary }>()
const { t } = useI18n()
const totalLines = computed(() => props.summary.complete_lines + props.summary.partial_lines + props.summary.unavailable_lines)
</script>

<template>
  <section class="min-w-0 px-4 py-3" data-test="fifo-summary">
    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
      <h4 class="text-sm font-semibold text-neutral-800">{{ t('stock.reports.fifo.title') }}</h4>
      <p class="text-xs" :class="summary.complete_lines < totalLines ? 'text-warning-700' : 'text-neutral-600'">
        {{ t('stock.reports.fifo.coverage', { complete: summary.complete_lines, total: totalLines }, totalLines) }}
      </p>
    </div>
    <dl v-if="summary.complete_lines > 0" class="mt-2 grid grid-cols-2 gap-x-3 gap-y-2 sm:grid-cols-4">
      <div class="min-w-0">
        <dt class="text-xs text-neutral-600">{{ t('stock.reports.fifo.covered_revenue') }}</dt>
        <dd class="break-words font-mono text-sm">{{ formatMoney(summary.revenue_czk, 'CZK') }}</dd>
      </div>
      <div class="min-w-0">
        <dt class="text-xs text-neutral-600">{{ t('stock.reports.fifo.cost') }}</dt>
        <dd class="break-words font-mono text-sm">{{ formatMoney(summary.cost_czk, 'CZK') }}</dd>
      </div>
      <div class="min-w-0">
        <dt class="text-xs text-neutral-600">{{ t('stock.reports.fifo.profit') }}</dt>
        <dd class="break-words font-mono text-sm font-medium" :class="Number(summary.gross_profit_czk) < 0 ? 'text-danger-600' : ''">
          {{ formatMoney(summary.gross_profit_czk, 'CZK') }}
        </dd>
      </div>
      <div class="min-w-0">
        <dt class="text-xs text-neutral-600">{{ t('stock.reports.fifo.margin') }}</dt>
        <dd class="break-words font-mono text-sm">{{ formatPercent(summary.margin_percent == null ? null : Number(summary.margin_percent)) }}</dd>
      </div>
    </dl>
    <p v-else class="mt-1 text-xs text-neutral-600">{{ t('stock.reports.fifo.unavailable_summary') }}</p>
  </section>
</template>
