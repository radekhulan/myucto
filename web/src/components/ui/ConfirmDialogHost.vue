<script setup lang="ts">
import { onBeforeUnmount } from 'vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { currentConfirm, registerConfirmHost, settleConfirm } from '@/composables/useConfirmDialog'

/** Vykresluje potvrzení vyžádaná z kódu přes `confirmDialog()`; patří jednou do kořene aplikace a okna. */
const unregister = registerConfirmHost()
onBeforeUnmount(() => {
  unregister()
  while (currentConfirm.value) settleConfirm(false)
})
</script>

<template>
  <ConfirmDialog v-if="currentConfirm" :key="currentConfirm.id" :title="currentConfirm.title" :message="currentConfirm.message"
    :confirm-label="currentConfirm.confirmLabel" :cancel-label="currentConfirm.cancelLabel" :variant="currentConfirm.variant ?? 'primary'"
    data-test="confirm-dialog-host" @confirm="settleConfirm(true)" @cancel="settleConfirm(false)" />
</template>
