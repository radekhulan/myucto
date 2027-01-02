<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'
import type { FundingWorkGroup } from '@/api/nonprofitFundingWork'
import { groupDocument, groupLink, groupReasons, useAssessedNote, useFundingMoney } from './fundingDimensions'
import { loudBadge, quietBadge } from '../membership/membershipFormat'

/** Náklady zdroje z dimenzí po dokladu a účtu; stejná tabulka a karty jako u přiřazených nákladů. */
defineProps<{ groups: FundingWorkGroup[]; editable: boolean; busy: boolean }>()
const emit = defineEmits<{ amount: [group: FundingWorkGroup]; remove: [group: FundingWorkGroup]; source: [id: number] }>()
const { t } = useI18n()
const money = useFundingMoney()
const assessedNote = useAssessedNote()
const th = 'whitespace-nowrap px-4 py-2 text-left font-medium'
const thRight = 'whitespace-nowrap px-4 py-2 text-right font-medium'

function state(group: FundingWorkGroup): 'ok' | 'unresolved' | 'review' {
 const open = groupReasons(group).filter(r => !r.info)
 return !open.length ? 'ok' : open.some(r => r.code === 'unresolved_correction') ? 'unresolved' : 'review'
}
const stateClass = (group: FundingWorkGroup) => state(group) === 'ok' ? quietBadge('success') : loudBadge('warning')
/** Nečitelný doklad server upravit nedovolí a u dokladu bez nákladu není co zadat. */
const canEdit = (group: FundingWorkGroup) => !('group_unreadable' in group.reasons) && (group.net_cents > 0 || group.claimed_cents > 0 || fixOnDocument(group) || !!group.exception)
const named = (label: string, group: FundingWorkGroup) => `${label}: ${groupDocument(group)}, ${group.account_code}`
/** Opravu bez dimenzí vyřeší doplnění dimenze na dokladu, proto je u ní odkaz na doklad první akcí. */
const fixOnDocument = (group: FundingWorkGroup) => 'unresolved_correction' in group.reasons
function actions(group: FundingWorkGroup) {
 return [
  ...(canEdit(group) ? [{ key: 'manual', label: t(fixOnDocument(group) ? 'nonprofitFunding.dim.setManual' : 'nonprofitFunding.work.editAmount'), icon: 'edit' as const, cls: btnOutlineSm('neutral'), run: () => emit('amount', group) }] : []),
  ...(group.exception ? [{ key: 'remove-manual', label: t('nonprofitFunding.dim.removeManual'), icon: 'trash' as const, cls: btnOutlineSm('danger'), run: () => emit('remove', group) }] : []),
 ]
}
</script>

