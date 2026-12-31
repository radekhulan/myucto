<script setup lang="ts">
import { computed, inject, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import {
  payrollApi,
  type PayrollMonthGuideResponse,
  type PayrollMonthGuideStep,
  type PayrollRunReadinessBulkKind,
} from '@/api/payroll'
import { apiErrorMessage } from '@/api/errors'
import PayrollMonthRollover from '@/components/payroll/PayrollMonthRollover.vue'
import PayrollOutsideFilingLinks from '@/components/payroll/PayrollOutsideFilingLinks.vue'
import MobileKeyReceiptsButton from '@/components/submission/MobileKeyReceiptsButton.vue'
import type { ReceiptBatchResult } from '@/api/dataBox'
import { btnFilled, btnOutline, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate, formatPeriodNumeric } from '@/composables/useFormat'
import { useWindowRefresh } from '@/composables/useWindowRefresh'
import { useSessionAwarePolling } from '@/composables/useSessionAwarePolling'
import { useAuthStore } from '@/stores/auth'
import { windowContextKey } from '@/workspace/windowContext'
import { payrollQueryPeriod } from './payrollComponentsUi'
import { annualSettlementRequestTarget } from './jmhzBlockerRemediation'

interface GuideLink {
  key: string
  label: string
  to: RouteLocationRaw
}

type StepGroup = 'next' | 'todo' | 'awaiting' | 'waiting' | 'done' | 'unavailable'

const { t, te } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const windowContext = inject(windowContextKey, null)
const visibleWindow = windowContext?.visible ?? windowContext?.active

const period = ref(payrollQueryPeriod(route.query))
const environment = computed(() => (route.query.environment === 'test' ? 'test' : 'production'))
const guide = ref<PayrollMonthGuideResponse | null>(null)
const loadedEnvironment = ref<'test' | 'production' | null>(null)
const loading = ref(true)
const error = ref('')
let sequence = 0

const activeGuide = computed(() => guide.value?.period === period.value && loadedEnvironment.value === environment.value ? guide.value : null)
const steps = computed(() => activeGuide.value?.steps ?? [])
const pendingReceipts = computed(() => steps.value.find(step => step.key === 'submissions')?.facts?.pending_receipts ?? 0)
const receiptNotice = ref('')
const countable = computed(() => steps.value.filter(step => step.state !== 'unavailable'))
const doneCount = computed(() => countable.value.filter(step => step.state === 'done').length)
const allDone = computed(() => countable.value.length > 0 && doneCount.value === countable.value.length)
const currentStep = computed(() => steps.value.find(step => step.key === activeGuide.value?.current_step && step.state === 'todo'))
const waitingForResult = computed(() => steps.value.some(step => step.state === 'awaiting'
  || (step.facts?.summary?.await ?? 0) > 0 || (step.facts?.hoz_waiting ?? 0) > 0))
const refreshing = ref(false)
const groups = computed(() => {
  const sections: Record<StepGroup, PayrollMonthGuideStep[]> = { next: [], todo: [], awaiting: [], waiting: [], done: [], unavailable: [] }
  for (const step of steps.value) {
    sections[step.key === currentStep.value?.key ? 'next' : step.state].push(step)
  }
  return (Object.keys(sections) as StepGroup[]).filter(key => sections[key].length > 0).map(key => ({
    key, steps: sections[key],
    collapsible: key === 'waiting' || key === 'done' || key === 'unavailable',
    defaultOpen: key === 'waiting' && !currentStep.value && sections.awaiting.length === 0,
  }))
})

const STEP_ICONS: Record<PayrollMonthGuideStep['key'], string> = {
  inputs: ICONS.calendar,
  people: ICONS.user,
  registrations: ICONS.clipboardCheck,
  check: ICONS.funnel,
  run: ICONS.play,
  submissions: ICONS.send,
  payments: ICONS.coin,
  closure: ICONS.lock,
}

async function load(options: { silent?: boolean, signal?: AbortSignal } = {}): Promise<void> {
  const current = ++sequence
  const requestedPeriod = period.value
  const requestedEnvironment = environment.value
  if (!options.silent) loading.value = true
  if (!options.silent) error.value = ''
  refreshing.value = true
  try {
    const data = await (options.signal
      ? payrollApi.monthGuide(requestedPeriod, requestedEnvironment, options.signal)
      : payrollApi.monthGuide(requestedPeriod, requestedEnvironment))
    if (current === sequence && !options.signal?.aborted) {
      guide.value = data
      loadedEnvironment.value = requestedEnvironment
      error.value = ''
    }
  } catch (exception) {
    if (current === sequence && !options.silent) error.value = apiErrorMessage(exception, t('payroll.month_guide.load_failed'))
  } finally {
    if (current === sequence) {
      loading.value = false
      refreshing.value = false
    }
  }
}

function changePeriod(): void {
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(period.value)) {
    period.value = guide.value?.period ?? payrollQueryPeriod(route.query)
    return
  }
  void router.replace({ query: { ...route.query, period: period.value } })
  void load()
}

