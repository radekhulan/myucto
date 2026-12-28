<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { averageEmployeesApi, type AverageEmployees } from '@/api/closing'
import { useToast } from '@/composables/useToast'
import { formatDate, formatMonth, formatNumber, formatPeriodNumeric } from '@/composables/useFormat'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

/*
 * Průměrný přepočtený počet zaměstnanců za účetní období (AverageEmployeesAction):
 * uložený údaj období, odkud se údaj bere a návrh ze mzdové evidence s rozpisem.
 * Žije v dialogu „Nastavení uzávěrky a výkazů" (Periods.vue).
 */
const props = defineProps<{
  periods: Array<{ id: number; fiscal_year: number; starts_on: string; ends_on: string }>
  initialPeriodId?: number | null
  canWrite: boolean
}>()

const { t } = useI18n()
const toast = useToast()

const periodId = ref<number | null>(null)
const data = ref<AverageEmployees | null>(null)
const loading = ref(false)
const saving = ref(false)
const input = ref<string>('')
const showBreakdown = ref(false)

const sortedPeriods = computed(() => [...props.periods].sort((a, b) => b.starts_on.localeCompare(a.starts_on)))

watch(() => [props.periods, props.initialPeriodId] as const, () => {
  if (periodId.value !== null && props.periods.some(p => p.id === periodId.value)) return
  const wanted = props.initialPeriodId && props.periods.some(p => p.id === props.initialPeriodId)
    ? props.initialPeriodId
    : sortedPeriods.value[0]?.id ?? null
  periodId.value = wanted
}, { immediate: true })

watch(periodId, () => { void load() }, { immediate: true })

async function load() {
  data.value = null
  showBreakdown.value = false
  if (periodId.value === null) return
  loading.value = true
  try {
    apply(await averageEmployeesApi.get(periodId.value))
  } catch {
    toast.error(t('common.error'))
  } finally {
    loading.value = false
  }
}

function apply(result: AverageEmployees) {
  data.value = result
  input.value = result.period_value === null ? '' : String(result.period_value)
}

function num(value: number, digits = 1): string {
  return formatNumber(value, { minimumFractionDigits: 0, maximumFractionDigits: digits })
}

async function save(value: number | null) {
  if (periodId.value === null) return
  saving.value = true
  try {
    apply(await averageEmployeesApi.update(periodId.value, value))
    toast.success(t('common.saved'))
  } catch {
    toast.error(t('accounting.closing.settings.avg_employees_period.invalid'))
  } finally {
    saving.value = false
  }
}

function saveInput() {
  const raw = input.value.trim().replace(',', '.')
  if (raw === '') return save(null)
  const value = Number(raw)
  if (!Number.isFinite(value) || value < 0) {
    toast.error(t('accounting.closing.settings.avg_employees_period.invalid'))
    return
  }
  return save(value)
}

const suggestion = computed(() => data.value?.suggestion ?? null)
const canUseSuggestion = computed(() => props.canWrite && suggestion.value !== null
  && (data.value?.period_value === null || Math.abs((data.value?.period_value ?? 0) - suggestion.value.value) >= 0.05))

function monthLabel(month: string): string {
  return formatMonth(month)
}

function monthSource(row: { source: string; reference_month: string | null }): string {
  return t(`accounting.closing.settings.avg_employees_period.month_source.${row.source}`, {
    month: row.reference_month ? formatPeriodNumeric(row.reference_month) : '',
  })
}
</script>

