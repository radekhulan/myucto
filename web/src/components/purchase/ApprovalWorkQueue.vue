<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import {
  approvalErrorMessage,
  purchaseApprovalsApi,
  type PurchaseWorkQueueCase,
  type PurchaseWorkQueueInsight,
  type PurchaseWorkQueueParams,
  type PurchaseWorkQueueResult,
  type PurchaseWorkQueueState,
  type PurchaseWorkQueueTask,
} from '@/api/purchaseApprovals'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import { ICONS, btnFilledSm, btnOutlineSm } from '@/components/ui/buttonStyles'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'

const props = defineProps<{ state: PurchaseWorkQueueState; canRemind: boolean; initialDue?: PurchaseWorkQueueParams['due'] }>()
const { t, te } = useI18n()
const toast = useToast()
const result = ref<PurchaseWorkQueueResult | null>(null)
const loading = ref(true)
const failed = ref(false)
const busy = ref<number | null>(null)
const page = ref(1)
const query = ref('')
const search = ref('')
const due = ref<PurchaseWorkQueueParams['due'] | ''>(props.initialDue ?? '')
const dimensions = ref<PurchaseWorkQueueParams['dimensions'] | ''>('')
const kind = ref<PurchaseWorkQueueParams['document_kind'] | ''>('')
const caseStatus = ref<PurchaseWorkQueueParams['case_status'] | ''>('')
const owner = ref<PurchaseWorkQueueInsight | null>(null)
const vendor = ref<PurchaseWorkQueueInsight | null>(null)
const showInsights = ref(false)
const handoffTask = ref<PurchaseWorkQueueTask | null>(null)
const handoffReason = ref('')
const handoffError = ref('')
const hasInsights = computed(() => props.state === 'waiting' || props.state === 'intervention')
const metricGroups = computed(() => props.state === 'intervention' ? ['vendors'] as const : ['owners', 'vendors'] as const)
const hasFilters = computed(() => !!(search.value || due.value || dimensions.value || kind.value || caseStatus.value || owner.value || vendor.value))
const statuses = ['blocked', 'returned', 'rejected'] as const
const kinds = ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'] as const
const deadlines = ['overdue', 'soon', 'later'] as const
const dimensionOptions = ['with', 'without'] as const

let generation = 0

async function load(): Promise<void> {
  const started = ++generation
  loading.value = true
  failed.value = false
  try {
    const next = await purchaseApprovalsApi.workQueue({
      state: props.state,
      page: page.value,
      search: search.value || undefined,
      due: due.value || undefined,
      dimensions: dimensions.value || undefined,
      document_kind: kind.value || undefined,
      case_status: props.state === 'intervention' ? caseStatus.value || undefined : undefined,
      owner_user_id: owner.value?.id,
      vendor_id: vendor.value?.id,
      insights: hasInsights.value && showInsights.value ? 1 : undefined,
    })
    if (started !== generation) return
    if (page.value > next.meta.pages) {
      goToPage(next.meta.pages)
      return
    }
    result.value = next
  } catch {
    if (started === generation) failed.value = true
  } finally {
    if (started === generation) loading.value = false
  }
}

onMounted(() => { void load() })
watch([search, due, dimensions, kind, caseStatus, owner, vendor, showInsights], () => {
  page.value = 1
  void load()
})

function submitSearch(): void {
  search.value = query.value.trim()
}

function clearFilters(): void {
  query.value = ''
  search.value = ''
  due.value = ''
  dimensions.value = ''
  kind.value = ''
  caseStatus.value = ''
  owner.value = null
  vendor.value = null
}

function goToPage(next: number): void {
  page.value = next
  void load()
}

function formatIssue(code: string): string {
  const key = `purchase_approval.workflow.issues.${code}`
  return t(te(key) ? key : 'flow_inbox.issue_needs_review')
}

