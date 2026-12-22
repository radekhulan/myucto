<script setup lang="ts">
import { computed, defineAsyncComponent, onActivated, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { settingsApi, type AccountingFrameworkHistoryEntry, type StockAccountingMethod, type StockAccountingMethodState, type StockFeatures, type StockTransition } from '@/api/settings'
import { apiErrorCode } from '@/api/errors'
import LocalTabs from '@/components/ui/LocalTabs.vue'
import ToggleSwitch from '@/components/ui/ToggleSwitch.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'

const StockDirectConsumptionSettings = defineAsyncComponent(() => import('@/components/settings/StockDirectConsumptionSettings.vue'))
const StockAnalyticsSettings = defineAsyncComponent(() => import('@/components/stock/StockAnalyticsSettings.vue'))
const props = defineProps<{
  supplierId: number
  stockSaved: boolean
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
const inspecting = ref(false)
const preview = ref<StockTransition>()
const decision = ref('')
const defaults: StockFeatures = { analytics: false, settlements: false, tax: false, fulfillment: false, integrations: false, consumption: false }
const features = ref({ ...defaults })
const section = ref<'analytics' | 'consumption'>('analytics')
const sections = computed(() => [
  ...(features.value.analytics && state.value?.features?.analytics
    ? [{ key: 'analytics' as const, label: t('stock.analytics.title'), icon: 'book' as const }] : []),
  ...(features.value.consumption && state.value?.features?.consumption
    ? [{ key: 'consumption' as const, label: t('stock.settings.accounting_method.option_consumption'), icon: 'box' as const }] : []),
])
watch(sections, current => {
  if (current.length && !current.some(row => row.key === section.value)) section.value = current[0]!.key
})
const featureKeys = Object.keys(defaults) as (keyof StockFeatures)[]
const featuresForSelection = computed(() => ({
  ...defaults,
  ...state.value?.features,
  tax: state.value?.open_periods.find(period => period.starts_on === startsOn.value)?.tax ?? state.value?.features?.tax ?? false,
}))
const featureChanges = computed(() => featureKeys.some(key => features.value[key] !== featuresForSelection.value[key]))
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
  && Boolean(state.value.open_periods.length) && !saving.value && !loading.value && !inspecting.value)
const changed = computed(() => method.value !== currentForSelection.value)
const canSave = computed(() => canEdit.value && !!startsOn.value && (method.value === 'B' || canUseA.value)
  && (changed.value ? preview.value?.blocked === false : method.value === 'A' && featureChanges.value))

async function inspect() {
  const request = ++loadId
  inspecting.value = true
  preview.value = undefined
  error.value = ''
  try {
    const result = await settingsApi.previewStockAccountingMethod(props.supplierId, startsOn.value, method.value)
    if (request === loadId && props.supplierId === result.supplier_id && method.value === result.method
      && startsOn.value === result.starts_on) preview.value = result
  } catch (reason) {
    if (request === loadId) error.value = message(apiErrorCode(reason))
  } finally {
    inspecting.value = false
  }
}

function apply(result: StockAccountingMethodState, preserveDate = false) {
  state.value = result
  decision.value = ''
  preview.value = undefined
  emit('loaded', result.history.some(row => row.method === 'A'))
  if (!preserveDate || !result.open_periods.some(period => period.starts_on === startsOn.value)) {
    startsOn.value = (result.open_periods.find(period => period.starts_on <= today && period.ends_on >= today)
      ?? result.open_periods.find(period => period.starts_on > today) ?? result.open_periods.at(-1))?.starts_on ?? ''
  }
  features.value = { ...featuresForSelection.value }
  method.value = currentForSelection.value
}

function message(code: string) {
  const key = `stock.settings.accounting_method.errors.${code}`
  return code && te(key) ? t(key) : t('stock.settings.accounting_method.error')
}

async function load(preserveDate = false) {
  const requestId = ++loadId
  if (!props.stockSaved) return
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

watch([() => props.supplierId, () => props.stockSaved], () => {
  state.value = null
  method.value = 'B'
  loading.value = false
  error.value = ''
  saved.value = false
  confirm.value = false
  void load()
}, { immediate: true })
watch(startsOn, () => {
  method.value = currentForSelection.value
  features.value = { ...featuresForSelection.value }
  decision.value = ''
})
watch([method, startsOn], () => { saved.value = false; error.value = ''; preview.value = undefined; confirm.value = false })
onActivated(() => { if (!loading.value && !saving.value) void load(true) })

async function save() {
  if (!state.value || !canSave.value || blockDemoMutation()) return
  const supplierId = props.supplierId
  saving.value = true
  error.value = ''
  try {
    const result = await settingsApi.updateStockAccountingMethod(supplierId, startsOn.value, method.value, state.value.revision,
      method.value === 'A' ? features.value : featuresForSelection.value, decision.value, preview.value?.hash)
    if (supplierId !== props.supplierId || result.supplier_id !== supplierId) return
    apply(result, true)
    saved.value = true
  } catch (reason) {
    if (supplierId !== props.supplierId) return
    const code = apiErrorCode(reason)
    if (changed.value) preview.value = undefined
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
    <p v-if="!stockSaved" class="text-xs text-neutral-500">{{ t('stock.settings.fifo.save_stock_first') }}</p>
    <p v-else-if="state" class="text-sm" data-test="stock-method-current">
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
        <button v-if="changed" type="button" :class="btnOutline('primary')" :disabled="!canEdit" data-test="stock-method-preview" @click="inspect">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
          {{ t('stock.settings.accounting_method.inspect') }}
        </button>
      </div>
      <p class="text-xs text-neutral-500">{{ t('stock.settings.accounting_method.transition') }}</p>
      <div v-if="method === 'A' && canUseA" class="space-y-2" data-test="stock-a-features">
        <h4 class="text-sm font-semibold">{{ t('stock.settings.accounting_method.options') }}</h4>
        <div v-for="key in featureKeys" :key="key" class="flex items-start gap-3 text-sm">
          <ToggleSwitch v-model="features[key]" :disabled="!canEdit" :label="t(`stock.settings.accounting_method.option_${key}`)" :data-test="`stock-feature-${key}`" />
          <div>
            <span>{{ t(`stock.settings.accounting_method.option_${key}`) }}</span>
            <p v-if="key === 'tax'" class="text-xs text-neutral-500">{{ t('stock.settings.accounting_method.option_tax_effective') }}</p>
          </div>
        </div>
      </div>
      <div v-if="preview && changed" class="space-y-2 rounded-md border border-neutral-200 p-3 text-sm" data-test="stock-transition">
        <h4 class="font-semibold">{{ t('stock.settings.accounting_method.balances', { date: formatDate(preview.as_of), cards: preview.cards, warehouses: preview.warehouses, valuation: preview.fifo ? 'FIFO' : t('stock.settings.accounting_method.average') }) }}</h4>
        <p v-if="preview.provisional" class="text-warning-800">{{ t('stock.settings.accounting_method.provisional') }}</p>
        <div class="overflow-x-auto">
          <table class="w-full text-right tabular-nums whitespace-nowrap text-xs">
            <thead><tr><th v-for="field in ['account', 'stock', 'book', 'difference']" :key="field" class="px-2 py-1 first:text-left">{{ t(`stock.settings.accounting_method.${field}`) }}</th></tr></thead>
            <tbody><tr v-for="row in preview.rows" :key="row.kind" class="border-t border-neutral-100">
              <th class="px-2 py-1 text-left">{{ row.account }}</th><td class="px-2">{{ formatMoney(row.stock) }}</td>
              <td class="px-2">{{ formatMoney(row.book) }}</td><td class="px-2" :class="{ 'font-semibold': row.difference }">{{ formatMoney(row.difference) }}</td>
            </tr></tbody>
          </table>
        </div>
        <ul v-if="Object.keys(preview.accounts).length" class="flex flex-wrap gap-3 text-xs">
          <li v-for="(balance, account) in preview.accounts" :key="account">{{ account }} · {{ formatMoney(balance) }}</li>
        </ul>
        <p v-if="preview.blocked" role="alert" class="text-danger-700">{{ t('stock.settings.accounting_method.blocked', { count: formatNumber(preview.invalid_positions) }) }}</p>
        <label v-else class="block text-xs">{{ t('stock.settings.accounting_method.decision') }}
          <textarea v-model.trim="decision" class="form-input mt-1 w-full" rows="2" maxlength="500" :disabled="!canEdit"></textarea>
        </label>
      </div>
      <div>
        <button type="button" :class="[btnOutline('primary'), 'whitespace-nowrap']" :disabled="!canSave" data-test="stock-method-save" @click="confirm = true">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
          {{ t('stock.settings.accounting_method.save') }}
        </button>
      </div>
      <LocalTabs v-if="method === 'A' && !changed && sections.length" v-model="section" :items="sections" :label="t('stock.settings.accounting_method.options')">
        <StockAnalyticsSettings v-if="section === 'analytics'" :key="supplierId" />
        <StockDirectConsumptionSettings v-else :key="supplierId" />
      </LocalTabs>
    </template>
    <p v-if="loading || inspecting" class="text-xs text-neutral-500" role="status">{{ t('stock.settings.accounting_method.loading') }}</p>
    <p v-if="saved" class="text-sm text-success-700" role="status">{{ t('stock.settings.accounting_method.saved') }}</p>
    <p v-if="error" class="text-sm text-danger-700" role="alert">{{ error }}</p>
    <div v-if="state?.history.length" class="space-y-1">
      <h4 class="text-xs font-semibold text-neutral-700">{{ t('stock.settings.accounting_method.history') }}</h4>
      <ul class="space-y-1 text-xs text-neutral-600">
        <li v-for="row in state.history" :key="row.id">
          {{ t(row.starts_on > today ? 'stock.settings.accounting_method.planned' : 'stock.settings.accounting_method.applied', {
            date: formatDate(row.starts_on), method: t(`stock.settings.accounting_method.method_${row.method}`),
          }) }} <span v-if="row.decision_note" class="break-words">{{ row.decision_note }}</span>
        </li>
      </ul>
    </div>
    <p v-if="state?.history.some(row => row.method === 'A')" class="text-xs text-neutral-600">
      {{ t('stock.settings.accounting_method.reconciliation') }}
      <RouterLink :to="{ name: 'stock-reports' }" class="text-primary-700 underline">{{ t('stock.settings.accounting_method.reports_link') }}</RouterLink>
    </p>
    <ConfirmDialog v-if="confirm" :title="t('stock.settings.accounting_method.title')"
      :message="!changed ? t('stock.settings.accounting_method.confirm_options') : t('stock.settings.accounting_method.confirm', { date: formatDate(startsOn), method: t(`stock.settings.accounting_method.method_${method}`) })"
      :confirm-label="t('stock.settings.accounting_method.save')" :busy="saving" @cancel="confirm = false" @confirm="save" />
  </section>
</template>
