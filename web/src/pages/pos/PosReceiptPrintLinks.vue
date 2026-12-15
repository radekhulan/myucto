<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{
  invoiceId: number
  supplierId: number
  paper: 58 | 80
  thermal: boolean
  refund?: boolean
}>()
const { t } = useI18n()
const pdf = computed(() => '/api/invoices/' + props.invoiceId + '/pdf?supplier_id=' + props.supplierId)
</script>

<template>
  <div class="flex min-w-0 flex-wrap gap-2">
    <a v-if="thermal" :href="pdf + '&amp;paper=' + paper" target="_blank" rel="noopener"
      :class="[btnOutline('primary'), 'min-h-11 whitespace-nowrap']">
      <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.printer" /></svg>
      {{ t('pos.thermal.print', { width: paper }) }}
    </a>
    <a :href="pdf" target="_blank" rel="noopener" :class="[btnOutline('neutral'), 'min-h-11 whitespace-nowrap']">
      <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.doc" /></svg>
      {{ t(refund ? 'pos.thermal.refund_a4' : 'pos.thermal.a4') }}
    </a>
  </div>
</template>