<template>
  <div class="rounded-md border border-neutral-200 p-3 space-y-2" data-test="average-employees-panel">
    <div>
      <span class="font-medium text-sm">{{ t('accounting.closing.settings.avg_employees_period.title') }}</span>
      <span class="block text-xs text-neutral-500 mt-0.5">{{ t('accounting.closing.settings.avg_employees_period.hint') }}</span>
    </div>
    <div class="flex flex-wrap items-end gap-2">
      <label class="text-sm">
        <span class="block text-xs text-neutral-500">{{ t('accounting.closing.settings.avg_employees_period.period') }}</span>
        <select v-model="periodId" class="h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface" data-test="average-employees-period">
          <option v-for="p in sortedPeriods" :key="p.id" :value="p.id">
            {{ fiscalPeriodLabel(p.fiscal_year) }} ({{ formatDate(p.starts_on) }} – {{ formatDate(p.ends_on) }})
          </option>
        </select>
      </label>
      <label class="text-sm">
        <span class="block text-xs text-neutral-500">{{ t('accounting.closing.settings.avg_employees_period.value') }}</span>
        <input v-model="input" type="text" inputmode="decimal" :disabled="!canWrite || loading"
          :placeholder="t('accounting.closing.settings.avg_employees_period.placeholder')"
          class="w-28 h-9 px-2 border border-neutral-300 rounded-md text-sm text-right" data-test="average-employees-input" />
      </label>
      <button v-if="canWrite" type="button" :disabled="saving || loading || periodId === null" @click="saveInput"
        :class="btnOutline('primary')" class="whitespace-nowrap" data-test="average-employees-save">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ t('accounting.closing.settings.avg_employees_period.save') }}
      </button>
    </div>

    <div v-if="loading" class="text-xs text-neutral-500">{{ t('common.loading') }}</div>
    <template v-else-if="data">
      <p class="text-xs text-neutral-600" data-test="average-employees-used">
        {{ t('accounting.closing.settings.avg_employees_period.used', {
          value: data.value === null ? '–' : num(data.value),
          source: t(`accounting.closing.settings.avg_employees_period.source.${data.source}`),
        }) }}
      </p>
      <p v-if="data.warning" class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-xs text-warning-700" data-test="average-employees-warning">
        {{ data.source === 'payroll'
          ? t('accounting.closing.settings.avg_employees_period.warning_unconfirmed')
          : t('accounting.closing.settings.avg_employees_period.warning_mismatch') }}
      </p>

      <div v-if="suggestion" class="rounded-md bg-neutral-50 px-3 py-2 text-sm space-y-2" data-test="average-employees-suggestion">
        <div class="flex flex-wrap items-center gap-2">
          <span>{{ t('accounting.closing.settings.avg_employees_period.suggestion', { value: num(suggestion.value), rounded: suggestion.rounded }) }}</span>
          <button v-if="canUseSuggestion" type="button" :disabled="saving" @click="save(suggestion.value)"
            :class="btnFilled('primary')" class="whitespace-nowrap" data-test="average-employees-use">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
            {{ t('accounting.closing.settings.avg_employees_period.use_suggestion') }}
          </button>
          <button type="button" @click="showBreakdown = !showBreakdown" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="average-employees-breakdown-toggle">
            {{ showBreakdown ? t('accounting.closing.settings.avg_employees_period.breakdown_hide') : t('accounting.closing.settings.avg_employees_period.breakdown_show') }}
          </button>
        </div>
        <div v-if="showBreakdown" class="space-y-3" data-test="average-employees-breakdown">
          <div class="overflow-x-auto">
            <table class="w-full text-xs">
              <thead class="text-neutral-500 text-left">
                <tr>
                  <th class="py-1 pr-2 font-medium">{{ t('accounting.closing.settings.avg_employees_period.month') }}</th>
                  <th class="py-1 pr-2 font-medium text-right">{{ t('accounting.closing.settings.avg_employees_period.fte') }}</th>
                  <th class="py-1 pr-2 font-medium text-right">{{ t('accounting.closing.settings.avg_employees_period.headcount') }}</th>
                  <th class="py-1 font-medium">{{ t('accounting.closing.settings.avg_employees_period.month_source_label') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in suggestion.monthly" :key="row.month" class="border-t border-neutral-200">
                  <td class="py-1 pr-2 whitespace-nowrap">{{ monthLabel(row.month) }}</td>
                  <td class="py-1 pr-2 text-right tabular-nums">{{ num(row.fte, 2) }}</td>
                  <td class="py-1 pr-2 text-right tabular-nums">{{ row.headcount }}</td>
                  <td class="py-1">{{ monthSource(row) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-if="suggestion.employments_hidden" class="text-xs text-neutral-500" data-test="average-employees-employments-hidden">
            {{ t('accounting.closing.settings.avg_employees_period.employments_hidden') }}
          </p>
          <div v-else class="overflow-x-auto">
            <table class="w-full text-xs">
              <thead class="text-neutral-500 text-left">
                <tr>
                  <th class="py-1 pr-2 font-medium">{{ t('accounting.closing.settings.avg_employees_period.employment') }}</th>
                  <th class="py-1 pr-2 font-medium">{{ t('accounting.closing.settings.avg_employees_period.relation') }}</th>
                  <th class="py-1 pr-2 font-medium text-right">{{ t('accounting.closing.settings.avg_employees_period.average') }}</th>
                  <th class="py-1 font-medium">{{ t('accounting.closing.settings.avg_employees_period.notes') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in suggestion.employments" :key="row.id" class="border-t border-neutral-200 align-top">
                  <td class="py-1 pr-2 whitespace-nowrap">{{ row.code }}</td>
                  <td class="py-1 pr-2">{{ t(`accounting.closing.settings.avg_employees_period.relation_type.${row.relation_type}`) }}</td>
                  <td class="py-1 pr-2 text-right tabular-nums">{{ row.counted ? num(row.average, 2) : '–' }}</td>
                  <td class="py-1">
                    <span v-for="note in row.notes" :key="note" class="block">{{ t(`accounting.closing.settings.avg_employees_period.note.${note}`) }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="text-xs text-neutral-500">{{ t('accounting.closing.settings.avg_employees_period.method', { months: suggestion.months, exact: suggestion.exact }) }}</p>
        </div>
      </div>
      <p v-else class="text-xs text-neutral-500" data-test="average-employees-no-payroll">{{ t('accounting.closing.settings.avg_employees_period.no_payroll') }}</p>
    </template>
  </div>
</template>