function openStartPeriod(): void {
  if (!activeGuide.value?.before_start) return
  period.value = activeGuide.value.before_start
  changePeriod()
}

function periodQuery() {
  return { period: period.value }
}

function submissionQuery() {
  return { ...periodQuery(), environment: environment.value }
}

function receiptsLoaded(result: ReceiptBatchResult): void {
  receiptNotice.value = t('payroll.submissions.monthly_checklist.send.receipts_loaded', { attached: result.attached, pending: result.pending })
  void load({ silent: true })
}

function primaryTarget(step: PayrollMonthGuideStep): RouteLocationRaw | null {
  switch (step.action) {
    case 'time': return { name: 'payroll-time', query: periodQuery() }
    case 'attendance_import': return { name: 'payroll-imports', query: { tab: 'attendance', ...periodQuery() } }
    case 'absences': return { name: 'payroll-absences', query: periodQuery() }
    case 'quick_inputs': return { name: 'payroll-quick-inputs', query: periodQuery() }
    case 'round_inputs': return { name: 'payroll-components', query: { tab: 'inputs', ...periodQuery() } }
    case 'people_gaps': return { name: 'payroll-people', query: { filter: 'blocking_data', ...periodQuery() } }
    case 'people': return { name: 'payroll-people', query: periodQuery() }
    case 'registration_a1': return { name: 'payroll-submissions-tab', params: { tab: 'registration_a1' }, query: submissionQuery() }
    case 'health': return { name: 'payroll-submissions-tab', params: { tab: 'health' }, query: submissionQuery() }
    case 'runs':
    case 'close_runs':
    case 'create_run': return { name: 'payroll-runs', query: periodQuery() }
    case 'monthly_checklist': return { name: 'payroll-submissions-tab', params: { tab: 'monthly' }, query: submissionQuery() }
    case 'payments': {
      const runs = activeGuide.value?.runs
      return { name: 'payroll-payments', query: { ...periodQuery(), ...(runs?.length === 1 ? { run: String(runs[0].id) } : {}) } }
    }
    default: return null
  }
}

function primaryLabel(step: PayrollMonthGuideStep): string {
  if (step.state === 'awaiting') return t('payroll.month_guide.action.view_result')
  if (step.state === 'waiting' || step.state === 'done') return t('payroll.month_guide.action.view_status')
  if (step.key === 'run' && step.action === 'runs') return t('payroll.month_guide.action.run')
  return step.action ? t(`payroll.month_guide.action.${step.action}`) : ''
}

function bulkTarget(kind: PayrollRunReadinessBulkKind, employeeIds: number[] | undefined): RouteLocationRaw {
  if (kind === 'annual_settlement_request' || kind === 'annual_settlement_request_safe') {
    return annualSettlementRequestTarget(period.value, employeeIds, true, route.fullPath)
  }
  const employees = employeeIds?.length ? { employees: employeeIds.join(',') } : {}
  return { name: 'payroll-people', query: { bulk: kind, period: period.value, ...employees, back: route.fullPath } }
}

