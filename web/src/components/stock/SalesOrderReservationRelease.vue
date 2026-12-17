<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { salesOrdersApi, type SalesOrder } from '@/api/salesOrders'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { btnOutlineSm } from '@/components/ui/buttonStyles'

const props = defineProps<{ order: SalesOrder }>()
const emit = defineEmits<{ (e: 'updated', order: SalesOrder): void }>()
const { t } = useI18n()
const toast = useToast()
const acting = ref(false)
const quantities = reactive<Record<string, string>>({})

const rows = computed(() => (props.order.lines ?? []).filter(line => line.qty_reserved != null))
const blocked = computed(() => props.order.invoice_id ? 'release_blocked_invoice' : props.order.fulfillment_task_id ? 'release_blocked_task' : '')

async function release(line: NonNullable<SalesOrder['lines']>[number]) {
  const quantity = quantities[line.line_uuid] ?? ''
  if (!(Number(quantity) > 0) || !confirm(t('sales_orders.release_confirm', { quantity, line: line.description }))) return
  acting.value = true
  try {
    emit('updated', await salesOrdersApi.releaseReservation(props.order.id, line.line_uuid, quantity))
    quantities[line.line_uuid] = ''
    toast.success(t('sales_orders.release_done'))
  } catch (e) { toast.error(apiErrorMessage(e)) } finally { acting.value = false }
}
</script>

<template>
  <section v-if="order.commercial_status === 'confirmed' && rows.length" class="mt-4 bg-surface border border-neutral-200 rounded-lg overflow-x-auto">
    <div class="p-4 pb-2"><h2 class="font-semibold">{{ t('sales_orders.release_title') }}</h2><p class="text-sm text-neutral-500 mt-1">{{ blocked ? t(`sales_orders.${blocked}`) : t('sales_orders.release_hint') }}</p></div>
    <table class="w-full min-w-[700px] text-sm">
      <thead class="bg-neutral-50"><tr><th class="text-left p-3">{{ t('sales_orders.item') }}</th><th class="text-right p-3">{{ t('sales_orders.release_reserved') }}</th><th class="text-right p-3">{{ t('sales_orders.release_consumed') }}</th><th class="text-right p-3">{{ t('sales_orders.release_released') }}</th><th class="text-right p-3">{{ t('sales_orders.release_remaining') }}</th><th class="p-3" /></tr></thead>
      <tbody class="divide-y divide-neutral-100">
        <tr v-for="line in rows" :key="line.line_uuid">
          <td class="p-3">{{ line.description }}</td><td class="p-3 text-right">{{ line.qty_reserved }}</td><td class="p-3 text-right">{{ line.qty_consumed }}</td><td class="p-3 text-right">{{ line.qty_released }}</td><td class="p-3 text-right">{{ line.qty_releasable }}</td>
          <td class="p-2 text-right whitespace-nowrap">
            <template v-if="!blocked && Number(line.qty_releasable) > 0">
              <input v-model="quantities[line.line_uuid]" v-select-on-focus :aria-label="t('sales_orders.release_qty')" :placeholder="t('sales_orders.release_qty')" class="w-28 h-9 px-2 text-right bg-surface border border-neutral-300 rounded mr-2" />
              <button type="button" :class="btnOutlineSm('neutral')" :disabled="acting || !(Number(quantities[line.line_uuid]) > 0)" @click="release(line)">{{ t('sales_orders.release_action') }}</button>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
