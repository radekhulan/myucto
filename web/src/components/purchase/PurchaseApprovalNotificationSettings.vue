<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnOutlineSm } from '@/components/ui/buttonStyles'
import { usePurchaseApprovalNotificationPreference } from '@/composables/usePurchaseApprovalNotificationPreference'
import { purchaseApprovalNotificationPermission, requestPurchaseApprovalNotificationPermission } from '@/utils/purchaseApprovalNotifications'

const props = defineProps<{ managed: boolean }>()
const { t } = useI18n()
const { enabled, scope, setEnabled } = usePurchaseApprovalNotificationPreference(() => props.managed)
const permission = ref(purchaseApprovalNotificationPermission())
const saving = ref(false)
const storageError = ref(false)

function refreshPermission() { permission.value = purchaseApprovalNotificationPermission() }

async function enable() {
  storageError.value = !setEnabled(true)
  if (storageError.value) return
  saving.value = true
  try { await requestPurchaseApprovalNotificationPermission() } catch { /* Upozornění uvnitř aplikace zůstane použitelné. */ }
  finally { refreshPermission(); saving.value = false }
}

function disable() { storageError.value = !setEnabled(false) }

onMounted(() => window.addEventListener('focus', refreshPermission))
onUnmounted(() => window.removeEventListener('focus', refreshPermission))
</script>

<template>
  <section v-if="scope" class="mt-4 rounded-lg border border-neutral-200 bg-surface px-3 py-2.5 text-sm space-y-1.5">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="font-medium">{{ t('flow_notifications.title') }}</p>
      <button v-if="enabled" type="button" :class="btnOutlineSm()" :disabled="saving" @click="disable">{{ t('flow_notifications.disable') }}</button>
      <button v-else type="button" :class="btnOutlineSm('primary')" @click="enable">{{ t('flow_notifications.enable') }}</button>
    </div>
    <p class="text-neutral-600">{{ t('flow_notifications.scope') }}</p>
    <p v-if="enabled" aria-live="polite" class="text-neutral-600">
      {{ t(permission === 'granted' ? 'flow_notifications.accepted' : 'flow_notifications.in_app') }}
    </p>
    <p v-if="storageError" role="alert" class="text-danger-600">{{ t('flow_notifications.storage_error') }}</p>
  </section>
</template>
