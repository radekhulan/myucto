<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import { btnFilled, ICONS } from '@/components/ui/buttonStyles'
import type { PosQueuedSale } from './posModel'

defineProps<{ sales: PosQueuedSale[], busy: boolean, canSync: boolean }>()
defineEmits<{ close: [], sync: [repair: boolean] }>()
const { t, locale } = useI18n()

function saleTime(queuedAt: string) {
  return new Intl.DateTimeFormat(locale.value, { dateStyle: 'short', timeStyle: 'short' }).format(new Date(queuedAt))
}
</script>

<template>
  <Modal :title="t('pos.offline_queue.title')" width-class="max-w-xl" @close="$emit('close')">
    <div class="space-y-3">
      <p class="text-sm text-neutral-700" role="status">{{ t(sales.length ? 'pos.offline_queue.help' : 'pos.offline_queue.empty') }}</p>
      <ul v-if="sales.length" class="divide-y divide-neutral-200 rounded-lg border border-neutral-200">
        <li v-for="sale in sales" :key="sale.id" class="p-3 text-sm">
          <div class="flex flex-wrap items-center justify-between gap-2 font-semibold">
            <time :datetime="sale.queuedAt">{{ saleTime(sale.queuedAt) }}</time>
            <span class="tabular-nums">{{ new Intl.NumberFormat(locale, { style: 'currency', currency: 'CZK' }).format(Number(sale.body.confirmed_amount)) }}</span>
          </div>
          <p v-if="sale.error" class="mt-1 break-words text-danger-700">{{ sale.error }}</p>
        </li>
      </ul>
      <div v-if="sales.length" class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="[btnFilled('primary'), 'min-h-11']" :disabled="busy || !canSync"
          @click="$emit('sync', !!sales[0]?.receipt?.document_issue)">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t(busy ? 'common.loading' : sales[0]?.receipt?.document_issue ? 'pos.finish_document' : 'pos.offline_queue.sync') }}
        </button>
      </div>
    </div>
  </Modal>
</template>
