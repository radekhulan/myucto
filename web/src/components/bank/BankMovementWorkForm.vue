<script setup lang="ts">
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { inject, onBeforeUnmount } from 'vue'
import type { BankTransaction } from '@/api/bank'
import type { PostResult } from '@/api/bankPosting'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'
import { useDocumentWorkEditor } from '@/composables/useDocumentWorkEditor'
import BankTransactionRow from './BankTransactionRow.vue'
import BankMatchModal from './BankMatchModal.vue'
import BankMatchedDocumentPreview from './BankMatchedDocumentPreview.vue'
import { bankAppearanceKey } from './bankAppearance'

const props = withDefaults(defineProps<{
  transaction: BankTransaction
  actions: BankTransactionActions
  isDoubleEntry: boolean
  fallbackCurrency?: string | null
  inStatement?: boolean
}>(), { fallbackCurrency: 'CZK' })
const emit = defineEmits<{
  changed: []
  posted: [payload: { result: PostResult; debit: string; credit: string }, tx: BankTransaction]
}>()
useDocumentWorkEditor({
  ready: () => true,
  state: () => props.actions.matchingTx.value === props.transaction.id,
  busy: () => props.actions.matchBusy.value || props.actions.purchaseShortfall.value !== null,
})
onBeforeUnmount(() => {
  if (props.actions.matchingTx.value === props.transaction.id) props.actions.closeMatch()
})
const appearance = inject(bankAppearanceKey, null)
</script>

<template>
  <div class="min-w-0" data-test="bank-movement-work-form" :data-document-density="appearance?.density.value">
    <div v-if="appearance && !inStatement" class="mb-2 flex justify-end">
      <DensityToggle :ctrl="appearance" document-appearance data-test="document-density-toggle" />
    </div>
    <BankTransactionRow layout="mobile" :tx="transaction" :is-double-entry="isDoubleEntry" :fallback-currency="fallbackCurrency"
      :show-account="!inStatement" :show-statement-link="!inStatement" :show-counter-account="isDoubleEntry" :actions="actions"
      @posted="(payload, tx) => emit('posted', payload, tx)" @changed="emit('changed')" />
    <BankMatchModal :actions="actions" :fallback-currency="fallbackCurrency" inline />
    <BankMatchedDocumentPreview :transaction="transaction" />
  </div>
</template>
