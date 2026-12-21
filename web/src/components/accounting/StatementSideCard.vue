<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import type { StatementColumnAccount, StatementColumnAmounts, StatementColumnCell } from '@/api/accounting'
import { AMOUNT_KEYS, cellKey, visibleCells, type StatementDensity } from '@/utils/statementSides'

/** Úsek strany: u rozvahy jeden bez názvu, u výsledovky jeden za každou činnost. */
export interface StatementBlock {
  key: string
  /** Strana úsek nemá; při stranách vedle sebe po něm zůstane prázdné místo, aby činnosti lícovaly. */
  hidden?: boolean
  title?: string
  cells: StatementColumnCell[]
  total?: { label: string; amounts: StatementColumnAmounts; test: string }
}

/** Řádek pod účty. `tone` profit/loss podbarví výsledek hospodaření podle znaménka. */
export interface StatementFootRow {
  label: string
  /** Bez ostatních sloupců má řádek jen konečný stav. */
  amounts: Partial<StatementColumnAmounts> & { ks: number }
  kind: 'plain' | 'muted' | 'final'
  tone?: 'profit' | 'loss'
  test?: string
}

const props = defineProps<{
  tone: 'left' | 'right' | 'result'
  title: string
  /** Konečný stav strany i s jednotkou; blok výsledku hospodaření ho v hlavičce nemá. */
  total?: string
  blocks: StatementBlock[]
  foot: StatementFootRow[]
  template: string
  density: StatementDensity
  compact: boolean
  /** Strany stojí vedle sebe a úseky obou lícují (karta přebírá řádky mřížky výkazu). */
  aligned: boolean
  /** Popisky sloupců; blok výsledku hospodaření je opakuje jen pro čtečky. */
  columns: Record<'account' | 'name' | 'ps' | 'month' | 'ytd' | 'ks', string>
  format: (value: number) => string
  accountLink: (cell: StatementColumnAccount) => RouteLocationRaw
  spreadTitle: (cell: StatementColumnAccount) => string
}>()

const { t } = useI18n()

const collapsed = ref<Set<string>>(new Set())
function toggle(key: string) {
  const next = new Set(collapsed.value)
  if (!next.delete(key)) next.add(key)
  collapsed.value = next
}

const accountCount = computed(() => props.blocks.reduce((n, b) => n + (b.hidden ? 0 : b.cells.filter(c => c.kind !== 'class').length), 0))

const rows = computed(() => props.blocks.map(block => {
  const withAnalytics = new Set<string>()
  let synthetic = ''
  for (const cell of block.cells) {
    if (cell.kind === 'synthetic') synthetic = cellKey(cell)
    else if (cell.kind === 'analytic' && synthetic) withAnalytics.add(synthetic)
  }
  const closed = collapsed.value.has(sectionKey(block))
  return { block, closed, withAnalytics, cells: closed ? [] : visibleCells(block.cells, collapsed.value) }
}))

function sectionKey(block: StatementBlock): string {
  return `section:${block.key}`
}

function amountClass(cell: StatementColumnAccount, key: keyof StatementColumnAmounts): string {
  const unusual = (key === 'ps' && cell.ps_unusual) || (key === 'ks' && cell.ks_unusual) ? 'text-danger-600 dark:text-danger-700 font-semibold' : ''
  return [unusual, cell.spread && key !== 'ps' ? 'bg-warning-50' : ''].filter(Boolean).join(' ')
}

function footClass(row: StatementFootRow): string {
  if (row.tone === 'profit') return 'bg-success-50 text-success-800'
  if (row.tone === 'loss') return 'bg-danger-50 text-danger-700'
  return row.kind === 'final' ? '' : 'text-neutral-600'
}
</script>

