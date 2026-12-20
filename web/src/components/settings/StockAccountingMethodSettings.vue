<script setup lang="ts">
import { computed, onActivated, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { settingsApi, type AccountingFrameworkHistoryEntry, type StockAccountingMethod, type StockAccountingMethodState } from '@/api/settings'
import { apiErrorCode } from '@/api/errors'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'

const props = defineProps<{
  supplierId: number
  frameworkHistory?: AccountingFrameworkHistoryEntry[]
  canChange: boolean
}>()
const emit = defineEmits<{ loaded: [hasMethodA: boolean] }>()
const { t, te } = useI18n()
const { blockDemoMutation } = useDemoMode()
const controlId = `stock-method-${useId()}`
const periodId = `${controlId}-period`
const state = ref<StockAccountingMethodState | null>(null)
const method = ref<StockAccountingMethod>('B')
const startsOn = ref('')
const error = ref('')
const loading = ref(false)
const saving = ref(false)
const saved = ref(false)
const confirm = ref(false)
let loadId = 0

const today = appIsoDate()
const currentForSelection = computed(() => {
  const history = state.value?.history.filter(row => row.starts_on <= startsOn.value) ?? []
  return history.at(-1)?.method ?? 'B'
})
const canUseA = computed(() => {
  const history = props.frameworkHistory ?? []
  const from = startsOn.value || today
  const nextChange = state.value?.history.find(row => row.starts_on > from)?.starts_on
  const framework = history.filter(row => row.effective_from <= from).at(-1)?.accounting_framework ?? 'cz_500'
  return framework === 'cz_500' && !history.some(row => row.accounting_framework === 'cz_504'
    && row.effective_from > from && (!nextChange || row.effective_from < nextChange))
})
const canEdit = computed(() => props.canChange && state.value?.stock_accounting_enabled === true
  && Boolean(state.value.open_periods.length) && !saving.value && !loading.value)
const canSave = computed(() => canEdit.value && !!startsOn.value && method.value !== currentForSelection.value
  && (method.value === 'B' || canUseA.value))

function apply(result: StockAccountingMethodState, preserveDate = false) {
  state.value = result
  emit('loaded', result.history.some(row => row.method === 'A'))
  if (!preserveDate || !result.open_periods.some(period => period.starts_on === startsOn.value)) {
    startsOn.value = (result.open_periods.find(period => period.starts_on <= today && period.ends_on >= today)
      ?? result.open_periods.find(period => period.starts_on > today) ?? result.open_periods.at(-1))?.starts_on ?? ''
  }
  method.value = currentForSelection.value
}

function message(code: string) {
  const key = `stock.settings.accounting_method.errors.${code}`
  return code && te(key) ? t(key) : t('stock.settings.accounting_method.error')
}

async function load(preserveDate = false) {
  const requestId = ++loadId
  const supplierId = props.supplierId
  loading.value = true
  error.value = ''
  try {
    const result = await settingsApi.getStockAccountingMethod(supplierId)
    if (requestId === loadId && supplierId === props.supplierId && result.supplier_id === supplierId) apply(result, preserveDate)
  } catch (reason) {
    if (requestId === loadId) error.value = message(apiErrorCode(reason))
  } finally {
    if (requestId === loadId) loading.value = false
  }
}

watch(() => props.supplierId, () => {
  state.value = null
  saved.value = false
  confirm.value = false
  void load()
}, { immediate: true })
watch([method, startsOn], () => { saved.value = false })
onActivated(() => { if (!loading.value && !saving.value) void load(true) })

async function save() {
  if (!state.value || !canSave.value || blockDemoMutation()) return
  const supplierId = props.supplierId
  saving.value = true
  error.value = ''
  try {
    const result = await settingsApi.updateStockAccountingMethod(supplierId, startsOn.value, method.value, state.value.revision)
    if (supplierId !== props.supplierId || result.supplier_id !== supplierId) return
    apply(result, true)
    saved.value = true
  } catch (reason) {
    if (supplierId !== props.supplierId) return
    const code = apiErrorCode(reason)
    if (code === 'stock_method_stale') await load(true)
    error.value = message(code)
  } finally {
    saving.value = false
    confirm.value = false
  }
}
</script>

<template>
  <section class="space-y-3 border-t border-neutral-200 pt-3" :aria-labelledby="`${controlId}-title`" data-test="stock-accounting-method">
    <h3 :id="`${controlId}-title`" class="text-sm font-medium text-neutral-800">{{ t('stock.settings.accounting_method.title') }}</h3>
    <p v-if="state" class="text-sm" data-test="stock-method-current">
      {{ t('stock.settings.accounting_method.current', { method: t(`stock.settings.accounting_method.method_${state.method}`) }) }}
    </p>
    <fieldset :disabled="!canEdit" class="grid gap-3 sm:grid-cols-2">
      <legend class="sr-only">{{ t('stock.settings.accounting_method.title') }}</legend>
      <label v-for="option in (['B', 'A'] as const)" :key="option" class="flex items-start gap-2 rounded-md border border-neutral-200 p-3"
        :class="method === option ? 'border-primary-400 bg-primary-50' : ''">
        <input v-model="method" type="radio" :value="option" :disabled="option === 'A' && !canUseA"
          class="mt-0.5 border-neutral-300 text-primary-600" :data-test="`stock-method-${option}`"
          :aria-labelledby="`${controlId}-choice-${option}`" :aria-describedby="`${controlId}-process-${option}`" />
        <span>
          <span :id="`${controlId}-choice-${option}`" class="text-sm font-semibold">{{ t(`stock.settings.accounting_method.choice_${option}`) }}</span>
          <span :id="`${controlId}-process-${option}`" class="mt-1 block text-xs text-neutral-600">{{ t(`stock.settings.accounting_method.process_${option}`) }}</span>
        </span>
      </label>
    </fieldset>
    <p v-if="state && !canUseA" class="text-xs text-neutral-600">{{ t('stock.settings.accounting_method.errors.stock_method_framework_required') }}</p>
    <p v-if="state && !state.stock_accounting_enabled" class="text-xs text-neutral-600">{{ t('stock.settings.accounting_method.errors.stock_method_accounting_required') }}</p>
    <p v-else-if="state && !state.open_periods.length" class="text-xs text-neutral-600">
      {{ t('stock.settings.accounting_method.no_periods') }}
      <RouterLink :to="{ name: 'accounting-periods' }" class="text-primary-700 underline">{{ t('stock.settings.accounting_method.periods_link') }}</RouterLink>
    </p>
    <template v-else-if="state && canChange">
      <div class="flex flex-wrap items-end gap-3">
        <label :for="periodId" class="block text-xs font-medium text-neutral-700">
          {{ t('stock.settings.accounting_method.effective_from') }}
          <select :id="periodId" v-model="startsOn" class="form-select mt-1 block w-full" :disabled="!canEdit" data-test="stock-method-period">
            <option v-for="period in state.open_periods" :key="period.starts_on" :value="period.starts_on">
              {{ formatDate(period.starts_on) }}
            </option>
          </select>
        </label>
        <button type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" :disabled="!canSave" data-test="stock-method-save" @click="confirm = true">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t('stock.settings.accounting_method.save') }}
        </button>
      </div>
      <p class="text-xs text-neutral-500">{{ t('stock.settings.accounting_method.transition') }}</p>
    </template>
    <p v-if="loading" class="text-xs text-neutral-500" role="status">{{ t('stock.settings.accounting_method.loading') }}</p>
    <p v-if="saved" class="text-sm text-success-700" role="status">{{ t('stock.settings.accounting_method.saved') }}</p>
    <p v-if="error" class="text-sm text-danger-700" role="alert">{{ error }}</p>
    <div v-if="state?.history.length" class="space-y-1">
      <h4 class="text-xs font-semibold text-neutral-700">{{ t('stock.settings.accounting_method.history') }}</h4>
      <ul class="space-y-1 text-xs text-neutral-600">
        <li v-for="row in state.history" :key="row.id">
          {{ t(row.starts_on > today ? 'stock.settings.accounting_method.planned' : 'stock.settings.accounting_method.applied', {
            date: formatDate(row.starts_on), method: t(`stock.settings.accounting_method.method_${row.method}`),
          }) }}
        </li>
      </ul>
    </div>
    <p class="text-xs text-neutral-600">
      {{ t('stock.settings.accounting_method.reconciliation') }}
      <RouterLink :to="{ name: 'stock-reports' }" class="text-primary-700 underline">{{ t('stock.settings.accounting_method.reports_link') }}</RouterLink>
    </p>
    <ConfirmDialog v-if="confirm" :title="t('stock.settings.accounting_method.title')"
      :message="t('stock.settings.accounting_method.confirm', { date: formatDate(startsOn), method: t(`stock.settings.accounting_method.method_${method}`) })"
      :confirm-label="t('stock.settings.accounting_method.save')" :busy="saving" @cancel="confirm = false" @confirm="save" />
  </section>
</template>
