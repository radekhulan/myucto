<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { formatDate } from '@/composables/useFormat'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'

/**
 * Náprava nálezu „předchozí období není uzavřené", když předchozí období leží celé před
 * začátkem účetnictví. Uzávěrka ho neuzavře nikdy — vzniklo zaúčtováním dokladu se
 * starým datem. Postup: zrušit zaúčtování jeho dokladů (seznam s odkazy je v detailu
 * nálezu), doklad s překlepem v datu opravit a zaúčtovat znovu, prázdné období smazat.
 */
interface StrayMeta {
  period_id: number
  starts_on: string
  ends_on: string
  accounting_starts_on: string
  entry_count: number
  deletable: boolean
}

const props = defineProps<{ value: unknown }>()
const { t } = useI18n()

const year = computed(() => (props.value as { fiscal_year?: number } | null)?.fiscal_year ?? null)
const meta = computed<StrayMeta | null>(() => {
  const v = props.value as { before_accounting_start?: StrayMeta } | null
  const m = v?.before_accounting_start
  return m && typeof m.period_id === 'number' ? m : null
})
</script>

<template>
  <div v-if="meta" data-test="prior-period-stray"
    class="mt-1 text-left rounded-md border border-warning-200 bg-warning-50 dark:bg-warning-500/[0.06] px-3 py-2 text-warning-800 dark:text-warning-200 space-y-1.5">
    <p>{{ t('accounting.closing.prior_stray.explain', { year, start: formatDate(meta.accounting_starts_on) }) }}</p>
    <ol v-if="meta.entry_count > 0" class="list-decimal pl-4 space-y-0.5" data-test="prior-period-stray-steps">
      <li>{{ t('accounting.closing.prior_stray.step_unpost', { count: meta.entry_count }) }}</li>
      <li>{{ t('accounting.closing.prior_stray.step_redate') }}</li>
      <li>{{ t('accounting.closing.prior_stray.step_delete') }}</li>
    </ol>
    <p v-else>{{ t('accounting.closing.prior_stray.empty') }}</p>
    <div class="flex flex-wrap justify-end gap-2">
      <RouterLink :to="{ name: 'accounting-periods', query: { fiscal_year: year ?? undefined } }"
        :class="btnOutline(meta.deletable ? 'danger' : 'neutral')" class="whitespace-nowrap" data-test="prior-period-stray-periods">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="meta.deletable ? ICONS.trash : ICONS.calendar" /></svg>
        {{ meta.deletable ? t('accounting.closing.prior_stray.delete_link', { year }) : t('accounting.closing.prior_stray.periods_link') }}
      </RouterLink>
    </div>
  </div>
</template>
