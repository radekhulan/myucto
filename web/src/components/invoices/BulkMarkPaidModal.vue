<script lang="ts">
import type { RemotePaymentContext } from '@/pages/invoices/invoiceBulkMarkPaid'

export type BulkMarkPaidPayload = {
  paidAt: string
  sendThanks: boolean
  payments: { id: number; eet?: RemotePaymentContext }[]
}
</script>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { InvoiceListItem } from '@/api/invoices'
import DateInput from '@/components/ui/DateInput.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import Modal from '@/components/ui/Modal.vue'
import { useEetCapabilities } from '@/composables/useEetCapabilities'
import { eetActiveOn, remotePaymentContext } from '@/pages/invoices/invoiceBulkMarkPaid'
import { appIsoDate } from '@/utils/date'

/**
 * Hromadné označení za zaplacené: datum úhrady a u firmy s evidencí tržeb potvrzení, že
 * zákazníci platili na dálku. Hotovost a karta na terminálu se vynechají, evidují se
 * jednotlivě přes „Přijmout platbu“. Samotný zápis dělá seznam faktur.
 */
const props = defineProps<{
  invoices: Pick<InvoiceListItem, 'id' | 'varsymbol' | 'payment_method'>[]
  thanksEnabled: boolean
}>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'confirm', payload: BulkMarkPaidPayload): void }>()

const { t } = useI18n()
const { capabilities, loaded } = useEetCapabilities()
const paidAt = ref(appIsoDate())
const sendThanks = ref(false)

const eetActive = computed(() => eetActiveOn(capabilities.value, appIsoDate()))
const payments = computed<BulkMarkPaidPayload['payments']>(() => props.invoices.flatMap(({ id, payment_method }) => {
  if (!eetActive.value) return [{ id }]
  const eet = remotePaymentContext(payment_method)
  return eet ? [{ id, eet }] : []
}))
const skipped = computed(() => eetActive.value ? props.invoices.filter(i => !remotePaymentContext(i.payment_method)) : [])

const actions = computed<DialogAction[]>(() => [
  { key: 'cancel', label: t('common.cancel'), run: () => emit('close') },
  {
    key: 'confirm', tier: 'primary', variant: 'success', icon: 'checkCircle',
    label: t('invoice.bulk_mark_paid', { n: payments.value.length }),
    disabled: !loaded.value || !paidAt.value || payments.value.length === 0,
    run: () => emit('confirm', { paidAt: paidAt.value, sendThanks: sendThanks.value, payments: payments.value }),
  },
])
</script>

<template>
  <Modal :title="t('invoice.bulk_mark_paid_title')" width-class="max-w-lg" @close="emit('close')">
    <div class="space-y-4">
      <div>
        <label for="bulk-mark-paid-date" class="block text-sm font-medium text-neutral-700 mb-1">{{ t('invoice.bulk_mark_paid_date') }}</label>
        <DateInput v-model="paidAt" input-id="bulk-mark-paid-date" required class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
      </div>
      <p v-if="eetActive && payments.length" class="text-sm text-neutral-700" data-test="bulk-mark-paid-eet">
        {{ t('invoice.bulk_mark_paid_eet', { n: payments.length }) }}
      </p>
      <p v-if="skipped.length" class="rounded-md border border-warning-500/40 bg-warning-50 p-3 text-sm text-warning-700" data-test="bulk-mark-paid-skipped">
        {{ t('invoice.bulk_mark_paid_skipped', { list: skipped.map(i => i.varsymbol || `#${i.id}`).join(', ') }) }}
      </p>
      <label v-if="thanksEnabled" class="flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
        <input v-model="sendThanks" type="checkbox" class="mt-0.5 rounded border-neutral-300 text-primary-600" />
        <span>{{ t('invoice.send_payment_thanks') }}</span>
      </label>
    </div>
    <DialogActions :actions="actions" />
  </Modal>
</template>
