<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import StepPanel from '@/components/ui/StepPanel.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { formInput as input, formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import { formatDate } from '@/composables/useFormat'
import type { AccountingPeriod } from '@/api/accounting'
import type { SavingCost, SavingEvent, SavingPlan, SavingSource } from '@/api/nonprofitDppoTypes'
import NonprofitDppoReview from './NonprofitDppoReview.vue'
import { centsOf, type SavingsForm } from './nonprofitDppoForms'
import { dayAfter } from './nonprofitDppoPeriod'
const props = defineProps<{ /** Zdroje použitelné ve vybraném období a zdroje bez navazujícího období. */ sources: SavingSource[]; /** Zdroje, jejichž úspora se používá v jiném existujícím období. */ elsewhere: SavingSource[]; periods: AccountingPeriod[]; source?: SavingSource; cost?: SavingCost; reversible: SavingEvent[]; plan: SavingPlan | null; reviewOpen: boolean; writable: boolean; canManage: boolean; confirmPrimary: boolean; /** Zobrazené úspory čekají na nové načtení, nejde s nimi nic dělat. */ stale: boolean; locked: boolean; busy: boolean; uncertain: boolean; failed: boolean; /** Akce, které chybí údaje. */ incomplete: 'use' | 'reverse' | null; error?: string; notice?: string }>()
const form = defineModel<SavingsForm>('form', { required: true }), acknowledged = defineModel<boolean>('acknowledged', { required: true })
const emit = defineEmits<{ review: [reverse: boolean]; confirm: []; period: [id: number]; retry: [] }>()
const { t, locale } = useI18n()
function money(cents: string | number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(Number(cents) / 100) }
function range(period: { starts_on: string; ends_on: string }) { return `${formatDate(period.starts_on)} – ${formatDate(period.ends_on)}` }
function sourceLabel(s: SavingSource) { return `${range(s.source.basis.period)} · ${money(s.remaining_cents)}` }
function eventLabel(e: SavingEvent) {
 const used = props.source?.eligible_costs.find(c => c.cost_line_id === e.cost_line_id)
 const parts = used ? [formatDate(used.date), used.account_code, used.description, used.document_ref] : [props.source?.next_period ? range(props.source.next_period) : t('nonprofitDppo.usedCost')]
 return [...parts.filter(Boolean), money(e.amount_cents)].join(' · ')
}
const sourceYear = computed(() => props.periods.find(p => p.id === props.source?.source.period_id)?.fiscal_year)
const costs = computed(() => (props.source?.eligible_costs ?? []).map(c => ({ value: c.cost_line_id, label: [formatDate(c.date), c.account_code, c.description, c.document_ref].filter(Boolean).join(' · '), secondary: [money(c.available_cents), c.requires_nonbusiness_confirmation ? t('nonprofitDppo.economicActivity') : ''].filter(Boolean).join(' · '), keywords: c.date })))
/** Vyčerpaná úspora: další použití nejde zadat, jen zrušit dosavadní. */
const exhausted = computed(() => Boolean(props.source && Number(props.source.remaining_cents) <= 0))
const usable = computed(() => Boolean(props.source?.eligibility.ready && !props.source.void && !exhausted.value))
const used = computed(() => Boolean(props.source?.events.some(e => e.operation === 'use')))
/** Co doplnit; formulář použití i zrušení může mezitím zmizet a s ním i výzva. */
const incompleteText = computed(() => {
 if (props.incomplete === 'use' && usable.value) return t(props.cost?.requires_nonbusiness_confirmation ? 'nonprofitDppo.savingIncompleteActivity' : 'nonprofitDppo.savingIncomplete')
 return props.incomplete === 'reverse' && used.value ? t('nonprofitDppo.reverseIncomplete') : ''
})
const missing = (action: 'use' | 'reverse', value: string | number | boolean) => props.incomplete === action && (typeof value === 'string' ? !value.trim() : !value)
const following = (s: SavingSource) => props.periods.find(p => p.starts_on === dayAfter(s.source.basis.period.ends_on))
const actions = computed<ActionItem[]>(() => [
 { key: 'preview-use', label: t('nonprofitDppo.previewUse'), icon: 'eye', variant: 'primary', tier: 'secondary', show: Boolean(props.source) && !exhausted.value, disabled: props.locked || props.stale || !props.writable || !usable.value, run: () => emit('review', false) },
 { key: 'preview-reverse', label: t('nonprofitDppo.previewReverse'), icon: 'uturn', variant: 'danger', tier: 'secondary', show: used.value, disabled: props.locked || props.stale || !props.writable || !props.reversible.length, disabledReason: props.reversible.length ? undefined : t('nonprofitDppo.reverseNone'), run: () => emit('review', true) },
])
/** Rekapitulace před potvrzením; změna formuláře ji zavře, hodnoty proto platí. */
const recap = computed(() => {
 const plan = props.plan, f = form.value
 if (!plan || !props.source) return []
 const from = { key: 'source', label: t('nonprofitDppo.recap.source'), value: range(props.source.source.basis.period) }, amount = { key: 'amount', label: t('nonprofitDppo.recap.amount'), value: money(plan.amount_cents) }
 if (plan.operation === 'reverse_use') {
  const event = props.reversible.find(e => e.id === f.eventId)
  return [{ key: 'operation', label: t('nonprofitDppo.recap.operation'), value: t('nonprofitDppo.recap.reverse') }, from, { key: 'event', label: t('nonprofitDppo.reverseEvent'), value: event ? eventLabel(event) : '' }, amount, { key: 'reason', label: t('nonprofitDppo.reverseReason'), value: f.reverseReason }]
 }
 return [{ key: 'operation', label: t('nonprofitDppo.recap.operation'), value: t('nonprofitDppo.recap.use') }, from, { key: 'cost', label: t('nonprofitDppo.recap.cost'), value: costs.value.find(c => c.value === plan.cost_line_id)?.label ?? '' }, amount,
  { key: 'purpose', label: t('nonprofitDppo.purpose'), value: t(`nonprofitDppo.purposes.${f.purpose}`) }, { key: 'evidence', label: t('nonprofitDppo.evidence'), value: f.evidence },
  ...(props.cost?.requires_nonbusiness_confirmation ? [{ key: 'activity', label: t('nonprofitDppo.activityConfirmation.reason'), value: f.activityReason }] : [])]
})
const retry = computed<ActionItem[]>(() => [{ key: 'retry-savings', label: t('nonprofitDppo.savingsRetry'), icon: 'cycle', variant: 'neutral', tier: 'secondary', disabled: props.locked, run: () => emit('retry') }])
</script>
<template>
 <StepPanel data-step="savings" :title="t('nonprofitTaxProgress.steps.savings')" :description="sources.length ? t('nonprofitDppo.savingsHelp') : undefined" :error="error" :notice="notice">
  <template v-if="failed"><p role="alert" class="text-sm text-danger-700" data-test="savings-failed">{{ t('nonprofitDppo.savingsFailed') }}</p><ActionBar align-start :actions="retry" /></template>
  <template v-if="sources.length">
   <p v-if="source && usable && source.next_period && Number(source.remaining_cents) > 0" class="text-sm text-warning-700" data-test="saving-use-now">{{ t('nonprofitDppo.savingUseNow', { from: range(source.source.basis.period), to: range(source.next_period) }) }}</p>
   <div v-if="reversible.length" class="text-sm" data-test="savings-used"><p class="text-neutral-500">{{ t('nonprofitDppo.savingsUsed') }}</p><ul class="list-disc pl-5"><li v-for="e in reversible" :key="e.id" class="break-words">{{ eventLabel(e) }}</li></ul></div>
   <fieldset :disabled="locked || stale" class="min-w-0 space-y-4">
    <label :class="formLabel">{{ t('nonprofitDppo.savingSource') }}<select v-model.number="form.sourceId" data-field="source" :class="input"><option :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="s in sources" :key="s.source.id" :value="s.source.id">{{ sourceLabel(s) }}</option></select></label>
    <template v-if="source"><p v-if="source.void" class="text-warning-700">{{ t('nonprofitDppo.void') }}</p><p v-if="source.eligibility.message" class="text-sm" data-test="saving-reason">{{ source.eligibility.message }}</p>
     <div v-if="source.eligibility.sources_period" class="flex flex-wrap items-center gap-2 text-sm" data-test="saving-sources-period">
      <span>{{ t('nonprofitDppo.savingSourcesPeriod', { from: formatDate(source.eligibility.sources_period.starts_on), to: formatDate(source.eligibility.sources_period.ends_on) }) }}</span>
      <RouterLink :to="{ name: 'accounting-nonprofit-tax', params: { id: String(source.eligibility.sources_period.id) }, query: { findings: '1' } }" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="saving-sources-findings"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.search" /></svg>{{ t('accounting.closing.income_tax.nonprofit_sources_fix') }}</RouterLink>
     </div>
     <div v-if="source.next_period_missing_from && !source.void" class="space-y-2 rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="next-period-missing">
      <p class="font-medium">{{ t('nonprofitDppo.nextPeriodMissing.title', { date: formatDate(source.next_period_missing_from) }) }}</p>
      <ul class="list-disc space-y-1 pl-5"><li>{{ t('nonprofitDppo.nextPeriodMissing.continues') }}</li><li>{{ t('nonprofitDppo.nextPeriodMissing.ended') }}</li></ul>
      <div class="flex flex-wrap gap-2">
       <RouterLink :to="{ name: 'accounting-periods' }" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="next-period-open"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.calendar" /></svg>{{ t('nonprofitDppo.nextPeriodMissing.openPeriods') }}</RouterLink>
       <RouterLink v-if="sourceYear" :to="{ name: 'reports-income-tax', query: { type: 'po', year: String(sourceYear), tab: 'nahled' } }" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="source-return-open"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.doc" /></svg>{{ t('nonprofitDppo.nextPeriodMissing.openReturn') }}</RouterLink>
      </div>
     </div>
     <div v-if="usable" class="grid gap-4 md:grid-cols-2" data-test="saving-use-form">
      <div :class="[formLabel, 'md:col-span-2']"><span>{{ t('nonprofitDppo.cost') }}<RequiredMark /></span><SearchableSelect :model-value="form.costId || null" :options="costs" data-field="cost" class="mt-1" :invalid="missing('use', form.costId)" :aria-label="t('nonprofitDppo.cost')" :placeholder="t('nonprofitDppo.choose')" :no-results-label="t('nonprofitDppo.costNone')" :clear-label="t('nonprofitDppo.costClear')" :disabled="locked || stale" wrap-options @update:model-value="value => { form.costId = value ?? 0 }" /><FieldNote :error="missing('use', form.costId) ? t('nonprofitTaxJ6.fieldRequired') : null" /></div>
      <label :class="formLabel"><span>{{ t('nonprofitDppo.amount') }}<RequiredMark /></span><input v-model="form.amount" data-field="amount" inputmode="decimal" :aria-invalid="incomplete === 'use' && !centsOf(form.amount) || undefined" :class="input" /></label>
      <label :class="formLabel"><span>{{ t('nonprofitDppo.purpose') }}<RequiredMark /></span><select v-model="form.purpose" data-field="purpose" :aria-invalid="missing('use', form.purpose) || undefined" :class="input"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in cost?.allowed_purposes || []" :key="value" :value="value">{{ t(`nonprofitDppo.purposes.${value}`) }}</option></select></label>
      <label :class="[formLabel, 'md:col-span-2']"><span>{{ t('nonprofitDppo.evidence') }}<RequiredMark /></span><textarea v-model="form.evidence" data-field="use-evidence" :aria-invalid="missing('use', form.evidence) || undefined" :class="textarea" /><FieldNote :error="missing('use', form.evidence) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
      <div v-if="cost?.requires_nonbusiness_confirmation" class="space-y-3 rounded-md bg-warning-50 px-3 py-2 md:col-span-2" data-test="activity-confirmation">
       <p class="text-sm text-warning-800">{{ t('nonprofitDppo.activityConfirmation.help') }}</p>
       <label class="flex items-start gap-2 text-sm"><input v-model="form.activityConfirmed" data-field="activity-confirmed" type="checkbox" class="mt-1" :aria-invalid="missing('use', form.activityConfirmed) || undefined" /><span>{{ t('nonprofitDppo.activityConfirmation.confirm') }}<RequiredMark /></span></label>
       <label :class="formLabel"><span>{{ t('nonprofitDppo.activityConfirmation.reason') }}<RequiredMark /></span><textarea v-model="form.activityReason" data-field="activity-reason" maxlength="2000" :aria-invalid="missing('use', form.activityReason) || undefined" :class="textarea" /><FieldNote :error="missing('use', form.activityReason) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label>
      </div>
     </div>
     <div v-if="used" class="grid gap-4 md:grid-cols-2"><label :class="formLabel"><span>{{ t('nonprofitDppo.reverseEvent') }}<RequiredMark /></span><select v-model.number="form.eventId" data-field="event" :aria-invalid="missing('reverse', form.eventId) || undefined" :class="input"><option :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="e in reversible" :key="e.id" :value="e.id">{{ eventLabel(e) }}</option></select></label><label :class="formLabel"><span>{{ t('nonprofitDppo.reverseReason') }}<RequiredMark /></span><textarea v-model="form.reverseReason" data-field="reverse-reason" :aria-invalid="missing('reverse', form.reverseReason) || undefined" :class="textarea" /><FieldNote :error="missing('reverse', form.reverseReason) ? t('nonprofitTaxJ6.fieldRequired') : null" /></label></div>
    </template>
   </fieldset>
   <p v-if="incompleteText" role="status" class="text-sm text-warning-700" data-test="saving-incomplete">{{ incompleteText }}</p>
   <ActionBar align-start :actions="actions" />
   <p v-if="source && !canManage" class="text-sm text-neutral-500">{{ t('nonprofitDppo.savingsNoRight') }}</p>
   <ul v-if="source?.cost_findings?.length" class="list-disc space-y-1 pl-5"><li v-for="finding in source.cost_findings" :key="`${finding.cost_line_id}:${finding.code}`">{{ finding.message }}</li></ul>
   <NonprofitDppoReview v-if="reviewOpen" :rows="recap" v-model:acknowledged="acknowledged" :busy="busy" :locked="locked" :uncertain="uncertain" :primary="confirmPrimary" :can-confirm="canManage" @confirm="emit('confirm')" />
  </template>
  <ul v-if="elsewhere.length" class="space-y-2 text-sm" data-test="savings-elsewhere">
   <li v-for="s in elsewhere" :key="s.source.id" class="flex flex-wrap items-center gap-2">
    <span v-if="s.void">{{ range(s.source.basis.period) }} · {{ t('nonprofitDppo.void') }}</span>
    <span v-else>{{ t('nonprofitDppo.savingElsewhere', { from: range(s.source.basis.period), to: range(following(s)!) }) }}</span>
    <button type="button" :class="[btnOutline('neutral'), 'whitespace-nowrap']" :disabled="locked" data-test="saving-switch" @click="emit('period', following(s)!.id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.calendar" /></svg>{{ t('nonprofitDppo.savingSwitch') }}</button>
   </li>
  </ul>
 </StepPanel>
</template>
