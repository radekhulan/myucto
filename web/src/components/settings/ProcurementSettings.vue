<script setup lang="ts">
import { computed, onActivated, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { procurementApi, type ProcurementSettings, type ProcurementSettingsInput } from '@/api/procurement'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { useSupplierStore } from '@/stores/supplier'
import { useDemoMode } from '@/composables/useDemoMode'
import { usePurchaseApprovalCount } from '@/composables/usePurchaseApprovalCount'
import { useToast } from '@/composables/useToast'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'

const emit = defineEmits<{ saved: [value: ProcurementSettings] }>()
const { t } = useI18n()
const supplier = useSupplierStore()
const count = usePurchaseApprovalCount()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const settings = ref<ProcurementSettings | null>(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
let generation = 0
let baseline = ''

const switches = [
  'contracts_enabled', 'short_approval', 'budget_enabled', 'forecast_enabled', 'alerts_enabled', 'ai_enabled',
] as const
const dirty = computed(() => settings.value !== null && JSON.stringify(settings.value) !== baseline)
const fieldClass = 'w-full rounded-md border border-neutral-300 bg-surface px-2 py-2 text-sm sm:max-w-44'

function remember(value: ProcurementSettings) {
  settings.value = value
  baseline = JSON.stringify(value)
}

async function load() {
  const request = ++generation
  settings.value = null
  saving.value = false
  loading.value = true
  error.value = ''
  try {
    const value = await procurementApi.settings()
    if (request === generation) remember(value)
  } catch (reason) {
    if (request === generation) error.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) loading.value = false
  }
}

async function save() {
  if (!settings.value?.can_manage || saving.value || blockDemoMutation()) return
  const { revision, enabled, qty_tolerance, price_tolerance, ...rest } = settings.value
  const payload: ProcurementSettingsInput = {
    revision, enabled, qty_tolerance, price_tolerance,
    contracts_enabled: rest.contracts_enabled, short_approval: rest.short_approval,
    budget_enabled: rest.budget_enabled, forecast_enabled: rest.forecast_enabled,
    alerts_enabled: rest.alerts_enabled, ai_enabled: rest.ai_enabled,
  }
  const request = generation
  saving.value = true
  error.value = ''
  try {
    const value = await procurementApi.saveSettings(payload)
    if (request !== generation) return
    remember(value)
    emit('saved', value)
    toast.success(t('procurement.settings.saved'))
    void count.refresh(true)
  } catch (reason) {
    if (request !== generation) return
    error.value = apiErrorCode(reason) === 'stale_settings'
      ? t('procurement.settings.stale')
      : apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) saving.value = false
  }
}

watch(() => supplier.currentSupplierId, load, { immediate: true })
onActivated(() => {
  if (!loading.value && !saving.value && !dirty.value) void load()
})
</script>

<template>
  <section class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-5" data-test="procurement-settings">
    <h3 class="font-semibold">{{ t('procurement.title') }}</h3>
    <p class="text-sm text-neutral-600">{{ t('procurement.settings.help') }}</p>
    <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
    <form v-else-if="settings" @submit.prevent="save">
      <fieldset :disabled="saving || !settings.can_manage || !settings.managed" class="space-y-3">
        <label class="flex items-start gap-2 text-sm font-medium">
          <input v-model="settings.enabled" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
          {{ t('procurement.settings.enabled') }}
        </label>
        <div v-if="settings.enabled" class="grid gap-3 sm:grid-cols-2">
          <label v-for="name in switches" :key="name" class="flex items-start gap-2 text-sm">
            <input v-model="settings[name]" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
            {{ t(`procurement.settings.${name}`) }}
          </label>
          <label class="grid gap-1 text-sm">
            {{ t('flow_setup.procurement_qty') }}
            <input v-model.number="settings.qty_tolerance" type="number" step="0.01" min="0" max="100" required :class="fieldClass" />
          </label>
          <label class="grid gap-1 text-sm">
            {{ t('flow_setup.procurement_price') }}
            <input v-model.number="settings.price_tolerance" type="number" step="0.01" min="0" max="100" required :class="fieldClass" />
          </label>
        </div>
        <button v-if="settings.can_manage" type="submit" :class="btnFilled('primary')" :disabled="!dirty">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('procurement.settings.save') }}
        </button>
      </fieldset>
    </form>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
    <button v-if="error" type="button" :class="btnOutline('neutral')" @click="load">
      <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
      {{ t('common.refresh') }}
    </button>
  </section>
</template>
