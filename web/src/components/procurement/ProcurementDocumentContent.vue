<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { ProcurementLine, ProcurementLookups, ProcurementSummary } from '@/api/procurement'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import { dimensionLabel, procurementDetail, secureAttachment } from '@/pages/procurement/procurementModel'
import { useAuthStore } from '@/stores/auth'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{
  document: ProcurementSummary
  lines: ProcurementLine[]
  dimensions?: ProcurementLookups['dimensions']
  linkDocuments?: boolean
  lineAnchors?: boolean
  canCloseLine?: boolean
}>()
const emit = defineEmits<{ closeLine: [line: ProcurementLine] }>()
const { t } = useI18n()
const auth = useAuthStore()
const attachment = computed(() => secureAttachment(props.document.attachment_url))

function lineDimension(line: ProcurementLine, id: number) {
  return dimensionLabel(line.dimensions ?? props.dimensions ?? [], id)
}
</script>

<template>
  <div class="space-y-4">
    <dl class="grid gap-x-6 gap-y-3 rounded-lg border border-neutral-200 bg-surface p-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
      <div>
        <dt class="text-neutral-500">{{ t('procurement.fields.vendor') }}</dt>
        <dd class="font-medium">{{ document.vendor_name || '—' }}</dd>
      </div>
      <div>
        <dt class="text-neutral-500">{{ t('procurement.fields.requester') }}</dt>
        <dd>{{ document.requester_name || '—' }}</dd>
      </div>
      <div v-if="document.buyer_name">
        <dt class="text-neutral-500">{{ t('procurement.fields.buyer') }}</dt>
        <dd>{{ document.buyer_name }}</dd>
      </div>
      <div v-if="document.created_by_name">
        <dt class="text-neutral-500">{{ t('procurement.fields.created_by') }}</dt>
        <dd>{{ document.created_by_name }}</dd>
      </div>
      <div>
        <dt class="text-neutral-500">{{ t('procurement.fields.document_date') }}</dt>
        <dd>{{ formatDate(document.document_date) }}</dd>
      </div>
      <div>
        <dt class="text-neutral-500">{{ t('procurement.fields.net') }}</dt>
        <dd class="font-mono">{{ formatMoney(document.total_net, document.currency) }}</dd>
      </div>
      <div>
        <dt class="text-neutral-500">{{ t('procurement.fields.gross') }}</dt>
        <dd class="font-mono font-semibold">{{ formatMoney(document.total_gross, document.currency) }}</dd>
      </div>
      <div v-if="document.currency && document.currency !== 'CZK'">
        <dt class="text-neutral-500">{{ t('procurement.fields.exchange_rate', { currency: document.currency }) }}</dt>
        <dd class="font-mono">{{ formatNumber(Number(document.exchange_rate), { maximumFractionDigits: 6 }) }}</dd>
      </div>
      <div v-if="document.kind === 'contract' && document.contract_type">
        <dt class="text-neutral-500">{{ t('procurement.fields.contract_type') }}</dt>
        <dd>{{ t(`procurement.contract_type.${document.contract_type}`) }}</dd>
      </div>
      <div v-if="document.valid_until">
        <dt class="text-neutral-500">{{ t('procurement.fields.valid_until') }}</dt>
        <dd>{{ formatDate(document.valid_until) }}</dd>
      </div>
      <div v-if="document.framework_used != null">
        <dt class="text-neutral-500">{{ t('procurement.fields.framework_used') }}</dt>
        <dd class="font-mono">{{ formatMoney(document.framework_used, document.currency) }}</dd>
      </div>
      <div v-if="document.framework_available != null">
        <dt class="text-neutral-500">{{ t('procurement.fields.framework_available') }}</dt>
        <dd class="font-mono">{{ formatMoney(document.framework_available, document.currency) }}</dd>
      </div>
      <div v-if="linkDocuments && document.parent_id">
        <dt class="text-neutral-500">{{ t(document.kind === 'contract' ? 'procurement.related.addendum' : 'procurement.fields.framework') }}</dt>
        <dd><RouterLink :to="procurementDetail(document.parent_id)" class="text-primary-700 hover:underline">{{ t(document.kind === 'contract' ? 'procurement.related.original' : 'procurement.open_framework') }}</RouterLink></dd>
      </div>
      <div v-if="linkDocuments && document.purchase_order_id && auth.canRead('stock')">
        <dt class="text-neutral-500">{{ t('procurement.fields.stock_order') }}</dt>
        <dd><RouterLink :to="{ name: 'stock-purchase-order-detail', params: { id: document.purchase_order_id } }" class="text-primary-700 hover:underline">
          {{ t('procurement.open_stock_order') }}
        </RouterLink></dd>
      </div>
      <div v-if="attachment">
        <dt class="text-neutral-500">{{ t('procurement.fields.attachment') }}</dt>
        <dd><a :href="attachment" target="_blank" rel="noopener noreferrer" class="text-primary-700 hover:underline">{{ t('procurement.attachment') }}</a></dd>
      </div>
      <div v-if="document.note" class="sm:col-span-2 lg:col-span-3">
        <dt class="text-neutral-500">{{ t('procurement.fields.note') }}</dt>
        <dd class="whitespace-pre-wrap break-words">{{ document.note }}</dd>
      </div>
    </dl>
    <section class="space-y-2">
      <h2 class="text-lg font-semibold">{{ t('procurement.fields.lines') }}</h2>
      <div class="divide-y divide-neutral-200 rounded-lg border border-neutral-200 bg-surface">
        <article v-for="line in lines" :id="lineAnchors && line.id ? `line-${line.id}` : undefined" :key="line.id ?? line.line_no"
          class="grid scroll-mt-4 gap-2 p-3 text-sm target:bg-primary-50 sm:p-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
          <div class="min-w-0">
            <h3 class="break-words font-medium">{{ line.description }}</h3>
            <p v-if="line.closed_at" class="mt-1 text-xs font-medium text-neutral-700">
              {{ t('procurement.action.line_closed_at', { date: formatDate(line.closed_at) }) }}
            </p>
            <p v-if="line.requester_name" class="text-neutral-600">{{ t('procurement.fields.requester') }} · {{ line.requester_name }}</p>
            <ul v-if="line.dimension_ids?.length" class="mt-1 flex flex-wrap gap-1">
              <li v-for="dimension in line.dimension_ids" :key="dimension" class="rounded bg-neutral-100 px-1.5 py-0.5 text-xs text-neutral-700">
                {{ lineDimension(line, dimension) }}
              </li>
            </ul>
            <button v-if="canCloseLine && !line.closed_at" type="button" class="mt-2" :class="btnOutlineSm('warning')" @click="emit('closeLine', line)">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.archive" /></svg>
              {{ t('procurement.action.close_line') }}
            </button>
          </div>
          <dl class="grid min-w-0 grid-cols-2 gap-2 sm:grid-cols-3">
            <div>
              <dt class="text-neutral-500">{{ t(`procurement.mode.${line.mode}`) }}</dt>
              <dd v-if="line.mode === 'quantity'" class="tabular-nums">{{ formatNumber(Number(line.quantity), { maximumFractionDigits: 4 }) }} {{ line.unit }}</dd>
              <dd v-else class="tabular-nums">{{ formatMoney(line.net_amount, document.currency) }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('procurement.fields.net') }}</dt>
              <dd class="font-mono">{{ formatMoney(line.net_amount, document.currency) }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('procurement.fields.gross') }}</dt>
              <dd class="font-mono">{{ formatMoney(line.gross_amount, document.currency) }}</dd>
            </div>
            <div v-if="line.delivery_date">
              <dt class="text-neutral-500">{{ t('procurement.fields.delivery_date') }}</dt>
              <dd>{{ formatDate(line.delivery_date) }}</dd>
            </div>
            <div>
              <dt class="text-neutral-500">{{ t('procurement.fields.due_date') }}</dt>
              <dd>{{ line.due_date ? formatDate(line.due_date) : t('procurement.no_date') }}</dd>
            </div>
          </dl>
        </article>
      </div>
    </section>
  </div>
</template>
