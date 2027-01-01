<script setup lang="ts">
import ReportPeriodTabs from '@/components/accounting/ReportPeriodTabs.vue'
import { appIsoDate } from '@/utils/date'
import { ref, onMounted, reactive, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import {
  accountingApi,
  isStatement504,
  type Statement504Report,
  type AccountingPeriod,
  type IncomeStatementReport,
  type EntityCategory,
  type StatementScope,
  type StatementRowAccount,
  type StatementAccountsReport,
  type StatementParams,
  type YearEndTaxEstimate as YearEndEstimate,
} from '@/api/accounting'
import Statement504Table from '@/components/accounting/Statement504Table.vue'
import StatementAccountsTable from '@/components/accounting/StatementAccountsTable.vue'
import YearEndTaxEstimate from '@/components/accounting/YearEndTaxEstimate.vue'
import EntityCategoryEmployeesNotice from '@/components/accounting/EntityCategoryEmployeesNotice.vue'
import StatementAccountsSummary from '@/components/accounting/StatementAccountsSummary.vue'
import { useToast } from '@/composables/useToast'
import { formatMoney } from '@/composables/useFormat'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import ActivationBanner from '@/components/settings/activation/ActivationBanner.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { findAccountingPeriod, defaultReportPeriod, periodOptionLabel } from '@/utils/accountingPeriod'
import DateInput from '@/components/ui/DateInput.vue'
import DimensionReportFilters from '@/components/dimensions/DimensionReportFilters.vue'
import { dimensionValueIdsParam } from '@/utils/dimensionFilter'
import AccrualSpreadToggle from '@/components/accounting/AccrualSpreadToggle.vue'
import AccrualSpreadNote from '@/components/accounting/AccrualSpreadNote.vue'
import InventoryValuationToggle from '@/components/accounting/InventoryValuationToggle.vue'
import InventoryValuationNote from '@/components/accounting/InventoryValuationNote.vue'
import { useStatementPreview } from '@/composables/useStatementPreview'
import StatementTurnoverNotice from '@/components/accounting/StatementTurnoverNotice.vue'
import StatementChecksNote from '@/components/accounting/StatementChecksNote.vue'
import { useAccrualSpread } from '@/composables/useAccrualSpread'
import { useInventoryValuation } from '@/composables/useInventoryValuation'
import { useStatementLayout } from '@/composables/useStatementLayout'
import { initialStatementView, useDisplayDefault } from '@/composables/useDisplayPrefs'

const { t, locale } = useI18n()
const toast = useToast()
const route = useRoute()
const router = useRouter()
const accrualSpread = useAccrualSpread()
const accrualSpreadOn = accrualSpread.enabled
const { layout } = useStatementLayout()

function onAccrualSpread(value: boolean) {
  accrualSpread.set(value)
  void load()
}

const inventoryValuation = useInventoryValuation()
const inventoryValuationOn = inventoryValuation.enabled
function onInventoryValuation(value: boolean) {
  inventoryValuation.set(value)
  void load()
}

// Klientský přepínač Kč / tis. Kč (F4 R17) — jen formátování při renderu, data beze změny.
// Výchozí jednotky a přepínače výkazu po účtech z Předvoleb zobrazení; přepnutí
// na stránce platí jen pro tuto stránku.
const unit = useDisplayDefault('statement_unit')
function fm(value: number | null | undefined): string {
  if (unit.value === 'czk') return formatMoney(value)
  if (value === null || value === undefined || Number.isNaN(value)) return '—'
  if (view.value === 'accounts' ? accounts504.value : report504.value) {
    return new Intl.NumberFormat(locale.value === 'en' ? 'en-US' : 'cs-CZ', { maximumFractionDigits: 0 })
      .format(Math.sign(value) * Math.round(Math.abs(value) / 1000))
  }
  return new Intl.NumberFormat(locale.value === 'en' ? 'en-US' : 'cs-CZ', { maximumFractionDigits: 0 })
    .format(Math.round(value / 1000) || 0)
}

const periods = ref<AccountingPeriod[]>([])
const report = ref<IncomeStatementReport | null>(null)
const report504 = ref<Statement504Report | null>(null)
const accounts504 = ref<Statement504Report | null>(null)
const view = ref<'statement' | 'accounts'>('statement')
const accountsReport = ref<StatementAccountsReport | null>(null)
// Odhad do konce roku načítá blok pod tabulkou; souhrn nad tabulkou a konec tabulky ho sdílí (jeden request).
const yearEstimate = ref<YearEndEstimate | null>(null)
const hasData = computed(() => view.value === 'accounts' ? !!(accountsReport.value || accounts504.value) : !!(report.value || report504.value))
const shownReport = computed(() => view.value === 'accounts' ? (accountsReport.value || accounts504.value) : (report.value || report504.value))
// Kontrola zařazení účtů a VH platí pro výkaz 500; ostatní pohledy ukazují jen pozdější zápisy.
const shownChecks = computed(() => {
  if (!shownReport.value) return null
  if (view.value === 'statement' && report.value) return report.value.checks
  return { later_entries: shownReport.value.checks.later_entries }
})
// Průběžné ocenění zásob: přepínač jen u firmy, které ho výkaz nabízí (sklad způsobem B).
const shownInventory = computed(() => view.value === 'accounts' ? accountsReport.value?.inventory_valuation : report.value?.inventory_valuation)
const category = ref<EntityCategory | null>(null)
const { loading, turnoverConflict, beginPreview } = useStatementPreview()

const filters = reactive({
  period_id: '' as number | '',
  as_of: '',
  scope: 'auto' as StatementScope,
  dimension_value_ids: [] as number[],
  dimension_descendants: true,
})

function queryParams() {
  return {
    period_id: Number(filters.period_id),
    as_of: filters.as_of || undefined,
    scope: filters.scope,
    ...(filters.dimension_value_ids.length > 0
      ? { dimension_value_id: dimensionValueIdsParam(filters.dimension_value_ids), dimension_descendants: (filters.dimension_descendants ? 1 : 0) as 0 | 1 }
      : {}),
    ...accrualSpread.param(),
    ...inventoryValuation.param(),
  }
}

// Předvolby načtené až po prvním načtení výkazu ho přenačtou (pohled Po účtech podle nich filtruje).
function reloadAccountsView() {
  if (view.value === 'accounts' && filters.period_id) void load()
}
const hideZero = useDisplayDefault('statement_hide_zero', reloadAccountsView)
const showAnalytics = useDisplayDefault('statement_analytics', reloadAccountsView)

function accountsParams(): Omit<StatementParams, 'scope'> {
  const { period_id, as_of, dimension_value_id, dimension_descendants } = queryParams() as StatementParams
  return {
    period_id, as_of, dimension_value_id, dimension_descendants,
    columns: 1, hide_zero: hideZero.value ? 1 : 0, analytics: showAnalytics.value ? 1 : 0,
    ...accrualSpread.param(),
    ...inventoryValuation.param(),
  }
}

function onHideZero(value: boolean) {
  hideZero.value = value
  void load()
}

function onShowAnalytics(value: boolean) {
  showAnalytics.value = value
  void load()
}

function switchView(next: 'statement' | 'accounts') {
  if (view.value === next) return
  view.value = next
  void router.replace({ query: { ...route.query, view: next } })
  void load()
}

function onDimensionValues(valueIds: number[]) {
  filters.dimension_value_ids = valueIds
  void load()
}

function onDimensionDescendants(value: boolean) {
  filters.dimension_descendants = value
  void load()
}

async function load() {
  if (!filters.period_id) return
  const preview = beginPreview()
  category.value = null
  expandedRowCode.value = null
  yearEstimate.value = null
  try {
    if (view.value === 'accounts') {
      const result = await accountingApi.getStatementAccounts(accountsParams())
      if (!preview.current()) return
      accounts504.value = isStatement504(result) ? result : null
      accountsReport.value = isStatement504(result) ? null : result
    } else {
      const result = await preview.fetch(accountingApi.getIncomeStatement, queryParams())
      if (!preview.current()) return
      report504.value = isStatement504(result) ? result : null
      report.value = isStatement504(result) ? null : result
    }
    // Výchozí den výkazu určuje server; pole ho ukáže, aby bylo vidět, k jakému dni výkaz je.
    if (!filters.as_of) filters.as_of = shownReport.value?.as_of ?? ''
    if (view.value === 'statement' && filters.scope === 'auto' && !turnoverConflict.value) {
      const resolved = await accountingApi.getEntityCategory(Number(filters.period_id)).catch(() => null)
      if (!preview.current()) return
      category.value = resolved
    }
  } catch (e: any) {
    if (!preview.current()) return
    toast.error(e?.response?.data?.error?.message || t('common.error'))
    report504.value = null
    accounts504.value = null
    report.value = null
    accountsReport.value = null
  } finally {
    preview.finish()
  }
}

function showAsOf(date: string) {
  filters.as_of = date
  void load()
}

function onPeriodChange() {
  const period = findAccountingPeriod(periods.value, filters.period_id)
  if (!period) return
  // Běžící období k dnešku (den doplní server), ostatní ke svému konci.
  const today = appIsoDate()
  filters.as_of = period.starts_on <= today && period.ends_on >= today ? '' : period.ends_on
  void load()
}

const expandedRowCode = ref<string | null>(null)
function toggleExpand(rowCode: string, accounts: StatementRowAccount[]) {
  if (!accounts.length) return
  expandedRowCode.value = expandedRowCode.value === rowCode ? null : rowCode
}

function accountLink(acc: StatementRowAccount) {
  return {
    name: 'accounting-account-statement',
    params: { accountId: acc.account_id },
    query: { from: report.value?.period.starts_on, to: report.value?.as_of },
  }
}

const exporting = ref(false)
async function exportFile(format: 'pdf' | 'xlsx') {
  if (!filters.period_id || !hasData.value || loading.value || turnoverConflict.value) return
  exporting.value = true
  try {
    if (view.value === 'accounts' && (accountsReport.value || accounts504.value)) {
      const r = await accountingApi.exportReport('/accounting/reports/statement-accounts/export',
        { ...accountsParams(), part: 'profit_loss', unit: unit.value, layout: layout.value, format })
      downloadBlob(r.data as unknown as Blob, `vysledovka-po-uctech-${(accountsReport.value || accounts504.value)!.as_of}.${format}`)
    } else if (report.value || report504.value) {
      const r = await accountingApi.exportReport('/accounting/reports/income-statement/export', { ...queryParams(), format })
      downloadBlob(r.data as unknown as Blob, `vysledovka-${(report.value || report504.value)!.as_of}.${format}`)
    }
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    exporting.value = false
  }
}

function downloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  document.body.appendChild(a); a.click(); a.remove()
  URL.revokeObjectURL(url)
}

