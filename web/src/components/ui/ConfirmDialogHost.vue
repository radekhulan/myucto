<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { currentConfirm, registerConfirmHost, settleConfirm } from '@/composables/useConfirmDialog'

/** Vykresluje potvrzení vyžádaná z kódu přes `confirmDialog()` a `promptDialog()`; patří jednou do kořene aplikace a okna. */
const unregister = registerConfirmHost()
const text = ref('')
// Potvrzení vyvolané zkratkou z okna v iframe: fokus přejde do dialogu, Esc a Enter míří na něj.
watch(() => currentConfirm.value?.id, id => {
  text.value = currentConfirm.value?.input?.value ?? ''
  if (id === undefined) return
  void nextTick(() => {
    const target = currentConfirm.value?.input ? '[data-test="confirm-input"]' : '[data-test="confirm-cancel"]'
    const elements = document.querySelectorAll<HTMLElement>(target)
    elements[elements.length - 1]?.focus({ preventScroll: true })
  })
}, { immediate: true })
onBeforeUnmount(() => {
  unregister()
  while (currentConfirm.value) settleConfirm(false)
})
</script>

<template>
  <ConfirmDialog v-if="currentConfirm" :key="currentConfirm.id" :title="currentConfirm.title" :message="currentConfirm.message"
    :confirm-label="currentConfirm.confirmLabel" :cancel-label="currentConfirm.cancelLabel" :variant="currentConfirm.variant ?? 'primary'"
    :confirm-disabled="Boolean(currentConfirm.input) && text.trim() === ''"
    data-test="confirm-dialog-host" @confirm="settleConfirm(true, text)" @cancel="settleConfirm(false)">
    <label v-if="currentConfirm.input" class="mt-4 block text-sm">
      <span class="mb-1 block font-medium text-neutral-700">{{ currentConfirm.input.label }}</span>
      <textarea v-model="text" rows="3" :maxlength="currentConfirm.input.maxLength" class="form-input w-full" data-test="confirm-input" />
    </label>
  </ConfirmDialog>
</template>
