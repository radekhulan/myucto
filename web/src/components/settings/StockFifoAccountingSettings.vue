<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { isAxiosError } from 'axios'
import { apiErrorCode } from '@/api/errors'
import { settingsApi, type StockFifoAccountingPreview, type StockFifoAccountingSetting } from '@/api/settings'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDate, formatMoney, formatNumber } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { appIsoDate, isCalendarIsoDate } from '@/utils/date'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

const props = defineProps<{
  supplierId: number
  effectiveFrom: string | null
  canActivate: boolean
  stockSaved: boolean
  fiscalYearStartMonth?: number
}>()
const emit = defineEmits<{ activated: [setting: StockFifoAccountingSetting] }>()
const { t, te } = useI18n()
const { blockDemoMutation } = useDemoMode()
const toast = useToast()
const dateId = `fifo-accounting-from-${useId()}`
const today = appIsoDate()
const date = ref(suggestedStart())
const preview = ref<StockFifoAccountingPreview | null>(null)
const busy = ref<'preview' | 'activate' | null>(null)
const confirming = ref(false)
const error = ref('')
const activationBlockers = ref<StockFifoAccountingPreview['blockers']>([])
const dateValid = computed(() => isCalendarIsoDate(date.value))
let generation = 0

function suggestedStart(): string {
  const month = String(props.fiscalYearStartMonth ?? 1).padStart(2, '0')
  const year = Number(today.slice(0, 4))
  const currentYearStart = `${year}-${month}-01`
  return currentYearStart >= today ? currentYearStart : `${year + 1}-${month}-01`
}

function invalidatePreview() {
  generation++
  preview.value = null
  confirming.value = false
  error.value = ''
  activationBlockers.value = []
  busy.value = null
}

watch(() => [props.supplierId, props.fiscalYearStartMonth], () => {
  invalidatePreview()
  date.value = suggestedStart()
}, { flush: 'sync' })
watch(date, invalidatePreview, { flush: 'sync' })
onBeforeUnmount(() => { generation++ })

type Blocker = StockFifoAccountingPreview['blockers'][number]

function localizedBlocker(blocker: Blocker): string {
  if (blocker.code === 'period_start_required' && blocker.reason) {
    const key = `stock.settings.fifo_accounting.blockers.period_${blocker.reason}`
    if (te(key)) return t(key, { year: fiscalPeriodLabel(blocker.fiscal_year), date: blocker.starts_on ? formatDate(blocker.starts_on) : '' })
  }
  const key = `stock.settings.fifo_accounting.blockers.${blocker.code}`
  return te(key) ? t(key, { count: blocker.count ?? 0 }) : t('stock.settings.fifo_accounting.blocked_unknown')
}

/** Průchozí cesta k nápravě chybějícího, uzavřeného nebo jinak začínajícího období. */
function periodLink(blocker: Blocker) {
  if (blocker.code !== 'period_start_required' || (blocker.reason !== 'missing' && blocker.reason !== 'closed')) return null
  return { name: 'accounting-periods', query: blocker.fiscal_year ? { fiscal_year: String(blocker.fiscal_year) } : {} }
}

function usePeriodStart(blocker: Blocker) {
  if (blocker.starts_on) date.value = blocker.starts_on
}

function reportError(reason: unknown) {
  const rawCode = apiErrorCode(reason)
  const code = rawCode === 'fifo_accounting_invalid_date' ? 'fifo_invalid_date' : rawCode
  const key = `stock.settings.fifo_accounting.blockers.${code}`
  error.value = code && te(key) ? t(key, { count: 0 }) : t('stock.settings.fifo_accounting.error')
}

async function loadPreview() {
  if (!props.canActivate || !props.stockSaved || props.effectiveFrom || busy.value || !dateValid.value) return
  const request = ++generation
  busy.value = 'preview'
  error.value = ''
  activationBlockers.value = []
  preview.value = null
  try {
    const result = await settingsApi.previewStockFifoAccounting(props.supplierId, date.value)
    if (request !== generation) return
    if (result.stock_fifo_accounting_from) {
      emit('activated', { stock_fifo_accounting_from: result.stock_fifo_accounting_from })
    } else {
      preview.value = result
    }
  } catch (reason) {
    if (request === generation) reportError(reason)
  } finally {
    if (request === generation) busy.value = null
  }
}

function openConfirm() {
  if (!props.canActivate || !props.stockSaved || props.effectiveFrom || busy.value || !preview.value?.can_activate
    || preview.value.effective_from !== date.value || blockDemoMutation()) return
  confirming.value = true
}

