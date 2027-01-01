<script setup lang="ts">
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { StatementAccountsReport, StatementColumnAccount, StatementColumnAmounts, YearEndProfitBridge } from '@/api/accounting'
import StatementSideCard, { type StatementBlock, type StatementFootRow } from '@/components/accounting/StatementSideCard.vue'
import { formatDate } from '@/composables/useFormat'
import { useStatementLayout } from '@/composables/useStatementLayout'
import { arrangeStatement, sideShowsGroup, splitStatementSides, statementColumns, STATEMENT_SIDES, type StatementSide } from '@/utils/statementSides'

const props = defineProps<{
  report: StatementAccountsReport
  part: 'balance' | 'profit_loss'
  format: (value: number | null | undefined) => string
  hideZero: boolean
  showAnalytics: boolean
  /** Můstek z odhadu do konce roku: pod VH k datu výkazu doplní zápisy s pozdějším datem. */
  bridge?: YearEndProfitBridge | null
}>()

const emit = defineEmits<{
  (e: 'update:hideZero', value: boolean): void
  (e: 'update:showAnalytics', value: boolean): void
}>()

const { t } = useI18n()
const { layout } = useStatementLayout()
const key = (name: string) => `accounting.statement_accounts.${name}`

const columns = computed(() => props.report.columns ?? null)
const partData = computed(() => columns.value?.[props.part] ?? null)
const sides = computed(() => partData.value ? splitStatementSides(partData.value) : null)

/** Jednotku nese hlavička strany, v buňkách by se jen opakovala a brala místo názvům účtů. */
function plain(value: number): string {
  return props.format(value).replace(/\s*Kč$/, '')
}

// Šířka vlastního prostoru výkazu, ne okna: stránka běží i v úzkém panelu pracovní plochy.
const root = ref<HTMLElement | null>(null)
const width = ref(0)
let observer: ResizeObserver | null = null
onMounted(() => {
  if (!root.value) return
  width.value = root.value.clientWidth
  if (typeof ResizeObserver === 'undefined') return
  observer = new ResizeObserver(() => { width.value = root.value?.clientWidth ?? 0 })
  observer.observe(root.value)
})
onBeforeUnmount(() => observer?.disconnect())

const grids = computed(() => partData.value
  ? { regular: statementColumns(partData.value, plain, 'regular'), dense: statementColumns(partData.value, plain, 'dense') }
  : null)
const arrangement = computed(() => arrangeStatement(width.value, layout.value, grids.value?.regular.minWidth ?? 0, grids.value?.dense.minWidth ?? 0))
const template = computed(() => grids.value?.[arrangement.value.density].template ?? '')

const columnLabels = computed(() => {
  const from = columns.value?.month_from ?? ''
  return {
    account: t(key('col_account')),
    name: t(key('col_name')),
    ps: t(key('col_ps')),
    month: t(key('col_month'), { month: `${from.slice(5, 7)}/${from.slice(0, 4)}` }),
    // Datum se v úzké hlavičce nesmí rozdělit na dva řádky.
    ytd: t(key('col_ytd'), { date: formatDate(columns.value?.ytd_from ?? '').replace(/\b0(?=\d\.)/g, '').replace(/ /g, '\u00a0') }),
    ks: t(key('col_ks')),
  }
})

const asOfLabel = computed(() => formatDate(props.report.as_of))

const sideNames = { balance: { left: 'assets', right: 'liabilities' }, profit_loss: { left: 'expenses', right: 'revenues' } } as const

function groupTotalLabel(group: string, side: StatementSide): string {
  const name = sideNames.profit_loss[side]
  if (group === 'activities') return t(key(`total_${name}_all`))
  return group === 'tax' || group === 'transfer' ? t(key(`total_${group}`)) : t(key(`total_${name}_${group}`))
}

function blocksOf(side: StatementSide): StatementBlock[] {
  const data = sides.value
  if (!data) return []
  return data.groups.map(group => {
    const amounts = group[`${side}_total`]
    return {
      key: group.key ?? 'balance',
      hidden: !sideShowsGroup(data, group.key, side),
      title: group.key && group.key !== 'activities' ? t(key(`section_${group.key}`)) : undefined,
      cells: group[side],
      total: group.key && amounts
        ? { label: groupTotalLabel(group.key, side), amounts, test: group.key === 'activities' ? 'accounts-total-activities' : 'accounts-total' }
        : undefined,
    }
  })
}

