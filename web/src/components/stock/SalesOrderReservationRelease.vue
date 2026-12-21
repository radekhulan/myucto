<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { salesOrdersApi, type SalesOrder } from '@/api/salesOrders'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { formatMoney, formatNumber } from '@/composables/useFormat'
import { parseLocaleNumber } from '@/utils/localeNumber'
import { remainingLineTotals } from '@/utils/salesOrderTotals'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'

const props = defineProps<{ order: SalesOrder }>()
const emit = defineEmits<{ (e: 'updated', order: SalesOrder): void }>()
const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const acting = ref(false)
const quantities = reactive<Record<string, string>>({})

const canWrite = computed(() => auth.canWrite('stock.orders.write'))
const rows = computed(() => (props.order.lines ?? []).filter(line => line.qty_reserved != null))
const taskActive = computed(() => !!props.order.fulfillment_task_id && props.order.fulfillment_task_status !== 'cancelled')
const blocked = computed(() => props.order.invoice_id ? 'release_blocked_invoice' : taskActive.value ? 'release_blocked_task' : '')

function formatQty(value: string | null | undefined): string {
  return value == null ? '—' : formatNumber(Number(value), { maximumFractionDigits: 3 })
}

function amount(line: NonNullable<SalesOrder['lines']>[number]): string {
  const totals = remainingLineTotals(props.order, line)
  return formatMoney(props.order.prices_include_vat ? totals.gross : totals.net, props.order.currency_code)
}

/** Zadané množství jako kladné číslo s nejvýše třemi desetinnými místy (přijímá i desetinnou čárku), jinak null. */
function parsedQty(raw: string | undefined): string | null {
  const value = parseLocaleNumber(raw ?? '')
  if (value === null || !(value > 0)) return null
  const thousandths = Math.round(value * 1000)
  if (Math.abs(value * 1000 - thousandths) > 1e-6) return null
  return (thousandths / 1000).toFixed(3)
}

async function release(line: NonNullable<SalesOrder['lines']>[number]) {
  const quantity = parsedQty(quantities[line.line_uuid])
  if (quantity === null || !confirm(t('sales_orders.release_confirm', { quantity: formatQty(quantity), line: line.description }))) return
  acting.value = true
  try {
    emit('updated', await salesOrdersApi.releaseReservation(props.order.id, line.line_uuid, quantity))
    quantities[line.line_uuid] = ''
    toast.success(t('sales_orders.release_done'))
  } catch (e) { toast.error(apiErrorMessage(e)) } finally { acting.value = false }
}
</script>

<template>
  <section v-if="canWrite && order.commercial_status === 'confirmed' && rows.length" class="mt-4 bg-surface border border-neutral-200 rounded-lg overflow-x-auto">
    <div class="p-4 pb-2"><h2 class="font-semibold">{{ t('sales_orders.release_title') }}</h2><p class="text-sm text-neutral-500 mt-1">{{ blocked ? t(`sales_orders.${blocked}`) : t('sales_orders.release_hint') }}</p></div>
    <table class="w-full min-w-[820px] text-sm">
      <thead class="bg-neutral-50"><tr><th class="text-left p-3">{{ t('sales_orders.item') }}</th><th class="text-right p-3">{{ t('sales_orders.release_reserved') }}</th><th class="text-right p-3">{{ t('sales_orders.release_consumed') }}</th><th class="text-right p-3">{{ t('sales_orders.release_released') }}</th><th class="text-right p-3">{{ t('sales_orders.release_remaining') }}</th><th class="text-right p-3">{{ t(order.prices_include_vat ? 'sales_orders.total_with_vat' : 'sales_orders.total_without_vat') }}</th><th class="p-3" /></tr></thead>
      <tbody class="divide-y divide-neutral-100">
        <tr v-for="line in rows" :key="line.line_uuid">
          <td class="p-3">{{ line.description }}</td><td class="p-3 text-right tabular-nums">{{ formatQty(line.qty_reserved) }}</td><td class="p-3 text-right tabular-nums">{{ formatQty(line.qty_consumed) }}</td><td class="p-3 text-right tabular-nums">{{ formatQty(line.qty_released) }}</td><td class="p-3 text-right tabular-nums">{{ formatQty(line.qty_releasable) }}</td><td class="p-3 text-right tabular-nums whitespace-nowrap">{{ amount(line) }}</td>
          <td class="p-2 text-right whitespace-nowrap">
            <div v-if="!blocked && Number(line.qty_releasable) > 0" class="flex flex-wrap justify-end items-center gap-2">
              <input v-model="quantities[line.line_uuid]" v-select-on-focus inputmode="decimal" :aria-label="t('sales_orders.release_qty')" :placeholder="t('sales_orders.release_qty')" class="w-28 h-9 px-2 text-right bg-surface border border-neutral-300 rounded" />
              <button type="button" :class="btnOutlineSm('warning')" class="whitespace-nowrap" :disabled="acting || parsedQty(quantities[line.line_uuid]) === null" @click="release(line)"><svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.uturn" stroke-width="1.8" /></svg>{{ t('sales_orders.release_action') }}</button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
