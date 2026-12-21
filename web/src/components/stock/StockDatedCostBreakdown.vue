<script setup lang="ts">
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import type { StockDatedCostPart } from '@/api/stock'
import { formatMoney } from '@/composables/useFormat'

defineProps<{ parts: StockDatedCostPart[] }>()
const { t, n } = useI18n()
</script>

<template>
  <div v-if="parts.length" class="overflow-x-auto" data-test="stock-dated-cost-breakdown">
    <table class="w-full text-left text-sm">
      <thead class="border-b">
        <tr>
          <th scope="col" class="px-2 py-1">{{ t('stock.purchase_match.breakdown.destination') }}</th>
          <th scope="col" class="px-2 py-1">{{ t('stock.purchase_match.breakdown.movement') }}</th>
          <th scope="col" class="px-2 py-1">{{ t('stock.purchase_match.breakdown.quantity') }}</th>
          <th scope="col" class="px-2 py-1">{{ t('stock.purchase_match.breakdown.account') }}</th>
          <th scope="col" class="px-2 py-1 text-right">{{ t('stock.purchase_match.breakdown.amount') }}</th>
        </tr>
      </thead>
      <tbody class="divide-y">
        <tr v-for="(part, index) in parts" :key="index">
          <td class="px-2 py-1">
            {{ part.kind === 'expense' && part.purpose
              ? t(`stock.perpetual.purposes.${part.purpose}`)
              : t(`stock.purchase_match.breakdown.${part.kind}`) }}
          </td>
          <td class="px-2 py-1">
            <RouterLink v-if="part.target_document_id"
              :to="{ name: 'stock-document-detail', params: { id: part.target_document_id } }" class="text-primary-700 underline">
              {{ part.target_doc_number || `#${part.target_document_id}` }}
            </RouterLink>
            <div class="text-neutral-600">
              <RouterLink :to="{ name: 'stock-item-detail', params: { id: part.stock_item_id } }" class="underline">
                {{ part.item_name || part.sku || `#${part.stock_item_id}` }}
              </RouterLink>
              · {{ part.warehouse_name || `#${part.warehouse_id}` }}
            </div>
          </td>
          <td class="whitespace-nowrap px-2 py-1">{{ n(Number(part.quantity), { maximumFractionDigits: 9 }) }}</td>
          <td class="whitespace-nowrap px-2 py-1 font-mono">{{ part.account_code }} / {{ part.counter_account_code }}</td>
          <td class="whitespace-nowrap px-2 py-1 text-right font-mono">{{ formatMoney(part.amount) }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
