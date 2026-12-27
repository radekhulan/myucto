<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { cashApi, type CashRegister } from '@/api/cash'
import { cashIntakeApi, type CashIntakeSettings } from '@/api/cashIntake'
import { apiErrorMessage } from '@/api/errors'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'

const props = defineProps<{ supplierId: number }>()
const { t } = useI18n()
const auth = useAuthStore()
const suppliers = useSupplierStore()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const settings = ref<CashIntakeSettings>()
const registers = ref<CashRegister[]>([])
const error = ref('')
const busy = ref(false)
const options = ['settle_invoices', 'suggest_accounts', 'suggest_dimensions'] as const
const canAutomate = computed(() => settings.value?.mode === 'auto'
  && registers.value.some(reg => reg.id === settings.value?.cash_register_id))
let alive = true
function current() { return alive && suppliers.currentSupplierId === props.supplierId }
onBeforeUnmount(() => { alive = false })

async function load() {
  error.value = ''
  busy.value = true
  try {
    const [value, list] = await Promise.all([cashIntakeApi.settings(), auth.canRead('cash') ? cashApi.listRegisters() : []])
    if (!current()) return
    registers.value = list.filter(reg => reg.is_active && reg.currency_code === 'CZK')
    settings.value = value
  } catch (e) {
    if (current()) error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}
onMounted(load)

async function save() {
  if (!settings.value || busy.value || !current() || blockDemoMutation()) return
  error.value = ''
  busy.value = true
  try {
    const updated = await cashIntakeApi.save({ ...settings.value })
    if (!current()) return
    settings.value = updated
    toast.success(t('cash_intake.saved'))
  } catch (e) {
    if (current()) error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="space-y-4 rounded-lg border border-neutral-200 bg-surface p-5 shadow-sm">
    <h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('cash_intake.title') }}</h2>
    <p class="text-sm text-neutral-600">{{ t('cash_intake.settings_intro') }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-600">{{ error }}</p>
    <button v-if="error && !settings" :class="btnOutline('neutral')" type="button" @click="load">{{ t('cash_intake.retry') }}</button>
    <p v-if="busy && !settings" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <fieldset v-if="settings" :disabled="busy" class="space-y-4 text-sm">
      <div class="grid max-w-4xl gap-3 md:grid-cols-2">
        <label :class="formLabel">{{ t('cash_intake.mode') }}
          <select v-model="settings.mode" :class="formInput">
            <option v-for="mode in ['invoice', 'receipt', 'auto']" :key="mode" :value="mode">{{ t('cash_intake.mode_' + mode) }}</option>
          </select>
        </label>
        <label :class="formLabel">{{ t('cash_intake.default_register') }}
          <select v-model="settings.cash_register_id" :class="formInput" :disabled="!auth.canRead('cash')">
            <option :value="null">{{ t('cash_intake.ask') }}</option>
            <option v-for="reg in registers" :key="reg.id" :value="reg.id">{{ reg.name }} ({{ reg.account_code }})</option>
          </select>
        </label>
      </div>
      <p v-if="!registers.length" class="text-xs text-warning-700">{{ t('cash_intake.no_register') }}</p>
      <label v-for="key in options" :key="key" class="flex items-start gap-2">
        <input v-model="settings[key]" type="checkbox" class="mt-0.5 h-4 w-4 accent-primary-600" />
        {{ t('cash_intake.' + key) }}
      </label>
      <label v-if="auth.hasCommercialFeatures || settings.auto_issue" class="flex items-start gap-2 border-t border-neutral-200 pt-4">
        <input v-model="settings.auto_issue" type="checkbox" class="mt-0.5 h-4 w-4 accent-primary-600"
          :disabled="!canAutomate && !settings.auto_issue" />
        <span>{{ t('cash_intake.auto_issue') }}
          <span class="mt-1 block text-xs text-neutral-500">{{ t('cash_intake.auto_hint') }}</span>
        </span>
      </label>
      <button type="button" :class="btnFilled('primary')" :disabled="busy || (settings.auto_issue && !canAutomate)" @click="save">
        {{ t('cash_intake.save') }}
      </button>
    </fieldset>
  </section>
</template>