function secondaryLinks(step: PayrollMonthGuideStep): GuideLink[] {
  const facts = step.facts
  switch (step.key) {
    case 'inputs':
      return [
        { key: 'quick_inputs', label: t('payroll.month_guide.secondary.quick_inputs'), to: { name: 'payroll-quick-inputs', query: periodQuery() } },
        { key: 'attendance_import', label: t('payroll.month_guide.secondary.attendance_import'), to: { name: 'payroll-imports', query: { tab: 'attendance', ...periodQuery() } } },
      ].filter(link => link.key !== step.action)
    case 'people':
      return [{ key: 'people_import', label: t('payroll.month_guide.secondary.people_import'), to: { name: 'payroll-imports', query: { tab: 'attendance', ...periodQuery() } } }]
    case 'registrations': {
      const links: GuideLink[] = [
        { key: 'queue', label: t('payroll.month_guide.secondary.queue'), to: { name: 'payroll-submissions-tab', params: { tab: 'queue' }, query: submissionQuery() } },
      ]
      const external = facts?.unprepared_overdue ?? 0
      if (external > 0) {
        links.push({ key: 'external', label: t('payroll.month_guide.secondary.external', { count: external }), to: { name: 'payroll-dashboard', hash: '#payroll-deadlines' } })
      }
      return links
    }
    case 'check':
      return (facts?.bulk_actions ?? []).map(action => ({
        key: `bulk-${action.kind}`,
        label: t(`payroll.runs.readiness.bulk.${action.kind}`, { count: action.count, period: formatPeriodNumeric(period.value) }),
        to: bulkTarget(action.kind, action.employee_ids),
      }))
    case 'submissions':
      return [{ key: 'jmhz', label: t('payroll.month_guide.secondary.jmhz'), to: { name: 'payroll-submissions-tab', params: { tab: 'jmhz' }, query: submissionQuery() } }]
    case 'payments':
      return [{ key: 'documents', label: t('payroll.month_guide.secondary.documents'), to: { name: 'payroll-documents', query: periodQuery() } }]
    default:
      return []
  }
}

function codeLabel(code: string): string {
  const key = `payroll.month_guide.code.${code}`
  return te(key) ? t(key) : t('payroll.month_guide.code.other')
}

function factLines(step: PayrollMonthGuideStep): string[] {
  const facts = step.facts
  if (facts === null) return []
  const lines: string[] = []
  switch (step.key) {
    case 'inputs':
      if (facts.attendance_batches && facts.attendance_batches.count > 0) {
        lines.push(t('payroll.month_guide.facts.batches', { count: facts.attendance_batches.count, persons: facts.attendance_batches.persons }))
      }
      if ((facts.stopping ?? 0) > 0) lines.push(t('payroll.month_guide.facts.stopping', { count: facts.stopping }))
      break
    case 'people':
      if ((facts.stopping ?? 0) > 0) lines.push(t('payroll.month_guide.facts.stopping', { count: facts.stopping }))
      break
    case 'registrations':
      if (facts.registration_a1) {
        const a1 = facts.registration_a1
        const range = { from: formatDate(a1.from), to: formatDate(a1.to) }
        lines.push(t('payroll.month_guide.facts.a1', { ...a1, ...range }))
      }
      if (facts.hoz_open !== null && facts.hoz_open !== undefined) {
        lines.push(t('payroll.month_guide.facts.hoz', { count: facts.hoz_open }))
      }
      if ((facts.hoz_missing ?? 0) > 0) lines.push(t('payroll.month_guide.facts.hoz_missing', { count: facts.hoz_missing }))
      if ((facts.hoz_waiting ?? 0) > 0) lines.push(t('payroll.month_guide.facts.hoz_waiting', { count: facts.hoz_waiting }))
      break
    case 'check':
      if (facts.source === 'run') {
        lines.push(t('payroll.month_guide.facts.run_blockers', { count: step.remaining }))
      } else if (facts.by_impact) {
        lines.push(t('payroll.month_guide.facts.by_impact', {
          stop: facts.by_impact.blocking + facts.by_impact.approval,
          revision: facts.by_impact.revision,
          anytime: facts.by_impact.anytime,
        }))
      } else {
        lines.push(t('payroll.month_guide.facts.readiness_unknown'))
      }
      break
    case 'run':
      lines.push(facts.status
        ? t('payroll.month_guide.facts.status', { status: t(`payroll.runs.status.${facts.status}`) })
        : t('payroll.month_guide.facts.no_run'))
      break
    case 'submissions':
      if (facts.summary) {
        lines.push(t('payroll.month_guide.facts.checklist', {
          done: facts.summary.done,
          total: facts.summary.total,
          send: facts.summary.send,
          generate: facts.summary.generate,
          manual: facts.summary.manual,
          waiting: facts.summary.await,
        }))
      }
      if (facts.jmhz && facts.jmhz.total > 0) lines.push(t('payroll.month_guide.facts.jmhz', facts.jmhz))
      if ((facts.not_open ?? 0) > 0) lines.push(t('payroll.month_guide.facts.not_open', { count: facts.not_open }))
      break
    case 'payments':
      if (facts.coverage) {
        lines.push(t('payroll.month_guide.facts.coverage', {
          settled: facts.coverage.liability_count - facts.coverage.uncovered_count,
          total: facts.coverage.liability_count,
        }))
      }
      if (facts.coverage_unknown) lines.push(t('payroll.month_guide.facts.coverage_unknown'))
      if (facts.documents_total !== null && facts.documents_total !== undefined) {
        lines.push(t('payroll.month_guide.facts.documents', { count: facts.documents_total }))
      }
      break
  }
  return lines
}

