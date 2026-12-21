<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { formatMoney } from '@/composables/useFormat'
import type { StockAllowanceCheck } from '@/api/stock'
import { btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'

defineProps<{ report: StockAllowanceCheck; date: string; canOpenRegister: boolean }>()
const { t } = useI18n()
</script>

<template>
  <section class="space-y-3 border-t border-neutral-200 pt-3" data-test="stock-allowance-check">
    <h3 class="font-medium">{{ t('stock.allowance.title') }}</h3>
    <dl class="flex flex-wrap gap-x-6 gap-y-2 tabular-nums">
      <div>
        <dt>{{ t('stock.allowance.gross') }}</dt>
        <dd class="font-medium">{{ formatMoney(report.gross) }}</dd>
      </div>
      <div>
        <dt>{{ t('stock.allowance.correction') }}</dt>
        <dd class="font-medium">{{ formatMoney(report.correction) }}</dd>
      </div>
      <div>
        <dt>{{ t('stock.allowance.net') }}</dt>
        <dd class="font-medium">{{ formatMoney(report.net) }}</dd>
      </div>
    </dl>
    <p v-if="report.blocking" class="text-danger-700" role="alert">{{ t('stock.allowance.blocked') }}</p>
    <p v-if="report.rows.some(row => row.status === 'reassess')" class="text-warning-800">{{ t('stock.allowance.reassess_hint') }}</p>
    <div v-if="Object.keys(report.accounts).length" class="overflow-x-auto">
      <table class="w-full text-right tabular-nums">
        <thead class="text-neutral-600">
          <tr>
            <th scope="col" class="p-2 text-left">19x</th>
            <th scope="col" class="p-2">{{ t('stock.perpetual.book') }}</th>
            <th scope="col" class="p-2">{{ t('stock.allowance.register') }}</th>
            <th scope="col" class="p-2">{{ t('stock.perpetual.difference') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="(row, account) in report.accounts" :key="account">
            <th scope="row" class="p-2 text-left font-medium">{{ account }}</th>
            <td class="p-2">{{ formatMoney(row.book) }}</td>
            <td class="p-2">{{ formatMoney(row.register) }}</td>
            <td class="p-2" :class="{ 'text-danger-700': row.difference && !row.untracked, 'text-warning-800': row.untracked }">{{ formatMoney(row.difference) }}</td>
          </tr>
        </tbody>
      </table>
      <p v-if="Object.values(report.accounts).some(row => row.untracked)" class="text-warning-800" data-test="allowance-untracked">
        {{ t('stock.allowance.untracked_hint') }}
      </p>
    </div>
    <ul v-if="report.rows.length" class="divide-y border-y border-neutral-200">
      <li v-for="row in report.rows" :key="`${row.stock_item_id}-${row.warehouse_id}-${row.account_code}`" class="space-y-1 py-2">
        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
          <strong>{{ row.warehouse }} · {{ row.sku }} · {{ row.name }}</strong>
          <span>{{ row.quantity }} {{ row.unit }}</span>
          <span>{{ t('stock.allowance.gross') }} {{ formatMoney(row.gross) }}</span>
          <span>{{ row.account_code }} · {{ formatMoney(row.correction) }}</span>
          <span>{{ t('stock.allowance.net') }} {{ formatMoney(row.net) }}</span>
        </div>
        <p v-if="row.status !== 'ok'" :class="row.status === 'reassess' ? 'text-warning-800' : 'text-danger-700'">
          {{ t(`stock.allowance.${row.status}`, { amount: formatMoney(row.suggested_release) }) }}
        </p>
        <RouterLink v-if="row.reversed_release || row.changed_document_id" class="text-primary-700 underline"
          :to="{ name: 'stock-document-detail', params: { id: row.reversed_release || row.changed_document_id } }">
          {{ t('stock.allowance.movement') }}
        </RouterLink>
      </li>
    </ul>
    <p v-if="report.count > report.rows.length">{{ t('stock.allowance.export_more') }}</p>
    <RouterLink v-if="canOpenRegister && (report.rows.length || report.blocking)"
      :to="{ name: 'stock-reports', query: { accounting_tab: 'tax', reconciliation: date, tax_section: 'allowances' } }" :class="btnOutline('neutral')">
      <TabIcon name="book" /> {{ t('stock.allowance.open_register') }}
    </RouterLink>
  </section>
</template>
