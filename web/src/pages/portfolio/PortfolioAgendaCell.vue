<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AgendaPeriod, CompanyAgenda } from '@/api/portfolioAgendas'
import { ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatMoneyWhole } from '@/composables/useFormat'
import PortfolioAgendaPeriodBadge from './PortfolioAgendaPeriodBadge.vue'
import { dayShort } from './duties'
import PortfolioAgendaPayment from './PortfolioAgendaPayment.vue'
import { cellTone, matchesFilter, outstanding, paymentTone, TONE_BADGE, TONE_BAR, TONE_CELL, type AgendaFilter, type AgendaTone } from './agendaState'

const props = defineProps<{ agenda: CompanyAgenda; code: string; annual: boolean; filter: AgendaFilter; disabled?: boolean; showName?: boolean; compact?: boolean }>()
const emit = defineEmits<{ inspect: []; open: [path: string]; period: [period: AgendaPeriod] }>()
const { t } = useI18n()
const name = computed(() => t(`portfolio.agendas.catalog.${props.code}`))
const single = computed(() => props.agenda.periods[0]!)
const tone = computed<AgendaTone>(() => {
  const tones = props.agenda.periods.map(cellTone)
  if (!props.annual) return tones[0]!
  return (['danger', 'warning', 'accent', 'primary'] as const).find(item => tones.includes(item))
    ?? (props.agenda.completed === props.agenda.total ? 'success' : 'neutral')
})
const matched = computed(() => props.agenda.periods.some(period => matchesFilter(period, props.filter)))
// Úzká buňka matice: nejdůležitější slovo a termín, celý stav je v popisku a v detailu období.
const compactState = computed(() => {
  const period = single.value
  if (period.completed) return t('portfolio.agendas.brief.done')
  if (period.attention === 'overdue') return t(period.source_status === 'generated' ? 'portfolio.agendas.brief.unconfirmed' : 'portfolio.agendas.brief.overdue')
  if (period.manual_status) return t(`portfolio.agendas.manual.${period.manual_status}`)
  if (period.source_status) return t(`portfolio.agendas.brief.${period.source_status}`)
  return period.watched === false ? '–' : t('portfolio.agendas.pending')
})
const compactTitle = computed(() => [
  `${name.value} · ${origin.value}`,
  single.value.source_status ? t(`portfolio.agendas.source.${single.value.source_status}`) : '',
  single.value.deadline ? `${formatDate(single.value.deadline)}${single.value.attention ? ` · ${t(`portfolio.agendas.${single.value.attention}`)}` : ''}` : '',
].filter(Boolean).join('\n'))
const unpaid = computed(() => props.agenda.periods.filter(period => period.payment?.status === 'unpaid').length)
const overdue = computed(() => props.agenda.periods.filter(period => period.attention === 'overdue').length)
const origin = computed(() => {
  const defaults = props.agenda.periods.filter(period => period.default_reason).length
  return t(defaults === 0 ? 'portfolio.agendas.rule_custom' : defaults === props.agenda.total ? 'portfolio.agendas.rule_automatic' : 'portfolio.agendas.rule_mixed')
})
</script>

<template>
  <div v-if="compact && !annual" class="min-w-0 rounded border-l-[3px] px-1 py-1" :class="[TONE_CELL[tone], matched ? '' : 'opacity-50']" :data-agenda-tone="tone" :data-agenda-match="matched">
    <button type="button" :disabled="disabled" :title="compactTitle" :data-agenda-code="code"
      class="block w-full min-w-0 cursor-pointer rounded text-left leading-tight hover:underline focus-visible:outline focus-visible:outline-primary-500" @click="emit('inspect')">
      <span class="block break-words text-[11px] font-medium" :data-agenda-source="single.source_status">{{ compactState }}</span>
      <span v-if="single.deadline && !single.completed && single.watched !== false" class="block text-[11px] tabular-nums text-neutral-600">{{ dayShort(single.deadline) }}</span>
    </button>
    <button v-if="single.payment && single.payment.status !== 'refund'" type="button" :disabled="disabled" :data-agenda-payment="single.payment.status"
      class="mt-0.5 inline-flex max-w-full cursor-pointer items-center gap-0.5 rounded px-1 text-[11px] font-medium ring-1 ring-inset hover:underline" :class="TONE_BADGE[paymentTone(single)]"
      :title="`${t(`portfolio.agendas.payment.${single.payment.status}`)}\n${formatMoneyWhole(outstanding(single) || single.payment.amount)}`" @click="emit('open', single.payment.link)">
      <svg class="h-3 w-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.coin" /></svg>
      <span class="truncate">{{ t(`portfolio.agendas.brief.pay_${single.payment.status}`) }}</span>
    </button>
  </div>
  <div v-else class="flex h-full min-w-0 items-start gap-1 rounded-md border-l-4 p-1.5" :class="[TONE_CELL[tone], matched ? '' : 'opacity-50']"
    :data-agenda-tone="tone" :data-agenda-match="matched">
    <div class="min-w-0 flex-1 space-y-1">
      <button type="button" :disabled="disabled" :title="`${name} · ${origin}`" :data-agenda-code="code"
        class="block min-h-8 w-full cursor-pointer rounded text-left hover:underline focus-visible:outline focus-visible:outline-primary-500" @click="emit('inspect')">
        <span v-if="showName" class="mb-1 block break-words text-sm font-medium">{{ name }}</span>
        <span v-if="annual" class="block text-xs font-medium tabular-nums">{{ t('portfolio.agendas.progress', { completed: agenda.completed, total: agenda.total }) }}</span>
        <PortfolioAgendaPeriodBadge v-else :period="single" />
      </button>
      <template v-if="annual">
        <div class="flex gap-0.5">
          <button v-for="period in agenda.periods" :key="period.start" type="button" :disabled="disabled"
            class="h-3 min-w-0 flex-1 cursor-pointer rounded-sm hover:ring-2 hover:ring-primary-300 focus-visible:outline focus-visible:outline-primary-500"
            :class="[TONE_BAR[cellTone(period)], matchesFilter(period, filter) ? '' : 'opacity-30']"
            :title="`${formatDate(period.start)} – ${formatDate(period.end)}`" :aria-label="`${name} ${formatDate(period.start)} – ${formatDate(period.end)}`"
            :data-agenda-segment="period.start" @click="emit('period', period)" />
        </div>
        <p v-if="overdue" class="text-xs font-medium text-danger-700">{{ t('portfolio.agendas.filters.overdue') }}: {{ overdue }}</p>
        <p v-if="unpaid" class="text-xs font-medium text-danger-700">{{ t('portfolio.agendas.filters.unpaid') }}: {{ unpaid }}</p>
      </template>
      <PortfolioAgendaPayment v-else-if="single.payment" :period="single" :disabled="disabled" @open="emit('open', $event)" />
    </div>
    <button v-if="!annual && single.agenda_link" type="button" :disabled="disabled" :data-agenda-open="code"
      class="flex h-8 w-8 shrink-0 cursor-pointer items-center justify-center rounded text-neutral-500 hover:bg-surface hover:text-primary-700 focus-visible:outline focus-visible:outline-primary-500"
      :title="t('portfolio.agendas.open_agenda', { agenda: name })" :aria-label="t('portfolio.agendas.open_agenda', { agenda: name })" @click="emit('open', single.agenda_link)">
      <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.link" /></svg>
    </button>
  </div>
</template>
