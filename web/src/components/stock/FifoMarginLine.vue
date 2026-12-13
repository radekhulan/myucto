<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { StockFifoLine } from '@/api/stock'
import { formatMoney, formatNumber, formatPercent } from '@/composables/useFormat'
import Modal from '@/components/ui/Modal.vue'

const props = defineProps<{ fifo: StockFifoLine | null; label: string }>()
const { t } = useI18n()
const open = ref(false)
watch(() => props.fifo, () => { open.value = false })
</script>

<template>
  <div class="min-w-0 text-xs leading-normal whitespace-normal" data-test="fifo-line">
    <dl v-if="fifo && (fifo.status === 'complete' || fifo.cost_czk != null)" class="flex flex-wrap gap-x-3 gap-y-0.5">
      <div v-if="fifo.cost_czk != null" class="flex flex-wrap gap-x-1">
        <dt class="text-neutral-600">{{ t('stock.reports.fifo.cost') }}</dt>
        <dd class="whitespace-nowrap font-mono">{{ formatMoney(fifo.cost_czk, 'CZK') }}</dd>
      </div>
      <div v-if="fifo.gross_profit_czk != null" class="flex flex-wrap gap-x-1">
        <dt class="text-neutral-600">{{ t('stock.reports.fifo.profit') }}</dt>
        <dd class="whitespace-nowrap font-mono font-medium" :class="Number(fifo.gross_profit_czk) < 0 ? 'text-danger-600' : ''">
          {{ formatMoney(fifo.gross_profit_czk, 'CZK') }}
        </dd>
      </div>
      <div v-if="fifo.status === 'complete'" class="flex flex-wrap gap-x-1">
        <dt class="text-neutral-600">{{ t('stock.reports.fifo.margin') }}</dt>
        <dd class="whitespace-nowrap font-mono">{{ formatPercent(fifo.margin_percent == null ? null : Number(fifo.margin_percent)) }}</dd>
      </div>
    </dl>
    <span v-if="fifo?.status === 'partial'" data-test="fifo-partial"
      class="inline-block rounded bg-warning-50 px-1.5 py-0.5 font-medium text-warning-700">
      {{ t('stock.reports.fifo.partial') }}<template v-if="Number(fifo.allocated_qty) !== 0">
        · {{ formatNumber(Number(fifo.allocated_qty), { maximumFractionDigits: 3 }) }} {{ fifo.base_unit }}
      </template>
    </span>
    <span v-else-if="!fifo || fifo.status === 'unavailable'" data-test="fifo-unavailable" class="inline-block rounded bg-neutral-100 px-1.5 py-0.5 font-medium text-neutral-600">
      {{ t('stock.reports.fifo.unavailable') }}
    </span>
    <button v-if="fifo?.allocations?.length" type="button" class="mt-1 cursor-pointer text-primary-700 hover:underline"
      aria-haspopup="dialog" :aria-label="t('stock.reports.fifo.named_breakdown', { label })"
      data-test="fifo-breakdown" @click="open = true">
      {{ t('stock.reports.fifo.breakdown') }}
    </button>
    <Modal v-if="open && fifo?.allocations?.length" :title="t('stock.reports.fifo.breakdown')" width-class="max-w-xl" @close="open = false">
      <p class="mb-3 break-words text-sm text-neutral-700">{{ label }}</p>
      <ul class="divide-y divide-neutral-100 overflow-hidden rounded-md border border-neutral-200" data-test="fifo-allocations">
        <li v-for="(allocation, index) in fifo.allocations"
          :key="`${allocation.stock_document_line_id ?? allocation.basis}-${index}`"
          class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-3 py-2 text-sm">
          <div class="min-w-0 break-words">
            <RouterLink v-if="allocation.stock_document_id !== null" :to="`/stock/documents/${allocation.stock_document_id}`"
              class="font-mono text-primary-700 hover:underline" @click="open = false">
              {{ allocation.stock_document_number || `#${allocation.stock_document_id}` }}
            </RouterLink>
            <span v-else class="font-medium">{{ t(`stock.reports.fifo.basis.${allocation.basis}`) }}</span>
            <p class="text-xs text-neutral-500">
              {{ formatNumber(Number(allocation.quantity), { maximumFractionDigits: 3 }) }} {{ allocation.base_unit ?? fifo.base_unit }}
            </p>
          </div>
          <span class="ml-auto whitespace-nowrap font-mono">{{ formatMoney(allocation.cost_czk, 'CZK') }}</span>
        </li>
      </ul>
    </Modal>
  </div>
</template>
