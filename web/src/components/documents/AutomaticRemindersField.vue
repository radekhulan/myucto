<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

const props = defineProps<{ context: 'client' | 'invoice'; clientDisabled?: boolean }>()
const enabled = defineModel<boolean>({ required: true })
const auth = useAuthStore()
const supplierStore = useSupplierStore()
const { t } = useI18n()

const companyDisabled = computed(() => supplierStore.currentSupplier?.auto_send_reminders === false)
/** Na faktuře nemá přepínač účinek, dokud upomínky vypíná firma nebo klient. U klienta jde o volbu předem. */
const editable = computed(() => props.context === 'client' || (!companyDisabled.value && !props.clientDisabled))
/** Zapnuté upomínky se nevysvětlují, text patří jen stavu, kdy se neposílají. */
const note = computed(() => {
  if (companyDisabled.value) return t('settings.reminders_disabled_for_company')
  if (props.clientDisabled) return t('invoice.reminders_disabled_for_client')
  if (enabled.value) return ''
  return props.context === 'client' ? t('client.auto_send_reminders_hint') : t('invoice.auto_send_reminders_hint')
})
</script>

<template>
  <div>
    <label v-if="editable" class="flex items-center gap-2 text-sm" :class="{ 'text-neutral-700': context === 'invoice' }">
      <input v-model="enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
      <span>{{ context === 'client' ? t('client.auto_send_reminders') : t('invoice.auto_send_reminders') }}</span>
    </label>
    <p v-if="note" class="text-xs text-neutral-500" :class="{ 'mt-1 ml-6': editable }" data-test="reminders-note">
      {{ note }}
      <!-- Nové okno, ať se neztratí rozepsaný formulář. -->
      <RouterLink v-if="companyDisabled && auth.canWrite('settings.company.write')" to="/admin/settings" target="_blank" class="whitespace-nowrap text-primary-600 hover:underline">{{ t('settings.reminders_company_settings') }}</RouterLink>
    </p>
  </div>
</template>
