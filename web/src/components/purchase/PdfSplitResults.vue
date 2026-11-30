<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { PdfPart } from '@/api/purchasePdfSplit'

defineProps<{ parts: PdfPart[] }>()
const { t } = useI18n()
</script>

<template>
  <ul class="space-y-1 text-sm" data-testid="pdf-split-results">
    <li v-for="part in parts" :key="part.range" class="flex flex-wrap gap-x-2">
      <span class="font-medium">{{ t('purchase_invoice.pdf_split.part', { range: part.range }) }}</span>
      <span v-if="part.error" class="text-danger-600">{{ part.error }}</span>
      <template v-else>
        <span v-if="part.duplicate" class="text-neutral-600">{{ t('integrations.ai.duplicate') }}</span>
        <span v-if="part.target_supplier_id" class="text-primary-700">
          {{ t(part.source === 'handed_to_inbox' ? 'integrations.ai.handed_to_inbox' : 'integrations.ai.created_in_company', { company: part.target_supplier_name || part.target_supplier_id }) }}
        </span>
        <RouterLink v-else-if="part.purchase_invoice_id" :to="`/purchase-invoices/${part.purchase_invoice_id}`" class="text-primary-700 underline">
          {{ t('integrations.ai.open') }} #{{ part.purchase_invoice_id }}
        </RouterLink>
        <span v-else-if="!part.duplicate" class="text-neutral-600">{{ t('purchase_invoice.pdf_split.processed') }}</span>
      </template>
    </li>
  </ul>
</template>
