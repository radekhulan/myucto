<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import type {
  J6ActivityGroupRow, J6AssessmentRef, J6CoverageRow, J6LineContext, J6DecisionRecordRow, J6FrozenKind, J6FundingHistoryRow, J6FundingReferenceRow, J6PreviewKind, J6ResultRow, J6UsageRow,
} from '@/api/nonprofitTaxJ6Types'
import { activityKindLabel, dateLabel, journalLineLabel, methodLabel, money, regimeLabel, titleLabel } from './j6Labels'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

/**
 * Stránka náhledu nebo zmrazeného posouzení jako tabulka (na mobilu karty) s přeloženými sloupci
 * a souhrnem v dlaždicích. Nic nepočítá: řádky i souhrn jsou výstup kalkulátoru ze serveru.
 */
const props = defineProps<{
  kind: J6PreviewKind | J6FrozenKind
  rows: Record<string, unknown>[]
  /** Souhrn posouzení (J6AuthoritativeCalculator::summary); bez něj se dlaždice nevykreslí. */
  summary?: Record<string, unknown> | null
  activityKinds?: DimensionValue[]
  /** Doklad, popis a datum řádků, na které stránka odkazuje (mapa `lines` stránky podle současného deníku). */
  lines?: Record<string, J6LineContext>
  /** Rok a revize posouzení, na která stránka odkazuje (mapa `assessments` stránky). */
  assessments?: Record<string, J6AssessmentRef>
  /** Jen dlaždice souhrnu, bez tabulky řádků. */
  summaryOnly?: boolean
}>()
const { t, te, locale } = useI18n()

interface Column { key: string; label: string; value: (row: Record<string, unknown>) => string; amount?: boolean; hint?: (row: Record<string, unknown>) => string }

const kinds = computed(() => new Map((props.activityKinds ?? []).map(kind => [String(kind.id), kind])))
const amount = (value: unknown) => money(locale.value, typeof value === 'number' ? value : null)
const kindName = (id: unknown) => id === null || id === undefined || id === '' ? '' : activityKindLabel(t, kinds.value.get(String(id)), String(id))
const lineLabel = (id: unknown) => typeof id === 'string' ? journalLineLabel(t, locale.value, id, props.lines?.[id]) : String(id ?? '')
/** Otisk důkazu pokrytí: v buňce jen stav, celý otisk v nápovědě (pro kontrolu proti exportu důkazu). */
const proof = (value: unknown) => typeof value === 'string' && value !== '' ? t('nonprofitTaxJ6.previewColumns.proven') : t('nonprofitTaxJ6.previewColumns.notProven')
const proofHint = (value: unknown) => typeof value === 'string' ? value : ''
/** Posouzení jiného roku podle mapy `assessments` stránky: rok a revize místo interního id. */
const assessmentLabel = (id: unknown) => {
  const ref = props.assessments?.[String(id)]
  return ref ? t('nonprofitTaxJ6.previewColumns.assessmentRef', { year: fiscalPeriodLabel(ref.fiscal_year), revision: ref.revision_no }) : t('nonprofitTaxJ6.previewColumns.assessmentUnknown')
}
const yesNo = (value: unknown) => t(value ? 'nonprofitTaxJ6.yes' : 'nonprofitTaxJ6.no')
const col = (key: string, label: string, value: Column['value'], money = false): Column => ({ key, label: t('nonprofitTaxJ6.previewColumns.' + label), value, amount: money })

