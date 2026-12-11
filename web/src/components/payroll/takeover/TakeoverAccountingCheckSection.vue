<script setup lang="ts">
/*
 * Převzaté mzdy proti účetnictví po měsících. Porovnává se na syntetických
 * účtech; měsíc bez zápisu na mzdových účtech je „nezaúčtováno", ne nulový rozdíl.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type {
  PayrollTakeoverAccountingCell,
  PayrollTakeoverAccountingCheck,
  PayrollTakeoverAccountingMetric,
} from '@/api/payrollMigrationReconciliation'
import { formatMoneyMinor, formatPeriod } from '@/composables/useFormat'

const props = defineProps<{ check: PayrollTakeoverAccountingCheck }>()
const { t } = useI18n()

const metrics = computed(() => props.check.metrics)

function metricAccounts(metric: PayrollTakeoverAccountingCheck['metrics'][number]): string {
  return t(`payroll.migration_reconciliation.accounting.side_${metric.side}`, { accounts: metric.accounts.join(', ') })
}

function statusClass(status: string): string {
  if (status === 'match') return 'bg-success-50 text-success-700'
  if (status === 'not_posted') return 'bg-warning-50 text-warning-700'
  return 'bg-danger-50 text-danger-700'
}

function differenceClass(cell: PayrollTakeoverAccountingCell): string {
  return cell.status === 'match' ? 'text-neutral-700' : 'font-semibold text-danger-700'
}

function explanation(metric: PayrollTakeoverAccountingMetric, cell: PayrollTakeoverAccountingCell): string {
  if (cell.hint === null) return ''
  if (cell.hint === 'not_posted') return t('payroll.migration_reconciliation.accounting.explain.not_posted')
  const group = metric.startsWith('gross_') ? 'gross' : 'other'
  const direction = cell.hint === 'accounting_higher' ? 'higher' : 'lower'
  return t(`payroll.migration_reconciliation.accounting.explain.${group}_${direction}`)
}
</script>

<template>
  <section
    class="rounded-xl border border-neutral-200 bg-surface p-4 shadow-sm sm:p-6"
    data-test="takeover-accounting-check"
  >
    <h3 class="font-semibold text-neutral-900">{{ t('payroll.migration_reconciliation.accounting.title') }}</h3>
    <p class="mt-1 max-w-3xl text-sm text-neutral-500">
      {{ t('payroll.migration_reconciliation.accounting.hint', { tolerance: formatMoneyMinor(check.tolerance_minor) }) }}
    </p>

    <div class="mt-4 hidden overflow-x-auto md:block">
      <table class="min-w-full text-sm">
        <thead class="border-b border-neutral-200 text-left text-xs text-neutral-500">
          <tr>
            <th class="px-2 py-2 font-medium">{{ t('payroll.migration_reconciliation.accounting.period') }}</th>
            <th class="px-2 py-2 font-medium">{{ t('payroll.migration_reconciliation.accounting.metric_column') }}</th>
            <th class="px-2 py-2 text-right font-medium">{{ t('payroll.migration_reconciliation.accounting.reference') }}</th>
            <th class="px-2 py-2 text-right font-medium">{{ t('payroll.migration_reconciliation.accounting.accounting') }}</th>
            <th class="px-2 py-2 text-right font-medium">{{ t('payroll.migration_reconciliation.accounting.difference') }}</th>
            <th class="px-2 py-2 font-medium">{{ t('payroll.migration_reconciliation.accounting.state') }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="month in check.months" :key="month.period">
            <template v-for="(metric, index) in metrics" :key="`${month.period}-${metric.metric}`">
              <tr
                v-if="month.metrics[metric.metric]"
                class="align-top"
                :class="index === metrics.length - 1 ? 'border-b border-neutral-200' : 'border-b border-neutral-100'"
                :data-test="`takeover-accounting-${month.period}-${metric.metric}`"
              >
                <td v-if="index === 0" class="px-2 py-2" :rowspan="metrics.length">
                  <p class="whitespace-nowrap font-medium text-neutral-900">{{ formatPeriod(month.period) }}</p>
                  <span
                    class="mt-1 inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="statusClass(month.status)"
                    :data-test="`takeover-accounting-status-${month.period}`"
                  >{{ t(`payroll.migration_reconciliation.accounting.status.${month.status}`) }}</span>
                </td>
                <td class="px-2 py-2">
                  <p class="text-neutral-800">{{ t(`payroll.migration_reconciliation.accounting.metric.${metric.metric}`) }}</p>
                  <p class="text-xs text-neutral-500">{{ metricAccounts(metric) }}</p>
                </td>
                <td class="whitespace-nowrap px-2 py-2 text-right tabular-nums text-neutral-700">
                  {{ formatMoneyMinor(month.metrics[metric.metric]!.reference_minor) }}
                </td>
                <td class="whitespace-nowrap px-2 py-2 text-right tabular-nums text-neutral-700">
                  {{ formatMoneyMinor(month.metrics[metric.metric]!.accounting_minor) }}
                </td>
                <td
                  class="whitespace-nowrap px-2 py-2 text-right tabular-nums"
                  :class="differenceClass(month.metrics[metric.metric]!)"
                >
                  {{ formatMoneyMinor(month.metrics[metric.metric]!.difference_minor) }}
                </td>
                <td class="px-2 py-2">
                  <span
                    class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="statusClass(month.metrics[metric.metric]!.status)"
                  >{{ t(`payroll.migration_reconciliation.accounting.status.${month.metrics[metric.metric]!.status}`) }}</span>
                  <p
                    v-if="month.metrics[metric.metric]!.hint"
                    class="mt-1 max-w-xs text-xs text-neutral-600"
                  >{{ explanation(metric.metric, month.metrics[metric.metric]!) }}</p>
                </td>
              </tr>
            </template>
          </template>
        </tbody>
        <tfoot>
          <tr
            v-for="(metric, index) in metrics"
            :key="`total-${metric.metric}`"
            :class="index === 0 ? 'border-t-2 border-neutral-200' : ''"
          >
            <td v-if="index === 0" class="px-2 py-2 align-top font-semibold text-neutral-900" :rowspan="metrics.length">
              {{ t('payroll.migration_reconciliation.accounting.year_total') }}
            </td>
            <td class="px-2 py-2 text-neutral-800">{{ t(`payroll.migration_reconciliation.accounting.metric.${metric.metric}`) }}</td>
            <template v-if="check.totals[metric.metric]">
              <td class="whitespace-nowrap px-2 py-2 text-right font-semibold tabular-nums text-neutral-900">
                {{ formatMoneyMinor(check.totals[metric.metric]!.reference_minor) }}
              </td>
              <td class="whitespace-nowrap px-2 py-2 text-right font-semibold tabular-nums text-neutral-900">
                {{ formatMoneyMinor(check.totals[metric.metric]!.accounting_minor) }}
              </td>
              <td
                class="whitespace-nowrap px-2 py-2 text-right tabular-nums"
                :class="differenceClass(check.totals[metric.metric]!)"
              >
                {{ formatMoneyMinor(check.totals[metric.metric]!.difference_minor) }}
              </td>
              <td class="px-2 py-2">
                <span
                  class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
                  :class="statusClass(check.totals[metric.metric]!.status)"
                >{{ t(`payroll.migration_reconciliation.accounting.status.${check.totals[metric.metric]!.status}`) }}</span>
              </td>
            </template>
          </tr>
        </tfoot>
      </table>
    </div>

    <div class="mt-4 space-y-2 md:hidden">
      <article
        v-for="month in check.months"
        :key="`card-${month.period}`"
        class="rounded-lg p-3 text-sm"
        :class="month.status === 'match' ? 'bg-neutral-50' : 'bg-warning-50/60'"
      >
        <div class="flex flex-wrap items-center justify-between gap-2">
          <p class="font-medium text-neutral-900">{{ formatPeriod(month.period) }}</p>
          <span
            class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
            :class="statusClass(month.status)"
          >{{ t(`payroll.migration_reconciliation.accounting.status.${month.status}`) }}</span>
        </div>
        <dl class="mt-2 space-y-2">
          <template v-for="metric in metrics" :key="`card-${month.period}-${metric.metric}`">
            <div v-if="month.metrics[metric.metric]">
              <dt class="text-xs text-neutral-600">
                {{ t(`payroll.migration_reconciliation.accounting.metric.${metric.metric}`) }} ({{ metricAccounts(metric) }})
              </dt>
              <dd class="tabular-nums text-neutral-800">
                {{ formatMoneyMinor(month.metrics[metric.metric]!.reference_minor) }}
                / {{ formatMoneyMinor(month.metrics[metric.metric]!.accounting_minor) }}
                <span :class="differenceClass(month.metrics[metric.metric]!)">
                  ({{ formatMoneyMinor(month.metrics[metric.metric]!.difference_minor) }})
                </span>
              </dd>
              <p v-if="month.metrics[metric.metric]!.hint" class="text-xs text-neutral-600">
                {{ explanation(metric.metric, month.metrics[metric.metric]!) }}
              </p>
            </div>
          </template>
        </dl>
      </article>
    </div>

    <p class="mt-3 text-xs text-neutral-500">{{ t('payroll.migration_reconciliation.accounting.year_total_hint') }}</p>
  </section>
</template>