<template>
  <section class="statement-card bg-surface shadow-sm" :class="[`tone-${tone}`, density, { compact, aligned }]" :style="{ '--statement-columns': template }"
    :aria-label="title" :data-test="`accounts-card-${tone}`">
    <header class="statement-bar">
      <h2 class="flex flex-wrap items-center gap-x-2.5 gap-y-1 min-w-0">
        <span class="font-semibold uppercase tracking-wider" :data-test="tone === 'result' ? undefined : `accounts-side-${tone}`">{{ title }}</span>
        <span v-if="tone !== 'result'" class="rounded-full bg-white/20 px-2 py-0.5 text-xs font-medium whitespace-nowrap" :data-test="`accounts-count-${tone}`">
          {{ t('accounting.statement_accounts.accounts_count', { count: accountCount }, accountCount) }}
        </span>
      </h2>
      <div v-if="total !== undefined" class="text-right leading-tight">
        <div class="text-xs opacity-85">{{ columns.ks }}</div>
        <div class="font-mono text-base font-semibold whitespace-nowrap" :data-test="`accounts-side-total-${tone}`">{{ total }}</div>
      </div>
    </header>

    <table class="table-plain statement-table" role="table" :aria-label="title">
      <thead role="rowgroup" :class="{ 'sr-only': compact || tone === 'result' }">
        <tr role="row">
          <th role="columnheader" scope="col" class="text-left">{{ columns.account }}</th>
          <th role="columnheader" scope="col" class="text-left">{{ columns.name }}</th>
          <th v-for="k in AMOUNT_KEYS" :key="k" role="columnheader" scope="col" class="text-right">{{ columns[k] }}</th>
        </tr>
      </thead>

      <tbody v-for="{ block, closed, withAnalytics, cells } in rows" :key="block.key" role="rowgroup">
        <template v-if="!block.hidden">
          <tr v-if="block.title" role="row" class="row-section" data-test="accounts-section">
            <td role="cell" class="cell-full">
              <button type="button" class="statement-toggle" :aria-expanded="!closed" :data-test="`accounts-toggle-${block.key}`" @click="toggle(sectionKey(block))">
                <span class="chevron" :class="{ closed }" aria-hidden="true">▾</span><span>{{ block.title }}</span>
              </button>
            </td>
          </tr>
          <tr v-if="!block.cells.length && !closed && (block.title || !block.total)" role="row" class="row-empty">
            <td role="cell" class="cell-full italic text-neutral-500">{{ t('accounting.statement_accounts.no_accounts') }}</td>
          </tr>
          <template v-for="cell in cells" :key="cellKey(cell)">
            <tr v-if="cell.kind === 'class'" role="row" class="row-class" data-test="accounts-class">
              <td role="cell" class="cell-label">
                <button type="button" class="statement-toggle" :aria-expanded="!collapsed.has(cellKey(cell))" :data-test="`accounts-toggle-class-${cell.class}`" @click="toggle(cellKey(cell))">
                  <span class="chevron" :class="{ closed: collapsed.has(cellKey(cell)) }" aria-hidden="true">▾</span><span>{{ t('accounting.statement_accounts.class_label', { cls: cell.class }) }} · {{ t(`accounting.statement_accounts.class_${cell.class}`) }}</span>
                </button>
              </td>
              <td v-for="k in AMOUNT_KEYS" :key="k" role="cell" class="cell-amount font-mono" :class="`cell-${k}`">
                <span v-if="compact && k !== 'ks'" class="cell-caption">{{ columns[k] }}</span>{{ format(cell[k]) }}
              </td>
            </tr>
            <tr v-else role="row" :class="`row-${cell.kind}`" data-test="accounts-line">
              <td role="cell" class="cell-account">
                <button v-if="withAnalytics.has(cellKey(cell)) && cell.kind === 'synthetic'" type="button" class="chevron-button"
                  :aria-expanded="!collapsed.has(cellKey(cell))" :aria-label="t('accounting.statement_accounts.toggle_analytics', { account: cell.account_code })"
                  :data-test="`accounts-toggle-${cell.account_code}`" @click="toggle(cellKey(cell))">
                  <span class="chevron" :class="{ closed: collapsed.has(cellKey(cell)) }" aria-hidden="true">▾</span>
                </button>
                <span v-else class="chevron-space" aria-hidden="true"></span>
                <RouterLink :to="accountLink(cell)" :title="t('accounting.statement_accounts.open_inventory')" class="account-link font-mono">{{ cell.account_code }}</RouterLink>
                <span v-if="cell.spread" class="ml-1 inline-block w-1.5 h-1.5 shrink-0 rounded-full bg-warning-500 align-middle"
                  role="img" :title="spreadTitle(cell)" :aria-label="spreadTitle(cell)" :data-test="`spread-mark-${cell.account_code}`"></span>
              </td>
              <td role="cell" class="cell-name">{{ cell.name }}</td>
              <td v-for="k in AMOUNT_KEYS" :key="k" role="cell" class="cell-amount font-mono" :class="[`cell-${k}`, amountClass(cell, k)]"
                :data-test="`amount-${cell.account_code}-${k}`">
                <span v-if="compact && k !== 'ks'" class="cell-caption">{{ columns[k] }}</span>{{ format(cell[k]) }}
              </td>
            </tr>
          </template>
          <tr v-if="block.total" role="row" class="row-total" :data-test="block.total.test">
            <td role="cell" class="cell-label">{{ block.total.label }}</td>
            <td v-for="k in AMOUNT_KEYS" :key="k" role="cell" class="cell-amount font-mono" :class="`cell-${k}`">
              <span v-if="compact && k !== 'ks'" class="cell-caption">{{ columns[k] }}</span>{{ format(block.total.amounts[k]) }}
            </td>
          </tr>
        </template>
      </tbody>

      <tbody role="rowgroup" class="statement-foot">
        <tr v-for="(row, i) in foot" :key="i" role="row" :class="[`row-foot-${row.kind}`, footClass(row)]" :data-test="row.test">
          <td role="cell" class="cell-label" :class="{ 'cell-label-wide': row.amounts.ps === undefined }">{{ row.label }}</td>
          <template v-for="k in AMOUNT_KEYS" :key="k">
            <td v-if="row.amounts[k] !== undefined" role="cell" class="cell-amount font-mono" :class="`cell-${k}`">
              <span v-if="compact && k !== 'ks'" class="cell-caption">{{ columns[k] }}</span>{{ format(row.amounts[k]!) }}
            </td>
          </template>
        </tr>
      </tbody>
    </table>
  </section>
