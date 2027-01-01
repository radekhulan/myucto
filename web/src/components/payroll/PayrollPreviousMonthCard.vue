<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollMonthGuideResponse, type PayrollMonthGuideStep, type PayrollRun } from '@/api/payroll'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatMoneyMinor, formatPeriod } from '@/composables/useFormat'
import { addMonthsIso } from '@/utils/date'

/**
 * Souhrn předchozího měsíce, dokud zvolený měsíc ještě nemá běh: uzavřený prosinec
 * jinak z obrazovky v lednu zmizí a účetní nevidí, jestli je celý hotový.
 * Stav kroků bere z Průvodce měsícem, aby obě místa tvrdila totéž.
 */
const props = defineProps<{ period: string, environment?: 'production' | 'test' }>()

const { t } = useI18n()
const previous = computed(() => addMonthsIso(`${props.period}-01`, -1).slice(0, 7))
const guide = ref<PayrollMonthGuideResponse | null>(null)
const runs = ref<PayrollRun[]>([])
let sequence = 0

const steps = computed(() => (guide.value?.steps ?? []).filter(step => step.state !== 'unavailable'))
const closed = computed(() => (guide.value?.runs.length ?? 0) > 0
  && guide.value!.runs.every(run => run.status === 'closed'))
const openSteps = computed(() => steps.value.filter(step => step.state !== 'done'))
const complete = computed(() => openSteps.value.length === 0)
// Krok bez oprávnění neznáme, „vše v pořádku" by za něj ručilo neprávem.
const partial = computed(() => (guide.value?.steps.length ?? 0) > steps.value.length)
const guideTarget = computed(() => ({
  name: 'payroll-month-guide',
  query: { period: previous.value, ...(props.environment ? { environment: props.environment } : {}) },
}))
const payable = computed(() => sum(run => run.result_snapshot?.totals?.payable_after_enforcement_minor))
const people = computed(() => sum(run => run.result_snapshot?.person_count))
const paymentDates = computed(() => [...new Set(runs.value.map(run => run.payment_date))].sort().map(formatDate).join(', '))

function sum(pick: (run: PayrollRun) => number | null | undefined): number | null {
  const values = runs.value.map(pick)
  return values.length > 0 && values.every(value => typeof value === 'number')
    ? (values as number[]).reduce((total, value) => total + value, 0)
    : null
}

function stateLabel(step: PayrollMonthGuideStep): string {
  if (step.state !== 'todo') return t(`payroll.month_guide.state.${step.state}`)
  return step.remaining > 0
    ? t('payroll.month_guide.state.todo', { count: step.remaining }, step.remaining)
    : t('payroll.month_guide.state.todo_plain')
}

async function load(): Promise<void> {
  const current = ++sequence
  guide.value = null
  runs.value = []
  try {
    const data = await payrollApi.monthGuide(previous.value, props.environment ?? 'production')
    if (current !== sequence) return
    guide.value = data
    if (!closed.value) return
    const details = await Promise.all(data.runs.map(run => payrollApi.run(run.id)))
    if (current === sequence) runs.value = details
  } catch {
    // Doplňkový souhrn: bez něj stránka zvoleného měsíce funguje dál.
  }
}

watch(() => [props.period, props.environment], () => { void load() }, { immediate: true })
</script>

<template>
  <section
    v-if="closed && steps.length > 0"
    class="rounded-xl border p-4 text-sm"
    :class="complete ? 'border-success-500/30 bg-success-50' : 'border-warning-500/40 bg-warning-50'"
    data-test="payroll-previous-month"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="flex items-center gap-2 text-base font-semibold text-neutral-900">
          <svg class="h-5 w-5 shrink-0" :class="complete ? 'text-success-700' : 'text-warning-700'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="complete ? ICONS.checkCircle : ICONS.clipboardCheck" /></svg>
          {{ t('payroll.runs.previous_month.title', { period: formatPeriod(previous) }) }}
        </h2>
        <p class="mt-1 text-neutral-700" data-test="previous-month-verdict">
          {{ complete
            ? t(partial ? 'payroll.runs.previous_month.complete_partial' : 'payroll.runs.previous_month.complete')
            : t('payroll.runs.previous_month.open_steps', { count: openSteps.length }, openSteps.length) }}
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <RouterLink :to="{ name: 'payroll-runs', query: { period: previous } }" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="previous-month-runs">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.eye" /></svg>
          {{ t('payroll.runs.previous_month.open_runs') }}
        </RouterLink>
        <RouterLink :to="guideTarget" :class="[btnOutlineSm('neutral'), 'whitespace-nowrap']" data-test="previous-month-guide">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>
          {{ t('payroll.month_guide.open_guide') }}
        </RouterLink>
      </div>
    </div>

    <dl v-if="runs.length > 0" class="mt-3 flex flex-wrap gap-x-8 gap-y-2" data-test="previous-month-totals">
      <div v-if="people !== null">
        <dt class="text-xs text-neutral-500">{{ t('payroll.runs.previous_month.people') }}</dt>
        <dd class="font-semibold text-neutral-900">{{ people }}</dd>
      </div>
      <div v-if="payable !== null">
        <dt class="text-xs text-neutral-500">{{ t('payroll.runs.previous_month.payable') }}</dt>
        <dd class="font-semibold text-neutral-900">{{ formatMoneyMinor(payable) }}</dd>
      </div>
      <div>
        <dt class="text-xs text-neutral-500">{{ t('payroll.runs.payment_date') }}</dt>
        <dd class="font-semibold text-neutral-900">{{ paymentDates }}</dd>
      </div>
    </dl>

    <ul class="mt-3 flex flex-wrap gap-x-5 gap-y-1.5">
      <li v-for="step in steps" :key="step.key" class="flex items-center gap-1.5" :data-test="`previous-month-step-${step.key}`">
        <svg class="h-4 w-4 shrink-0" :class="step.state === 'done' ? 'text-success-700' : 'text-warning-700'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="step.state === 'done' ? ICONS.check : ICONS.clock" /></svg>
        <span class="text-neutral-700">{{ t(`payroll.month_guide.steps.${step.key}.title`) }}</span>
        <span :class="step.state === 'done' ? 'sr-only' : 'font-medium text-warning-800'">{{ stateLabel(step) }}</span>
      </li>
    </ul>
  </section>
</template>