onMounted(async () => {
  await Promise.all([accrualSpread.restore(), inventoryValuation.restore()])
  try { periods.value = await accountingApi.listPeriods() } catch { periods.value = [] }
  const def = defaultReportPeriod(periods.value, appIsoDate(), 'running')
  view.value = await initialStatementView(route.query)
  if (def) {
    filters.period_id = def.id
    await load()
  }
})
</script>

<template>
  <div>
    <ActivationBanner />
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('accounting.income_statement.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('accounting.income_statement.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <div class="flex rounded-md border border-neutral-300 overflow-hidden text-sm font-medium">
          <button @click="unit = 'czk'"
            class="cursor-pointer h-9 px-3 whitespace-nowrap" :class="unit === 'czk' ? 'bg-primary-600 text-white' : 'hover:bg-neutral-50'">
            {{ t('reports.unit_czk') }}
          </button>
          <button @click="unit = 'thousands'"
            class="cursor-pointer h-9 px-3 whitespace-nowrap border-l border-neutral-300" :class="unit === 'thousands' ? 'bg-primary-600 text-white' : 'hover:bg-neutral-50'">
            {{ t('reports.unit_thousands') }}
          </button>
        </div>
        <button :disabled="!hasData || loading || !!turnoverConflict || exporting" @click="exportFile('pdf')" :class="btnOutline('primary')" class="whitespace-nowrap">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          {{ t('accounting.income_statement.export_pdf') }}
        </button>
        <button :disabled="!hasData || loading || !!turnoverConflict || exporting" @click="exportFile('xlsx')" :class="btnOutline('primary')" class="whitespace-nowrap">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.download" /></svg>
          {{ t('accounting.income_statement.export_xlsx') }}
        </button>
      </div>
    </div>

    <div class="flex flex-wrap gap-2 border-b border-neutral-200 mb-4" role="tablist">
      <button type="button" role="tab" :aria-selected="view === 'statement'" data-test="tab-statement"
              class="px-3 py-2 text-sm font-medium border-b-2 -mb-px whitespace-nowrap"
              :class="view === 'statement' ? 'border-primary-600 text-primary-700' : 'border-transparent text-neutral-500 hover:text-neutral-700'"
              @click="switchView('statement')">
        {{ t('accounting.statement_accounts.tab_statement') }}
      </button>
      <button type="button" role="tab" :aria-selected="view === 'accounts'" data-test="tab-accounts"
              class="px-3 py-2 text-sm font-medium border-b-2 -mb-px whitespace-nowrap"
              :class="view === 'accounts' ? 'border-primary-600 text-primary-700' : 'border-transparent text-neutral-500 hover:text-neutral-700'"
              @click="switchView('accounts')">
        {{ t((view === 'accounts' ? accounts504 : report504) ? 'accounting.statement504.management' : 'accounting.statement_accounts.tab_accounts_income') }}
      </button>
    </div>

    <ReportPeriodTabs :periods="periods" :period-id="filters.period_id" @created="period => { periods = [period, ...periods] }" @switch="id => { filters.period_id = id; onPeriodChange() }" />
    <!-- Filtry -->
    <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-3 mb-4">
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.income_statement.filter_period') }}</label>
          <select v-model="filters.period_id" @change="onPeriodChange"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option v-for="p in periods" :key="p.id" :value="p.id">{{ periodOptionLabel(p) }}</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.income_statement.filter_as_of') }}</label>
          <DateInput v-model="filters.as_of" @change="load"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div v-if="view === 'statement'">
          <label class="block text-xs font-medium text-neutral-500 mb-1">{{ t('accounting.income_statement.filter_scope') }}</label>
          <select v-model="filters.scope" data-test="statement-scope" @change="load"
            class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm bg-surface">
            <option value="auto">{{ t('accounting.income_statement.scope_auto') }}</option>
            <option value="full">{{ t('accounting.income_statement.scope_full') }}</option>
            <option value="small">{{ t('accounting.income_statement.scope_small') }}</option>
            <option value="micro">{{ t('accounting.income_statement.scope_micro') }}</option>
          </select>
        </div>
        <div v-if="view === 'statement' && filters.scope === 'auto' && category" class="flex items-end pb-1">
          <span class="text-xs px-2 py-1 rounded bg-primary-50 text-primary-700 font-medium">
            {{ t(`accounting.income_statement.category_${category.category}`) }}
          </span>
        </div>
        <div v-if="view === 'statement' ? !report504 : !accounts504" class="flex items-end pb-2">
          <AccrualSpreadToggle :model-value="accrualSpreadOn" @update:model-value="onAccrualSpread" />
        </div>
        <div v-if="shownInventory" class="flex items-end pb-2">
          <InventoryValuationToggle :model-value="inventoryValuationOn" @update:model-value="onInventoryValuation" />
        </div>
      </div>
      <DimensionReportFilters class="mt-3"
        :value-ids="filters.dimension_value_ids" :descendants="filters.dimension_descendants"
        @update:value-ids="onDimensionValues" @update:descendants="onDimensionDescendants" />
    </div>
    <StatementTurnoverNotice v-if="turnoverConflict" :conflict="turnoverConflict" />
    <EntityCategoryEmployeesNotice v-if="view === 'statement' && filters.scope === 'auto' && category" :category="category" :period-id="filters.period_id" />
    <p v-if="report?.dimension" class="mb-3 rounded-md border border-primary-200 bg-primary-50 px-3 py-2 text-xs text-primary-800">
      {{ t('dimensions.filter_active_note') }}
    </p>
    <AccrualSpreadNote v-if="view === 'statement' && report?.accrual_spread" :spread="report.accrual_spread" :format="fm" />
    <AccrualSpreadNote v-else-if="view === 'accounts' && accountsReport?.accrual_spread" :spread="accountsReport.accrual_spread" :format="fm" />
    <InventoryValuationNote v-if="shownInventory" :valuation="shownInventory" :format="fm" />

    <StatementChecksNote v-if="!loading && shownReport && shownChecks" :checks="shownChecks" :as-of="shownReport.as_of"
      :period-id="shownReport.period.id" statement-type="income_statement" :format="fm" @show-period-end="showAsOf" />

    <div v-if="loading" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>

    <EmptyState v-else-if="!hasData" boxed accent="neutral" icon="chart" :title="t('accounting.income_statement.empty')" />

    <Statement504Table v-else-if="view === 'accounts' && accounts504" :report="accounts504" :format="fm" :unit="unit" part="profit_loss" />
    <Statement504Table v-else-if="view === 'statement' && report504" :report="report504" :format="fm" :unit="unit" />
    <template v-else-if="view === 'accounts' && accountsReport">
      <div class="text-xs text-neutral-500 mb-3">
        {{ accountsReport.entity.name }}<template v-if="accountsReport.entity.ico"> · IČO {{ accountsReport.entity.ico }}</template>
        · {{ t('accounting.income_statement.prepared_at') }}: {{ accountsReport.entity.prepared_at }}
        · {{ t('accounting.income_statement.version') }}: {{ accountsReport.version_code }}
        <template v-if="unit === 'thousands'"> · {{ t('reports.unit_thousands_note') }}</template>
      </div>
      <StatementAccountsSummary v-if="yearEstimate && !accountsReport.closed && !accountsReport.dimension" :estimate="yearEstimate"
        :as-of="accountsReport.as_of" :vh-table="accountsReport.profit_loss.profit_before_tax"
        :accrual-applied="!!accountsReport.accrual_spread?.applied || !!accountsReport.inventory_valuation?.applied" :format="fm" />
      <StatementAccountsTable :report="accountsReport" part="profit_loss" :format="fm"
        :hide-zero="hideZero" :show-analytics="showAnalytics" :bridge="yearEstimate?.bridge ?? null"
        @update:hide-zero="onHideZero" @update:show-analytics="onShowAnalytics" />
      <YearEndTaxEstimate v-if="!accountsReport.closed && !accountsReport.dimension" :period-id="accountsReport.period.id" :as-of="accountsReport.as_of" :format="fm"
        :accrual-spread="!!accountsReport.accrual_spread?.applied" :inventory-valuation="!!accountsReport.inventory_valuation?.applied" @loaded="yearEstimate = $event" />
    </template>

    <template v-else-if="report">
      <div class="text-xs text-neutral-500 mb-3">
        {{ report.entity.name }}<template v-if="report.entity.ico"> · IČO {{ report.entity.ico }}</template>
        · {{ t('accounting.income_statement.prepared_at') }}: {{ report.entity.prepared_at }}
        · {{ t('accounting.income_statement.version') }}: {{ report.version_code }}
        <template v-if="unit === 'thousands'"> · {{ t('reports.unit_thousands_note') }}</template>
      </div>

      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden mb-4">
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-3 py-2 text-left font-medium w-24">{{ t('accounting.income_statement.col_code') }}</th>
                <th class="px-3 py-2 text-left font-medium">{{ t('accounting.income_statement.col_label') }}</th>
                <th class="px-3 py-2 text-right font-medium w-36">{{ t('accounting.income_statement.col_current') }}</th>
                <th class="px-3 py-2 text-right font-medium w-36">{{ t('accounting.income_statement.col_prev') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <template v-for="row in report.rows" :key="row.row_code">
                <tr :class="[
                    row.accounts.length ? 'cursor-pointer hover:bg-neutral-50' : '',
                    row.row_type === 'computed' ? 'font-semibold bg-primary-50/40' : row.row_type === 'subtotal' ? 'font-semibold' : '',
                  ]"
                  @click="toggleExpand(row.row_code, row.accounts)">
                  <td class="px-3 py-1.5 whitespace-nowrap">
                    <span v-if="row.accounts.length" class="inline-block mr-1 text-neutral-400 transition-transform"
                      :class="{ 'rotate-90': expandedRowCode === row.row_code }">▸</span>
                    {{ row.display_code }}
                  </td>
                  <td class="px-3 py-1.5" :style="{ paddingLeft: `${12 + row.level * 14}px` }">{{ row.label }}</td>
                  <td class="px-3 py-1.5 text-right font-mono">{{ fm(row.amount) }}</td>
                  <td class="px-3 py-1.5 text-right font-mono">{{ fm(row.prev_amount) }}</td>
                </tr>
                <tr v-if="expandedRowCode === row.row_code">
                  <td colspan="4" class="px-3 py-3 bg-neutral-50">
                    <div class="text-xs text-neutral-500 uppercase tracking-wide font-medium mb-2">
                      {{ t('accounting.income_statement.accounts_detail') }}
                    </div>
                    <table class="w-full max-w-2xl text-sm">
                      <thead class="text-xs text-neutral-500 uppercase tracking-wide">
                        <tr>
                          <th class="px-2 py-1 text-left font-medium">{{ t('accounting.income_statement.acc_col_account') }}</th>
                          <th class="px-2 py-1 text-right font-medium w-40">{{ t('accounting.income_statement.acc_col_amount') }}</th>
                        </tr>
                      </thead>
                      <tbody class="divide-y divide-neutral-200">
                        <tr v-for="acc in row.accounts" :key="`${acc.account_id}-${acc.target}`">
                          <td class="px-2 py-1">
                            <RouterLink :to="accountLink(acc)"
                              class="font-mono text-primary-600 hover:text-primary-700 hover:underline">
                              {{ acc.account_code }}
                            </RouterLink>
                            <span class="text-neutral-600 ml-1">{{ acc.name }}</span>
                          </td>
                          <td class="px-2 py-1 text-right font-mono">{{ fm(acc.amount) }}</td>
                        </tr>
                      </tbody>
                    </table>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </div>

      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-3 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
        <div class="text-neutral-500">
          {{ t('accounting.income_statement.check_profit') }}:
          <span class="font-mono font-semibold text-neutral-700">{{ fm(report.checks.profit_current) }}</span>
        </div>
        <div class="text-neutral-500">
          {{ t('accounting.income_statement.check_net_turnover') }}:
          <span class="font-mono font-semibold text-neutral-700">{{ fm(report.checks.net_turnover) }}</span>
        </div>
      </div>
    </template>
  </div>
</template>
