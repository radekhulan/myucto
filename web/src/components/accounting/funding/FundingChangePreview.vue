<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatDate } from '@/composables/useFormat'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import type { FundingDecision, FundingPreviewException, FundingWorkPreview, FundingWorkTotals } from '@/api/nonprofitFundingWork'
import { useFundingMoney } from './fundingDimensions'

/** Náhled uložení zdroje: částky před a po, osud vazeb a ručních částek. Rozhoduje se jen tam, kde to server sám neví. */
const props = defineProps<{ preview: FundingWorkPreview; decisions: Record<string, FundingDecision> }>()
const emit = defineEmits<{ decide: [decisions: Record<string, FundingDecision>] }>()
const { t } = useI18n()
const money = useFundingMoney()

const rows = computed(() => {
 const pick: Array<[string, (x: FundingWorkTotals) => number | null | undefined]> = [
  ['funded', x => x.allocated_cents], ['action', x => x.dimension?.action_cents], ['eligible', x => x.dimension?.eligible_cents],
 ]
 return pick.map(([key, get]) => {
  const before = props.preview.before ? get(props.preview.before) : null, after = get(props.preview.after)
  return { key, before, after, change: before != null && after != null ? after - before : null }
 }).filter(r => r.before != null || r.after != null)
})
const document = (x: FundingPreviewException) => x.document?.document_symbol || (x.document ? `#${x.document.id}` : x.document_key.replace(/^.*:/, '#'))
const keys = (kind: 'keep' | 'remove') => props.preview.exceptions.filter(x => kind === 'remove' || !x.keep_blocked).map(x => `x${x.exception_id}`)
function choose(list: string[], decision: FundingDecision) { emit('decide', { ...props.decisions, ...Object.fromEntries(list.map(k => [k, decision])) }) }
</script>

<template>
 <div class="space-y-4" data-section="change-preview">
  <table class="w-full text-sm" data-section="preview-totals">
   <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500"><tr><th class="px-3 py-2 text-left font-medium"><span class="sr-only">{{ t('common.amount') }}</span></th><th class="px-3 py-2 text-right font-medium">{{ t('nonprofitFunding.dim.before') }}</th><th class="px-3 py-2 text-right font-medium">{{ t('nonprofitFunding.dim.after') }}</th><th class="px-3 py-2 text-right font-medium">{{ t('nonprofitFunding.dim.change') }}</th></tr></thead>
   <tbody class="divide-y divide-neutral-100"><tr v-for="r in rows" :key="r.key" :data-row="r.key"><th scope="row" class="px-3 py-2 text-left font-normal">{{ t(`nonprofitFunding.dim.${r.key}`) }}</th><td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ money(r.before) }}</td><td class="whitespace-nowrap px-3 py-2 text-right font-mono font-medium tabular-nums">{{ money(r.after) }}</td><td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ money(r.change) }}</td></tr></tbody>
  </table>

  <section v-if="preview.links.length" data-section="preview-links">
   <h4 class="text-sm font-semibold">{{ t('nonprofitFunding.dim.linksTitle') }}</h4>
   <p class="mb-2 text-xs text-neutral-500">{{ t('nonprofitFunding.dim.linksHelp') }}</p>
   <ul class="max-h-72 divide-y divide-neutral-100 overflow-y-auto rounded-lg border border-neutral-200 text-sm">
    <li v-for="l in preview.links" :key="l.allocation_id" class="flex flex-wrap items-start justify-between gap-2 p-3" :data-link="l.allocation_id">
     <span class="min-w-0">{{ formatDate(l.date) }} · {{ l.document_no || '—' }} · <span class="font-mono">{{ l.account_code }}</span> · {{ money(l.amount_cents) }}
      <span class="block text-xs" :class="l.review_reason ? 'text-warning-700' : 'text-neutral-500'">{{ l.review_reason ? t(`nonprofitFunding.dim.linkReview`) : t(`nonprofitFunding.dim.outcome_${l.outcome}`, { amount: money(l.dimension_cents) }) }}</span></span>
     <fieldset v-if="l.review_reason" class="flex flex-wrap gap-3"><legend class="sr-only">{{ t('nonprofitFunding.dim.decide') }}</legend><label v-for="d in (['keep', 'remove'] as const)" :key="d" class="flex items-center gap-1.5 whitespace-nowrap"><input type="radio" :name="`l${l.allocation_id}`" :value="d" :checked="decisions[`l${l.allocation_id}`] === d" :data-decision="d" @change="choose([`l${l.allocation_id}`], d)" />{{ t(`nonprofitFunding.dim.link_${d}`) }}</label></fieldset>
    </li>
   </ul>
  </section>

  <section v-if="preview.exceptions.length" data-section="preview-exceptions">
   <h4 class="text-sm font-semibold">{{ t('nonprofitFunding.dim.exceptionsTitle') }}</h4>
   <p class="mb-2 text-xs text-neutral-500">{{ t(preview.after.dimension ? 'nonprofitFunding.dim.exceptionsHelp' : 'nonprofitFunding.dim.exceptionsOffHelp') }}</p>
   <div v-if="preview.exceptions.length > 1" class="mb-2 flex flex-wrap gap-2"><button v-if="keys('keep').length" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-action="keep-all" @click="choose(keys('keep'), 'keep')"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.check" /></svg>{{ t('nonprofitFunding.dim.keepAll') }}</button><button type="button" :class="[btnOutlineSm('danger'), 'whitespace-nowrap']" data-action="remove-all" @click="choose(keys('remove'), 'remove')"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.trash" /></svg>{{ t('nonprofitFunding.dim.removeAll') }}</button></div>
   <ul class="max-h-72 divide-y divide-neutral-100 overflow-y-auto rounded-lg border border-neutral-200 text-sm">
    <li v-for="x in preview.exceptions" :key="x.exception_id" class="flex flex-wrap items-start justify-between gap-2 p-3" :data-exception="x.exception_id">
     <span class="min-w-0">{{ document(x) }} · <span class="font-mono">{{ x.account_code }}</span> · {{ t('nonprofitFunding.dim.counted', { before: money(x.before_cents), after: money(x.after_cents) }) }}
      <span v-if="x.action_cents != null" class="block text-xs text-neutral-500">{{ t('nonprofitFunding.dim.countedAction', { before: money(x.action_before_cents), after: money(x.action_after_cents) }) }}</span>
      <span v-if="x.reason" class="block text-xs text-neutral-500">{{ x.reason }}</span>
      <span v-if="x.keep_blocked" class="block text-xs text-warning-700" data-field="blocked">{{ t(`nonprofitFunding.dim.blocked_${x.keep_blocked}`) }}</span></span>
     <fieldset class="flex flex-wrap gap-3"><legend class="sr-only">{{ t('nonprofitFunding.dim.decide') }}</legend><label v-for="d in (['keep', 'remove'] as const)" :key="d" class="flex items-center gap-1.5 whitespace-nowrap" :class="d === 'keep' && x.keep_blocked ? 'text-neutral-400' : ''"><input type="radio" :name="`x${x.exception_id}`" :value="d" :checked="decisions[`x${x.exception_id}`] === d" :disabled="d === 'keep' && !!x.keep_blocked" :data-decision="d" @change="choose([`x${x.exception_id}`], d)" />{{ t(`nonprofitFunding.dim.exception_${d}`) }}</label></fieldset>
    </li>
   </ul>
  </section>
 </div>
</template>
