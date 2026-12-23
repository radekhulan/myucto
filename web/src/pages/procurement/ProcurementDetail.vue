<script setup lang="ts">
import { computed, nextTick, onActivated, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { procurementApi, type ProcurementAction, type ProcurementChange, type ProcurementDocument, type ProcurementLine, type ProcurementLookups, type ProcurementReportFilters } from '@/api/procurement'
import type { ApprovalPlan } from '@/api/purchaseApprovalWorkflow'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Modal from '@/components/ui/Modal.vue'
import ProcurementDocumentContent from '@/components/procurement/ProcurementDocumentContent.vue'
import ProcurementStatusBadge from '@/components/procurement/ProcurementStatusBadge.vue'
import ProcurementReport from '@/components/procurement/ProcurementReport.vue'
import PurchaseApprovalWorkflowPreview from '@/components/purchase/PurchaseApprovalWorkflowPreview.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatDateTime } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { fieldClass, labelClass, procurementBack } from './procurementModel'

const route = useRoute()
const router = useRouter()
const supplier = useSupplierStore()
const auth = useAuthStore()
const { t, te } = useI18n()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const id = computed(() => Number(route.params.id))
const canReadPurchase = computed(() => auth.canRead('purchase_invoices'))
const document = ref<ProcurementDocument | null>(null)
const lookups = ref<ProcurementLookups | null>(null)
const loading = ref(true)
const disabled = ref(false)
const failed = ref('')
const error = ref('')
const busy = ref(false)
const plan = ref<ApprovalPlan | null>(null)
const activeAction = ref<ProcurementAction | 'close_line' | null>(null)
const selectedLine = ref<ProcurementLine | null>(null)
const comparison = ref<NonNullable<ProcurementChange['snapshot']> | null>(null)
const comment = ref('')
let generation = 0

const history = computed(() => {
  const value = document.value?.history
  return Array.isArray(value) ? value : value?.data ?? []
})
const reportFilters = computed<ProcurementReportFilters>(() => ({ view: 'balances', document_id: document.value?.id }))
const canCloseLine = computed(() => lookups.value?.can_write && document.value?.status === 'approved' && !document.value.purchase_order_id && document.value.contract_type !== 'framework')
const actions = computed<ActionItem[]>(() => {
  const current = document.value
  if (!current) return []
  const write = lookups.value?.can_write
  const draft = ['draft', 'rejected'].includes(current.status)
  return [
    { key: 'preview', label: t('procurement.action.preview'), icon: 'eye', show: draft && !!write, tier: 'primary', variant: 'primary', run: () => open('submit') },
    { key: 'edit', label: t('common.edit'), icon: 'edit', show: write && (current.can_edit ?? draft), variant: 'primary', to: { name: 'procurement-edit', params: { id: current.id } } },
    { key: 'balances', label: t('procurement.tabs.balances'), icon: 'table', show: current.contract_type !== 'framework' && (current.status === 'approved' || current.status === 'closed'), to: { name: 'procurement', query: { tab: 'balances', q: current.number } } },
    { key: 'amend', label: t('procurement.action.amend'), icon: 'edit', show: write && (current.can_amend ?? current.status === 'approved'), variant: 'warning', run: () => open('amend') },
    { key: 'close', label: t('procurement.action.close'), icon: 'archive', show: write && (current.can_close ?? current.status === 'approved'), variant: 'warning', tier: 'overflow', run: () => open('close') },
    { key: 'cancel', label: t('procurement.action.cancel'), icon: 'x', show: write && (current.can_cancel ?? (draft || current.status === 'pending')), variant: 'danger', tier: 'destructive', run: () => open('cancel') },
  ]
})

async function load() {
  const request = ++generation
  loading.value = true
  disabled.value = false
  failed.value = ''
  activeAction.value = null
  selectedLine.value = null
  comparison.value = null
  busy.value = false
  document.value = null
  lookups.value = null
  try {
    const [current, options] = await Promise.all([procurementApi.document(id.value), canReadPurchase.value ? procurementApi.lookups() : null])
    if (request !== generation) return
    document.value = current
    lookups.value = options
    loading.value = false
    if (route.hash.startsWith('#line-')) {
      await nextTick()
      window.document.getElementById(route.hash.slice(1))?.scrollIntoView?.({ block: 'center' })
    }
  } catch (reason) {
    if (request !== generation) return
    disabled.value = apiErrorCode(reason) === 'procurement_disabled'
    if (!disabled.value) failed.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) loading.value = false
  }
}

function closeLine(line: ProcurementLine) {
  selectedLine.value = line
  activeAction.value = 'close_line'
  error.value = ''
  comment.value = ''
}