function profitRow(amounts: StatementColumnAmounts, kind: StatementFootRow['kind']): StatementFootRow {
  const gain = amounts.ks >= 0
  return {
    label: `${t(key('profit_row_as_of'), { date: asOfLabel.value })} (${t(key(gain ? 'profit' : 'loss'))})`,
    amounts, kind, tone: gain ? 'profit' : 'loss', test: 'accounts-profit-row',
  }
}

function footOf(side: StatementSide): StatementFootRow[] {
  const data = partData.value
  if (!data || !sides.value) return []
  if (props.part === 'profit_loss') {
    const extra = sides.value.extra[side]
    const suffix = extra.includes('transfer') ? '_with_transfer' : extra.includes('tax') ? '_with_tax' : ''
    return [{ label: t(key(`total_${sideNames.profit_loss[side]}${suffix}`)), amounts: data[`${side}_total`], kind: 'final', test: 'accounts-total-final' }]
  }
  if (side === 'left') return [{ label: t(key('total_assets')), amounts: data.left_total, kind: 'final', test: 'accounts-total' }]
  const rows: StatementFootRow[] = [{ label: t(key('total_liabilities')), amounts: data.right_total, kind: 'plain', test: 'accounts-total' }]
  if (sides.value.result) rows.push(profitRow(sides.value.result, 'plain'))
  if (sides.value.withResult) rows.push({ label: t(key('total_liabilities_result')), amounts: sides.value.withResult, kind: 'final', test: 'accounts-total' })
  return rows
}

const cards = computed(() => STATEMENT_SIDES.map(side => {
  const foot = footOf(side)
  return {
    side,
    title: t(key(`side_${sideNames[props.part][side]}`)),
    total: props.format(foot[foot.length - 1]?.amounts.ks ?? 0),
    blocks: blocksOf(side),
    foot,
  }
}))

/**
 * Rozdíl VH do konce období proti VH k datu výkazu. Tvoří ho zápisy s pozdějším datem, průběžné úpravy, které
 * deník k datu nenese, nebo obojí: úprava může předjímat právě pozdější zápis, proto se částky nerozdělují.
 */
const laterPosted = computed(() => {
  const b = props.bridge
  if (!b) return null
  const cents = (value: number) => Math.round(value * 100)
  const difference = cents(b.vh_posted) - cents(b.vh_as_of)
  if (difference === 0) return null
  const posted = cents(b.vh_as_of_posted ?? b.vh_as_of)
  const label = cents(b.vh_posted) === posted ? 'profit_off_ledger' : posted === cents(b.vh_as_of) ? 'profit_later_posted' : 'profit_later_mixed'
  return { amount: difference / 100, label }
})

/** Blok výsledku hospodaření: u výsledovky vždy, u rozvahy jen zápisy s pozdějším datem (VH je v pasivech). */
const resultRows = computed<StatementFootRow[]>(() => {
  const data = sides.value
  if (!data) return []
  const rows: StatementFootRow[] = props.part === 'profit_loss'
    ? data.results.map(r => r.key === 'profit_row' ? profitRow(r.amounts, 'final') : { label: t(key(r.key)), amounts: r.amounts, kind: 'plain' })
    : []
  if (data.result && laterPosted.value !== null && props.bridge) {
    const { amount, label } = laterPosted.value
    const period = Math.round((data.result.ks + amount) * 100) / 100
    rows.push(
      { label: t(key(label), { date: asOfLabel.value }), amounts: { ks: amount }, kind: 'muted', test: 'accounts-profit-later' },
      { label: t(key('profit_period'), { date: formatDate(props.bridge.ends_on) }), amounts: { ks: period }, kind: 'plain', tone: period >= 0 ? 'profit' : 'loss', test: 'accounts-profit-period' },
    )
  }
  return rows
})

/**
 * Řádek VH v pasivech je dopočet stran, takže by „seděl" vždy. Skutečná kontrola porovnává
 * výsledek rozvahových účtů s výsledkem výsledkových účtů.
 */
