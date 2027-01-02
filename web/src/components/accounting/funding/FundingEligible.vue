<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import type { FundingReasonCode, FundingWorkSource, FundingWorkTotals } from '@/api/nonprofitFundingWork'
import { percentText, SOURCE_REASONS, useFundingMoney } from './fundingDimensions'

/** Uznatelná dotace zdroje z dimenzí nebo s položkami rozpočtu: omezení, které rozhodlo, a kolik se vrací nebo doplácí. */
const props = defineProps<{ source: FundingWorkSource; totals: FundingWorkTotals; busy: boolean; editable: boolean }>()
const emit = defineEmits<{ reason: [code: FundingReasonCode] }>()
const { t } = useI18n()
const money = useFundingMoney()
const d = computed(() => (props.totals.dimension ?? props.totals.eligible)!)
/** Seznam omezení uznatelné dotace; další omezení přibude jako řádek. */
const limits = computed(() => {
 const rows: Array<{ key: 'granted' | 'share' | 'funded'; label: string; cents: number }> = [{ key: 'granted', label: t('nonprofitFunding.work.budget'), cents: props.totals.budget_cents }]
 if (d.value.share_cents !== null) rows.push({ key: 'share', cents: d.value.share_cents, label: props.source.max_share_percent != null ? t('nonprofitFunding.dim.limitPercent', { percent: percentText(props.source.max_share_percent) }) : t('nonprofitFunding.dim.limitBudget', { amount: money(props.source.action_budget_cents) }) })
 rows.push({ key: 'funded', label: t(d.value.items ? 'nonprofitFunding.items.limited' : 'nonprofitFunding.dim.funded'), cents: d.value.limited_cents ?? d.value.claimed_cents })
 return rows
})
/** Podmínky zdroje opraví jen ten, kdo ho smí upravit; jinak není co ukázat. */
const canShow = (code: FundingReasonCode) => props.editable || code === 'income_review' || !SOURCE_REASONS.includes(code)
const open = computed(() => d.value.reasons.filter(r => r.open))
const info = computed(() => d.value.reasons.filter(r => !r.open))
</script>