<template>
 <div>
  <div class="hidden overflow-x-auto md:block">
   <table class="w-full text-sm" data-section="work-groups">
    <thead class="bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500"><tr>
     <th scope="col" :class="th">{{ t('common.date') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colDocument') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.colAccount') }}</th>
     <th scope="col" :class="th">{{ t('common.description') }}</th><th scope="col" :class="thRight">{{ t('nonprofitFunding.dim.net') }}</th><th scope="col" :class="thRight">{{ t('nonprofitFunding.dim.action') }}</th>
     <th scope="col" :class="thRight">{{ t('nonprofitFunding.dim.fundedShort') }}</th><th scope="col" :class="th">{{ t('nonprofitFunding.work.state') }}</th><th v-if="editable" scope="col" :class="thRight"><span class="sr-only">{{ t('common.actions') }}</span></th>
    </tr></thead>
    <tbody class="divide-y divide-neutral-100">
     <tr v-for="g in groups" :key="g.key" class="align-top focus:bg-primary-50 focus:outline-none" tabindex="-1" :data-group="g.key">
      <td class="whitespace-nowrap px-4 py-2.5 tabular-nums">{{ formatDate(g.date) }}</td>
      <td class="whitespace-nowrap px-4 py-2.5"><RouterLink v-if="groupLink(g)" :to="groupLink(g)!" class="text-primary-700 hover:underline" data-action="open-document">{{ groupDocument(g) }}</RouterLink><template v-else>{{ groupDocument(g) }}</template></td>
      <td class="whitespace-nowrap px-4 py-2.5 font-mono">{{ g.account_code }}</td>
      <td class="min-w-[16rem] px-4 py-2.5">
       <span v-if="g.entry?.description" class="block break-words">{{ g.entry.description }}</span>
       <span v-if="g.exception?.reason" class="block text-xs text-neutral-500">{{ g.exception.reason }}</span>
       <span v-if="assessedNote(g.assessed_cents, g.claimed_cents)" class="block text-xs text-neutral-600" data-note="assessed">{{ assessedNote(g.assessed_cents, g.claimed_cents) }}</span>
       <span v-for="r in groupReasons(g)" :key="r.code" class="block text-xs" :class="r.info ? 'text-neutral-500' : 'text-warning-700'" :data-reason="r.code">
        <template v-if="r.code === 'overclaimed' && g.overlap_sources.length">{{ t('nonprofitFunding.dim.overlap', { amount: money(r.cents) }) }} <template v-for="(s, i) in g.overlap_sources" :key="s.id"><template v-if="i">, </template><button type="button" class="font-medium underline hover:no-underline" :disabled="busy" data-action="open-overlap" @click="emit('source', s.id)">{{ s.title }}</button></template></template>
        <template v-else>{{ t(`nonprofitFunding.dim.${r.info ? 'info' : 'reason'}_${r.code}`, { amount: money(r.cents) }) }}<template v-if="r.code === 'unresolved_correction' && r.cents"> {{ t('nonprofitFunding.dim.unresolvedAmount', { amount: money(r.cents) }) }}</template></template>
       </span>
      </td>
      <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono tabular-nums text-neutral-500">{{ money(g.net_cents) }}</td>
      <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono tabular-nums">{{ money(g.action_cents) }}</td>
      <td class="whitespace-nowrap px-4 py-2.5 text-right"><span class="font-mono font-medium tabular-nums">{{ money(g.claimed_cents) }}</span><span v-if="g.origin === 'manual'" class="block text-xs text-neutral-500" data-field="manual">{{ t('nonprofitFunding.dim.manualNote', { amount: money(g.dimension_cents) }) }}</span></td>
      <td class="px-4 py-2.5"><span class="whitespace-nowrap" :class="stateClass(g)" :data-state="state(g)">{{ t(`nonprofitFunding.dim.state_${state(g)}`) }}</span></td>
      <td v-if="editable" class="px-4 py-2"><div class="flex flex-wrap justify-end gap-2"><RouterLink v-if="fixOnDocument(g) && groupLink(g)" :to="groupLink(g)!" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']" data-action="fix-document"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.doc" /></svg>{{ t('nonprofitFunding.dim.openDocument') }}</RouterLink><button v-for="b in actions(g)" :key="b.key" type="button" :class="[b.cls, 'whitespace-nowrap']" :disabled="busy" :data-action="b.key" :aria-label="named(b.label, g)" @click="b.run"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS[b.icon]" /></svg>{{ b.label }}</button></div></td>
     </tr>
    </tbody>
   </table>
  </div>
  <ul class="divide-y divide-neutral-100 md:hidden" data-section="work-groups-cards">
   <li v-for="g in groups" :key="g.key" class="space-y-2 px-4 py-3 text-sm focus:bg-primary-50 focus:outline-none" tabindex="-1" :data-group="g.key">
    <div class="flex flex-wrap items-start justify-between gap-2"><span class="tabular-nums">{{ formatDate(g.date) }} · <RouterLink v-if="groupLink(g)" :to="groupLink(g)!" class="text-primary-700 hover:underline">{{ groupDocument(g) }}</RouterLink><template v-else>{{ groupDocument(g) }}</template> · <span class="font-mono">{{ g.account_code }}</span></span><span :class="stateClass(g)">{{ t(`nonprofitFunding.dim.state_${state(g)}`) }}</span></div>
    <p v-if="g.entry?.description" class="break-words">{{ g.entry.description }}</p>
    <dl class="space-y-0.5"><div v-for="[key, cents] in ([['funded', g.claimed_cents], ['net', g.net_cents], ['action', g.action_cents]] as const)" :key="key" class="flex justify-between gap-2"><dt class="text-neutral-500">{{ t(`nonprofitFunding.dim.${key}`) }}</dt><dd class="font-mono tabular-nums" :class="key === 'funded' ? 'font-medium' : 'text-neutral-600'">{{ money(cents) }}</dd></div></dl>
    <p v-if="g.origin === 'manual'" class="text-xs text-neutral-500">{{ t('nonprofitFunding.dim.manualNote', { amount: money(g.dimension_cents) }) }}<template v-if="g.exception?.reason"> · {{ g.exception.reason }}</template></p>
    <p v-if="assessedNote(g.assessed_cents, g.claimed_cents)" class="text-xs text-neutral-600" data-note="assessed">{{ assessedNote(g.assessed_cents, g.claimed_cents) }}</p>
    <p v-for="r in groupReasons(g)" :key="r.code" class="text-xs" :class="r.info ? 'text-neutral-500' : 'text-warning-700'">
     <template v-if="r.code === 'overclaimed' && g.overlap_sources.length">{{ t('nonprofitFunding.dim.overlap', { amount: money(r.cents) }) }} <template v-for="(s, i) in g.overlap_sources" :key="s.id"><template v-if="i">, </template><button type="button" class="font-medium underline" :disabled="busy" @click="emit('source', s.id)">{{ s.title }}</button></template></template>
     <template v-else>{{ t(`nonprofitFunding.dim.${r.info ? 'info' : 'reason'}_${r.code}`, { amount: money(r.cents) }) }}<template v-if="r.code === 'unresolved_correction' && r.cents"> {{ t('nonprofitFunding.dim.unresolvedAmount', { amount: money(r.cents) }) }}</template></template>
    </p>
    <div v-if="editable" class="flex flex-wrap gap-2"><RouterLink v-if="fixOnDocument(g) && groupLink(g)" :to="groupLink(g)!" :class="[btnOutlineSm('primary'), 'whitespace-nowrap']"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS.doc" /></svg>{{ t('nonprofitFunding.dim.openDocument') }}</RouterLink><button v-for="b in actions(g)" :key="b.key" type="button" :class="[b.cls, 'whitespace-nowrap']" :disabled="busy" :data-action="b.key" :aria-label="named(b.label, g)" @click="b.run"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor"><path :d="ICONS[b.icon]" /></svg>{{ b.label }}</button></div>
   </li>
  </ul>
 </div>
</template>