const balanceCheck = computed(() => {
  if (props.part !== 'balance' || !partData.value) return null
  const { profit_balance, profit_loss } = props.report.checks
  const difference = (Math.round(profit_balance * 100) - Math.round(profit_loss * 100)) / 100
  return {
    ok: difference === 0,
    difference,
    assets: partData.value.left_total.ks,
    liabilities: Math.round((partData.value.right_total.ks + profit_loss) * 100) / 100,
  }
})

/** Proklik vede na inventuru účtu, odtud je opis, otevřené položky i protokol. */
function accountLink(cell: StatementColumnAccount) {
  return {
    name: 'accounting-account-statement',
    params: { accountId: cell.account_id },
    query: { from: props.report.period.starts_on, to: props.report.as_of, mode: 'inventory' },
  }
}

/** Účet nese úpravu průběžného rozlišení a odpisů (mimo deník, jako by byla zaúčtovaná k datu výkazu). */
function spreadTitle(cell: StatementColumnAccount): string {
  return t(key('spread_mark'), { amount: props.format(cell.spread ?? 0) })
}

const anySpread = computed(() => !!sides.value?.groups.some(g => [...g.left, ...g.right].some(c => c.kind !== 'class' && !!c.spread)))

const closedAtYearEnd = computed(() => props.report.closed && props.report.as_of === props.report.period.ends_on)
const layouts = ['side', 'stack'] as const
</script>

