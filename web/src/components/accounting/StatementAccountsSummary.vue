<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { YearEndTaxEstimate } from '@/api/accounting'
import { formatDate } from '@/composables/useFormat'

/**
 * Souhrnný pruh nad pohledem po účtech otevřeného roku: VH k datu výkazu, zaúčtovaný VH
 * do konce období a odhad před a po zdanění. Data jsou z téhož odhadu, který ukazuje blok
 * Odhad do konce roku pod tabulkou (stránka je předává, žádný další request ani výpočet).
 */
const props = defineProps<{
  estimate: YearEndTaxEstimate
  /** Den výkazu. */
  asOf: string
  /**
   * VH před zdaněním z tabulky. Bez můstku (výkaz ke konci období) je to VH k datu: s průběžným
   * rozlišením se od zaúčtovaného VH liší o úpravy, které deník nenese.
   */
  vhTable?: number | null
  /** Tabulka je s průběžným časovým rozlišením a odpisy. */
  accrualApplied: boolean
  format: (value: number | null | undefined) => string
}>()

const { t } = useI18n()

const bridge = computed(() => props.estimate.bridge ?? null)
const asOfDate = computed(() => formatDate(bridge.value?.as_of ?? props.asOf))
const endsOn = computed(() => formatDate(props.estimate.period.ends_on))
const vhAsOf = computed(() => bridge.value ? bridge.value.vh_as_of : (props.vhTable ?? props.estimate.vh_posted ?? null))
// Rozdíl obou čísel: zápisy s pozdějším datem, průběžné úpravy mimo deník, nebo obojí.
const noteKey = computed(() => {
  const b = bridge.value
  const cents = (value: number) => Math.round(value * 100)
  if (!b || cents(b.vh_posted) === cents(b.vh_as_of)) return null
  const posted = cents(b.vh_as_of_posted ?? b.vh_as_of)
  return cents(b.vh_posted) === posted ? 'note_off_ledger' : posted === cents(b.vh_as_of) ? 'note' : 'note_mixed'
})
const hasTax = computed(() => props.estimate.tax !== undefined && props.estimate.tax !== null)

function tone(value: number | null | undefined): string {
  return (value ?? 0) >= 0 ? 'text-success-700 dark:text-success-800' : 'text-danger-600 dark:text-danger-700'
}
</script>

<template>
  <section v-if="estimate.applicable" class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-3 mb-4" data-test="accounts-summary">
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
      <div class="rounded-md border border-neutral-200 p-3" data-test="accounts-summary-as-of">
        <div class="flex flex-wrap items-center gap-1.5 text-xs text-neutral-500">
          <span>{{ t('accounting.statement_accounts.summary.vh_as_of', { date: asOfDate }) }}</span>
          <span v-if="accrualApplied" class="text-[11px] font-semibold px-1.5 py-0.5 rounded bg-warning-100 text-warning-700 whitespace-nowrap"
            data-test="accounts-summary-spread-badge">
            {{ t('accounting.statement_accounts.summary.with_spread') }}
          </span>
        </div>
        <div class="text-lg font-semibold font-mono whitespace-nowrap" :class="tone(vhAsOf)">{{ format(vhAsOf) }}</div>
      </div>
      <div class="rounded-md border-2 border-primary-300 bg-primary-50 p-3" data-test="accounts-summary-posted">
        <div class="text-xs font-medium text-primary-800">{{ t('accounting.statement_accounts.summary.vh_posted', { date: endsOn }) }}</div>
        <div class="text-xl font-bold font-mono whitespace-nowrap" :class="tone(estimate.vh_posted)">{{ format(estimate.vh_posted) }}</div>
      </div>
      <div class="rounded-md border border-neutral-200 p-3" data-test="accounts-summary-before-tax">
        <div class="text-xs text-neutral-500">{{ t('accounting.statement_accounts.summary.before_tax') }}</div>
        <div class="text-lg font-semibold font-mono whitespace-nowrap" :class="tone(estimate.vh_before_tax)">{{ format(estimate.vh_before_tax) }}</div>
      </div>
      <div v-if="hasTax" class="rounded-md border border-neutral-200 p-3" data-test="accounts-summary-after-tax">
        <div class="text-xs text-neutral-500">{{ t('accounting.statement_accounts.summary.after_tax') }}</div>
        <div class="text-lg font-semibold font-mono whitespace-nowrap" :class="tone(estimate.vh_after_tax)">{{ format(estimate.vh_after_tax) }}</div>
      </div>
    </div>
    <p v-if="noteKey" class="mt-2 text-xs text-neutral-500" data-test="accounts-summary-note">
      {{ t(`accounting.statement_accounts.summary.${noteKey}`, { date: asOfDate, end: endsOn }) }}
    </p>
    <p class="mt-1 text-xs text-neutral-500" data-test="accounts-summary-estimate-note">{{ t('accounting.statement_accounts.summary.estimate_note') }}</p>
  </section>
</template>