</template>

<style scoped>
/* Barvy stran jdou z tokenů, tmavý režim je přepíná v main.css. Linky jsou odvozené průhledností,
   protože světlé odstíny primary-200 a teal-200 nemají tmavou variantu. */
.tone-left { --bar: var(--color-side-left); --tone: var(--color-primary-700); --tint: var(--color-primary-50); --tint-strong: var(--color-primary-100); --line: color-mix(in srgb, var(--color-primary-500) 30%, transparent); }
.tone-right { --bar: var(--color-side-right); --tone: var(--color-teal-700); --tint: var(--color-teal-50); --tint-strong: var(--color-teal-100); --line: color-mix(in srgb, var(--color-teal-600) 35%, transparent); }
.tone-result { --bar: var(--color-side-result); --tone: var(--color-neutral-700); --tint: var(--color-neutral-50); --tint-strong: var(--color-neutral-100); --line: var(--color-neutral-300); }

.statement-card { min-width: 0; display: flex; flex-direction: column; border: 1px solid var(--line); border-radius: 0.75rem; overflow: hidden; font-size: 0.8125rem; line-height: 1.35; }
.statement-bar { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; padding: 0.6rem 0.9rem; background: var(--bar); color: #fff; }
.statement-table { display: flex; flex-direction: column; flex: 1; width: 100%; }
.statement-table > thead, .statement-table > tbody { display: flex; flex-direction: column; }
/* Vedle sebe: karty i tabulky přebírají řádky společné mřížky, činnosti a součty obou stran tak lícují. */
.statement-card.aligned { display: grid; grid-template-rows: subgrid; }
.aligned > .statement-table { display: grid; grid-template-rows: subgrid; grid-row: 2 / -1; }
.statement-foot { margin-top: auto; }

.statement-table tr { display: grid; grid-template-columns: var(--statement-columns); border-bottom: 1px solid var(--color-neutral-200); }
.statement-table th { padding: 0.45rem 0.5rem; font-size: 0.6875rem; font-weight: 600; line-height: 1.25; text-transform: uppercase; letter-spacing: 0.02em; color: var(--color-neutral-600); align-self: end; overflow-wrap: anywhere; }
.statement-table thead tr { background: var(--tint); border-bottom-color: var(--line); }
.statement-table td { padding: 0.4rem 0.5rem; min-width: 0; font-variant-numeric: tabular-nums; }
.cell-label { grid-column: span 2; }
.cell-label-wide { grid-column: span 5; }
.cell-full { grid-column: 1 / -1; }
.cell-amount { text-align: right; white-space: nowrap; }
.cell-account { display: flex; align-items: center; align-self: start; white-space: nowrap; }
.cell-name { overflow-wrap: anywhere; }

.row-section { color: var(--tone); font-weight: 600; text-transform: uppercase; letter-spacing: 0.03em; font-size: 0.75rem; }
.row-class { background: var(--tint-strong); font-weight: 600; border-bottom-color: var(--line) !important; }
.row-class .cell-label { color: var(--tone); }
.row-synthetic { font-weight: 600; }
.row-analytic { color: var(--color-neutral-600); font-size: 0.75rem; }
.row-synthetic:hover, .row-analytic:hover { background: var(--tint); }
.row-total { font-weight: 600; border-top: 1px solid var(--line); margin-top: auto; }
.row-foot-plain { font-weight: 600; color: var(--color-neutral-900); }
.row-foot-final { font-weight: 700; background: var(--tint-strong); border-top: 2px solid var(--tone); border-bottom-width: 0 !important; }
.row-foot-final td { padding-block: 0.6rem; }

.statement-toggle { display: flex; cursor: pointer; text-align: left; font: inherit; letter-spacing: inherit; text-transform: inherit; }
.chevron { display: inline-block; flex: none; width: 1rem; color: var(--tone); transition: transform 120ms; text-align: center; font-size: 0.75rem; }
.chevron.closed { transform: rotate(-90deg); }
.chevron-button { cursor: pointer; width: 1rem; flex: none; }
.chevron-space { width: 1rem; flex: none; }
.account-link { color: var(--tone); }
.account-link:hover { text-decoration: underline; }

.dense { font-size: 0.75rem; }
.dense .statement-table td { padding: 0.35rem 0.375rem; }
.dense .statement-table th { padding-inline: 0.375rem; font-size: 0.625rem; letter-spacing: 0; }
.dense .row-analytic { font-size: 0.71875rem; }

/* Úzké zobrazení: účet, název a konečný stav na prvním řádku, zbylé částky s popisky na druhém. */
.compact .statement-table tr { display: flex; flex-wrap: wrap; align-items: start; }
.compact .statement-table tr::after { content: ""; order: 2; flex-basis: 100%; }
.compact .statement-table td { order: 1; }
.compact .cell-label, .compact .cell-name, .compact .cell-full { flex: 1 1 0; }
.compact .statement-table :is(.cell-ps, .cell-month, .cell-ytd) { order: 3; flex: 1 1 0; align-self: end; padding-top: 0; font-size: 0.75rem; font-weight: 400; }
.compact .statement-table :is(.cell-ps, .cell-month) { text-align: left; }
.compact .statement-table .cell-ytd { flex-grow: 1.35; }
.compact .cell-caption { display: block; font-family: var(--font-sans); font-size: 0.6875rem; color: var(--color-neutral-600); white-space: normal; }

@media (prefers-reduced-motion: reduce) { .chevron { transition: none; } }
</style>