<template>
  <div ref="root">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 mb-3 text-xs text-neutral-500">
      <span>{{ t('accounting.statement_accounts.note_before_closing') }}</span>
      <span v-if="closedAtYearEnd" class="px-2 py-0.5 rounded bg-neutral-100 text-neutral-600" data-test="accounts-closed-note">
        {{ t('accounting.statement_accounts.closed_note') }}
      </span>
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2 ml-auto">
        <div class="flex items-center gap-2" role="group" :aria-label="t('accounting.statement_accounts.layout')">
          <span class="font-medium text-neutral-600">{{ t('accounting.statement_accounts.layout') }}</span>
          <div class="flex rounded-md border border-neutral-300 overflow-hidden font-medium text-neutral-700">
            <button v-for="(value, i) in layouts" :key="value" type="button" :aria-pressed="layout === value" :data-test="`accounts-layout-${value}`"
              class="cursor-pointer h-7 px-2.5 whitespace-nowrap" :class="[i ? 'border-l border-neutral-300' : '', layout === value ? 'bg-primary-600 text-white' : 'hover:bg-neutral-50']"
              @click="layout = value">
              {{ t(`accounting.statement_accounts.layout_${value}`) }}
            </button>
          </div>
        </div>
        <label class="inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap">
          <input :checked="hideZero" type="checkbox" class="rounded border-neutral-300" data-test="accounts-zero-toggle"
            @change="emit('update:hideZero', ($event.target as HTMLInputElement).checked)">
          {{ t('accounting.statement_accounts.hide_zero') }}
        </label>
        <label class="inline-flex items-center gap-1.5 cursor-pointer whitespace-nowrap">
          <input :checked="showAnalytics" type="checkbox" class="rounded border-neutral-300" data-test="accounts-analytics-toggle"
            @change="emit('update:showAnalytics', ($event.target as HTMLInputElement).checked)">
          {{ t('accounting.statement_accounts.show_analytics') }}
        </label>
      </div>
    </div>

    <div v-if="!report.checks.profit_matches && report.dimension"
      class="bg-warning-50 border border-warning-200 rounded-lg p-3 mb-4 text-sm text-warning-800" data-test="accounts-profit-mismatch-dimension">
      {{ t('accounting.statement_accounts.profit_mismatch_dimension', {
        balance: format(report.checks.profit_balance),
        pl: format(report.checks.profit_loss),
      }) }}
    </div>
    <div v-else-if="report.checks.open_previous_result"
      class="bg-primary-50 border border-primary-200 rounded-lg p-3 mb-4 text-sm text-primary-900" data-test="accounts-open-previous">
      {{ t('accounting.period_hint.open_previous_result', {
        year: fiscalPeriodLabel(report.checks.open_previous_result.fiscal_year), amount: format(report.checks.open_previous_result.amount),
      }) }}
    </div>
    <div v-else-if="!report.checks.profit_matches"
      class="bg-danger-50 border border-danger-200 rounded-lg p-3 mb-4 text-sm text-danger-700" data-test="accounts-profit-mismatch">
      {{ t('accounting.statement_accounts.profit_mismatch', {
        balance: format(report.checks.profit_balance),
        pl: format(report.checks.profit_loss),
      }) }}
    </div>
    <div v-if="part === 'profit_loss' && report.checks.unassigned_count > 0"
      class="bg-warning-50 border border-warning-200 rounded-lg p-3 mb-4 text-sm text-warning-800" data-test="accounts-unassigned">
      {{ t('accounting.statement_accounts.unassigned_hint', { count: report.checks.unassigned_count }) }}
    </div>

    <p v-if="arrangement.forced" class="text-xs text-neutral-500 mb-2" data-test="accounts-layout-forced">{{ t('accounting.statement_accounts.layout_forced') }}</p>

    <div v-if="sides" class="grid mb-3" :class="arrangement.side ? 'grid-cols-2 gap-x-5' : 'grid-cols-1 gap-y-4'" data-test="accounts-sides" :data-layout="arrangement.side ? 'side' : 'stack'">
      <StatementSideCard v-for="card in cards" :key="card.side" :tone="card.side" :title="card.title" :total="card.total"
        :blocks="card.blocks" :foot="card.foot" :template="template" :density="arrangement.density" :compact="arrangement.compact" :aligned="arrangement.side"
        :style="arrangement.side ? { gridRow: `1 / span ${card.blocks.length + 3}` } : undefined"
        :columns="columnLabels" :format="plain" :account-link="accountLink" :spread-title="spreadTitle" />
      <StatementSideCard v-if="resultRows.length" tone="result" :title="t('accounting.statement_accounts.result_block')"
        :blocks="[]" :foot="resultRows" :template="template" :density="arrangement.density" :compact="arrangement.compact" :aligned="false"
        :class="arrangement.side ? 'col-start-2 mt-4' : ''"
        :columns="columnLabels" :format="plain" :account-link="accountLink" :spread-title="spreadTitle" />
    </div>

    <div v-if="balanceCheck" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 mb-3 text-sm text-neutral-700" data-test="accounts-balance-check">
      <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap"
        :class="balanceCheck.ok ? 'bg-success-50 text-success-800' : report.dimension ? 'bg-warning-50 text-warning-800' : 'bg-danger-50 text-danger-700'"
        data-test="accounts-balance-badge">
        <span aria-hidden="true">{{ balanceCheck.ok ? '✓' : '≠' }}</span>{{ t(`accounting.statement_accounts.${balanceCheck.ok ? 'balance_ok' : 'balance_off'}`) }}
      </span>
      <span>
        {{ t('accounting.statement_accounts.total_assets') }} <strong class="font-mono whitespace-nowrap">{{ format(balanceCheck.assets) }}</strong>
        {{ balanceCheck.ok ? '=' : '≠' }}
        {{ t(`accounting.statement_accounts.${balanceCheck.ok ? 'total_liabilities_result' : 'balance_liabilities_pl'}`) }} <strong class="font-mono whitespace-nowrap">{{ format(balanceCheck.liabilities) }}</strong>
        · {{ t('accounting.statement_accounts.balance_difference') }} <strong class="font-mono whitespace-nowrap" data-test="accounts-balance-difference">{{ format(balanceCheck.difference) }}</strong>
      </span>
    </div>
    <p v-if="anySpread" class="flex items-start gap-1.5 text-xs text-warning-800 mb-2" data-test="accounts-spread-note">
      <span class="mt-1 inline-block w-1.5 h-1.5 shrink-0 rounded-full bg-warning-500" aria-hidden="true"></span>
      <span>{{ t('accounting.statement_accounts.spread_note') }}</span>
    </p>
    <p class="text-xs text-neutral-500 mb-4">{{ t('accounting.statement_accounts.sign_hint') }}</p>
  </div>
</template>
