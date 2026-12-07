<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { StatementLaterEntries, StatementUnmappedAccount } from '@/api/accounting'
import { formatDate } from '@/composables/useFormat'
import { ICONS, btnOutlineSm } from '@/components/ui/buttonStyles'

/**
 * Kontroly úplnosti výkazu s cestou k nápravě: zápisy po dni výkazu (zobrazit ke konci
 * období), účty, které výkaz nezařadil, a VH, který nesouhlasí se zůstatky výsledkových
 * účtů (obojí odkazem na zařazení účtů do výkazů).
 */
const props = defineProps<{
  checks: {
    profit_matches?: boolean
    unmapped_accounts?: StatementUnmappedAccount[]
    later_entries?: StatementLaterEntries | null | unknown
  }
  asOf: string
  periodId: number
  statementType: 'balance_sheet' | 'income_statement' | 'income_statement_purpose'
  format: (value: number) => string
}>()
const emit = defineEmits<{ 'show-period-end': [endsOn: string] }>()
const { t } = useI18n()

const later = computed(() => {
  const value = props.checks.later_entries
  return value && typeof value === 'object' && 'period_ends_on' in value ? value as StatementLaterEntries : null
})
const unmapped = computed(() => props.checks.unmapped_accounts ?? [])
const profitMismatch = computed(() => props.checks.profit_matches === false)
const mappingLink = computed(() => ({
  name: 'accounting-statement-mapping',
  query: { period_id: String(props.periodId), statement_type: props.statementType },
}))
</script>

<template>
  <div v-if="later" class="mb-3 rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-xs text-warning-800"
    data-test="statement-later-entries">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p>
        <strong>{{ t('accounting.statement_checks.later_title') }}</strong>
        {{ t('accounting.statement_checks.later_text', {
          as_of: formatDate(asOf),
          entries: later.entries,
          last: formatDate(later.last_date),
          effect: format(later.profit_effect),
        }) }}
      </p>
      <button type="button" :class="btnOutlineSm('warning')" class="whitespace-nowrap"
        data-test="statement-later-entries-show" @click="emit('show-period-end', later.period_ends_on)">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.calendar" /></svg>
        {{ t('accounting.statement_checks.later_show', { date: formatDate(later.period_ends_on) }) }}
      </button>
    </div>
  </div>

  <div v-if="unmapped.length || profitMismatch"
    class="mb-3 rounded-md border border-danger-500/30 bg-danger-50 px-3 py-2 text-xs text-danger-700"
    data-test="statement-unmapped">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <p v-if="unmapped.length">
          <strong>{{ t('accounting.statement_checks.unmapped_title') }}</strong>
          {{ t('accounting.statement_checks.unmapped_text') }}
        </p>
        <ul v-if="unmapped.length" class="mt-1 list-disc pl-5">
          <li v-for="a in unmapped" :key="a.account_id">
            <span class="font-mono">{{ a.account_code }}</span> {{ a.name }} ({{ format(a.balance) }})
          </li>
        </ul>
        <p v-if="profitMismatch" :class="unmapped.length ? 'mt-1' : ''" data-test="statement-profit-mismatch">
          <strong>{{ t('accounting.statement_checks.profit_mismatch_title') }}</strong>
          {{ t('accounting.statement_checks.profit_mismatch_text') }}
        </p>
      </div>
      <RouterLink :to="mappingLink" :class="btnOutlineSm('danger')" class="whitespace-nowrap" data-test="statement-unmapped-fix">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
        {{ t('accounting.statement_checks.open_mapping') }}
      </RouterLink>
    </div>
  </div>
</template>
