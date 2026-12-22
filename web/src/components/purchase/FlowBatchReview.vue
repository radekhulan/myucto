<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { paymentOrdersApi, type PaymentOrderView } from '@/api/paymentOrders'
import { apiErrorMessage } from '@/api/errors'
import { useAuthStore } from '@/stores/auth'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import Modal from '@/components/ui/Modal.vue'
import { useToast } from '@/composables/useToast'

const props = defineProps<{ orderId: number }>()
const emit = defineEmits<{ close: []; approved: [] }>()
const auth = useAuthStore()
const { t } = useI18n()
const toast = useToast()
const order = ref<PaymentOrderView | null>(null)
const busy = ref(false)

onMounted(async () => {
  try {
    order.value = await paymentOrdersApi.get(props.orderId)
  } catch (e) {
    toast.error(apiErrorMessage(e))
    emit('close')
  }
})

async function approve() {
  const view = order.value
  if (busy.value || !view?.flow_batch_pending || !view.flow_batch_version) return
  busy.value = true
  try {
    await paymentOrdersApi.approveBatch(view.id, view.flow_batch_version)
    toast.success(t('flow_detail.batch_done'))
    emit('approved')
  } catch (e) {
    toast.error(apiErrorMessage(e))
    emit('close')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal :title="t('flow_detail.batch_title', { id: orderId })" @close="emit('close')">
    <div v-if="order" class="space-y-4 text-sm">
      <div class="flex flex-wrap justify-between gap-2 font-semibold">
        <span>{{ formatDate(order.payment_date) }} · {{ order.payer.account_number || order.payer.iban }}</span>
        <span class="font-mono">{{ formatMoney(order.total_amount, order.currency) }}</span>
      </div>
      <p class="rounded-md bg-neutral-50 p-3">{{ t(order.flow_batch_pending ? 'flow_detail.batch_wait' : 'flow_detail.batch_done') }}</p>
      <ul class="divide-y divide-neutral-200">
        <li v-for="(item, idx) in order.items" :key="idx" class="flex flex-wrap justify-between gap-2 py-2">
          <div class="min-w-0">
            <strong>{{ item.payee_name }}</strong>
            <div class="break-all font-mono">{{ item.account_number || item.iban }} <span v-if="item.variable_symbol">· VS {{ item.variable_symbol }}</span></div>
            <div v-if="item.message" class="break-words text-neutral-500">{{ item.message }}</div>
          </div>
          <span class="font-mono">{{ formatMoney(item.amount, item.currency) }}</span>
        </li>
      </ul>
    </div>
    <p v-else>{{ t('common.loading') }}</p>
    <template #footer>
      <button type="button" :class="btnOutline('neutral')" @click="emit('close')">{{ t('common.close') }}</button>
      <button v-if="order?.flow_batch_pending && auth.canWrite('purchase_invoices.payment_orders') && !auth.isClientRole && order.flow_batch_creator !== auth.user?.id"
        :disabled="busy" type="button" :class="btnFilled('success')" @click="approve">{{ t('flow_detail.batch_approve') }}</button>
    </template>
  </Modal>
</template>
