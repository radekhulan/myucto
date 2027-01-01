<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import BulkActionBar from '@/components/ui/BulkActionBar.vue'
import BulkActionsDialog from '@/components/bulk/BulkActionsDialog.vue'
import BankBatchMatchModal from '@/components/bank/BankBatchMatchModal.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import type { BankMovementSelection } from '@/composables/useBankMovementSelection'

/** Lišta a dialogy nad vybranými pohyby, stav drží useBankMovementSelection. */
const props = defineProps<{ selection: BankMovementSelection }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { selectedIds, bulk, bulkAvailable, canBatchMatch, batchMatchIds, batchSelectionError, openBatchMatch, closeBatchMatch } = props.selection
const dialog = bulk.dialog
</script>

<template>
  <BulkActionBar v-if="bulkAvailable || canBatchMatch" :count="selectedIds.length" @clear="selectedIds = []">
    <button v-if="canBatchMatch && selectedIds.length > 0" type="button" :class="btnOutline('primary')" class="whitespace-nowrap"
      data-test="bank-review-batch" :disabled="!!batchSelectionError" :title="batchSelectionError || undefined" @click="openBatchMatch">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
      {{ t('bank.batch_match.action') }}
    </button>
    <p v-if="canBatchMatch && selectedIds.length > 0 && batchSelectionError" class="max-w-56 px-2 text-xs"
      :class="selectedIds.length === 1 ? 'text-neutral-600' : 'text-danger-700'">
      {{ batchSelectionError }}
    </p>
    <button v-if="bulkAvailable" type="button" :class="btnOutline('warning')" class="whitespace-nowrap" data-test="bank-bulk-open" @click="bulk.open">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
      {{ t('bulk_actions.menu') }}
    </button>
  </BulkActionBar>
  <BankBatchMatchModal v-if="batchMatchIds" :ids="batchMatchIds" @close="closeBatchMatch" @done="emit('changed')" />
  <BulkActionsDialog v-if="dialog" target="bank_transaction"
    :selection="dialog.selection" :selection-count="dialog.selectionCount"
    :filter-selection="dialog.filterSelection" :filter-count="dialog.filterCount"
    @close="bulk.close" @changed="emit('changed')" />
</template>
