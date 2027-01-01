<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ICONS, type ActionIcon } from '@/components/ui/buttonStyles'
import { formatMoneyWhole } from '@/composables/useFormat'
import { countLate, countSetup, DUTY_FILTERS, dutyCodes, matchesDuty, unpaidOf, type Duties, type DutyFilter, type Setup } from './duties'

/** Souhrn nad přehledem firem: kolik firem co nepodalo a nezaplatilo. Klik na dlaždici vyfiltruje firmy. */
const props = defineProps<{ duties: (Duties | undefined)[]; setup: Setup[]; codes: readonly string[] }>()
const selected = defineModel<DutyFilter | undefined>()
const { t } = useI18n()

interface Tile { key: DutyFilter; label: string; value: number; note: string; tone: 'danger' | 'warning' | 'success'; icon: ActionIcon }
const tiles = computed<Tile[]>(() => DUTY_FILTERS
  .filter(key => key === 'unpaid' || key === 'soon' || (key === 'setup' && props.setup.some(issues => issues?.length)) || dutyCodes(key).some(code => props.codes.includes(code)))
  .map((key) => {
    const value = props.duties.filter((duties, index) => matchesDuty(duties, key, props.setup[index])).length
    if (key === 'unpaid') {
      const amount = props.duties.reduce((sum, duties) => sum + unpaidOf(duties).amount, 0)
      return { key, label: t('portfolio.duties.tile.unpaid'), value, tone: value ? 'danger' : 'success', icon: 'coin',
        note: value ? formatMoneyWhole(amount) : t('portfolio.duties.all_paid') }
    }
    if (key === 'soon') {
      return { key, label: t('portfolio.duties.tile.soon'), value, tone: value ? 'warning' : 'success', icon: 'calendar',
        note: value ? t('portfolio.duties.soon_note') : t('portfolio.duties.nothing_soon') }
    }
    if (key === 'setup') {
      const filing = countSetup(props.setup, false)
      const payroll = countSetup(props.setup, true)
      return { key, label: t('portfolio.duties.tile.setup'), value, tone: filing ? 'danger' : 'warning', icon: 'settings',
        note: [filing ? t('portfolio.setup.filing_n', { n: filing }) : '', payroll ? t('portfolio.setup.payroll_n', { n: payroll }) : ''].filter(Boolean).join(' · ') }
    }
    const missing = countLate(props.duties, key, 'missing')
    const unconfirmed = countLate(props.duties, key, 'unconfirmed')
    return { key, label: t(`portfolio.duties.tile.${key}`), value, tone: missing ? 'danger' : unconfirmed ? 'warning' : 'success', icon: missing || unconfirmed ? 'bell' : 'checkCircle',
      note: [missing ? t('portfolio.duties.missing_n', { n: missing }) : '', unconfirmed ? t('portfolio.duties.unconfirmed_n', { n: unconfirmed }) : ''].filter(Boolean).join(' · ')
        || t('portfolio.duties.all_filed') }
  }))
const TONES = {
  danger: 'border-danger-500/40 bg-danger-50 text-danger-700',
  warning: 'border-warning-500/40 bg-warning-50 text-warning-800',
  success: 'border-neutral-200 bg-surface text-success-700',
}
</script>

<template>
  <div class="mb-4 grid grid-cols-[repeat(auto-fit,minmax(9.5rem,1fr))] gap-2" role="group" :aria-label="t('portfolio.duties.title')" data-test="duty-tiles">
    <button v-for="tile in tiles" :key="tile.key" type="button" :aria-pressed="selected === tile.key" :disabled="!tile.value && selected !== tile.key" :data-duty-tile="tile.key"
      class="min-w-0 cursor-pointer rounded-lg border px-3 py-2.5 text-left transition hover:shadow-sm disabled:cursor-default disabled:hover:shadow-none"
      :class="[TONES[tile.tone], selected === tile.key ? 'ring-2 ring-primary-500' : '']" @click="selected = selected === tile.key ? undefined : tile.key">
      <span class="flex items-center justify-between gap-2 text-xs font-medium text-neutral-700">
        <span class="truncate">{{ tile.label }}</span>
        <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS[tile.icon]" /></svg>
      </span>
      <span class="block text-2xl font-semibold leading-tight tabular-nums">{{ tile.value }}</span>
      <span class="block text-xs text-neutral-600">{{ tile.note }}</span>
    </button>
  </div>
</template>