async function open(action: ProcurementAction) {
  const current = document.value
  if (!current || busy.value) return
  const request = generation
  activeAction.value = action
  comment.value = ''
  plan.value = null
  error.value = ''
  if (action !== 'submit') return
  busy.value = true
  try {
    const value = await procurementApi.preview(current.id, current.revision)
    if (request === generation) plan.value = value
  } catch (reason) {
    if (request === generation) error.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) busy.value = false
  }
}

async function apply() {
  const current = document.value
  const action = activeAction.value
  const line = selectedLine.value
  if (!current || !action || (action === 'close_line' && !line) || busy.value || blockDemoMutation()) return
  if (action === 'submit' && (!plan.value || plan.value.errors.length)) return
  if (action !== 'submit' && !comment.value.trim()) {
    error.value = t('procurement.action.reason_required')
    return
  }
  const request = generation
  busy.value = true
  error.value = ''
  try {
    const value = action === 'close_line'
      ? await procurementApi.closeLine(current.id, { revision: current.revision, line_id: line!.id, comment: comment.value.trim() })
      : await procurementApi.action(current.id, action, { revision: current.revision, comment: comment.value.trim() || undefined })
    if (request !== generation) return
    document.value = value
    activeAction.value = null
    toast.success(t(`procurement.action.done_${action}`))
    if (action === 'amend') await router.push({ name: 'procurement-edit', params: { id: current.id } })
  } catch (reason) {
    if (request === generation) error.value = apiErrorMessage(reason, t('errors.generic'))
  } finally {
    if (request === generation) busy.value = false
  }
}

function translatedChange(action: string) {
  const key = `procurement.change.${action}`
  return te(key) ? t(key) : action
}

watch([id, () => supplier.currentSupplierId], load, { immediate: true })
onActivated(() => {
  if (!loading.value && !busy.value && !activeAction.value) void load()
})
</script>