async function activate() {
  if (!confirming.value || !props.canActivate || !props.stockSaved || props.effectiveFrom || busy.value
    || !preview.value?.can_activate || preview.value.effective_from !== date.value) return
  const request = ++generation
  busy.value = 'activate'
  error.value = ''
  try {
    const result = await settingsApi.activateStockFifoAccounting(props.supplierId, date.value)
    if (request !== generation) return
    emit('activated', result)
    toast.success(t('common.saved'))
  } catch (reason) {
    if (request === generation) {
      preview.value = null
      if (isAxiosError<{ error?: { blockers?: StockFifoAccountingPreview['blockers'] } }>(reason)) {
        activationBlockers.value = reason.response?.data?.error?.blockers ?? []
      }
      reportError(reason)
    }
  } finally {
    if (request === generation) {
      busy.value = null
      confirming.value = false
    }
  }
}
</script>

<template>
  <div class="space-y-2 border-t border-neutral-200 pt-3" data-test="stock-fifo-accounting">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <h3 class="text-sm font-medium text-neutral-800">{{ t('stock.settings.fifo_accounting.title') }}</h3>
      <span v-if="!effectiveFrom" class="rounded-md bg-neutral-100 px-2.5 py-1 text-xs font-medium text-neutral-700"
        data-test="stock-fifo-accounting-inactive">{{ t('stock.settings.fifo_accounting.inactive') }}</span>
    </div>
    <p class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.hint') }}</p>
    <p v-if="effectiveFrom" class="inline-flex max-w-full items-center gap-1.5 rounded-md bg-primary-50 px-2.5 py-1 text-xs font-medium text-primary-700"
      data-test="stock-fifo-accounting-active">
      <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
      </svg>
      {{ t(effectiveFrom > today ? 'stock.settings.fifo_accounting.planned' : 'stock.settings.fifo_accounting.active', { date: formatDate(effectiveFrom) }) }}
    </p>
    <template v-else-if="canActivate && stockSaved">
      <form class="flex flex-wrap items-end gap-2" @submit.prevent="loadPreview">
        <div class="w-full min-w-0 sm:w-44">
          <label :for="dateId" class="mb-1 block text-xs font-medium text-neutral-700">
            {{ t('stock.settings.fifo_accounting.date') }}
          </label>
          <DateInput v-model="date" :input-id="dateId" :disabled="busy === 'activate' || confirming" required
            :invalid="!dateValid" :aria-describedby="dateValid ? `${dateId}-hint` : `${dateId}-error ${dateId}-hint`"
            data-test="stock-fifo-accounting-date" class="form-input w-full pr-9!" />
        </div>
        <button type="submit" :class="btnOutline('primary')" class="h-10!" :disabled="Boolean(busy) || !dateValid"
          data-test="stock-fifo-accounting-preview">
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" />
          </svg>
          {{ t(busy === 'preview' ? 'stock.settings.fifo_accounting.loading' : 'stock.settings.fifo_accounting.preview') }}
        </button>
      </form>
      <p v-if="!dateValid" :id="`${dateId}-error`" class="text-xs text-danger-700" data-test="stock-fifo-accounting-date-error">
        {{ t('stock.settings.fifo_accounting.blockers.fifo_invalid_date') }}
      </p>
      <p :id="`${dateId}-hint`" class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.date_hint') }}</p>
      <section v-if="preview" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-3" aria-live="polite">
        <h4 class="text-sm font-medium text-neutral-800">{{ t('stock.settings.fifo_accounting.preview_title') }}</h4>
        <dl v-if="preview.opening_value_czk !== null" class="grid grid-cols-1 gap-2 sm:grid-cols-2" data-test="stock-fifo-accounting-summary">
          <div class="min-w-0">
            <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.opening_value') }}</dt>
            <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.opening_value_czk) }}</dd>
          </div>
          <div class="min-w-0">
            <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.opening_items') }}</dt>
            <dd class="text-sm font-medium text-neutral-800">{{ formatNumber(preview.opening_items) }}</dd>
          </div>
        </dl>
        <div v-if="preview.valuation_before_czk != null && preview.valuation_after_czk != null
          && preview.valuation_difference_czk != null && preview.affected_lines != null"
          class="space-y-2 border-t border-neutral-200 pt-2" data-test="stock-fifo-accounting-impact">
          <h5 class="text-xs font-medium text-neutral-700">{{ t('stock.settings.fifo_accounting.impact_title') }}</h5>
          <dl class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <div class="min-w-0">
              <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.valuation_before') }}</dt>
              <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.valuation_before_czk) }}</dd>
            </div>
            <div class="min-w-0">
              <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.valuation_after') }}</dt>
              <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.valuation_after_czk) }}</dd>
            </div>
            <div class="min-w-0">
              <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.valuation_difference') }}</dt>
              <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.valuation_difference_czk) }}</dd>
            </div>
            <div class="min-w-0">
              <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.affected_lines') }}</dt>
              <dd class="text-sm font-medium text-neutral-800">{{ formatNumber(preview.affected_lines) }}</dd>
            </div>
          </dl>
        </div>
        <ul v-if="preview.blockers.length" class="list-disc space-y-1 pl-4 text-xs text-warning-700" data-test="stock-fifo-accounting-blockers">
          <li v-for="blocker in preview.blockers" :key="blocker.code">
            {{ localizedBlocker(blocker) }}
            <RouterLink v-if="periodLink(blocker)" :to="periodLink(blocker)!" class="ml-1 font-medium underline" data-test="stock-fifo-accounting-period-link">
              {{ blocker.reason === 'missing' ? t('stock.settings.fifo_accounting.create_period', { year: fiscalPeriodLabel(blocker.fiscal_year) }) : t('stock.settings.fifo_accounting.open_periods') }}
            </RouterLink>
            <button v-else-if="blocker.code === 'period_start_required' && blocker.reason === 'not_start' && blocker.starts_on" type="button"
              class="ml-1 cursor-pointer font-medium underline" data-test="stock-fifo-accounting-use-start" @click="usePeriodStart(blocker)">
              {{ t('stock.settings.fifo_accounting.use_period_start', { date: formatDate(blocker.starts_on) }) }}
            </button>
          </li>
        </ul>
        <p v-else-if="!preview.can_activate" class="text-xs text-warning-700">{{ t('stock.settings.fifo_accounting.blocked_unknown') }}</p>
        <button v-if="preview.can_activate" type="button" :class="btnOutline('warning')" :disabled="Boolean(busy)"
          data-test="stock-fifo-accounting-activate" @click="openConfirm">
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
          </svg>
          {{ t('stock.settings.fifo_accounting.activate') }}
        </button>
      </section>
    </template>
    <p v-else-if="canActivate && !stockSaved" class="text-xs text-neutral-500">
      {{ t('stock.settings.fifo.save_stock_first') }}
    </p>
    <p v-if="error" role="alert" class="text-xs text-danger-700">{{ error }}</p>
    <ul v-if="activationBlockers.length" class="list-disc space-y-1 pl-4 text-xs text-warning-700"
      data-test="stock-fifo-accounting-activation-blockers" aria-live="polite">
      <li v-for="blocker in activationBlockers" :key="blocker.code">
            {{ localizedBlocker(blocker) }}
            <RouterLink v-if="periodLink(blocker)" :to="periodLink(blocker)!" class="ml-1 font-medium underline" data-test="stock-fifo-accounting-period-link">
              {{ blocker.reason === 'missing' ? t('stock.settings.fifo_accounting.create_period', { year: fiscalPeriodLabel(blocker.fiscal_year) }) : t('stock.settings.fifo_accounting.open_periods') }}
            </RouterLink>
            <button v-else-if="blocker.code === 'period_start_required' && blocker.reason === 'not_start' && blocker.starts_on" type="button"
              class="ml-1 cursor-pointer font-medium underline" data-test="stock-fifo-accounting-use-start" @click="usePeriodStart(blocker)">
              {{ t('stock.settings.fifo_accounting.use_period_start', { date: formatDate(blocker.starts_on) }) }}
            </button>
          </li>
    </ul>
    <ConfirmDialog v-if="confirming" :title="t('stock.settings.fifo_accounting.activate')"
      :message="t('stock.settings.fifo_accounting.confirm', { date: formatDate(date) })"
      :confirm-label="t('stock.settings.fifo_accounting.activate')" :busy="busy === 'activate'" variant="warning"
      @confirm="activate" @cancel="busy !== 'activate' && (confirming = false)">
      <dl v-if="preview && preview.valuation_before_czk != null && preview.valuation_after_czk != null && preview.valuation_difference_czk != null"
        class="mt-3 grid grid-cols-1 gap-2 rounded-md border border-neutral-200 p-3 sm:grid-cols-3" data-test="stock-fifo-accounting-confirm-impact">
        <div class="min-w-0">
          <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.valuation_before') }}</dt>
          <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.valuation_before_czk) }}</dd>
        </div>
        <div class="min-w-0">
          <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.valuation_after') }}</dt>
          <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.valuation_after_czk) }}</dd>
        </div>
        <div class="min-w-0">
          <dt class="text-xs text-neutral-500">{{ t('stock.settings.fifo_accounting.valuation_difference') }}</dt>
          <dd class="break-words text-sm font-medium text-neutral-800">{{ formatMoney(preview.valuation_difference_czk) }}</dd>
        </div>
      </dl>
      <p v-else-if="preview && preview.opening_value_czk !== null" class="mt-3 text-xs text-neutral-600" data-test="stock-fifo-accounting-confirm-opening">
        {{ t('stock.settings.fifo_accounting.confirm_opening', { value: formatMoney(preview.opening_value_czk) }) }}
      </p>
    </ConfirmDialog>
  </div>
</template>
