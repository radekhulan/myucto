<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import PayrollMessageText from '@/components/payroll/PayrollMessageText.vue'
import {
  payrollHealthNotificationApi,
  type HealthDutyItem,
  type HealthUnresolvedEmployment,
} from '@/api/payrollHealthNotifications'
import { apiErrorCode } from '@/api/errors'
import { healthOverviewRemediation, type SubmissionRemediation } from './payrollRemediation'
import { btnFilled, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { formatDate } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import { usePayrollServerMessage } from './payrollServerMessage'
import { useAuthStore } from '@/stores/auth'

const PAGE_SIZE = 200

const props = defineProps<{ period: string; environment: 'production' | 'test' }>()
const emit = defineEmits<{ prepared: []; showDetails: [] }>()

const { t } = useI18n()
const { errorMessage } = usePayrollServerMessage()
const auth = useAuthStore()
const canWrite = computed(() => auth.canWrite('payroll.submissions'))

const items = ref<HealthDutyItem[]>([])
const unresolved = ref<HealthUnresolvedEmployment[]>([])
const loadError = ref('')
const preparing = ref(false)
const failures = ref<Array<{ insurer: string; message: string; fix: SubmissionRemediation | null }>>([])
const preparedCount = ref(0)

const missing = computed(() => items.value.filter(item =>
  item.reported_by_employer && !item.handled_by_predecessor && !item.notification_status))
const waiting = computed(() => items.value.filter(item =>
  item.reported_by_employer && item.notification_status === 'prepared'))
const isOverdue = (item: HealthDutyItem) => item.deadline !== null && item.deadline.due_on < appIsoDate()
const overdueCount = computed(() => missing.value.filter(isOverdue).length)

const canPrepareItem = (item: HealthDutyItem) => item.change_code.documented && Boolean(item.change_code.code)
const preparable = computed(() => missing.value.filter(canPrepareItem))

const groups = computed(() => {
  const byInsurer = new Map<string, { code: string; name: string; items: HealthDutyItem[] }>()
  for (const item of missing.value) {
    const group = byInsurer.get(item.insurer_code)
      ?? { code: item.insurer_code, name: item.channel.insurer_name ?? item.insurer_code, items: [] }
    group.items.push(item)
    byInsurer.set(item.insurer_code, group)
  }
  return [...byInsurer.values()].sort((a, b) => a.code.localeCompare(b.code))
})

let sequence = 0
async function load() {
  const current = ++sequence
  loadError.value = ''
  try {
    const collected: HealthDutyItem[] = []
    let total = 0
    let problems: HealthUnresolvedEmployment[] = []
    do {
      const page = await payrollHealthNotificationApi.duties(props.period, {
        environment: props.environment,
        reported: true,
        limit: PAGE_SIZE,
        offset: collected.length,
      })
      if (current !== sequence) return
      collected.push(...page.items)
      total = page.total
      problems = page.unresolved_employments
      if (page.items.length === 0) break
    } while (collected.length < total)
    items.value = collected
    unresolved.value = problems
  } catch (exception) {
    if (current !== sequence) return
    loadError.value = errorMessage(exception, t('payroll.health_notifications.load_failed'))
  }
}

async function prepareAll() {
  if (!canWrite.value || preparing.value || preparable.value.length === 0) return
  const { period, environment } = props
  const batches = groups.value
    .map(group => ({ ...group, ids: group.items.filter(canPrepareItem).map(item => item.id) }))
    .filter(group => group.ids.length > 0)
  preparing.value = true
  failures.value = []
  preparedCount.value = 0
  try {
    for (const batch of batches) {
      if (props.period !== period || props.environment !== environment) return
      try {
        await payrollHealthNotificationApi.prepareBulkNotification(period, batch.code, environment, false, batch.ids)
        preparedCount.value += batch.ids.length
      } catch (exception) {
        failures.value.push({
          insurer: batch.name,
          message: errorMessage(exception, t('payroll.health_notifications.prepare_bulk.failed')),
          fix: healthOverviewRemediation(apiErrorCode(exception)),
        })
      }
    }
  } finally {
    preparing.value = false
    await load()
    if (preparedCount.value > 0) emit('prepared')
  }
}

watch(() => [props.period, props.environment], () => {
  items.value = []
  unresolved.value = []
  failures.value = []
  preparedCount.value = 0
  void load()
}, { immediate: true })

onBeforeUnmount(() => { sequence++ })
defineExpose({ reload: load })
</script>

<template>
  <section
    v-if="missing.length || waiting.length || unresolved.length || failures.length || loadError"
    class="rounded-xl border bg-surface p-4 shadow-sm sm:p-6"
    :class="missing.length || unresolved.length ? 'border-warning-500/40' : 'border-neutral-200'"
    data-test="health-missing-notices"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="max-w-3xl">
        <h2 class="text-lg font-semibold text-neutral-900">
          {{ t('payroll.health_notifications.missing.title') }}
        </h2>
        <p v-if="missing.length" class="mt-1 text-sm text-neutral-700" data-test="health-missing-summary">
          {{ t('payroll.health_notifications.missing.summary', { count: missing.length }) }}
          <strong v-if="overdueCount" class="text-danger-700">
            {{ t('payroll.health_notifications.missing.overdue', { count: overdueCount }) }}
          </strong>
        </p>
        <p v-if="waiting.length" class="mt-1 text-sm text-neutral-700" data-test="health-missing-waiting">
          {{ t('payroll.health_notifications.missing.waiting', { count: waiting.length }) }}
        </p>
      </div>
      <button
        v-if="canWrite && preparable.length"
        type="button"
        :class="btnFilled('primary')"
        :disabled="preparing"
        data-test="health-missing-prepare"
        @click="prepareAll"
      >
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" />
        </svg>
        {{ t(preparing
          ? 'payroll.health_notifications.missing.preparing'
          : 'payroll.health_notifications.missing.prepare') }}
      </button>
    </div>

    <ul v-if="groups.length" class="mt-4 divide-y divide-neutral-200 text-sm">
      <li
        v-for="group in groups"
        :key="group.code"
        class="py-2"
        :data-test="`health-missing-insurer-${group.code}`"
      >
        <p class="font-medium text-neutral-900">{{ group.code }} - {{ group.name }}</p>
        <ul class="mt-1 space-y-1">
          <li v-for="item in group.items" :key="item.id" class="flex flex-wrap gap-x-3 text-neutral-700">
            <span><RouterLink
              :to="{ path: '/payroll/people', query: { person: String(item.employee_id) } }"
              class="font-medium text-payroll-700 hover:underline"
            >{{ item.full_name }}</RouterLink>: {{ item.label }} {{ formatDate(item.reported_change_on ?? item.occurred_on) }}</span>
            <span v-if="item.deadline" :class="isOverdue(item) ? 'text-danger-700' : 'text-neutral-600'">
              {{ t('payroll.health_notifications.missing.due', { date: formatDate(item.deadline.due_on) }) }}
            </span>
            <span v-if="!canPrepareItem(item)" class="text-warning-700">
              {{ t('payroll.health_notifications.missing.manual') }}
            </span>
          </li>
        </ul>
      </li>
    </ul>

    <ul v-if="unresolved.length" class="mt-3 space-y-1 text-sm text-danger-700" data-test="health-missing-unresolved">
      <li v-for="entry in unresolved" :key="entry.employment_id">{{ entry.full_name }}: {{ entry.reason }}</li>
    </ul>

    <p v-if="missing.length" class="mt-3 text-xs text-neutral-600">
      {{ t('payroll.health_notifications.missing.elsewhere') }}
    </p>

    <ul v-if="failures.length" class="mt-3 space-y-1 text-sm text-danger-700" role="alert" data-test="health-missing-failures">
      <li v-for="failure in failures" :key="failure.insurer">
        {{ failure.insurer }}: <PayrollMessageText :message="failure.message" />
        <RouterLink v-if="failure.fix" :to="failure.fix.path" class="font-medium underline">{{ t(failure.fix.actionKey) }}</RouterLink>
      </li>
    </ul>
    <p v-if="loadError" class="mt-3 text-sm text-danger-700" role="alert">{{ loadError }}</p>

    <button
      type="button"
      :class="[btnOutlineSm('neutral'), 'mt-3']"
      data-test="health-missing-details"
      @click="emit('showDetails')"
    >
      {{ t('payroll.health_notifications.missing.details') }}
    </button>
  </section>
</template>