<template>
  <div class="space-y-4">
    <RouterLink :to="canReadPurchase ? procurementBack(document?.kind) : { name: 'purchase-approvals' }" :class="btnOutline('neutral')">
      <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
      {{ t(canReadPurchase ? 'procurement.back' : 'procurement.tasks.back') }}
    </RouterLink>
    <p v-if="loading" role="status" class="py-8 text-center text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <EmptyState v-else-if="disabled" boxed icon="lock" :title="t('procurement.disabled')" />
    <EmptyState v-else-if="failed" variant="failed" boxed :message="failed" @action="load" />
    <template v-else-if="document">
      <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <div class="mb-1 flex flex-wrap items-center gap-2 text-sm text-neutral-600">
            <span>{{ t(`procurement.kind.${document.kind}`) }} · {{ document.number }}</span>
            <ProcurementStatusBadge :status="document.status" />
            <span>{{ t('procurement.revision', { n: document.revision }) }}</span>
          </div>
          <h1 class="break-words text-2xl font-semibold">{{ document.title }}</h1>
        </div>
        <ActionBar :actions="actions" />
      </header>
      <section v-if="canReadPurchase && document.children?.length" class="space-y-2 rounded-lg border border-neutral-200 bg-surface p-4">
        <h2 class="font-semibold">{{ t('procurement.related.links') }}</h2>
        <div v-for="child in document.children" :key="child.id" class="flex flex-wrap gap-2 text-sm">
          <RouterLink :to="{ name: 'procurement-detail', params: { id: child.id } }" class="text-primary-700 hover:underline">{{ child.number }} · {{ child.title }}</RouterLink>
          <ProcurementStatusBadge :status="child.status" />
        </div>
      </section>
      <ProcurementDocumentContent :document="document" :lines="document.lines" :dimensions="lookups?.dimensions" :link-documents="canReadPurchase"
        :can-close-line="canCloseLine" line-anchors @close-line="closeLine" />
      <section v-if="canReadPurchase && document.contract_type !== 'framework' && ['approved', 'closed'].includes(document.status)" class="space-y-2">
        <h2 class="text-lg font-semibold">{{ t('procurement.tabs.balances') }}</h2>
        <ProcurementReport :filters="reportFilters" :dimensions="lookups?.dimensions ?? []" embedded />
      </section>
      <section v-if="history.length || document.changes?.length" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-4">
        <h2 class="text-lg font-semibold">{{ t('procurement.history') }}</h2>
        <details v-for="run in history" :key="run.id" class="rounded-md border border-neutral-200">
          <summary class="cursor-pointer space-x-2 bg-neutral-50 px-3 py-2 text-sm">
            <strong>{{ t('procurement.revision', { n: run.revision }) }}</strong>
            <ProcurementStatusBadge :status="run.status" />
            <span v-if="run.started_at" class="text-neutral-600">{{ formatDateTime(run.started_at) }}</span>
          </summary>
          <div class="space-y-3 p-3">
            <PurchaseApprovalWorkflowPreview :plan="run.plan ?? { revision: run.revision, groups: run.groups, errors: run.errors ?? [] }" />
            <div v-for="group in run.groups" :key="group.key" class="space-y-1 text-sm">
              <strong>{{ group.name }}</strong>
              <ProcurementStatusBadge v-if="group.status" :status="group.status" class="ml-1" />
              <ul v-if="group.decisions?.length" class="space-y-1">
                <li v-for="item in group.decisions" :key="item.user_id" class="rounded-md bg-neutral-50 px-2 py-1">
                  {{ item.name || group.participants.find(participant => participant.user_id === item.user_id)?.name || '#' + item.user_id }}
                  <ProcurementStatusBadge :status="item.status" class="ml-1" />
                  <span v-if="item.decided_at"> · {{ formatDateTime(item.decided_at) }}</span>
                  <p v-if="item.comment" class="whitespace-pre-wrap break-words">{{ item.comment }}</p>
                </li>
              </ul>
            </div>
            <details v-if="run.snapshot?.document && run.snapshot.lines?.length" class="space-y-2">
              <summary class="cursor-pointer text-sm font-medium">{{ t('procurement.snapshot') }}</summary>
              <ProcurementDocumentContent :document="run.snapshot.document" :lines="run.snapshot.lines" :dimensions="lookups?.dimensions" />
            </details>
          </div>
        </details>
        <ol v-if="document.changes?.length" class="divide-y divide-neutral-200 text-sm">
          <li v-for="(change, index) in document.changes" :key="index" class="py-2">
            <div class="flex flex-wrap items-center gap-x-2 text-neutral-600">
              <strong class="text-neutral-900">{{ translatedChange(change.action) }}</strong>
              <span>{{ t('procurement.revision', { n: change.revision }) }}</span>
              <span>{{ formatDateTime(change.created_at) }}</span>
              <span v-if="change.actor_name">{{ change.actor_name }}</span>
              <button v-if="change.snapshot && Number(change.revision) !== Number(document.revision)" type="button" :class="btnOutline('neutral')" @click="comparison = change.snapshot">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.splitView" /></svg>
                {{ t('procurement.comparison') }}
              </button>
            </div>
            <p v-if="change.note" class="whitespace-pre-wrap break-words">{{ change.note }}</p>
          </li>
        </ol>
      </section>
    </template>
    <Modal v-if="comparison && document" :title="t('procurement.comparison')" width-class="max-w-6xl" @close="comparison = null">
      <div class="grid gap-4 lg:grid-cols-2">
        <section class="min-w-0 space-y-3">
          <h2 class="font-semibold">{{ t('procurement.revision', { n: comparison.revision }) }} · {{ comparison.title }}</h2>
          <ProcurementDocumentContent :document="comparison" :lines="comparison.lines" :dimensions="lookups?.dimensions" />
        </section>
        <section class="min-w-0 space-y-3">
          <h2 class="font-semibold">{{ t('procurement.current_version') }} · {{ t('procurement.revision', { n: document.revision }) }} · {{ document.title }}</h2>
          <ProcurementDocumentContent :document="document" :lines="document.lines" :dimensions="lookups?.dimensions" />
        </section>
      </div>
    </Modal>
    <Modal v-if="activeAction" :title="t(`procurement.action.${activeAction}`)" @close="!busy && (activeAction = null)">
      <form class="space-y-3" @submit.prevent="apply">
        <p v-if="busy && !plan" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
        <PurchaseApprovalWorkflowPreview v-if="activeAction === 'submit' && plan" :plan="plan" />
        <p v-if="activeAction !== 'submit'" class="text-sm text-neutral-600">{{ t(`procurement.action.confirm_${activeAction}`) }}</p>
        <p v-if="activeAction === 'close_line' && selectedLine" class="text-sm font-medium">{{ selectedLine.description }}</p>
        <label v-if="activeAction !== 'submit'" :class="labelClass">
          {{ t('procurement.action.reason') }}
          <textarea v-model.trim="comment" rows="3" maxlength="1000" required :class="fieldClass" />
        </label>
        <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
        <div class="flex flex-wrap gap-2">
          <button v-if="activeAction !== 'submit' || (plan && !plan.errors.length)" type="submit"
            :disabled="busy" :class="btnFilled(activeAction === 'cancel' ? 'danger' : 'primary')">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
            {{ t(`procurement.action.${activeAction}`) }}
          </button>
          <button type="button" :disabled="busy" :class="btnOutline('neutral')" @click="activeAction = null">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
            {{ t('common.close') }}
          </button>
        </div>
      </form>
    </Modal>
  </div>
</template>
