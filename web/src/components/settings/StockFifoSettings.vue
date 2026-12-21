<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { settingsApi, type StockFifoOpeningBasis, type StockFifoSetting } from '@/api/settings'
import { useDemoMode } from '@/composables/useDemoMode'
import { useToast } from '@/composables/useToast'
import { formatDate } from '@/composables/useFormat'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { appIsoDate, isCalendarIsoDate } from '@/utils/date'

const props = defineProps<{
  supplierId: number
  effectiveFrom: string | null
  savedOpeningBasis: StockFifoOpeningBasis | null
  canActivate: boolean
  stockSaved: boolean
}>()
const emit = defineEmits<{ activated: [setting: StockFifoSetting] }>()
const { t } = useI18n()
const { blockDemoMutation } = useDemoMode()
const toast = useToast()
const dateId = `fifo-from-${useId()}`
const openingId = `fifo-opening-${useId()}`
const today = ref(appIsoDate())
const date = ref(today.value)
const openingBasis = ref<StockFifoOpeningBasis>('book')
const confirmation = ref<{ date: string; basis: StockFifoOpeningBasis } | null>(null)
const busy = ref(false)
const error = ref('')
const dateValid = computed(() => isCalendarIsoDate(date.value) && date.value >= today.value)

watch(() => props.supplierId, () => {
  today.value = appIsoDate()
  date.value = today.value
  openingBasis.value = 'book'
  confirmation.value = null
  error.value = ''
})
onBeforeUnmount(() => { confirmation.value = null })

function openConfirm() {
  if (!props.canActivate || !props.stockSaved || props.effectiveFrom || busy.value || blockDemoMutation()) return
  today.value = appIsoDate()
  if (!dateValid.value) {
    error.value = t('stock.settings.fifo.errors.fifo_invalid_date')
    return
  }
  error.value = ''
  confirmation.value = { date: date.value, basis: openingBasis.value }
}

async function activate() {
  const activation = confirmation.value
  if (!activation || !props.canActivate || !props.stockSaved || props.effectiveFrom || busy.value) return
  const supplierId = props.supplierId
  busy.value = true
  try {
    const updated = await settingsApi.activateStockFifo(supplierId, activation.date, activation.basis)
    if (supplierId !== props.supplierId || confirmation.value !== activation) return
    emit('activated', updated)
    toast.success(t('common.saved'))
  } catch (e: any) {
    if (supplierId !== props.supplierId || confirmation.value !== activation) return
    const code = e?.response?.data?.error?.code
    const codes = ['fifo_invalid_date', 'fifo_invalid_opening_basis', 'fifo_already_configured', 'fifo_existing_movements',
      'fifo_history_import_active', 'stock_disabled', 'supplier_context_changed']
    error.value = codes.includes(code)
      ? t(`stock.settings.fifo.errors.${code}`)
      : t('stock.settings.fifo.error')
  } finally {
    busy.value = false
    confirmation.value = null
  }
}
</script>

<template>
  <div class="space-y-2 border-t border-neutral-200 pt-3" data-test="stock-fifo-settings">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <h3 class="text-sm font-medium text-neutral-800">{{ t('stock.settings.fifo.title') }}</h3>
      <span v-if="!effectiveFrom" class="rounded-md bg-neutral-100 px-2.5 py-1 text-xs font-medium text-neutral-700"
        data-test="stock-fifo-inactive">{{ t('stock.settings.fifo.inactive') }}</span>
    </div>
    <p class="text-xs text-neutral-500">{{ t('stock.settings.fifo.hint') }}</p>
    <div v-if="effectiveFrom" class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <p class="inline-flex items-center gap-1.5 rounded-md bg-primary-50 px-2.5 py-1 text-xs font-medium text-primary-700"
        data-test="stock-fifo-active">
        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
        </svg>
        {{ t(effectiveFrom > today ? 'stock.settings.fifo.planned' : 'stock.settings.fifo.active', { date: formatDate(effectiveFrom) }) }}
      </p>
      <p class="text-xs text-neutral-500" data-test="stock-fifo-saved-basis">
        {{ t(`stock.settings.fifo.opening_options.${savedOpeningBasis ?? 'book'}`) }}
      </p>
    </div>
    <template v-else-if="canActivate && stockSaved">
      <form class="flex flex-wrap items-end gap-2" @submit.prevent="openConfirm">
        <div class="w-full min-w-0 sm:w-44">
          <label :for="dateId" class="mb-1 block text-xs font-medium text-neutral-700">
            {{ t('stock.settings.fifo.date') }}
          </label>
          <DateInput v-model="date" :input-id="dateId" :min="today" required :invalid="!dateValid"
            :aria-describedby="dateValid ? undefined : `${dateId}-error`" data-test="stock-fifo-date" class="form-input w-full pr-9!" />
        </div>
        <div class="w-full min-w-0 sm:w-68">
          <label :for="openingId" class="mb-1 block text-xs font-medium text-neutral-700">
            {{ t('stock.settings.fifo.opening_label') }}
          </label>
          <select :id="openingId" v-model="openingBasis" class="form-select w-full" :aria-describedby="`${openingId}-hint`"
            data-test="stock-fifo-opening-basis">
            <option value="book">{{ t('stock.settings.fifo.opening_options.book') }}</option>
            <option value="history">{{ t('stock.settings.fifo.opening_options.history') }}</option>
          </select>
        </div>
        <button type="submit" :class="btnOutline('primary')" class="h-10!" :disabled="busy || !dateValid" data-test="stock-fifo-enable">
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
          </svg>
          {{ t('stock.settings.fifo.enable') }}
        </button>
      </form>
      <p v-if="!dateValid" :id="`${dateId}-error`" class="text-xs text-danger-700" data-test="stock-fifo-date-error">
        {{ t('stock.settings.fifo.errors.fifo_invalid_date') }}
      </p>
      <p :id="`${openingId}-hint`" class="text-xs text-neutral-500">{{ t(`stock.settings.fifo.opening_hints.${openingBasis}`) }}</p>
    </template>
    <p v-else-if="canActivate && !stockSaved" class="text-xs text-neutral-500">
      {{ t('stock.settings.fifo.save_stock_first') }}
    </p>
    <p v-if="error" role="alert" class="text-xs text-danger-700" data-test="stock-fifo-error">{{ error }}</p>

    <ConfirmDialog v-if="confirmation"
      :title="t('stock.settings.fifo.enable')"
      :message="t('stock.settings.fifo.confirm', { date: formatDate(confirmation.date), basis: t(`stock.settings.fifo.opening_options.${confirmation.basis}`) })"
      :confirm-label="t('stock.settings.fifo.enable')" :busy="busy" @confirm="activate"
      @cancel="!busy && (confirmation = null)" />
  </div>
</template>