function stateLabel(step: PayrollMonthGuideStep): string {
  if (step.state === 'todo') {
    return step.remaining > 0
      ? t('payroll.month_guide.state.todo', { count: step.remaining }, step.remaining)
      : t('payroll.month_guide.state.todo_plain')
  }
  return t(`payroll.month_guide.state.${step.state}`)
}

function stepHint(step: PayrollMonthGuideStep): string {
  if (step.state === 'unavailable') return t('payroll.month_guide.unavailable_hint')
  const waitingKey = `payroll.month_guide.steps.${step.key}.waiting`
  if (step.state === 'waiting' && step.key === 'submissions' && (step.facts?.not_open ?? 0) > 0
    && steps.value.some(step => step.key === 'run' && step.state === 'done')) {
    return t('payroll.month_guide.steps.submissions.not_open')
  }
  if (step.state === 'waiting' && !step.facts?.coverage_unknown && te(waitingKey)) return t(waitingKey)
  const awaitingKey = `payroll.month_guide.steps.${step.key}.awaiting`
  if (step.state === 'awaiting' && te(awaitingKey)) return t(awaitingKey)
  return t(`payroll.month_guide.steps.${step.key}.hint`)
}

const STATE_BADGE: Record<PayrollMonthGuideStep['state'], string> = {
  done: 'bg-success-50 text-success-700 ring-success-500/30',
  todo: 'bg-warning-50 text-warning-800 ring-warning-500/30',
  waiting: 'bg-neutral-100 text-neutral-600 ring-neutral-300',
  awaiting: 'bg-primary-50 text-primary-700 ring-primary-500/30',
  unavailable: 'bg-neutral-100 text-neutral-500 ring-neutral-300',
}

useWindowRefresh(() => load({ silent: true }), () => !refreshing.value)
useSessionAwarePolling(async signal => {
  if (!refreshing.value) await load({ silent: true, signal })
}, 60_000, () => (visibleWindow?.value ?? true) && waitingForResult.value)

watch([() => route.query.period, environment], ([, nextEnvironment], [, previousEnvironment]) => {
  const requested = payrollQueryPeriod(route.query, period.value)
  if (requested === period.value && nextEnvironment === previousEnvironment) return
  period.value = requested
  void load()
})

watch([period, environment], () => { receiptNotice.value = '' })

onMounted(() => { void load() })
</script>