<template>
 <div class="mt-5 grid gap-5 border-t border-neutral-100 pt-4 text-sm md:grid-cols-2" data-section="eligible">
  <div>
   <dl class="space-y-1">
    <div class="flex flex-wrap items-baseline justify-between gap-2 pb-1 font-semibold"><dt>{{ t(d.final ? 'nonprofitFunding.dim.eligible' : 'nonprofitFunding.dim.eligibleSoFar') }}</dt><dd class="font-mono text-base tabular-nums" data-total="eligible">{{ money(d.eligible_cents) }}</dd></div>
    <div v-for="l in limits" :key="l.key" class="flex flex-wrap items-baseline justify-between gap-2 pl-3 text-neutral-600" :data-limit="l.key"><dt>{{ l.label }}<span v-if="d.decided_by.includes(l.key)" class="ml-2 text-xs font-medium text-primary-700" data-decided>{{ t('nonprofitFunding.dim.decided') }}</span></dt><dd class="font-mono tabular-nums">{{ money(l.cents) }}</dd></div>
    <div v-if="d.final" class="flex flex-wrap items-baseline justify-between gap-2 pt-2 font-semibold"><dt>{{ t(d.pay_cents ? 'nonprofitFunding.dim.toPay' : 'nonprofitFunding.dim.toReturn') }}</dt><dd class="font-mono text-base tabular-nums" data-total="difference">{{ money(d.pay_cents || d.return_cents) }}</dd></div>
    <div v-else class="flex flex-wrap items-baseline justify-between gap-2 pt-2 font-semibold"><dt>{{ t('nonprofitFunding.dim.toReturn') }}</dt><dd class="font-normal text-warning-700" data-total="difference">{{ t('nonprofitFunding.dim.notFinal') }}</dd></div>
   </dl>
   <p v-if="d.exceeded_cents > 0" class="mt-2 text-xs text-neutral-500" data-field="exceeded">{{ t('nonprofitFunding.dim.exceeded', { amount: money(d.exceeded_cents) }) }}</p>
   <p class="mt-2 text-xs text-neutral-500">{{ t('nonprofitFunding.dim.differenceHelp') }}</p>
  </div>
  <!-- Na telefonu je název nad částkami jako v náhledu změny. -->
  <table v-if="d.items" class="w-full self-start text-sm md:order-last md:col-span-2" data-section="items">
   <caption class="pb-1 text-left font-medium">{{ t('nonprofitFunding.items.section') }}</caption>
   <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500"><tr class="grid grid-cols-3 sm:table-row"><th scope="col" class="sr-only text-left font-medium sm:not-sr-only sm:px-3 sm:py-2">{{ t('nonprofitFunding.items.item') }}</th><th scope="col" class="px-2 py-2 text-right font-medium sm:px-3">{{ t('nonprofitFunding.items.claimed') }}</th><th scope="col" class="px-2 py-2 text-right font-medium sm:px-3">{{ t('nonprofitFunding.items.limit') }}</th><th scope="col" class="px-2 py-2 text-right font-medium sm:px-3">{{ t('nonprofitFunding.items.left') }}</th></tr></thead>
   <tbody class="divide-y divide-neutral-100">
    <tr v-for="(i, index) in d.items" :key="index" class="grid grid-cols-3 sm:table-row" :data-item="index"><th scope="row" class="col-span-3 break-words px-2 pt-2 text-left font-normal sm:px-3 sm:py-2">{{ i.title }}<span class="block text-xs text-neutral-500">{{ t('nonprofitFunding.work.accountsShort') }} <span class="font-mono">{{ i.account_prefixes.join(', ') }}</span></span></th><td class="whitespace-nowrap px-2 py-2 text-right font-mono tabular-nums sm:px-3">{{ money(i.claimed_cents) }}</td><td class="whitespace-nowrap px-2 py-2 text-right font-mono tabular-nums sm:px-3">{{ money(i.limit_cents) }}</td><td class="px-2 py-2 text-right sm:px-3" :class="i.over_cents ? 'text-warning-700' : ''" data-field="item-left"><template v-if="i.over_cents">{{ t('nonprofitFunding.items.over') + ' ' }}</template><span class="whitespace-nowrap font-mono tabular-nums">{{ money(i.over_cents || i.remaining_cents) }}</span></td></tr>
    <tr class="grid grid-cols-3 text-neutral-600 sm:table-row" data-item="outside"><th scope="row" class="col-span-3 px-2 pt-2 text-left font-normal sm:px-3 sm:py-2">{{ t('nonprofitFunding.items.outside') }}</th><td class="whitespace-nowrap px-2 py-2 text-right font-mono tabular-nums sm:px-3">{{ money(d.outside_cents) }}</td><td class="px-2 py-2 text-right sm:px-3">—</td><td class="px-2 py-2 text-right sm:px-3">—</td></tr>
   </tbody>
  </table>
  <div v-if="open.length || info.length" class="space-y-3">
   <div v-if="open.length" data-section="open-reasons">
    <p class="mb-1 font-medium text-warning-700">{{ t('nonprofitFunding.dim.openReasons') }}</p>
    <ul class="space-y-2"><li v-for="r in open" :key="r.code" class="flex flex-wrap items-start justify-between gap-2" :data-reason="r.code"><span class="min-w-0 flex-1 text-neutral-700">{{ t(`nonprofitFunding.dim.reason_${r.code}`) }}<span class="block text-xs text-neutral-500">{{ t('nonprofitFunding.dim.reasonCount', { count: r.count }) }}<template v-if="r.cents"> · {{ money(r.cents) }}</template></span></span><button v-if="canShow(r.code)" type="button" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" :disabled="busy" data-action="show-reason" @click="emit('reason', r.code)"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.eye" /></svg>{{ t('nonprofitFunding.dim.show') }}</button></li></ul>
   </div>
   <ul v-if="info.length" class="space-y-1 text-xs text-neutral-500" data-section="info-reasons"><li v-for="r in info" :key="r.code" :data-reason="r.code">{{ t(`nonprofitFunding.dim.info_${r.code}`, { amount: money(r.cents) }) }}</li></ul>
  </div>
 </div>
</template>