function stateClass(state: PurchaseWorkQueueCase['case_status']): string {
  switch (state) {
    case 'blocked':
    case 'rejected':
      return 'bg-danger-50 text-danger-700'
    case 'returned':
    case 'payment':
      return 'bg-warning-50 text-warning-700'
    case 'done':
      return 'bg-success-50 text-success-700'
    default:
      return 'bg-primary-50 text-primary-700'
  }
}

async function remind(task: PurchaseWorkQueueTask): Promise<void> {
  if (busy.value !== null) return
  busy.value = task.id
  try {
    await purchaseApprovalsApi.remind(task.id)
    toast.success(t('purchase_approval.toast.reminded'))
    await load()
  } catch (error) {
    toast.error(approvalErrorMessage(error, t))
  } finally {
    busy.value = null
  }
}

function openHandoff(task: PurchaseWorkQueueTask): void {
  handoffTask.value = task
  handoffReason.value = ''
  handoffError.value = ''
}

async function handoff(): Promise<void> {
  const task = handoffTask.value
  const reason = handoffReason.value.trim()
  if (!task || !reason || busy.value !== null) return
  busy.value = task.id
  try {
    await purchaseApprovalsApi.handoff(task.id, reason)
    handoffTask.value = null
    toast.success(t('flow_inbox.handoff.done'))
    await load()
  } catch (error) {
    handoffError.value = approvalErrorMessage(error, t)
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <div class="space-y-4" :aria-busy="loading" data-test="approval-work-queue">
    <div class="flex flex-wrap items-end gap-3 rounded-lg border border-neutral-200 bg-surface p-3">
      <form class="flex flex-wrap items-end gap-1.5" @submit.prevent="submitSearch">
        <label :class="formLabel">
          {{ t('flow_inbox.search') }}
          <input v-model="query" type="search" maxlength="150" :class="formInput" data-test="work-queue-search" />
        </label>
        <button type="submit" :class="btnOutlineSm('neutral')" class="min-h-9">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.search" /></svg>
          {{ t('flow_inbox.find') }}
        </button>
      </form>
      <label v-if="state === 'intervention'" :class="formLabel">
        {{ t('purchase_approval.col.status') }}
        <select v-model="caseStatus" :class="formInput" data-test="work-queue-status">
          <option value="">{{ t('flow_inbox.all') }}</option>
          <option v-for="status in statuses" :key="status" :value="status">{{ t(`flow_inbox.status.${status}`) }}</option>
        </select>
      </label>
      <label :class="formLabel">
        {{ t('flow_inbox.due_date') }}
        <select v-model="due" :class="formInput" data-test="work-queue-due">
          <option value="">{{ t('flow_inbox.all') }}</option>
          <option v-for="deadline in deadlines" :key="deadline" :value="deadline">{{ t(`flow_inbox.deadline.${deadline}`) }}</option>
        </select>
      </label>
      <label :class="formLabel">
        {{ t('flow_inbox.dimensions') }}
        <select v-model="dimensions" :class="formInput" data-test="work-queue-dimensions">
          <option value="">{{ t('flow_inbox.all') }}</option>
          <option v-for="option in dimensionOptions" :key="option" :value="option">{{ t(`flow_inbox.dimension.${option}`) }}</option>
        </select>
      </label>
      <label :class="formLabel">
        {{ t('flow_inbox.kind') }}
        <select v-model="kind" :class="formInput" data-test="work-queue-kind">
          <option value="">{{ t('flow_inbox.all') }}</option>
          <option v-for="value in kinds" :key="value" :value="value">{{ t(`flow_inbox.document_kind.${value}`) }}</option>
        </select>
      </label>
      <button v-if="hasFilters" type="button" class="min-h-9" :class="btnOutlineSm('neutral')" @click="clearFilters">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" :d="ICONS.x" /></svg>
        {{ t('flow_inbox.clear_filters') }}
      </button>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2">
      <p v-if="result && !loading && !failed" class="text-sm text-neutral-600" aria-live="polite">{{ t('flow_inbox.documents', { count: result.meta.total }) }}</p>
      <button v-if="hasInsights" type="button" :class="btnOutlineSm('neutral')" :aria-expanded="showInsights"
        data-test="work-queue-insights-toggle" @click="showInsights = !showInsights">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.table" /></svg>
        {{ t(state === 'intervention' ? 'flow_inbox.insights.exceptions' : 'flow_inbox.insights.toggle') }}
      </button>
    </div>

    <div v-if="owner || vendor" class="flex flex-wrap gap-2">
      <button v-if="owner" type="button" :class="btnOutlineSm('primary')" @click="owner = null">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" :d="ICONS.x" /></svg>
        {{ t('flow_inbox.insights.owner', { name: owner.name }) }}
      </button>
      <button v-if="vendor" type="button" :class="btnOutlineSm('primary')" @click="vendor = null">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" :d="ICONS.x" /></svg>
        {{ t('flow_inbox.insights.vendor', { name: vendor.name }) }}
      </button>
    </div>

    <div v-if="showInsights && result?.insights && !loading && !failed" class="grid gap-3 lg:grid-cols-2" data-test="work-queue-insights">
      <section v-for="group in metricGroups" :key="group" class="rounded-lg border border-neutral-200 bg-surface p-4">
        <h2 class="mb-2 font-semibold">{{ t(`flow_inbox.insights.${group}`) }}</h2>
        <ul class="divide-y divide-neutral-100">
          <li v-for="metric in result.insights[group]" :key="metric.id" class="flex flex-wrap items-center justify-between gap-1 py-2 text-sm">
            <button type="button" class="text-left text-primary-700 hover:underline" :aria-pressed="group === 'owners' ? owner?.id === metric.id : vendor?.id === metric.id"
              @click="group === 'owners' ? owner = metric : vendor = metric">{{ metric.name }}</button>
            <span class="text-neutral-600">{{ t('flow_inbox.insights.metrics', { count: metric.documents, overdue: metric.overdue, age: metric.oldest_days }) }}</span>
          </li>
        </ul>
        <p v-if="!result.insights[group].length" class="text-sm text-neutral-500">{{ t('flow_inbox.empty') }}</p>
      </section>
    </div>

    <div v-if="loading" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="failed" variant="failed" boxed @action="load" />
    <EmptyState v-else-if="!result?.data.length" boxed icon="checkCircle" :title="t('flow_inbox.empty')" />
    <ul v-else class="space-y-2" data-test="work-queue-cases">
      <li v-for="row in result.data" :key="row.id" :data-test="`work-queue-case-${row.id}`"
        class="grid gap-3 rounded-lg border border-neutral-200 bg-surface p-4 md:grid-cols-[minmax(0,1.3fr)_minmax(0,2fr)_auto]">
        <div class="min-w-0 space-y-0.5">
          <RouterLink :to="`/purchase-invoices/${row.id}`" class="break-words font-mono font-semibold text-primary-700 hover:underline">
            {{ row.document_number || `#${row.id}` }}
          </RouterLink>
          <div class="break-words text-sm">{{ row.supplier_name }}</div>
          <div class="text-xs text-neutral-500">{{ t(`flow_inbox.document_kind.${row.document_kind}`) }}</div>
          <div class="mt-1 text-sm font-medium">{{ formatMoney(row.total_with_vat, row.currency) }}</div>
          <div class="text-xs text-neutral-500">{{ t('flow_inbox.net_amount', { amount: formatMoney(row.total_without_vat, row.currency) }) }}</div>
        </div>
        <div class="min-w-0 space-y-1.5 text-sm">
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium" :class="stateClass(row.case_status)">{{ t(`flow_inbox.status.${row.case_status}`) }}</span>
            <span :class="row.overdue && state !== 'done' ? 'font-medium text-danger-700' : 'text-neutral-600'">
              {{ t(row.overdue && state !== 'done' ? 'flow_inbox.overdue_date' : 'flow_inbox.due_on', { date: formatDate(row.due_date) }) }}
            </span>
            <span class="text-xs text-neutral-500" :title="formatDate(row.since)">{{ t('flow_inbox.age', { count: row.age_days }) }}</span>
          </div>
          <p v-if="row.requester?.name && row.case_status === 'returned'" class="text-neutral-600">
            {{ t('flow_inbox.return_to', { name: row.requester.name }) }}
          </p>
          <p v-else-if="row.case_status !== 'waiting' && row.case_status !== 'done' && row.case_status !== 'discussion'" class="text-neutral-600">{{ t('flow_inbox.accounting_team') }}</p>
          <ul v-if="row.issues.length" class="space-y-1 text-neutral-700">
            <li v-for="(issue, i) in row.issues" :key="i">{{ formatIssue(issue.code) }}</li>
          </ul>
          <p v-if="row.comment" class="whitespace-pre-wrap break-words text-neutral-700">{{ row.comment }}</p>
          <ul v-if="row.tasks.length" class="space-y-1">
            <li v-for="task in row.tasks" :key="task.id" class="flex flex-wrap items-center gap-x-2 gap-y-1 text-neutral-700">
              <span><strong>{{ task.name }}</strong><template v-if="task.step"> · {{ task.step }}</template></span>
              <span v-if="task.last_reminder_at" class="text-xs text-neutral-500">{{ t('flow_inbox.reminded_on', { date: formatDate(task.last_reminder_at) }) }}</span>
              <button v-if="canRemind && !task.app_only" type="button" :disabled="busy !== null" :class="btnOutlineSm('warning')"
                :aria-label="t('flow_inbox.remind_owner', { name: task.name })" data-test="work-queue-remind" @click="remind(task)">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.bell" /></svg>
                {{ t('purchase_approval.action.remind') }}
              </button>
              <button v-if="canRemind && task.supports_handoff && !task.app_only" type="button" :disabled="busy !== null" :class="btnOutlineSm('primary')"
                data-test="work-queue-handoff" @click="openHandoff(task)">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
                {{ t('flow_inbox.handoff.action') }}
              </button>
            </li>
          </ul>
        </div>
        <div class="flex items-start md:justify-end">
          <RouterLink :to="`/purchase-invoices/${row.id}${state === 'discussion' ? '#workflow-discussion' : ''}`"
            :class="state === 'waiting' || state === 'done' ? btnOutlineSm('primary') : btnFilledSm('primary')">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.eye" /></svg>
            {{ t(`flow_inbox.action.${row.case_status}`) }}
          </RouterLink>
        </div>
      </li>
    </ul>

    <div v-if="result && result.meta.pages > 1 && !failed" class="flex flex-wrap items-center justify-between gap-2 text-sm text-neutral-600">
      <span>{{ result.meta.page }} / {{ result.meta.pages }}</span>
      <div class="flex flex-wrap gap-2">
        <button type="button" :disabled="page <= 1 || loading" :class="btnOutlineSm('neutral')" @click="goToPage(page - 1)">{{ t('common.previous') }}</button>
        <button type="button" :disabled="page >= result.meta.pages || loading" :class="btnOutlineSm('neutral')" @click="goToPage(page + 1)">{{ t('common.next') }}</button>
      </div>
    </div>
    <Modal v-if="handoffTask" :title="t('flow_inbox.handoff.action')" width-class="max-w-lg" @close="handoffTask = null">
      <form class="space-y-3" data-test="work-queue-handoff-form" @submit.prevent="handoff">
        <p class="text-sm text-neutral-700">{{ t('flow_inbox.handoff.confirm', { name: handoffTask.name }) }}</p>
        <label :class="formLabel">
          {{ t('flow_inbox.handoff.reason') }}
          <textarea v-model="handoffReason" :class="formTextarea" rows="3" maxlength="500" required data-test="work-queue-handoff-reason" />
        </label>
        <p v-if="handoffError" role="alert" class="text-sm text-danger-700">{{ handoffError }}</p>
        <button type="submit" :class="btnFilledSm('primary')" :disabled="!handoffReason.trim() || busy !== null" data-test="work-queue-handoff-confirm">
          {{ t('flow_inbox.handoff.action') }}
        </button>
      </form>
    </Modal>
  </div>
</template>