function resultColumns(): Column[] {
  const row = (r: Record<string, unknown>) => r as unknown as J6ResultRow
  return [
    col('date', 'date', r => dateLabel(locale.value, row(r).date)),
    col('account', 'account', r => row(r).account_code + ' · ' + t('nonprofitTaxJ6.source.kinds.' + row(r).kind)),
    col('activity', 'activityKind', r => kindName(row(r).activity_kind_id)),
    col('title', 'title', r => titleLabel(t, te, row(r).decision?.title)),
    col('regime', 'regime', r => regimeLabel(t, te, row(r).classification?.regime)),
    col('method', 'method', r => methodLabel(t, te, row(r).classification?.method)),
    col('amount', 'amount', r => amount(row(r).amount_cents), true),
    col('deductible', 'deductible', r => amount(row(r).deductible_cents), true),
    col('adjustment', 'adjustment', r => amount(row(r).adjustment_cents), true),
    col('funded', 'fundedExcluded', r => amount(row(r).funded_excluded_cents), true),
  ]
}
const columns = computed<Column[]>(() => {
  switch (props.kind) {
    case 'result': return resultColumns()
    case 'funding_reference': return [
      ...resultColumns().filter(column => !['deductible', 'adjustment', 'funded'].includes(column.key)),
      col('assessment', 'assessment', r => assessmentLabel((r as unknown as J6FundingReferenceRow).reference_assessment_id)),
      col('current', 'current', r => yesNo((r as unknown as J6FundingReferenceRow).reference_current)),
    ]
    case 'activity': {
      const row = (r: Record<string, unknown>) => r as unknown as J6ActivityGroupRow
      return [
        col('activity', 'activityKind', r => kindName(row(r).activity_kind_id)),
        col('cohort', 'cohort', r => row(r).cohort || t('nonprofitTaxJ6.previewColumns.noCohort')),
        col('revenue', 'revenue', r => amount(row(r).revenue_cents), true),
        col('cost', 'cost', r => amount(row(r).cost_cents), true),
        col('contribution', 'contribution', r => amount(row(r).contribution_cents), true),
        col('regime', 'regime', r => regimeLabel(t, te, row(r).regime)),
      ]
    }
    case 'usage':
    case 'funding_history': {
      const row = (r: Record<string, unknown>) => r as unknown as J6FundingHistoryRow
      const base = [
        col('anchor', 'anchor', r => lineLabel(row(r).anchor)),
        col('member', 'member', r => lineLabel(row(r).member_id)),
        col('net', 'netSource', r => amount(row(r).net_source_cents), true),
        col('prior', 'priorDrawdown', r => amount(row(r).prior_drawdown_cents), true),
        col('drawdown', 'drawdown', r => amount(row(r).drawdown_cents), true),
        col('remaining', 'remaining', r => amount((r as unknown as J6UsageRow).remaining_cents), true),
      ]
      return props.kind === 'usage' ? base : [...base, col('assessment', 'assessment', r => assessmentLabel(row(r).assessment_id)), col('current', 'current', r => yesNo(row(r).current))]
    }
    case 'coverage': {
      const row = (r: Record<string, unknown>) => r as unknown as J6CoverageRow
      return [
        col('source', 'source', r => lineLabel(row(r).source_id)),
        { ...col('result', 'resultHash', r => proof(row(r).result_row_hash)), hint: r => proofHint(row(r).result_row_hash) },
        { ...col('decision', 'decisionHash', r => proof(row(r).decision_record_hash)), hint: r => proofHint(row(r).decision_record_hash) },
        { ...col('coverage', 'coverageHash', r => proof(row(r).coverage_record_hash)), hint: r => proofHint(row(r).coverage_record_hash) },
      ]
    }
    default: {
      const row = (r: Record<string, unknown>) => r as unknown as J6DecisionRecordRow
      return [
        col('record', 'record', r => t('nonprofitTaxJ6.previewColumns.records.' + row(r).record_kind)),
        col('subject', 'subject', r => decisionSubject(row(r))),
        col('title', 'title', r => titleLabel(t, te, typeof row(r).payload?.title === 'string' ? row(r).payload!.title as string : '')),
        col('evidence', 'evidence', r => typeof row(r).payload?.evidence === 'string' ? row(r).payload!.evidence as string : ''),
      ]
    }
  }
})
function decisionSubject(row: J6DecisionRecordRow): string {
  if (row.record_kind === 'activity') return kindName(row.activity_kind_id)
  if (row.record_kind === 'source') return lineLabel(row.source_id)
  if (row.record_kind === 'funding_link') return lineLabel(row.source_id) + ' → ' + lineLabel(row.cost_id)
  const pool = t('nonprofitTaxJ6.funding.poolKinds.' + (row.pool_kind ?? 'revenue')) + ' · ' + lineLabel(row.anchor)
  return row.record_kind === 'funding_member' ? pool + ' ← ' + lineLabel(row.member_id) : pool
}

const tiles = computed(() => {
  const summary = props.summary
  if (!summary) return []
  return (['accounting_result_cents', 'excluded_revenue_cents', 'cost_addbacks_cents', 'assessed_result_cents'] as const)
    .filter(key => typeof summary[key] === 'number')
    .map(key => ({ key, label: t('nonprofitTaxJ6.summary.' + key), value: amount(summary[key]) }))
})
const counts = computed(() => {
  const summary = props.summary
  if (!summary) return []
  // Bez `decision_record_count`: sčítá řádky, činnosti i financování dohromady, takže vedle počtu řádků mátl.
  return (['source_row_count', 'activity_group_count', 'funding_usage_count'] as const)
    .filter(key => typeof summary[key] === 'number')
    .map(key => t('nonprofitTaxJ6.summary.' + key, { count: summary[key] as number }, summary[key] as number))
})
</script>

<template>
  <div class="space-y-3">
    <div v-if="tiles.length" data-test="j6-summary" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <div v-for="tile in tiles" :key="tile.key" :data-test="'j6-summary-' + tile.key" class="rounded-lg border border-neutral-200 bg-surface p-3">
        <p class="text-xs text-neutral-500">{{ tile.label }}</p>
        <p class="mt-1 font-mono text-lg font-semibold" :class="tile.key === 'assessed_result_cents' ? 'text-primary-700' : ''">{{ tile.value }}</p>
      </div>
    </div>
    <p v-if="counts.length" class="text-xs text-neutral-500">{{ counts.join(' · ') }}</p>

    <template v-if="!summaryOnly">
    <div class="space-y-2 md:hidden">
      <article v-for="(row, index) in rows" :key="'card:' + index" :data-test="'preview-card-' + kind" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm">
        <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
          <template v-for="column in columns" :key="column.key">
            <dt class="text-xs text-neutral-500">{{ column.label }}</dt>
            <dd :class="column.amount ? 'text-right font-mono' : ''" :title="column.hint?.(row) || undefined">{{ column.value(row) || '—' }}</dd>
          </template>
        </dl>
      </article>
    </div>
    <div class="hidden md:block overflow-x-auto rounded-lg border border-neutral-200 bg-surface shadow-sm">
      <table class="w-full text-sm" :data-test="'preview-table-' + kind">
        <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500">
          <tr><th v-for="column in columns" :key="column.key" class="px-3 py-2 font-medium" :class="column.amount ? 'text-right' : 'text-left'">{{ column.label }}</th></tr>
        </thead>
        <tbody class="divide-y divide-neutral-100">
          <tr v-for="(row, index) in rows" :key="index" :data-test="'preview-row-' + kind" class="hover:bg-neutral-50">
            <td v-for="column in columns" :key="column.key" class="px-3 py-2" :title="column.hint?.(row) || undefined" :class="column.amount ? 'text-right font-mono whitespace-nowrap' : ''">{{ column.value(row) || '—' }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-if="!rows.length" class="text-sm text-neutral-600">{{ t(kind === 'activity' ? 'nonprofitTaxJ6.previewColumns.noGroups' : 'nonprofitTaxJ6.empty') }}</p>
    </template>
  </div>
</template>
