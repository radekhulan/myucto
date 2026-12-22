<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { purchaseIntakeSources, purchaseManagedIntakeApi, type PurchaseIntakeAiSettings } from '@/api/purchaseManagedIntake'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { useSupplierStore } from '@/stores/supplier'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'

const { t } = useI18n()
const supplier = useSupplierStore()
const { blockDemoMutation } = useDemoMode()
const toast = useToast()
const settings = ref<PurchaseIntakeAiSettings | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
let request = 0

async function load() {
  const version = ++request
  settings.value = null
  saving.value = false
  loading.value = true
  error.value = ''
  try {
    const result = await purchaseManagedIntakeApi.getSettings()
    if (version === request) settings.value = result
  } catch (e) {
    if (version === request) error.value = apiErrorMessage(e)
  } finally {
    if (version === request) loading.value = false
  }
}
watch(() => supplier.currentSupplierId, load, { immediate: true })

async function save() {
  const value = settings.value
  if (!value || saving.value || blockDemoMutation()) return
  if (value.monthly_limit !== null && (!Number.isInteger(value.monthly_limit) || value.monthly_limit < 0 || value.monthly_limit > 100000)) {
    error.value = t('flow_setup.intake_ai_invalid_limit')
    return
  }
  const version = request
  saving.value = true
  error.value = ''
  try {
    const result = await purchaseManagedIntakeApi.saveSettings({
      permitted_sources: value.permitted_sources,
      monthly_limit: value.monthly_limit,
    })
    if (version !== request) return
    settings.value = result
    toast.success(t('flow_setup.intake_ai_saved'))
  } catch (e) {
    if (version === request) error.value = apiErrorMessage(e)
  } finally {
    if (version === request) saving.value = false
  }
}
</script>

<template>
  <fieldset class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-5" :disabled="saving">
    <h3 class="font-semibold">{{ t('flow_setup.intake_ai') }}</h3>
    <p class="text-sm text-neutral-600">{{ t('flow_setup.intake_ai_help') }}</p>
    <p v-if="loading" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <div v-if="settings" class="space-y-3">
      <div class="flex flex-wrap gap-x-5 gap-y-2">
        <label v-for="source in purchaseIntakeSources" :key="source" class="inline-flex items-center gap-2 text-sm">
          <input v-model="settings.permitted_sources" type="checkbox" class="rounded border-neutral-300 text-primary-600" :value="source" />
          {{ t(`flow_setup.intake_source_${source}`) }}
        </label>
      </div>
      <label class="grid max-w-xs gap-1 text-sm font-medium text-neutral-700">
        {{ t('flow_setup.intake_ai_monthly_limit') }}
        <input type="number" :value="settings.monthly_limit ?? ''" min="0" max="100000" step="1"
          class="h-9 rounded-md border border-neutral-300 bg-surface px-2"
          @input="settings.monthly_limit = Number.isNaN(($event.target as HTMLInputElement).valueAsNumber) ? null : ($event.target as HTMLInputElement).valueAsNumber" />
      </label>
      <p class="text-sm text-neutral-600">{{ t('flow_setup.intake_ai_usage', { n: settings.attempts }) }}</p>
      <button type="button" :class="btnOutline('primary')" @click="save">
        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
        {{ t('flow_setup.intake_ai_save') }}
      </button>
    </div>
    <button v-else-if="error" type="button" :class="btnOutline('neutral')" @click="load">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
      {{ t('common.refresh') }}
    </button>
  </fieldset>
</template>
