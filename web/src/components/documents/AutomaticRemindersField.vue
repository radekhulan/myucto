<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useSupplierStore } from '@/stores/supplier'

defineProps<{ context: 'client' | 'invoice'; clientDisabled?: boolean }>()
const enabled = defineModel<boolean>({ required: true })
const supplierStore = useSupplierStore()
const { t } = useI18n()
</script>

<template>
  <div>
    <template v-if="context === 'client' || (supplierStore.currentSupplier?.auto_send_reminders !== false && !clientDisabled)">
      <label class="flex items-center gap-2 text-sm" :class="{ 'text-neutral-700': context === 'invoice' }">
        <input v-model="enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
        <span>{{ context === 'client' ? t('client.auto_send_reminders') : t('invoice.auto_send_reminders') }}</span>
      </label>
    </template>
    <p v-if="supplierStore.currentSupplier?.auto_send_reminders === false" class="text-xs text-warning-700" :class="{ 'mt-1 ml-6': context === 'client' }">
      {{ t('settings.reminders_disabled_for_company') }}
    </p>
    <p v-else-if="clientDisabled" class="text-xs text-warning-700">{{ t('invoice.reminders_disabled_for_client') }}</p>
    <p v-else class="text-xs text-neutral-500 mt-1 ml-6" :class="{ 'max-md:hidden': context === 'invoice' }">
      {{ context === 'client' ? t('client.auto_send_reminders_hint') : t('invoice.auto_send_reminders_hint') }}
    </p>
  </div>
</template>
