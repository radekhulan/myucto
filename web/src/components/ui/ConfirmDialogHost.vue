<script setup lang="ts">
import { nextTick, onBeforeUnmount, watch } from 'vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { currentConfirm, registerConfirmHost, settleConfirm } from '@/composables/useConfirmDialog'

/** Vykresluje potvrzení vyžádaná z kódu přes `confirmDialog()`; patří jednou do kořene aplikace a okna. */
const unregister = registerConfirmHost()
// Potvrzení vyvolané zkratkou z okna v iframe: fokus přejde do dialogu, Esc a Enter míří na něj.
watch(() => currentConfirm.value?.id, id => {
  if (id === undefined) return
  void nextTick(() => {
    const buttons = document.querySelectorAll<HTMLButtonElement>('[data-test="confirm-cancel"]')
    buttons[buttons.length - 1]?.focus({ preventScroll: true })
  })
})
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