<template>
  <div class="space-y-6" data-test="payroll-month-guide">
    <header class="flex flex-wrap items-end justify-between gap-4">
      <div class="min-w-0">
        <h1 class="text-2xl font-semibold text-neutral-900">{{ t('payroll.month_guide.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-neutral-500">{{ t('payroll.month_guide.subtitle') }}</p>
      </div>
      <div class="flex flex-wrap items-end gap-3">
        <label class="block">
          <span class="mb-1 block text-xs font-medium text-neutral-600">{{ t('payroll.month_guide.period') }}</span>
          <input
            v-model="period"
            type="month"
            class="h-9 rounded-md border border-neutral-300 bg-surface px-3 text-sm"
            data-test="month-guide-period"
            @change="changePeriod"
          >
        </label>
        <button type="button" :class="btnOutline('neutral')" :disabled="loading" data-test="month-guide-refresh" @click="load()">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
          {{ t('payroll.month_guide.refresh') }}
        </button>
      </div>
    </header>

    <div v-if="error" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-danger-500/30 bg-danger-50 p-4 text-sm text-danger-700" data-test="month-guide-error">
      <span>{{ error }}</span>
      <button type="button" :class="btnOutlineSm('danger')" @click="load()">{{ t('payroll.month_guide.retry') }}</button>
    </div>

    <p v-if="loading && !activeGuide" class="text-sm text-neutral-500" data-test="month-guide-loading">{{ t('payroll.month_guide.loading') }}</p>

    <div
      v-if="activeGuide?.before_start"
      class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-warning-500/30 bg-warning-50 p-4 text-sm text-warning-800"
      data-test="month-guide-before-start"
    >
      <p class="min-w-0 flex-1">{{ t('payroll.month_guide.before_start', { period: formatPeriodNumeric(activeGuide.period), start: formatPeriodNumeric(activeGuide.before_start) }) }}</p>
      <div class="flex flex-wrap gap-2">
        <RouterLink
          v-if="activeGuide.can_move_start_earlier === true && auth.canWrite('payroll.settings')"
          :to="{ name: 'payroll-dashboard', query: { change_start: activeGuide.period } }"
          :class="btnOutline('primary')"
          data-test="month-guide-change-start"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
          {{ t('payroll.activation.change_start') }}
        </RouterLink>
        <button type="button" :class="btnFilled('primary')" data-test="month-guide-open-start" @click="openStartPeriod">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
          {{ t('payroll.month_guide.open_start', { start: formatPeriodNumeric(activeGuide.before_start) }) }}
        </button>
      </div>
    </div>

    <template v-else-if="activeGuide">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-neutral-200 bg-surface px-4 py-3 text-sm" data-test="month-guide-progress">
        <p class="font-medium text-neutral-900">{{ t('payroll.month_guide.progress', { done: doneCount, total: countable.length }) }}</p>
        <span v-if="environment === 'test'" class="rounded-full bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-800" data-test="month-guide-environment">{{ t('payroll.month_guide.test_environment') }}</span>
        <span v-if="allDone" class="text-success-700" data-test="month-guide-all-done">{{ t(countable.length === steps.length ? 'payroll.month_guide.all_done' : 'payroll.month_guide.available_done') }}</span>
        <span v-else-if="!currentStep && waitingForResult" class="text-primary-700" data-test="month-guide-awaiting">{{ t('payroll.month_guide.awaiting_only') }}</span>
      </div>

      <PayrollMonthRollover
        v-if="!loading && !error && steps.some(step => step.key === 'closure' && step.state === 'done')"
        :period="period"
        :environment="environment"
        :primary="!currentStep"
      />

      <div v-if="pendingReceipts > 0 || receiptNotice" class="rounded-xl border border-warning-200 bg-warning-50 p-4" data-test="month-guide-receipts">
        <p v-if="pendingReceipts > 0" class="mb-2 text-sm font-medium text-warning-900">{{ t('payroll.month_guide.pending_receipts', { count: pendingReceipts }) }}</p>
        <MobileKeyReceiptsButton v-if="pendingReceipts > 0" :key="`${period}:${environment}`" :environment="environment" :pending="pendingReceipts" @done="receiptsLoaded" />
        <p v-if="receiptNotice" class="mt-2 text-sm text-neutral-700" role="status">{{ receiptNotice }}</p>
      </div>
      <component
        :is="group.collapsible ? 'details' : 'section'"
        v-for="group in groups"
        :key="group.key"
        :open="group.collapsible ? group.defaultOpen : undefined"
        :class="group.collapsible ? 'group rounded-xl border border-neutral-200 bg-surface' : 'space-y-2'"
        :data-test="`month-guide-group-${group.key}`"
      >
        <component
          :is="group.collapsible ? 'summary' : 'h2'"
          :class="group.collapsible ? 'flex cursor-pointer items-center justify-between gap-3 px-4 py-3 font-medium text-neutral-900' : 'text-sm font-semibold text-neutral-900'"
        >
          <span>{{ t(`payroll.month_guide.group.${group.key}`, { count: group.steps.length }) }}</span>
          <svg v-if="group.collapsible" class="h-4 w-4 shrink-0 text-neutral-500 transition-transform group-open:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </component>
        <ul
          :class="group.collapsible ? 'divide-y divide-neutral-200 border-t border-neutral-200' : 'space-y-2'"
        >
          <li
            v-for="step in group.steps"
            :key="step.key"
            class="flex items-start gap-3 px-4 py-3 sm:gap-4"
            :class="group.key === 'next' ? 'rounded-xl border border-payroll-500/40 bg-payroll-50' : group.collapsible ? '' : 'rounded-xl border border-neutral-200 bg-surface'"
            :data-test="`month-guide-step-${step.key}`"
            :data-state="step.state"
            :aria-current="group.key === 'next' ? 'step' : undefined"
          >
            <svg class="mt-0.5 h-5 w-5 shrink-0" :class="step.state === 'done' ? 'text-success-600' : 'text-payroll-600'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round" :d="step.state === 'done' ? ICONS.check : STEP_ICONS[step.key]" />
            </svg>
            <div class="min-w-0 flex-1">
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="font-semibold text-neutral-900">{{ t(`payroll.month_guide.steps.${step.key}.title`) }}</h3>
                <span
                  class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset"
                  :class="STATE_BADGE[step.state]"
                  :data-test="`month-guide-state-${step.key}`"
                >{{ stateLabel(step) }}</span>
              </div>
              <p v-if="step.state !== 'done'" class="mt-1 text-sm text-neutral-600">{{ stepHint(step) }}</p>
              <RouterLink
                v-if="group.key === 'next' && primaryTarget(step) && !loading && !error"
                :to="primaryTarget(step)!"
                :class="[btnFilled('primary'), 'mt-3 inline-flex max-w-full whitespace-normal text-left']"
                data-test="month-guide-primary"
              >
                <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="STEP_ICONS[step.key]" /></svg>
                {{ primaryLabel(step) }}
              </RouterLink>

              <ul v-if="step.facts?.codes?.length" class="mt-2 flex flex-wrap gap-1.5" :data-test="`month-guide-codes-${step.key}`">
                <li v-for="code in step.facts.codes" :key="code.code" class="rounded-md bg-neutral-100 px-2 py-0.5 text-xs text-neutral-700">
                  {{ codeLabel(code.code) }}: <span class="font-semibold tabular-nums">{{ code.count }}</span>
                </li>
              </ul>
              <ul v-if="step.key === 'check' && step.facts?.findings?.length" class="mt-2 space-y-1 text-sm text-danger-700" data-test="month-guide-check-findings">
                <li v-for="finding in step.facts.findings" :key="finding.code" class="break-words">
                  <span v-if="finding.count > 1" class="font-semibold">{{ finding.count }}× </span>{{ finding.message }}
                </li>
              </ul>
              <p v-for="(line, lineIndex) in factLines(step)" :key="lineIndex" class="mt-1 break-words text-sm text-neutral-700" :data-test="`month-guide-fact-${step.key}`">{{ line }}</p>

              <div v-if="step.state !== 'unavailable' && ((group.key !== 'next' && primaryTarget(step)) || secondaryLinks(step).length)" class="mt-3 flex flex-wrap items-center gap-2">
                <RouterLink
                  v-if="group.key !== 'next' && primaryTarget(step)"
                  :to="primaryTarget(step)!"
                  :class="[btnOutlineSm('neutral'), 'max-w-full whitespace-normal text-left']"
                  :data-test="`month-guide-action-${step.key}`"
                >
                  <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="STEP_ICONS[step.key]" /></svg>
                  {{ primaryLabel(step) }}
                </RouterLink>
                <RouterLink
                  v-for="link in secondaryLinks(step)"
                  :key="link.key"
                  :to="link.to"
                  :class="[btnOutlineSm('neutral'), 'max-w-full whitespace-normal text-left']"
                  :data-test="`month-guide-link-${step.key}-${link.key}`"
                >
                  {{ link.label }}
                </RouterLink>
              </div>
              <PayrollOutsideFilingLinks v-if="step.key === 'submissions' && step.state !== 'unavailable'" class="mt-2" :period="period" :environment="environment" />
            </div>
          </li>
        </ul>
      </component>
    </template>
  </div>
</template>
